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
$db->exec("CREATE TABLE tenant_retention_settings (tenant_id INTEGER PRIMARY KEY, retention_years INTEGER, updated_by_membership_id INTEGER, deletion_enabled INTEGER NOT NULL DEFAULT 0)");
$db->exec("CREATE TABLE cases (id INTEGER PRIMARY KEY, tenant_id INTEGER, case_number TEXT, status TEXT, closed_at TEXT, contact_payload_state INTEGER NOT NULL DEFAULT 0)");
$db->exec("CREATE TABLE case_finder_details (tenant_id INTEGER, case_id INTEGER, finder_name TEXT, finder_contact TEXT, find_location TEXT, delivered_by TEXT, anonymized_at TEXT)");
$db->exec("CREATE TABLE audit_events (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER, actor_user_id INTEGER, action TEXT, event_type TEXT, entity_type TEXT, entity_id TEXT, metadata TEXT)");
$db->exec("CREATE TABLE case_contact_details (tenant_id INTEGER, case_id INTEGER, name TEXT, street TEXT, postal_code TEXT, city TEXT, phone TEXT, mobile TEXT, email TEXT, relationship TEXT, note TEXT)");
$db->exec("CREATE TABLE case_person_details (tenant_id INTEGER, case_id INTEGER, person_role TEXT, name TEXT, street TEXT, postal_code TEXT, city TEXT, phone TEXT, mobile TEXT, email TEXT, relationship TEXT, note TEXT)");
$db->exec("INSERT INTO tenants VALUES (1),(2)");
$db->exec("INSERT INTO users VALUES (1,1),(2,1)");
$db->exec("INSERT INTO tenant_memberships VALUES (1,1,1,1,NULL,NULL),(2,1,2,1,NULL,NULL)");
$db->exec("INSERT INTO membership_roles VALUES (1,'stationsleitung'),(2,'labor')");
// Nur Tenant 1 ist explizit aktiviert (wie Demo e.V.); Tenant 2 nicht.
$db->exec("INSERT INTO tenant_retention_settings (tenant_id, deletion_enabled) VALUES (1, 1)");
// Gruppe A: zwei alte Akten gleiche E-Mail -> loeschfaehig. Gleicher Name allein unioniert nicht.
$db->exec("INSERT INTO cases (id,tenant_id,case_number,status,closed_at) VALUES (1,1,'DEMO-1','abgeschlossen','2020-05-01'),(2,1,'DEMO-2','abgeschlossen','2021-03-01'),
  (3,1,'DEMO-3','abgeschlossen','2020-01-01'),(4,1,'DEMO-4','aktiv',NULL),(5,2,'DEMO-5','abgeschlossen','2020-01-01')");
$db->exec("INSERT INTO case_contact_details (tenant_id,case_id,name,email) VALUES (1,1,'Demo A','demo@example.org'),
  (1,2,'Demo A','DEMO@example.org'),(1,3,'Demo B',NULL),(1,4,'demo b',NULL),
  (2,5,'Demo A','demo@example.org')");
$db->exec("INSERT INTO cases (id,tenant_id,case_number,status,closed_at) VALUES (6,1,'DEMO-6','abgeschlossen','2020-01-01'),(7,1,'DEMO-7','abgeschlossen','2020-01-01'),(8,1,'DEMO-8','abgeschlossen','2020-01-01'),(9,1,'DEMO-9','abgeschlossen','2020-01-01')");
$db->exec("INSERT INTO case_finder_details (tenant_id,case_id,finder_name,finder_contact,find_location,delivered_by) VALUES (1,6,'Alice','Ref 123456',NULL,NULL),(1,7,'Carol','Ref 123456',NULL,NULL)");
$db->exec("INSERT INTO case_contact_details (tenant_id,case_id,name,email) VALUES (1,6,'Bob','bob@example.org'),(1,7,'Bob','bob@example.org')");
$db->exec("INSERT INTO case_contact_details (tenant_id,case_id,city,note) VALUES (1,8,'Demo-Stadt','nur Notiz')");
$db->exec("INSERT INTO case_finder_details (tenant_id,case_id,finder_name,finder_contact,find_location,delivered_by) VALUES (1,9,'Dave','123456',NULL,NULL)");

// Finder-Gruppe loeschfaehig (10,11 gleiche E-Mail, alt+abgeschlossen),
// durch offene Akte blockiert (12,13) und noch in Frist (14).
$db->exec("INSERT INTO cases (id,tenant_id,case_number,status,closed_at) VALUES
  (10,1,'DEMO-10','abgeschlossen','2020-01-01'),(11,1,'DEMO-11','abgeschlossen','2021-01-01'),
  (12,1,'DEMO-12','abgeschlossen','2020-01-01'),(13,1,'DEMO-13','aktiv',NULL),
  (14,1,'DEMO-14','abgeschlossen','2025-01-01')");
$db->exec("INSERT INTO case_finder_details (tenant_id,case_id,finder_name,finder_contact,find_location,delivered_by) VALUES
  (1,10,'Demo Finder','finder@example.org','Demo-Ort','Demo Ueberbringer'),
  (1,11,'Demo Finder','FINDER@example.org','Demo-Ort',NULL),
  (1,12,'Blockiert Finder','blockiert@example.org','Demo-Ort',NULL),
  (1,13,'Blockiert Finder','blockiert@example.org','Demo-Ort',NULL),
  (1,14,'Frist Finder','frist@example.org','Demo-Ort',NULL)");
$db->exec("UPDATE cases SET contact_payload_state = 1 WHERE id = 1");
// Strukturierte Personen (#159): an Finder-Akten 10/11 (gehen mit
// Anonymisierung), Ueberbringer-Gruppe 15/16 bei mehrdeutigem Finder,
// nur-Name-Kontakt 17 ohne starken Schluessel, Akte abgelaufen:
// wird unabhaengig vom mehrdeutigen Finder bereinigt (Copilot #175).
$db->exec("INSERT INTO cases (id,tenant_id,case_number,status,closed_at) VALUES
  (15,1,'DEMO-15','abgeschlossen','2020-01-01'),(16,1,'DEMO-16','abgeschlossen','2020-01-01'),
  (17,1,'DEMO-17','abgeschlossen','2020-01-01')");
$db->exec("INSERT INTO case_finder_details (tenant_id,case_id,finder_name,finder_contact,find_location,delivered_by) VALUES
  (1,15,'Nur Name A',NULL,'Demo-Ort',NULL),(1,16,'Nur Name B',NULL,'Demo-Ort',NULL),
  (1,17,'Nur Name C',NULL,'Demo-Ort',NULL)");
$db->exec("INSERT INTO case_person_details (tenant_id,case_id,person_role,name,email,phone) VALUES
  (1,10,'finder_contact','Demo Kontakt','kontakt@example.org',NULL),
  (1,11,'finder_contact','Demo Kontakt','KONTAKT@example.org',NULL),
  (1,10,'delivered_by','Demo Ueberbringer',NULL,'01234 567890'),
  (1,11,'delivered_by','Demo Ueberbringer',NULL,'01234567890'),
  (1,15,'delivered_by','Demo Ueberbringer','ueberbringer@example.org',NULL),
  (1,16,'delivered_by','Demo Ueberbringer','UEBERBRINGER@example.org',NULL),
  (1,17,'finder_contact','Nur Kontaktname',NULL,NULL)");

$actor = hogcare_retention_actor($db, 1, 1);
$dry = hogcare_retention_dry_run($db, $actor, '2026-01-01');
assertTrue($dry['retentionYears'] === 2, 'default 2');
assertTrue($dry['eligibleGroupCount'] === 7 && $dry['eligibleCaseCount'] === 13, 'finder/kontakt/personen getrennt, loeschfaehige gruppen inkl. nur-name-person');
assertTrue($dry['blockedAmbiguousGroupCount'] === 8, 'name/adresse/freitext-ziffern blockiert, nur-name-person loeschfaehig');
assertTrue($dry['ambiguousNameGroupCount'] === 10, 'mehrdeutige gruppen');
assertTrue($dry['blockedOpenGroupCount'] === 2, 'offene akte blockiert');
assertTrue($dry['blockedRetentionGroupCount'] === 1, 'frist blockiert');
assertTrue(!str_contains(json_encode($dry), 'example.org'), 'dry-run ohne PII');
assertTrue($dry['deletionEnabled'] === true, 'aktivierter verein: loeschung an');

// Echte Loeschung/Anonymisierung nur der loeschfaehigen Gruppen.
$deleted = hogcare_retention_delete_eligible($db, $actor, '2026-01-01');
assertTrue($deleted['deletedGroupCount'] === 7 && $deleted['deletedCaseCount'] === 9, 'sieben gruppen, neun akten');
assertTrue($deleted['contactGroupCount'] === 2 && $deleted['finderGroupCount'] === 1, 'kontakt/finder gruppen');
assertTrue($deleted['finderContactGroupCount'] === 2 && $deleted['deliveredByGroupCount'] === 2
  && $deleted['personCaseCount'] === 5, 'strukturierte personen gruppen/akten inkl. nur-name');
$personRows = $db->query('SELECT case_id, person_role FROM case_person_details ORDER BY case_id')->fetchAll(PDO::FETCH_ASSOC);
assertTrue($personRows === [],
  'strukturierte personen geloescht, nur-name-kontakt trotz mehrdeutigem finder bereinigt');
assertTrue($deleted['contactCaseCount'] === 4 && $deleted['finderCaseCount'] === 2, 'kontakt/finder akten');
assertTrue(!str_contains(json_encode($deleted), 'example.org'), 'loeschantwort ohne PII');
$contactCases = array_map('intval', $db->query('SELECT case_id FROM case_contact_details ORDER BY case_id')->fetchAll(PDO::FETCH_COLUMN));
assertTrue($contactCases === [3, 4, 5, 8], 'nur loeschfaehige kontakte geloescht, mehrdeutig/offen/fremder verein bleiben');
assertTrue((int)$db->query('SELECT contact_payload_state FROM cases WHERE id = 1')->fetchColumn() === 2, 'tombstone verhindert replay');
assertTrue((int)$db->query('SELECT contact_payload_state FROM cases WHERE id = 2')->fetchColumn() === 2, 'tombstone auch ohne intake (seed/manuell), kein seed-restore');
$finder10 = $db->query('SELECT * FROM case_finder_details WHERE case_id = 10')->fetch(PDO::FETCH_ASSOC);
assertTrue($finder10['finder_name'] === 'Anonymisiert' && $finder10['find_location'] === 'Anonymisiert'
  && $finder10['finder_contact'] === null && $finder10['delivered_by'] === null
  && $finder10['anonymized_at'] !== null, 'finder anonymisiert mit marker');
assertTrue(abs((new DateTimeImmutable($finder10['anonymized_at'], new DateTimeZone('Europe/Berlin')))->getTimestamp() - time()) < 120,
  'anonymized_at Berlin-Wandzeit, nicht UTC-Sessionzeit');
assertTrue($db->query('SELECT finder_name FROM case_finder_details WHERE case_id = 12')->fetchColumn() === 'Blockiert Finder', 'offene akte blockiert finder');
assertTrue($db->query('SELECT finder_name FROM case_finder_details WHERE case_id = 14')->fetchColumn() === 'Frist Finder', 'frist blockiert finder');
assertTrue($db->query('SELECT finder_name FROM case_finder_details WHERE case_id = 6')->fetchColumn() === 'Alice', 'mehrdeutiger finder bleibt');
$audit = $db->query("SELECT metadata FROM audit_events WHERE action = 'privacy.retention.deleted'")->fetchAll(PDO::FETCH_COLUMN);
assertTrue(count($audit) === 1, 'ein audit-eintrag');
$auditMeta = json_decode((string)$audit[0], true);
assertTrue($auditMeta === ['group_count' => 7, 'case_count' => 9, 'finder_group_count' => 1,
  'contact_group_count' => 2, 'finder_case_count' => 2, 'contact_case_count' => 4,
  'finder_contact_group_count' => 2, 'delivered_by_group_count' => 2, 'person_case_count' => 5, 'known_contact_count' => 0,
  'retention_years' => 2], 'audit nur zaehlwerte');
assertTrue($deleted['summary']['eligibleGroupCount'] === 0, 'danach nichts loeschfaehig');
// Idempotent: zweiter Lauf aendert nichts und auditiert nichts Neues.
$again = hogcare_retention_delete_eligible($db, $actor, '2026-01-01');
assertTrue($again['deletedGroupCount'] === 0 && $again['deletedCaseCount'] === 0, 'idempotent');
assertTrue((int)$db->query("SELECT COUNT(*) FROM audit_events WHERE action = 'privacy.retention.deleted'")->fetchColumn() === 1, 'kein zweites audit');
// Labor darf auch direkt aufgerufen nicht loeschen (frische Rechtepruefung).
try {
    hogcare_retention_delete_eligible($db, ['userId' => 2, 'tenantId' => 1, 'membershipId' => 2, 'roles' => ['labor']], '2026-01-01');
    assertTrue(false, 'labor loeschen verboten');
} catch (HogcareRetentionException $e) { assertTrue($e->status === 403, 'labor loeschen 403'); }

try { hogcare_retention_actor($db, 2, 1); assertTrue(false, 'labor verboten'); }
catch (HogcareRetentionException $e) { assertTrue($e->status === 403, 'labor 403'); }
try { hogcare_retention_actor($db, 1, 2); assertTrue(false, 'cross tenant'); }
catch (HogcareRetentionException $e) { assertTrue($e->status === 404, 'cross tenant 404'); }

// Nicht aktivierter Verein: Dry-Run meldet aus, Server blockiert 409,
// loeschfaehige Kontaktzeile des fremden Vereins bleibt bestehen.
$db->exec("INSERT INTO users VALUES (3,1)");
$db->exec("INSERT INTO tenant_memberships VALUES (3,2,3,1,NULL,NULL)");
$db->exec("INSERT INTO membership_roles VALUES (3,'stationsleitung')");
$actorOff = hogcare_retention_actor($db, 3, 2);
$dryOff = hogcare_retention_dry_run($db, $actorOff, '2026-01-01');
assertTrue($dryOff['deletionEnabled'] === false, 'nicht aktiviert: deletionEnabled false');
assertTrue($dryOff['eligibleGroupCount'] === 1, 'nicht aktiviert: gruppe waere loeschfaehig');
try { hogcare_retention_delete_eligible($db, $actorOff, '2026-01-01'); assertTrue(false, 'nicht aktiviert blockiert'); }
catch (HogcareRetentionException $e) { assertTrue($e->status === 409, 'nicht aktiviert 409'); }
assertTrue((int)$db->query('SELECT COUNT(*) FROM case_contact_details WHERE tenant_id = 2')->fetchColumn() === 1,
    'nicht aktiviert: nichts geloescht');
// Frist-Update darf die Aktivierung nicht zuruecksetzen.
hogcare_retention_update($db, $actor, 2);
assertTrue(hogcare_retention_deletion_enabled($db, 1), 'aktivierung bleibt nach frist-update');
assertTrue(!hogcare_retention_deletion_enabled($db, 2), 'fremder verein bleibt aus');

$m = file_get_contents(__DIR__ . '/../database/migrations/023_retention.sql');
assertTrue(str_contains($m, 'tenant_retention_settings') && str_contains($m, 'DEFAULT 2'), 'migration 023');
assertTrue(str_contains($m, 'fk_retention_membership_tenant'), 'tenant FK');
assertTrue(hogcare_audit_sanitize_metadata(['retention_years'=>3,'previous_retention_years'=>2]) === ['retention_years'=>3,'previous_retention_years'=>2], 'audit retention years');
assertTrue(hogcare_retention_keys(['finder_contact'=>'a@example.org'],'finder') !== hogcare_retention_keys(['email'=>'a@example.org'],'contact'), 'finder/contact key namespaces');
$retentionEndpoint = file_get_contents(__DIR__.'/../public/api/retention.php');
assertTrue(str_contains($retentionEndpoint,'catch (PDOException'), 'PDO JSON 500');
assertTrue(str_contains($retentionEndpoint,'Aufbewahrung konnte nicht verarbeitet werden.'), 'PDO message method-neutral');
// Konflikt: Fehler mitten in der Verarbeitung -> keine Teiländerung.
$db2 = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
foreach ([
 "CREATE TABLE tenants (id INTEGER PRIMARY KEY)",
 "CREATE TABLE users (id INTEGER PRIMARY KEY, is_active INTEGER)",
 "CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT)",
 "CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)",
 "CREATE TABLE tenant_retention_settings (tenant_id INTEGER PRIMARY KEY, retention_years INTEGER, updated_by_membership_id INTEGER, deletion_enabled INTEGER NOT NULL DEFAULT 0)",
 "CREATE TABLE cases (id INTEGER PRIMARY KEY, tenant_id INTEGER, case_number TEXT, status TEXT, closed_at TEXT, contact_payload_state INTEGER NOT NULL DEFAULT 1)",
 "CREATE TABLE case_finder_details (tenant_id INTEGER, case_id INTEGER, finder_name TEXT, finder_contact TEXT, find_location TEXT, delivered_by TEXT, anonymized_at TEXT)",
 "CREATE TABLE case_contact_details (tenant_id INTEGER, case_id INTEGER, name TEXT, street TEXT, postal_code TEXT, city TEXT, phone TEXT, mobile TEXT, email TEXT, relationship TEXT, note TEXT)",
 "CREATE TABLE audit_events (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER, actor_user_id INTEGER, action TEXT, event_type TEXT, entity_type TEXT, entity_id TEXT, metadata TEXT)",
 "INSERT INTO tenants VALUES (1)", "INSERT INTO users VALUES (1,1)",
 "INSERT INTO tenant_memberships VALUES (1,1,1,1,NULL,NULL)",
 "INSERT INTO membership_roles VALUES (1,'stationsleitung')",
 "INSERT INTO tenant_retention_settings (tenant_id, deletion_enabled) VALUES (1, 1)",
 "INSERT INTO cases (id,tenant_id,case_number,status,closed_at) VALUES (1,1,'DEMO-1','abgeschlossen','2020-01-01'),(2,1,'DEMO-2','abgeschlossen','2020-01-01')",
 "INSERT INTO case_contact_details (tenant_id,case_id,name,email) VALUES (1,1,'Demo A','demo@example.org'),(1,2,'Demo A','demo@example.org')",
 "CREATE TRIGGER fail_second BEFORE DELETE ON case_contact_details WHEN OLD.case_id=2
    BEGIN SELECT RAISE(ABORT, 'konflikt'); END",
] as $sql) { $db2->exec($sql); }
$actor2 = hogcare_retention_actor($db2, 1, 1);
try { hogcare_retention_delete_eligible($db2, $actor2, '2026-01-01'); assertTrue(false, 'konflikt wirft'); }
catch (Throwable $e) { assertTrue(!$db2->inTransaction(), 'konflikt rollback'); }
assertTrue((int)$db2->query("SELECT COUNT(*) FROM case_contact_details")->fetchColumn() === 2,
    'keine teilaenderung bei konflikt');
assertTrue((int)$db2->query("SELECT COUNT(*) FROM audit_events")->fetchColumn() === 0,
    'kein audit bei konflikt');

$m29 = file_get_contents(__DIR__ . '/../database/migrations/029_retention_anonymized.sql');
assertTrue(str_contains($m29, 'anonymized_at') && str_contains($m29, 'information_schema'),
    'migration 029 idempotent');
$m029 = file_get_contents(__DIR__ . '/../database/migrations/029_retention_anonymized.sql');
assertTrue(str_contains($m029, 'anonymized_at') && str_contains($m029, 'case_finder_details'), 'migration 029');
assertTrue(str_contains($m029, 'deletion_enabled') && str_contains($m029, 'DEFAULT 0')
    && str_contains($m029, "slug = 'demo-ev'"), 'migration 029 aktivierung nur demo, standard aus');
// Regression: 029 war in der Shared-Test-DB schon aufgezeichnet, bevor
// deletion_enabled in die Datei kam; 030 traegt die Spalte idempotent nach.
$m030 = file_get_contents(__DIR__ . '/../database/migrations/030_retention_deletion_enabled.sql');
assertTrue(str_contains($m030, 'information_schema.COLUMNS')
    && str_contains($m030, 'ADD COLUMN deletion_enabled TINYINT UNSIGNED NOT NULL DEFAULT 0')
    && str_contains($m030, "slug = 'demo-ev'"),
    'migration 030 deletion_enabled nachtrag idempotent, nur demo aktiviert');
assertTrue(str_contains($retentionEndpoint, 'delete_eligible'), 'endpoint loesch-aktion');

// Keine Teiländerung: fehlt die Audit-Tabelle, rollt die Transaktion
// die bereits geloeschte Kontaktzeile zurueck.
$db2 = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
foreach ([
    "CREATE TABLE tenants (id INTEGER PRIMARY KEY)",
    "CREATE TABLE users (id INTEGER PRIMARY KEY, is_active INTEGER)",
    "CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT)",
    "CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)",
    "CREATE TABLE tenant_retention_settings (tenant_id INTEGER PRIMARY KEY, retention_years INTEGER, updated_by_membership_id INTEGER, deletion_enabled INTEGER NOT NULL DEFAULT 0)",
    "CREATE TABLE cases (id INTEGER PRIMARY KEY, tenant_id INTEGER, case_number TEXT, status TEXT, closed_at TEXT, contact_payload_state INTEGER NOT NULL DEFAULT 0)",
    "CREATE TABLE case_finder_details (tenant_id INTEGER, case_id INTEGER, finder_name TEXT, finder_contact TEXT, find_location TEXT, delivered_by TEXT, anonymized_at TEXT)",
    "CREATE TABLE case_contact_details (tenant_id INTEGER, case_id INTEGER, name TEXT, street TEXT, postal_code TEXT, city TEXT, phone TEXT, mobile TEXT, email TEXT, relationship TEXT, note TEXT)",
    "INSERT INTO tenants VALUES (1)",
    "INSERT INTO users VALUES (1,1)",
    "INSERT INTO tenant_memberships VALUES (1,1,1,1,NULL,NULL)",
    "INSERT INTO membership_roles VALUES (1,'stationsleitung')",
    "INSERT INTO tenant_retention_settings (tenant_id, deletion_enabled) VALUES (1, 1)",
    "INSERT INTO cases (id,tenant_id,case_number,status,closed_at) VALUES (1,1,'DEMO-1','abgeschlossen','2020-01-01')",
    "INSERT INTO case_contact_details (tenant_id,case_id,name,email) VALUES (1,1,'Demo','demo@example.org')",
] as $sql) { $db2->exec($sql); }
try {
    hogcare_retention_delete_eligible($db2, hogcare_retention_actor($db2, 1, 1), '2026-01-01');
    assertTrue(false, 'audit-fehler muss fehlschlagen');
} catch (PDOException $e) {
    assertTrue((int)$db2->query('SELECT COUNT(*) FROM case_contact_details')->fetchColumn() === 1, 'rollback ohne teilaenderung');
}
// Offene Zweitakte (#159): Finder von Akte 1 ist loeschfaehig, aber
// die strukturierte Kontaktperson (starker Schluessel) kommt auch in
// der offenen Akte 2 vor. Die Finder-Anonymisierung darf ihre Zeilen
// dann nicht mitloeschen; sie bleiben wie eine blockierte
// Kontaktgruppe erhalten. Nur-Name-Ueberbringer (kein starker
// Schluessel) der abgelaufenen Akte 1 wird dagegen mitgeloescht,
// der in der offenen Akte 2 bleibt.
$db3 = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
foreach ([
    "CREATE TABLE tenants (id INTEGER PRIMARY KEY)",
    "CREATE TABLE users (id INTEGER PRIMARY KEY, is_active INTEGER)",
    "CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT)",
    "CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)",
    "CREATE TABLE tenant_retention_settings (tenant_id INTEGER PRIMARY KEY, retention_years INTEGER, updated_by_membership_id INTEGER, deletion_enabled INTEGER NOT NULL DEFAULT 0)",
    "CREATE TABLE cases (id INTEGER PRIMARY KEY, tenant_id INTEGER, case_number TEXT, status TEXT, closed_at TEXT, contact_payload_state INTEGER NOT NULL DEFAULT 0)",
    "CREATE TABLE case_finder_details (tenant_id INTEGER, case_id INTEGER, finder_name TEXT, finder_contact TEXT, find_location TEXT, delivered_by TEXT, anonymized_at TEXT)",
    "CREATE TABLE case_contact_details (tenant_id INTEGER, case_id INTEGER, name TEXT, street TEXT, postal_code TEXT, city TEXT, phone TEXT, mobile TEXT, email TEXT, relationship TEXT, note TEXT)",
    "CREATE TABLE case_person_details (tenant_id INTEGER, case_id INTEGER, person_role TEXT, name TEXT, street TEXT, postal_code TEXT, city TEXT, phone TEXT, mobile TEXT, email TEXT, relationship TEXT, note TEXT)",
    "CREATE TABLE audit_events (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER, actor_user_id INTEGER, action TEXT, event_type TEXT, entity_type TEXT, entity_id TEXT, metadata TEXT)",
    "INSERT INTO tenants VALUES (1)",
    "INSERT INTO users VALUES (1,1)",
    "INSERT INTO tenant_memberships VALUES (1,1,1,1,NULL,NULL)",
    "INSERT INTO membership_roles VALUES (1,'stationsleitung')",
    "INSERT INTO tenant_retention_settings (tenant_id, deletion_enabled) VALUES (1, 1)",
    "INSERT INTO cases (id,tenant_id,case_number,status,closed_at) VALUES
        (1,1,'DEMO-1','abgeschlossen','2020-01-01'),(2,1,'DEMO-2','aktiv',NULL)",
    "INSERT INTO case_finder_details (tenant_id,case_id,finder_name,finder_contact,find_location,delivered_by) VALUES
        (1,1,'Demo Finder','finder@example.org','Demo-Ort',NULL),
        (1,2,'Anderer Finder',NULL,'Demo-Ort',NULL)",
    "INSERT INTO case_person_details (tenant_id,case_id,person_role,name,email) VALUES
        (1,1,'finder_contact','Demo Kontakt','kontakt@example.org'),
        (1,2,'finder_contact','Demo Kontakt','KONTAKT@example.org'),
        (1,1,'delivered_by','Nur Ueberbringername',NULL),
        (1,2,'delivered_by','Nur Ueberbringername',NULL)",
] as $sql) { $db3->exec($sql); }
$actor3 = hogcare_retention_actor($db3, 1, 1);
$dry3 = hogcare_retention_dry_run($db3, $actor3, '2026-01-01');
assertTrue($dry3['eligibleGroupCount'] === 2 && $dry3['blockedOpenGroupCount'] === 3,
    'offene zweitakte: finder und nur-name-ueberbringer loeschfaehig, kontaktgruppe blockiert');
$deleted3 = hogcare_retention_delete_eligible($db3, $actor3, '2026-01-01');
assertTrue($deleted3['finderGroupCount'] === 1 && $deleted3['finderContactGroupCount'] === 0
    && $deleted3['deliveredByGroupCount'] === 1 && $deleted3['personCaseCount'] === 1,
    'offene zweitakte: nur-name-zeile der abgelaufenen akte als eigene gruppe geloescht');
assertTrue($db3->query('SELECT finder_name FROM case_finder_details WHERE case_id = 1')->fetchColumn() === 'Anonymisiert',
    'offene zweitakte: finder trotzdem anonymisiert');
$personRows3 = $db3->query(
    'SELECT case_id, person_role FROM case_person_details ORDER BY case_id, person_role'
)->fetchAll(PDO::FETCH_ASSOC);
assertTrue($personRows3 === [
    ['case_id' => 1, 'person_role' => 'finder_contact'],
    ['case_id' => 2, 'person_role' => 'delivered_by'],
    ['case_id' => 2, 'person_role' => 'finder_contact'],
], 'offene zweitakte: blockierte kontaktzeilen bleiben, nur-name in offener akte bleibt');
assertTrue($deleted3['summary']['eligibleGroupCount'] === 0
    && $deleted3['summary']['blockedOpenGroupCount'] === 3,
    'offene zweitakte: kontaktgruppe danach weiter blockiert, nicht verschwunden');
// Regression Copilot #175: Finder-Gruppe blockiert (starker Schluessel
// auch in offener Akte 2), strukturierte Personen-Zeilen der
// abgelaufenen Akte 1 werden trotzdem bereinigt - der nur-Name-Kontakt
// ohne starken Schluessel ebenso wie die eigene loeschfaehige
// Ueberbringer-Gruppe. Finder bleibt unangetastet, die nur-Name-Zeile
// der offenen Akte bleibt.
$db4 = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
foreach ([
    "CREATE TABLE tenants (id INTEGER PRIMARY KEY)",
    "CREATE TABLE users (id INTEGER PRIMARY KEY, is_active INTEGER)",
    "CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT)",
    "CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)",
    "CREATE TABLE tenant_retention_settings (tenant_id INTEGER PRIMARY KEY, retention_years INTEGER, updated_by_membership_id INTEGER, deletion_enabled INTEGER NOT NULL DEFAULT 0)",
    "CREATE TABLE cases (id INTEGER PRIMARY KEY, tenant_id INTEGER, case_number TEXT, status TEXT, closed_at TEXT, contact_payload_state INTEGER NOT NULL DEFAULT 0)",
    "CREATE TABLE case_finder_details (tenant_id INTEGER, case_id INTEGER, finder_name TEXT, finder_contact TEXT, find_location TEXT, delivered_by TEXT, anonymized_at TEXT)",
    "CREATE TABLE case_contact_details (tenant_id INTEGER, case_id INTEGER, name TEXT, street TEXT, postal_code TEXT, city TEXT, phone TEXT, mobile TEXT, email TEXT, relationship TEXT, note TEXT)",
    "CREATE TABLE case_person_details (tenant_id INTEGER, case_id INTEGER, person_role TEXT, name TEXT, street TEXT, postal_code TEXT, city TEXT, phone TEXT, mobile TEXT, email TEXT, relationship TEXT, note TEXT)",
    "CREATE TABLE audit_events (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER, actor_user_id INTEGER, action TEXT, event_type TEXT, entity_type TEXT, entity_id TEXT, metadata TEXT)",
    "INSERT INTO tenants VALUES (1)",
    "INSERT INTO users VALUES (1,1)",
    "INSERT INTO tenant_memberships VALUES (1,1,1,1,NULL,NULL)",
    "INSERT INTO membership_roles VALUES (1,'stationsleitung')",
    "INSERT INTO tenant_retention_settings (tenant_id, deletion_enabled) VALUES (1, 1)",
    "INSERT INTO cases (id,tenant_id,case_number,status,closed_at) VALUES
        (1,1,'DEMO-1','abgeschlossen','2020-01-01'),(2,1,'DEMO-2','aktiv',NULL)",
    "INSERT INTO case_finder_details (tenant_id,case_id,finder_name,finder_contact,find_location,delivered_by) VALUES
        (1,1,'Demo Finder','finder@example.org','Demo-Ort',NULL),
        (1,2,'Demo Finder','FINDER@example.org','Demo-Ort',NULL)",
    "INSERT INTO case_person_details (tenant_id,case_id,person_role,name,email) VALUES
        (1,1,'finder_contact','Nur Kontaktname',NULL),
        (1,1,'delivered_by','Demo Ueberbringer','ueberbringer@example.org'),
        (1,2,'delivered_by','Nur Ueberbringername',NULL)",
] as $sql) { $db4->exec($sql); }
$actor4 = hogcare_retention_actor($db4, 1, 1);
$dry4 = hogcare_retention_dry_run($db4, $actor4, '2026-01-01');
assertTrue($dry4['eligibleGroupCount'] === 2 && $dry4['eligibleCaseCount'] === 2
    && $dry4['blockedOpenGroupCount'] === 2,
    'blockierte finder-gruppe: beide personen-gruppen der abgelaufenen akte loeschfaehig');
$deleted4 = hogcare_retention_delete_eligible($db4, $actor4, '2026-01-01');
assertTrue($deleted4['deletedGroupCount'] === 2 && $deleted4['deletedCaseCount'] === 1
    && $deleted4['finderGroupCount'] === 0 && $deleted4['finderContactGroupCount'] === 1
    && $deleted4['deliveredByGroupCount'] === 1 && $deleted4['personCaseCount'] === 1,
    'blockierte finder-gruppe: personen-zeilen unabhaengig bereinigt');
assertTrue($db4->query('SELECT finder_name FROM case_finder_details WHERE case_id = 1')->fetchColumn() === 'Demo Finder',
    'blockierte finder-gruppe: finder nicht anonymisiert');
$personRows4 = $db4->query(
    'SELECT case_id, person_role FROM case_person_details ORDER BY case_id, person_role'
)->fetchAll(PDO::FETCH_ASSOC);
assertTrue($personRows4 === [['case_id' => 2, 'person_role' => 'delivered_by']],
    'blockierte finder-gruppe: nur nur-name-zeile der offenen akte bleibt');
assertTrue((int)$db4->query("SELECT COUNT(*) FROM audit_events WHERE action = 'privacy.retention.deleted'")->fetchColumn() === 1,
    'blockierte finder-gruppe: bereinigung auditiert');
$again4 = hogcare_retention_delete_eligible($db4, $actor4, '2026-01-01');
assertTrue($again4['deletedGroupCount'] === 0, 'blockierte finder-gruppe: idempotent');

// Verwaiste bekannte Kontakte (#177): Spalte ohne Tabelle ist ein
// kaputtes Deployment und muss fail-closed fehlschlagen statt still
// 0 zu melden (Copilot #192). Vor 037 (keine Spalte) bleibt es 0.
$db5 = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db5->exec("CREATE TABLE case_contact_details (tenant_id INTEGER, case_id INTEGER, known_contact_id INTEGER)");
$threw = false;
try { hogcare_retention_orphan_known_ids($db5, 1, 2, '2026-01-01'); }
catch (PDOException) { $threw = true; }
assertTrue($threw, 'orphan-query ohne known_contacts-tabelle schlaegt fehl statt 0');
// Mit Tabelle: nur verwaiste und fristfaehige Kontakte zaehlen.
$db5->exec("CREATE TABLE known_contacts (tenant_id INTEGER, id INTEGER, created_at TEXT)");
$db5->exec("CREATE TABLE case_person_details (tenant_id INTEGER, case_id INTEGER, known_contact_id INTEGER)");
$db5->exec("INSERT INTO known_contacts VALUES (1,1,'2020-01-01'),(1,2,'2025-06-01'),(1,3,'2020-01-01'),(2,4,'2020-01-01')");
$db5->exec("INSERT INTO case_contact_details VALUES (1,10,3)");
assertTrue(hogcare_retention_orphan_known_ids($db5, 1, 2, '2026-01-01') === [1],
    'orphan: nur verwaist+fristfaehig im eigenen verein');
// Unvollstaendiges Deployment beim Loeschen: known_contact_id-Spalte
// vorhanden, known_contacts fehlt -> vor jeder Mutation abbrechen,
// loeschfaehige Gruppe bleibt unveraendert (kein Teilcommit + 500).
$db6 = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
foreach ([
    "CREATE TABLE tenants (id INTEGER PRIMARY KEY)",
    "CREATE TABLE users (id INTEGER PRIMARY KEY, is_active INTEGER)",
    "CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT)",
    "CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)",
    "CREATE TABLE tenant_retention_settings (tenant_id INTEGER PRIMARY KEY, retention_years INTEGER, updated_by_membership_id INTEGER, deletion_enabled INTEGER NOT NULL DEFAULT 0)",
    "CREATE TABLE cases (id INTEGER PRIMARY KEY, tenant_id INTEGER, case_number TEXT, status TEXT, closed_at TEXT, contact_payload_state INTEGER NOT NULL DEFAULT 0)",
    "CREATE TABLE case_finder_details (tenant_id INTEGER, case_id INTEGER, finder_name TEXT, finder_contact TEXT, find_location TEXT, delivered_by TEXT, anonymized_at TEXT)",
    "CREATE TABLE case_contact_details (tenant_id INTEGER, case_id INTEGER, name TEXT, street TEXT, postal_code TEXT, city TEXT, phone TEXT, mobile TEXT, email TEXT, relationship TEXT, note TEXT, known_contact_id INTEGER)",
    "CREATE TABLE audit_events (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER, actor_user_id INTEGER, action TEXT, event_type TEXT, entity_type TEXT, entity_id TEXT, metadata TEXT)",
    "INSERT INTO tenants VALUES (1)",
    "INSERT INTO users VALUES (1,1)",
    "INSERT INTO tenant_memberships VALUES (1,1,1,1,NULL,NULL)",
    "INSERT INTO membership_roles VALUES (1,'stationsleitung')",
    "INSERT INTO tenant_retention_settings (tenant_id, deletion_enabled) VALUES (1, 1)",
    "INSERT INTO cases (id,tenant_id,case_number,status,closed_at) VALUES (1,1,'DEMO-1','abgeschlossen','2020-01-01')",
    "INSERT INTO case_finder_details (tenant_id,case_id,finder_name,finder_contact,find_location,delivered_by) VALUES (1,1,'Demo Finder','finder@example.org','Demo-Ort',NULL)",
] as $sql) { $db6->exec($sql); }
$threw6 = false;
try { hogcare_retention_delete_eligible($db6, hogcare_retention_actor($db6, 1, 1), '2026-01-01'); }
catch (HogcareRetentionException $e) { $threw6 = $e->status === 500; }
assertTrue($threw6, 'unvollstaendiges deployment: loeschung bricht fail-closed ab');
assertTrue($db6->query('SELECT finder_name FROM case_finder_details WHERE case_id = 1')->fetchColumn() === 'Demo Finder',
    'unvollstaendiges deployment: keine mutation vor abbruch');
echo "retention tests ok\n";
