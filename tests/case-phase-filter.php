<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/case-assignments-lib.php';
function assertPhase(bool $c, string $m): void {
    if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); }
}
function expectPhaseError(callable $fn, int $status, string $code, string $m): void {
    try { $fn(); assertPhase(false, "$m (kein Fehler)"); }
    catch (HogcareCaseAssignmentException $e) {
        assertPhase($e->status === $status && $e->errorCode === $code,
            "$m (got {$e->status}/{$e->errorCode})");
    }
}

// Endpunkt muss den Phasenfilter durchreichen (sonst nur Helper-intern).
$endpoint = (string)file_get_contents(__DIR__ . '/../public/api/case-assignments.php');
assertPhase(str_contains($endpoint, "'phase' => filter_input(INPUT_GET, 'phase'"),
    'endpoint forwards phase filter');

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "case phase filter tests ok (sqlite skipped)\n"; exit(0);
}
$db = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT, name TEXT)');
$db->exec('CREATE TABLE stations (id INTEGER PRIMARY KEY, tenant_id INTEGER, slug TEXT, name TEXT, code TEXT, is_active INTEGER NOT NULL DEFAULT 1, UNIQUE(tenant_id, id))');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, display_name TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, role_key TEXT, is_active INTEGER, offboard_label TEXT, offboarded_at TEXT, UNIQUE(tenant_id, id))');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT, PRIMARY KEY (membership_id, role_key))');
$db->exec("CREATE TABLE cases (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, station_id INTEGER NOT NULL,
  intake_at TEXT NOT NULL, case_number_year INTEGER NOT NULL, case_number_seq INTEGER NOT NULL,
  case_number TEXT NOT NULL, animal_name TEXT, intake_reason TEXT, weight_grams INTEGER, sex TEXT, age_class TEXT,
  condition_notes TEXT, notes TEXT, created_by_membership_id INTEGER NOT NULL, idempotency_key TEXT,
  status TEXT NOT NULL DEFAULT 'aktiv', closure_type TEXT, closed_at TEXT,
  closed_by_membership_id INTEGER, closure_note TEXT, release_requested_at TEXT,
  release_requested_by_membership_id INTEGER, master_data_version INTEGER NOT NULL DEFAULT 1,
  UNIQUE(tenant_id, id))");
$db->exec("CREATE TABLE places (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, station_id INTEGER NOT NULL,
  owner_membership_id INTEGER, name TEXT NOT NULL, location_kind TEXT NOT NULL, capacity INTEGER NOT NULL DEFAULT 5,
  occupied_count INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1, UNIQUE(tenant_id, id))");
$db->exec('CREATE TABLE place_purposes (tenant_id INTEGER, place_id INTEGER, purpose TEXT, PRIMARY KEY (place_id, purpose))');
$db->exec("CREATE TABLE case_assignments (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL,
  case_id INTEGER NOT NULL, membership_id INTEGER NOT NULL, place_id INTEGER, phase TEXT NOT NULL,
  assigned_by_membership_id INTEGER NOT NULL, assigned_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  handover_note TEXT, ended_at TEXT, ended_by_membership_id INTEGER, end_reason TEXT, decline_reason TEXT)");

// Nur Demo e.V. (1) plus Fremdverein (2) fuer die Tenant-Grenze.
// 1 Leitung, 2 Personal, 3 Innen, 4 Aussen, 5 Labor, 6 Tierarzt, 7 Admin, 9 fremd
$db->exec("INSERT INTO tenants VALUES (1,'demo-ev','Demo e.V.'),(2,'fremd','Fremder e.V.')");
$db->exec("INSERT INTO stations VALUES (1,1,'demo','Demo-Station','DEMO',1),(2,2,'fremd','Fremde Station','FREMD',1),(3,1,'zwei','Zweite Demo-Station','ZWEI',1)");
foreach ([[1,'leitung','stationsleitung'],[2,'personal','stationspersonal'],
    [3,'innen','innenpaeppler'],[4,'aussen','aussenpaeppler'],[5,'labor','labor'],
    [6,'tierarzt','tierarzt'],[7,'admin','admin']] as [$id, $name, $role]) {
    $db->exec("INSERT INTO users VALUES ($id,'$name@example.invalid','Demo $name',1)");
    $db->exec("INSERT INTO tenant_memberships VALUES ($id,1,$id,'member',1,NULL,NULL)");
    $db->exec("INSERT INTO membership_roles VALUES ($id,'$role')");
}
$db->exec("INSERT INTO users VALUES (9,'fremd@example.invalid','Demo fremd',1)");
$db->exec("INSERT INTO tenant_memberships VALUES (9,2,9,'member',1,NULL,NULL)");
$db->exec("INSERT INTO membership_roles VALUES (9,'stationsleitung')");
$roles = static fn(int $id): array => hogcare_membership_roles($db, $id);

// Plaetze: 1 Station, 2 Innen (3), 3 Aussen (4), 4 Aussen+Winterschlaf (4)
$db->exec("INSERT INTO places (id,tenant_id,station_id,owner_membership_id,name,location_kind) VALUES
  (1,1,1,NULL,'Demo-Box','innen'),(2,1,1,3,'Demo innen','innen'),
  (3,1,1,4,'Demo Gehege','aussen'),(4,1,1,4,'Demo Winterschlaf','aussen')");
$db->exec("INSERT INTO place_purposes VALUES (1,1,'box'),(1,3,'aussengehege'),
  (1,4,'aussengehege'),(1,4,'winterschlaf')");

// Faelle: 1 station, 2 innen, 3 aussen, 4 aussen+winterschlaf,
// 5 tierarzt (ohne Platz), 6 nicht zugewiesen, 7 station abgeschlossen
// (Station 3), 8 fremder Verein station, 9 station (Pagination)
$cases = [
    [1, 1, 1, '2026-12-20 10:00:00', '2026-DEMO-0001', 'aktiv'],
    [2, 1, 1, '2026-12-20 11:00:00', '2026-DEMO-0002', 'aktiv'],
    [3, 1, 1, '2026-12-20 12:00:00', '2026-DEMO-0003', 'aktiv'],
    [4, 1, 1, '2026-12-20 13:00:00', '2026-DEMO-0004', 'aktiv'],
    [5, 1, 1, '2026-12-20 14:00:00', '2026-DEMO-0005', 'aktiv'],
    [6, 1, 1, '2026-12-20 15:00:00', '2026-DEMO-0006', 'aktiv'],
    [7, 1, 3, '2026-12-20 16:00:00', '2026-ZWEI-0001', 'abgeschlossen'],
    [8, 2, 2, '2026-12-20 17:00:00', '2026-FREMD-0001', 'aktiv'],
    [9, 1, 1, '2026-12-20 18:00:00', '2026-DEMO-0007', 'aktiv'],
];
foreach ($cases as [$id, $tenant, $station, $at, $number, $status]) {
    $db->exec("INSERT INTO cases (id,tenant_id,station_id,intake_at,case_number_year,case_number_seq,
        case_number,created_by_membership_id,status)
        VALUES ($id,$tenant,$station,'$at',2026,$id,'$number',2,'$status')");
}
$assign = static function (int $case, int $member, ?int $place, string $phase) use ($db): void {
    $placeSql = $place === null ? 'NULL' : (string)$place;
    $tenant = $case === 8 ? 2 : 1;
    $db->exec("INSERT INTO case_assignments (tenant_id,case_id,membership_id,place_id,phase,assigned_by_membership_id)
        VALUES ($tenant,$case,$member,$placeSql,'$phase',1)");
};
$assign(1, 2, 1, 'station');
$assign(2, 3, 2, 'innen');
$assign(3, 4, 3, 'aussen');
$assign(4, 4, 4, 'aussen');
$assign(5, 6, null, 'tierarzt');
$assign(7, 2, 1, 'station');
$assign(8, 9, null, 'station');
$assign(9, 2, 1, 'station');

$ids = static fn(array $result): array => array_column($result['cases'], 'id');
$list = static fn(int $member, array $filters = []): array =>
    hogcare_case_list($db, 1, $member, $roles($member), $filters);

// Jede Phase inkl. Nicht zugewiesen (Leitung sieht alle eigenen).
assertPhase($ids($list(1, ['phase' => 'station'])) === [9, 7, 1], 'phase station');
assertPhase($ids($list(1, ['phase' => 'innen'])) === [2], 'phase innen');
assertPhase($ids($list(1, ['phase' => 'aussen'])) === [4, 3], 'phase aussen');
assertPhase($ids($list(1, ['phase' => 'winterschlaf'])) === [4], 'phase winterschlaf via place purpose');
assertPhase($ids($list(1, ['phase' => 'tierarzt'])) === [5], 'phase tierarzt');
assertPhase($ids($list(1, ['phase' => 'unassigned'])) === [6], 'phase unassigned');
assertPhase($ids($list(1, ['phase' => ''])) === [9, 7, 6, 5, 4, 3, 2, 1], 'alle orte ohne fremden fall');
assertPhase($ids($list(7, ['phase' => 'station'])) === [9, 7, 1], 'admin phase station');

// Kombinationen: Status, Station, Zuweisung, Suche, Pagination.
assertPhase($ids($list(1, ['phase' => 'station', 'status' => 'aktiv'])) === [9, 1], 'phase+status');
assertPhase($ids($list(1, ['phase' => 'station', 'stationId' => 3])) === [7], 'phase+station');
assertPhase($ids($list(1, ['phase' => 'station', 'assignment' => 'mine'])) === [], 'phase+mine leitung');
assertPhase($ids($list(2, ['phase' => 'station', 'assignment' => 'mine'])) === [9, 7, 1], 'phase+mine personal');
assertPhase($ids($list(1, ['phase' => 'unassigned', 'assignment' => 'assigned'])) === [], 'phase widerspruch leer');
assertPhase($ids($list(1, ['phase' => 'innen', 'search' => 'DEMO-0002'])) === [2], 'phase+search');
assertPhase($ids($list(1, ['phase' => 'innen', 'search' => 'DEMO-0001'])) === [], 'phase+search leer');
$page1 = $list(1, ['phase' => 'station', 'limit' => 2]);
assertPhase($ids($page1) === [9, 7] && $page1['nextCursor'] !== null, 'phase pagination page1');
$page2 = $list(1, ['phase' => 'station', 'limit' => 2,
    'cursorIntakeAt' => $page1['nextCursor']['cursorIntakeAt'],
    'cursorCaseId' => $page1['nextCursor']['cursorCaseId']]);
assertPhase($ids($page2) === [1] && $page2['nextCursor'] === null, 'phase pagination page2');

// Rechte: Paeppler nur eigene Faelle, Filter erweitert nichts.
assertPhase($ids($list(3, ['phase' => 'innen'])) === [2], 'innenpaeppler eigene innen');
assertPhase($ids($list(3, ['phase' => 'station'])) === [], 'innenpaeppler keine station');
assertPhase($ids($list(3, ['phase' => 'unassigned'])) === [], 'innenpaeppler keine unzugewiesenen');
assertPhase($ids($list(4, ['phase' => 'winterschlaf'])) === [4], 'aussenpaeppler eigener winterschlaf');
assertPhase($list(3, ['phase' => 'innen'])['summary'] === null, 'paeppler keine kennzahlen');
// Tierarzt sieht Liste ohne Finder-Felder (kein Finder-Join in der Liste).
$vet = $list(6, ['phase' => 'tierarzt']);
assertPhase($ids($vet) === [5]
    && !str_contains((string)json_encode($vet), 'finder'), 'tierarzt ohne finder');
// Labor: 403 ohne Daten, auch mit Phasenfilter.
expectPhaseError(fn() => $list(5, ['phase' => 'station']), 403, 'cases_forbidden', 'labor 403');
// Cross-Tenant: fremder Fall taucht nie auf; Fremdverein nur eigene.
assertPhase(!in_array(8, $ids($list(1)), true), 'cross-tenant fall versteckt');
assertPhase($ids(hogcare_case_list($db, 2, 9, $roles(9), ['phase' => 'station'])) === [8],
    'fremdverein nur eigene faelle');
// Ungueltiger Phasenwert: 422, auch fuer Paeppler (keine Teilantwort).
expectPhaseError(fn() => $list(1, ['phase' => 'draussen']), 422, 'phase_invalid', 'phase 422');
expectPhaseError(fn() => $list(3, ['phase' => 'STATION']), 422, 'phase_invalid', 'phase case 422');

echo "case phase filter tests ok\n";
