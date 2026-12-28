<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/statistics-settings-lib.php';
require_once __DIR__ . '/../public/api/statistics-lib.php';
function assertTrue(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }
function expectSettingsStatus(callable $fn, int $status, string $m): void {
    try { $fn(); } catch (HogcareStatisticsSettingsException $e) {
        assertTrue($e->status === $status, $m . ' status ' . $e->status);
        return;
    }
    assertTrue(false, $m . ' keine Exception');
}
function expectStatisticsStatus(callable $fn, int $status, string $m): void {
    try { $fn(); } catch (HogcareStatisticsException $e) {
        assertTrue($e->status === $status, $m . ' status ' . $e->status);
        return;
    }
    assertTrue(false, $m . ' keine Exception');
}

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { echo "statistics settings tests ok (sqlite skipped)\n"; exit(0); }
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT, name TEXT)');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, display_name TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, role_key TEXT, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT, mobile_nav_order TEXT)');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)');
$db->exec('CREATE TABLE stations (id INTEGER PRIMARY KEY, tenant_id INTEGER, slug TEXT, name TEXT, code TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE teams (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE team_members (team_id INTEGER, membership_id INTEGER, team_role TEXT)');
$db->exec('CREATE TABLE tenant_statistics_settings (tenant_id INTEGER PRIMARY KEY, roles_json TEXT, updated_by_membership_id INTEGER)');
$db->exec('CREATE TABLE audit_events (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER, actor_user_id INTEGER, action TEXT, event_type TEXT, entity_type TEXT, entity_id TEXT, metadata TEXT)');
$db->exec("INSERT INTO tenants VALUES (1,'demo-ev','Demo e.V.'),(2,'demo-zwei','Demo Zwei')");
$roleUsers = [
    1 => ['admin'], 2 => ['stationsleitung'], 3 => ['stationspersonal'],
    4 => ['innenpaeppler'], 5 => ['aussenpaeppler'], 6 => ['labor'],
    7 => ['tierarzt'], 8 => ['labor', 'stationspersonal'],
];
foreach ($roleUsers as $userId => $roles) {
    $db->exec("INSERT INTO users VALUES ($userId,'u$userId@example.invalid','Demo $userId',1)");
    $db->exec("INSERT INTO tenant_memberships VALUES ($userId,1,$userId,'member',1,NULL,NULL,NULL)");
    foreach ($roles as $role) {
        $db->exec("INSERT INTO membership_roles VALUES ($userId,'$role')");
    }
}
$db->exec("INSERT INTO users VALUES (9,'u9@example.invalid','Demo 9',1)");
$db->exec("INSERT INTO tenant_memberships VALUES (9,2,9,'member',1,NULL,NULL,NULL)");
$db->exec("INSERT INTO membership_roles VALUES (9,'admin')");

// Default ohne Zeile: nur Admin + Stationsleitung, alle anderen 403.
assertTrue(hogcare_statistics_allowed_roles($db, 1) === ['admin', 'stationsleitung'], 'default rollen');
hogcare_statistics_actor($db, 1, 1);
hogcare_statistics_actor($db, 2, 1);
foreach ([3, 4, 5, 6, 7, 8] as $userId) {
    expectStatisticsStatus(fn() => hogcare_statistics_actor($db, $userId, 1), 403, "default user $userId 403");
}
expectStatisticsStatus(fn() => hogcare_statistics_actor($db, 1, 2), 404, 'cross tenant 404');
assertTrue(hogcare_can($db, 2, 1, 'statistics.view'), 'can leitung default');
assertTrue(!hogcare_can($db, 3, 1, 'statistics.view'), 'can personal default nicht');
assertTrue(!hogcare_can($db, 6, 1, 'statistics.view'), 'can labor default nicht');

// Konfiguration nur Admin: Stationsleitung/Labor 403, fremder Admin 404.
expectSettingsStatus(fn() => hogcare_statistics_settings_actor($db, 2, 1), 403, 'stationsleitung 403');
expectSettingsStatus(fn() => hogcare_statistics_settings_actor($db, 6, 1), 403, 'labor settings 403');
expectSettingsStatus(fn() => hogcare_statistics_settings_actor($db, 9, 1), 404, 'fremder admin 404');
expectSettingsStatus(fn() => hogcare_statistics_settings_actor($db, 1, 2), 404, 'admin cross tenant 404');
$admin = hogcare_statistics_settings_actor($db, 1, 1);
$get = hogcare_statistics_settings_get($db, $admin);
assertTrue($get['roles'] === ['admin', 'stationsleitung'] && $get['isDefault'] === true, 'get default');
assertTrue(count($get['availableRoles']) === 7, 'alle rollen auswaehlbar');

// Stationspersonal + Labor freischalten, Stationsleitung abschalten.
// Admin fehlt in der Liste und darf trotzdem (kein Aussperren).
$saved = hogcare_statistics_settings_update($db, $admin, ['roles' => ['labor', 'stationspersonal']]);
assertTrue($saved['changed'] === true, 'speichern changed');
assertTrue($saved['roles'] === ['admin', 'stationspersonal', 'labor'], 'admin ergaenzt, reihenfolge');
hogcare_statistics_actor($db, 1, 1);
hogcare_statistics_actor($db, 3, 1);
hogcare_statistics_actor($db, 6, 1);
hogcare_statistics_actor($db, 8, 1);
expectStatisticsStatus(fn() => hogcare_statistics_actor($db, 2, 1), 403, 'leitung abgeschaltet 403');
expectStatisticsStatus(fn() => hogcare_statistics_actor($db, 7, 1), 403, 'tierarzt weiter 403');
assertTrue(hogcare_can($db, 6, 1, 'statistics.view'), 'can labor freigeschaltet');
assertTrue(!hogcare_can($db, 6, 1, 'finder.view'), 'labor nie finder.view');
assertTrue(!hogcare_can($db, 6, 1, 'export.run'), 'labor kein export durch statistik');
// Payload (Navigation) folgt derselben Konfiguration.
$payload = hogcare_user_payload($db, ['id' => 6, 'email' => 'u6@example.invalid', 'display_name' => 'Demo 6']);
assertTrue(in_array('statistics.view', $payload['tenants'][0]['permissions'], true), 'payload labor statistik');
$payload = hogcare_user_payload($db, ['id' => 2, 'email' => 'u2@example.invalid', 'display_name' => 'Demo 2']);
assertTrue(!in_array('statistics.view', $payload['tenants'][0]['permissions'], true), 'payload leitung ohne statistik');
// Audit: alte/neue Rollenliste, keine PII.
$audit = $db->query("SELECT metadata FROM audit_events WHERE action = 'statistics.settings_updated' ORDER BY id DESC LIMIT 1")->fetchColumn();
assertTrue(is_string($audit) && str_contains($audit, 'previous_roles') && str_contains($audit, 'stationsleitung')
    && str_contains($audit, 'labor') && !str_contains($audit, 'Demo'), 'audit rollen ohne pii');

// Unveraendert speichern: kein neues Audit.
$again = hogcare_statistics_settings_update($db, $admin, ['roles' => ['stationspersonal', 'labor', 'admin']]);
assertTrue($again['changed'] === false, 'unveraendert changed false');
assertTrue((int)$db->query("SELECT COUNT(*) FROM audit_events WHERE action = 'statistics.settings_updated'")->fetchColumn() === 1, 'kein audit ohne aenderung');

// Unbekannte/ungueltige Rollen 422 ohne Teiländerung.
expectSettingsStatus(fn() => hogcare_statistics_settings_update($db, $admin, ['roles' => ['gibtsnicht']]), 422, 'unbekannte rolle 422');
expectSettingsStatus(fn() => hogcare_statistics_settings_update($db, $admin, ['roles' => 'labor']), 422, 'keine liste 422');
expectSettingsStatus(fn() => hogcare_statistics_settings_update($db, $admin, ['roles' => [42]]), 422, 'kein string 422');
assertTrue(hogcare_statistics_allowed_roles($db, 1) === ['admin', 'stationspersonal', 'labor'], 'keine teilaenderung nach 422');

// Mehrfachrollen-Union: nur Stationspersonal erlaubt, Labor+Personal darf.
hogcare_statistics_settings_update($db, $admin, ['roles' => ['stationspersonal']]);
hogcare_statistics_actor($db, 8, 1);
expectStatisticsStatus(fn() => hogcare_statistics_actor($db, 6, 1), 403, 'labor allein wieder 403');

// Leere Liste: nur Admin, niemand sonst.
hogcare_statistics_settings_update($db, $admin, ['roles' => []]);
hogcare_statistics_actor($db, 1, 1);
expectStatisticsStatus(fn() => hogcare_statistics_actor($db, 2, 1), 403, 'leer leitung 403');

// Reset auf Default, danach Reset ohne Aenderung.
$reset = hogcare_statistics_settings_update($db, $admin, ['reset' => true]);
assertTrue($reset['changed'] === true && $reset['roles'] === ['admin', 'stationsleitung'] && $reset['isDefault'] === true, 'reset default');
hogcare_statistics_actor($db, 2, 1);
expectStatisticsStatus(fn() => hogcare_statistics_actor($db, 3, 1), 403, 'reset personal 403');
$resetAgain = hogcare_statistics_settings_update($db, $admin, ['reset' => true]);
assertTrue($resetAgain['changed'] === false, 'reset ohne zeile changed false');

// Kaputte gespeicherte Daten: Default, Admin behaelt Zugriff.
$db->exec("INSERT INTO tenant_statistics_settings VALUES (1,'kein-json',1)");
assertTrue(hogcare_statistics_allowed_roles($db, 1) === ['admin', 'stationsleitung'], 'kaputt default');
hogcare_statistics_actor($db, 1, 1);
hogcare_statistics_actor($db, 2, 1);
expectStatisticsStatus(fn() => hogcare_statistics_actor($db, 3, 1), 403, 'kaputt personal 403');
$db->exec("UPDATE tenant_statistics_settings SET roles_json = '[\"gibtsnicht\",\"tierarzt\"]' WHERE tenant_id = 1");
assertTrue(hogcare_statistics_allowed_roles($db, 1) === ['admin', 'tierarzt'], 'unbekannte eintraege verworfen, admin immer');
hogcare_statistics_actor($db, 7, 1);

// Fehlende Tabelle (Alt-Schema): Default statt Fehler.
$db->exec('DROP TABLE tenant_statistics_settings');
assertTrue(hogcare_statistics_allowed_roles($db, 1) === ['admin', 'stationsleitung'], 'ohne tabelle default');

echo "statistics settings tests ok\n";
