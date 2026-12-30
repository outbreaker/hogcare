<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/case-history-lib.php';
function assertTrue(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }
$now = new DateTimeImmutable('2026-12-24 16:00:00', new DateTimeZone('Europe/Berlin'));

// Validierung je Typ, Fremdfelder, Dezimalkomma, Zukunft.
[$errors, $values] = hogcare_history_validate([
    'entryType' => 'weight', 'occurredAt' => '2026-12-24T10:00',
    'weightGrams' => '450', 'idempotencyKey' => 'hist-key-0001',
], $now);
assertTrue($errors === [] && $values['weightGrams'] === 450, 'valid weight');
[$errors] = hogcare_history_validate([
    'entryType' => 'weight', 'occurredAt' => '2026-12-24T10:00',
    'weightGrams' => 450, 'foodText' => 'X', 'idempotencyKey' => 'hist-key-0002',
], $now);
assertTrue(isset($errors['foodText']), 'foreign field rejected');
[$errors, $values] = hogcare_history_validate([
    'entryType' => 'feeding', 'occurredAt' => '2026-12-24T10:00',
    'foodText' => 'Demo-Futter', 'amountValue' => '12,5', 'amountUnit' => 'g',
    'idempotencyKey' => 'hist-key-0003',
], $now);
assertTrue($errors === [] && $values['amountValue'] === '12.500', 'decimal comma');
[$errors, $values] = hogcare_history_validate([
    'entryType' => 'feeding', 'occurredAt' => '2026-12-24T10:00',
    'foodText' => 'Demo-Futter', 'amountValue' => '1000,5', 'amountUnit' => 'ml',
    'idempotencyKey' => 'hist-key-0003b',
], $now);
assertTrue($errors === [] && $values['amountValue'] === '1000.500', 'amount >= 1000 no thousands separator');
[$errors] = hogcare_history_validate([
    'entryType' => 'feeding', 'occurredAt' => '2026-12-24T10:00',
    'foodText' => 'Demo-Futter', 'amountValue' => '12,5',
    'idempotencyKey' => 'hist-key-0004',
], $now);
assertTrue(isset($errors['amountValue']), 'amount without unit rejected');
foreach ([
    ['entryType' => 'observation', 'occurredAt' => '2026-12-24T10:00'],
    ['entryType' => 'urine', 'occurredAt' => '2026-12-24T10:00'],
    ['entryType' => 'feces', 'occurredAt' => '2026-12-25T10:00', 'excretionStatus' => 'normal'],
    ['entryType' => 'weight', 'occurredAt' => '2026-12-24T10:00', 'weightGrams' => 0],
    ['entryType' => 'weight', 'occurredAt' => '2026-12-24T10:00', 'weightGrams' => 450,
     'entryKind' => 'correction', 'correctsEntryId' => 1],
    ['entryType' => 'weight', 'entryKind' => 'void', 'correctsEntryId' => 1,
     'correctionReason' => 'Demo', 'weightGrams' => 450],
] as $i => $bad) {
    [$errors] = hogcare_history_validate(
        $bad + ['idempotencyKey' => 'hist-key-bad' . $i], $now);
    assertTrue($errors !== [], "invalid payload $i rejected");
}

// Migration 015: append-only, Composite-FKs, Ketten-Unique, additiv.
$m015 = (string)file_get_contents(__DIR__ . '/../database/migrations/015_case_history.sql');
assertTrue(str_contains($m015, 'CREATE TABLE IF NOT EXISTS case_history_entries'), '015 idempotent');
assertTrue(str_contains($m015, 'UNIQUE KEY uq_history_tenant_corrects (tenant_id, corrects_entry_id)'), '015 no branching');
assertTrue(str_contains($m015, 'FOREIGN KEY (tenant_id, case_id, entry_type, corrects_entry_id)'), '015 same tenant/case/type target');
assertTrue(str_contains($m015, 'trg_case_history_no_update') && str_contains($m015, 'trg_case_history_no_delete'), '015 append-only triggers');
$runner = (string)file_get_contents(__DIR__ . '/../database/migrate.php');
assertTrue(str_contains($runner, "'case_history_entries' => 'trg_case_history'") && str_contains($runner, 'CRITICAL: append-only triggers could not be restored'), 'runner restores case-history triggers fail-closed after failed migration');
assertTrue(!str_contains($m015, 'REFERENCES case_finder_details'), '015 no finder path');
assertTrue(!str_contains((string)file_get_contents(__DIR__ . '/../public/api/case-history-lib.php'), 'FROM case_finder_details'), 'lib never reads finder details');
$endpoint = (string)file_get_contents(__DIR__ . '/../public/api/case-history.php');
assertTrue(str_contains($endpoint, "'GET', 'POST'") && !str_contains($endpoint, "'PATCH'"), 'endpoint no PATCH/DELETE');
assertTrue(strpos($endpoint, 'catch (PDOException') < strpos($endpoint, 'catch (RuntimeException'), 'PDO before Runtime');

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { echo "history tests ok (sqlite skipped)\n"; exit(0); }
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys = ON');
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY)');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, display_name TEXT)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, UNIQUE(tenant_id, id))');
$db->exec('CREATE TABLE cases (id INTEGER PRIMARY KEY, tenant_id INTEGER, UNIQUE(tenant_id, id))');
$db->exec("CREATE TABLE case_history_entries (
  id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, case_id INTEGER NOT NULL,
  entry_type TEXT NOT NULL, entry_kind TEXT NOT NULL DEFAULT 'normal', occurred_at TEXT NOT NULL,
  recorded_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, author_membership_id INTEGER NOT NULL,
  phase_snapshot TEXT, weight_grams INTEGER, food_text TEXT, amount_value NUMERIC, amount_unit TEXT,
  excretion_status TEXT, note TEXT, corrects_entry_id INTEGER, correction_reason TEXT,
  idempotency_key TEXT NOT NULL,
  UNIQUE(tenant_id, id), UNIQUE(tenant_id, case_id, entry_type, id),
  UNIQUE(tenant_id, idempotency_key), UNIQUE(tenant_id, corrects_entry_id),
  FOREIGN KEY (tenant_id, case_id) REFERENCES cases(tenant_id, id),
  FOREIGN KEY (tenant_id, author_membership_id) REFERENCES tenant_memberships(tenant_id, id),
  FOREIGN KEY (tenant_id, case_id, entry_type, corrects_entry_id)
    REFERENCES case_history_entries(tenant_id, case_id, entry_type, id))");
$db->exec('INSERT INTO tenants VALUES (1),(2)');
$db->exec("INSERT INTO users VALUES (1,'Demo Station'),(2,'Demo Paeppler'),(3,'Demo Labor')");
$db->exec('INSERT INTO tenant_memberships VALUES (1,1,1),(2,1,2),(3,1,3)');
$db->exec('ALTER TABLE tenant_memberships ADD COLUMN offboard_label TEXT');
$db->exec('ALTER TABLE tenant_memberships ADD COLUMN offboarded_at TEXT');
$db->exec('ALTER TABLE tenant_memberships ADD COLUMN is_active INTEGER NOT NULL DEFAULT 1');
$db->exec('ALTER TABLE users ADD COLUMN is_active INTEGER NOT NULL DEFAULT 1');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)');
$db->exec("INSERT INTO membership_roles VALUES (1,'stationspersonal'),(2,'innenpaeppler'),(3,'labor')");
$db->exec('INSERT INTO cases VALUES (1,1),(2,2)');

$station = ['id' => 1, 'userId' => 1, 'roles' => ['stationspersonal']];
$carer = ['id' => 2, 'userId' => 2, 'roles' => ['innenpaeppler']];
$lab = ['id' => 3, 'userId' => 3, 'roles' => ['labor']];
$vet = ['id' => 1, 'userId' => 1, 'roles' => ['tierarzt']];
// A-Praedikat-Double: Station alles, Paeppler eigene Korrektur, sonst null.
$predicate = static function (PDO $db, int $tenant, array $member, int $case, string $action): ?array {
    if ($tenant !== 1 || $case !== 1) { return null; }
    if (in_array('stationspersonal', $member['roles'], true)) {
        return ['phase' => 'station', 'canRead' => true, 'canWrite' => true,
                'canCorrectOwn' => true, 'canCorrectAny' => true];
    }
    return ['phase' => 'innen', 'canRead' => true, 'canWrite' => true,
            'canCorrectOwn' => true, 'canCorrectAny' => false];
};
$auditCalls = [];
$audit = static function (...$args) use (&$auditCalls): int {
    $auditCalls[] = $args;
    return count($auditCalls);
};
$mk = static function (array $data) use ($now): array {
    [$errors, $values] = hogcare_history_validate($data, $now);
    assertTrue($errors === [], 'fixture valid: ' . json_encode($errors));
    return $values;
};

// Ohne Praedikat fail-closed, Labor auch mit Praedikat nie.
try {
    hogcare_history_create($db, 1, $station, 1, $mk([
        'entryType' => 'weight', 'occurredAt' => '2026-12-24T09:00',
        'weightGrams' => 440, 'idempotencyKey' => 'hist-key-1000']), null, $audit);
    assertTrue(false, 'no predicate must deny');
} catch (DomainException $e) { assertTrue($e->getMessage() === 'case_not_found', 'fail-closed 404'); }
try {
    hogcare_history_list($db, 1, $lab, 1, [], $predicate);
    assertTrue(false, 'lab must deny');
} catch (DomainException $e) { assertTrue(true, 'lab denied'); }

$first = hogcare_history_create($db, 1, $carer, 1, $mk([
    'entryType' => 'weight', 'occurredAt' => '2026-12-24T09:00',
    'weightGrams' => 440, 'idempotencyKey' => 'hist-key-1001']), $predicate, $audit);
assertTrue(!$first['replayed'] && $first['entry']['phase'] === 'innen'
    && $first['entry']['isEffective'], 'first weight with phase snapshot');
$db->exec("INSERT INTO tenant_memberships (id,tenant_id,user_id) VALUES (4,2,2)");
$db->exec("UPDATE tenant_memberships SET offboard_label = 'Ehemaliges Mitglied #2' WHERE id = 2");
$db->exec("INSERT INTO case_history_entries
    (tenant_id,case_id,entry_type,entry_kind,occurred_at,author_membership_id,weight_grams,idempotency_key)
    VALUES (2,2,'weight','normal','2026-12-24 09:00:00',4,440,'hist-cross-tenant')");
$tenantOne = hogcare_history_fetch($db, 1, $first['entry']['id']);
$tenantTwo = hogcare_history_fetch($db, 2, (int)$db->lastInsertId());
assertTrue($tenantOne['authorMembershipId'] === 2 && $tenantOne['authorDisplayName'] === 'Ehemaliges Mitglied #2'
    && $tenantTwo['authorMembershipId'] === 4 && $tenantTwo['authorDisplayName'] === 'Demo Paeppler',
    'history pseudonym is tenant-scoped and preserves author IDs');
$listed = hogcare_history_list($db, 1, $station, 1, [], $predicate);
assertTrue($listed[0]['authorDisplayName'] === 'Ehemaliges Mitglied #2', 'history list uses pseudonym');
$db->exec('UPDATE tenant_memberships SET offboard_label = NULL WHERE id = 2');
$replay = hogcare_history_create($db, 1, $carer, 1, $mk([
    'entryType' => 'weight', 'occurredAt' => '2026-12-24T09:00',
    'weightGrams' => 440, 'idempotencyKey' => 'hist-key-1001']), $predicate, $audit);
assertTrue($replay['replayed'] && $replay['entry']['id'] === $first['entry']['id'], 'idempotent replay');
try {
    hogcare_history_create($db, 1, $carer, 1, $mk([
        'entryType' => 'weight', 'occurredAt' => '2026-12-24T09:00',
        'weightGrams' => 441, 'idempotencyKey' => 'hist-key-1001']), $predicate, $audit);
    assertTrue(false, 'changed payload same key must conflict');
} catch (RuntimeException $e) { assertTrue($e->getMessage() === 'idempotency_conflict', 'idempotency conflict'); }

// Fremde Korrektur: Paeppler darf Stations-Eintrag nicht korrigieren.
$stationEntry = hogcare_history_create($db, 1, $station, 1, $mk([
    'entryType' => 'observation', 'occurredAt' => '2026-12-24T09:30',
    'note' => 'Demo-Beobachtung', 'idempotencyKey' => 'hist-key-1002']), $predicate, $audit);
try {
    hogcare_history_create($db, 1, $carer, 1, $mk([
        'entryType' => 'observation', 'entryKind' => 'correction',
        'occurredAt' => '2026-12-24T09:30', 'note' => 'Demo korrigiert',
        'correctsEntryId' => $stationEntry['entry']['id'],
        'correctionReason' => 'Demo-Grund', 'idempotencyKey' => 'hist-key-1003']), $predicate, $audit);
    assertTrue(false, 'foreign correction must deny');
} catch (RuntimeException $e) { assertTrue($e->getMessage() === 'history_forbidden', 'correct-own boundary'); }

// Kette: Korrektur -> Void der Korrektur -> Korrektur des Void.
$correction = hogcare_history_create($db, 1, $carer, 1, $mk([
    'entryType' => 'weight', 'entryKind' => 'correction',
    'occurredAt' => '2026-12-24T09:00', 'weightGrams' => 450,
    'correctsEntryId' => $first['entry']['id'],
    'correctionReason' => 'Waage falsch abgelesen', 'idempotencyKey' => 'hist-key-1004']), $predicate, $audit);
try {
    hogcare_history_create($db, 1, $station, 1, $mk([
        'entryType' => 'weight', 'entryKind' => 'correction',
        'occurredAt' => '2026-12-24T09:00', 'weightGrams' => 451,
        'correctsEntryId' => $first['entry']['id'],
        'correctionReason' => 'Demo', 'idempotencyKey' => 'hist-key-1005']), $predicate, $audit);
    assertTrue(false, 'non-head correction must conflict');
} catch (RuntimeException $e) { assertTrue($e->getMessage() === 'history_conflict', 'head-only correction'); }
$void = hogcare_history_create($db, 1, $station, 1, $mk([
    'entryType' => 'weight', 'entryKind' => 'void',
    'correctsEntryId' => $correction['entry']['id'],
    'correctionReason' => 'Korrektur war falsch', 'idempotencyKey' => 'hist-key-1006']), $predicate, $audit);
assertTrue($void['entry']['occurredAt'] === '2026-12-24T09:00:00'
    && !$void['entry']['isEffective'], 'void inherits occurred_at, not effective');
$effective = hogcare_history_list($db, 1, $station, 1,
    ['type' => 'weight', 'effectiveOnly' => true, 'sort' => 'asc'], $predicate);
assertTrue($effective === [], 'voided chain has no effective weight');
$revived = hogcare_history_create($db, 1, $station, 1, $mk([
    'entryType' => 'weight', 'entryKind' => 'correction',
    'occurredAt' => '2026-12-24T09:00', 'weightGrams' => 455,
    'correctsEntryId' => $void['entry']['id'],
    'correctionReason' => 'Wert bestaetigt', 'idempotencyKey' => 'hist-key-1007']), $predicate, $audit);
$effective = hogcare_history_list($db, 1, $station, 1,
    ['type' => 'weight', 'effectiveOnly' => true, 'sort' => 'asc'], $predicate);
assertTrue(count($effective) === 1 && $effective[0]['weightGrams'] === 455, 'effective head for curve');
// Original unveraendert, Markierung abgeleitet.
$all = hogcare_history_list($db, 1, $station, 1, ['sort' => 'asc', 'limit' => 100], $predicate);
$original = array_values(array_filter($all, static fn($e) => $e['id'] === $first['entry']['id']))[0];
assertTrue($original['weightGrams'] === 440 && $original['supersededById'] === $correction['entry']['id']
    && !$original['isEffective'], 'original unchanged and marked');
// #215: Ersetzungsdetails auch in der Liste (nicht nur Einzelabruf),
// damit Badge/Autor/Grund stimmen, wenn der Nachfolger ausserhalb
// von Zeitraum/Seite liegt.
assertTrue($original['supersededByKind'] === 'correction'
    && $original['supersededByAuthor'] !== null
    && $original['supersededByRecordedAt'] !== null
    && $original['supersededByReason'] === 'Waage falsch abgelesen',
    'liste liefert ersetzungsdetails');
// Tupel-Cursor bei gleicher occurred_at verliert keine Zeile.
$page1 = hogcare_history_list($db, 1, $station, 1, ['limit' => 2], $predicate);
$page2 = hogcare_history_list($db, 1, $station, 1, [
    'limit' => 100, 'cursorOccurredAt' => str_replace('T', ' ', $page1[1]['occurredAt']),
    'cursorId' => $page1[1]['id']], $predicate);
assertTrue(count($page1) + count($page2) === count($all), 'cursor pagination complete');
// #215: Standard neueste oben (Ereigniszeit desc, gleiche Zeit
// spaeter erfasst zuerst), auch mit Eintragsart-Filter.
$desc = hogcare_history_list($db, 1, $station, 1, ['limit' => 100], $predicate);
for ($i = 1; $i < count($desc); $i++) {
    $a = $desc[$i - 1]; $b = $desc[$i];
    assertTrue($a['occurredAt'] > $b['occurredAt']
        || ($a['occurredAt'] === $b['occurredAt'] && $a['id'] > $b['id']),
        'verlauf neueste oben inkl. gleicher zeit');
}
$weightIds = array_column(array_filter($desc,
    static fn($e) => $e['entryType'] === 'weight'), 'id');
assertTrue($weightIds[0] === $revived['entry']['id'],
    'korrektur/wiederherstellung bei gleicher zeit oben');
$descWeight = hogcare_history_list($db, 1, $station, 1,
    ['type' => 'weight', 'limit' => 100], $predicate);
assertTrue(array_column($descWeight, 'id')
    === array_values(array_column(array_filter($desc,
        static fn($e) => $e['entryType'] === 'weight'), 'id')),
    'filter aendert reihenfolge nicht');
// Tierarzt allein: nur Beobachtung.
$db->exec("DELETE FROM membership_roles WHERE membership_id = 1");
$db->exec("INSERT INTO membership_roles VALUES (1,'tierarzt')");
try {
    hogcare_history_create($db, 1, $vet, 1, $mk([
        'entryType' => 'weight', 'occurredAt' => '2026-12-24T10:00',
        'weightGrams' => 460, 'idempotencyKey' => 'hist-key-1008']), $predicate, $audit);
    assertTrue(false, 'vet-only weight must deny');
} catch (RuntimeException $e) { assertTrue($e->getMessage() === 'history_forbidden', 'vet observation only'); }
// Tierarzt+Labor: Labor darf die Beobachtungs-Sperre nicht aushebeln.
$db->exec("INSERT INTO membership_roles VALUES (1,'labor')");
try {
    hogcare_history_create($db, 1, ['id' => 1, 'userId' => 1, 'roles' => ['tierarzt', 'labor']], 1, $mk([
        'entryType' => 'weight', 'occurredAt' => '2026-12-24T10:00',
        'weightGrams' => 460, 'idempotencyKey' => 'hist-key-1009']), $predicate, $audit);
    assertTrue(false, 'vet+lab weight must deny');
} catch (RuntimeException $e) { assertTrue($e->getMessage() === 'history_forbidden', 'vet+lab observation only'); }
// Audit ohne Freitext.
$before = (int)$db->query('SELECT COUNT(*) FROM case_history_entries')->fetchColumn();
$db->exec('UPDATE tenant_memberships SET is_active = 0 WHERE id = 2');
try {
    hogcare_history_create($db, 1, $carer, 1, $mk([
        'entryType' => 'weight', 'occurredAt' => '2026-12-24T09:00',
        'weightGrams' => 440, 'idempotencyKey' => 'hist-key-1001']), $predicate, $audit);
    assertTrue(false, 'offboarded actor cannot replay with stale membership');
} catch (RuntimeException $e) { assertTrue($e->getMessage() === 'history_forbidden', 'offboarded replay denied'); }
assertTrue((int)$db->query('SELECT COUNT(*) FROM case_history_entries')->fetchColumn() === $before, 'offboarded history no write');
assertTrue($auditCalls !== [] && !str_contains(json_encode($auditCalls), 'Demo-Beobachtung'), 'audit no free text');
echo "history tests ok\n";
