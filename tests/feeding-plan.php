<?php
declare(strict_types=1);
// Fütterungsplan (#26): append-only Kette, Rechte über das echte
// A-Zugriffsprädikat, Übersicht für die Tagesliste ohne Finder-PII.
require_once __DIR__ . '/../public/api/feeding-plan-lib.php';
require_once __DIR__ . '/../public/api/case-assignments-lib.php';
function assertTrue(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "feeding plan tests ok (sqlite skipped)\n"; exit(0);
}
$db = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY)');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, display_name TEXT, is_active INTEGER NOT NULL DEFAULT 1)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
  is_active INTEGER NOT NULL DEFAULT 1, offboarded_at TEXT, offboard_label TEXT, UNIQUE(tenant_id, id))');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)');
$db->exec('CREATE TABLE stations (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, UNIQUE(tenant_id, id))');
$db->exec("CREATE TABLE cases (id INTEGER PRIMARY KEY, tenant_id INTEGER, station_id INTEGER,
  case_number TEXT, status TEXT NOT NULL DEFAULT 'aktiv', UNIQUE(tenant_id, id))");
$db->exec('CREATE TABLE case_assignments (id INTEGER PRIMARY KEY, tenant_id INTEGER, case_id INTEGER,
  membership_id INTEGER, phase TEXT, ended_at TEXT)');
$db->exec("CREATE TABLE case_history_entries (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER,
  case_id INTEGER, entry_type TEXT, entry_kind TEXT, occurred_at TEXT, weight_grams INTEGER,
  corrects_entry_id INTEGER, UNIQUE(tenant_id, corrects_entry_id))");
$db->exec("CREATE TABLE case_feeding_plans (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL,
  case_id INTEGER NOT NULL, entry_kind TEXT NOT NULL DEFAULT 'normal', corrects_entry_id INTEGER,
  plan_kind TEXT, food_text TEXT, amount_value NUMERIC, amount_unit TEXT, water_text TEXT,
  schedule_text TEXT, note TEXT, correction_reason TEXT, author_membership_id INTEGER NOT NULL,
  idempotency_key TEXT NOT NULL, recorded_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE(tenant_id, idempotency_key), UNIQUE(tenant_id, corrects_entry_id))");
$db->exec('CREATE TABLE audit_events (id INTEGER PRIMARY KEY, tenant_id INTEGER, actor_user_id INTEGER,
  action TEXT, event_type TEXT, entity_type TEXT, entity_id TEXT, metadata TEXT)');
// Bewusst keine case_finder_details-Tabelle: kein Join-Pfad zu Finder-PII.

$db->exec('INSERT INTO tenants VALUES (1),(2)');
$db->exec("INSERT INTO users (id, display_name) VALUES (1,'Demo Station'),(2,'Demo Innen'),(3,'Demo Aussen'),
  (4,'Demo Labor'),(5,'Demo Tierarzt'),(6,'Demo Labor Station'),(7,'Demo Fremd')");
$db->exec('INSERT INTO tenant_memberships (id, tenant_id, user_id) VALUES
  (1,1,1),(2,1,2),(3,1,3),(4,1,4),(5,1,5),(6,1,6),(7,2,7)');
$db->exec("INSERT INTO membership_roles VALUES (1,'stationspersonal'),(2,'innenpaeppler'),
  (3,'aussenpaeppler'),(4,'labor'),(5,'tierarzt'),(6,'labor'),(6,'stationspersonal'),(7,'stationspersonal')");
$db->exec("INSERT INTO stations VALUES (1,1,'Demo-Station'),(2,2,'Fremde Station')");
$db->exec("INSERT INTO cases VALUES (1,1,1,'2026-DEMO-1','aktiv'),(2,1,1,'2026-DEMO-2','abgeschlossen'),
  (3,2,2,'2026-FREMD-1','aktiv'),(4,1,1,'2026-DEMO-4','aktiv')");
$db->exec("INSERT INTO case_assignments VALUES (1,1,1,2,'innen',NULL)");
// Gewicht: 400 g korrigiert auf 420 g, wirksam ist die Korrektur.
$db->exec("INSERT INTO case_history_entries (id, tenant_id, case_id, entry_type, entry_kind, occurred_at, weight_grams)
  VALUES (1,1,1,'weight','normal','2026-12-20 09:00:00',400)");
$db->exec("INSERT INTO case_history_entries (id, tenant_id, case_id, entry_type, entry_kind, occurred_at, weight_grams, corrects_entry_id)
  VALUES (2,1,1,'weight','correction','2026-12-20 09:00:00',420,1)");

$station = ['id' => 1, 'userId' => 1, 'roles' => ['stationspersonal']];
$assigned = ['id' => 2, 'userId' => 2, 'roles' => ['innenpaeppler']];
$unassigned = ['id' => 3, 'userId' => 3, 'roles' => ['aussenpaeppler']];
$lab = ['id' => 4, 'userId' => 4, 'roles' => ['labor']];
$vet = ['id' => 5, 'userId' => 5, 'roles' => ['tierarzt']];
$labStation = ['id' => 6, 'userId' => 6, 'roles' => ['labor', 'stationspersonal']];
$auditCalls = [];
$audit = static function (...$args) use (&$auditCalls): int { $auditCalls[] = $args; return 1; };
$mk = static function (array $data): array {
    [$errors, $values] = hogcare_feeding_plan_validate($data);
    assertTrue($errors === [], 'fixture valid: ' . json_encode($errors));
    return $values;
};
$plan = [
    'planKind' => 'individual', 'foodText' => 'Demo-Futter', 'amountValue' => '12,5',
    'amountUnit' => 'g', 'waterText' => 'Demo-Wasser', 'scheduleText' => 'Demo-Zeiten',
    'idempotencyKey' => 'feeding-plan-0001',
];

// Anlegen durch Stationspersonal, Dezimalkomma wird geparst.
$created = hogcare_feeding_plan_create($db, 1, $station, 1, $mk($plan), $audit);
assertTrue($created['entry']['amountValue'] === '12.500', 'dezimalkomma');
assertTrue($created['entry']['isEffective'] === true, 'neuer plan wirksam');
assertTrue($created['entry']['authorDisplayName'] === 'Demo Station', 'autor');
assertTrue(count($auditCalls) === 1, 'audit geschrieben');

// Replay identisch = 200-artig ohne zweiten Eintrag, abweichend = Konflikt.
$replay = hogcare_feeding_plan_create($db, 1, $station, 1, $mk($plan), $audit);
assertTrue($replay['replayed'] === true && $replay['entry']['id'] === $created['entry']['id'], 'replay');
try {
    hogcare_feeding_plan_create($db, 1, $station, 1,
        $mk(array_merge($plan, ['foodText' => 'Anderes Demo-Futter'])), $audit);
    assertTrue(false, 'idempotenz konflikt');
} catch (RuntimeException $e) { assertTrue($e->getMessage() === 'idempotency_conflict', 'idempotenz konflikt'); }

// Zweiter normaler Plan neben wirksamem: Konflikt, Korrektur ist der Weg.
try {
    hogcare_feeding_plan_create($db, 1, $station, 1,
        $mk(array_merge($plan, ['idempotencyKey' => 'feeding-plan-0002'])), $audit);
    assertTrue(false, 'zweiter plan konflikt');
} catch (RuntimeException $e) { assertTrue($e->getMessage() === 'feeding_plan_conflict', 'zweiter plan konflikt'); }

// Päppler zugeordnet lesen ok, schreiben 403; nicht zugeordnet 404.
$list = hogcare_feeding_plan_list($db, 1, $assigned, 1);
assertTrue($list['effectivePlan']['foodText'] === 'Demo-Futter', 'paeppler liest plan');
assertTrue($list['canWrite'] === false, 'paeppler kein schreibrecht');
try {
    hogcare_feeding_plan_create($db, 1, $assigned, 1,
        $mk(array_merge($plan, ['idempotencyKey' => 'feeding-plan-0003'])), $audit);
    assertTrue(false, 'paeppler schreiben verboten');
} catch (RuntimeException $e) { assertTrue($e->getMessage() === 'feeding_plan_forbidden', 'paeppler schreiben 403'); }
foreach ([$unassigned, $lab] as $member) {
    try {
        hogcare_feeding_plan_list($db, 1, $member, 1);
        assertTrue(false, 'fremd/labor lesen verboten');
    } catch (DomainException $e) { assertTrue($e->getMessage() === 'case_not_found', 'fremd/labor 404'); }
}
// Tierarzt liest, schreibt nicht. Labor+Stationspersonal wirkt über Union.
assertTrue(hogcare_feeding_plan_list($db, 1, $vet, 1)['canWrite'] === false, 'tierarzt nur lesen');
assertTrue(hogcare_feeding_plan_list($db, 1, $labStation, 1)['canWrite'] === true, 'labor+station union');
// Cross-Tenant: Station aus Verein 1 sieht Fall aus Verein 2 nicht.
try {
    hogcare_feeding_plan_list($db, 1, $station, 3);
    assertTrue(false, 'cross tenant');
} catch (DomainException $e) { assertTrue(true, 'cross tenant 404'); }

// Korrektur ersetzt wirksamen Plan, Original bleibt in der Kette.
$correction = hogcare_feeding_plan_create($db, 1, $station, 1, $mk([
    'entryKind' => 'correction', 'correctsEntryId' => $created['entry']['id'],
    'correctionReason' => 'Demo-Korrektur', 'planKind' => 'standard',
    'foodText' => 'Demo-Standardfutter', 'amountValue' => '10', 'amountUnit' => 'g',
    'idempotencyKey' => 'feeding-plan-0004',
]), $audit);
$list = hogcare_feeding_plan_list($db, 1, $station, 1);
assertTrue($list['effectivePlan']['id'] === $correction['entry']['id'], 'korrektur wirksam');
assertTrue(count($list['entries']) === 2, 'kette vollstaendig');
// Korrektur auf Nicht-Kopf: Konflikt.
try {
    hogcare_feeding_plan_create($db, 1, $station, 1, $mk([
        'entryKind' => 'correction', 'correctsEntryId' => $created['entry']['id'],
        'correctionReason' => 'Demo', 'planKind' => 'standard', 'foodText' => 'Demo',
        'idempotencyKey' => 'feeding-plan-0005',
    ]), $audit);
    assertTrue(false, 'nicht-kopf konflikt');
} catch (RuntimeException $e) { assertTrue($e->getMessage() === 'feeding_plan_conflict', 'nicht-kopf 409'); }

// Void entfernt wirksamen Plan, danach neuer Plan möglich.
hogcare_feeding_plan_create($db, 1, $station, 1, $mk([
    'entryKind' => 'void', 'correctsEntryId' => $correction['entry']['id'],
    'correctionReason' => 'Demo-Plan beendet', 'idempotencyKey' => 'feeding-plan-0006',
]), $audit);
assertTrue(hogcare_feeding_plan_list($db, 1, $station, 1)['effectivePlan'] === null, 'void entfernt plan');
hogcare_feeding_plan_create($db, 1, $station, 1,
    $mk(array_merge($plan, ['idempotencyKey' => 'feeding-plan-0007'])), $audit);

// Abgeschlossener Fall: lesen ok, schreiben abgelehnt.
assertTrue(hogcare_feeding_plan_list($db, 1, $station, 2)['closed'] === true, 'abgeschlossen lesbar');
try {
    hogcare_feeding_plan_create($db, 1, $station, 2,
        $mk(array_merge($plan, ['idempotencyKey' => 'feeding-plan-0008'])), $audit);
    assertTrue(false, 'abgeschlossen schreiben verboten');
} catch (RuntimeException $e) { assertTrue($e->getMessage() === 'case_closed', 'abgeschlossen 409'); }

// Übersicht: Station alle aktiven, Päppler nur zugeordnet, Labor leer.
$overview = hogcare_feeding_plan_overview($db, 1, $station);
assertTrue(array_column($overview, 'caseId') === [1, 4], 'uebersicht station aktive faelle');
assertTrue($overview[0]['effectivePlan']['foodText'] === 'Demo-Futter', 'uebersicht plan');
assertTrue($overview[0]['latestWeight']['weightGrams'] === 420, 'uebersicht letztes gewicht korrigiert');
assertTrue($overview[1]['effectivePlan'] === null && $overview[1]['latestWeight'] === null, 'uebersicht leerwerte');
$carerOverview = hogcare_feeding_plan_overview($db, 1, $assigned);
assertTrue(array_column($carerOverview, 'caseId') === [1], 'uebersicht paeppler nur zugeordnet');
assertTrue(hogcare_feeding_plan_overview($db, 1, $lab) === [], 'uebersicht labor leer');
assertTrue(!str_contains(json_encode($overview), 'finder'), 'keine finder-daten');

// Validierung: Fremdfeld, fehlender Grund, Menge ohne Einheit.
[$errors] = hogcare_feeding_plan_validate(array_merge($plan, ['unbekannt' => 'x']));
assertTrue(isset($errors['unbekannt']), 'fremdfeld fehler');
[$errors] = hogcare_feeding_plan_validate(['entryKind' => 'void', 'correctsEntryId' => 1,
    'idempotencyKey' => 'feeding-plan-0009']);
assertTrue(isset($errors['correctionReason']), 'void grund pflicht');
[$errors] = hogcare_feeding_plan_validate(['planKind' => 'standard', 'foodText' => 'Demo',
    'amountValue' => '5', 'idempotencyKey' => 'feeding-plan-0010']);
assertTrue(isset($errors['amountValue']), 'menge ohne einheit fehler');

// Migration 025: append-only, idempotent, tenant-sichere FKs.
$migration = file_get_contents(__DIR__ . '/../database/migrations/025_feeding_plans.sql');
assertTrue(str_contains($migration, 'CREATE TABLE IF NOT EXISTS case_feeding_plans'), 'migration idempotent');
assertTrue(str_contains($migration, 'REFERENCES cases(tenant_id, id)'), 'migration case fk');
assertTrue(str_contains($migration, 'append-only'), 'migration append-only');

$runner = file_get_contents(__DIR__ . '/../database/migrate.php');
assertTrue(str_contains($runner, "'case_feeding_plans' => 'trg_case_feeding_plans'"), 'recovery map feeding plans');
assertTrue(str_contains($runner, 'CREATE TRIGGER trg_case_feeding_plans_no_update BEFORE UPDATE ON case_feeding_plans'), 'recovery remediation update trigger');
assertTrue(str_contains($runner, 'CREATE TRIGGER trg_case_feeding_plans_no_delete BEFORE DELETE ON case_feeding_plans'), 'recovery remediation delete trigger');

echo "feeding plan tests ok\n";
