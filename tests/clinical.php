<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/case-clinical-lib.php';

function assertClinical(bool $condition, string $message): void {
    if (!$condition) { fwrite(STDERR, "FAIL: $message\n"); exit(1); }
}

$now = new DateTimeImmutable('2026-12-24 16:00:00', new DateTimeZone('Europe/Berlin'));
[$errors, $values] = hogcare_clinical_validate([
    'entryType' => 'diagnosis', 'occurredAt' => '2026-12-24T10:00',
    'freeText' => 'Demo-Befund', 'idempotencyKey' => 'clinical-key-0001',
], $now);
assertClinical($errors === [] && $values['freeText'] === 'Demo-Befund', 'valid diagnosis');
[$errors] = hogcare_clinical_validate([
    'entryType' => 'treatment', 'occurredAt' => '2026-12-24T10:00',
    'idempotencyKey' => 'clinical-key-0002',
], $now);
assertClinical(isset($errors['freeText']), 'treatment needs selection or free text');
[$errors] = hogcare_clinical_validate([
    'entryType' => 'control', 'occurredAt' => '2026-12-24T10:00',
    'freeText' => 'Demo-Kontrolle', 'entryKind' => 'correction',
    'correctionReason' => 'Falsche Zuordnung', 'idempotencyKey' => 'clinical-key-0003',
], $now);
assertClinical(isset($errors['correctsEntryId']), 'correction needs target');
[$errors] = hogcare_clinical_validate([
    'entryType' => 'treatment', 'occurredAt' => '2026-12-24T10:00',
    'listKey' => 'diagnosis', 'freeText' => 'Demo-Behandlung',
    'idempotencyKey' => 'clinical-key-0004',
], $now);
assertClinical(isset($errors['listKey']), 'cross-type listKey rejected');
[$errors] = hogcare_clinical_validate([
    'entryType' => 'finding', 'entryKind' => 'void', 'correctsEntryId' => 7,
    'correctionReason' => 'Fehleintrag', 'freeText' => 'darf nicht sein',
    'idempotencyKey' => 'clinical-key-0005',
], $now);
assertClinical(isset($errors['entryKind']), 'void with free text rejected');

$migration = (string)file_get_contents(__DIR__ . '/../database/migrations/019_diagnosis_and_treatment_lists.sql');
assertClinical(str_contains($migration, 'CREATE TABLE IF NOT EXISTS clinical_list_items'), 'list table exists');
assertClinical(str_contains($migration, 'CREATE TABLE IF NOT EXISTS case_clinical_entries'), 'clinical table exists');
assertClinical(str_contains($migration, 'trg_case_clinical_no_update') && str_contains($migration, 'trg_case_clinical_no_delete'), 'append-only triggers exist');
assertClinical(!str_contains($migration, 'Dosierung') && !str_contains($migration, 'Medikament'), 'seed has no medication content');

$endpoint = (string)file_get_contents(__DIR__ . '/../public/api/case-clinical.php');
$listsEndpoint = (string)file_get_contents(__DIR__ . '/../public/api/clinical-lists.php');
assertClinical(str_contains($endpoint, "'GET', 'POST'"), 'clinical endpoint supports GET and POST');
assertClinical(str_contains($listsEndpoint, 'hogcare_clinical_can_manage'), 'list endpoint checks management role');
assertClinical(!str_contains($endpoint, "'PATCH'") && !str_contains($endpoint, "'DELETE'"), 'clinical endpoint is append-only');
assertClinical(str_contains($migration, 'list_label_snapshot'), 'label snapshot column exists');
assertClinical(str_contains($endpoint, "'replayed'") && str_contains($endpoint, '? 200 : 201'), 'replay returns 200 with flag');
assertClinical(strpos($endpoint, 'catch (PDOException') < strpos($endpoint, 'catch (RuntimeException'), 'PDOException caught before RuntimeException');
assertClinical(str_contains($listsEndpoint, '!$canManage'), 'inactive items only for managers');

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "clinical tests ok (sqlite skipped)\n";
    exit(0);
}
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY)');
$db->exec('CREATE TABLE clinical_list_items (
 id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, list_key TEXT NOT NULL,
 code TEXT NOT NULL, label TEXT NOT NULL, sort_order INTEGER NOT NULL DEFAULT 0,
 is_active INTEGER NOT NULL DEFAULT 1, UNIQUE(tenant_id,list_key,code))');
$db->exec('INSERT INTO tenants VALUES (1),(2)');
$db->exec("INSERT INTO clinical_list_items (tenant_id,list_key,code,label) VALUES (1,'diagnosis','unklar','Unklar')");
$first = hogcare_clinical_list_upsert($db, 1, ['key'=>'diagnosis','code'=>'auffaellig','label'=>'Auffällig','sortOrder'=>20,'isActive'=>true]);
assertClinical($first['label'] === 'Auffällig', 'list item upsert');
$updated = hogcare_clinical_list_upsert($db, 1, ['key'=>'diagnosis','code'=>'auffaellig','label'=>'Auffällig korrigiert','sortOrder'=>21,'isActive'=>false]);
assertClinical(!$updated['isActive'] && $updated['label'] === 'Auffällig korrigiert', 'list item deactivation');
$items = hogcare_clinical_list($db, 1, 'diagnosis', false);
assertClinical(count($items) === 2, 'tenant list includes active and inactive');
$foreign = hogcare_clinical_list($db, 2, 'diagnosis', false);
assertClinical($foreign === [], 'cross tenant list isolation');
// Neuer Verein nach Migration 019: Defaults idempotent nachseeden.
hogcare_clinical_seed_defaults($db, 2);
hogcare_clinical_seed_defaults($db, 2);
$seeded = hogcare_clinical_list($db, 2, null, true);
assertClinical(count($seeded) === count(HOGCARE_CLINICAL_DEFAULTS), 'new tenant receives defaults exactly once');
assertClinical(hogcare_clinical_list($db, 1, 'diagnosis', true) !== [], 'existing tenant untouched by seed');
echo "clinical tests ok\n";
