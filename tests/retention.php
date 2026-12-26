<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/retention-lib.php';
function assertTrue(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }

// Beispiel: Abschluss 1.5.2020, Frist 2 -> loeschfaehig nach 1.1.2023.
assertTrue(hogcare_retention_eligible_from('2020-05-01 10:00:00', 2) === '2023-01-02', 'frist beispiel');
assertTrue(!hogcare_retention_case_expired(['status'=>'abgeschlossen','closed_at'=>'2020-05-01'], 2, '2023-01-01'), 'nicht zu frueh');
assertTrue(hogcare_retention_case_expired(['status'=>'abgeschlossen','closed_at'=>'2020-05-01'], 2, '2023-01-02'), 'nach frist');
assertTrue(!hogcare_retention_case_expired(['status'=>'aktiv','closed_at'=>null], 2, '2030-01-01'), 'offen nie');

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE tenants (id INTEGER PRIMARY KEY)");
$db->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, is_active INTEGER)");
$db->exec("CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT)");
$db->exec("CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)");
$db->exec("CREATE TABLE tenant_retention_settings (tenant_id INTEGER PRIMARY KEY, retention_years INTEGER, updated_by_membership_id INTEGER)");
$db->exec("CREATE TABLE cases (id INTEGER PRIMARY KEY, tenant_id INTEGER, case_number TEXT, status TEXT, closed_at TEXT)");
$db->exec("CREATE TABLE case_finder_details (tenant_id INTEGER, case_id INTEGER, finder_name TEXT, finder_contact TEXT, find_location TEXT, delivered_by TEXT)");
$db->exec("CREATE TABLE case_contact_details (tenant_id INTEGER, case_id INTEGER, name TEXT, street TEXT, postal_code TEXT, city TEXT, phone TEXT, mobile TEXT, email TEXT, relationship TEXT, note TEXT)");
$db->exec("INSERT INTO tenants VALUES (1),(2)");
$db->exec("INSERT INTO users VALUES (1,1),(2,1)");
$db->exec("INSERT INTO tenant_memberships VALUES (1,1,1,1,NULL,NULL),(2,1,2,1,NULL,NULL)");
$db->exec("INSERT INTO membership_roles VALUES (1,'stationsleitung'),(2,'labor')");
// Gruppe A: zwei alte Akten gleiche E-Mail -> loeschfaehig. Gleicher Name allein unioniert nicht.
$db->exec("INSERT INTO cases VALUES (1,1,'DEMO-1','abgeschlossen','2020-05-01'),(2,1,'DEMO-2','abgeschlossen','2021-03-01'),
  (3,1,'DEMO-3','abgeschlossen','2020-01-01'),(4,1,'DEMO-4','aktiv',NULL),(5,2,'DEMO-5','abgeschlossen','2020-01-01')");
$db->exec("INSERT INTO case_contact_details (tenant_id,case_id,name,email) VALUES (1,1,'Demo A','demo@example.org'),
  (1,2,'Demo A','DEMO@example.org'),(1,3,'Demo B',NULL),(1,4,'demo b',NULL),
  (2,5,'Demo A','demo@example.org')");
$db->exec("INSERT INTO cases VALUES (6,1,'DEMO-6','abgeschlossen','2020-01-01'),(7,1,'DEMO-7','abgeschlossen','2020-01-01'),(8,1,'DEMO-8','abgeschlossen','2020-01-01'),(9,1,'DEMO-9','abgeschlossen','2020-01-01')");
$db->exec("INSERT INTO case_finder_details VALUES (1,6,'Alice','Ref 123456',NULL,NULL),(1,7,'Carol','Ref 123456',NULL,NULL)");
$db->exec("INSERT INTO case_contact_details (tenant_id,case_id,name,email) VALUES (1,6,'Bob','bob@example.org'),(1,7,'Bob','bob@example.org')");
$db->exec("INSERT INTO case_contact_details (tenant_id,case_id,city,note) VALUES (1,8,'Demo-Stadt','nur Notiz')");
$db->exec("INSERT INTO case_finder_details VALUES (1,9,'Dave','123456',NULL,NULL)");

$actor = hogcare_retention_actor($db, 1, 1);
$dry = hogcare_retention_dry_run($db, $actor, '2026-01-01');
assertTrue($dry['retentionYears'] === 2, 'default 2');
assertTrue($dry['eligibleGroupCount'] === 2 && $dry['eligibleCaseCount'] === 4, 'finder/kontakt getrennt, kontaktgruppe loeschfaehig');
assertTrue($dry['blockedAmbiguousGroupCount'] === 5, 'name/adresse/freitext-ziffern blockiert');
assertTrue($dry['ambiguousNameGroupCount'] === 6, 'mehrdeutige gruppen');
assertTrue($dry['blockedOpenGroupCount'] === 1, 'offene akte blockiert');
assertTrue(!str_contains(json_encode($dry), 'example.org'), 'dry-run ohne PII');
assertTrue($dry['deletionEnabled'] === false, 'keine loeschung');

try { hogcare_retention_actor($db, 2, 1); assertTrue(false, 'labor verboten'); }
catch (HogcareRetentionException $e) { assertTrue($e->status === 403, 'labor 403'); }
try { hogcare_retention_actor($db, 1, 2); assertTrue(false, 'cross tenant'); }
catch (HogcareRetentionException $e) { assertTrue($e->status === 404, 'cross tenant 404'); }

$m = file_get_contents(__DIR__ . '/../database/migrations/023_retention.sql');
assertTrue(str_contains($m, 'tenant_retention_settings') && str_contains($m, 'DEFAULT 2'), 'migration 023');
assertTrue(str_contains($m, 'fk_retention_membership_tenant'), 'tenant FK');
assertTrue(hogcare_audit_sanitize_metadata(['retention_years'=>3,'previous_retention_years'=>2]) === ['retention_years'=>3,'previous_retention_years'=>2], 'audit retention years');
assertTrue(hogcare_retention_keys(['finder_contact'=>'a@example.org'],'finder') !== hogcare_retention_keys(['email'=>'a@example.org'],'contact'), 'finder/contact key namespaces');
$retentionEndpoint = file_get_contents(__DIR__.'/../public/api/retention.php');
assertTrue(str_contains($retentionEndpoint,'catch (PDOException'), 'PDO JSON 500');
assertTrue(str_contains($retentionEndpoint,'Aufbewahrung konnte nicht verarbeitet werden.'), 'PDO message method-neutral');
echo "retention tests ok\n";
