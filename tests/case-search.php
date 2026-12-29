<?php
declare(strict_types=1);
// Live-Suche "Fall öffnen" (#179), nur Demo e.V./fiktive Daten.
require_once __DIR__ . '/../public/api/case-assignments-lib.php';
function assertSearch(bool $c, string $m): void {
    if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); }
}
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "case search tests ok (sqlite skipped)\n"; exit(0);
}
$db = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT, name TEXT)');
$db->exec('CREATE TABLE stations (id INTEGER PRIMARY KEY, tenant_id INTEGER, slug TEXT, name TEXT, code TEXT, is_active INTEGER DEFAULT 1)');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, display_name TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, role_key TEXT, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT)');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)');
$db->exec("CREATE TABLE cases (id INTEGER PRIMARY KEY, tenant_id INTEGER, station_id INTEGER, intake_at TEXT,
  case_number_year INTEGER, case_number_seq INTEGER, case_number TEXT, animal_name TEXT,
  intake_reason TEXT, weight_grams INTEGER, sex TEXT, age_class TEXT, condition_notes TEXT, notes TEXT,
  created_by_membership_id INTEGER, idempotency_key TEXT, status TEXT DEFAULT 'aktiv',
  closure_type TEXT, closed_at TEXT, closed_by_membership_id INTEGER, closure_note TEXT,
  release_requested_at TEXT, release_requested_by_membership_id INTEGER, master_data_version INTEGER DEFAULT 1)");
$db->exec('CREATE TABLE case_finder_details (tenant_id INTEGER, case_id INTEGER PRIMARY KEY, finder_name TEXT, find_location TEXT, finder_contact TEXT, delivered_by TEXT)');
$db->exec('CREATE TABLE places (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT)');
$db->exec('CREATE TABLE case_assignments (id INTEGER PRIMARY KEY, tenant_id INTEGER, case_id INTEGER, membership_id INTEGER, place_id INTEGER, phase TEXT, assigned_by_membership_id INTEGER, assigned_at TEXT, handover_note TEXT, ended_at TEXT, ended_by_membership_id INTEGER, end_reason TEXT, decline_reason TEXT)');
$db->exec("CREATE TABLE case_samples (id INTEGER PRIMARY KEY, tenant_id INTEGER, case_id INTEGER, target_kind TEXT, status TEXT, lab_visible_until TEXT)");
$db->exec("INSERT INTO tenants VALUES (1,'demo-ev','Demo e.V.'),(2,'anderer-ev','Anderer e.V.')");
$db->exec("INSERT INTO stations VALUES (1,1,'demo','Demo-Station','DEMO',1),(2,2,'fremd','Fremde Station','FREMD',1)");
foreach ([[1,1,'personal',['stationspersonal']],[2,1,'innen',['innenpaeppler']],
    [3,1,'labor',['labor']],[4,1,'tierarzt',['tierarzt']],[5,2,'fremd',['stationspersonal']]] as [$id,$tid,$name,$roles]) {
    $db->exec("INSERT INTO users VALUES ($id,'$name@example.invalid','Demo $name',1)");
    $db->exec("INSERT INTO tenant_memberships VALUES ($id,$tid,$id,'member',1,NULL,NULL)");
    foreach ($roles as $role) $db->exec("INSERT INTO membership_roles VALUES ($id,'$role')");
}
$roles = static fn(int $id): array => hogcare_membership_roles($db, $id);
$db->exec("INSERT INTO cases (id,tenant_id,station_id,intake_at,case_number_year,case_number_seq,case_number,animal_name,created_by_membership_id,status)
  VALUES (1,1,1,'2026-12-20 10:00:00',2026,7,'2026-DEMO-0007','Stachel',1,'aktiv'),
         (2,1,1,'2026-12-21 10:00:00',2026,17,'2026-DEMO-0017','Borste',1,'abgeschlossen'),
         (3,2,2,'2026-12-22 10:00:00',2026,7,'2026-FREMD-0007','Stachel',5,'aktiv')");
$db->exec("INSERT INTO case_finder_details VALUES (1,1,'Geheim Finder','Geheim Ort','geheim@example.invalid',NULL),(1,2,'Andere Finder','Ort',NULL,NULL)");
$db->exec("INSERT INTO places VALUES (1,1,'Box 1')");
$db->exec("INSERT INTO case_assignments VALUES (1,1,1,2,1,'innen',1,'2026-12-20 11:00:00',NULL,NULL,NULL,NULL,NULL),
  (2,1,2,1,1,'station',1,'2026-12-21 11:00:00',NULL,NULL,NULL,NULL,NULL)");
$db->exec("INSERT INTO case_samples VALUES (1,1,1,'labor','erstellt',NULL),(2,1,2,'labor','befundet','2026-12-01 00:00:00')");
$now = '2026-12-29 12:00:00';
$search = static fn(int $mid, string $q): array =>
    hogcare_case_search_suggestions($db, 1, $mid, $roles($mid), $q, $now);
$ids = static fn(array $rows): array => array_column($rows, 'id');

// Teiltreffer Nummer/Tiername, laufende Nummer tolerant.
assertSearch($ids($search(1, '7')) === [1, 2], 'seq 7 ranked first');
assertSearch($ids($search(1, '0007')) === [1], 'leading zeros exact seq');
assertSearch($ids($search(1, 'DEMO-00')) === [2, 1], 'case number partial');
assertSearch($ids($search(1, 'stach')) === [1], 'animal partial case-insensitive, no cross-tenant');
assertSearch($search(1, '') === [], 'empty query no suggestions');
assertSearch($search(1, 'gibtsnicht') === [], 'no match empty');
// Finder nur finder.view (Personal), Kurzinfos ohne Kontakt-PII.
$byFinder = $search(1, 'geheim find');
assertSearch($ids($byFinder) === [1] && $byFinder[0]['finderName'] === 'Geheim Finder', 'staff finder search');
assertSearch(!str_contains((string)json_encode($byFinder), 'geheim@example'), 'no contact PII');
assertSearch($byFinder[0]['animalName'] === 'Stachel' && $byFinder[0]['statusLabel'] === 'Aktiv'
    && $byFinder[0]['phaseLabel'] === 'Innenpflege' && $byFinder[0]['responsibleName'] === 'Demo innen'
    && $byFinder[0]['placeName'] === 'Box 1',
    'short info incl. place');
// Päppler nur eigene; Finder-Suche/-Feld nur fallgebunden eigen.
assertSearch($ids($search(2, 'stachel')) === [1], 'carer own case');
assertSearch($search(2, 'borste') === [], 'carer not other case');
$carerByFinder = $search(2, 'geheim find');
assertSearch($ids($carerByFinder) === [1]
    && $carerByFinder[0]['finderName'] === 'Geheim Finder'
    && $carerByFinder[0]['placeName'] === 'Box 1',
    'carer finder search own assigned case');
assertSearch($search(2, 'andere find') === [], 'carer no finder search other case');
// Labor nur Sichtfenster, nie Finder.
assertSearch($ids($search(3, 'stachel')) === [1], 'labor pending window');
assertSearch($search(3, 'borste') === [], 'labor expired window hidden');
assertSearch($search(3, 'geheim') === [], 'labor no finder search');
$labRow = $search(3, '0007')[0];
assertSearch(!array_key_exists('finderName', $labRow) && $labRow['placeName'] === null
    && $labRow['labSampleId'] === 1, 'labor dto finder/place-free + sample');
// Tierarzt view_all ohne Finder.
assertSearch($ids($search(4, 'borste')) === [2], 'vet sees case');
assertSearch($search(4, 'geheim') === []
    && !array_key_exists('finderName', $search(4, 'borste')[0]), 'vet no finder');
// Cross-Tenant: fremde Mitgliedschaft in Demo-Verein findet nichts
// (Endpunkt antwortet vorher 404, hier Sichtbarkeitsgrenze).
$foreign = hogcare_case_search_suggestions($db, 2, 5, $roles(5), 'stachel', $now);
assertSearch($ids($foreign) === [3], 'foreign tenant only own');
// Zu lang 422.
try { $search(1, str_repeat('a', 101)); assertSearch(false, 'long query'); }
catch (HogcareCaseAssignmentException $e) {
    assertSearch($e->status === 422, 'long query 422');
}
// Kombi Labor+Paeppler (Mitgliedschaft 2): Labor-Fenster-Fall fremd/
// unzugewiesen -> canOpenCase false (UI Labor statt Akte/404),
// offene Probe vor neuerer abgelehnter, keine verantwortliche Person.
$db->exec("INSERT INTO case_samples VALUES (3,1,2,'labor','erstellt',NULL),(4,1,2,'labor','abgelehnt','2027-01-01 00:00:00')");
$combo = hogcare_case_search_suggestions($db, 1, 2, ['labor', 'innenpaeppler'], 'borste', $now);
assertSearch(count($combo) === 1 && $combo[0]['canOpenCase'] === false, 'Kombi canOpenCase false');
assertSearch($combo[0]['labSampleId'] === 3, 'offene Probe vor neuerer abgelehnter');
assertSearch($combo[0]['responsibleName'] === null, 'keine Person ueber Labor-Sicht');
assertSearch($combo[0]['placeName'] === null
    && !array_key_exists('finderName', $combo[0]),
    'kein Platz/Finder ueber Labor-Sicht fremder Fall');
assertSearch(hogcare_case_search_suggestions($db, 1, 2, ['labor', 'innenpaeppler'], 'andere find', $now) === [],
    'Kombi keine Finder-Suche fremder Fall trotz Labor-Fenster');
// Ranking: exakte laufende Nummer zuerst trotz neuerer Teiltreffer.
for ($i = 17; $i <= 27; $i += 10) {
    $db->prepare("INSERT INTO cases (id,tenant_id,station_id,case_number,case_number_year,case_number_seq,animal_name,status,intake_at,created_by_membership_id) VALUES (?,?,?,?,2026,?,NULL,'aktiv','2026-12-28 10:00:00',1)")
        ->execute([100 + $i, 1, 1, sprintf('2026-DEMO-%04d', $i), $i]);
}
$ranked = $search(1, '7');
assertSearch(($ranked[0]['id'] ?? null) === 1, 'Ranking exakte Seq 7 zuerst');

echo "case search tests ok\n";
