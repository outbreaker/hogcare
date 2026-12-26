<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/auth-lib.php';
function assertTrue(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }

assertTrue(hogcare_normalize_email('  Demo@Example.INVALID ') === 'demo@example.invalid', 'email normalize');
assertTrue(hogcare_valid_email('demo@example.invalid'), 'email valid');
assertTrue(!hogcare_valid_email('keine-mail'), 'email invalid');
assertTrue(hogcare_cookie_path('/api/login.php') === '/', 'cookie path prod');
assertTrue(hogcare_cookie_path('/pr-82/api/login.php') === '/pr-82/', 'cookie path preview');
assertTrue(strlen(hogcare_token()) >= 40, 'token length');

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { echo "auth tests ok (sqlite skipped)\n"; exit(0); }
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT, name TEXT)');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, password_hash TEXT, display_name TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, role_key TEXT, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT, mobile_nav_order TEXT)');
$db->exec('CREATE TABLE auth_sessions (id INTEGER PRIMARY KEY, user_id INTEGER, token_hash TEXT, csrf_hash TEXT, expires_at TEXT, revoked_at TEXT, last_seen_at TEXT)');
$db->exec('CREATE TABLE stations (id INTEGER PRIMARY KEY, tenant_id INTEGER, slug TEXT, name TEXT, code TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)');
$db->exec('CREATE TABLE teams (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE team_members (team_id INTEGER, membership_id INTEGER, team_role TEXT)');
$db->exec('CREATE TABLE login_attempts (id INTEGER PRIMARY KEY, email_hash TEXT, ip_hash TEXT, success INTEGER, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec("INSERT INTO tenants VALUES (1, 'demo-ev', 'Demo e.V.')");
$db->exec("INSERT INTO users VALUES (1, 'demo@example.invalid', NULL, 'Demo Admin', 1)");
$db->exec('ALTER TABLE users ADD COLUMN memberships_disabled INTEGER NOT NULL DEFAULT 0');
$db->exec("INSERT INTO tenant_memberships VALUES (1, 1, 1, 'admin', 1,NULL,NULL,NULL)");
$db->exec("INSERT INTO stations VALUES (1, 1, 'demo-station', 'Demo-Station', 'DEMO', 1)");
$db->exec("INSERT INTO membership_roles VALUES (1, 'admin')");
$db->exec("INSERT INTO teams VALUES (1, 1, 'Demo-Team', 1)");
$db->exec("INSERT INTO team_members VALUES (1, 1, 'leader')");
$token = hogcare_token();
$csrf = hogcare_csrf_token($token);
$stmt = $db->prepare('INSERT INTO auth_sessions (user_id, token_hash, csrf_hash, expires_at, last_seen_at) VALUES (1, ?, ?, ?, CURRENT_TIMESTAMP)');
$stmt->execute([hogcare_token_hash($token), hogcare_token_hash($csrf), gmdate('Y-m-d H:i:s', time() + 86400)]);
$_COOKIE[HOGCARE_SESSION_COOKIE] = $token;
$session = hogcare_current_session($db);
assertTrue($session !== null && $session['user']['tenants'][0]['role'] === 'admin', 'session user');
assertTrue($session['user']['tenants'][0]['stations'][0]['code'] === 'DEMO', 'station code in payload');
assertTrue($session['user']['tenants'][0]['stations'][0]['isActive'] === true, 'station active in payload');
assertTrue($session['user']['tenants'][0]['teams'][0]['teamRole'] === 'leader', 'team in payload');
assertTrue(in_array('*', $session['user']['tenants'][0]['permissions'], true), 'admin permissions in payload');
$_SERVER['HTTP_X_CSRF_TOKEN'] = $csrf;
hogcare_require_csrf($session);
// Audit #55 P1.1: Admin-Rolle entzogen (membership_roles leer,
// Legacy role_key bleibt 'admin') darf nirgends als Admin auftauchen.
$db->exec("DELETE FROM membership_roles WHERE membership_id = 1 AND role_key = 'admin'");
$payload = hogcare_user_payload($db, ['id' => 1, 'email' => 'demo@example.invalid', 'display_name' => 'Demo Admin']);
assertTrue($payload['tenants'][0]['roles'] === [] && $payload['tenants'][0]['roleLabels'] === []
    && $payload['tenants'][0]['role'] === 'member', 'revoked admin not in payload');
assertTrue($payload['tenants'][0]['permissions'] === [], 'revoked admin no permissions at all');
$db->exec("INSERT INTO membership_roles VALUES (1, 'admin')");
// Deactivated user loses access immediately, even with a valid session token.
$db->exec('UPDATE users SET is_active = 0 WHERE id = 1');
assertTrue(hogcare_current_session($db) === null, 'disabled user session rejected');
// Deaktivierung widerruft Sessions endgueltig (#21): Reaktivierung
// innerhalb des Idle-Fensters belebt das alte Token nicht wieder.
assertTrue($db->query('SELECT revoked_at FROM auth_sessions WHERE id = 1')->fetchColumn() !== null, 'disabled user sessions revoked');
$db->exec('UPDATE users SET is_active = 1 WHERE id = 1');
assertTrue(hogcare_current_session($db) === null, 'reactivation does not revive session');
// Revoke-Helfer fuer den Offboarding-Endpunkt: widerruft offene
// Sessions eines aktiven Nutzers, idempotent, zaehlt nur offene.
$token2 = hogcare_token();
$db->prepare('INSERT INTO auth_sessions (user_id, token_hash, csrf_hash, expires_at, last_seen_at) VALUES (1, ?, ?, ?, CURRENT_TIMESTAMP)')
    ->execute([hogcare_token_hash($token2), hogcare_token_hash(hogcare_csrf_token($token2)), gmdate('Y-m-d H:i:s', time() + 86400)]);
$_COOKIE[HOGCARE_SESSION_COOKIE] = $token2;
assertTrue(hogcare_current_session($db) !== null, 'second session accepted');
assertTrue(hogcare_revoke_user_sessions($db, 1) === 1, 'revoke helper revokes open session');
assertTrue(hogcare_current_session($db) === null, 'revoked session rejected');
assertTrue(hogcare_revoke_user_sessions($db, 1) === 0, 'revoke helper idempotent');
// Atomare Deaktivierung: De- und Reaktivierung ohne Token-Aufruf
// dazwischen darf die Session nicht wiederbeleben (Copilot-Review #87).
$token3 = hogcare_token();
$db->prepare('INSERT INTO auth_sessions (user_id, token_hash, csrf_hash, expires_at, last_seen_at) VALUES (1, ?, ?, ?, CURRENT_TIMESTAMP)')
    ->execute([hogcare_token_hash($token3), hogcare_token_hash(hogcare_csrf_token($token3)), gmdate('Y-m-d H:i:s', time() + 86400)]);
assertTrue(hogcare_deactivate_user($db, 1) === 1, 'deactivate revokes sessions atomically');
$db->exec('UPDATE users SET is_active = 1 WHERE id = 1');
$_COOKIE[HOGCARE_SESSION_COOKIE] = $token3;
assertTrue(hogcare_current_session($db) === null, 'deactivate/reactivate without token use stays revoked');
// Session-Erstellung atomar gegen Deaktivierung (#21): aktiv geht,
// deaktiviert entsteht keine Session, die Reaktivierung beleben koennte.
$token4 = hogcare_token();
assertTrue(hogcare_create_session($db, 1, $token4, time() + 86400), 'create session for active user');
$_COOKIE[HOGCARE_SESSION_COOKIE] = $token4;
assertTrue(hogcare_current_session($db) !== null, 'created session accepted');
assertTrue(hogcare_deactivate_user($db, 1) === 1, 'deactivate revokes created session');
$token5 = hogcare_token();
assertTrue(!hogcare_create_session($db, 1, $token5, time() + 86400), 'no session for deactivated user');
$stmt = $db->prepare('SELECT COUNT(*) FROM auth_sessions WHERE token_hash = ?');
$stmt->execute([hogcare_token_hash($token5)]);
assertTrue((int)$stmt->fetchColumn() === 0, 'deactivated login leaves no session row');
$db->exec('UPDATE users SET is_active = 1 WHERE id = 1');
assertTrue(hogcare_current_session($db) === null, 'reactivation does not revive created session');
// Throttle after five failures for the same email/IP pair.
$emailHash = hash('sha256', 'demo@example.invalid');
$ipHash = hash('sha256', '127.0.0.1');
for ($i = 0; $i < 5; $i++) { assertTrue(hogcare_reserve_login_attempt($db, $emailHash, $ipHash) !== null, 'attempt reserved'); }
assertTrue(hogcare_reserve_login_attempt($db, $emailHash, $ipHash) === null, 'login throttled');
// Bootstrap-Admin: nur neues Konto, nie bestehende Nutzer ueberschreiben.
require_once __DIR__ . '/../database/bootstrap-admin-lib.php';
function bootstrapDb(): PDO {
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT UNIQUE, name TEXT)');
    $db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT UNIQUE, password_hash TEXT, display_name TEXT, is_active INTEGER DEFAULT 1)');
    $db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, role_key TEXT, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT, UNIQUE(tenant_id, user_id))');
    $db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT, PRIMARY KEY (membership_id, role_key))');
    $db->exec('CREATE TABLE stations (id INTEGER PRIMARY KEY, tenant_id INTEGER, slug TEXT, name TEXT, code TEXT, UNIQUE(tenant_id, slug), UNIQUE(tenant_id, code))');
    $db->exec("INSERT INTO tenants VALUES (1, 'demo-ev', 'Demo e.V.')");
    return $db;
}
$b = bootstrapDb();
assertTrue(hogcare_bootstrap_admin($b, 'demo-ev', 'admin@example.invalid', 'bootstrap-test-password', 'Admin') === 'created', 'bootstrap creates admin');
$row = $b->query("SELECT u.password_hash, m.role_key FROM users u JOIN tenant_memberships m ON m.user_id = u.id")->fetch();
assertTrue($row['role_key'] === 'admin' && password_verify('bootstrap-test-password', $row['password_hash']), 'bootstrap admin usable');
assertTrue(hogcare_bootstrap_admin($b, 'demo-ev', 'other@example.invalid', 'bootstrap-test-password', 'Other') === 'exists', 'bootstrap idempotent with admin');
assertTrue((int)$b->query('SELECT COUNT(*) FROM users')->fetchColumn() === 1, 'bootstrap second run creates nobody');
$b = bootstrapDb();
$b->exec("INSERT INTO users VALUES (1, 'sso-admin@example.invalid', NULL, 'Existing Admin', 1)");
$b->exec("INSERT INTO tenant_memberships VALUES (1, 1, 1, 'admin', 1,NULL,NULL)");
assertTrue(hogcare_bootstrap_admin($b, 'demo-ev', 'new@example.invalid', 'bootstrap-test-password', 'New Admin') === 'exists', 'passwordless admin also skips bootstrap');
assertTrue((int)$b->query('SELECT COUNT(*) FROM users')->fetchColumn() === 1, 'passwordless admin remains unchanged');
// Existing member / offboarded account must be rejected unchanged.
foreach ([1, 0] as $active) {
    $b = bootstrapDb();
    $hash = password_hash('existing-test-password', PASSWORD_ARGON2ID);
    $b->prepare('INSERT INTO users VALUES (1, ?, ?, ?, ?)')->execute(['member@example.invalid', $hash, 'Member', $active]);
    $b->exec("INSERT INTO tenant_memberships VALUES (1, 1, 1, 'member', $active,NULL,NULL)");
    $rejected = false;
    try { hogcare_bootstrap_admin($b, 'demo-ev', 'member@example.invalid', 'bootstrap-test-password', 'Taken Over'); }
    catch (RuntimeException) { $rejected = true; }
    assertTrue($rejected, 'bootstrap rejects existing user');
    $row = $b->query('SELECT u.password_hash, u.display_name, u.is_active, m.role_key FROM users u JOIN tenant_memberships m ON m.user_id = u.id')->fetch();
    assertTrue($row['password_hash'] === $hash && $row['display_name'] === 'Member' && (int)$row['is_active'] === $active && $row['role_key'] === 'member', 'existing user unchanged');
}
// Mehrfachrollen-Admin (role_key member + membership_roles admin) zaehlt
// als vorhandener Admin: Bootstrap legt keinen zweiten Admin an.
$b = bootstrapDb();
$b->exec("INSERT INTO users VALUES (1, 'multi@example.invalid', NULL, 'Multi Admin', 1)");
$b->exec("INSERT INTO tenant_memberships VALUES (1, 1, 1, 'member', 1,NULL,NULL)");
$b->exec("INSERT INTO membership_roles VALUES (1, 'admin')");
assertTrue(hogcare_bootstrap_admin($b, 'demo-ev', 'new@example.invalid', 'bootstrap-test-password', 'New Admin') === 'exists', 'multi-role admin skips bootstrap');
assertTrue((int)$b->query('SELECT COUNT(*) FROM users')->fetchColumn() === 1, 'multi-role admin remains only user');
// Frische DB ohne Seed/Tenant: Bootstrap legt Verein + Admin an.
$b = bootstrapDb();
$b->exec("DELETE FROM tenants");
assertTrue(hogcare_bootstrap_admin($b, 'demo-ev', 'fresh@example.invalid', 'bootstrap-test-password', 'Fresh Admin') === 'created', 'bootstrap creates tenant and admin on fresh db');
assertTrue((int)$b->query("SELECT COUNT(*) FROM tenants WHERE slug='demo-ev'")->fetchColumn() === 1, 'bootstrap tenant created');
assertTrue((int)$b->query('SELECT COUNT(*) FROM users')->fetchColumn() === 1, 'bootstrap fresh user created');
assertTrue($b->query("SELECT name || '|' || code FROM stations WHERE slug='demo-station'")->fetchColumn() === 'Demo-Station|DEMO', 'bootstrap creates demo station on fresh db');
assertTrue(hogcare_bootstrap_admin($b, 'demo-ev', 'again@example.invalid', 'bootstrap-test-password', 'Again') === 'exists', 'bootstrap rerun exists');
assertTrue((int)$b->query('SELECT COUNT(*) FROM stations')->fetchColumn() === 1, 'bootstrap demo station idempotent');

// Audit #21/#16: Session-Grenzen und Cross-Tenant-Payload.
// Abgelaufene und idle Sessions werden abgelehnt, eine deaktivierte
// Mitgliedschaft entfernt den Verein sofort aus der Session.
$db->exec("INSERT INTO tenants VALUES (2, 'anderer-ev', 'Anderer e.V.')");
$db->exec("INSERT INTO stations VALUES (2, 2, 'andere-station', 'Andere-Station', 'ANDERE', 1)");
$db->exec("INSERT INTO teams VALUES (2, 2, 'Fremdes-Team', 1)");
// Fehlerhafte Alt-Verknuepfung ueber Vereinsgrenzen darf nicht in der
// Payload des eigenen Vereins auftauchen.
$db->exec("INSERT INTO team_members VALUES (2, 1, 'member')");
$payload = hogcare_user_payload($db, ['id' => 1, 'email' => 'demo@example.invalid', 'display_name' => 'Demo Admin']);
assertTrue(count($payload['tenants']) === 1 && count($payload['tenants'][0]['teams']) === 1
    && $payload['tenants'][0]['teams'][0]['name'] === 'Demo-Team', 'cross-tenant team not in payload');
assertTrue(count($payload['tenants'][0]['stations']) === 1, 'cross-tenant station not in payload');
$mkSession = static function (string $expires, string $lastSeen) use ($db): string {
    $t = hogcare_token();
    $db->prepare('INSERT INTO auth_sessions (user_id, token_hash, csrf_hash, expires_at, last_seen_at) VALUES (1, ?, ?, ?, ?)')
        ->execute([hogcare_token_hash($t), hogcare_token_hash(hogcare_csrf_token($t)), $expires, $lastSeen]);
    return $t;
};
$_COOKIE[HOGCARE_SESSION_COOKIE] = $mkSession(gmdate('Y-m-d H:i:s', time() - 60), gmdate('Y-m-d H:i:s'));
assertTrue(hogcare_current_session($db) === null, 'expired session rejected');
$_COOKIE[HOGCARE_SESSION_COOKIE] = $mkSession(gmdate('Y-m-d H:i:s', time() + 86400), gmdate('Y-m-d H:i:s', time() - 49 * 3600));
assertTrue(hogcare_current_session($db) === null, 'idle session rejected');
$_COOKIE[HOGCARE_SESSION_COOKIE] = $mkSession(gmdate('Y-m-d H:i:s', time() + 86400), gmdate('Y-m-d H:i:s'));
assertTrue(hogcare_current_session($db) !== null, 'fresh session accepted');
$db->exec('UPDATE tenant_memberships SET is_active = 0 WHERE id = 1');
assertTrue(hogcare_current_session($db) === null, 'offboarded membership session rejected immediately');
$db->exec('UPDATE tenant_memberships SET is_active = 1 WHERE id = 1');
echo "auth tests ok\n";
