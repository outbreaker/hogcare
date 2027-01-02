<?php
declare(strict_types=1);
// Verifikations-/Negativtests Issue #18: Zuweisung/Sichtbarkeit ueber
// Liste, Detail und Verlauf als eine Matrix, inkl. Zugriffsende nach
// Uebergabe, Entzug und Abschluss. Nur fiktive Demo-Daten (Demo e.V.).
// Keine Rechteaenderung: Luecken wuerden hier als roter Test auffallen
// und als Befund gemeldet, nicht still gefixt.
require_once __DIR__ . '/../public/api/case-assignments-lib.php';
require_once __DIR__ . '/../public/api/case-history-lib.php';
require_once __DIR__ . '/../public/api/lab-lib.php';

function assertVis(bool $c, string $m): void {
    if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); }
}
function expectVisError(callable $fn, int $status, string $code, string $m): void {
    try { $fn(); assertVis(false, "$m (kein Fehler)"); }
    catch (HogcareCaseAssignmentException $e) {
        assertVis($e->status === $status && $e->errorCode === $code,
            "$m (got {$e->status}/{$e->errorCode})");
    }
}

// Endpunkt-Abbildung: nicht sichtbar = 404 ohne Existenzinfo.
$assignmentsEndpoint = (string)file_get_contents(__DIR__ . '/../public/api/case-assignments.php');
assertVis(str_contains($assignmentsEndpoint, 'hogcare_case_detail($db, $tenantId, $membershipId, $roles, $caseId)')
    && str_contains($assignmentsEndpoint, "'code' => 'case_not_found'"),
    'detail endpoint maps hidden case to 404');
$historyEndpoint = (string)file_get_contents(__DIR__ . '/../public/api/case-history.php');
assertVis(str_contains($historyEndpoint, 'hogcare_respond([\'error\' => \'Fall nicht gefunden.\'], 404)'),
    'history endpoint maps hidden case to 404');

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "assignment visibility tests ok (sqlite skipped)\n";
    exit(0);
}
$db = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec('PRAGMA foreign_keys = ON');
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT, name TEXT)');
$db->exec('CREATE TABLE stations (id INTEGER PRIMARY KEY, tenant_id INTEGER, slug TEXT, name TEXT, code TEXT, is_active INTEGER NOT NULL DEFAULT 1, UNIQUE(tenant_id, id))');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, display_name TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, role_key TEXT, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT, UNIQUE(tenant_id, id))');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT, PRIMARY KEY (membership_id, role_key))');
$db->exec("CREATE TABLE cases (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, station_id INTEGER NOT NULL,
  intake_at TEXT NOT NULL, case_number_year INTEGER NOT NULL, case_number_seq INTEGER NOT NULL, case_number TEXT NOT NULL, animal_name TEXT,
  intake_reason TEXT, weight_grams INTEGER, sex TEXT, age_class TEXT, condition_notes TEXT, notes TEXT,
  created_by_membership_id INTEGER NOT NULL, idempotency_key TEXT,
  status TEXT NOT NULL DEFAULT 'aktiv', closure_type TEXT, closed_at TEXT, closed_by_membership_id INTEGER,
  closure_note TEXT, release_requested_at TEXT, release_requested_by_membership_id INTEGER,
  master_data_version INTEGER NOT NULL DEFAULT 1,
  UNIQUE(tenant_id, id), UNIQUE(tenant_id, case_number))");
$db->exec('CREATE TABLE case_finder_details (tenant_id INTEGER NOT NULL, case_id INTEGER PRIMARY KEY, finder_name TEXT NOT NULL, find_location TEXT NOT NULL, finder_contact TEXT, delivered_by TEXT)');
$db->exec('CREATE TABLE case_contact_details (tenant_id INTEGER NOT NULL, case_id INTEGER PRIMARY KEY,
  name TEXT, street TEXT, postal_code TEXT, city TEXT, phone TEXT, mobile TEXT, email TEXT,
  relationship TEXT, note TEXT)');
$db->exec('CREATE TABLE case_person_details (tenant_id INTEGER NOT NULL, case_id INTEGER NOT NULL,
  person_role TEXT NOT NULL, name TEXT, street TEXT, postal_code TEXT, city TEXT, phone TEXT,
  mobile TEXT, email TEXT, relationship TEXT, note TEXT, PRIMARY KEY (case_id, person_role))');
$db->exec("CREATE TABLE places (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, station_id INTEGER NOT NULL,
  owner_membership_id INTEGER, created_by_membership_id INTEGER, name TEXT NOT NULL, location_kind TEXT NOT NULL,
  notes TEXT, capacity INTEGER NOT NULL DEFAULT 1, occupied_count INTEGER NOT NULL DEFAULT 0,
  is_active INTEGER NOT NULL DEFAULT 1, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
  UNIQUE(tenant_id, id))");
$db->exec('CREATE TABLE place_purposes (tenant_id INTEGER, place_id INTEGER, purpose TEXT, PRIMARY KEY (place_id, purpose))');
$db->exec("CREATE TABLE case_assignments (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL,
  case_id INTEGER NOT NULL, membership_id INTEGER NOT NULL, place_id INTEGER, phase TEXT NOT NULL,
  assigned_by_membership_id INTEGER NOT NULL, assigned_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  handover_note TEXT, ended_at TEXT, ended_by_membership_id INTEGER, end_reason TEXT, decline_reason TEXT,
  FOREIGN KEY (tenant_id, case_id) REFERENCES cases(tenant_id, id),
  FOREIGN KEY (tenant_id, membership_id) REFERENCES tenant_memberships(tenant_id, id))");
$db->exec('CREATE UNIQUE INDEX uq_assignment_active_case ON case_assignments (tenant_id, case_id) WHERE ended_at IS NULL');
$db->exec("CREATE TABLE case_history_entries (
  id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, case_id INTEGER NOT NULL,
  entry_type TEXT NOT NULL, entry_kind TEXT NOT NULL DEFAULT 'normal', occurred_at TEXT NOT NULL,
  recorded_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, author_membership_id INTEGER NOT NULL,
  phase_snapshot TEXT, weight_grams INTEGER, food_text TEXT, amount_value NUMERIC, amount_unit TEXT,
  excretion_status TEXT, note TEXT, corrects_entry_id INTEGER, correction_reason TEXT,
  idempotency_key TEXT NOT NULL,
  UNIQUE(tenant_id, id), UNIQUE(tenant_id, idempotency_key))");
$db->exec("CREATE TABLE case_samples (
  id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, case_id INTEGER NOT NULL,
  target_kind TEXT NOT NULL, sample_type TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'erstellt',
  label_code TEXT NOT NULL, collected_at TEXT NULL,
  submitted_by_membership_id INTEGER NOT NULL, received_by_membership_id INTEGER NULL, received_at TEXT NULL,
  finding_by_membership_id INTEGER NULL, finding_at TEXT NULL, finding_text TEXT NULL, recommendation_text TEXT NULL,
  rejected_by_membership_id INTEGER NULL, rejected_at TEXT NULL, rejection_reason TEXT NULL,
  lab_visible_until TEXT NULL, idempotency_key TEXT NULL,
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE (tenant_id, id), UNIQUE (tenant_id, label_code))");
$db->exec('CREATE TABLE audit_events (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER, actor_user_id INTEGER, action TEXT, event_type TEXT, entity_type TEXT, entity_id TEXT, metadata TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');

// Demo e.V. (1): 1 Personal, 2 Innen A, 3 Aussen B, 4 Labor,
// 5 Labor+Innen, 6 Tierarzt, 7 Leitung. Anderer e.V. (2): 8 Innen, 9 Personal.
$db->exec("INSERT INTO tenants VALUES (1,'demo-ev','Demo e.V.'),(2,'anderer-ev','Anderer e.V.')");
$db->exec("INSERT INTO stations VALUES (1,1,'demo','Demo-Station','DEMO',1),(2,2,'fremd','Fremde Station','FREMD',1)");
$people = [
    [1, 1, 'personal', ['stationspersonal']],
    [2, 1, 'innen-a', ['innenpaeppler']],
    [3, 1, 'aussen-b', ['aussenpaeppler']],
    [4, 1, 'labor', ['labor']],
    [5, 1, 'labor-innen', ['labor', 'innenpaeppler']],
    [6, 1, 'tierarzt', ['tierarzt']],
    [7, 1, 'leitung', ['stationsleitung']],
    [8, 2, 'fremd-innen', ['innenpaeppler']],
    [9, 2, 'fremd-personal', ['stationspersonal']],
];
foreach ($people as [$id, $tenantId, $name, $roleKeys]) {
    $db->exec("INSERT INTO users VALUES ($id,'$name@example.invalid','Demo $name',1)");
    $db->exec("INSERT INTO tenant_memberships VALUES ($id,$tenantId,$id,'member',1,NULL,NULL)");
    foreach ($roleKeys as $roleKey) {
        $db->exec("INSERT INTO membership_roles VALUES ($id,'$roleKey')");
    }
}
$roles = static fn(int $id): array => hogcare_membership_roles($db, $id);
$member = static fn(int $id): array => ['id' => $id, 'userId' => $id, 'roles' => $roles($id)];

$db->exec("INSERT INTO cases (id,tenant_id,station_id,intake_at,case_number_year,case_number_seq,case_number,intake_reason,created_by_membership_id)
  VALUES (1,1,1,'2026-12-24 10:00:00',2026,1,'2026-DEMO-0001','Demo Grund',1),
         (2,1,1,'2026-12-24 11:00:00',2026,2,'2026-DEMO-0002',NULL,1),
         (3,2,2,'2026-12-24 12:00:00',2026,1,'2026-FREMD-0001',NULL,9)");
$db->exec("INSERT INTO case_finder_details VALUES (1,1,'Geheim Finder','Geheim Ort','geheim@example.invalid','Geheim Ueberbringer')");
$db->exec("INSERT INTO case_contact_details VALUES (1,1,'Geheim Kontakt',NULL,NULL,'Geheim Ort',NULL,NULL,NULL,'Finder',NULL)");
$db->exec("INSERT INTO case_person_details VALUES
  (1,1,'finder_contact','Geheim Kontaktperson',NULL,NULL,'Geheim Ort',NULL,NULL,'geheim-kontakt@example.invalid',NULL,NULL),
  (1,1,'delivered_by','Geheim Ueberbringerperson',NULL,NULL,NULL,'01234 999999',NULL,NULL,NULL,NULL)");
$db->exec("INSERT INTO case_history_entries (tenant_id,case_id,entry_type,occurred_at,author_membership_id,phase_snapshot,weight_grams,idempotency_key)
  VALUES (1,1,'weight','2026-12-24 12:00:00',2,'innen',450,'vis-hist-0001')");
$db->exec("INSERT INTO case_samples (id,tenant_id,case_id,target_kind,sample_type,status,label_code,submitted_by_membership_id)
  VALUES (1,1,1,'labor','kot','erstellt','2026-DEMO-0001-KOT-01',1)");

$listIds = static function (int $tenantId, int $membershipId) use ($db, $roles): array {
    return array_column(
        hogcare_case_list($db, $tenantId, $membershipId, $roles($membershipId))['cases'], 'id');
};
$historyVisible = static function (int $tenantId, int $membershipId, int $caseId) use ($db, $member): bool {
    try {
        hogcare_history_list($db, $tenantId, $member($membershipId), $caseId);
        return true;
    } catch (DomainException $e) {
        assertVis($e->getMessage() === 'case_not_found', 'history hidden as case_not_found (404)');
        return false;
    }
};
$assertAccess = static function (int $membershipId, bool $expected, string $label)
    use ($db, $roles, $listIds, $historyVisible): void {
    assertVis(in_array(1, $listIds(1, $membershipId), true) === $expected, "$label: list");
    assertVis((hogcare_case_detail($db, 1, $membershipId, $roles($membershipId), 1) !== null) === $expected,
        "$label: detail");
    assertVis($historyVisible(1, $membershipId, 1) === $expected, "$label: history");
};
$noFinderLeak = static function (mixed $payload, string $label): void {
    $json = (string)json_encode($payload);
    foreach (['Geheim', 'finder', 'findLocation', 'contactPerson', 'contactDetails', 'deliveredByDetails'] as $needle) {
        assertVis(!str_contains($json, $needle), "$label: no $needle");
    }
};

// --- Ausgangslage: Fall 1 an Innen A zugewiesen (echter Zuweisungspfad).
$a1 = hogcare_case_assign($db, 1, 1, $roles(1), 1, [
    'caseId' => 1, 'membershipId' => 2, 'expectedCurrentAssignmentId' => null,
])['assignmentId'];

$assertAccess(2, true, 'assigned carer A');
$detailA = hogcare_case_detail($db, 1, 2, $roles(2), 1);
assertVis($detailA['finder']['name'] === 'Geheim Finder', 'assigned carer sees finder');
assertVis($detailA['finder']['contactDetails']['email'] === 'geheim-kontakt@example.invalid'
  && $detailA['finder']['deliveredByDetails']['name'] === 'Geheim Ueberbringerperson',
  'assigned carer sees structured contact/deliverer (#159)');
assertVis(count(hogcare_history_list($db, 1, $member(2), 1)) === 1, 'assigned carer history entries');
assertVis(hogcare_case_list($db, 1, 2, $roles(2))['summary'] === null, 'carer gets no tenant summary');
$noFinderLeak(hogcare_case_list($db, 1, 2, $roles(2)), 'carer list');

// --- Offene faellige Gabe als Listen-Kennzeichen (#262): nur
// Boolean, keine Inhalte; aktive Anordnung ohne faellige Gabe
// oder ohne Freigabe zaehlt nicht, Labor nie.
$db->exec("CREATE TABLE case_medication_records (
  id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, case_id INTEGER NOT NULL,
  author_membership_id INTEGER NOT NULL, action TEXT NOT NULL,
  order_id INTEGER, target_id INTEGER, payload TEXT NOT NULL,
  warnings TEXT, idempotency_key TEXT NOT NULL, recorded_at TEXT NOT NULL)");
$medStart = time() - 3600;
$medPayload = static fn(string $endsAt, ?string $startsAt = null): string =>
    (string)json_encode(['name' => 'Demo-Mittel', 'intervalMinutes' => 60,
        'startsAt' => $startsAt ?? gmdate('Y-m-d\TH:i:s\Z', $medStart),
        'endsAt' => $endsAt]);
$future = gmdate('Y-m-d\TH:i:s\Z', time() + 86400);
$past = gmdate('Y-m-d\TH:i:s\Z', time() - 86400);
$med = $db->prepare('INSERT INTO case_medication_records
  (id,tenant_id,case_id,author_membership_id,action,order_id,target_id,payload,idempotency_key,recorded_at)
  VALUES (?,?,?,?,?,?,?,?,?,?)');
$med->execute([1,1,1,1,'order',null,null,$medPayload($future),'vis-med-1','2026-12-24 12:00:00']);
$med->execute([2,1,2,1,'order',null,null,$medPayload($future),'vis-med-2','2026-12-24 12:00:00']);
$med->execute([3,1,2,1,'stop',2,null,'{}','vis-med-3','2026-12-24 13:00:00']);
$med->execute([4,1,2,1,'order',null,null,$medPayload($past),'vis-med-4','2026-12-24 12:00:00']);
$carerCases = hogcare_case_list($db, 1, 2, $roles(2))['cases'];
assertVis(count($carerCases) === 1
    && $carerCases[0]['hasDueMedicationDose'] === false,
    'carer without grant sees no dose button despite due dose');
// Freigabe fuer die aktuelle Zuweisung: jetzt faellige Gabe sichtbar.
$med->execute([6,1,1,1,'grant',null,$a1,
    (string)json_encode(['personId' => 2]),'vis-med-6','2026-12-24 12:30:00']);
$carerCases = hogcare_case_list($db, 1, 2, $roles(2))['cases'];
assertVis($carerCases[0]['hasDueMedicationDose'] === true,
    'assigned carer with grant sees due dose flag');
assertVis(!str_contains((string)json_encode($carerCases), 'Demo-Mittel'),
    'medication flag leaks no order content');
$staffFlags = array_column(
    hogcare_case_list($db, 1, 1, $roles(1))['cases'],
    'hasDueMedicationDose', 'id');
assertVis(($staffFlags[1] ?? null) === true
    && ($staffFlags[2] ?? null) === false,
    'stopped/ended orders have no due dose');
assertVis(hogcare_case_due_medication_doses($db, 1, [1, 2], $roles(4)) === [],
    'labor gets no dose flag');
assertVis(hogcare_case_due_medication_doses($db, 2, [1], $roles(9)) === [],
    'cross-tenant dose flag empty');
// Zukuenftiger Start und Versionsluecke sind nicht aktiv (#262).
$med->execute([5,1,2,1,'order',null,null,$medPayload(
    gmdate('Y-m-d\TH:i:s\Z', time() + 2 * 86400),
    gmdate('Y-m-d\TH:i:s\Z', time() + 86400)),'vis-med-5','2026-12-24 12:00:00']);
$staffFlags = array_column(
    hogcare_case_list($db, 1, 1, $roles(1))['cases'],
    'hasDueMedicationDose', 'id');
assertVis(($staffFlags[2] ?? null) === false,
    'future order has no due dose yet');
// Alle faelligen Gaben dokumentiert: Anordnung weiter aktiv,
// aber keine offene Gabe faellig -> kein Button (2026-DEMO-0006).
$dueStart = $medStart;
foreach ([$dueStart, $dueStart + 3600] as $i => $dueAt) {
    $med->execute([10 + $i,1,1,2,'event',1,1,
        (string)json_encode(['dueAt' => gmdate('Y-m-d\TH:i:s\Z', $dueAt),
            'status' => 'gegeben']),
        'vis-med-event-' . $i,'2026-12-24 13:00:00']);
}
$carerCases = hogcare_case_list($db, 1, 2, $roles(2))['cases'];
assertVis($carerCases[0]['hasDueMedicationDose'] === false,
    'active order without open due dose shows no button');
$staffFlags = array_column(
    hogcare_case_list($db, 1, 1, $roles(1))['cases'],
    'hasDueMedicationDose', 'id');
assertVis(($staffFlags[1] ?? null) === false,
    'staff also sees no button without open due dose');
// Kalenderfenster der Akte (Berliner Mitternacht minus 13 Tage):
// einzige offene Gabe kurz vor Fensterbeginn, naechste erst in
// 30 Tagen -> kein Button, obwohl sie im rollierenden
// 14x24h-Fenster laege und die Akte sie nicht laedt.
$windowStart = (new DateTimeImmutable('@' . time()))
    ->setTimezone(new DateTimeZone('Europe/Berlin'))
    ->setTime(0, 0)->modify('-13 days')->getTimestamp();
$med->execute([7,1,2,1,'order',null,null,(string)json_encode([
        'name' => 'Demo-Mittel', 'intervalMinutes' => 43200,
        'startsAt' => gmdate('Y-m-d\TH:i:s\Z', $windowStart - 3600),
        'endsAt' => $future]),'vis-med-7','2026-12-24 12:00:00']);
$staffFlags = array_column(
    hogcare_case_list($db, 1, 1, $roles(1))['cases'],
    'hasDueMedicationDose', 'id');
assertVis(($staffFlags[2] ?? null) === false,
    'due dose before case calendar window shows no button');
// Kaputte Freigabe/Widerruf und kaputte Revision: fail-closed.
$med->execute([20,1,1,1,'order',null,null,$medPayload($future),
    'vis-med-20','2026-12-24 14:00:00']);
$carerCases = hogcare_case_list($db, 1, 2, $roles(2))['cases'];
assertVis($carerCases[0]['hasDueMedicationDose'] === true,
    'new due order with valid grant shows button again');
$med->execute([21,1,1,1,'revoke',null,$a1,
    (string)json_encode(['personId' => 0]),'vis-med-21','2026-12-24 14:05:00']);
$carerCases = hogcare_case_list($db, 1, 2, $roles(2))['cases'];
assertVis($carerCases[0]['hasDueMedicationDose'] === false,
    'malformed revoke invalidates grant state fail-closed');
$med->execute([22,1,1,1,'grant',null,$a1,
    (string)json_encode(['personId' => 2]),'vis-med-22','2026-12-24 14:10:00']);
$carerCases = hogcare_case_list($db, 1, 2, $roles(2))['cases'];
assertVis($carerCases[0]['hasDueMedicationDose'] === true,
    'later valid grant restores due dose flag');
$med->execute([23,1,1,1,'grant',null,$a1,'kaputt',
    'vis-med-23','2026-12-24 14:15:00']);
$carerCases = hogcare_case_list($db, 1, 2, $roles(2))['cases'];
assertVis($carerCases[0]['hasDueMedicationDose'] === false,
    'malformed grant invalidates grant state fail-closed');
$med->execute([24,1,1,1,'grant',null,$a1,
    (string)json_encode(['personId' => 2]),'vis-med-24','2026-12-24 14:20:00']);
$med->execute([25,1,1,1,'revise',20,null,
    (string)json_encode(['name' => 'Demo-Mittel', 'intervalMinutes' => 60,
        'endsAt' => $future]),'vis-med-25','2026-12-24 14:25:00']);
$carerCases = hogcare_case_list($db, 1, 2, $roles(2))['cases'];
assertVis($carerCases[0]['hasDueMedicationDose'] === false,
    'malformed later revision invalidates order fail-closed');
$staffFlags = array_column(
    hogcare_case_list($db, 1, 1, $roles(1))['cases'],
    'hasDueMedicationDose', 'id');
assertVis(($staffFlags[1] ?? null) === false,
    'malformed later revision also hides button for staff');

$assertAccess(3, false, 'unassigned carer B');
assertVis($listIds(1, 3) === [], 'unassigned carer list empty');
$assertAccess(5, false, 'labor+carer unassigned');

// Labor allein: Liste 403, Detail/Verlauf 404, Probe finderfrei sichtbar.
expectVisError(fn() => hogcare_case_list($db, 1, 4, $roles(4)), 403, 'cases_forbidden', 'labor list 403');
assertVis(hogcare_case_detail($db, 1, 4, $roles(4), 1) === null, 'labor detail hidden');
assertVis(!$historyVisible(1, 4, 1), 'labor history hidden');
$labActor = ['userId' => 4, 'membershipId' => 4, 'roles' => $roles(4)];
$labList = hogcare_lab_list($db, 1, $labActor, '2026-12-24 13:00:00');
assertVis(count($labList) === 1 && $labList[0]['caseNumber'] === '2026-DEMO-0001', 'labor sees pending sample');
$noFinderLeak($labList, 'labor dto');

// Tierarzt: Liste/Detail/Verlauf ja, Finder/Kontakt nie.
$assertAccess(6, true, 'vet');
$detailVet = hogcare_case_detail($db, 1, 6, $roles(6), 1);
assertVis(!isset($detailVet['finder']) && !isset($detailVet['contactPerson']), 'vet detail without finder/contact');
$noFinderLeak($detailVet, 'vet detail');
$noFinderLeak(hogcare_case_list($db, 1, 6, $roles(6)), 'vet list');

// Station/Leitung: alles inkl. Finder.
$assertAccess(1, true, 'station staff');
$assertAccess(7, true, 'station lead');
assertVis(hogcare_case_detail($db, 1, 7, $roles(7), 1)['finder']['name'] === 'Geheim Finder', 'lead finder');

// Cross-Tenant: fremder Fall und fremder Verein bleiben 404/leer.
assertVis(hogcare_case_detail($db, 1, 1, $roles(1), 3) === null, 'foreign case detail hidden');
assertVis(!$historyVisible(1, 1, 3), 'foreign case history hidden');
assertVis(!in_array(3, $listIds(1, 1), true), 'foreign case not in list');
assertVis(hogcare_case_detail($db, 2, 9, $roles(9), 1) === null, 'demo case hidden in foreign tenant');
assertVis(!$historyVisible(2, 9, 1), 'demo history hidden in foreign tenant');
assertVis($listIds(2, 9) === [3], 'foreign tenant list only own cases');
assertVis($listIds(2, 8) === [], 'foreign unassigned carer list empty');
assertVis(hogcare_lab_list($db, 2, ['userId' => 9, 'membershipId' => 9, 'roles' => $roles(9)],
    '2026-12-24 13:00:00') === [], 'no sample leak cross-tenant');

// --- Uebergabe A -> B: A verliert sofort, B gewinnt, Historie bleibt.
$a2 = hogcare_case_assign($db, 1, 1, $roles(1), 1, [
    'caseId' => 1, 'membershipId' => 3, 'expectedCurrentAssignmentId' => $a1,
])['assignmentId'];
$assertAccess(2, false, 'previous carer A after handover');
$assertAccess(3, true, 'new carer B after handover');
$historyB = hogcare_history_list($db, 1, $member(3), 1);
assertVis(count($historyB) === 1 && $historyB[0]['authorMembershipId'] === 2,
    'history stays attributed to previous carer');

// --- Entzug: B verliert Liste/Detail/Verlauf.
hogcare_case_unassign($db, 1, 1, $roles(1), 1, [
    'caseId' => 1, 'expectedCurrentAssignmentId' => $a2,
]);
$assertAccess(3, false, 'carer B after unassign');
$assertAccess(1, true, 'station after unassign');

// --- Labor+Innen zugewiesen: Fallzugriff ueber Paeppler, aber
// harte Labor-Sperre: kein Finder/Kontakt, Labor-DTO finderfrei.
$a3 = hogcare_case_assign($db, 1, 1, $roles(1), 1, [
    'caseId' => 1, 'membershipId' => 5, 'expectedCurrentAssignmentId' => null,
])['assignmentId'];
$assertAccess(5, true, 'labor+carer assigned');
$laborCarerDetail = hogcare_case_detail($db, 1, 5, $roles(5), 1);
assertVis(!isset($laborCarerDetail['finder'])
    && !isset($laborCarerDetail['contactPerson']),
    'labor+carer detail without finder/contact');
$labCarerList = hogcare_lab_list($db, 1,
    ['userId' => 5, 'membershipId' => 5, 'roles' => $roles(5)], '2026-12-24 13:00:00');
assertVis(count($labCarerList) === 1, 'labor+carer sees sample');
$noFinderLeak($labCarerList, 'labor+carer lab dto');
hogcare_case_unassign($db, 1, 1, $roles(1), 1, [
    'caseId' => 1, 'expectedCurrentAssignmentId' => $a3,
]);
$assertAccess(5, false, 'labor+carer after unassign');

// --- Abschluss: zugewiesener Paeppler verliert, Station/Tierarzt lesen weiter.
$a4 = hogcare_case_assign($db, 1, 1, $roles(1), 1, [
    'caseId' => 1, 'membershipId' => 2, 'expectedCurrentAssignmentId' => null,
])['assignmentId'];
$assertAccess(2, true, 'carer A before close');
hogcare_case_close($db, 1, 1, $roles(1), 1, ['caseId' => 1, 'closureType' => 'auswilderung']);
$assertAccess(2, false, 'carer A after close');
$assertAccess(1, true, 'station after close');
$assertAccess(6, true, 'vet after close');
assertVis(!isset(hogcare_case_detail($db, 1, 6, $roles(6), 1)['finder']), 'vet after close still no finder');
expectVisError(fn() => hogcare_case_list($db, 1, 4, $roles(4)), 403, 'cases_forbidden', 'labor list 403 after close');
assertVis(hogcare_case_detail($db, 1, 4, $roles(4), 1) === null, 'labor detail hidden after close');

echo "assignment visibility tests ok\n";

// Vorschau-Neuanstoß nach abgebrochenem Preview-Deploy.
