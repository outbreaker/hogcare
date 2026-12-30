<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/lab-lib.php';
function assertTrue(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }
function assertLabError(callable $fn, int $status, string $code, string $m): void {
    try {
        $fn();
    } catch (HogcareLabException $e) {
        assertTrue($e->status === $status && $e->errorCode === $code,
            "$m (got {$e->status}/{$e->errorCode}: {$e->getMessage()})");
        return;
    }
    assertTrue(false, "$m (no exception)");
}

// Rechte-Matrix (#19/#30): Labor nur pending+result, kein manage/submit,
// kein finder.view; Paeppler nur submit; Personal manage.
assertTrue(hogcare_lab_capabilities(['labor']) === ['manage' => false, 'labor' => true, 'submit' => false], 'labor caps');
assertTrue(hogcare_lab_capabilities(['stationspersonal'])['manage'], 'personal manage');
assertTrue(hogcare_lab_capabilities(['innenpaeppler']) === ['manage' => false, 'labor' => false, 'submit' => true], 'innen submit');
assertTrue(hogcare_lab_capabilities(['tierarzt']) === ['manage' => false, 'labor' => false, 'submit' => false], 'tierarzt none');
assertTrue(hogcare_lab_capabilities(['stationsleitung'])['manage'], 'leitung manage');
assertTrue(hogcare_lab_capabilities(['admin'])['manage'], 'admin manage via *');
// Union: Labor+Personal sieht alles ueber Personal, DTO bleibt finderfrei.
assertTrue(hogcare_lab_capabilities(['labor', 'stationspersonal'])['manage'], 'union labor+personal manage');
assertTrue(!hogcare_role_can('labor', 'finder.view'), 'labor nie finder.view');
assertTrue(hogcare_lab_visible_until('2026-12-24 10:00:00') === '2027-01-07 10:00:00', '14 tage fenster');

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { echo "lab tests ok (sqlite skipped)\n"; exit(0); }
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys = ON');
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT, name TEXT)');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, display_name TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, role_key TEXT, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT, UNIQUE (tenant_id, id))');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT, PRIMARY KEY (membership_id, role_key))');
$db->exec('CREATE TABLE stations (id INTEGER PRIMARY KEY, tenant_id INTEGER, slug TEXT, name TEXT, code TEXT, is_active INTEGER NOT NULL DEFAULT 1, UNIQUE (tenant_id, id))');
$db->exec("CREATE TABLE cases (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, station_id INTEGER NOT NULL,
  intake_at TEXT, case_number TEXT, animal_name TEXT, intake_reason TEXT,
  weight_grams INTEGER, sex TEXT, age_class TEXT,
  status TEXT NOT NULL DEFAULT 'aktiv', closure_type TEXT, closed_at TEXT,
  UNIQUE (tenant_id, id),
  FOREIGN KEY (tenant_id, station_id) REFERENCES stations(tenant_id, id))");
$db->exec('CREATE TABLE places (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, capacity INTEGER, occupied_count INTEGER)');
$db->exec("CREATE TABLE case_assignments (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL,
  case_id INTEGER NOT NULL, membership_id INTEGER NOT NULL, place_id INTEGER,
  phase TEXT NOT NULL DEFAULT 'innen', assigned_by_membership_id INTEGER NOT NULL,
  assigned_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, handover_note TEXT,
  ended_at TEXT, end_reason TEXT, decline_reason TEXT)");
// Finder-Tabelle existiert, darf aber nie im Labor-DTO auftauchen.
$db->exec('CREATE TABLE case_finder_details (tenant_id INTEGER, case_id INTEGER PRIMARY KEY, finder_name TEXT, find_location TEXT, finder_contact TEXT, delivered_by TEXT)');
$db->exec('CREATE TABLE case_history_entries (id INTEGER PRIMARY KEY, tenant_id INTEGER, case_id INTEGER,
  entry_type TEXT, entry_kind TEXT, occurred_at TEXT, author_membership_id INTEGER, phase_snapshot TEXT,
  weight_grams INTEGER, food_text TEXT, amount_value REAL, amount_unit TEXT, excretion_status TEXT,
  note TEXT, corrects_entry_id INTEGER)');
$db->exec('CREATE TABLE case_clinical_entries (id INTEGER PRIMARY KEY, tenant_id INTEGER, case_id INTEGER,
  entry_type TEXT, entry_kind TEXT, occurred_at TEXT, author_membership_id INTEGER,
  list_label_snapshot TEXT, free_text TEXT, corrects_entry_id INTEGER)');
$db->exec('CREATE TABLE audit_events (id INTEGER PRIMARY KEY, tenant_id INTEGER, actor_user_id INTEGER, action TEXT, event_type TEXT, entity_type TEXT, entity_id TEXT, metadata TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
// Spiegel der Migration 016 (SQLite-Dialekt, gleiche Constraints).
$db->exec("CREATE TABLE case_samples (
  id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, case_id INTEGER NOT NULL,
  target_kind TEXT NOT NULL, sample_type TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'erstellt',
  label_code TEXT NOT NULL, collected_at TEXT NULL,
  submitted_by_membership_id INTEGER NOT NULL, received_by_membership_id INTEGER NULL, received_at TEXT NULL,
  finding_by_membership_id INTEGER NULL, finding_at TEXT NULL, finding_text TEXT NULL, recommendation_text TEXT NULL,
  rejected_by_membership_id INTEGER NULL, rejected_at TEXT NULL, rejection_reason TEXT NULL,
  lab_visible_until TEXT NULL, idempotency_key TEXT NULL,
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE (tenant_id, id), UNIQUE (tenant_id, label_code), UNIQUE (tenant_id, idempotency_key),
  FOREIGN KEY (tenant_id, case_id) REFERENCES cases(tenant_id, id),
  FOREIGN KEY (tenant_id, submitted_by_membership_id) REFERENCES tenant_memberships(tenant_id, id),
  CHECK (target_kind IN ('station','labor')),
  CHECK (sample_type IN ('urin','kot','haut','blut','parasiten','sonstige')),
  CHECK (status IN ('erstellt','angenommen','befundet','abgelehnt','storniert'))
)");
// Demo e.V. (1): Personal 11, Labor 12, Innen 13, Tierarzt 14, Labor+Personal 15.
// Anderer e.V. (2): Personal 21. Nur fiktive Daten.
$db->exec("INSERT INTO tenants VALUES (1,'demo-ev','Demo e.V.'),(2,'anderer-ev','Anderer e.V.')");
$db->exec("INSERT INTO users VALUES (1,'p@example.invalid','Demo Personal',1),(2,'l@example.invalid','Demo Labor',1),
  (3,'i@example.invalid','Demo Innen',1),(4,'t@example.invalid','Demo Tierarzt',1),
  (5,'lp@example.invalid','Demo Labor Personal',1),(6,'f@example.invalid','Fremd Personal',1),
  (7,'leitung@example.invalid','Demo Leitung',1),(8,'i2@example.invalid','Demo Innen Zwei',1),
  (9,'li@example.invalid','Demo Labor Innen',1)");
$db->exec("INSERT INTO tenant_memberships VALUES (11,1,1,'member',1,NULL,NULL),(12,1,2,'member',1,NULL,NULL),(13,1,3,'member',1,NULL,NULL),
  (14,1,4,'member',1,NULL,NULL),(15,1,5,'member',1,NULL,NULL),(16,1,7,'member',1,NULL,NULL),(17,1,8,'member',1,NULL,NULL),
  (18,1,9,'member',1,NULL,NULL),(21,2,6,'member',1,NULL,NULL)");
$db->exec("INSERT INTO stations VALUES (1,1,'demo','Demo-Station','DEMO',1),(2,2,'fremd','Fremd-Station','FREMD',1)");
$db->exec("INSERT INTO cases (id,tenant_id,station_id,intake_at,case_number,animal_name,intake_reason,weight_grams,sex,age_class,status) VALUES
  (101,1,1,'2026-12-20 09:00:00','2026-DEMO-0001','Demo-Tier','Geheim Aufnahmegrund',420,'weiblich','adult','aktiv'),
  (102,1,1,'2026-12-20 09:00:00','2026-DEMO-0002',NULL,NULL,NULL,NULL,NULL,'aktiv'),
  (103,1,1,'2026-12-20 09:00:00','2026-DEMO-0003',NULL,NULL,NULL,NULL,NULL,'abgeschlossen'),
  (201,2,2,'2026-12-20 09:00:00','2026-FREMD-0001',NULL,NULL,NULL,NULL,NULL,'aktiv')");
$db->exec("INSERT INTO case_assignments (tenant_id,case_id,membership_id,phase,assigned_by_membership_id)
  VALUES (1,101,13,'innen',11),(1,103,13,'innen',11)");
$db->exec("INSERT INTO case_finder_details VALUES (1,101,'Geheim Finder','Geheim Ort','geheim@example.invalid','Geheim Ueberbringer')");
// Pflegeaktivitaeten (#167): wirksam, korrigiert (nur Kopf), ungueltig (weg).
$db->exec("INSERT INTO case_history_entries VALUES
  (1,1,101,'weight','normal','2026-12-23 09:00:00',13,'innen',450,NULL,NULL,NULL,NULL,NULL,NULL),
  (2,1,101,'feeding','normal','2026-12-23 10:00:00',13,'innen',NULL,'Alt Futter',1,'stueck',NULL,NULL,NULL),
  (3,1,101,'feeding','correction','2026-12-23 10:00:00',13,'innen',NULL,'Geheim Futter',1.5,'stueck',NULL,'Geheim Notiz',2),
  (4,1,101,'observation','normal','2026-12-23 11:00:00',13,'innen',NULL,NULL,NULL,NULL,NULL,'Alt Beobachtung',NULL),
  (5,1,101,'observation','void','2026-12-23 11:00:00',13,'innen',NULL,NULL,NULL,NULL,NULL,NULL,4),
  (6,1,101,'feces','normal','2026-12-24 07:00:00',13,'innen',NULL,NULL,NULL,NULL,'auffaellig','weich',NULL),
  (7,2,201,'weight','normal','2026-12-23 09:00:00',21,'station',999,NULL,NULL,NULL,NULL,'Fremd Aktivitaet',NULL),
  (8,1,101,'medication','normal','2026-12-24 08:00:00',11,'station',NULL,'Geheim Medikament',NULL,NULL,NULL,'Geheim Notiz',NULL)");
$db->exec("INSERT INTO case_clinical_entries VALUES
  (1,1,101,'diagnosis','normal','2026-12-21 09:00:00',11,'Demo Diagnose','Geheim Freitext',NULL),
  (2,1,101,'treatment','normal','2026-12-21 10:00:00',11,NULL,'Geheim Medikament 5 mg',NULL),
  (3,1,101,'finding','normal','2026-12-21 11:00:00',11,'Alt Befund',NULL,NULL),
  (4,1,101,'finding','void','2026-12-21 11:00:00',11,NULL,NULL,3)");
$personal = ['userId' => 1, 'membershipId' => 11, 'roles' => ['stationspersonal']];
$db->exec("INSERT INTO membership_roles VALUES (11,'stationspersonal'),(12,'labor'),(13,'innenpaeppler'),
    (14,'tierarzt'),(15,'labor'),(15,'stationspersonal'),(16,'stationsleitung'),
    (17,'innenpaeppler'),(18,'labor'),(18,'innenpaeppler'),(21,'stationspersonal')");
$labor = ['userId' => 2, 'membershipId' => 12, 'roles' => ['labor']];
$innen = ['userId' => 3, 'membershipId' => 13, 'roles' => ['innenpaeppler']];
$tierarzt = ['userId' => 4, 'membershipId' => 14, 'roles' => ['tierarzt']];
$laborPersonal = ['userId' => 5, 'membershipId' => 15, 'roles' => ['labor', 'stationspersonal']];
$fremd = ['userId' => 6, 'membershipId' => 21, 'roles' => ['stationspersonal']];
$leitung = ['userId' => 7, 'membershipId' => 16, 'roles' => ['stationsleitung']];
$innen2 = ['userId' => 8, 'membershipId' => 17, 'roles' => ['innenpaeppler']];
// Labor+Paeppler ohne Zuweisung zu Fall 101 (Rollen-Union).
$laborInnen = ['userId' => 9, 'membershipId' => 18, 'roles' => ['labor', 'innenpaeppler']];
$now = '2026-12-24 10:00:00';

// Anlegen Ziel Labor + Ziel Station, Label je Fall fortlaufend.
$created = hogcare_lab_create($db, 1, $personal, [
    'caseId' => 101, 'targetKind' => 'labor', 'sampleType' => 'kot',
    'collectedAt' => '2026-12-24T08:30', 'idempotencyKey' => 'lab-test-key-1',
], $now);
assertTrue(!$created['replayed'] && $created['sample']['labelCode'] === '2026-DEMO-0001-KOT-01', 'label labor probe');
assertTrue($created['sample']['status'] === 'erstellt' && $created['sample']['canReceive'], 'erstellt canReceive');
$stationProbe = hogcare_lab_create($db, 1, $personal, [
    'caseId' => 101, 'targetKind' => 'station', 'sampleType' => 'urin',
    'collectedAt' => null, 'idempotencyKey' => 'lab-test-key-2',
], $now)['sample'];
assertTrue($stationProbe['labelCode'] === '2026-DEMO-0001-URIN-02', 'label station probe seq');
// Idempotency: Replay identisch, abweichend 409, kein zweiter Datensatz.
$replay = hogcare_lab_create($db, 1, $personal, [
    'caseId' => 101, 'targetKind' => 'labor', 'sampleType' => 'kot',
    'collectedAt' => '2026-12-24T08:30', 'idempotencyKey' => 'lab-test-key-1',
], $now);
assertTrue($replay['replayed'] && $replay['sample']['id'] === $created['sample']['id'], 'idempotency replay');
assertLabError(fn() => hogcare_lab_create($db, 1, $personal, [
    'caseId' => 101, 'targetKind' => 'station', 'sampleType' => 'kot',
    'collectedAt' => '2026-12-24T08:30', 'idempotencyKey' => 'lab-test-key-1',
], $now), 409, 'idempotency_conflict', 'idempotency abweichend 409');
assertTrue((int)$db->query('SELECT COUNT(*) FROM case_samples')->fetchColumn() === 2, 'kein duplikat');
// Validierung + Rechte beim Anlegen.
assertLabError(fn() => hogcare_lab_create($db, 1, $labor, [
    'caseId' => 101, 'targetKind' => 'labor', 'sampleType' => 'kot', 'idempotencyKey' => 'lab-test-key-3',
], $now), 403, 'samples_forbidden', 'labor legt nie an');
$innenProbe = hogcare_lab_create($db, 1, $innen, [
    'caseId' => 101, 'targetKind' => 'station', 'sampleType' => 'parasiten', 'idempotencyKey' => 'lab-test-key-4',
], $now)['sample'];
assertTrue($innenProbe['targetKind'] === 'station' && !$innenProbe['canReceive'], 'zugewiesener paeppler legt stationsprobe an');
assertLabError(fn() => hogcare_lab_create($db, 1, $innen, [
    'caseId' => 101, 'targetKind' => 'labor', 'sampleType' => 'kot', 'idempotencyKey' => 'lab-test-key-4b',
], $now), 403, 'samples_forbidden', 'paeppler kein direktes laborziel');
assertLabError(fn() => hogcare_lab_create($db, 1, $innen2, [
    'caseId' => 101, 'targetKind' => 'station', 'sampleType' => 'kot', 'idempotencyKey' => 'lab-test-key-4c',
], $now), 404, 'case_not_found', 'nicht zugewiesener paeppler 404');
assertLabError(fn() => hogcare_lab_create($db, 1, $innen, [
    'caseId' => 102, 'targetKind' => 'station', 'sampleType' => 'kot', 'idempotencyKey' => 'lab-test-key-4d',
], $now), 404, 'case_not_found', 'unzugewiesener fall paeppler 404');
assertLabError(fn() => hogcare_lab_create($db, 1, $innen, [
    'caseId' => 103, 'targetKind' => 'station', 'sampleType' => 'kot', 'idempotencyKey' => 'lab-test-key-4e',
], $now), 409, 'case_closed', 'abgeschlossener fall paeppler 409');
assertLabError(fn() => hogcare_lab_create($db, 1, $personal, [
    'caseId' => 103, 'targetKind' => 'labor', 'sampleType' => 'kot', 'idempotencyKey' => 'lab-test-key-4f',
], $now), 409, 'case_closed', 'abgeschlossener fall personal 409');
assertLabError(fn() => hogcare_lab_create($db, 1, $leitung, [
    'caseId' => 101, 'targetKind' => 'labor', 'sampleType' => 'kot', 'idempotencyKey' => 'lab-test-key-1',
], $now), 409, 'idempotency_conflict', 'fremder replay-key keine daten');
assertLabError(fn() => hogcare_lab_create($db, 1, $personal, [
    'caseId' => 201, 'targetKind' => 'labor', 'sampleType' => 'kot', 'idempotencyKey' => 'lab-test-key-5',
], $now), 404, 'case_not_found', 'fremder fall 404');
assertLabError(fn() => hogcare_lab_create($db, 1, $personal, [
    'caseId' => 101, 'targetKind' => 'labor', 'sampleType' => 'kot',
    'collectedAt' => '2026-12-25T08:30', 'idempotencyKey' => 'lab-test-key-6',
], $now), 422, 'collected_invalid', 'entnahme zukunft 422');
assertLabError(fn() => hogcare_lab_create($db, 1, $personal, [
    'caseId' => 101, 'targetKind' => 'tierarzt', 'sampleType' => 'kot', 'idempotencyKey' => 'lab-test-key-9',
], $now), 422, 'target_invalid', 'ungueltiges ziel 422');
assertLabError(fn() => hogcare_lab_create($db, 1, $personal, [
    'caseId' => 101, 'targetKind' => 'labor', 'sampleType' => 'speichel', 'idempotencyKey' => 'lab-test-key-10',
], $now), 422, 'sample_type_invalid', 'ungueltige probenart 422');

// Labor-Sicht: nur Ziel Labor, DTO ohne Finder/Personen (strukturell).
$laborList = hogcare_lab_list($db, 1, $labor, $now);
assertTrue(count($laborList) === 1 && $laborList[0]['targetKind'] === 'labor', 'labor nur labor-proben');
$label = hogcare_lab_label_detail($db, 1, $created['sample']['id'], $labor, $now);
assertTrue($label['labelCode'] === '2026-DEMO-0001-KOT-01'
    && $label['caseNumber'] === '2026-DEMO-0001'
    && $label['sampleTypeLabel'] === 'Kot'
    && $label['stationName'] === 'Demo-Station' && $label['tenantName'] === 'Demo e.V.',
    'labor darf minimales etikett mit stations- und vereinsname lesen');
$labelJson = json_encode($label);
foreach (['Geheim', 'finder', 'finding', 'recommendation', 'rejection', 'contact'] as $needle) {
    assertTrue(!str_contains($labelJson, $needle), "etikett dto ohne $needle");
}
assertTrue($label['collectedAt'] === '2026-12-24T08:30:00' && $label['receivedAt'] === null,
    'etikett-datum optional und finderfrei');
assertLabError(fn() => hogcare_lab_label_detail($db, 1, $stationProbe['id'], $labor, $now),
    404, 'sample_not_found', 'labor etikett fuer stationsprobe 404');
assertLabError(fn() => hogcare_lab_label_detail($db, 2, $created['sample']['id'], $fremd, $now),
    404, 'sample_not_found', 'fremde probe etikett 404');
assertLabError(fn() => hogcare_lab_label_detail($db, 1, $created['sample']['id'], $tierarzt, $now),
    404, 'sample_not_found', 'unberechtigte probe etikett 404');
$longLabelCode = str_repeat('P', 96);
$stmt = $db->prepare('UPDATE case_samples SET label_code = ? WHERE tenant_id = 1 AND id = ?');
$stmt->execute([$longLabelCode, $created['sample']['id']]);
assertTrue(hogcare_lab_label_detail($db, 1, $created['sample']['id'], $labor, $now)['labelCode'] === $longLabelCode,
    'lange probenkennung bleibt vollstaendig im etikett dto');
$db->exec("UPDATE case_samples SET label_code = '2026-DEMO-0001-KOT-01' WHERE id = " . (int)$created['sample']['id']);
$labEndpoint = (string)file_get_contents(__DIR__ . '/../public/api/lab.php');
assertTrue(str_contains($labEndpoint, "filter_input(INPUT_GET, 'label', FILTER_UNSAFE_RAW) === '1'")
    && str_contains($labEndpoint, 'hogcare_lab_label_detail($db, $tenantId, $sampleId, $actor)'),
    'etikett endpoint uses authorized minimal dto');
$dtoJson = json_encode($laborList[0]);
foreach (['Geheim', 'finder', 'findLocation', 'Demo Personal', 'submittedBy'] as $needle) {
    assertTrue(!str_contains($dtoJson, $needle), "labor dto ohne $needle");
}
// DTO-Feld-Snapshot (#19): exakte finderfreie Feldliste einfrieren.
// Neue Felder nur mit Datenschutz-Review; Reihenfolge ist Teil des
// Snapshots, damit Erweiterungen bewusst auffallen.
$dtoFields = ['id', 'labelCode', 'caseId', 'caseNumber', 'stationId', 'sex', 'ageClass',
    'targetKind', 'targetLabel', 'sampleType', 'sampleTypeLabel', 'status', 'statusLabel',
    'collectedAt', 'createdAt', 'receivedAt', 'findingAt', 'finding', 'recommendation',
    'rejectedAt', 'rejectionReason', 'labVisibleUntil',
    'canReceive', 'canFinding', 'canReject', 'canCancel', 'visibilityReasons'];
assertTrue(array_keys($laborList[0]) === $dtoFields, 'dto snapshot labor');
assertTrue(array_keys(hogcare_lab_list($db, 1, $personal, $now)[0]) === $dtoFields, 'dto snapshot personal');
assertTrue(array_keys(hogcare_lab_list($db, 1, $innen, $now)[0]) === $dtoFields, 'dto snapshot paeppler');
assertTrue(array_keys($label) === ['id', 'labelCode', 'caseNumber', 'sampleTypeLabel',
    'collectedAt', 'receivedAt', 'stationName', 'tenantName'], 'etikett dto snapshot');
// Sichtbarkeits-Gruende je Rolle/Zusatzrolle (nur Codes, finderfrei).
assertTrue($laborList[0]['visibilityReasons'] === ['labor'], 'grund labor');
$personalById = array_column(hogcare_lab_list($db, 1, $personal, $now), null, 'id');
assertTrue($personalById[$created['sample']['id']]['visibilityReasons'] === ['station'], 'grund station');
$unionById = array_column(hogcare_lab_list($db, 1, $laborPersonal, $now), null, 'id');
assertTrue($unionById[$created['sample']['id']]['visibilityReasons'] === ['station', 'labor'], 'grund union station+labor');
assertTrue($unionById[$stationProbe['id']]['visibilityReasons'] === ['station'], 'grund union stationsprobe nur station');
$innenById = array_column(hogcare_lab_list($db, 1, $innen, $now), null, 'id');
assertTrue($innenById[$innenProbe['id']]['visibilityReasons'] === ['eigene_einreichung'], 'grund eigene einreichung');

// Fallakte zur Probe (#167): nur ueber sichtbare Probe, finderfrei,
// Pflegeaktivitaeten wirksam/neueste zuerst, keine Behandlung/Medikation.
$caseFile = hogcare_lab_case_file($db, 1, $created['sample']['id'], $labor, $now);
assertTrue(array_keys($caseFile) === ['caseNumber', 'animalName', 'stationName', 'statusLabel',
    'phaseLabel', 'intakeAt', 'intakeWeightGrams',
    'activities', 'hasMoreActivities', 'clinical', 'hasMoreClinical'], 'fallakte dto snapshot');
assertTrue(array_keys($caseFile['activities'][0]) === ['id', 'typeLabel', 'occurredAt',
    'phaseLabel', 'weightGrams', 'amountValue', 'amountUnitLabel', 'excretionLabel'],
    'fallakte aktivitaet nur strukturierte felder');
assertTrue(array_keys($caseFile['clinical'][0]) === ['id', 'typeLabel', 'occurredAt', 'label'],
    'fallakte klinisch nur label');
assertTrue($caseFile['animalName'] === 'Demo-Tier' && $caseFile['stationName'] === 'Demo-Station'
    && $caseFile['phaseLabel'] === 'Innenpflege' && $caseFile['intakeWeightGrams'] === 420,
    'fallakte basis');
assertTrue(array_column($caseFile['activities'], 'id') === [6, 3, 1],
    'fallakte nur wirksame aktivitaeten neueste zuerst');
assertTrue($caseFile['activities'][0]['typeLabel'] === 'Kot'
    && $caseFile['activities'][0]['excretionLabel'] === 'auffällig'
    && $caseFile['activities'][1]['amountValue'] === '1.5'
    && $caseFile['activities'][1]['amountUnitLabel'] === 'Stück',
    'fallakte aktivitaeten deutsch');
assertTrue(count($caseFile['clinical']) === 1
    && $caseFile['clinical'][0]['typeLabel'] === 'Diagnose'
    && $caseFile['clinical'][0]['label'] === 'Demo Diagnose', 'fallakte diagnose ohne behandlung');
$caseFileJson = json_encode($caseFile);
foreach (['Geheim', 'finder', 'Demo Innen', 'Demo Personal', 'author', 'Medikament',
    'Alt Futter', 'Alt Beobachtung', 'Alt Befund', 'Fremd Aktivitaet',
    'foodText', 'note', 'intakeReason', 'freeText'] as $needle) {
    assertTrue(!str_contains($caseFileJson, $needle), "fallakte dto ohne $needle");
}
assertLabError(fn() => hogcare_lab_case_file($db, 1, $stationProbe['id'], $labor, $now),
    404, 'sample_not_found', 'labor fallakte stationsprobe 404');
assertLabError(fn() => hogcare_lab_case_file($db, 2, $created['sample']['id'], $fremd, $now),
    404, 'sample_not_found', 'cross-tenant fallakte 404');
assertLabError(fn() => hogcare_lab_case_file($db, 1, $created['sample']['id'], $tierarzt, $now),
    404, 'sample_not_found', 'tierarzt fallakte 404');
assertTrue(hogcare_lab_case_file($db, 1, $innenProbe['id'], $innen, $now)['caseNumber'] === '2026-DEMO-0001',
    'eigene probe fallakte paeppler');
assertLabError(fn() => hogcare_lab_case_file($db, 1, $innenProbe['id'], $innen2, $now),
    404, 'sample_not_found', 'fremde paepplerin fallakte 404');
assertTrue(str_contains($labEndpoint, "filter_input(INPUT_GET, 'caseFile', FILTER_UNSAFE_RAW) === '1'")
    && str_contains($labEndpoint, 'hogcare_lab_case_file($db, $tenantId, $sampleId, $actor)'),
    'fallakte endpoint uses authorized dto');

assertTrue(count(hogcare_lab_list($db, 1, $personal, $now)) === 3, 'personal alle proben');
assertTrue(count(hogcare_lab_list($db, 1, $laborPersonal, $now)) === 3, 'union labor+personal alle');
assertTrue(count(hogcare_lab_list($db, 1, $innen, $now)) === 1, 'innen nur eigene probe');
// Rollen-Union: Labor+Paeppler ohne Zuweisung sieht die Labor-Queue
// (nur Ziel Labor, bearbeitbar), aber keine Stationsprobe.
$dualList = hogcare_lab_list($db, 1, $laborInnen, $now);
assertTrue(count($dualList) === 1 && $dualList[0]['targetKind'] === 'labor' && $dualList[0]['canReceive'],
    'labor+paeppler unzugewiesen labor-queue');
assertTrue($dualList[0]['visibilityReasons'] === ['labor'], 'grund labor+paeppler labor-queue');
assertLabError(fn() => hogcare_lab_list($db, 1, $tierarzt, $now), 403, 'samples_forbidden', 'tierarzt keine proben');
assertTrue(hogcare_lab_list($db, 2, $fremd, $now) === [], 'fremder verein leer');

// Annahme: Labor nur eigene Ziel-Probe, Stationsprobe fuer Labor 404.
$sampleId = $created['sample']['id'];
assertLabError(fn() => hogcare_lab_receive($db, 1, $labor, $stationProbe['id'], $now),
    404, 'sample_not_found', 'labor stationsprobe 404');
assertLabError(fn() => hogcare_lab_finding($db, 1, $labor, $sampleId, ['finding' => 'x'], $now),
    409, 'sample_status_conflict', 'befund vor annahme 409');
$received = hogcare_lab_receive($db, 1, $labor, $sampleId, $now);
assertTrue($received['status'] === 'angenommen' && $received['canFinding'] && !$received['canCancel'], 'labor annahme');
assertLabError(fn() => hogcare_lab_receive($db, 1, $labor, $sampleId, $now),
    409, 'sample_status_conflict', 'doppelte annahme 409');
assertLabError(fn() => hogcare_lab_cancel($db, 1, $labor, $sampleId, $now),
    403, 'samples_forbidden', 'labor kein storno');

// Befund + Empfehlung, danach 14 Tage lesend, kein Ueberschreiben/Storno.
$found = hogcare_lab_finding($db, 1, $labor, $sampleId, [
    'finding' => 'Parasiten nachgewiesen (fiktiv).', 'recommendation' => 'Erneute Kotprobe in 7 Tagen.',
], '2026-12-24 12:00:00');
assertTrue($found['status'] === 'befundet' && $found['labVisibleUntil'] === '2027-01-07T12:00:00', 'befund fenster');
assertTrue(!$found['canFinding'] && !$found['canReceive'], 'befundet nur lesend');
assertLabError(fn() => hogcare_lab_finding($db, 1, $labor, $sampleId, ['finding' => 'neu'], $now),
    409, 'sample_status_conflict', 'befund nicht ueberschreibbar');
assertLabError(fn() => hogcare_lab_cancel($db, 1, $personal, $sampleId, $now),
    409, 'sample_status_conflict', 'befundet kein storno');
// 14-Tage-Grenze exakt (Befund 2026-12-24 12:00 Berlin-Wandzeit,
// visible_until 2027-01-07 12:00:00): kurz vor sichtbar, exakt an
// der Grenze und danach unsichtbar/404 (Fensterende exklusiv).
assertTrue(count(hogcare_lab_list($db, 1, $labor, '2027-01-07 11:59:59')) === 1, 'befund kurz vor grenze sichtbar');
assertTrue(hogcare_lab_label_detail($db, 1, $sampleId, $labor, '2027-01-07 11:59:59')['id'] === $sampleId,
    'befund detail kurz vor grenze');
assertTrue(hogcare_lab_list($db, 1, $labor, '2027-01-07 12:00:00') === [], 'befund exakt an grenze unsichtbar');
assertLabError(fn() => hogcare_lab_label_detail($db, 1, $sampleId, $labor, '2027-01-07 12:00:00'),
    404, 'sample_not_found', 'befund detail exakt an grenze 404');
assertTrue(hogcare_lab_case_file($db, 1, $sampleId, $labor, '2027-01-07 11:59:59')['caseNumber'] === '2026-DEMO-0001',
    'fallakte kurz vor grenze sichtbar');
assertLabError(fn() => hogcare_lab_case_file($db, 1, $sampleId, $labor, '2027-01-07 12:00:00'),
    404, 'sample_not_found', 'fallakte exakt an grenze 404');
assertTrue(hogcare_lab_list($db, 1, $labor, '2027-01-07 12:00:01') === [], 'befund nach grenze unsichtbar');
assertLabError(fn() => hogcare_lab_receive($db, 1, $labor, $sampleId, '2027-01-07 12:00:01'),
    404, 'sample_not_found', 'befund transition nach grenze 404');
assertTrue(hogcare_lab_list($db, 1, $labor, '2027-01-08 12:00:00') === [], 'labor nach 14 tagen kein zugriff');
assertTrue(count(hogcare_lab_list($db, 1, $personal, '2027-01-08 12:00:00')) === 3, 'personal sieht weiter alles');

// Ablehnung ungenuegender Probe (Ziel Labor), Grund Pflicht, Fenster lesend.
$probe2 = hogcare_lab_create($db, 1, $personal, [
    'caseId' => 101, 'targetKind' => 'labor', 'sampleType' => 'blut', 'idempotencyKey' => 'lab-test-key-7',
], $now)['sample'];
hogcare_lab_receive($db, 1, $labor, $probe2['id'], $now);
assertLabError(fn() => hogcare_lab_reject($db, 1, $labor, $probe2['id'], ['reason' => ''], $now),
    422, 'reason_invalid', 'ablehnung ohne grund 422');
$rejected = hogcare_lab_reject($db, 1, $labor, $probe2['id'], ['reason' => 'Probe ausgelaufen (fiktiv).'], $now);
assertTrue($rejected['status'] === 'abgelehnt' && $rejected['labVisibleUntil'] === '2027-01-07T10:00:00', 'abgelehnt fenster');
assertLabError(fn() => hogcare_lab_label_detail($db, 1, $probe2['id'], $labor, $now),
    409, 'sample_label_unavailable', 'abgelehnte probe kein etikett');
// 14-Tage-Grenze exakt (Ablehnung 2026-12-24 10:00, visible_until
// 2027-01-07 10:00:00): kurz vor sichtbar, an/nach Grenze weg.
$laborIdsAt = fn(string $at): array => array_column(hogcare_lab_list($db, 1, $labor, $at), 'id');
assertTrue(in_array($probe2['id'], $laborIdsAt('2027-01-07 09:59:59'), true), 'ablehnung kurz vor grenze sichtbar');
assertTrue(!in_array($probe2['id'], $laborIdsAt('2027-01-07 10:00:00'), true), 'ablehnung exakt an grenze unsichtbar');
assertTrue(!in_array($probe2['id'], $laborIdsAt('2027-01-07 10:00:01'), true), 'ablehnung nach grenze unsichtbar');
assertLabError(fn() => hogcare_lab_receive($db, 1, $labor, $probe2['id'], '2027-01-07 10:00:01'),
    404, 'sample_not_found', 'ablehnung transition nach grenze 404');
// DST/Wandzeit: +14 Kalendertage ueber die Maerz-Umstellung bleibt
// gleiche Uhrzeit (Europe/Berlin), keine 336-Stunden-Rechnung.
assertTrue(hogcare_lab_visible_until('2027-03-20 10:00:00') === '2027-04-03 10:00:00', '14 tage dst wandzeit');

// Ziel Station: Annahme+Befund durch Personal, Labor sieht sie nie.
hogcare_lab_receive($db, 1, $personal, $stationProbe['id'], $now);
$stationFound = hogcare_lab_finding($db, 1, $personal, $stationProbe['id'], ['finding' => 'Unauffaellig (fiktiv).'], $now);
assertTrue($stationFound['status'] === 'befundet' && $stationFound['labVisibleUntil'] === null, 'station befund ohne laborfenster');
foreach (hogcare_lab_list($db, 1, $labor, $now) as $row) {
    assertTrue($row['targetKind'] === 'labor', 'labor nie stationsprobe');
}

// Storno durch Personal; Cross-Tenant-Aktion 404.
$probe3 = hogcare_lab_create($db, 1, $personal, [
    'caseId' => 101, 'targetKind' => 'labor', 'sampleType' => 'haut', 'idempotencyKey' => 'lab-test-key-8',
], $now)['sample'];
assertLabError(fn() => hogcare_lab_cancel($db, 2, $fremd, $probe3['id'], $now),
    404, 'sample_not_found', 'cross-tenant storno 404');
$cancelled = hogcare_lab_cancel($db, 1, $personal, $probe3['id'], $now);
assertTrue($cancelled['status'] === 'storniert', 'storno personal');
assertLabError(fn() => hogcare_lab_label_detail($db, 1, $probe3['id'], $personal, $now),
    409, 'sample_label_unavailable', 'stornierte probe kein etikett');
assertTrue(!in_array($probe3['id'], array_column(hogcare_lab_list($db, 1, $labor, $now), 'id'), true),
    'storniert fuer labor unsichtbar');

// Paeppler-Positivfall: selbst eingereichte Probe ist lesbar (Create
// ueber API erst mit Zuweisung, daher Direkt-Insert wie Strang A spaeter),
// fremde Proben bleiben unsichtbar.
$db->exec("INSERT INTO case_samples (tenant_id, case_id, target_kind, sample_type, status,
  label_code, submitted_by_membership_id) VALUES (1, 101, 'station', 'kot', 'erstellt',
  '2026-DEMO-0001-KOT-99', 13)");
$innenList = hogcare_lab_list($db, 1, $innen, $now);
assertTrue(count($innenList) === 2 && in_array('2026-DEMO-0001-KOT-99', array_column($innenList, 'labelCode'), true)
    && array_reduce($innenList, fn($ok, $row) => $ok && !$row['canReceive'] && !$row['canCancel'], true),
    'paeppler sieht nur eigene proben lesend');

// Submit-Sicht endet mit Zuweisung/Fallstatus: eigene Probe eines
// abgeschlossenen Falls ist trotz (Alt-)Zuweisung unsichtbar.
$db->exec("INSERT INTO case_samples (tenant_id, case_id, target_kind, sample_type, status,
  label_code, submitted_by_membership_id) VALUES (1, 103, 'station', 'kot', 'befundet',
  '2026-DEMO-0003-KOT-98', 13)");
assertTrue(count(hogcare_lab_list($db, 1, $innen, $now)) === 2,
    'abgeschlossener fall eigene probe unsichtbar');
// Uebergabe: Zuweisung an Innen Zwei, ehemalige Paepplerin sieht
// ihre eigenen Proben (inkl. Befund) nicht mehr, auch nicht per
// Idempotency-Replay oder Aktion (404 statt Existenz-Leak).
$db->exec("UPDATE case_assignments SET ended_at = '2026-12-24 11:00:00', end_reason = 'uebergabe'
  WHERE tenant_id = 1 AND case_id = 101 AND membership_id = 13 AND ended_at IS NULL");
$db->exec("INSERT INTO case_assignments (tenant_id,case_id,membership_id,phase,assigned_by_membership_id)
  VALUES (1,101,17,'innen',11)");
assertTrue(hogcare_lab_list($db, 1, $innen, $now) === [], 'ehemalige paepplerin keine proben');
assertTrue(hogcare_lab_list($db, 1, $innen2, $now) === [], 'neue paepplerin nicht fremde eigene proben');
assertLabError(fn() => hogcare_lab_receive($db, 1, $innen, $innenProbe['id'], $now),
    404, 'sample_not_found', 'ehemalige paepplerin aktion 404');
assertLabError(fn() => hogcare_lab_case_file($db, 1, $innenProbe['id'], $innen, $now),
    404, 'sample_not_found', 'ehemalige paepplerin fallakte 404');
assertLabError(fn() => hogcare_lab_create($db, 1, $innen, [
    'caseId' => 101, 'targetKind' => 'station', 'sampleType' => 'parasiten',
    'idempotencyKey' => 'lab-test-key-4',
], $now), 409, 'idempotency_conflict', 'ehemalige paepplerin replay ohne dto');
// Labor-Queue bleibt fuer Labor+Paeppler trotz fehlender Zuweisung
// nutzbar (Union), Stationsproben weiterhin unsichtbar.
foreach (hogcare_lab_list($db, 1, $laborInnen, '2026-12-24 11:30:00') as $row) {
    assertTrue($row['targetKind'] === 'labor', 'labor+paeppler nie stationsprobe');
}

// Pagination: kein stilles Abschneiden, offene Proben zuerst,
// Seiten per stabilem Cursor disjunkt und vollstaendig (Copilot PR #96).
$page1 = hogcare_lab_page($db, 1, $personal, $now, 2);
assertTrue($page1['hasMore'] && $page1['nextCursor'] !== null
    && count($page1['samples']) === 2, 'seite 1 hasMore+cursor');
assertTrue(array_reduce($page1['samples'],
    fn($ok, $row) => $ok && in_array($row['status'], ['erstellt', 'angenommen'], true), true),
    'offene proben zuerst');
$pagedIds = [];
$cursor = null;
do {
    $page = hogcare_lab_page($db, 1, $personal, $now, 2, $cursor);
    $pagedIds = [...$pagedIds, ...array_column($page['samples'], 'id')];
    $cursor = $page['nextCursor'];
} while ($page['hasMore']);
assertTrue($cursor === null, 'letzte seite ohne cursor');
$allIds = array_column(hogcare_lab_list($db, 1, $personal, $now, 200), 'id');
assertTrue($pagedIds === $allIds && count($pagedIds) === count(array_unique($pagedIds)),
    'seiten disjunkt und vollstaendig');
assertTrue(hogcare_lab_page($db, 1, $personal, $now, 0)['limit'] === 1, 'limit geklemmt');
assertLabError(fn() => hogcare_lab_page($db, 1, $personal, $now, 2, 'kein-cursor'),
    422, 'pagination_invalid', 'ungueltiger cursor 422');
// Stabilitaet bei Statuswechsel zwischen zwei Requests: Eine Probe
// der ersten Seite wird befundet (wandert in den abgeschlossenen
// Block). Mit Offset wuerde die naechste Seite eine ungeladene Probe
// ueberspringen; der Cursor darf keine auslassen (Duplikat der
// gewechselten Probe ist ok, Frontend ersetzt per ID).
$stableFirst = hogcare_lab_page($db, 1, $personal, $now, 2);
$movedId = $stableFirst['samples'][0]['id'];
$db->exec("UPDATE case_samples SET status = 'befundet' WHERE id = $movedId");
$stableIds = array_column($stableFirst['samples'], 'id');
$cursor = $stableFirst['nextCursor'];
do {
    $page = hogcare_lab_page($db, 1, $personal, $now, 2, $cursor);
    $stableIds = [...$stableIds, ...array_column($page['samples'], 'id')];
    $cursor = $page['nextCursor'];
} while ($page['hasMore']);
$allAfterIds = array_column(hogcare_lab_list($db, 1, $personal, $now, 200), 'id');
sort($allAfterIds);
$stableUnique = array_values(array_unique($stableIds));
sort($stableUnique);
assertTrue($stableUnique === $allAfterIds, 'cursor ueberspringt bei statuswechsel nichts');

// Audit ohne Freitext/PII.
$audit = $db->query('SELECT action, metadata FROM audit_events ORDER BY id')->fetchAll();
$actions = array_column($audit, 'action');
foreach (['sample.created', 'sample.received', 'sample.finding', 'sample.rejected', 'sample.cancelled'] as $action) {
    assertTrue(in_array($action, $actions, true), "audit $action");
}
$auditJson = json_encode($audit);
foreach (['Geheim', 'Parasiten nachgewiesen', 'ausgelaufen'] as $needle) {
    assertTrue(!str_contains($auditJson, $needle), "audit ohne $needle");
}

// Migration 016: reservierte Nummer, finderfrei, Fenster-CHECK.
$m016 = file_get_contents(__DIR__ . '/../database/migrations/016_lab_samples.sql');
assertTrue(str_contains($m016, 'CREATE TABLE IF NOT EXISTS case_samples'), '016 idempotent');
assertTrue(!str_contains($m016, 'finder_name') && !str_contains($m016, 'REFERENCES case_finder_details'), '016 ohne finder');
assertTrue(str_contains($m016, 'chk_sample_lab_window') && str_contains($m016, "'abgelehnt'"), '016 fenster+ablehnung');
// Labor-Lib liest Finder-Tabelle strukturell nie.
$lib = file_get_contents(__DIR__ . '/../public/api/lab-lib.php');
assertTrue(!preg_match('/FROM\s+case_finder_details|JOIN\s+case_finder_details/i', $lib), 'lib ohne finder-query');

echo "lab tests ok\n";
