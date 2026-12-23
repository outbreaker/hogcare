<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/bootstrap.php';
function assertTrue(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }

// Migration 008: 007 ist durch offenen Einladungs-PR belegt, additiv,
// append-only per Trigger, FKs auf Verein/Akteur.
$m = file_get_contents(__DIR__ . '/../database/migrations/008_audit_events.sql');
assertTrue(str_contains($m, 'CREATE TABLE IF NOT EXISTS audit_events'), '008 idempotent create');
assertTrue(str_contains($m, 'BEFORE UPDATE ON audit_events') && str_contains($m, 'BEFORE DELETE ON audit_events'), '008 append-only triggers');
assertTrue(str_contains($m, 'DROP TRIGGER IF EXISTS trg_audit_events_no_update'), '008 trigger rerunnable');
assertTrue(str_contains($m, 'REFERENCES tenants(id)') && str_contains($m, 'REFERENCES users(id)'), '008 tenant/actor FKs');
assertTrue(!file_exists(__DIR__ . '/../database/migrations/007_audit_events.sql'), 'no 007 collision');

// Anbindung an bestehende kritische Aktionen, ohne PII-Felder.
$login = file_get_contents(__DIR__ . '/../public/api/login.php');
$logout = file_get_contents(__DIR__ . '/../public/api/logout.php');
assertTrue(str_contains($login, "'auth.login_success'") && str_contains($login, 'beginTransaction'), 'login audited atomically');
assertTrue(str_contains($logout, "'auth.logout'") && str_contains($logout, 'beginTransaction'), 'logout audited atomically');

// Bereinigung: Secrets/PII/Freitext fallen raus, Codes/Zahlen bleiben.
$clean = hogcare_audit_sanitize_metadata([
    'tenant_count' => 2,
    'status' => 'active',
    'password' => 'geheim',
    'session_token' => 'abc',
    'email' => 'demo@example.invalid',
    'display_name' => 'Demo Person',
    'finder_name' => 'Demo Finder',
    'note' => 'Freitext mit Leerzeichen',
    'nested' => ['role' => 'admin', 'csrf_token' => 'x'],
]);
assertTrue($clean === ['tenant_count' => 2, 'status' => 'active', 'nested' => ['role' => 'admin']], 'metadata sanitized: ' . json_encode($clean));

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { echo "audit tests ok (sqlite skipped)\n"; exit(0); }
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE audit_events (id INTEGER PRIMARY KEY, tenant_id INTEGER, actor_user_id INTEGER, action TEXT, entity_type TEXT, entity_id TEXT, metadata TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$id = hogcare_audit_log($db, 1, 7, 'auth.login_success', 'user', 7, ['tenant_count' => 1, 'email' => 'demo@example.invalid']);
$row = $db->query('SELECT * FROM audit_events')->fetch();
assertTrue($id === 1 && $row['action'] === 'auth.login_success' && (int)$row['actor_user_id'] === 7, 'audit row written');
assertTrue(json_decode($row['metadata'], true) === ['tenant_count' => 1], 'no PII in stored metadata');
$id2 = hogcare_audit_log($db, null, null, 'system.bootstrap', 'tenant', null);
assertTrue($id2 === 2 && $db->query('SELECT metadata FROM audit_events WHERE id = 2')->fetchColumn() === null, 'system event without actor/metadata');
foreach ([['Bad Action', 'user', 1], ['auth.login_success', 'User!', 1], ['auth.login_success', 'user', 'a b']] as [$a, $e, $eid]) {
    $threw = false;
    try { hogcare_audit_log($db, 1, 7, $a, $e, $eid); } catch (InvalidArgumentException) { $threw = true; }
    assertTrue($threw, "invalid audit input rejected: $a/$e");
}
assertTrue((int)$db->query('SELECT COUNT(*) FROM audit_events')->fetchColumn() === 2, 'invalid input wrote nothing');
echo "audit tests ok\n";
