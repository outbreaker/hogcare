<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/bootstrap.php';
require_once __DIR__ . '/../public/api/case-clinical-lib.php';

// Test-Stubs fuer das Fallzugriffs-Praedikat (echte Implementierung:
// case-assignments-lib.php). Mitgliedschaft 2 ist dem Fall zugeteilt.
function hogcare_case_find(PDO $db, int $tenantId, int $caseId, bool $lock = false): ?array {
    return ['id' => $caseId, 'status' => 'aktiv'];
}
function hogcare_case_access(PDO $db, int $tenantId, int $membershipId, array $roles, int $caseId): ?array {
    return [
        'case' => ['id' => $caseId, 'status' => 'aktiv'],
        'assignment' => ['membership_id' => 2, 'phase' => 'innen'],
        'isAssigned' => $membershipId === 2,
    ];
}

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
// #252: Behandlung wie klinischer Eintrag inkl. Behandlungsliste.
[$errors, $values] = hogcare_clinical_validate([
    'entryType' => 'treatment', 'occurredAt' => '2026-12-24T10:00',
    'listItemId' => 7, 'listKey' => 'treatment', 'freeText' => null,
    'idempotencyKey' => 'clinical-test-treatment-list',
], $now);
assertClinical($errors === [] && $values['listKey'] === 'treatment',
    'treatment listKey accepted');
$migration051 = (string)file_get_contents(__DIR__ . '/../database/migrations/051_treatment_list.sql');
assertClinical(str_contains($migration051, 'chk_clinical_list_key')
    && str_contains($migration051, "'treatment', 'erstversorgung'"),
    'migration 051 extends list check and seeds treatment defaults');
$migration052 = (string)file_get_contents(__DIR__ . '/../database/migrations/052_clinical_entry_treatment_key.sql');
assertClinical(str_contains($migration052, 'chk_clinical_entry_list_key')
    && str_contains($migration052, "''treatment''"),
    'migration 052 extends clinical entry list check to treatment');
$migration053 = (string)file_get_contents(__DIR__ . '/../database/migrations/053_treatment_folgebehandlung.sql');
assertClinical(str_contains($migration053, "'treatment', 'folgebehandlung', 'Folgebehandlung'"),
    'migration 053 seeds Folgebehandlung for existing tenants');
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
$runner = (string)file_get_contents(__DIR__ . '/../database/migrate.php');
assertClinical(str_contains($runner, "'case_clinical_entries' => 'trg_case_clinical'"), 'runner restores clinical triggers after failed migration');
assertClinical(str_contains($runner, 'case_feeding_plans and/or case_master_data_changes may be mutable')
    && str_contains($runner, 'CREATE TRIGGER trg_case_clinical_no_update BEFORE UPDATE ON case_clinical_entries')
    && str_contains($runner, 'CREATE TRIGGER trg_case_clinical_no_delete BEFORE DELETE ON case_clinical_entries'),
    'fail-closed remediation names clinical table and both triggers');
assertClinical(!str_contains($migration, 'Dosierung') && !str_contains($migration, 'Medikament'), 'seed has no medication content');

$endpoint = (string)file_get_contents(__DIR__ . '/../public/api/case-clinical.php');
$listsEndpoint = (string)file_get_contents(__DIR__ . '/../public/api/clinical-lists.php');
assertClinical(str_contains($endpoint, "'GET', 'POST'"), 'clinical endpoint supports GET and POST');
assertClinical(str_contains($listsEndpoint, 'hogcare_clinical_can_manage'), 'list endpoint checks management role');
assertClinical(!hogcare_clinical_can_manage(['labor']), 'labor cannot manage clinical lists');
assertClinical(!hogcare_clinical_can_manage(['stationspersonal']), 'personal cannot manage clinical lists');
assertClinical(hogcare_clinical_can_manage(['stationsleitung']), 'leitung can manage clinical lists');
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

// --- Copilot-Funde 2026-12-25: Fremdkorrektur, Audit, Replay-Autor ---
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, display_name TEXT NOT NULL)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, user_id INTEGER NOT NULL)');
$db->exec("INSERT INTO users VALUES (11,'Demo Station'),(12,'Demo Paeppler')");
$db->exec('INSERT INTO tenant_memberships VALUES (1,1,11),(2,1,12)');
$db->exec('ALTER TABLE tenant_memberships ADD COLUMN offboard_label TEXT');
$db->exec('ALTER TABLE tenant_memberships ADD COLUMN offboarded_at TEXT');
$db->exec('ALTER TABLE tenant_memberships ADD COLUMN is_active INTEGER NOT NULL DEFAULT 1');
$db->exec('ALTER TABLE users ADD COLUMN is_active INTEGER NOT NULL DEFAULT 1');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)');
$db->exec("INSERT INTO membership_roles VALUES (1,'stationspersonal'),(2,'innenpaeppler')");
$db->exec('CREATE TABLE case_clinical_entries (
 id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, case_id INTEGER NOT NULL,
 entry_type TEXT NOT NULL, entry_kind TEXT NOT NULL DEFAULT \'normal\',
 occurred_at TEXT NOT NULL, recorded_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
 author_membership_id INTEGER NOT NULL, phase_snapshot TEXT,
 list_item_id INTEGER, list_key TEXT, list_label_snapshot TEXT, free_text TEXT,
 corrects_entry_id INTEGER, correction_reason TEXT, idempotency_key TEXT NOT NULL,
 UNIQUE(tenant_id, idempotency_key), UNIQUE(tenant_id, corrects_entry_id))');
$db->exec('CREATE TABLE audit_events (id INTEGER PRIMARY KEY, tenant_id INTEGER, actor_user_id INTEGER, action TEXT, event_type TEXT, entity_type TEXT, entity_id TEXT, metadata TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$station = ['id' => 1, 'userId' => 11, 'roles' => ['stationspersonal']];
$carer = ['id' => 2, 'userId' => 12, 'roles' => ['innenpaeppler']];
$mk = static fn(array $over): array => array_merge([
    'entryType' => 'treatment', 'entryKind' => 'normal',
    'occurredAt' => '2026-12-24 10:00:00', 'listItemId' => null, 'listKey' => null,
    'freeText' => 'Demo-Behandlung', 'correctsEntryId' => null,
    'correctionReason' => null, 'idempotencyKey' => 'clinical-test-key-1',
], $over);
$stationEntry = hogcare_clinical_create($db, 1, $station, 5, $mk([]))['entry'];
assertClinical($stationEntry['authorMembershipId'] === 1, 'station entry created');
$db->exec("INSERT INTO tenant_memberships (id,tenant_id,user_id) VALUES (3,2,11)");
$db->exec("UPDATE tenant_memberships SET offboard_label = 'Ehemaliges Mitglied #1' WHERE id = 1");
$db->exec("INSERT INTO case_clinical_entries (tenant_id,case_id,entry_type,entry_kind,occurred_at,author_membership_id,idempotency_key)
    VALUES (2,5,'treatment','normal','2026-12-24 10:00:00',3,'clinical-cross-tenant')");
$otherId = (int)$db->lastInsertId();
$local = hogcare_clinical_find($db, 1, $stationEntry['id']);
$other = hogcare_clinical_find($db, 2, $otherId);
assertClinical($local['authorName'] === 'Ehemaliges Mitglied #1' && $local['authorMembershipId'] === 1
    && $other['authorName'] === 'Demo Station' && $other['authorMembershipId'] === 3,
    'clinical pseudonym is tenant-scoped and preserves author IDs');
$clinicalList = hogcare_clinical_list_entries($db, 1, $station, 5);
assertClinical($clinicalList[0]['authorName'] === 'Ehemaliges Mitglied #1', 'clinical list uses pseudonym');
$db->exec('UPDATE tenant_memberships SET offboard_label = NULL WHERE id = 1');
// Fremde Wiederverwendung desselben Keys = Konflikt, kein Replay-DTO.
$threw = false;
try { hogcare_clinical_create($db, 1, $carer, 5, $mk([])); }
catch (RuntimeException $e) { $threw = $e->getMessage() === 'clinical_idempotency_conflict'; }
assertClinical($threw, 'foreign replay is conflict, not replay');
// Eigenes Replay bleibt Replay.
$replay = hogcare_clinical_create($db, 1, $station, 5, $mk([]));
assertClinical($replay['replayed'] === true && $replay['entry']['id'] === $stationEntry['id'], 'own replay');
// Zugeteilter Paeppler darf fremden Eintrag nicht korrigieren/stornieren.
foreach (['correction', 'void'] as $kind) {
    $threw = false;
    try {
        hogcare_clinical_create($db, 1, $carer, 5, $mk([
            'entryKind' => $kind, 'correctsEntryId' => $stationEntry['id'],
            'correctionReason' => 'Fremd', 'idempotencyKey' => 'clinical-test-' . $kind,
            'freeText' => $kind === 'void' ? null : 'Fremd-Korrektur',
        ]));
    } catch (RuntimeException $e) { $threw = $e->getMessage() === 'clinical_forbidden'; }
    assertClinical($threw, "carer cannot $kind foreign entry");
}
// Eigener Eintrag: anlegen + selbst korrigieren geht.
$own = hogcare_clinical_create($db, 1, $carer, 5, $mk([
    'freeText' => 'Eigene Kontrolle', 'entryType' => 'control',
    'idempotencyKey' => 'clinical-test-own',
]))['entry'];
$ownFix = hogcare_clinical_create($db, 1, $carer, 5, $mk([
    'entryType' => 'control', 'entryKind' => 'correction',
    'correctsEntryId' => $own['id'], 'correctionReason' => 'Tippfehler',
    'freeText' => 'Eigene Kontrolle korrigiert', 'idempotencyKey' => 'clinical-test-own-fix',
]))['entry'];
assertClinical($ownFix['correctsEntryId'] === $own['id'], 'carer corrects own entry');
// Station darf fremden Eintrag stornieren, Storno selbst aber nicht.
$void = hogcare_clinical_create($db, 1, $station, 5, $mk([
    'entryType' => 'control', 'entryKind' => 'void', 'freeText' => null,
    'correctsEntryId' => $ownFix['id'], 'correctionReason' => 'Fehleintrag',
    'idempotencyKey' => 'clinical-test-void',
]))['entry'];
$threw = false;
try {
    hogcare_clinical_create($db, 1, $station, 5, $mk([
        'entryType' => 'control', 'entryKind' => 'void', 'freeText' => null,
        'correctsEntryId' => $void['id'], 'correctionReason' => 'Doppelt',
        'idempotencyKey' => 'clinical-test-void-void',
    ]));
} catch (RuntimeException $e) { $threw = $e->getMessage() === 'clinical_conflict'; }
assertClinical($threw, 'void of void rejected');
// Audit: je erfolgreichem Schreiben ein Event, ohne Freitext.
$auditRows = $db->query('SELECT action, actor_user_id, metadata FROM audit_events ORDER BY id')
    ->fetchAll(PDO::FETCH_ASSOC);
assertClinical(count($auditRows) === 4, 'audit event per clinical write');
assertClinical($auditRows[0]['action'] === 'case_clinical.normal'
    && (int)$auditRows[0]['actor_user_id'] === 11, 'audit actor/action');
assertClinical(!str_contains((string)$auditRows[0]['metadata'], 'Demo-Behandlung'), 'audit without free text');
// canCorrect in der Liste spiegelt die Backend-Regel.
$carerList = hogcare_clinical_list_entries($db, 1, $carer, 5);
$byId = [];
foreach ($carerList as $row) $byId[$row['id']] = $row;
assertClinical($byId[$stationEntry['id']]['canCorrect'] === false, 'carer cannot correct station entry (DTO)');
assertClinical($byId[$own['id']]['canCorrect'] === true, 'carer can correct own entry (DTO)');
$stationList = hogcare_clinical_list_entries($db, 1, $station, 5);
assertClinical(array_reduce($stationList, static fn($c, $r) => $c && $r['canCorrect'], true),
    'station can correct any entry (DTO)');

// #252 Copilot-Review: Behandlung mit Listenwert ueber den echten
// Create-Pfad speichern (nicht nur Validator/UI).
$db->exec("INSERT INTO clinical_list_items (tenant_id,list_key,code,label) VALUES (1,'treatment','erstversorgung','Erstversorgung')");
$treatmentItemId = (int)$db->lastInsertId();
$treatmentEntry = hogcare_clinical_create($db, 1, $station, 5, $mk([
    'listItemId' => $treatmentItemId, 'listKey' => 'treatment', 'freeText' => null,
    'idempotencyKey' => 'clinical-test-treatment-create',
]))['entry'];
assertClinical($treatmentEntry['listKey'] === 'treatment'
    && $treatmentEntry['listItemId'] === $treatmentItemId
    && $treatmentEntry['listLabel'] === 'Erstversorgung',
    'treatment list item saved via create path');

echo "clinical tests ok\n";
