<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/members-lib.php';
function check(bool $v, string $m): void { if (!$v) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { echo "password reset tests skipped\n"; exit(0); }
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec("CREATE TABLE tenants(id INTEGER PRIMARY KEY); CREATE TABLE users(id INTEGER PRIMARY KEY,email TEXT,display_name TEXT,password_hash TEXT,is_active INTEGER,memberships_disabled INTEGER DEFAULT 0);
CREATE TABLE tenant_memberships(id INTEGER PRIMARY KEY,tenant_id INTEGER,user_id INTEGER,role_key TEXT,is_active INTEGER,offboarded_at TEXT,offboard_label TEXT);
CREATE TABLE membership_roles(membership_id INTEGER,role_key TEXT); CREATE TABLE auth_sessions(id INTEGER PRIMARY KEY,user_id INTEGER,revoked_at TEXT);
CREATE TABLE login_attempts(id INTEGER PRIMARY KEY AUTOINCREMENT,email_hash TEXT,ip_hash TEXT,success INTEGER,created_at TEXT DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE password_resets(id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER,tenant_id INTEGER,requested_by_user_id INTEGER,source TEXT,token_hash TEXT UNIQUE,expires_at TEXT,used_at TEXT,revoked_at TEXT,created_at TEXT DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE audit_events(id INTEGER PRIMARY KEY AUTOINCREMENT,tenant_id INTEGER,actor_user_id INTEGER,action TEXT,event_type TEXT,entity_type TEXT,entity_id TEXT,metadata TEXT);
INSERT INTO tenants VALUES(1),(2); INSERT INTO users VALUES(1,'admin@example.invalid','A','x',1,0),(2,'user@example.invalid','U','x',1,0),(3,'lead@example.invalid','L','x',1,0);
INSERT INTO tenant_memberships VALUES(1,1,1,'admin',1,NULL,NULL),(2,1,2,'labor',1,NULL,NULL),(3,1,3,'stationsleitung',1,NULL,NULL),(4,2,2,'labor',1,NULL,NULL);
INSERT INTO membership_roles VALUES(1,'admin'),(2,'labor'),(3,'stationsleitung'),(4,'labor');
INSERT INTO auth_sessions VALUES(1,2,NULL);");
check(hogcare_request_password_reset($db, 'missing@example.invalid', '127.0.0.1') === null, 'unknown generic');
$token = hogcare_request_password_reset($db, 'user@example.invalid', '127.0.0.1');
check(is_string($token) && strlen($token) >= 40, 'token');
check($db->query('SELECT token_hash FROM password_resets')->fetchColumn() !== $token, 'hash only');
check(!hogcare_redeem_password_reset($db, $token, 'short'), 'short password');
check(hogcare_redeem_password_reset($db, $token, 'new-password-123'), 'redeem');
check(password_verify('new-password-123', (string)$db->query('SELECT password_hash FROM users WHERE id=2')->fetchColumn()), 'password set');
check($db->query('SELECT revoked_at FROM auth_sessions WHERE id=1')->fetchColumn() !== null, 'sessions revoked');
check(!hogcare_redeem_password_reset($db, $token, 'another-password-123'), 'one time');
try { hogcare_members_password_reset_link($db, 3, 1, 1); check(false, 'lead cannot reset admin'); } catch (HogcareMembersException $e) { check($e->status === 403, 'admin protected'); }
try { hogcare_members_password_reset_link($db, 1, 1, 4); check(false, 'cross tenant'); } catch (HogcareMembersException $e) { check($e->status === 404, 'cross tenant 404'); }
try { hogcare_members_password_reset_link($db, 1, 1, 2); check(false, 'multi tenant global'); } catch (HogcareMembersException $e) { check($e->status === 403, 'multi tenant 403'); }
$db->exec("INSERT INTO users VALUES(4,'only@example.invalid','O','x',1,0); INSERT INTO tenant_memberships VALUES(5,1,4,'labor',1,NULL,NULL); INSERT INTO membership_roles VALUES(5,'labor')");
$adminToken = hogcare_members_password_reset_link($db, 1, 1, 5);
$db->exec("INSERT INTO tenant_memberships VALUES(6,2,4,'labor',1,NULL,NULL)");
check(!hogcare_redeem_password_reset($db, $adminToken, 'admin-reset-12345'), 'admin link nach fremder mitgliedschaft ungueltig');
$db->exec("UPDATE tenant_memberships SET is_active=0 WHERE id=6");
$adminToken2 = hogcare_members_password_reset_link($db, 1, 1, 5);
check(hogcare_redeem_password_reset($db, $adminToken2, 'admin-reset-12345'), 'admin link redeem');
// 5 Events: Selbst-Anfrage + Selbst-Einloesung + 2x Admin-Link +
// Admin-Einloesung; die abgelehnte Cross-Tenant-Einloesung schreibt keins.
check((int)$db->query("SELECT COUNT(*) FROM audit_events WHERE action LIKE 'auth.password_reset%'")->fetchColumn() === 5, 'audit');
$membersLib = file_get_contents(__DIR__ . '/../public/api/members-lib.php');
$resetFn = substr($membersLib, strpos($membersLib, 'function hogcare_members_password_reset_link'));
check(strpos($resetFn, 'FROM tenants WHERE id = ?') < strpos($resetFn, 'hogcare_members_actor'), 'tenant lock before actor/target locks');
$authLib = file_get_contents(__DIR__ . '/../public/api/auth-lib.php');
$redeemFn = substr($authLib, strpos($authLib, 'function hogcare_redeem_password_reset'));
check(strpos($redeemFn, 'SELECT id FROM users WHERE id = ?') < strpos($redeemFn, 'FROM password_resets r JOIN users'), 'user lock before reset row lock');
// Login-Race (Copilot #123): verifizierter alter Hash darf nach
// Reset keine Session mehr erzeugen; aktueller Hash geht.
$db->exec('ALTER TABLE users ADD COLUMN last_login_at TEXT');
$db->exec('ALTER TABLE auth_sessions ADD COLUMN token_hash TEXT');
$db->exec('ALTER TABLE auth_sessions ADD COLUMN csrf_hash TEXT');
$db->exec('ALTER TABLE auth_sessions ADD COLUMN expires_at TEXT');
$db->exec('ALTER TABLE auth_sessions ADD COLUMN last_seen_at TEXT');
$currentHash = (string)$db->query('SELECT password_hash FROM users WHERE id=2')->fetchColumn();
$attempt = hogcare_reserve_login_attempt($db, hash('sha256', 'race@example.invalid'), hash('sha256', '127.0.0.1'));
check($attempt !== null && !hogcare_complete_login($db, 2, $attempt, hogcare_token(), time() + 86400, 1, 'stale-old-hash'), 'stale verified hash creates no session');
check((int)$db->query('SELECT COUNT(*) FROM auth_sessions WHERE user_id=2 AND token_hash IS NOT NULL')->fetchColumn() === 0, 'no session row for stale hash');
$attempt2 = hogcare_reserve_login_attempt($db, hash('sha256', 'race2@example.invalid'), hash('sha256', '127.0.0.1'));
check($attempt2 !== null && hogcare_complete_login($db, 2, $attempt2, hogcare_token(), time() + 86400, 1, $currentHash), 'current hash completes login');
$loginPhp = file_get_contents(__DIR__ . '/../public/api/login.php');
check(str_contains($loginPhp, 'count($payload[\'tenants\']), $hash, $rehashHash'), 'login passes verified hash');
check(!str_contains($loginPhp, 'UPDATE users SET password_hash'), 'no unconditional rehash update in login');
$resetPhp = file_get_contents(__DIR__ . '/../public/api/password-reset.php');
check(str_contains($resetPhp, 'hogcare_send_password_reset_mail($email, $message)'), 'mail sent also without fastcgi');
check(str_contains($resetPhp, 'register_shutdown_function'), 'mail after response under fpm');
// Ohne FPM: Antwort vollstaendig ausliefern (Content-Length +
// Connection: close + Flush), erst danach senden, damit mail()-
// Latenz keine Konten verraet (Copilot #173).
check(str_contains($resetPhp, "header('Connection: close')") && str_contains($resetPhp, 'ignore_user_abort(true)'), 'mail after flushed response without fpm');
check(strpos($resetPhp, 'flush();') < strrpos($resetPhp, 'hogcare_send_password_reset_mail($email, $message)'), 'flush before non-fpm mail send');
// Mail-Link-Bildung (#122): nur kanonische HTTPS-URL + gueltiger
// Absender; sonst null (kein Versand, Admin-Link-Fallback).
check(hogcare_password_reset_mail_url('noreply@example.invalid', 'https://example.invalid/', 'tok en') === 'https://example.invalid/#reset=tok%20en', 'mail url https');
check(hogcare_password_reset_mail_url('noreply@example.invalid', 'https://example.invalid/pr-1', 'abc') === 'https://example.invalid/pr-1/#reset=abc', 'mail url path');
check(hogcare_password_reset_mail_url(null, 'https://example.invalid', 'abc') === null, 'mail url no from');
check(hogcare_password_reset_mail_url('noreply@example.invalid', null, 'abc') === null, 'mail url no public url');
check(hogcare_password_reset_mail_url('keine-mail', 'https://example.invalid', 'abc') === null, 'mail url invalid from');
check(hogcare_password_reset_mail_url('noreply@example.invalid', 'http://example.invalid', 'abc') === null, 'mail url http remote');
check(hogcare_password_reset_mail_url('noreply@example.invalid', 'http://localhost:8080', 'abc') === 'http://localhost:8080/#reset=abc', 'mail url http local');
check(hogcare_password_reset_mail_url('noreply@example.invalid', 'http://[::1]:8080', 'abc') === 'http://[::1]:8080/#reset=abc', 'mail url http ipv6 local');
check(hogcare_password_reset_mail_url('noreply@example.invalid', 'http://[::1]', 'abc') === 'http://[::1]/#reset=abc', 'mail url http ipv6 local no port');
check(hogcare_password_reset_mail_url('noreply@example.invalid', 'http://[2001:db8::1]', 'abc') === null, 'mail url http ipv6 remote');
check(hogcare_password_reset_mail_url('noreply@example.invalid', 'https://exa mple.invalid', 'abc') === null, 'mail url space');
check(hogcare_password_reset_mail_url('noreply@example.invalid', "https://example.invalid/\t", 'abc') === null, 'mail url tab');
check(hogcare_password_reset_mail_url('noreply@example.invalid', "https://example.invalid/\n", 'abc') === null, 'mail url newline');
check(hogcare_password_reset_mail_url('noreply@example.invalid', "https://example.invalid/\r\nX: y", 'abc') === null, 'mail url crlf');
check(hogcare_password_reset_mail_url('noreply@example.invalid', "https://example.invalid/\x01", 'abc') === null, 'mail url control');
check(hogcare_password_reset_mail_url('noreply@example.invalid', ' https://example.invalid', 'abc') === null, 'mail url leading space');
check(hogcare_password_reset_mail_url('noreply@example.invalid', 'https://user:pass@example.invalid', 'abc') === null, 'mail url credentials');
check(hogcare_password_reset_mail_url('noreply@example.invalid', 'https://example.invalid/?x=1', 'abc') === null, 'mail url query');
check(hogcare_password_reset_mail_url('noreply@example.invalid', 'https://example.invalid/#frag', 'abc') === null, 'mail url fragment');
check(hogcare_password_reset_mail_url('noreply@example.invalid', 'https://example.invalid\\@evil.invalid', 'abc') === null, 'mail url backslash host confusion');
check(hogcare_password_reset_mail_url('noreply@example.invalid', 'https://\\evil.invalid', 'abc') === null, 'mail url backslash host');
check(hogcare_password_reset_mail_url('noreply@example.invalid', 'https://exa\\mple.invalid', 'abc') === null, 'mail url backslash in host');
check(hogcare_password_reset_mail_url('noreply@example.invalid', 'https://example.invalid/path\\x', 'abc') === null, 'mail url backslash path');
check(hogcare_password_reset_mail_url('   ', 'https://example.invalid', 'abc') === null, 'mail url whitespace-only from');
check(hogcare_password_reset_mail_url('noreply@example.invalid', '   ', 'abc') === null, 'mail url whitespace-only public url');
// From-Header mit optionalem Absendernamen (#122).
check(hogcare_mail_from_header('noreply@example.invalid', null) === 'noreply@example.invalid', 'from header no name');
check(hogcare_mail_from_header('noreply@example.invalid', '  ') === 'noreply@example.invalid', 'from header blank name');
check(hogcare_mail_from_header('noreply@example.invalid', 'HogCare Demo e.V.') === 'HogCare Demo e.V. <noreply@example.invalid>', 'from header plain name');
check(hogcare_mail_from_header('noreply@example.invalid', 'Igelstation Übung') === '=?UTF-8?B?' . base64_encode('Igelstation Übung') . '?= <noreply@example.invalid>', 'from header umlaut encoded');
check(hogcare_mail_from_header('noreply@example.invalid', 'Demo, e.V.') === '=?UTF-8?B?' . base64_encode('Demo, e.V.') . '?= <noreply@example.invalid>', 'from header comma encoded');
check(hogcare_mail_from_header('noreply@example.invalid', "Boese\r\nBcc: x@example.invalid") === null, 'from header crlf rejected');
check(hogcare_mail_from_header('noreply@example.invalid', "HogCare\r\n") === null, 'from header trailing crlf rejected');
check(hogcare_mail_from_header('noreply@example.invalid', "\r\nHogCare") === null, 'from header leading crlf rejected');
// RFC 2047: Jedes Encoded-Word hoechstens 75 Zeichen, auch bei
// langem Umlaut-Namen; dekodiert muss der Name erhalten bleiben.
$longName = str_repeat('ä', 50);
$longHeader = hogcare_mail_from_header('noreply@example.invalid', $longName);
check(is_string($longHeader) && str_ends_with($longHeader, ' <noreply@example.invalid>'), 'from header long umlaut name');
preg_match_all('/=\?UTF-8\?B\?([A-Za-z0-9+\/=]+)\?=/', (string)$longHeader, $encodedWords);
check(count($encodedWords[0]) > 1, 'from header long name split into encoded words');
$decodedName = '';
foreach ($encodedWords[0] as $i => $word) {
    check(strlen($word) <= 75, 'encoded word at most 75 chars');
    $decodedName .= base64_decode($encodedWords[1][$i], true);
}
check($decodedName === $longName, 'from header long name roundtrip');
check(hogcare_mail_from_header('noreply@example.invalid', "HogCare\xC3\x28") === null, 'from header invalid utf8 rejected');
check(hogcare_mail_from_header('noreply@example.invalid', 'Name <x@example.invalid>') === null, 'from header angle brackets rejected');
check(hogcare_mail_from_header('noreply@example.invalid', str_repeat('a', 101)) === null, 'from header too long');
check(hogcare_mail_from_header('keine-mail', 'HogCare') === null, 'from header invalid address');
check(hogcare_mail_from_header(null, 'HogCare') === null, 'from header no address');
$message = hogcare_password_reset_mail_message('noreply@example.invalid', 'HogCare Demo e.V.', 'https://example.invalid/pr-1/', 'abc');
check(is_array($message), 'mail message built');
check($message['subject'] === '=?UTF-8?B?' . base64_encode('HogCare: Passwort zurücksetzen') . '?=', 'mail subject rfc2047');
check(str_contains($message['headers'], 'From: HogCare Demo e.V. <noreply@example.invalid>'), 'mail message from header');
check($message['envelope'] === 'noreply@example.invalid', 'mail envelope is sender');
check(str_contains($message['body'], 'https://example.invalid/pr-1/#reset=abc'), 'mail body reset url');
check(hogcare_password_reset_mail_message(null, null, 'https://example.invalid', 'abc') === null, 'mail message no config');
check(hogcare_password_reset_mail_message('noreply@example.invalid', null, null, 'abc') === null, 'mail message no url');
$healthPhp = file_get_contents(__DIR__ . '/../public/api/health.php');
check(str_contains($healthPhp, "'mailFromSet'") && !str_contains($healthPhp, "runtime['HOGCARE_MAIL_FROM'] ."), 'health mail booleans only');
// Health nutzt dieselbe Config-Suche wie bootstrap.php inkl.
// HOGCARE_CONFIG, sonst meldet sie bei gesetztem Pfad falsch false.
check(str_contains($healthPhp, "getenv('HOGCARE_CONFIG')"), 'health honors HOGCARE_CONFIG');
echo "password reset tests ok\n";
