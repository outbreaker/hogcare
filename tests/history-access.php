<?php
declare(strict_types=1);
// Integration Strang B (#95) mit dem echten A-Zugriffspraedikat
// hogcare_case_access() aus #97. Die Unit-Tests in tests/history.php
// nutzen ein Praedikat-Double; hier zaehlt die echte Zuweisungsgrenze.
require_once __DIR__ . '/../public/api/case-history-lib.php';
require_once __DIR__ . '/../public/api/case-assignments-lib.php';
function assertHistoryAccess(bool $c, string $m): void {
    if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); }
}
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "history access tests ok (sqlite skipped)\n";
    exit(0);
}
$db = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY)');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, display_name TEXT)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, UNIQUE(tenant_id, id))');
$db->exec("CREATE TABLE cases (id INTEGER PRIMARY KEY, tenant_id INTEGER, status TEXT NOT NULL DEFAULT 'aktiv', UNIQUE(tenant_id, id))");
$db->exec('CREATE TABLE case_assignments (
  id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, case_id INTEGER NOT NULL,
  membership_id INTEGER NOT NULL, phase TEXT NOT NULL, ended_at TEXT)');
$db->exec("CREATE TABLE case_history_entries (
  id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, case_id INTEGER NOT NULL,
  entry_type TEXT NOT NULL, entry_kind TEXT NOT NULL DEFAULT 'normal', occurred_at TEXT NOT NULL,
  recorded_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, author_membership_id INTEGER NOT NULL,
  phase_snapshot TEXT, weight_grams INTEGER, food_text TEXT, amount_value NUMERIC, amount_unit TEXT,
  excretion_status TEXT, note TEXT, corrects_entry_id INTEGER, correction_reason TEXT,
  idempotency_key TEXT NOT NULL,
  UNIQUE(tenant_id, id), UNIQUE(tenant_id, case_id, entry_type, id),
  UNIQUE(tenant_id, idempotency_key), UNIQUE(tenant_id, corrects_entry_id))");
$db->exec('INSERT INTO tenants VALUES (1)');
$db->exec("INSERT INTO users VALUES (1,'Demo Station'),(2,'Demo Innen'),(3,'Demo Aussen'),(4,'Demo Labor'),(5,'Demo Tierarzt')");
$db->exec('INSERT INTO tenant_memberships VALUES (1,1,1),(2,1,2),(3,1,3),(4,1,4),(5,1,5)');
$db->exec('ALTER TABLE tenant_memberships ADD COLUMN offboard_label TEXT');
$db->exec('ALTER TABLE tenant_memberships ADD COLUMN offboarded_at TEXT');
$db->exec('ALTER TABLE tenant_memberships ADD COLUMN is_active INTEGER NOT NULL DEFAULT 1');
$db->exec('ALTER TABLE users ADD COLUMN is_active INTEGER NOT NULL DEFAULT 1');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)');
$db->exec("INSERT INTO membership_roles VALUES (1,'stationspersonal'),(2,'innenpaeppler'),(3,'aussenpaeppler'),(4,'labor'),(5,'tierarzt')");
$db->exec("INSERT INTO cases VALUES (1,1,'aktiv'),(2,1,'abgeschlossen')");
$db->exec("INSERT INTO case_assignments VALUES (1,1,1,2,'innen',NULL)");

$now = new DateTimeImmutable('2026-12-24 16:00:00', new DateTimeZone('Europe/Berlin'));
$mk = static function (array $data) use ($now): array {
    [$errors, $values] = hogcare_history_validate($data, $now);
    assertHistoryAccess($errors === [], 'fixture valid: ' . json_encode($errors));
    return $values;
};
$audit = static fn(...$args): int => 1;
$station = ['id' => 1, 'userId' => 1, 'roles' => ['stationspersonal']];
$assigned = ['id' => 2, 'userId' => 2, 'roles' => ['innenpaeppler']];
$unassigned = ['id' => 3, 'userId' => 3, 'roles' => ['aussenpaeppler']];
$lab = ['id' => 4, 'userId' => 4, 'roles' => ['labor']];
$vet = ['id' => 5, 'userId' => 5, 'roles' => ['tierarzt']];

// Zugewiesene Paeppler-Person schreibt, Phase kommt aus der Zuweisung.
$entry = hogcare_history_create($db, 1, $assigned, 1, $mk([
    'entryType' => 'weight', 'occurredAt' => '2026-12-24T09:00',
    'weightGrams' => 450, 'idempotencyKey' => 'hist-access-0001',
]), null, $audit);
assertHistoryAccess($entry['entry']['phase'] === 'innen', 'assigned carer phase snapshot');

// Nicht zugewiesene Paeppler-Person und Labor: 404 ohne Existenzinfo.
foreach ([$unassigned, $lab] as $member) {
    try {
        hogcare_history_list($db, 1, $member, 1);
        assertHistoryAccess(false, 'foreign/lab list must deny');
    } catch (DomainException $e) {
        assertHistoryAccess($e->getMessage() === 'case_not_found', 'foreign/lab 404');
    }
}

// Station darf fremde Eintraege korrigieren (canCorrectAny).
$correction = hogcare_history_create($db, 1, $station, 1, $mk([
    'entryType' => 'weight', 'entryKind' => 'correction',
    'occurredAt' => '2026-12-24T09:00', 'weightGrams' => 455,
    'correctsEntryId' => $entry['entry']['id'],
    'correctionReason' => 'Demo-Korrektur', 'idempotencyKey' => 'hist-access-0002',
]), null, $audit);
assertHistoryAccess($correction['entry']['phase'] === 'innen', 'station correction keeps assignment phase');

// Tierarzt sieht den Fall (cases.view_all), dokumentiert Beobachtung.
$vetEntry = hogcare_history_create($db, 1, $vet, 1, $mk([
    'entryType' => 'observation', 'occurredAt' => '2026-12-24T10:00',
    'note' => 'Demo-Beobachtung', 'idempotencyKey' => 'hist-access-0003',
]), null, $audit);
assertHistoryAccess($vetEntry['entry']['phase'] === 'innen', 'vet observation with assignment phase');

// Abgeschlossener Fall: lesen ja, schreiben nein (auch Station).
assertHistoryAccess(hogcare_history_list($db, 1, $station, 2) === [], 'closed case readable');
try {
    hogcare_history_create($db, 1, $station, 2, $mk([
        'entryType' => 'weight', 'occurredAt' => '2026-12-24T11:00',
        'weightGrams' => 460, 'idempotencyKey' => 'hist-access-0004',
    ]), null, $audit);
    assertHistoryAccess(false, 'closed case write must deny');
} catch (RuntimeException $e) {
    assertHistoryAccess($e->getMessage() === 'history_forbidden', 'closed case write forbidden');
}
echo "history access tests ok\n";
