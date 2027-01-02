<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/case-assignments-lib.php';
require_once __DIR__ . '/../public/api/case-contacts-lib.php';
function assertTrue(bool $condition, string $message): void {
    if (!$condition) { fwrite(STDERR, "FAIL: $message\n"); exit(1); }
}

[$errors, $empty] = hogcare_case_contact_validate([]);
assertTrue($errors === [] && hogcare_case_contact_is_empty($empty), 'empty optional contact');
[$errors, $partial] = hogcare_case_contact_validate([
    'name' => ' Demo Kontakt ', 'city' => ' Demo-Ort ', 'email' => 'ungueltig',
]);
assertTrue(isset($errors['contact.email']) && $partial['name'] === 'Demo Kontakt'
    && $partial['city'] === 'Demo-Ort' && $partial['email'] === null, 'email error preserves other fields');
[$errors, $partial] = hogcare_case_contact_validate([
    'street' => 'Demoweg 2', 'postalCode' => '12345', 'email' => 'kontakt@example.invalid',
]);
assertTrue($errors === [] && $partial['name'] === null && $partial['email'] === 'kontakt@example.invalid',
    'partial contact fields optional');
assertTrue(hogcare_case_contact_fingerprint($partial) === hogcare_case_contact_fingerprint($partial)
    && hogcare_case_contact_fingerprint($empty) === null, 'stable nonempty-only intake fingerprint');
$dto = hogcare_cases_dto([
    'id' => 1, 'case_number' => '2026-DEMO-0001', 'intake_at' => '2026-12-24 10:00:00',
    'station_id' => 1, 'intake_payload_hash' => str_repeat('a', 64),
], null);
assertTrue(!array_key_exists('intake_payload_hash', $dto), 'contact fingerprint is not in case DTO');

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "case contact tests ok (sqlite skipped)\n";
    exit(0);
}
$db = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec('PRAGMA foreign_keys = ON');
$db->exec('CREATE TABLE cases (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, case_number TEXT,
    contact_payload_state INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT \'aktiv\',
    UNIQUE (tenant_id, id))');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, is_active INTEGER NOT NULL)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
    is_active INTEGER NOT NULL, offboarded_at TEXT, offboard_label TEXT)');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)');
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY)');
$db->exec('INSERT INTO tenants VALUES (1),(2)');
$db->exec('CREATE TABLE case_assignments (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL,
    case_id INTEGER NOT NULL, membership_id INTEGER NOT NULL, ended_at TEXT)');
$db->exec('CREATE TABLE case_contact_details (
    tenant_id INTEGER NOT NULL, case_id INTEGER PRIMARY KEY, name TEXT, street TEXT, postal_code TEXT,
    city TEXT, phone TEXT, mobile TEXT, email TEXT, relationship TEXT, note TEXT, intake_payload_hash TEXT,
    FOREIGN KEY (tenant_id, case_id) REFERENCES cases(tenant_id, id) ON DELETE CASCADE)');
$db->exec('CREATE TABLE audit_events (id INTEGER PRIMARY KEY, tenant_id INTEGER, actor_user_id INTEGER,
    action TEXT, event_type TEXT, entity_type TEXT, entity_id TEXT, metadata TEXT)');
$db->exec("INSERT INTO cases VALUES
    (1,1,'2026-DEMO-0001',0,'aktiv'),(2,1,'2026-DEMO-0002',0,'aktiv'),
    (3,2,'2026-ANDERER-0001',0,'aktiv')");
$db->exec('INSERT INTO users VALUES (20,1),(30,1),(40,1),(50,1),(60,1),(70,1),(80,1)');
$db->exec("INSERT INTO tenant_memberships VALUES
    (2,1,20,1,NULL,NULL),(3,1,30,1,NULL,NULL),(4,1,40,1,NULL,NULL),(5,1,50,1,NULL,NULL),
    (6,1,60,1,NULL,NULL),(7,1,70,1,NULL,NULL),(8,1,80,1,NULL,NULL)");
$db->exec("INSERT INTO membership_roles VALUES
    (2,'stationspersonal'),(3,'innenpaeppler'),(4,'innenpaeppler'),(5,'labor'),
    (6,'aussenpaeppler'),(7,'tierarzt'),(8,'stationsleitung')");
$db->exec('INSERT INTO case_assignments VALUES (1,1,1,3,NULL)');
$audit = static function (
    PDO $db, int $tenantId, ?int $actorUserId, string $action, string $entityType,
    int|string|null $entityId, array $metadata
): void {
    $db->prepare('INSERT INTO audit_events (tenant_id, actor_user_id, action, event_type, entity_type, entity_id, metadata)
        VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([
        $tenantId, $actorUserId, $action, $action, $entityType, (string)$entityId,
        json_encode($metadata, JSON_UNESCAPED_SLASHES),
    ]);
};
$noContact = hogcare_case_contact_save($db, 1, 2, ['stationspersonal'], 20, 1, $empty, null, $audit, true);
assertTrue($noContact === null && (int)$db->query('SELECT COUNT(*) FROM case_contact_details')->fetchColumn() === 0,
    'blank save stores no contact');
assertTrue((int)$db->query('SELECT COUNT(*) FROM audit_events')->fetchColumn() === 0, 'blank save has no audit');

$contact = [
    'name' => 'Demo Kontakt', 'street' => null, 'postalCode' => null, 'city' => 'Demo-Ort',
    'phone' => null, 'mobile' => null, 'email' => 'kontakt@example.invalid',
    'relationship' => 'Finder', 'note' => null,
];
$saved = hogcare_case_contact_save($db, 1, 2, ['stationspersonal'], 20, 1, $contact, null, $audit);
assertTrue($saved === $contact, 'station saves contact');
$updated = $contact;
$updated['name'] = 'Demo Kontakt Aktualisiert';
$saved = hogcare_case_contact_save($db, 1, 2, ['stationspersonal'], 20, 1, $updated, null, $audit);
assertTrue($saved === $updated, 'station updates contact');
$carer = ['name' => null, 'street' => 'Demoweg 2', 'postalCode' => null, 'city' => null,
    'phone' => null, 'mobile' => null, 'email' => null, 'relationship' => null, 'note' => null];
// #261: Zugewiesene Paeppler lesen nur, sie aendern/entfernen nichts.
foreach ([[3, 'innenpaeppler', 30], [6, 'aussenpaeppler', 60]] as [$member, $role, $user]) {
    $db->exec("UPDATE case_assignments SET membership_id = $member WHERE id = 1");
    foreach ([false, true] as $remove) {
        try {
            hogcare_case_contact_save($db, 1, $member, [$role], $user, 1, $carer, null, $audit, $remove);
            assertTrue(false, 'assigned carer cannot update contact');
        } catch (RuntimeException $error) {
            assertTrue($error->getMessage() === 'contact_forbidden'
                && hogcare_case_contact_get($db, 1, 1) === $updated,
                'assigned carer cannot update contact');
        }
    }
}
$db->exec('UPDATE case_assignments SET membership_id = 3 WHERE id = 1');
$saved = hogcare_case_contact_save($db, 1, 8, ['stationsleitung'], 80, 1, $carer, null, $audit);
assertTrue($saved === $carer, 'station leadership updates contact');
try {
    hogcare_case_contact_save($db, 1, 2, ['stationspersonal'], 20, 1, $empty, null, $audit);
    assertTrue(false, 'empty update cannot clear contact');
} catch (InvalidArgumentException $error) {
    assertTrue($error->getMessage() === 'contact_empty'
        && hogcare_case_contact_get($db, 1, 1) === $carer, 'empty update preserves saved fields');
}

try {
    hogcare_case_contact_save($db, 1, 7, ['tierarzt'], 70, 1, $contact, null, $audit);
    assertTrue(false, 'visible non-finder role cannot edit contact');
} catch (RuntimeException $error) {
    assertTrue($error->getMessage() === 'contact_forbidden', 'visible non-finder role forbidden');
}
$db->exec('UPDATE tenant_memberships SET is_active = 0 WHERE id = 2');
try {
    hogcare_case_contact_save($db, 1, 2, ['stationspersonal'], 20, 1, $contact, null, $audit);
    assertTrue(false, 'inactive membership cannot mutate contact');
} catch (DomainException $error) {
    assertTrue($error->getMessage() === 'case_not_found', 'inactive membership is rechecked');
}
$db->exec('UPDATE tenant_memberships SET is_active = 1 WHERE id = 2');
foreach ([[1, 4, ['innenpaeppler'], 1], [1, 5, ['labor'], 1], [1, 2, ['stationspersonal'], 3]] as [$tenant, $member, $roles, $case]) {
    try {
        hogcare_case_contact_save($db, $tenant, $member, $roles, 40, $case, $contact, null, $audit);
        assertTrue(false, 'unassigned, labor, or cross-tenant case must be hidden');
    } catch (DomainException $error) {
        assertTrue($error->getMessage() === 'case_not_found', 'hidden/cross-tenant case returns not found');
    }
}
$db->prepare('UPDATE case_contact_details SET intake_payload_hash = ? WHERE tenant_id = ? AND case_id = ?')
    ->execute([str_repeat('a', 64), 1, 1]);
$db->exec('UPDATE cases SET contact_payload_state = 1 WHERE id = 1');
$unchanged = hogcare_case_contact_save($db, 1, 2, ['stationspersonal'], 20, 1, $carer, null, $audit);
assertTrue($unchanged === $carer
    && $db->query('SELECT intake_payload_hash FROM case_contact_details WHERE case_id=1')->fetchColumn() === str_repeat('a', 64)
    && (int)$db->query('SELECT contact_payload_state FROM cases WHERE id=1')->fetchColumn() === 1,
    'unchanged contact save preserves the original replay fingerprint');
$changedContact = array_replace($carer, ['city' => 'Demo-Ort']);
$updated = hogcare_case_contact_save($db, 1, 2, ['stationspersonal'], 20, 1, $changedContact, null, $audit);
assertTrue($updated === $changedContact
    && $db->query('SELECT intake_payload_hash FROM case_contact_details WHERE case_id=1')->fetchColumn() === null
    && (int)$db->query('SELECT contact_payload_state FROM cases WHERE id=1')->fetchColumn() === 2,
    'contact edit clears the superseded fingerprint and invalidates replay');
// #261: Abgeschlossener Fall bleibt auch fuer Station nur lesbar.
$db->exec("UPDATE cases SET status = 'abgeschlossen' WHERE id = 1");
foreach ([false, true] as $remove) {
    try {
        hogcare_case_contact_save($db, 1, 2, ['stationspersonal'], 20, 1, $contact, null, $audit, $remove);
        assertTrue(false, 'closed case contact is read-only');
    } catch (RuntimeException $error) {
        assertTrue($error->getMessage() === 'contact_closed'
            && hogcare_case_contact_get($db, 1, 1) === $changedContact,
            'closed case contact is read-only');
    }
}
$db->exec("UPDATE cases SET status = 'aktiv' WHERE id = 1");
$removed = hogcare_case_contact_save($db, 1, 2, ['stationspersonal'], 20, 1, $empty, null, $audit, true);
assertTrue($removed === null && (int)$db->query('SELECT COUNT(*) FROM case_contact_details')->fetchColumn() === 0,
    'contact removed');
assertTrue((int)$db->query('SELECT contact_payload_state FROM cases WHERE id=1')->fetchColumn() === 2,
    'contact removal clears fingerprint and keeps a non-PII replay tombstone');
try {
    // Audit-Fehler simulieren: Kontakt darf ohne Audit nicht stehen
    // bleiben (gleiche Transaktion, Rollback).
    hogcare_case_contact_save($db, 1, 2, ['stationspersonal'], 20, 2, $contact, null,
        static function (): void { throw new LogicException('contact_audit_unavailable'); });
    assertTrue(false, 'audit must succeed before storing contact');
} catch (LogicException $error) {
    assertTrue($error->getMessage() === 'contact_audit_unavailable'
        && (int)$db->query('SELECT COUNT(*) FROM case_contact_details WHERE case_id=2')->fetchColumn() === 0,
        'audit failure rolls back contact');
}
$auditRows = $db->query('SELECT action, metadata FROM audit_events ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
assertTrue(array_column($auditRows, 'action') === [
    'case.contact.created', 'case.contact.updated', 'case.contact.updated', 'case.contact.updated',
    'case.contact.removed',
], 'contact changes audited');
assertTrue(!str_contains(json_encode($auditRows), 'Demo Kontakt')
    && !str_contains(json_encode($auditRows), 'kontakt@example.invalid'), 'audit omits personal data');
try {
    $db->exec("INSERT INTO case_contact_details (tenant_id, case_id) VALUES (2,1)");
    assertTrue(false, 'cross-tenant FK must reject contact');
} catch (PDOException) {
    assertTrue(true, 'cross-tenant FK enforced');
}

$endpoint = (string)file_get_contents(__DIR__ . '/../public/api/case-contacts.php');
assertTrue(str_contains($endpoint, "['PUT', 'DELETE']") && str_contains($endpoint, 'hogcare_case_contact_save'),
    'contact endpoint only exposes save/remove');
assertTrue(str_contains($endpoint, "'contact_closed'") && str_contains($endpoint, '], 409)'),
    'closed case contact maps to 409');
assertTrue(str_contains($endpoint, '$missingContactKeys !== []')
    && str_contains($endpoint, 'remove: $method === \'DELETE\''),
    'partial or malformed PUT cannot clear fields/remove a contact');
$assignments = (string)file_get_contents(__DIR__ . '/../public/api/case-assignments-lib.php');
assertTrue(str_contains($assignments, "if (\$access['canFinder'])")
    && str_contains($assignments, "'contactPerson'"), 'detail DTO gates contact behind finder access');
echo "case contact tests ok\n";
