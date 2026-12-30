<?php
declare(strict_types=1);
/**
 * Rechte-Matrix-UI (Issue #165): Payload kommt aus derselben Quelle
 * wie die serverseitige Prüfung, Katalog deckt exakt die Matrix,
 * Statistik-Sichtbarkeit dynamisch, Mitgliedszahlen nur Aggregate,
 * Actor-Grenzen (Labor/Päppler 403, fremder Verein 404).
 */
require_once __DIR__ . '/../public/api/permissions-view-lib.php';
function puAssert(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }
function expectError(callable $fn, int $status, string $m): void {
    try { $fn(); } catch (HogcarePermissionsException $e) {
        puAssert($e->status === $status, "$m (Status {$e->status} statt $status)");
        return;
    }
    puAssert(false, "$m (keine Exception)");
}

// Katalog == Matrix-Permissions, keine zweite Vergabe-Quelle.
$matrix = [];
foreach (HOGCARE_PERMISSIONS as $grants) {
    foreach ($grants as $perm) { if ($perm !== '*') { $matrix[$perm] = true; } }
}
$catalog = array_keys(HOGCARE_PERMISSION_CATALOG);
sort($catalog);
$expected = array_keys($matrix);
sort($expected);
puAssert($catalog === $expected, 'Katalog weicht von der Matrix ab: '
    . implode(',', array_diff($expected, $catalog)) . ' / '
    . implode(',', array_diff($catalog, $expected)));
foreach (HOGCARE_PERMISSION_CATALOG as $key => [$group, $label, $description]) {
    puAssert($group !== '' && $label !== '' && $description !== '', "Katalog $key unvollständig");
    puAssert(!str_contains($label, '.'), "Katalog $key zeigt Roh-Code im Label");
}
puAssert(array_keys(HOGCARE_ROLE_DESCRIPTIONS) === array_keys(HOGCARE_ROLES),
    'Rollenbeschreibungen decken nicht alle Rollen ab');

puAssert(in_array('sqlite', PDO::getAvailableDrivers(), true),
    'pdo_sqlite fehlt: Matrix-Payload nicht ausfuehrbar');
$db = new PDO('sqlite::memory:', null, null,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY)');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, is_active INTEGER)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT)');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)');
$db->exec('INSERT INTO tenants VALUES (1),(2)');
// 1 Admin, 2 Leitung, 3 Personal, 4 Labor, 5 Innenpäppler (inaktiv),
// 6 Admin in fremdem Verein, 7 Multi Leitung+Labor.
$db->exec('INSERT INTO users VALUES (1,1),(2,1),(3,1),(4,1),(5,1),(6,1),(7,1),(8,1)');
$db->exec('INSERT INTO tenant_memberships VALUES
    (1,1,1,1,NULL,NULL),(2,1,2,1,NULL,NULL),(3,1,3,1,NULL,NULL),
    (4,1,4,1,NULL,NULL),(5,1,5,0,NULL,NULL),(6,2,6,1,NULL,NULL),
    (7,1,7,1,NULL,NULL),(8,1,8,1,NULL,NULL)');
$db->exec("INSERT INTO membership_roles VALUES
    (1,'admin'),(2,'stationsleitung'),(3,'stationspersonal'),
    (4,'labor'),(5,'innenpaeppler'),(6,'admin'),
    (7,'stationsleitung'),(7,'labor'),(8,'aussenpaeppler')");

$payload = hogcare_permission_matrix_payload($db, 1);
puAssert(count($payload['roles']) === count(HOGCARE_ROLES), 'alle Rollen in der Payload');
puAssert(count($payload['permissions']) === count($catalog), 'alle Berechtigungen in der Payload');
$byRole = [];
foreach ($payload['roles'] as $role) { $byRole[$role['key']] = $role; }
puAssert($byRole['admin']['memberCount'] === 1, 'Admin-Zahl nur eigener Verein');
puAssert($byRole['stationsleitung']['memberCount'] === 2, 'Leitungs-Zahl inkl. Mehrfachrolle');
puAssert($byRole['innenpaeppler']['memberCount'] === 0, 'inaktive Mitgliedschaft zaehlt nicht');
puAssert($byRole['labor']['memberCount'] === 2, 'Labor-Zahl inkl. Mehrfachrolle');
// Admin (*): alle Katalog-Rechte. Labor: nie Finder/Klinik.
puAssert(count($byRole['admin']['permissions']) === count($catalog), 'Admin hat alle Rechte');
foreach (['finder.view', 'cases.view_all', 'care.document', 'medication.order', 'members.manage'] as $perm) {
    puAssert(!in_array($perm, $byRole['labor']['permissions'], true), "labor nie $perm");
}
puAssert(in_array('samples.result', $byRole['labor']['permissions'], true), 'labor Befunde');
// Statistik dynamisch: Default Admin + Leitung, nicht Personal/Labor.
puAssert(in_array('statistics.view', $byRole['stationsleitung']['permissions'], true), 'Statistik Default Leitung');
puAssert(!in_array('statistics.view', $byRole['stationspersonal']['permissions'], true), 'Statistik Default kein Personal');
puAssert(!in_array('statistics.view', $byRole['labor']['permissions'], true), 'Statistik Default kein Labor');
// Jede Permission-Zeile nennt exakt die Rollen aus den Grants.
foreach ($payload['permissions'] as $entry) {
    foreach (array_keys(HOGCARE_ROLES) as $role) {
        puAssert(in_array($role, $entry['roles'], true)
            === in_array($entry['key'], $byRole[$role]['permissions'], true),
            "Matrix-Zelle {$entry['key']}/$role widerspricht Grants");
    }
    puAssert($entry['label'] !== $entry['key'], "Label statt Roh-Code {$entry['key']}");
}
// Keine PII in der Payload.
$json = (string)json_encode($payload);
puAssert(!str_contains($json, '@') && !str_contains($json, 'displayName'), 'keine PII in Matrix-Payload');

// Actor: Admin/Leitung/Personal duerfen lesen, Labor/Päppler nicht.
puAssert(hogcare_permissions_actor($db, 1, 1)['roles'] === ['admin'], 'Admin liest Matrix');
puAssert(hogcare_permissions_actor($db, 3, 1)['roles'] === ['stationspersonal'], 'Personal liest Matrix nur lesend');
expectError(static fn() => hogcare_permissions_actor($db, 4, 1), 403, 'labor 403');
expectError(static fn() => hogcare_permissions_actor($db, 8, 1), 403, 'paeppler 403');
expectError(static fn() => hogcare_permissions_actor($db, 5, 1), 404, 'inaktive Mitgliedschaft 404');
expectError(static fn() => hogcare_permissions_actor($db, 1, 2), 404, 'cross tenant 404');
expectError(static fn() => hogcare_permissions_actor($db, 6, 1), 404, 'fremder Admin 404');

echo "permissions ui tests ok\n";
