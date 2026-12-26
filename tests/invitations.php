<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/invitations-lib.php';
function assertTrue(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }
function expectInviteError(callable $fn, int $status, string $m, ?string $code = null): void {
    try { $fn(); } catch (HogcareInviteException $e) {
        assertTrue($e->status === $status, "$m (status {$e->status} statt $status: {$e->getMessage()})");
        if ($code !== null) { assertTrue($e->errorCode === $code, "$m (code {$e->errorCode})"); }
        return;
    }
    assertTrue(false, "$m (kein Fehler)");
}
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { echo "invitation tests ok (sqlite skipped)\n"; exit(0); }

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys = ON');
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT, name TEXT)');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT UNIQUE, password_hash TEXT, display_name TEXT, is_active INTEGER DEFAULT 1)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, role_key TEXT, is_active INTEGER DEFAULT 1, offboard_label TEXT, offboarded_at TEXT, mobile_nav_order TEXT, UNIQUE(tenant_id, user_id))');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT, PRIMARY KEY (membership_id, role_key))');
$db->exec('CREATE TABLE stations (id INTEGER PRIMARY KEY, tenant_id INTEGER, slug TEXT, name TEXT, code TEXT, is_active INTEGER NOT NULL DEFAULT 1)');
$db->exec('CREATE TABLE teams (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, is_active INTEGER DEFAULT 1)');
$db->exec('CREATE TABLE team_members (tenant_id INTEGER, team_id INTEGER, membership_id INTEGER, team_role TEXT, PRIMARY KEY (team_id, membership_id))');
$db->exec('CREATE TABLE invitations (id INTEGER PRIMARY KEY, tenant_id INTEGER, email TEXT, token_hash TEXT UNIQUE, invited_by_membership_id INTEGER, team_id INTEGER, expires_at TEXT, accepted_at TEXT, accepted_by_user_id INTEGER, revoked_at TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec('CREATE TABLE invitation_roles (invitation_id INTEGER, role_key TEXT, PRIMARY KEY (invitation_id, role_key))');
$db->exec('CREATE TABLE audit_events (id INTEGER PRIMARY KEY, tenant_id INTEGER, actor_user_id INTEGER, action TEXT, event_type TEXT, entity_type TEXT, entity_id TEXT, metadata TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec('CREATE TABLE auth_sessions (id INTEGER PRIMARY KEY, user_id INTEGER, token_hash TEXT, csrf_hash TEXT, expires_at TEXT, revoked_at TEXT, last_seen_at TEXT)');
$db->exec('CREATE TABLE invitation_attempts (id INTEGER PRIMARY KEY, ip_hash TEXT, token_hash TEXT, success INTEGER DEFAULT 0, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec("INSERT INTO tenants VALUES (1,'demo-ev','Demo e.V.'),(2,'anderer','Anderer e.V.')");
// 1 Admin (Verein 1), 2 Stationsleitung (1), 3 Labor (1), 4 Admin (Verein 2), 5 bestehender Nutzer (Verein 2)
$db->exec("INSERT INTO users (id,email,password_hash,display_name,is_active) VALUES
  (1,'admin@example.invalid',NULL,'Admin',1),(2,'leitung@example.invalid',NULL,'Leitung',1),
  (3,'labor@example.invalid',NULL,'Labor',1),(4,'fremd@example.invalid',NULL,'Fremd',1)");
$existingHash = password_hash('bestehendes-passwort', PASSWORD_ARGON2ID);
$db->prepare("INSERT INTO users (id,email,password_hash,display_name,is_active) VALUES (5,'bestand@example.invalid',?,'Bestand',1)")->execute([$existingHash]);
$db->exec("INSERT INTO tenant_memberships (id,tenant_id,user_id,role_key,is_active) VALUES
  (1,1,1,'admin',1),(2,1,2,'member',1),(3,1,3,'member',1),(4,2,4,'admin',1),(5,2,5,'member',1)");
$db->exec("INSERT INTO membership_roles VALUES (1,'admin'),(2,'stationsleitung'),(3,'labor'),(4,'admin'),(5,'innenpaeppler')");
$db->exec("INSERT INTO teams VALUES (1,1,'Demo-Team',1),(2,2,'Fremdes Team',1),(3,1,'Inaktiv',0)");
$ip = hash('sha256', '127.0.0.1');

// Erstellen durch Admin: Token nur als Hash, 7 Tage, Audit.
$invite = hogcare_create_invitation($db, 1, 1, 'Neu@Example.INVALID ', ['innenpaeppler', 'labor'], 1);
assertTrue(strlen($invite['token']) >= 40, 'token erzeugt');
$row = $db->query('SELECT * FROM invitations WHERE id = ' . (int)$invite['id'])->fetch();
assertTrue($row['token_hash'] === hash('sha256', $invite['token']) && $row['token_hash'] !== $invite['token'], 'nur SHA256-Hash gespeichert');
assertTrue($row['email'] === 'neu@example.invalid', 'email normalisiert');
$days = (strtotime($row['expires_at'] . ' UTC') - time()) / 86400;
assertTrue($days > 6.9 && $days <= 7.0, "7 Tage gueltig ($days)");
assertTrue((int)$db->query("SELECT COUNT(*) FROM audit_events WHERE event_type='invite.created' AND action='invite.created'")->fetchColumn() === 1, 'audit invite.created action+event_type');
$preview = hogcare_invitation_preview($db, $invite['token']);
assertTrue($preview !== null && $preview['tenantName'] === 'Demo e.V.' && $preview['teamName'] === 'Demo-Team', 'preview zeigt Verein/Team');
assertTrue($preview['roleLabels'] === ['Innenpäppler', 'Labor'], 'preview Rollen deutsch');
$list = hogcare_list_invitations($db, 1, 1);
assertTrue(count($list) === 1 && $list[0]['status'] === 'open' && !isset($list[0]['token']), 'liste offen ohne Token');

// Keine Eskalation: Leitung nur eigene Rollen, Labor gar nicht.
expectInviteError(fn() => hogcare_create_invitation($db, 2, 1, 'x@example.invalid', ['admin'], null), 403, 'leitung kein Admin');
expectInviteError(fn() => hogcare_create_invitation($db, 2, 1, 'x@example.invalid', ['innenpaeppler'], null), 403, 'leitung nur eigene Rollen');
$leitungInvite = hogcare_create_invitation($db, 2, 1, 'leitung2@example.invalid', ['stationsleitung'], null);
assertTrue($leitungInvite['roles'] === ['stationsleitung'], 'leitung eigene Rolle ok');
expectInviteError(fn() => hogcare_create_invitation($db, 3, 1, 'x@example.invalid', ['labor'], null), 403, 'labor darf nicht einladen');
expectInviteError(fn() => hogcare_create_invitation($db, 1, 1, 'x@example.invalid', [], null), 400, 'rolle pflicht');
expectInviteError(fn() => hogcare_create_invitation($db, 1, 1, 'keine-mail', ['labor'], null), 400, 'email pruefung');
expectInviteError(fn() => hogcare_create_invitation($db, 1, 1, 'x@example.invalid', ['unbekannt'], null), 400, 'unbekannte rolle');
// Admin darf Admin vergeben.
$adminInvite = hogcare_create_invitation($db, 1, 1, 'admin2@example.invalid', ['admin'], null);
assertTrue($adminInvite['roles'] === ['admin'], 'admin vergibt admin');

// Cross-Tenant: fremder Admin, fremdes Team, fremde Liste/Widerruf.
expectInviteError(fn() => hogcare_create_invitation($db, 4, 1, 'x@example.invalid', ['labor'], null), 403, 'cross-tenant erstellen');
expectInviteError(fn() => hogcare_create_invitation($db, 1, 1, 'x@example.invalid', ['labor'], 2), 400, 'cross-tenant team');
expectInviteError(fn() => hogcare_create_invitation($db, 1, 1, 'x@example.invalid', ['labor'], 3), 400, 'inaktives team');
expectInviteError(fn() => hogcare_list_invitations($db, 4, 1), 403, 'cross-tenant liste');
expectInviteError(fn() => hogcare_revoke_invitation($db, 4, 2, (int)$invite['id']), 404, 'cross-tenant widerruf');

// Neuer Link an dieselbe Adresse widerruft den alten.
$invite2 = hogcare_create_invitation($db, 1, 1, 'neu@example.invalid', ['innenpaeppler'], 1);
assertTrue(hogcare_invitation_preview($db, $invite['token']) === null, 'alter link superseded');
expectInviteError(fn() => hogcare_accept_invitation($db, $invite['token'], 'Neu Person', 'sicheres-passwort-1', null, $ip), 400, 'alter link nicht annehmbar', 'invite_invalid');

// Annahme neuer Nutzer: Argon2id, Mitgliedschaft, Rollen, Team, einmalig.
expectInviteError(fn() => hogcare_accept_invitation($db, $invite2['token'], 'N', 'sicheres-passwort-1', null, $ip), 400, 'name zu kurz');
expectInviteError(fn() => hogcare_accept_invitation($db, $invite2['token'], 'Neu Person', 'kurz', null, $ip), 400, 'passwort zu kurz');
$result = hogcare_accept_invitation($db, $invite2['token'], 'Neu Person', 'sicheres-passwort-1', null, $ip);
assertTrue($result['isNewUser'] && $result['tenantId'] === 1, 'neuer nutzer beigetreten');
$user = $db->prepare('SELECT * FROM users WHERE id = ?');
$user->execute([$result['userId']]);
$user = $user->fetch();
assertTrue(str_starts_with((string)$user['password_hash'], '$argon2id$') && password_verify('sicheres-passwort-1', $user['password_hash']), 'argon2id passwort');
$payload = hogcare_user_payload($db, $user);
assertTrue($payload['tenants'][0]['roles'] === ['innenpaeppler'], 'rolle in payload');
assertTrue($payload['tenants'][0]['teams'][0]['name'] === 'Demo-Team', 'team in payload');
assertTrue((int)$db->query("SELECT COUNT(*) FROM audit_events WHERE event_type='invite.accepted'")->fetchColumn() === 1, 'audit invite.accepted');
$accepted = array_values(array_filter(hogcare_list_invitations($db, 1, 1), fn(array $i): bool => $i['id'] === $invite2['id']))[0];
assertTrue($accepted['status'] === 'accepted' && $accepted['acceptedAt'] !== null, 'liste zeigt annahme');
expectInviteError(fn() => hogcare_accept_invitation($db, $invite2['token'], 'Nochmal', 'sicheres-passwort-2', null, $ip), 400, 'einmalig', 'invite_invalid');
expectInviteError(fn() => hogcare_revoke_invitation($db, 1, 1, (int)$invite2['id']), 409, 'angenommen nicht widerrufbar');

// Bestehender Nutzer: ohne Login kein Takeover, eingeloggt sicher.
$bestandInvite = hogcare_create_invitation($db, 1, 1, 'bestand@example.invalid', ['labor'], null);
expectInviteError(fn() => hogcare_accept_invitation($db, $bestandInvite['token'], 'Uebernahme', 'neues-passwort-123', null, $ip), 409, 'bestand ohne login', 'existing_user_login_required');
expectInviteError(fn() => hogcare_accept_invitation($db, $bestandInvite['token'], 'Uebernahme', 'neues-passwort-123', 1, $ip), 409, 'bestand fremde session', 'existing_user_login_required');
$before = $db->query('SELECT password_hash, display_name FROM users WHERE id = 5')->fetch();
assertTrue($before['password_hash'] === $existingHash && $before['display_name'] === 'Bestand', 'bestand unveraendert');
$result = hogcare_accept_invitation($db, $bestandInvite['token'], 'Ignoriert', 'ignoriertes-passwort', 5, $ip);
assertTrue(!$result['isNewUser'] && $result['userId'] === 5, 'bestand eingeloggt beigetreten');
$after = $db->query('SELECT password_hash, display_name FROM users WHERE id = 5')->fetch();
assertTrue($after === $before, 'name/passwort bestand unveraendert');
$payload = hogcare_user_payload($db, ['id' => 5, 'email' => 'bestand@example.invalid', 'display_name' => 'Bestand']);
assertTrue(count($payload['tenants']) === 2, 'bestand jetzt zwei vereine');

// Eingeloggt als anderer Nutzer + neue E-Mail: erst abmelden.
$otherInvite = hogcare_create_invitation($db, 1, 1, 'frisch@example.invalid', ['tierarzt'], null);
expectInviteError(fn() => hogcare_accept_invitation($db, $otherInvite['token'], 'Frisch', 'sicheres-passwort-3', 1, $ip), 409, 'fremde session neue email', 'logout_required');

// Widerruf und Ablauf.
hogcare_revoke_invitation($db, 1, 1, (int)$otherInvite['id']);
$revoked = array_values(array_filter(hogcare_list_invitations($db, 1, 1), fn(array $i): bool => $i['id'] === $otherInvite['id']))[0];
assertTrue($revoked['status'] === 'revoked' && $revoked['revokedAt'] !== null, 'liste zeigt widerruf');
assertTrue(strtotime($revoked['expiresAt'] . ' UTC') === strtotime($otherInvite['expiresAt']), 'widerruf veraendert ablaufdatum nicht');
assertTrue(hogcare_invitation_preview($db, $otherInvite['token']) === null, 'widerrufen keine preview');
expectInviteError(fn() => hogcare_accept_invitation($db, $otherInvite['token'], 'Frisch', 'sicheres-passwort-3', null, $ip), 400, 'widerrufen nicht annehmbar', 'invite_invalid');
expectInviteError(fn() => hogcare_revoke_invitation($db, 1, 1, (int)$otherInvite['id']), 409, 'doppelter widerruf');
// Akteur ohne members.invite (Labor) darf nicht widerrufen; die
// Berechtigungspruefung laeuft in der Widerruf-Transaktion.
$laborInvite = hogcare_create_invitation($db, 1, 1, 'labor-widerruf@example.invalid', ['labor'], null);
expectInviteError(fn() => hogcare_revoke_invitation($db, 3, 1, (int)$laborInvite['id']), 403, 'labor darf nicht widerrufen');
assertTrue(hogcare_invitation_preview($db, $laborInvite['token']) !== null, 'einladung nach unerlaubtem widerruf offen');
hogcare_revoke_invitation($db, 1, 1, (int)$laborInvite['id']);
$expired = hogcare_create_invitation($db, 1, 1, 'alt@example.invalid', ['labor'], null);
$db->exec("UPDATE invitations SET expires_at = datetime('now', '-1 day') WHERE id = " . (int)$expired['id']);
assertTrue(hogcare_invitation_preview($db, $expired['token']) === null, 'abgelaufen keine preview');
expectInviteError(fn() => hogcare_accept_invitation($db, $expired['token'], 'Alt', 'sicheres-passwort-4', null, $ip), 400, 'abgelaufen nicht annehmbar', 'invite_invalid');
$statuses = array_column(hogcare_list_invitations($db, 1, 1), 'status', 'email');
assertTrue($statuses['alt@example.invalid'] === 'expired' && $statuses['frisch@example.invalid'] === 'revoked', 'status abgelaufen/widerrufen');
assertTrue((int)$db->query("SELECT COUNT(*) FROM audit_events WHERE event_type='invite.revoked'")->fetchColumn() >= 2, 'audit invite.revoked');
// Audit enthaelt nie Tokens.
$auditDump = implode(' ', $db->query('SELECT COALESCE(metadata, \'\') FROM audit_events')->fetchAll(PDO::FETCH_COLUMN));
assertTrue(!str_contains($auditDump, $invite2['token']) && !str_contains($auditDump, 'sicheres-passwort'), 'audit ohne secrets');

// Rate-Limit Annahme je IP.
$rateIp = hash('sha256', '10.0.0.9');
for ($i = 0; $i < 30; $i++) {
    expectInviteError(fn() => hogcare_accept_invitation($db, hogcare_token(), 'Rate', 'sicheres-passwort-5', null, $rateIp), 400, 'rate versuch');
}
expectInviteError(fn() => hogcare_accept_invitation($db, hogcare_token(), 'Rate', 'sicheres-passwort-5', null, $rateIp), 429, 'rate limit greift');

// Bestehender Nutzer ohne aktive Mitgliedschaft: Session-Identitaet geht,
// regulaere Session (mit Tenant-Pflicht) nicht.
$db->exec("INSERT INTO users (id,email,password_hash,display_name,is_active) VALUES (99,'ohne@example.invalid',NULL,'Ohne Verein',1)");
$sessionToken = hogcare_token();
$db->prepare('INSERT INTO auth_sessions (user_id, token_hash, csrf_hash, expires_at, last_seen_at) VALUES (99, ?, ?, ?, CURRENT_TIMESTAMP)')
    ->execute([hogcare_token_hash($sessionToken), hogcare_token_hash(hogcare_csrf_token($sessionToken)), gmdate('Y-m-d H:i:s', time() + 86400)]);
$_COOKIE[HOGCARE_SESSION_COOKIE] = $sessionToken;
assertTrue(hogcare_current_session($db) === null, 'ohne verein keine regulaere session');
$identity = hogcare_session_identity($db);
assertTrue($identity !== null && $identity['userId'] === 99, 'identitaet ohne verein');
assertTrue($identity['email'] === 'ohne@example.invalid' && $identity['sessionId'] > 0, 'tenantlose identitaet mit email/session');
$_SERVER['HTTP_X_CSRF_TOKEN'] = $identity['csrfToken'];
hogcare_require_csrf($identity); // Logout einer tenantlosen Sitzung muss per CSRF gehen
unset($_SERVER['HTTP_X_CSRF_TOKEN']);
$ohneInvite = hogcare_create_invitation($db, 1, 1, 'ohne@example.invalid', ['aussenpaeppler'], null);
$result = hogcare_accept_invitation($db, $ohneInvite['token'], '', '', $identity['userId'], $ip);
assertTrue(!$result['isNewUser'] && $result['userId'] === 99, 'ohne verein per link beigetreten');
unset($_COOKIE[HOGCARE_SESSION_COOKIE]);

// Team nach dem Erstellen deaktiviert: Annahme wird abgelehnt und
// komplett zurueckgerollt (kein Konto, keine Mitgliedschaft, Link
// bleibt offen), statt das versprochene Team still wegzulassen.
$db->exec("INSERT INTO teams VALUES (10,1,'Spaeter inaktiv',1)");
$teamInvite = hogcare_create_invitation($db, 1, 1, 'teamweg@example.invalid', ['innenpaeppler'], 10);
$db->exec('UPDATE teams SET is_active = 0 WHERE id = 10');
expectInviteError(fn() => hogcare_accept_invitation($db, $teamInvite['token'], 'Team Weg', 'sicheres-passwort-6', null, $ip), 409, 'inaktives team bei annahme', 'invite_team_inactive');
assertTrue((int)$db->query("SELECT COUNT(*) FROM users WHERE email = 'teamweg@example.invalid'")->fetchColumn() === 0, 'rollback: kein konto angelegt');
$teamRow = $db->query('SELECT accepted_at, revoked_at FROM invitations WHERE id = ' . (int)$teamInvite['id'])->fetch();
assertTrue($teamRow['accepted_at'] === null && $teamRow['revoked_at'] === null, 'einladung bleibt offen');
assertTrue(hogcare_invitation_preview($db, $teamInvite['token']) !== null, 'link nach ablehnung weiter gueltig');
// Nach Reaktivierung geht dieselbe Einladung inklusive Team durch.
$db->exec('UPDATE teams SET is_active = 1 WHERE id = 10');
$result = hogcare_accept_invitation($db, $teamInvite['token'], 'Team Weg', 'sicheres-passwort-6', null, $ip);
assertTrue($result['isNewUser'], 'nach reaktivierung beigetreten');
$joined = $db->prepare('SELECT COUNT(*) FROM team_members tm JOIN tenant_memberships m ON m.id = tm.membership_id WHERE tm.team_id = 10 AND m.user_id = ?');
$joined->execute([$result['userId']]);
assertTrue((int)$joined->fetchColumn() === 1, 'teamzuordnung erfolgt');

// Einladungen dürfen weder eine Deaktivierung umgehen noch nachträglich
// eine inaktive Mitgliedschaft reaktivieren.
$bestandMembership = (int)$db->query('SELECT id FROM tenant_memberships WHERE tenant_id = 1 AND user_id = 5')->fetchColumn();
$reactivateInvite = hogcare_create_invitation($db, 1, 1, 'bestand@example.invalid', ['innenpaeppler'], null);
$db->exec("UPDATE tenant_memberships SET is_active = 0, role_key = 'admin' WHERE id = $bestandMembership");
$db->exec("INSERT OR IGNORE INTO membership_roles VALUES ($bestandMembership, 'admin')");
$db->exec("INSERT OR IGNORE INTO team_members VALUES (1, 1, $bestandMembership, 'member')");
expectInviteError(fn() => hogcare_accept_invitation($db, $reactivateInvite['token'], '', '', 5, $ip), 409, 'inaktives Mitglied nicht reaktivieren', 'membership_inactive');
$inactiveInvite = hogcare_create_invitation($db, 1, 1, 'bestand@example.invalid', ['innenpaeppler'], null);
expectInviteError(fn() => hogcare_accept_invitation($db, $inactiveInvite['token'], '', '', 5, $ip), 409, 'neue Einladung reaktiviert nicht', 'membership_inactive');
assertTrue((int)$db->query("SELECT is_active FROM tenant_memberships WHERE id = $bestandMembership")->fetchColumn() === 0, 'Mitglied bleibt inaktiv');
$db->exec("UPDATE tenant_memberships SET is_active = 1, role_key = 'member' WHERE id = $bestandMembership");
$db->exec("DELETE FROM membership_roles WHERE membership_id = $bestandMembership");
$db->exec("INSERT INTO membership_roles VALUES ($bestandMembership, 'innenpaeppler')");
// Aktive Mitgliedschaft: Einladungsrollen kommen hinzu (Vereinigung).
$unionInvite = hogcare_create_invitation($db, 1, 1, 'bestand@example.invalid', ['labor'], null);
hogcare_accept_invitation($db, $unionInvite['token'], '', '', 5, $ip);
$rolesNow = $db->query("SELECT role_key FROM membership_roles WHERE membership_id = $bestandMembership ORDER BY role_key")->fetchAll(PDO::FETCH_COLUMN);
assertTrue($rolesNow === ['innenpaeppler', 'labor'], 'aktive Mitgliedschaft Rollenvereinigung');
// Historische Einladungen verbergen die Adresse nur im betroffenen Verein.
$otherTenantInvite = hogcare_create_invitation($db, 4, 2, 'bestand@example.invalid', ['labor'], null);
$db->exec("UPDATE tenant_memberships SET is_active = 0, offboard_label = 'Ehemaliges Mitglied #$bestandMembership' WHERE id = $bestandMembership");
$masked = array_values(array_filter(hogcare_list_invitations($db, 1, 1), fn(array $i): bool => $i['id'] === $unionInvite['id']))[0];
$unmasked = array_values(array_filter(hogcare_list_invitations($db, 4, 2), fn(array $i): bool => $i['id'] === $otherTenantInvite['id']))[0];
assertTrue($masked['email'] === null && $unmasked['email'] === 'bestand@example.invalid', 'Einladungsadresse nur im betroffenen Verein verborgen');
$db->exec("UPDATE tenant_memberships SET is_active = 1, offboard_label = NULL WHERE id = $bestandMembership");

// Einladende Berechtigung wird bei Vorschau/Annahme erneut geprueft:
// Leitung laedt als Stationsleitung ein, wird dann demoted und
// deaktiviert -> Link wirkt ungueltig bzw. 409, bleibt aber offen.
$demoteInvite = hogcare_create_invitation($db, 2, 1, 'demote@example.invalid', ['stationsleitung'], null);
$db->exec("DELETE FROM membership_roles WHERE membership_id = 2");
$db->exec("INSERT INTO membership_roles VALUES (2, 'labor')");
assertTrue(hogcare_invitation_preview($db, $demoteInvite['token']) === null, 'demoted einlader keine preview');
expectInviteError(fn() => hogcare_accept_invitation($db, $demoteInvite['token'], 'Demote', 'sicheres-passwort-7', null, $ip), 409, 'demoted einlader annahme abgelehnt', 'invite_inviter_unauthorized');
$db->exec("DELETE FROM membership_roles WHERE membership_id = 2");
$db->exec("INSERT INTO membership_roles VALUES (2, 'stationsleitung')");
$db->exec('UPDATE tenant_memberships SET is_active = 0 WHERE id = 2');
assertTrue(hogcare_invitation_preview($db, $demoteInvite['token']) === null, 'deaktivierter einlader keine preview');
expectInviteError(fn() => hogcare_accept_invitation($db, $demoteInvite['token'], 'Demote', 'sicheres-passwort-7', null, $ip), 409, 'deaktivierter einlader annahme abgelehnt', 'invite_inviter_unauthorized');
$demoteRow = $db->query('SELECT accepted_at, revoked_at FROM invitations WHERE id = ' . (int)$demoteInvite['id'])->fetch();
assertTrue($demoteRow['accepted_at'] === null && $demoteRow['revoked_at'] === null, 'einladung nach ablehnung offen');
assertTrue((int)$db->query("SELECT COUNT(*) FROM users WHERE email = 'demote@example.invalid'")->fetchColumn() === 0, 'rollback kein konto bei einlader-409');
// Berechtigung wiederhergestellt: derselbe Link geht durch.
$db->exec('UPDATE tenant_memberships SET is_active = 1 WHERE id = 2');
assertTrue(hogcare_invitation_preview($db, $demoteInvite['token']) !== null, 'preview nach wiederherstellung');
$result = hogcare_accept_invitation($db, $demoteInvite['token'], 'Demote', 'sicheres-passwort-7', null, $ip);
assertTrue($result['isNewUser'], 'annahme nach wiederherstellung');

// Rate-Limit: 409 (Login noetig) bei gueltigem Token sperrt nicht aus.
$rate409Invite = hogcare_create_invitation($db, 1, 1, 'bestand@example.invalid', ['tierarzt'], null);
for ($i = 0; $i < 11; $i++) {
    expectInviteError(fn() => hogcare_accept_invitation($db, $rate409Invite['token'], '', '', null, $ip), 409, '409 versuch zaehlt nicht', 'existing_user_login_required');
}
$failedForToken = $db->prepare('SELECT COUNT(*) FROM invitation_attempts WHERE token_hash = ? AND success = 0');
$failedForToken->execute([hash('sha256', $rate409Invite['token'])]);
assertTrue((int)$failedForToken->fetchColumn() === 0, 'keine fehlversuche durch 409');
$result = hogcare_accept_invitation($db, $rate409Invite['token'], '', '', 5, $ip);
assertTrue(!$result['isNewUser'], 'annahme nach 11x 409 ohne sperre');

// Session-Rotation bei bestehendem Nutzer: alte Sitzung widerrufen,
// neue Sitzung + neues CSRF-Token.
$oldSessionToken = hogcare_token();
$db->prepare('INSERT INTO auth_sessions (user_id, token_hash, csrf_hash, expires_at, last_seen_at) VALUES (5, ?, ?, ?, CURRENT_TIMESTAMP)')
    ->execute([hogcare_token_hash($oldSessionToken), hogcare_token_hash(hogcare_csrf_token($oldSessionToken)), gmdate('Y-m-d H:i:s', time() + 86400)]);
$_COOKIE[HOGCARE_SESSION_COOKIE] = $oldSessionToken;
$newCsrf = hogcare_rotate_session($db, 5);
assertTrue($newCsrf !== hogcare_csrf_token($oldSessionToken), 'csrf rotiert');
$oldRow = $db->prepare('SELECT revoked_at FROM auth_sessions WHERE token_hash = ?');
$oldRow->execute([hogcare_token_hash($oldSessionToken)]);
assertTrue($oldRow->fetchColumn() !== null, 'alte session widerrufen');
assertTrue(hogcare_session_identity($db) === null, 'alte session ungueltig');
assertTrue((int)$db->query('SELECT COUNT(*) FROM auth_sessions WHERE user_id = 5 AND revoked_at IS NULL')->fetchColumn() === 1, 'genau eine neue aktive session');
unset($_COOKIE[HOGCARE_SESSION_COOKIE]);

// Bestandskonto mit Grossschreibung (z. B. Bootstrap), Einladung
// normalisiert: Backend erkennt dasselbe Konto (kein Duplikat, kein
// Takeover ohne Login, Annahme eingeloggt mit genau diesem Konto).
$mixedHash = password_hash('gemischtes-passwort', PASSWORD_ARGON2ID);
$db->prepare("INSERT INTO users (id,email,password_hash,display_name,is_active) VALUES (1000,'Gemischt@Example.INVALID',?,'Gemischt',1)")->execute([$mixedHash]);
$db->exec("INSERT INTO tenant_memberships (tenant_id,user_id,role_key,is_active) VALUES (2,1000,'member',1)");
$db->exec("INSERT INTO membership_roles SELECT id,'innenpaeppler' FROM tenant_memberships WHERE user_id = 1000");
$mixedInvite = hogcare_create_invitation($db, 1, 1, '  GEMISCHT@example.invalid ', ['labor'], null);
assertTrue(hogcare_invitation_preview($db, $mixedInvite['token'])['email'] === 'gemischt@example.invalid', 'preview email normalisiert');
expectInviteError(fn() => hogcare_accept_invitation($db, $mixedInvite['token'], 'Uebernahme', 'neues-passwort-123', null, $ip), 409, 'gemischt ohne login', 'existing_user_login_required');
expectInviteError(fn() => hogcare_accept_invitation($db, $mixedInvite['token'], '', '', 1, $ip), 409, 'gemischt fremde session', 'existing_user_login_required');
$result = hogcare_accept_invitation($db, $mixedInvite['token'], 'Ignoriert', 'ignoriertes-passwort', 1000, $ip);
assertTrue(!$result['isNewUser'] && $result['userId'] === 1000, 'gemischt eingeloggt beigetreten');
assertTrue((int)$db->query("SELECT COUNT(*) FROM users WHERE LOWER(email) = 'gemischt@example.invalid'")->fetchColumn() === 1, 'kein duplikat-konto');
$mixedRow = $db->query('SELECT email, password_hash, display_name FROM users WHERE id = 1000')->fetch();
assertTrue($mixedRow['email'] === 'Gemischt@Example.INVALID' && $mixedRow['password_hash'] === $mixedHash && $mixedRow['display_name'] === 'Gemischt', 'bestand gemischt unveraendert');

// Endgueltig verabschiedet + per Legacy-App reaktiviert: Einladung
// darf keine Rollen zurueckgeben.
$offboardInvite = hogcare_create_invitation($db, 1, 1, 'bestand@example.invalid', ['admin'], null);
$db->exec("UPDATE tenant_memberships SET is_active = 1, offboarded_at = CURRENT_TIMESTAMP, offboard_label = 'Ehemaliges Mitglied #$bestandMembership' WHERE id = $bestandMembership");
expectInviteError(fn() => hogcare_accept_invitation($db, $offboardInvite['token'], '', '', 5, $ip), 409, 'offboarded mitglied keine rollen per einladung', 'membership_offboarded');
assertTrue((int)$db->query("SELECT COUNT(*) FROM membership_roles WHERE membership_id = $bestandMembership AND role_key = 'admin'")->fetchColumn() === 0, 'keine admin-rolle zurueck');
$db->exec("UPDATE tenant_memberships SET offboarded_at = NULL, offboard_label = NULL WHERE id = $bestandMembership");
echo "invitation tests ok\n";
