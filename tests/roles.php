<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/permissions-lib.php';
function assertTrue(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }

// Matrix: jede Rolle, kritische Aktionen.
assertTrue(hogcare_role_can('admin', 'export.run'), 'admin all');
assertTrue(hogcare_role_can('stationsleitung', 'roles.assign'), 'leitung roles');
// Stationen verwalten (#15) ist Admin-only, auch nicht Stationsleitung.
assertTrue(hogcare_role_can('admin', 'stations.admin'), 'admin stations.admin');
assertTrue(!hogcare_role_can('stationsleitung', 'stations.admin'), 'leitung no stations.admin');
assertTrue(!hogcare_role_can('stationspersonal', 'stations.admin'), 'personal no stations.admin');
assertTrue(hogcare_role_can('admin', 'stations.view'), 'admin stations.view');
assertTrue(hogcare_role_can('stationsleitung', 'stations.view'), 'leitung stations.view read-only');
assertTrue(hogcare_role_can('stationspersonal', 'stations.view'), 'personal stations.view read-only');
assertTrue(hogcare_role_can('stationsleitung', 'medication.order'), 'leitung medication');
assertTrue(!hogcare_role_can('stationsleitung', 'tasks.assign'), 'leitung no tasks');
assertTrue(hogcare_role_can('stationspersonal', 'tasks.assign'), 'personal tasks');
assertTrue(hogcare_role_can('stationspersonal', 'medication.order'), 'personal medication');
assertTrue(hogcare_role_can('tierarzt', 'medication.order'), 'tierarzt medication');
foreach (['innenpaeppler', 'aussenpaeppler', 'labor'] as $role) {
    assertTrue(!hogcare_role_can($role, 'medication.order'), "$role no medication order");
    assertTrue(!hogcare_role_can($role, 'tasks.assign'), "$role no tasks");
}
assertTrue(hogcare_role_can('innenpaeppler', 'cases.view_assigned'), 'innen assigned');
assertTrue(!hogcare_role_can('innenpaeppler', 'cases.view_all'), 'innen no all cases');
assertTrue(!hogcare_role_can('aussenpaeppler', 'cases.assign'), 'aussen no assign');
assertTrue(hogcare_role_can('labor', 'samples.result'), 'labor result');
assertTrue(!hogcare_role_can('labor', 'cases.view_all'), 'labor no all cases');
assertTrue(!hogcare_role_can('labor', 'tasks.assign'), 'labor no tasks');
assertTrue(!hogcare_role_can('labor', 'places.view_own'), 'labor no place data');
assertTrue(!hogcare_role_can('labor', 'places.view_all'), 'labor no all places');
assertTrue(hogcare_role_can('innenpaeppler', 'places.manage_own'), 'innen own places');
assertTrue(!hogcare_role_can('innenpaeppler', 'places.manage_all'), 'innen no all places');
assertTrue(hogcare_role_can('stationsleitung', 'places.manage_all'), 'leitung all places');
assertTrue(hogcare_role_can('tierarzt', 'vet.document'), 'vet document');
assertTrue(!hogcare_role_can('unbekannt', 'dashboard.view'), 'unknown role nothing');
// Fail-closed: leere/unbekannte Rollen geben nichts, auch kein dashboard.view.
assertTrue(hogcare_permissions_for_roles([]) === [], 'empty roles no permissions');
assertTrue(hogcare_permissions_for_roles(['unbekannt']) === [], 'unknown role no permissions');
// Jede bekannte Rolle hat dashboard.view explizit.
foreach (array_keys(HOGCARE_ROLES) as $knownRole) {
    assertTrue(hogcare_role_can($knownRole, 'dashboard.view'), "known role $knownRole dashboard");
    assertTrue(in_array('dashboard.view', hogcare_permissions_for_roles([$knownRole]), true), "known role $knownRole dashboard in payload");
}
$multi = hogcare_permissions_for_roles(['labor', 'stationspersonal']);
assertTrue(in_array('samples.result', $multi, true) && in_array('tasks.assign', $multi, true), 'multi roles union');

// Audit #16/#19: Negativ-Matrix vollstaendig statt Stichproben.
// Labor darf ausser Proben nichts Fachliches, Paeppler keine fremden
// Faelle/Zuweisung/Medikation, Tierarzt keine Verwaltung/Export.
// Exakte Matrix statt Handlisten: jede Permission, die irgendwo in
// HOGCARE_PERMISSIONS vorkommt, wird fuer jede Nicht-Admin-Rolle gegen
// die hier festgeschriebene Erwartung geprueft. Eine versehentlich
// freigegebene Permission (z. B. vet.document fuer Labor oder
// stations.manage/teams.manage/tasks.assign/samples.manage fuer
// Tierarzt) bricht den Test; eine neue Permission oder eine neue
// Nicht-Admin-Rolle in der Matrix ebenfalls, bis die Erwartung
// bewusst angepasst wird (Copilot-Review #85).
$allPermissions = [];
foreach (HOGCARE_PERMISSIONS as $grants) {
    foreach ($grants as $perm) {
        if ($perm !== '*') { $allPermissions[$perm] = true; }
    }
}
$expectedGrants = [
    'stationsleitung' => ['dashboard.view','stations.view','stations.manage',
        'cases.view_all','cases.assign','cases.close','cases.reopen','cases.create','cases.edit_master_data','finder.view',
        'teams.view','teams.manage','members.invite','members.manage','roles.assign','export.run','audit.view','samples.manage', 'privacy.retention',
        'medication.order',
        'places.view_own','places.manage_own','places.view_summary','places.view_all','places.manage_all',
        'shifts.view','shifts.manage','shifts.assign','shifts.participate','shifts.demand'],
    'stationspersonal' => ['dashboard.view','stations.view','cases.view_all',
        'cases.assign','cases.close','cases.create','cases.edit_master_data','finder.view','teams.view',
        'medication.order','tasks.assign',
        'samples.manage','places.view_own','places.manage_own','places.view_summary','shifts.view','shifts.manage','shifts.assign','shifts.participate'],
    'innenpaeppler' => ['dashboard.view','cases.view_assigned','care.document',
        'samples.submit','teams.view_own','places.view_own','places.manage_own','shifts.view'],
    'aussenpaeppler' => ['dashboard.view','cases.view_assigned','care.document',
        'samples.submit','teams.view_own','places.view_own','places.manage_own','shifts.view'],
    'labor' => ['dashboard.view','samples.view_pending','samples.result','shifts.view'],
    'tierarzt' => ['dashboard.view','cases.view_all','medication.order','vet.document','shifts.view'],
];
// Vollstaendigkeit der Rollenliste selbst: jede Nicht-Admin-Rolle aus
// HOGCARE_ROLES muss in der Erwartung stehen (und umgekehrt), sonst
// koennte eine neue Rolle Berechtigungen erhalten, ohne dass diese
// Matrix sie prueft.
$expectedRoles = array_keys($expectedGrants);
sort($expectedRoles);
$nonAdminRoles = array_values(array_diff(array_keys(HOGCARE_ROLES), ['admin']));
sort($nonAdminRoles);
assertTrue(
    $expectedRoles === $nonAdminRoles,
    'Matrix-Rollen unvollstaendig: erwartet [' . implode(',', $expectedRoles)
        . '], HOGCARE_ROLES ohne admin [' . implode(',', $nonAdminRoles) . ']'
);
foreach ($expectedGrants as $role => $expected) {
    foreach (array_keys($allPermissions) as $perm) {
        assertTrue(
            hogcare_role_can($role, $perm) === in_array($perm, $expected, true),
            "$role Matrix-Abweichung: $perm"
        );
    }
    $actual = hogcare_permissions_for_roles([$role]);
    sort($expected);
    assertTrue($actual === $expected, "$role Payload-Matrix-Abweichung");
}
assertTrue(!hogcare_role_can('stationspersonal', 'export.run'), 'personal kein Export');
// #261: Stammdaten/Kontaktperson nur Admin/Stationsleitung/Stationspersonal.
assertTrue(hogcare_role_can('admin', 'cases.edit_master_data')
    && hogcare_role_can('stationsleitung', 'cases.edit_master_data')
    && hogcare_role_can('stationspersonal', 'cases.edit_master_data'),
    'Stammdaten-Recht Station/Admin');
foreach (['innenpaeppler', 'aussenpaeppler', 'labor', 'tierarzt'] as $role) {
    assertTrue(!hogcare_role_can($role, 'cases.edit_master_data'), "$role kein Stammdaten-Recht");
}
assertTrue(hogcare_role_can('stationspersonal', 'cases.close')
    && !hogcare_role_can('stationspersonal', 'cases.reopen')
    && hogcare_role_can('stationsleitung', 'cases.reopen')
    && hogcare_role_can('admin', 'cases.reopen'),
    'Wiederöffnen nur Admin/Stationsleitung, nicht Stationspersonal');
// Statistik (#160): statistics.view/configure statisch nur Admin,
// Sichtbarkeit je Verein konfiguriert (tests/statistics-settings.php).
assertTrue(hogcare_role_can('admin', 'statistics.view'), 'admin statistik');
assertTrue(hogcare_role_can('admin', 'statistics.configure'), 'admin statistik konfigurieren');
foreach (['stationsleitung', 'stationspersonal', 'innenpaeppler', 'aussenpaeppler', 'labor', 'tierarzt'] as $role) {
    assertTrue(!hogcare_role_can($role, 'statistics.view'), "$role statistik nicht statisch");
    assertTrue(!hogcare_role_can($role, 'statistics.configure'), "$role statistik nicht konfigurieren");
}
assertTrue(!hogcare_role_can('stationspersonal', 'roles.assign'), 'personal keine Rollenvergabe (Matrix-Stand)');

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { echo "role tests ok (sqlite skipped)\n"; exit(0); }
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT, name TEXT)');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, display_name TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, role_key TEXT, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT)');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT, PRIMARY KEY (membership_id, role_key))');
$db->exec("INSERT INTO tenants VALUES (1,'demo-ev','Demo e.V.'),(2,'anderer','Anderer e.V.')");
$db->exec("INSERT INTO users VALUES (1,'a@example.invalid','A',1),(2,'b@example.invalid','B',1)");
$db->exec("INSERT INTO tenant_memberships VALUES (1,1,1,'member',1,NULL,NULL),(2,2,2,'admin',1,NULL,NULL)");
$db->exec("INSERT INTO membership_roles VALUES (1,'innenpaeppler'),(1,'labor')");
assertTrue(hogcare_membership_roles($db, 1) === ['innenpaeppler', 'labor'], 'multi roles loaded');
assertTrue(
    hogcare_membership_roles_map($db, [2, 1, 1, 0]) === [2 => [], 1 => ['innenpaeppler', 'labor']],
    'roles map bundled incl empty membership'
);
assertTrue(hogcare_membership_roles_map($db, []) === [], 'roles map empty input');
assertTrue(hogcare_can($db, 1, 1, 'samples.result'), 'can via second role');
assertTrue(!hogcare_can($db, 1, 1, 'cases.view_all'), 'cannot view all');
assertTrue(!hogcare_can($db, 1, 2, 'dashboard.view'), 'no cross-tenant access');
// Audit #55 P1.1: Legacy role_key='admin' allein verleiht nichts.
// Mitgliedschaft 2 steht auf role_key='admin', hat aber keine
// membership_roles (wie nach Entzug aller Rollen).
assertTrue(hogcare_membership_roles($db, 2) === [], 'legacy admin gives no roles');
assertTrue(!hogcare_can($db, 2, 2, 'export.run'), 'legacy admin no export');
assertTrue(!hogcare_can($db, 2, 2, 'roles.assign'), 'legacy admin no role assignment');
assertTrue(!hogcare_can($db, 2, 2, 'dashboard.view'), 'legacy admin no dashboard');
// Vergabe und Entzug ueber membership_roles wirken sofort.
$db->exec("INSERT INTO membership_roles VALUES (2,'admin')");
assertTrue(hogcare_can($db, 2, 2, 'export.run'), 'granted admin can export');
$db->exec("DELETE FROM membership_roles WHERE membership_id = 2 AND role_key = 'admin'");
assertTrue(!hogcare_can($db, 2, 2, 'export.run'), 'revoked admin stays revoked');
assertTrue(!hogcare_can($db, 2, 2, 'dashboard.view'), 'revoked admin no dashboard');


// Inaktiver Nutzer verliert Rechte sofort, auch als Legacy-Admin (#21).
$db->exec("INSERT INTO users VALUES (3,'c@example.invalid','C',0)");
$db->exec("INSERT INTO tenant_memberships VALUES (3,1,3,'admin',1,NULL,NULL)");
assertTrue(!hogcare_can($db, 3, 1, 'export.run'), 'inactive user no access');
// Unbekannte Rollen in der DB geben keine Rechte (fail-closed).
// Isoliert pruefen: eigene Mitgliedschaft nur mit der unbekannten Rolle,
// sonst verdecken die bekannten Rollen einen Fail-Open (Copilot-Review).
$db->exec("INSERT INTO users VALUES (4,'d@example.invalid','D',1)");
$db->exec("INSERT INTO tenant_memberships VALUES (4,1,4,'member',1,NULL,NULL)");
$db->exec("INSERT INTO membership_roles VALUES (4,'gibtsnicht')");
assertTrue(!hogcare_can($db, 4, 1, 'dashboard.view'), 'unknown db role no dashboard');
assertTrue(!hogcare_can($db, 4, 1, 'export.run'), 'unknown db role no rights');
assertTrue(hogcare_permissions_for_roles(['gibtsnicht']) === [], 'unknown role no permissions');
assertTrue(hogcare_permissions_for_roles([]) === [], 'no role no permissions');
// Bekannte Rollen behalten dashboard.view explizit, Admin ueber '*'.
assertTrue(in_array('dashboard.view', hogcare_permissions_for_roles(['labor']), true), 'labor dashboard kept');
assertTrue(in_array('*', hogcare_permissions_for_roles(['admin']), true), 'admin wildcard kept');
$db->exec('UPDATE tenant_memberships SET is_active = 0 WHERE id = 1');
assertTrue(!hogcare_can($db, 1, 1, 'dashboard.view'), 'inactive membership no access');
echo "role tests ok\n";
