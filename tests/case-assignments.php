<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/case-assignments-lib.php';
require_once __DIR__ . '/../public/api/tasks-lib.php';
function assertTrue(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }
function expectError(callable $fn, int $status, string $code, string $m): void {
    try { $fn(); assertTrue(false, "$m (kein Fehler)"); }
    catch (HogcareCaseAssignmentException|HogcarePlaceException $e) {
        assertTrue($e->status === $status && $e->errorCode === $code,
            "$m (got {$e->status}/{$e->errorCode}: {$e->getMessage()})");
    }
}
$caseEndpoint = (string)file_get_contents(__DIR__ . '/../public/api/case-assignments.php');
assertTrue(str_contains($caseEndpoint, "filter_input(INPUT_GET, 'label', FILTER_UNSAFE_RAW) === '1'")
    && str_contains($caseEndpoint, 'hogcare_case_label_detail(')
    && str_contains($caseEndpoint, "'code' => 'case_not_found'"), 'label endpoint reuses server access and hides inaccessible cases');

// Migration 014: reservierte Nummer, aktive Zuweisung eindeutig,
// Abschluss-Konsistenz, Tenant-FKs, additiv.
$m014 = (string)file_get_contents(__DIR__ . '/../database/migrations/014_case_assignments.sql');
foreach (['CREATE TABLE IF NOT EXISTS case_assignments', 'GENERATED ALWAYS AS (IF(ended_at IS NULL, case_id, NULL))',
    'UNIQUE KEY uq_assignment_active_case (tenant_id, active_case_id)',
    'FOREIGN KEY (tenant_id, case_id)', 'FOREIGN KEY (tenant_id, membership_id)',
    'FOREIGN KEY (tenant_id, place_id)', 'chk_case_closure', 'information_schema.COLUMNS',
    // CHECKs muessen NULL explizit ausschliessen (UNKNOWN besteht in MySQL).
    'end_reason IS NOT NULL', 'ended_by_membership_id IS NOT NULL',
    'closure_type IS NOT NULL', 'closed_by_membership_id IS NOT NULL'] as $needle) {
    assertTrue(str_contains($m014, $needle), "014 contains $needle");
}
assertTrue(!str_contains($m014, 'DROP TABLE') && !str_contains($m014, 'DROP COLUMN'), '014 additive');
$m028 = (string)file_get_contents(__DIR__ . '/../database/migrations/028_case_master_data.sql');
foreach (['master_data_version', 'CREATE TABLE IF NOT EXISTS case_master_data_changes',
    'information_schema.COLUMNS', 'FOREIGN KEY (tenant_id, case_id)',
    'FOREIGN KEY (tenant_id, actor_membership_id)', 'LOCK TABLES case_master_data_changes WRITE',
    'trg_case_master_change_no_update', 'trg_case_master_change_no_delete',
    'BEFORE UPDATE ON case_master_data_changes', 'BEFORE DELETE ON case_master_data_changes',
    'case_master_data_changes is append-only', 'UNLOCK TABLES'] as $needle) {
    assertTrue(str_contains($m028, $needle), "028 contains $needle");
}
assertTrue(!str_contains($m028, 'DROP TABLE') && !str_contains($m028, 'DROP COLUMN'), '028 additive');
$m032 = (string)file_get_contents(__DIR__ . '/../database/migrations/032_case_master_data_rollback.sql');
foreach (['change_kind', 'previous_values', 'new_values', 'result_version',
    'rolled_back_change_id', 'information_schema.COLUMNS'] as $needle) {
    assertTrue(str_contains($m032, $needle), "032 contains $needle");
}
assertTrue(!str_contains($m032, 'DROP TABLE') && !str_contains($m032, 'DROP COLUMN')
    && !str_contains($m032, 'finder'), '032 additive, no finder columns');
$m041 = (string)file_get_contents(__DIR__ . '/../database/migrations/041_assignment_targets.sql');
foreach (['CREATE TABLE IF NOT EXISTS veterinarians', 'station_id', 'veterinarian_id',
    'target_type', 'MODIFY membership_id BIGINT UNSIGNED NULL', 'chk_assignment_target',
    'information_schema.COLUMNS', 'idx_assignment_tenant_station',
    'fk_assignment_vet_tenant', 'SET target_type = phase',
    'target_type = phase', "phase = 'winterschlaf'",
    "target_type = 'winterschlaf'",
    // Copilot-Fund: Altbestand vor dem CHECK voll normalisieren.
    'SET phase = target_type',
    "target_type NOT IN ('station','innen','aussen','tierarzt')",
    "phase NOT IN ('station','innen','aussen','tierarzt')",
    'SET station_id = NULL, veterinarian_id = NULL'] as $needle) {
    assertTrue(str_contains($m041, $needle), "041 contains $needle");
}
assertTrue(!str_contains($m041, 'DROP TABLE') && !str_contains($m041, 'DROP COLUMN'), '041 additive');
// Recovery im Migrations-Runner muss die 028-Tabelle kennen, sonst
// meldet er Erfolg, waehrend die Historie veraenderbar bleibt.
$migrate = (string)file_get_contents(__DIR__ . '/../database/migrate.php');
foreach (["'case_master_data_changes' => 'trg_case_master_change'",
    'CREATE TRIGGER trg_case_master_change_no_update BEFORE UPDATE ON case_master_data_changes',
    'CREATE TRIGGER trg_case_master_change_no_delete BEFORE DELETE ON case_master_data_changes'] as $needle) {
    assertTrue(str_contains($migrate, $needle), "migrate recovery contains $needle");
}

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { echo "case assignment tests ok (sqlite skipped)\n"; exit(0); }
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys = ON');
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT, name TEXT)');
$db->exec('CREATE TABLE stations (id INTEGER PRIMARY KEY, tenant_id INTEGER, slug TEXT, name TEXT, code TEXT, is_active INTEGER NOT NULL DEFAULT 1, UNIQUE(tenant_id, id))');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, display_name TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, role_key TEXT, is_active INTEGER, UNIQUE(tenant_id, id))');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT, PRIMARY KEY (membership_id, role_key))');
$db->exec("CREATE TABLE cases (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, station_id INTEGER NOT NULL,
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
$db->exec("CREATE TABLE places (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, station_id INTEGER NOT NULL,
  owner_membership_id INTEGER, created_by_membership_id INTEGER, name TEXT NOT NULL, location_kind TEXT NOT NULL,
  notes TEXT, capacity INTEGER NOT NULL DEFAULT 1, occupied_count INTEGER NOT NULL DEFAULT 0,
  is_active INTEGER NOT NULL DEFAULT 1, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
  UNIQUE(tenant_id, id), CHECK (occupied_count <= capacity))");
$db->exec('CREATE TABLE place_purposes (tenant_id INTEGER, place_id INTEGER, purpose TEXT, PRIMARY KEY (place_id, purpose))');
$db->exec("CREATE TABLE case_assignments (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL,
  case_id INTEGER NOT NULL, membership_id INTEGER, place_id INTEGER, phase TEXT NOT NULL, station_id INTEGER, veterinarian_id INTEGER, target_type TEXT,
  assigned_by_membership_id INTEGER NOT NULL, assigned_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  handover_note TEXT, ended_at TEXT, ended_by_membership_id INTEGER, end_reason TEXT, decline_reason TEXT,
  FOREIGN KEY (tenant_id, case_id) REFERENCES cases(tenant_id, id),
  FOREIGN KEY (tenant_id, membership_id) REFERENCES tenant_memberships(tenant_id, id),
  FOREIGN KEY (tenant_id, place_id) REFERENCES places(tenant_id, id))");
$db->exec('CREATE TABLE veterinarians (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL,
  name TEXT NOT NULL, contact_person TEXT, phone TEXT, email TEXT, street TEXT, postal_code TEXT,
  city TEXT, note TEXT, UNIQUE(tenant_id, id))');
$db->exec('CREATE UNIQUE INDEX uq_assignment_active_case ON case_assignments (tenant_id, case_id) WHERE ended_at IS NULL');
$db->exec('CREATE TABLE case_master_data_changes (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL,
  case_id INTEGER NOT NULL, actor_membership_id INTEGER NOT NULL, reason TEXT NOT NULL,
  changed_fields TEXT NOT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP,
  change_kind TEXT NOT NULL DEFAULT \'update\', previous_values TEXT, new_values TEXT,
  result_version INTEGER, rolled_back_change_id INTEGER)');
$db->exec('CREATE TABLE teams (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, is_active INTEGER NOT NULL DEFAULT 1)');
$db->exec('CREATE TABLE team_members (tenant_id INTEGER, team_id INTEGER, membership_id INTEGER, team_role TEXT)');
$db->exec('CREATE TABLE audit_events (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER, actor_user_id INTEGER, action TEXT, event_type TEXT, entity_type TEXT, entity_id TEXT, metadata TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');

$db->exec("INSERT INTO tenants VALUES (1,'demo-ev','Demo e.V.'),(2,'anderer','Anderer e.V.')");
$db->exec("INSERT INTO stations VALUES (1,1,'demo','Demo-Station','DEMO',1),(2,2,'fremd','Fremde Station','FREMD',1),(3,1,'zwei','Zweite','ZWEI',1)");
// 1 Leitung, 2 Personal, 3 Innen, 4 Aussen, 5 Labor, 6 Labor+Innen, 7 Tierarzt, 8 Admin, 9 fremd, 10 inaktiv Innen
$people = [
    [1,'leitung','stationsleitung'],[2,'personal','stationspersonal'],[3,'innen','innenpaeppler'],
    [4,'aussen','aussenpaeppler'],[5,'labor','labor'],[7,'tierarzt','tierarzt'],[8,'admin','admin'],
];
foreach ($people as [$id,$name,$role]) {
    $db->exec("INSERT INTO users VALUES ($id,'$name@example.invalid','Demo $name',1)");
    $db->exec("INSERT INTO tenant_memberships VALUES ($id,1,$id,'member',1)");
    $db->exec("INSERT INTO membership_roles VALUES ($id,'$role')");
}
$db->exec("INSERT INTO users VALUES (6,'multi@example.invalid','Demo multi',1),(9,'fremd@example.invalid','Demo fremd',1),(10,'inaktiv@example.invalid','Demo inaktiv',1)");
$db->exec("INSERT INTO tenant_memberships VALUES (6,1,6,'member',1),(9,2,9,'member',1),(10,1,10,'member',0)");
$db->exec('ALTER TABLE tenant_memberships ADD COLUMN offboard_label TEXT');
$db->exec('ALTER TABLE tenant_memberships ADD COLUMN offboarded_at TEXT');
$db->exec("INSERT INTO membership_roles VALUES (6,'labor'),(6,'innenpaeppler'),(9,'innenpaeppler'),(10,'innenpaeppler')");
$roles = static fn(int $id): array => hogcare_membership_roles($db, $id);

$db->exec("INSERT INTO cases (id,tenant_id,station_id,intake_at,case_number_year,case_number_seq,case_number,intake_reason,created_by_membership_id)
  VALUES (1,1,1,'2026-12-24 10:00:00',2026,1,'2026-DEMO-0001','Demo Grund',2),
         (2,1,1,'2026-12-24 11:00:00',2026,2,'2026-DEMO-0002',NULL,2),
         (3,2,2,'2026-12-24 12:00:00',2026,1,'2026-FREMD-0001',NULL,9)");
$db->exec("INSERT INTO case_finder_details VALUES (1,1,'Demo Finder','Demo-Ort','demo@example.invalid',NULL)");
$db->exec("INSERT INTO case_contact_details VALUES (1,1,'Demo Kontakt',NULL,NULL,'Demo-Ort',NULL,NULL,NULL,'Finder',NULL)");
// 1 Stationsbox Kap 1, 2 Innen-Platz von 3, 3 Aussen-Platz von 4, 4 Platz von 3 andere Station, 5 inaktiv,
// 6 Aussen-Platz von Innen-Person 3, 7 Innen-Platz von Aussen-Person 4 (Phasen-Kompatibilitaet)
$db->exec("INSERT INTO places (id,tenant_id,station_id,owner_membership_id,name,location_kind,capacity,occupied_count,is_active) VALUES
  (1,1,1,NULL,'Box 1','innen',1,0,1),(2,1,1,3,'Innen zuhause','innen',2,0,1),
  (3,1,1,4,'Gehege','aussen',1,0,1),(4,1,3,3,'Falsche Station','innen',1,0,1),
  (5,1,1,NULL,'Inaktiv','innen',1,0,0),(6,1,1,3,'Gehege innen','aussen',1,0,1),
  (7,1,1,4,'Box aussen','innen',1,0,1)");

$db->exec('CREATE TABLE case_history_entries (id INTEGER PRIMARY KEY, tenant_id INTEGER, case_id INTEGER,
  entry_type TEXT, entry_kind TEXT, corrects_entry_id INTEGER, occurred_at TEXT, weight_grams INTEGER)');
$db->exec("INSERT INTO case_history_entries VALUES
  (1,1,1,'weight','normal',NULL,'2026-12-25 09:00:00',500),
  (2,1,1,'weight','correction',1,'2026-12-25 09:00:00',520),
  (3,1,1,'weight','void',NULL,'2026-12-26 09:00:00',999),
  (4,2,1,'weight','normal',NULL,'2026-12-27 09:00:00',888)");
$labelDetail = hogcare_case_detail($db,1,2,$roles(2),1);
assertTrue($labelDetail['latestWeightGrams'] === 520
    && $labelDetail['latestWeightAt'] === '2026-12-25T09:00:00',
    'latest effective weight for box label, correction wins, void/foreign ignored');

// Sichtbarkeit vor Zuweisung: Station/Tierarzt/Admin ja, Paeppler/Labor nein, fremd nein.
assertTrue(hogcare_case_detail($db,1,2,$roles(2),1)['finder']['name'] === 'Demo Finder', 'personal finder');
assertTrue(hogcare_case_detail($db,1,2,$roles(2),1)['contactPerson']['name'] === 'Demo Kontakt', 'personal contact');
assertTrue(hogcare_case_label_detail($db,1,2,$roles(2),1) === [
    'id' => 1, 'caseNumber' => '2026-DEMO-0001',
], 'label DTO contains only identifiers');
assertTrue(hogcare_case_label_detail($db,1,5,$roles(5),1) === null, 'labor cannot access a case label');
assertTrue(hogcare_case_label_detail($db,1,2,$roles(2),3) === null, 'foreign case label hidden');
assertTrue(!isset(hogcare_case_detail($db,1,7,$roles(7),1)['finder'])
    && !isset(hogcare_case_detail($db,1,7,$roles(7),1)['contactPerson']), 'tierarzt no finder/contact');
assertTrue(isset(hogcare_case_detail($db,1,8,$roles(8),1)['finder']), 'admin finder via *');
assertTrue(hogcare_case_detail($db,1,3,$roles(3),1) === null, 'unassigned carer hidden');
assertTrue(hogcare_case_detail($db,1,5,$roles(5),1) === null, 'labor hidden');
assertTrue(hogcare_case_detail($db,1,2,$roles(2),3) === null, 'foreign case hidden');
expectError(fn() => hogcare_case_list($db,1,5,$roles(5)), 403, 'cases_forbidden', 'labor list 403');
assertTrue(count(hogcare_case_list($db,1,3,$roles(3))['cases']) === 0, 'carer list empty before assignment');
assertTrue(hogcare_case_list($db,1,1,$roles(1))['summary']['unassignedActive'] === 2, 'summary unassigned');
$firstCursorPage = hogcare_case_list($db,1,1,$roles(1),['limit'=>1]);
$secondCursorPage = hogcare_case_list($db,1,1,$roles(1),[
    'limit'=>1,'cursorIntakeAt'=>$firstCursorPage['cases'][0]['intakeAt'],
    'cursorCaseId'=>$firstCursorPage['cases'][0]['id'],
]);
assertTrue(count($secondCursorPage['cases']) === 1
    && $secondCursorPage['cases'][0]['id'] !== $firstCursorPage['cases'][0]['id'], 'keyset list pagination');
assertTrue($firstCursorPage['nextCursor'] === [
    'cursorIntakeAt' => $firstCursorPage['cases'][0]['intakeAt'],
    'cursorCaseId' => $firstCursorPage['cases'][0]['id'],
], 'nextCursor points at last row of full page');
assertTrue(hogcare_case_list($db,1,1,$roles(1),['limit'=>200])['nextCursor'] === null,
    'nextCursor null when no further page');
// Der oeffentliche Endpoint muss den Cursor durchreichen und
// nextCursor ausliefern, sonst ist die Pagination nur Helper-intern.
$caseAssignmentsEndpoint = (string)file_get_contents(__DIR__ . '/../public/api/case-assignments.php');
assertTrue(str_contains($caseAssignmentsEndpoint, "'cursorIntakeAt' => filter_input(INPUT_GET, 'cursorIntakeAt'")
    && str_contains($caseAssignmentsEndpoint, "'cursorCaseId' => filter_input(INPUT_GET, 'cursorCaseId'")
    && str_contains($caseAssignmentsEndpoint, "'nextCursor' => \$result['nextCursor']"),
    'endpoint forwards keyset cursor and returns nextCursor');
expectError(fn() => hogcare_case_list($db,1,1,$roles(1),[
    'limit'=>1,'cursorIntakeAt'=>$firstCursorPage['cases'][0]['intakeAt'],
]), 422, 'cursor_invalid', 'incomplete keyset cursor rejected');
assertTrue(hogcare_case_assignment_candidates($db,1,$roles(3)) === null, 'candidates station only');
$candidates = hogcare_case_assignment_candidates($db,1,$roles(2));
assertTrue(!in_array(5, array_column($candidates['members'],'membershipId'), true)
    && !in_array(8, array_column($candidates['members'],'membershipId'), true), 'labor/admin not candidates');
// Endgueltig verabschiedet, aber per Legacy-App wieder aktiv:
// weder Kandidat noch Zuweisungsziel.
$db->exec("UPDATE tenant_memberships SET offboarded_at = CURRENT_TIMESTAMP, offboard_label = 'Ehemaliges Mitglied #4' WHERE id = 4");
$candidates = hogcare_case_assignment_candidates($db,1,$roles(2));
assertTrue(!in_array(4, array_column($candidates['members'],'membershipId'), true), 'offboarded not candidate despite legacy reactivation');
expectError(fn() => hogcare_case_assign($db,1,2,$roles(2),2,[
    'caseId'=>2,'membershipId'=>4,'placeId'=>3,'expectedCurrentAssignmentId'=>null]),
    404,'member_not_found','offboarded not assignment target');
$db->exec('UPDATE tenant_memberships SET offboarded_at = NULL, offboard_label = NULL WHERE id = 4');


// Stammdaten (#24): nur Station/Admin, Version + Grund + Historie,
// identischer Retry ist Replay, veralteter Stand 409 ohne Teiländerung.
$masterFields = ['intakeReason'=>'Demo Korrektur','weightGrams'=>650,'sex'=>'weiblich',
    'ageClass'=>'adult','condition'=>'Demo Zustand','notes'=>'Demo Notiz'];
$master = hogcare_case_update_master_data($db,1,2,$roles(2),2,[
    'caseId'=>2,'expectedVersion'=>1,'reason'=>'Demo Korrekturgrund','fields'=>$masterFields]);
assertTrue($master === ['caseId'=>2,'masterDataVersion'=>2,'replayed'=>false], 'master data updated');
$detail = hogcare_case_detail($db,1,2,$roles(2),2);
assertTrue($detail['intakeReason'] === 'Demo Korrektur' && $detail['weightGrams'] === 650
    && $detail['sex'] === 'weiblich' && $detail['masterDataVersion'] === 2
    && $detail['canEditMasterData'] && $detail['canClose'], 'master detail station');
assertTrue(count($detail['masterDataChanges']) === 1
    && $detail['masterDataChanges'][0]['reason'] === 'Demo Korrekturgrund'
    && $detail['masterDataChanges'][0]['actorName'] === 'Demo personal'
    && in_array('intakeReason', $detail['masterDataChanges'][0]['changedFields'], true),
    'master history with reason/actor/fields');
assertTrue(!isset(hogcare_case_detail($db,1,7,$roles(7),2)['masterDataChanges'])
    && !hogcare_case_detail($db,1,7,$roles(7),2)['canEditMasterData'],
    'vet no master edit/history');
assertTrue(hogcare_case_update_master_data($db,1,2,$roles(2),2,[
    'caseId'=>2,'expectedVersion'=>1,'reason'=>'Demo Korrekturgrund','fields'=>$masterFields])['replayed'],
    'master retry replay despite old version');
assertTrue((int)$db->query('SELECT COUNT(*) FROM case_master_data_changes WHERE case_id=2')->fetchColumn() === 1,
    'master replay no second history row');
expectError(fn() => hogcare_case_update_master_data($db,1,2,$roles(2),2,[
    'caseId'=>2,'expectedVersion'=>1,'reason'=>'Demo stale',
    'fields'=>array_merge($masterFields, ['notes'=>'Demo stale'])]),
    409,'master_data_changed','master stale version');
expectError(fn() => hogcare_case_update_master_data($db,1,3,$roles(3),3,[
    'caseId'=>2,'expectedVersion'=>2,'reason'=>'Demo verboten','fields'=>$masterFields]),
    403,'master_data_forbidden','carer cannot edit master data');
expectError(fn() => hogcare_case_update_master_data($db,1,5,$roles(5),5,[
    'caseId'=>2,'expectedVersion'=>2,'reason'=>'Demo verboten','fields'=>$masterFields]),
    403,'master_data_forbidden','labor cannot edit master data');
expectError(fn() => hogcare_case_update_master_data($db,1,2,$roles(2),2,[
    'caseId'=>3,'expectedVersion'=>1,'reason'=>'Demo fremd','fields'=>$masterFields]),
    404,'case_not_found','foreign master data hidden');
expectError(fn() => hogcare_case_update_master_data($db,1,2,$roles(2),2,[
    'caseId'=>2,'expectedVersion'=>2,'reason'=>'','fields'=>$masterFields]),
    422,'field_required','master reason required');
expectError(fn() => hogcare_case_update_master_data($db,1,2,$roles(2),2,[
    'caseId'=>2,'expectedVersion'=>2,'reason'=>'Demo Grund',
    'fields'=>array_merge($masterFields, ['finderName'=>'Demo Finder'])]),
    422,'master_data_invalid','finder not master-editable');
expectError(fn() => hogcare_case_update_master_data($db,1,2,$roles(2),2,[
    'caseId'=>2,'expectedVersion'=>2,'reason'=>'Demo Grund',
    'fields'=>array_merge($masterFields, ['weightGrams'=>0])]),
    422,'master_data_invalid','master weight validated');
$masterAudit = $db->query("SELECT metadata FROM audit_events WHERE action='case.master_data_updated'")->fetchColumn();
assertTrue(json_decode((string)$masterAudit, true) === [
    'changed_fields'=>['intake_reason','weight_grams','sex','age_class','condition','notes'],
    'changed_count'=>6,'change_id'=>1], 'master audit codes only, no reason/free text');

// Rollback Stammdaten (#20): frueherer Stand als neue Aktion mit
// Pflichtgrund, Historie append-only, Optimistic Locking.
$detail = hogcare_case_detail($db,1,2,$roles(2),2);
assertTrue($detail['masterDataChanges'][0]['canRollback']
    && $detail['masterDataChanges'][0]['previousValues']['notes'] === null
    && $detail['masterDataChanges'][0]['newValues'] === ['animalName'=>null] + $masterFields
    && $detail['masterDataChanges'][0]['resultVersion'] === 2
    && $detail['masterDataChanges'][0]['kind'] === 'update',
    'master history carries old/new snapshot');
$secondFields = array_merge($masterFields, ['notes'=>'Demo zweite Notiz','weightGrams'=>700]);
hogcare_case_update_master_data($db,1,2,$roles(2),2,[
    'caseId'=>2,'expectedVersion'=>2,'reason'=>'Demo zweite Korrektur','fields'=>$secondFields]);
$secondChangeId = (int)$db->query('SELECT MAX(id) FROM case_master_data_changes WHERE case_id=2')->fetchColumn();
$rollback = hogcare_case_rollback_master_data($db,1,1,$roles(1),1,[
    'caseId'=>2,'changeId'=>$secondChangeId,'expectedVersion'=>3,'reason'=>'Demo Rollback-Grund']);
assertTrue($rollback === ['caseId'=>2,'masterDataVersion'=>4,'replayed'=>false], 'master rollback applied');
$detail = hogcare_case_detail($db,1,2,$roles(2),2);
assertTrue($detail['notes'] === 'Demo Notiz' && $detail['weightGrams'] === 650
    && $detail['masterDataVersion'] === 4, 'rollback restores previous values');
assertTrue(count($detail['masterDataChanges']) === 3
    && $detail['masterDataChanges'][0]['kind'] === 'rollback'
    && $detail['masterDataChanges'][0]['rolledBackChangeId'] === $secondChangeId
    && $detail['masterDataChanges'][0]['reason'] === 'Demo Rollback-Grund'
    && $detail['masterDataChanges'][0]['previousValues'] === ['animalName'=>null] + $secondFields
    && $detail['masterDataChanges'][0]['newValues'] === ['animalName'=>null] + $masterFields,
    'rollback is new append-only history row with old/new/reason');
assertTrue(hogcare_case_rollback_master_data($db,1,1,$roles(1),1,[
    'caseId'=>2,'changeId'=>$secondChangeId,'expectedVersion'=>3,'reason'=>'Demo Rollback-Grund'])['replayed'],
    'rollback retry replay');
assertTrue((int)$db->query('SELECT COUNT(*) FROM case_master_data_changes WHERE case_id=2')->fetchColumn() === 3,
    'rollback replay no second history row');
// Gleicher Rollback mit abweichendem Pflichtgrund ist kein Replay,
// sondern Konflikt 409 ohne neue Historienzeile (Copilot #158).
expectError(fn() => hogcare_case_rollback_master_data($db,1,1,$roles(1),1,[
    'caseId'=>2,'changeId'=>$secondChangeId,'expectedVersion'=>3,'reason'=>'Demo anderer Grund']),
    409,'master_data_changed','rollback replay with other reason is conflict');
assertTrue((int)$db->query('SELECT COUNT(*) FROM case_master_data_changes WHERE case_id=2')->fetchColumn() === 3,
    'rollback reason conflict no second history row');
expectError(fn() => hogcare_case_rollback_master_data($db,1,1,$roles(1),1,[
    'caseId'=>2,'changeId'=>1,'expectedVersion'=>3,'reason'=>'Demo stale']),
    409,'master_data_changed','rollback stale version');
expectError(fn() => hogcare_case_rollback_master_data($db,1,1,$roles(1),1,[
    'caseId'=>2,'changeId'=>$secondChangeId,'expectedVersion'=>4,'reason'=>'']),
    422,'field_required','rollback reason required');
expectError(fn() => hogcare_case_rollback_master_data($db,1,5,$roles(5),5,[
    'caseId'=>2,'changeId'=>$secondChangeId,'expectedVersion'=>4,'reason'=>'Demo verboten']),
    403,'master_data_forbidden','labor cannot rollback master data');
expectError(fn() => hogcare_case_rollback_master_data($db,1,3,$roles(3),3,[
    'caseId'=>2,'changeId'=>$secondChangeId,'expectedVersion'=>4,'reason'=>'Demo verboten']),
    403,'master_data_forbidden','carer cannot rollback master data');
expectError(fn() => hogcare_case_rollback_master_data($db,1,1,$roles(1),1,[
    'caseId'=>3,'changeId'=>$secondChangeId,'expectedVersion'=>1,'reason'=>'Demo fremd']),
    404,'case_not_found','foreign case rollback hidden');
expectError(fn() => hogcare_case_rollback_master_data($db,1,1,$roles(1),1,[
    'caseId'=>2,'changeId'=>999,'expectedVersion'=>4,'reason'=>'Demo fremd']),
    404,'master_data_change_not_found','foreign change rollback hidden');
assertTrue(hogcare_case_detail($db,1,5,$roles(5),2) === null
    && !str_contains(json_encode($detail['masterDataChanges']), 'Demo Finder'),
    'labor no case/history, history no finder data');
$rollbackAudit = $db->query("SELECT metadata FROM audit_events WHERE action='case.master_data_rolled_back'")->fetchColumn();
assertTrue(json_decode((string)$rollbackAudit, true) === [
    'changed_fields'=>['weight_grams','notes'],'changed_count'=>2,
    'change_id'=>3,'rolled_back_change_id'=>$secondChangeId],
    'rollback audit codes/ids only, no values/reason/finder');
// Bestandszeile ohne Snapshot (vor 032): 409 statt erfundener Werte.
$db->exec("INSERT INTO case_master_data_changes (tenant_id,case_id,actor_membership_id,reason,changed_fields)
  VALUES (1,2,2,'Demo Altzeile','[\"notes\"]')");
$legacyChangeId = (int)$db->lastInsertId();
expectError(fn() => hogcare_case_rollback_master_data($db,1,1,$roles(1),1,[
    'caseId'=>2,'changeId'=>$legacyChangeId,'expectedVersion'=>4,'reason'=>'Demo alt']),
    409,'master_data_rollback_unavailable','legacy change without snapshot not rollbackable');
// Replay-Beweis: Zielstand steht schon im Fall, aber kein Rollback
// auf diese Aenderung lief je (manuell gesetzte Historienzeile).
// Abweichende expectedVersion ist 409, kein falsches Replay.
$insertChange = $db->prepare('INSERT INTO case_master_data_changes
  (tenant_id,case_id,actor_membership_id,reason,changed_fields,change_kind,
   previous_values,new_values,result_version,rolled_back_change_id)
  VALUES (1,2,2,?,?,?,?,?,?,?)');
$insertChange->execute(['Demo manuell','["notes"]','update',
    json_encode($masterFields), json_encode($secondFields), 4, null]);
$manualChangeId = (int)$db->lastInsertId();
expectError(fn() => hogcare_case_rollback_master_data($db,1,1,$roles(1),1,[
    'caseId'=>2,'changeId'=>$manualChangeId,'expectedVersion'=>3,'reason'=>'Demo falsch Replay']),
    409,'master_data_changed','target already present without rollback proof is no replay');
// Auch eine Rollback-Zeile mit falschen Zielwerten beweist nichts.
$insertChange->execute(['Demo manuell Rollback','["notes"]','rollback',
    json_encode($secondFields), json_encode($secondFields), 4, $manualChangeId]);
expectError(fn() => hogcare_case_rollback_master_data($db,1,1,$roles(1),1,[
    'caseId'=>2,'changeId'=>$manualChangeId,'expectedVersion'=>3,'reason'=>'Demo falsch Replay']),
    409,'master_data_changed','rollback row with other target values is no replay');
// Aktuelle Version + Zielstand schon vorhanden: neue Aktion statt
// Replay, danach ist der identische Retry nachweisbar Replay und
// der aeltere Rollback (Ergebnisversion 4) ist ueberholt (409).
$noopRollback = hogcare_case_rollback_master_data($db,1,1,$roles(1),1,[
    'caseId'=>2,'changeId'=>$secondChangeId,'expectedVersion'=>4,'reason'=>'Demo Stand bestaetigt']);
assertTrue($noopRollback === ['caseId'=>2,'masterDataVersion'=>5,'replayed'=>false],
    'rollback at current version is new action, not replay');
assertTrue(hogcare_case_rollback_master_data($db,1,1,$roles(1),1,[
    'caseId'=>2,'changeId'=>$secondChangeId,'expectedVersion'=>4,'reason'=>'Demo Stand bestaetigt'])['replayed'],
    'proven rollback retry replay');
expectError(fn() => hogcare_case_rollback_master_data($db,1,1,$roles(1),1,[
    'caseId'=>2,'changeId'=>$secondChangeId,'expectedVersion'=>3,'reason'=>'Demo Rollback-Grund']),
    409,'master_data_changed','superseded rollback result is no replay');
// Fachlich ungueltige Snapshots: fail-closed 409 wie
// updateMasterData (Grenzen, Typen, Zusatz-Keys), Detail ohne
// Rollback-Angebot. Fall 1 bleibt sonst unberuehrt (Version 1).
$validSnapshot = ['intakeReason'=>'Demo Grund','weightGrams'=>600,'sex'=>'weiblich',
    'ageClass'=>'adult','condition'=>'Demo Zustand','notes'=>'Demo Notiz'];
$invalidSnapshots = [
    'weight zero' => array_merge($validSnapshot, ['weightGrams'=>0]),
    'weight too large' => array_merge($validSnapshot, ['weightGrams'=>100001]),
    'weight string' => array_merge($validSnapshot, ['weightGrams'=>'600']),
    'intake too long' => array_merge($validSnapshot, ['intakeReason'=>str_repeat('a', 256)]),
    'sex too long' => array_merge($validSnapshot, ['sex'=>str_repeat('a', 65)]),
    'notes too long' => array_merge($validSnapshot, ['notes'=>str_repeat('a', 2001)]),
    'extra finder key' => array_merge($validSnapshot, ['finderName'=>'Demo Finder']),
    'missing key' => array_diff_key($validSnapshot, ['notes'=>true]),
];
foreach ($invalidSnapshots as $label => $snapshot) {
    $db->prepare('INSERT INTO case_master_data_changes
        (tenant_id,case_id,actor_membership_id,reason,changed_fields,change_kind,previous_values)
        VALUES (1,1,2,?,?,?,?)')
        ->execute(['Demo ungueltig','["notes"]','update', json_encode($snapshot)]);
    $invalidChangeId = (int)$db->lastInsertId();
    expectError(fn() => hogcare_case_rollback_master_data($db,1,1,$roles(1),1,[
        'caseId'=>1,'changeId'=>$invalidChangeId,'expectedVersion'=>1,'reason'=>'Demo ungueltig']),
        409,'master_data_rollback_unavailable',"invalid snapshot $label fail-closed");
    $invalidDetail = hogcare_case_detail($db,1,1,$roles(1),1);
    assertTrue($invalidDetail['masterDataChanges'][0]['canRollback'] === false
        && $invalidDetail['masterDataChanges'][0]['previousValues'] === null,
        "invalid snapshot $label not offered in detail");
}
assertTrue((int)$db->query('SELECT master_data_version FROM cases WHERE id=1')->fetchColumn() === 1,
    'invalid snapshots changed nothing');
// Alt-Snapshot vor Migration 038 ohne Tiername (#179, Copilot
// #198): unbekannt statt null, ein spaeter vergebener Tiername
// darf beim Rollback nicht still geloescht werden.
$db->exec("UPDATE cases SET animal_name = 'Demo Stachel' WHERE id=1");
$db->prepare('INSERT INTO case_master_data_changes
    (tenant_id,case_id,actor_membership_id,reason,changed_fields,change_kind,previous_values,new_values)
    VALUES (1,1,2,?,?,?,?,?)')
    ->execute(['Demo Alt-Snapshot','["notes"]','update',
        json_encode($validSnapshot), json_encode(array_merge($validSnapshot, ['notes'=>'Demo neu']))]);
$preNameChangeId = (int)$db->lastInsertId();
$preNameDetail = hogcare_case_detail($db,1,1,$roles(1),1);
assertTrue($preNameDetail['masterDataChanges'][0]['canRollback']
    && !array_key_exists('animalName', $preNameDetail['masterDataChanges'][0]['previousValues'])
    && !array_key_exists('animalName', $preNameDetail['masterDataChanges'][0]['newValues']),
    'pre-038 snapshot animal name unknown, not null');
$preNameRollback = hogcare_case_rollback_master_data($db,1,1,$roles(1),1,[
    'caseId'=>1,'changeId'=>$preNameChangeId,'expectedVersion'=>1,'reason'=>'Demo Alt-Rollback']);
assertTrue($preNameRollback === ['caseId'=>1,'masterDataVersion'=>2,'replayed'=>false],
    'pre-038 snapshot rollback applied');
$preNameDetail = hogcare_case_detail($db,1,1,$roles(1),1);
assertTrue($preNameDetail['animalName'] === 'Demo Stachel'
    && $preNameDetail['notes'] === 'Demo Notiz'
    && $preNameDetail['masterDataChanges'][0]['kind'] === 'rollback'
    && $preNameDetail['masterDataChanges'][0]['newValues']['animalName'] === 'Demo Stachel'
    && !in_array('animalName', $preNameDetail['masterDataChanges'][0]['changedFields'], true),
    'pre-038 rollback keeps current animal name');
assertTrue(hogcare_case_rollback_master_data($db,1,1,$roles(1),1,[
    'caseId'=>1,'changeId'=>$preNameChangeId,'expectedVersion'=>1,'reason'=>'Demo Alt-Rollback'])['replayed'],
    'pre-038 rollback retry replay');
// Teil-Schema (nicht alle fuenf 032-Spalten): Detail lesbar ohne
// Rollback-Angebot, Rollback 409, kein SELECT auf fehlende Spalte.
foreach ([['previous_values'],
    ['change_kind','previous_values','new_values','result_version']] as $partialColumns) {
    $partial = new PDO('sqlite::memory:', null, null,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $partial->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY)');
    $partial->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, display_name TEXT, is_active INTEGER)');
    $partial->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER,
      user_id INTEGER, is_active INTEGER, offboard_label TEXT, offboarded_at TEXT)');
    $partial->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)');
    $partial->exec('CREATE TABLE cases (id INTEGER PRIMARY KEY, tenant_id INTEGER, status TEXT,
      master_data_version INTEGER, intake_reason TEXT, weight_grams INTEGER, sex TEXT,
      age_class TEXT, condition_notes TEXT, notes TEXT)');
    $partial->exec('CREATE TABLE case_master_data_changes (id INTEGER PRIMARY KEY, tenant_id INTEGER,
      case_id INTEGER, actor_membership_id INTEGER, reason TEXT, changed_fields TEXT,
      created_at TEXT DEFAULT CURRENT_TIMESTAMP, '
      . implode(', ', array_map(static fn(string $c): string => "$c TEXT", $partialColumns)) . ')');
    $partial->exec("INSERT INTO tenants VALUES (1)");
    $partial->exec("INSERT INTO users VALUES (1,'Demo Leitung',1)");
    $partial->exec('INSERT INTO tenant_memberships VALUES (1,1,1,1,NULL,NULL)');
    $partial->exec("INSERT INTO membership_roles VALUES (1,'stationsleitung')");
    $partial->exec("INSERT INTO cases VALUES (2,1,'aktiv',1,'Demo Grund',NULL,NULL,NULL,NULL,NULL)");
    $partial->exec("INSERT INTO case_master_data_changes
      (id,tenant_id,case_id,actor_membership_id,reason,changed_fields"
      . (in_array('previous_values', $partialColumns, true) ? ',previous_values' : '')
      . ") VALUES (1,1,2,1,'Demo Teil-Schema','[\"notes\"]'"
      . (in_array('previous_values', $partialColumns, true)
          ? ",'" . json_encode($validSnapshot) . "'" : '') . ')');
    $partialChanges = hogcare_case_master_data_changes($partial, 1, 2);
    assertTrue(count($partialChanges) === 1
        && $partialChanges[0]['reason'] === 'Demo Teil-Schema'
        && $partialChanges[0]['id'] === null
        && $partialChanges[0]['canRollback'] === false
        && $partialChanges[0]['previousValues'] === null,
        'partial schema detail readable without rollback: ' . implode(',', $partialColumns));
    expectError(fn() => hogcare_case_rollback_master_data($partial,1,1,['stationsleitung'],1,[
        'caseId'=>2,'changeId'=>1,'expectedVersion'=>1,'reason'=>'Demo Teil-Schema']),
        409,'master_data_rollback_unavailable',
        'partial schema rollback 409: ' . implode(',', $partialColumns));
}

// Zuweisung an Innen mit eigenem Platz: Phase innen, Platz belegt, Finder fuer Zugewiesene.
$result = hogcare_case_assign($db,1,2,$roles(2),2,[
    'caseId'=>1,'membershipId'=>3,'placeId'=>2,'expectedCurrentAssignmentId'=>null,'handoverNote'=>'Demo Uebergabe']);
$a1 = $result['assignmentId'];
assertTrue(hogcare_tasks_case_is_active(hogcare_case_access($db,1,3,$roles(3),1)),
    'assigned carer has case access needed for daily tasks');
$detail = hogcare_case_detail($db,1,3,$roles(3),1);
assertTrue($detail['phase'] === 'innen' && $detail['finder']['name'] === 'Demo Finder'
    && $detail['contactPerson']['name'] === 'Demo Kontakt', 'assigned carer phase+finder/contact');
$db->exec("UPDATE tenant_memberships SET offboard_label = 'Ehemaliges Mitglied #3' WHERE id = 3");
$db->exec("UPDATE tenant_memberships SET offboard_label = 'Ehemaliges Mitglied #2' WHERE id = 2");
$detail = hogcare_case_detail($db,1,2,$roles(2),1);
assertTrue($detail['history'][0]['membershipId'] === 3
    && $detail['history'][0]['memberName'] === 'Ehemaliges Mitglied #3'
    && $detail['history'][0]['assignedByName'] === 'Ehemaliges Mitglied #2',
    'assignment names pseudonymized without changing membership IDs');
assertTrue(count(hogcare_case_list($db,1,2,$roles(2),['search'=>'Demo innen'])['cases']) === 0,
    'offboarded real name is not searchable');
assertTrue(count(hogcare_case_list($db,1,2,$roles(2),['search'=>'Ehemaliges Mitglied #3'])['cases']) === 1,
    'pseudonym is searchable');
$db->exec('UPDATE tenant_memberships SET offboard_label = NULL WHERE id IN (2,3)');
assertTrue((int)$db->query('SELECT occupied_count FROM places WHERE id=2')->fetchColumn() === 1, 'place reserved');
assertTrue(count(hogcare_case_list($db,1,3,$roles(3))['cases']) === 1, 'carer list own case');
// Rollenentzug bei fortbestehender Zuweisung: kein Zugriff mehr, auch
// nicht auf das minimale Etikett-DTO (fail-closed im Praedikat).
assertTrue(hogcare_case_detail($db,1,3,['labor'],1) === null, 'demoted assignee detail hidden');
assertTrue(hogcare_case_label_detail($db,1,3,['labor'],1) === null, 'demoted assignee label hidden');
assertTrue(hogcare_case_detail($db,1,3,[],1) === null, 'roleless assignee detail hidden');
assertTrue(hogcare_case_detail($db,1,4,$roles(4),1) === null, 'other carer hidden');
// Replay identisch, Stale-Expected 409, Paeppler darf nicht zuweisen.
assertTrue(hogcare_case_assign($db,1,2,$roles(2),2,[
    'caseId'=>1,'membershipId'=>3,'placeId'=>2,'expectedCurrentAssignmentId'=>$a1])['replayed'], 'assign replay');
// Netzwerk-Retry mit dem urspruenglichen Payload (expected null) ist
// ebenfalls Replay und legt keine zweite Historien-Zeile an.
assertTrue(hogcare_case_assign($db,1,2,$roles(2),2,[
    'caseId'=>1,'membershipId'=>3,'placeId'=>2,'expectedCurrentAssignmentId'=>null,
    'handoverNote'=>'Demo Uebergabe'])['replayed'], 'assign network retry replay');
assertTrue((int)$db->query('SELECT COUNT(*) FROM case_assignments WHERE case_id=1')->fetchColumn() === 1,
    'retry creates no history row');
// Gleiche Zuweisung, geaenderte Uebergabe-Info (Copilot-Fund #135):
// wird an derselben Zuweisung persistiert statt als Replay verworfen.
$noteEdit = hogcare_case_assign($db,1,2,$roles(2),2,[
    'caseId'=>1,'membershipId'=>3,'placeId'=>2,'expectedCurrentAssignmentId'=>$a1,
    'handoverNote'=>'Demo Info neu','expectedHandoverNote'=>'Demo Uebergabe']);
assertTrue($noteEdit['assignmentId'] === $a1 && $noteEdit['noteUpdated'] && !$noteEdit['replayed'],
    'same-assignment note edit persisted');
$detail = hogcare_case_detail($db,1,3,$roles(3),1);
assertTrue($detail['assignment']['handoverNote'] === 'Demo Info neu'
    && count($detail['history']) === 1, 'note edit visible, no new history row');
assertTrue((int)$db->query('SELECT occupied_count FROM places WHERE id=2')->fetchColumn() === 1,
    'note edit keeps place occupancy (no overbooking)');
assertTrue(hogcare_case_detail($db,1,5,$roles(5),1) === null, 'labor still no case/finder access');
// Retry des Note-Edits (Antwort verloren) ist Replay, kein Fehler.
assertTrue(hogcare_case_assign($db,1,2,$roles(2),2,[
    'caseId'=>1,'membershipId'=>3,'placeId'=>2,'expectedCurrentAssignmentId'=>$a1,
    'handoverNote'=>'Demo Info neu','expectedHandoverNote'=>'Demo Uebergabe'])['replayed'],
    'note edit retry replay');
// Veralteter Netzwerk-Retry des Original-Payloads setzt die neue
// Notiz nicht zurueck (409), ebenso ein veralteter Formularstand.
expectError(fn() => hogcare_case_assign($db,1,2,$roles(2),2,[
    'caseId'=>1,'membershipId'=>3,'placeId'=>2,'expectedCurrentAssignmentId'=>null,
    'handoverNote'=>'Demo Uebergabe']),
    409,'assignment_changed','stale assign retry does not revert note');
expectError(fn() => hogcare_case_assign($db,1,2,$roles(2),2,[
    'caseId'=>1,'membershipId'=>3,'placeId'=>2,'expectedCurrentAssignmentId'=>$a1,
    'handoverNote'=>'Demo Konflikt','expectedHandoverNote'=>'Demo Uebergabe']),
    409,'assignment_changed','stale form does not overwrite note');
assertTrue(hogcare_case_detail($db,1,3,$roles(3),1)['assignment']['handoverNote'] === 'Demo Info neu',
    'note unchanged after stale retries');
// Leeren bei gleicher Zuweisung persistiert ebenfalls (null).
$noteClear = hogcare_case_assign($db,1,2,$roles(2),2,[
    'caseId'=>1,'membershipId'=>3,'placeId'=>2,'expectedCurrentAssignmentId'=>$a1,
    'handoverNote'=>null,'expectedHandoverNote'=>'Demo Info neu']);
assertTrue($noteClear['noteUpdated']
    && hogcare_case_detail($db,1,3,$roles(3),1)['assignment']['handoverNote'] === null,
    'same-assignment note clear persisted');
assertTrue(hogcare_case_assign($db,1,2,$roles(2),2,[
    'caseId'=>1,'membershipId'=>3,'placeId'=>2,'expectedCurrentAssignmentId'=>$a1,
    'handoverNote'=>null,'expectedHandoverNote'=>'Demo Info neu'])['replayed'],
    'note clear retry replay');
// Ausgangsnotiz fuer den weiteren Verlauf wiederherstellen.
hogcare_case_assign($db,1,2,$roles(2),2,[
    'caseId'=>1,'membershipId'=>3,'placeId'=>2,'expectedCurrentAssignmentId'=>$a1,
    'handoverNote'=>'Demo Uebergabe','expectedHandoverNote'=>null]);
expectError(fn() => hogcare_case_assign($db,1,2,$roles(2),2,[
    'caseId'=>1,'membershipId'=>4,'placeId'=>3,'expectedCurrentAssignmentId'=>null]),
    409,'assignment_changed','stale expected');
expectError(fn() => hogcare_case_assign($db,1,3,$roles(3),3,[
    'caseId'=>1,'membershipId'=>3,'expectedCurrentAssignmentId'=>$a1]), 403,'assign_forbidden','carer cannot assign');
// Ungueltige Ziele: Labor, Admin allein, fremd, inaktiv, fremder Platz, falsche Station, inaktiver Platz.
foreach ([[5,null,'member_not_assignable'],[8,null,'member_not_assignable'],[9,null,'member_not_found'],
          [10,null,'member_not_found'],[4,2,'place_owner_mismatch'],[3,4,'place_station_mismatch'],
          [2,5,'place_inactive'],[3,6,'phase_invalid'],[4,7,'phase_invalid']] as [$target,$place,$code]) {
    expectError(fn() => hogcare_case_assign($db,1,2,$roles(2),2,[
        'caseId'=>2,'membershipId'=>$target,'placeId'=>$place,'expectedCurrentAssignmentId'=>null]),
        $code === 'member_not_found' ? 404 : ($code === 'place_inactive' ? 409 : 422), $code, "invalid target $target/$place");
}
// Volle Stationsbox: Fall2 an Personal+Box, Fall1-Uebergabe an Aussen+Box scheitert ohne Teilzustand.
$boxAssign = hogcare_case_assign($db,1,1,$roles(1),1,[
    'caseId'=>2,'membershipId'=>2,'placeId'=>1,'expectedCurrentAssignmentId'=>null]);
assertTrue(hogcare_case_detail($db,1,1,$roles(1),2)['phase'] === 'station', 'station place phase');
expectError(fn() => hogcare_case_assign($db,1,2,$roles(2),2,[
    'caseId'=>1,'membershipId'=>4,'placeId'=>1,'expectedCurrentAssignmentId'=>$a1]),
    409,'place_full','full place no overbooking');
assertTrue(hogcare_case_detail($db,1,3,$roles(3),1) !== null, 'failed handover keeps assignment');
assertTrue((int)$db->query('SELECT occupied_count FROM places WHERE id=2')->fetchColumn() === 1, 'failed handover keeps place');
// Candidates-Vertrag: volle Plaetze (Box 1: 1/1) fehlen, freie bleiben.
$db->exec("INSERT INTO place_purposes (tenant_id,place_id,purpose) VALUES
  (1,3,'auswilderung'),(1,3,'gehege'),(1,2,'box')");
$candidatePlaces = hogcare_case_assignment_candidates($db,1,$roles(2))['places'];
$candidatePlaceIds = array_column($candidatePlaces, 'id');
assertTrue(!in_array(1, $candidatePlaceIds, true) && in_array(3, $candidatePlaceIds, true),
    'candidates exclude full places');
// Art/Zweck im Kandidaten-Datensatz (#184): gleiche persoenliche Namen
// muessen in der Zuweisungs-Auswahl unterscheidbar sein.
$candidateById = array_column($candidatePlaces, null, 'id');
assertTrue($candidateById[3]['locationLabel'] === 'Außenplatz'
    && $candidateById[3]['purposes'] === ['gehege','auswilderung']
    && $candidateById[3]['purposeLabels'] === ['Gehege','Auswilderungsplatz'],
    'candidate place carries kind and purposes');
assertTrue($candidateById[2]['locationLabel'] === 'Innenplatz'
    && $candidateById[2]['purposeLabels'] === ['Box'],
    'candidate indoor place carries kind and purpose');
// Belegter Platz: Ownerwechsel durch Leitung blockiert.
expectError(fn() => hogcare_place_update($db,1,2,1,true,[
    'name'=>'Innen zuhause','locationKind'=>'innen','purposes'=>['box'],'capacity'=>2,
    'stationId'=>1,'ownerMembershipId'=>4,'isActive'=>true]),
    409,'place_occupied','occupied place owner change blocked');

// Uebergabe an Aussen mit Gehege: alter Platz frei, Vorherige verliert Zugriff, Historie bleibt.
$result = hogcare_case_assign($db,1,2,$roles(2),2,[
    'caseId'=>1,'membershipId'=>4,'placeId'=>3,'expectedCurrentAssignmentId'=>$a1,'handoverNote'=>'Demo weiter']);
$a2 = $result['assignmentId'];
assertTrue((int)$db->query('SELECT occupied_count FROM places WHERE id=2')->fetchColumn() === 0, 'old place released');
assertTrue((int)$db->query('SELECT occupied_count FROM places WHERE id=3')->fetchColumn() === 1, 'new place reserved');
assertTrue(hogcare_case_detail($db,1,3,$roles(3),1) === null, 'previous carer loses access');
assertTrue(!hogcare_tasks_case_is_active(hogcare_case_access($db,1,3,$roles(3),1))
    && hogcare_tasks_case_is_active(hogcare_case_access($db,1,4,$roles(4),1)),
    'open daily tasks follow the current case assignment');
$detail = hogcare_case_detail($db,1,4,$roles(4),1);
assertTrue($detail['phase'] === 'aussen' && count($detail['history']) === 2
    && $detail['history'][0]['endReason'] === 'uebergabe', 'handover history');
// Auswilderung markieren nur zugewiesene Aussenperson, Abschluss nur Station.
hogcare_case_mark_release($db,1,4,$roles(4),4,['caseId'=>1]);
$releaseRequestedAt = hogcare_case_detail($db,1,1,$roles(1),1)['releaseRequestedAt'];
assertTrue($releaseRequestedAt !== null && !str_ends_with($releaseRequestedAt, 'Z'), 'release marked as Berlin wall time without Z');
$releaseEpoch = strtotime(str_replace('T', ' ', (string)$releaseRequestedAt) . ' Europe/Berlin');
assertTrue($releaseEpoch !== false && abs(time() - $releaseEpoch) < 300, 'releaseRequestedAt is Berlin wall time, not UTC');
expectError(fn() => hogcare_case_close($db,1,4,$roles(4),4,['caseId'=>1,'closureType'=>'auswilderung']),
    403,'close_forbidden','carer cannot close');
// Tierarzt ist Phase, keine Abschlussart (#34): Abschluss damit wird
// abgelehnt, Fall bleibt aktiv; andere Abschlussarten unveraendert.
assertTrue(!isset(HOGCARE_CASE_CLOSURE_TYPES['tierarzt'])
    && (HOGCARE_CASE_CLOSURE_LABELS['tierarzt'] ?? null) === 'Übergabe an Tierarzt',
    'tierarzt not a closure type, legacy label readable');
expectError(fn() => hogcare_case_close($db,1,1,$roles(1),1,['caseId'=>1,'closureType'=>'tierarzt']),
    422,'closure_invalid','tierarzt closure rejected');
assertTrue(hogcare_case_detail($db,1,1,$roles(1),1)['status'] === 'aktiv',
    'tierarzt closure attempt keeps case active');
// Tierarzt-Phaseninvariante (#34): Tierarzt-only darf nicht ueber
// einen Platz als station/innen/aussen gespeichert werden.
expectError(fn() => hogcare_case_assign($db,1,2,$roles(2),2,[
    'caseId'=>1,'membershipId'=>7,'placeId'=>1,'expectedCurrentAssignmentId'=>$a2]),
    422,'phase_invalid','tierarzt-only with place rejected');
assertTrue(hogcare_case_detail($db,1,1,$roles(1),1)['phase'] === 'aussen',
    'tierarzt place attempt keeps assignment');
// Mehrfachrollen wie Bestand: Tierarzt+Innen mit eigenem Platz = innen,
// Tierarzt-only ohne Platz = tierarzt.
assertTrue(hogcare_case_assignment_phase(['tierarzt','innenpaeppler'],
    ['owner_membership_id'=>7,'location_kind'=>'innen'], null) === 'innen',
    'tierarzt+innen with own place phase innen');
assertTrue(hogcare_case_assignment_phase(['tierarzt'], null, null) === 'tierarzt',
    'tierarzt without place phase tierarzt');
// Eigene Plaetze nur mit passender Innen-/Aussen-Rolle (Copilot-Fund
// #135), auch fuer Mehrfachrollen und Station ohne Paeppler-Rolle;
// Stationsplatz ohne Owner bleibt Phase station.
expectError(fn() => hogcare_case_assignment_phase(['innenpaeppler'],
    ['owner_membership_id'=>3,'location_kind'=>'aussen'], null),
    422,'phase_invalid','innen-only with own outdoor place rejected');
expectError(fn() => hogcare_case_assignment_phase(['stationspersonal'],
    ['owner_membership_id'=>2,'location_kind'=>'innen'], null),
    422,'phase_invalid','station-only with own indoor place rejected');
assertTrue(hogcare_case_assignment_phase(['innenpaeppler','aussenpaeppler'],
    ['owner_membership_id'=>3,'location_kind'=>'aussen'], null) === 'aussen',
    'innen+aussen with own outdoor place phase aussen');
assertTrue(hogcare_case_assignment_phase(['innenpaeppler'],
    ['owner_membership_id'=>null,'location_kind'=>'aussen'], null) === 'station',
    'station place phase station regardless of kind');

// Ablehnung: Grund und expectedCurrentAssignmentId Pflicht, Fall
// unzugeordnet, Platz frei, Historie mit Grund.
expectError(fn() => hogcare_case_decline($db,1,4,$roles(4),4,
    ['caseId'=>1,'expectedCurrentAssignmentId'=>$a2,'reason'=>'']),
    422,'field_required','decline reason required');
expectError(fn() => hogcare_case_decline($db,1,4,$roles(4),4,
    ['caseId'=>1,'reason'=>'Demo Grund']),
    422,'decline_invalid','decline expected assignment required');
expectError(fn() => hogcare_case_decline($db,1,4,$roles(4),4,
    ['caseId'=>1,'expectedCurrentAssignmentId'=>$a1,'reason'=>'Demo Grund']),
    409,'assignment_changed','stale decline does not end newer assignment');
assertTrue(hogcare_case_detail($db,1,4,$roles(4),1) !== null, 'stale decline keeps assignment');
hogcare_case_decline($db,1,4,$roles(4),4,
    ['caseId'=>1,'expectedCurrentAssignmentId'=>$a2,'reason'=>'Demo Grund']);
// Netzwerk-Retry derselben Ablehnung ist Replay ohne neue Historie.
assertTrue(hogcare_case_decline($db,1,4,$roles(4),4,
    ['caseId'=>1,'expectedCurrentAssignmentId'=>$a2,'reason'=>'Demo Grund'])['replayed'],
    'decline retry replay');
assertTrue((int)$db->query('SELECT occupied_count FROM places WHERE id=3')->fetchColumn() === 0, 'decline releases place');
$detail = hogcare_case_detail($db,1,1,$roles(1),1);
assertTrue($detail['assignment'] === null && $detail['history'][1]['endReason'] === 'ablehnung'
    && $detail['history'][1]['declineReason'] === 'Demo Grund', 'decline history, case kept');
$declinedList = hogcare_case_list($db,1,1,$roles(1),['assignment'=>'unassigned'])['cases'];
assertTrue($declinedList !== [], 'unassigned filter');
// Ablehnungs-Rueckmeldung in der Liste nur fuer die Station.
$declinedRow = array_values(array_filter($declinedList, static fn($row) => $row['id'] === 1))[0];
assertTrue(($declinedRow['lastDecline']['reason'] ?? null) === 'Demo Grund'
    && ($declinedRow['lastDecline']['memberName'] ?? null) !== null,
    'station sees decline feedback in list');
$tierarztRow = array_values(array_filter(
    hogcare_case_list($db,1,7,$roles(7))['cases'],
    static fn($row) => $row['id'] === 1))[0];
assertTrue($tierarztRow['lastDecline'] === null, 'tierarzt does not see decline feedback');
// Dieselbe Person erneut zugewiesen: Retry der alten Ablehnung ist
// veraltet (409), kein Replay, neue Zuweisung bleibt aktiv.
$result = hogcare_case_assign($db,1,2,$roles(2),2,[
    'caseId'=>1,'membershipId'=>4,'placeId'=>3,'expectedCurrentAssignmentId'=>null]);
expectError(fn() => hogcare_case_decline($db,1,4,$roles(4),4,
    ['caseId'=>1,'expectedCurrentAssignmentId'=>$a2,'reason'=>'Demo Grund']),
    409,'assignment_changed','stale decline retry after reassign is no replay');
assertTrue(hogcare_case_detail($db,1,4,$roles(4),1)['assignment']['id'] === $result['assignmentId'],
    'reassigned assignment survives stale decline retry');
hogcare_case_unassign($db,1,2,$roles(2),2,[
    'caseId'=>1,'expectedCurrentAssignmentId'=>$result['assignmentId']]);

// Labor+Innen zugewiesen: Fallzugriff ueber Paeppler-Rolle, aber
// harte Labor-Sperre ohne Finder/Kontakt; Labor allein weiter nichts.
$result = hogcare_case_assign($db,1,2,$roles(2),2,[
    'caseId'=>1,'membershipId'=>6,'expectedCurrentAssignmentId'=>null]);
$laborCarerDetail = hogcare_case_detail($db,1,6,$roles(6),1);
assertTrue($laborCarerDetail !== null && !isset($laborCarerDetail['finder'])
    && !isset($laborCarerDetail['contactPerson']), 'labor+carer assigned without finder/contact');
expectError(fn() => hogcare_case_mark_release($db,1,6,$roles(6),6,['caseId'=>1]),
    403,'release_forbidden','assigned innen carer cannot mark release');
hogcare_case_unassign($db,1,2,$roles(2),2,[
    'caseId'=>1,'expectedCurrentAssignmentId'=>$result['assignmentId']]);
assertTrue(hogcare_case_detail($db,1,6,$roles(6),1) === null, 'unassign removes access');
// Netzwerk-Retry des unassign mit alter ID ist Replay, kein 409.
assertTrue(hogcare_case_unassign($db,1,2,$roles(2),2,[
    'caseId'=>1,'expectedCurrentAssignmentId'=>$result['assignmentId']])['replayed'], 'unassign retry replay');

// Abschluss Fall2: Zuweisung endet, Box frei, kein Zuweisen/erneutes Schliessen.
$db->exec("UPDATE tenant_memberships SET is_active = 0, offboarded_at = CURRENT_TIMESTAMP,
    offboard_label = 'Ehemaliges Mitglied #2' WHERE id = 2");
$db->exec('DELETE FROM membership_roles WHERE membership_id = 2');
assertTrue(!hogcare_tasks_case_is_active(hogcare_case_access($db,1,2,$roles(2),2))
    && hogcare_tasks_case_is_active(hogcare_case_access($db,1,1,$roles(1),2)),
    'roleless offboarded assignee loses task case access while station leadership retains it');
assertTrue(hogcare_tasks_assignment_needs_handover(
    $db, 1, 2, (int)hogcare_case_active_assignment($db, 1, 2)['id']
),
    'offboarded assignment owner is routed for station-lead handover');
hogcare_case_close($db,1,1,$roles(1),1,['caseId'=>2,'closureType'=>'verlegung','note'=>'Demo Abschluss']);
$detail = hogcare_case_detail($db,1,1,$roles(1),2);
assertTrue($detail['closureLabel'] === 'Verlegung', 'closure label verlegung');
$db->exec("UPDATE cases SET closure_type = 'tierarzt' WHERE id = 2");
assertTrue(hogcare_case_detail($db,1,1,$roles(1),2)['closureLabel'] === 'Übergabe an Tierarzt',
    'legacy tierarzt closure label readable');
$db->exec("UPDATE cases SET closure_type = 'verlegung' WHERE id = 2");
assertTrue(!$detail['canEditMasterData'] && count($detail['masterDataChanges']) === 7
    && $detail['masterDataChanges'][6]['reason'] === 'Demo Korrekturgrund',
    'closed case master history stays readable for station/admin');
assertTrue(!isset(hogcare_case_detail($db,1,7,$roles(7),2)['masterDataChanges']),
    'closed case master history hidden from vet');
assertTrue($detail['canReopen'] && !$detail['canClose'], 'closed detail can reopen');
assertTrue($detail['status'] === 'abgeschlossen' && $detail['closureType'] === 'verlegung'
    && $detail['assignment'] === null && $detail['history'][0]['endReason'] === 'abschluss', 'close ends assignment');
assertTrue((int)$db->query('SELECT occupied_count FROM places WHERE id=1')->fetchColumn() === 0, 'close releases place');
expectError(fn() => hogcare_case_assign($db,1,1,$roles(1),1,[
    'caseId'=>2,'membershipId'=>3,'expectedCurrentAssignmentId'=>null]), 409,'case_closed','closed not assignable');
expectError(fn() => hogcare_case_close($db,1,1,$roles(1),1,['caseId'=>2,'closureType'=>'tod']),
    409,'case_closed','double close');
// Liste: Suche/Status, keine Finder-Felder irgendwo.
assertTrue(count(hogcare_case_list($db,1,1,$roles(1),['limit'=>1])['cases']) === 1
    && count(hogcare_case_list($db,1,1,$roles(1),['limit'=>1,'offset'=>1])['cases']) === 1, 'list pagination');
$list = hogcare_case_list($db,1,1,$roles(1),['search'=>'DEMO-0002','status'=>'abgeschlossen']);
assertTrue(count($list['cases']) === 1 && !str_contains(json_encode($list), 'Demo Finder'), 'list search no finder');
// #23: Suche trifft Status/Abschlussart/Station als deutsches Label,
// Summary traegt aktive Platzkapazitaet nur fuer view_all, Stationen
// sind Filteroptionen ohne Fremdverein, DTO traegt Platzbelegung.
assertTrue(count(hogcare_case_list($db,1,1,$roles(1),['search'=>'Verlegung'])['cases']) === 1,
    'list search closure label');
assertTrue(count(hogcare_case_list($db,1,1,$roles(1),['search'=>'abgeschlossen'])['cases']) >= 1
    && array_reduce(hogcare_case_list($db,1,1,$roles(1),['search'=>'abgeschlossen'])['cases'],
        static fn(bool $ok, array $row): bool => $ok && $row['status'] === 'abgeschlossen', true),
    'list search status label only closed');
assertTrue(count(hogcare_case_list($db,1,1,$roles(1),['search'=>'Demo-Station'])['cases']) >= 1,
    'list search station name');
assertTrue(count(hogcare_case_list($db,1,1,$roles(1),['search'=>'Fremde Station'])['cases']) === 0,
    'list search foreign station empty');
$summaryList = hogcare_case_list($db,1,1,$roles(1));
assertTrue($summaryList['summary']['placeCapacity'] === 7
    && $summaryList['summary']['placeFree']
        === $summaryList['summary']['placeCapacity'] - $summaryList['summary']['placeOccupied'],
    'summary active place capacity');
assertTrue(array_column($summaryList['stations'], 'id') === [1, 3],
    'station filter options tenant only');
$carerList = hogcare_case_list($db,1,3,$roles(3));
assertTrue($carerList['summary'] === null
    && array_diff(array_column($carerList['stations'], 'id'), [1, 3]) === [],
    'carer no summary, stations only own assignments');
assertTrue(array_key_exists('placeCapacity', $summaryList['cases'][0])
    && array_key_exists('placeOccupied', $summaryList['cases'][0]),
    'list DTO place occupancy keys');
expectError(fn() => hogcare_case_list($db,1,1,$roles(1),['status'=>'offen']),
    422, 'status_invalid', 'invalid status filter rejected');
expectError(fn() => hogcare_case_list($db,1,1,$roles(1),['assignment'=>'alle']),
    422, 'assignment_invalid', 'invalid assignment filter rejected');
// Audit: Zuweisung/Ablehnung/Abschluss ohne Freitext-Gruende.
$audit = $db->query('SELECT action, metadata FROM audit_events')->fetchAll(PDO::FETCH_ASSOC);
$actions = array_column($audit, 'action');
expectError(fn() => hogcare_case_update_master_data($db,1,1,$roles(1),1,[
    'caseId'=>2,'expectedVersion'=>2,'reason'=>'Demo zu spaet',
    'fields'=>array_merge($masterFields, ['notes'=>'Demo nach Abschluss'])]),
    409,'case_closed','closed case master data locked');
expectError(fn() => hogcare_case_update_master_data($db,1,1,$roles(1),1,[
    'caseId'=>2,'expectedVersion'=>2,'reason'=>'Demo Replay nach Abschluss',
    'fields'=>$masterFields]),
    409,'case_closed','closed case identical values are not replay');
expectError(fn() => hogcare_case_rollback_master_data($db,1,1,$roles(1),1,[
    'caseId'=>2,'changeId'=>1,'expectedVersion'=>4,'reason'=>'Demo zu spaet']),
    409,'case_closed','closed case rollback locked');
foreach (['case.assigned','case.assignment_declined','case.closed','case.release_requested','case.master_data_updated','case.master_data_rolled_back'] as $action) {
    assertTrue(in_array($action, $actions, true), "audit $action");
}
assertTrue(!str_contains(json_encode($audit), 'Demo Grund'), 'audit no free text');

// Wieder oeffnen: nur cases.reopen (Admin/Stationsleitung), nicht
// cases.close des Stationspersonals. Zuweisung/Platz bleiben beendet,
// Abschlussdaten werden geleert, Audit nennt nur fruehere Art/Zeit.
$db->exec("INSERT INTO users VALUES (11,'personal2@example.invalid','Demo personal2',1)");
$db->exec("INSERT INTO tenant_memberships (id,tenant_id,user_id,role_key,is_active) VALUES (11,1,11,'member',1)");
$db->exec("INSERT INTO membership_roles VALUES (11,'stationspersonal')");
assertTrue(hogcare_cases_roles_can($roles(11), 'cases.close')
    && !hogcare_case_detail($db,1,11,$roles(11),2)['canReopen'],
    'stationspersonal detail cannot reopen despite cases.close');
expectError(fn() => hogcare_case_reopen($db,1,11,$roles(11),11,['caseId'=>2]),
    403,'reopen_forbidden','stationspersonal cannot reopen');
assertTrue(hogcare_case_detail($db,1,1,$roles(1),2)['status'] === 'abgeschlossen',
    'stationspersonal reopen attempt leaves case closed');
assertTrue(hogcare_case_detail($db,1,8,$roles(8),2)['canReopen'],
    'admin detail can reopen');
expectError(fn() => hogcare_case_reopen($db,1,7,$roles(7),7,['caseId'=>2]),
    403,'reopen_forbidden','vet cannot reopen');
hogcare_case_reopen($db,1,1,$roles(1),1,['caseId'=>2]);
$detail = hogcare_case_detail($db,1,1,$roles(1),2);
assertTrue($detail['status'] === 'aktiv' && $detail['canClose'] && !$detail['canReopen']
    && $detail['closureType'] === null && $detail['closedAt'] === null
    && $detail['assignment'] === null, 'reopen activates without restoring assignment');
expectError(fn() => hogcare_case_reopen($db,1,1,$roles(1),1,['caseId'=>2]),
    409,'case_active','double reopen');
$reopenAudit = $db->query("SELECT metadata FROM audit_events WHERE action='case.reopened'")->fetchColumn();
assertTrue(str_contains((string)$reopenAudit, 'verlegung')
    && !str_contains((string)$reopenAudit, 'Demo Abschluss'), 'reopen audit without closure note');
hogcare_case_close($db,1,1,$roles(1),1,['caseId'=>2,'closureType'=>'verlegung','note'=>'Demo Abschluss']);

// Zieltyp zuerst (#204): Station ohne Person, Tierarzt-Verzeichnis,
// Innen/Aussen nur mit passendem freien eigenen Platz; Winterschlaf
// ist ein Zweck des Aussenplatzes, kein eigener Zieltyp.
// Personal-Rolle wurde oben fuer den Rollenentzug-Test geloescht.
$db->exec("INSERT INTO membership_roles VALUES (2,'stationspersonal')");
$db->exec("INSERT INTO cases (id,tenant_id,station_id,intake_at,case_number_year,case_number_seq,case_number,created_by_membership_id)
  VALUES (4,1,1,'2026-12-29 10:00:00',2026,4,'2026-DEMO-0004',2)");
$db->exec("INSERT INTO places (id,tenant_id,station_id,owner_membership_id,name,location_kind,capacity,occupied_count,is_active)
  VALUES (20,1,1,4,'Wintergehege','aussen',1,0,1),(21,1,3,NULL,'Zweite Box','innen',2,0,1)");
$db->exec("INSERT INTO place_purposes (tenant_id,place_id,purpose) VALUES (1,20,'gehege'),(1,20,'winterschlaf')");
// phase-Feld widerspricht dem Zieltyp: Phase folgt targetType.
$stationAssign = hogcare_case_assign($db,1,1,$roles(1),1,[
    'caseId'=>4,'targetType'=>'station','stationId'=>3,'placeId'=>21,'phase'=>'innen',
    'membershipId'=>null,'expectedCurrentAssignmentId'=>null]);
$stationDetail = hogcare_case_detail($db,1,2,$roles(2),4);
// Fallstation (Aufnahme/Fallnummer) bleibt Station 1, Zielstation
// steht nur in der Zuweisung.
assertTrue($stationDetail['assignment']['membershipId'] === null
    && $stationDetail['assignment']['stationId'] === 3
    && $stationDetail['assignment']['stationName'] === 'Zweite'
    && $stationDetail['assignment']['targetType'] === 'station'
    && $stationDetail['assignment']['phase'] === 'station'
    && $stationDetail['stationId'] === 1
    && $stationDetail['stationName'] === 'Demo-Station'
    && (int)$db->query('SELECT station_id FROM cases WHERE id=4')->fetchColumn() === 1,
    'station assignment without person, case station unchanged');
assertTrue(hogcare_case_list($db,1,1,$roles(1),['phase'=>'station'])['cases'] !== []
    && array_filter(hogcare_case_list($db,1,1,$roles(1),['phase'=>'station'])['cases'],
        static fn(array $row): bool => $row['id'] === 4 && $row['memberName'] === 'Zweite'
            && $row['stationId'] === 1 && $row['phase'] === 'station') !== [],
    'station assignment in list/filter, target station as responsible');
assertTrue(array_filter(hogcare_case_list($db,1,1,$roles(1),['stationId'=>1])['cases'],
        static fn(array $row): bool => $row['id'] === 4) !== []
    && array_filter(hogcare_case_list($db,1,1,$roles(1),['stationId'=>3])['cases'],
        static fn(array $row): bool => $row['id'] === 4) === []
    && array_filter(hogcare_case_list($db,1,1,$roles(1),['search'=>'Zweite'])['cases'],
        static fn(array $row): bool => $row['id'] === 4) !== [],
    'station filter is case station, target station searchable');
$todayCases = hogcare_tasks_visible_cases($db,1,['id'=>2,'roles'=>$roles(2)],'station');
assertTrue(isset($todayCases[4]) && $todayCases[4]['assigneeId'] === null
    && $todayCases[4]['handoverToStationLead'] === false, 'station assignment in today list');
expectError(fn() => hogcare_case_assign($db,1,1,$roles(1),1,[
    'caseId'=>4,'targetType'=>'station','stationId'=>2,'membershipId'=>null,
    'expectedCurrentAssignmentId'=>$stationAssign['assignmentId']]), 404,'station_not_found','foreign station hidden');
// Tierarzt anlegen, Duplikat-Schutz, danach zuweisen (kein User).
$vet = hogcare_veterinarian_create($db,1,1,$roles(1),1,
    ['name'=>'Demo Praxis','city'=>'Demo-Ort','phone'=>'0123 456789'])['veterinarian'];
expectError(fn() => hogcare_veterinarian_create($db,1,1,$roles(1),1,
    ['name'=>'Demo Praxis','city'=>'Demo-Ort']), 409,'veterinarian_duplicate','vet duplicate guard');
expectError(fn() => hogcare_veterinarian_create($db,1,1,$roles(1),1,
    ['name'=>'demo praxis','city'=>'Anderer Ort']), 409,'veterinarian_duplicate','vet duplicate same name other city');
assertTrue(!array_key_exists('phone', $vet) && !array_key_exists('email', $vet),
    'vet DTO without phone/email');
expectError(fn() => hogcare_veterinarian_create($db,1,5,$roles(5),5,
    ['name'=>'Labor Praxis']), 403,'assign_forbidden','labor cannot create vet');
// Duplikat auch bei abweichendem Namen ueber E-Mail; bestaetigte
// Anlage danach moeglich. Audit zeigt auf den Tierarzt, nicht Fall.
$vetMail = hogcare_veterinarian_create($db,1,1,$roles(1),1,
    ['name'=>'Demo Tierklinik','email'=>'demo@example.org'])['veterinarian'];
expectError(fn() => hogcare_veterinarian_create($db,1,1,$roles(1),1,
    ['name'=>'Andere Praxis','email'=>'DEMO@example.org']),
    409,'veterinarian_duplicate','vet duplicate by email');
$vetConfirmed = hogcare_veterinarian_create($db,1,1,$roles(1),1,
    ['name'=>'Andere Praxis','email'=>'demo@example.org','confirmDuplicate'=>true])['veterinarian'];
assertTrue($vetConfirmed['id'] !== $vetMail['id'], 'vet duplicate confirmed creates');
$auditVet = $db->query("SELECT entity_type, entity_id FROM audit_events
  WHERE action = 'veterinarian.created' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
assertTrue($auditVet['entity_type'] === 'veterinarian'
    && (int)$auditVet['entity_id'] === $vetConfirmed['id'], 'vet audit entity');
$db->exec("INSERT INTO places (id,tenant_id,station_id,owner_membership_id,name,location_kind,capacity,occupied_count,is_active)
  VALUES (23,1,1,4,'Frei','aussen',1,0,1)");
$candidates204 = hogcare_case_assignment_candidates($db,1,$roles(2));
assertTrue(array_column($candidates204['veterinarians'], 'id') === [$vetConfirmed['id'], $vet['id'], $vetMail['id']]
    && array_filter($candidates204['placeTotals'], static fn(array $t): bool =>
        $t['ownerMembershipId'] === 4 && $t['stationId'] === 1
        && $t['locationKind'] === 'aussen' && $t['free'] >= 2) !== []
    && array_column($candidates204['stations'], 'id') === [1, 3]
    && $candidates204['placeTotals'] !== [], 'candidates stations/vets/totals');
$vetAssign = hogcare_case_assign($db,1,1,$roles(1),1,[
    'caseId'=>4,'targetType'=>'tierarzt','veterinarianId'=>$vet['id'],'membershipId'=>null,
    'phase'=>'station',
    'expectedCurrentAssignmentId'=>$stationAssign['assignmentId']]);
$vetDetail = hogcare_case_detail($db,1,2,$roles(2),4);
assertTrue($vetDetail['assignment']['veterinarianName'] === 'Demo Praxis'
    && $vetDetail['assignment']['membershipId'] === null
    && $vetDetail['assignment']['phase'] === 'tierarzt'
    && $vetDetail['stationId'] === 1
    && !isset($vetDetail['finder']), 'vet contact assignment, phase from target type, no finder for case 4');
assertTrue((int)$db->query('SELECT occupied_count FROM places WHERE id=21')->fetchColumn() === 0,
    'station place released on vet handover');
// Gegenart serverseitig; Winterschlaf nur als Aussenplatz-Zweck.
// Fallstation ist unveraendert Station 1, die Plaetze unten auch.
expectError(fn() => hogcare_case_assign($db,1,1,$roles(1),1,[
    'caseId'=>4,'targetType'=>'innen','membershipId'=>3,'placeId'=>6,
    'expectedCurrentAssignmentId'=>$vetAssign['assignmentId']]), 422,'phase_invalid','innen rejects aussen place');
expectError(fn() => hogcare_case_assign($db,1,1,$roles(1),1,[
    'caseId'=>4,'targetType'=>'winterschlaf','membershipId'=>4,'placeId'=>20,
    'expectedCurrentAssignmentId'=>$vetAssign['assignmentId']]), 422,'assign_invalid','winter is no target type');
expectError(fn() => hogcare_case_assign($db,1,1,$roles(1),1,[
    'caseId'=>4,'targetType'=>'aussen','membershipId'=>4,'placeId'=>7,
    'expectedCurrentAssignmentId'=>$vetAssign['assignmentId']]), 422,'phase_invalid','aussen rejects innen place');
$winterAssign = hogcare_case_assign($db,1,1,$roles(1),1,[
    'caseId'=>4,'targetType'=>'aussen','membershipId'=>4,'placeId'=>20,'phase'=>'innen',
    'expectedCurrentAssignmentId'=>$vetAssign['assignmentId']]);
$winterDetail = hogcare_case_detail($db,1,4,$roles(4),4);
assertTrue($winterDetail['assignment']['targetType'] === 'aussen'
    && $winterDetail['assignment']['phase'] === 'aussen', 'winter place assignment is aussen');
assertTrue(array_filter(hogcare_case_list($db,1,1,$roles(1),['phase'=>'winterschlaf'])['cases'],
    static fn(array $row): bool => $row['id'] === 4) !== [], 'winter filter');
// Kompakte Personenliste + keine Platzwahl bei Paepplern (#204):
// Teams in den Kandidaten, Server belegt ohne placeId einen freien
// eigenen Platz (Anzahl), voller Paeppler wird abgelehnt.
$db->exec("INSERT INTO teams VALUES (1,1,'Demo Team Nord',1),(2,1,'Demo Team Aus',0)");
$db->exec("INSERT INTO team_members VALUES (1,1,4,'member'),(1,2,4,'member')");
$candidatesTeam = hogcare_case_assignment_candidates($db,1,$roles(2));
$member4 = array_values(array_filter($candidatesTeam['members'],
    static fn(array $m): bool => $m['membershipId'] === 4))[0];
assertTrue($member4['teams'] === [['id'=>1,'name'=>'Demo Team Nord']]
    && array_column($candidatesTeam['teams'], 'id') === [1],
    'candidates teams, inactive team hidden');
$occupiedBefore = (int)$db->query('SELECT SUM(occupied_count) FROM places WHERE owner_membership_id=4 AND location_kind=\'aussen\'')->fetchColumn();
$autoAssign = hogcare_case_assign($db,1,1,$roles(1),1,[
    'caseId'=>4,'targetType'=>'aussen','membershipId'=>4,'placeId'=>null,
    'expectedCurrentAssignmentId'=>$winterAssign['assignmentId']]);
$autoDetail = hogcare_case_detail($db,1,2,$roles(2),4);
assertTrue($autoDetail['assignment']['membershipId'] === 4
    && $autoDetail['assignment']['placeId'] === 20
    && (int)$db->query('SELECT SUM(occupied_count) FROM places WHERE owner_membership_id=4 AND location_kind=\'aussen\'')->fetchColumn() === $occupiedBefore,
    'auto place keeps current place, occupancy count unchanged');
// Neuer Fall ohne placeId: ein freier Platz wird belegt (Anzahl +1).
$db->exec("INSERT INTO cases (id,tenant_id,station_id,intake_at,case_number_year,case_number_seq,case_number,created_by_membership_id)
  VALUES (5,1,1,'2026-12-29 11:00:00',2026,5,'2026-DEMO-0005',2)");
$autoAssign2 = hogcare_case_assign($db,1,1,$roles(1),1,[
    'caseId'=>5,'targetType'=>'aussen','membershipId'=>4,'placeId'=>null,
    'expectedCurrentAssignmentId'=>null]);
assertTrue(hogcare_case_detail($db,1,2,$roles(2),5)['assignment']['placeId'] !== null
    && (int)$db->query('SELECT SUM(occupied_count) FROM places WHERE owner_membership_id=4 AND location_kind=\'aussen\'')->fetchColumn() === $occupiedBefore + 1,
    'auto place reserves one free place');
// Replay ohne placeId ist kein neuer Historien-Eintrag.
$replayAuto = hogcare_case_assign($db,1,1,$roles(1),1,[
    'caseId'=>5,'targetType'=>'aussen','membershipId'=>4,'placeId'=>null,
    'expectedCurrentAssignmentId'=>null]);
assertTrue($replayAuto['replayed'] === true
    && $replayAuto['assignmentId'] === $autoAssign2['assignmentId'], 'auto place replay');
// Voller Paeppler ohne freien Platz: 422 statt Ueberbuchung.
$db->exec("INSERT INTO cases (id,tenant_id,station_id,intake_at,case_number_year,case_number_seq,case_number,created_by_membership_id)
  VALUES (6,1,1,'2026-12-29 12:00:00',2026,6,'2026-DEMO-0006',2)");
$db->exec('UPDATE places SET occupied_count = capacity WHERE owner_membership_id = 3 AND location_kind = \'innen\' AND station_id = 1');
expectError(fn() => hogcare_case_assign($db,1,1,$roles(1),1,[
    'caseId'=>6,'targetType'=>'innen','membershipId'=>3,'placeId'=>null,
    'expectedCurrentAssignmentId'=>null]), 422,'place_unavailable','full carer rejected');

// Phase aus target_type, auch wenn die gespeicherte Phase aus
// der Vorschau abweicht (Detail, Liste und Phasenfilter).
$db->exec("UPDATE case_assignments SET target_type='aussen', phase='innen'
  WHERE id = " . (int)$autoAssign2['assignmentId']);
$legacyPhase = hogcare_case_detail($db,1,2,$roles(2),5);
assertTrue($legacyPhase['assignment']['targetType'] === 'aussen'
    && $legacyPhase['assignment']['phase'] === 'aussen'
    && array_filter(hogcare_case_list($db,1,1,$roles(1),['phase'=>'aussen'])['cases'],
        static fn(array $row): bool => $row['id'] === 5
            && $row['targetType'] === 'aussen' && $row['phase'] === 'aussen') !== []
    && array_filter(hogcare_case_list($db,1,1,$roles(1),['phase'=>'innen'])['cases'],
        static fn(array $row): bool => $row['id'] === 5) === [],
    'phase derived from target type in detail/list/filter');
$todayAussen = hogcare_tasks_visible_cases($db,1,['id'=>2,'roles'=>$roles(2)],'aussen');
$todayInnen = hogcare_tasks_visible_cases($db,1,['id'=>2,'roles'=>$roles(2)],'innen');
assertTrue(isset($todayAussen[5]) && !isset($todayInnen[5])
    && $todayAussen[5]['targetType'] === 'aussen'
    && $todayAussen[5]['phase'] === 'aussen'
    && $todayAussen[5]['phaseLabel'] === 'Außenpflege',
    'phase derived from target type in today list/filter');
// Altbestand Vorschau: target_type/phase 'winterschlaf' wird in
// Detail und Liste auf 'aussen' normalisiert (kein Zieltyp).
$db->exec("UPDATE case_assignments SET target_type='winterschlaf', phase='winterschlaf'
  WHERE id = " . (int)$autoAssign2['assignmentId']);
$legacyWinter = hogcare_case_detail($db,1,2,$roles(2),5);
assertTrue($legacyWinter['assignment']['targetType'] === 'aussen'
    && $legacyWinter['assignment']['phase'] === 'aussen'
    && array_filter(hogcare_case_list($db,1,1,$roles(1),[])['cases'],
        static fn(array $row): bool => $row['id'] === 5
            && $row['targetType'] === 'aussen' && $row['phase'] === 'aussen') !== [],
    'legacy winterschlaf normalized to aussen');
$todayWinter = hogcare_tasks_visible_cases($db,1,['id'=>2,'roles'=>$roles(2)],'aussen');
assertTrue(isset($todayWinter[5]) && $todayWinter[5]['targetType'] === 'aussen'
    && $todayWinter[5]['phaseLabel'] === 'Außenpflege',
    'legacy winterschlaf normalized in today list');
// Legacy-Station-Zuweisung mit Person: unveraendertes Speichern als
// Station behaelt die Person (Replay, kein neuer Eintrag).
$db->exec("INSERT INTO case_assignments
  (tenant_id,case_id,membership_id,place_id,phase,assigned_by_membership_id,station_id,target_type)
  VALUES (1,6,2,NULL,'station',1,NULL,'station')");
$legacyStationId = (int)$db->lastInsertId();
$legacyReplay = hogcare_case_assign($db,1,1,$roles(1),1,[
    'caseId'=>6,'targetType'=>'station','stationId'=>1,'membershipId'=>null,'placeId'=>null,
    'expectedCurrentAssignmentId'=>$legacyStationId]);
assertTrue($legacyReplay['replayed'] === true
    && $legacyReplay['assignmentId'] === $legacyStationId
    && hogcare_case_detail($db,1,2,$roles(2),6)['assignment']['membershipId'] === 2,
    'legacy station person preserved on unchanged save');
// Tagesliste: Auch Station/Tierarzt folgen target_type, nicht einer
// abweichenden gespeicherten Phase (Filter und Label).
$db->exec("UPDATE case_assignments SET phase='innen' WHERE id = $legacyStationId");
$todayStation = hogcare_tasks_visible_cases($db,1,['id'=>2,'roles'=>$roles(2)],'station');
$todayInnen = hogcare_tasks_visible_cases($db,1,['id'=>2,'roles'=>$roles(2)],'innen');
assertTrue(isset($todayStation[6]) && !isset($todayInnen[6])
    && $todayStation[6]['targetType'] === 'station'
    && $todayStation[6]['phaseLabel'] === 'Station',
    'station target type wins in today list/filter');
$db->exec("UPDATE case_assignments SET target_type='tierarzt', phase='station'
  WHERE id = $legacyStationId");
$todayAll = hogcare_tasks_visible_cases($db,1,['id'=>2,'roles'=>$roles(2)],'alle');
$todayStation = hogcare_tasks_visible_cases($db,1,['id'=>2,'roles'=>$roles(2)],'station');
assertTrue(isset($todayAll[6]) && !isset($todayStation[6])
    && $todayAll[6]['targetType'] === 'tierarzt'
    && $todayAll[6]['phase'] === 'tierarzt'
    && $todayAll[6]['phaseLabel'] === 'Tierarzt',
    'vet target type wins in today list/filter');

// Copilot-Fund: Replay erst mit endgueltigem Platz. Alt-Zuweisung
// ohne Platz, unveraendertes Speichern belegt einen freien Platz
// statt als Replay platzlos zu bleiben.
$db->exec("INSERT INTO cases (id,tenant_id,station_id,intake_at,case_number_year,case_number_seq,case_number,created_by_membership_id)
  VALUES (7,1,1,'2026-12-29 13:00:00',2026,7,'2026-DEMO-0007',2)");
$db->exec("INSERT INTO places (id,tenant_id,station_id,owner_membership_id,name,location_kind,capacity,occupied_count,is_active)
  VALUES (24,1,1,4,'Frei Zwei','aussen',1,0,1)");
$db->exec("INSERT INTO case_assignments
  (tenant_id,case_id,membership_id,place_id,phase,assigned_by_membership_id,target_type)
  VALUES (1,7,4,NULL,'aussen',1,'aussen')");
$placelessId = (int)$db->lastInsertId();
$occupiedPlacelessBefore = (int)$db->query(
    "SELECT SUM(occupied_count) FROM places WHERE owner_membership_id=4 AND location_kind='aussen'")->fetchColumn();
$placelessSave = hogcare_case_assign($db,1,1,$roles(1),1,[
    'caseId'=>7,'targetType'=>'aussen','membershipId'=>4,'placeId'=>null,
    'expectedCurrentAssignmentId'=>$placelessId]);
assertTrue($placelessSave['replayed'] === false
    && hogcare_case_detail($db,1,2,$roles(2),7)['assignment']['placeId'] !== null
    && (int)$db->query(
        "SELECT SUM(occupied_count) FROM places WHERE owner_membership_id=4 AND location_kind='aussen'")
        ->fetchColumn() === $occupiedPlacelessBefore + 1,
    'placeless legacy assignment reserves final place, no early replay');
// Tierarzt-Kontakt mit stationId wird abgelehnt statt ignoriert.
expectError(fn() => hogcare_case_assign($db,1,1,$roles(1),1,[
    'caseId'=>7,'targetType'=>'tierarzt','veterinarianId'=>$vet['id'],
    'stationId'=>1,'membershipId'=>null,
    'expectedCurrentAssignmentId'=>$placelessSave['assignmentId']]),
    422,'target_invalid','vet contact rejects stationId');

echo "case assignment tests ok\n";
