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
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, role_key TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE auth_sessions (id INTEGER PRIMARY KEY, user_id INTEGER, token_hash TEXT, csrf_hash TEXT, expires_at TEXT, revoked_at TEXT, last_seen_at TEXT)');
$db->exec('CREATE TABLE login_attempts (id INTEGER PRIMARY KEY, email_hash TEXT, ip_hash TEXT, success INTEGER, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec("INSERT INTO tenants VALUES (1, 'demo-ev', 'Demo e.V.')");
$db->exec("INSERT INTO users VALUES (1, 'demo@example.invalid', NULL, 'Demo Admin', 1)");
$db->exec("INSERT INTO tenant_memberships VALUES (1, 1, 1, 'admin', 1)");
$token = hogcare_token();
$csrf = hogcare_csrf_token($token);
$stmt = $db->prepare('INSERT INTO auth_sessions (user_id, token_hash, csrf_hash, expires_at, last_seen_at) VALUES (1, ?, ?, ?, CURRENT_TIMESTAMP)');
$stmt->execute([hogcare_token_hash($token), hogcare_token_hash($csrf), gmdate('Y-m-d H:i:s', time() + 86400)]);
$_COOKIE[HOGCARE_SESSION_COOKIE] = $token;
$session = hogcare_current_session($db);
assertTrue($session !== null && $session['user']['tenants'][0]['role'] === 'admin', 'session user');
$_SERVER['HTTP_X_CSRF_TOKEN'] = $csrf;
hogcare_require_csrf($session);
// Deactivated user loses access immediately, even with a valid session token.
$db->exec('UPDATE users SET is_active = 0 WHERE id = 1');
assertTrue(hogcare_current_session($db) === null, 'disabled user session rejected');
$db->exec('UPDATE users SET is_active = 1 WHERE id = 1');
// Revoked session is rejected.
$db->exec('UPDATE auth_sessions SET revoked_at = CURRENT_TIMESTAMP WHERE id = 1');
assertTrue(hogcare_current_session($db) === null, 'revoked session rejected');
// Throttle after five failures for the same email/IP pair.
$emailHash = hash('sha256', 'demo@example.invalid');
$ipHash = hash('sha256', '127.0.0.1');
for ($i = 0; $i < 5; $i++) { assertTrue(hogcare_reserve_login_attempt($db, $emailHash, $ipHash) !== null, 'attempt reserved'); }
assertTrue(hogcare_reserve_login_attempt($db, $emailHash, $ipHash) === null, 'login throttled');
echo "auth tests ok\n";
