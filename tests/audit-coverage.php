<?php
declare(strict_types=1);
// Audit-Abdeckung (#20): jede hier ergänzte schreibende Aktion muss
// genau eine Audit-Zeile mit Aktion/Tenant/Actor/Entity schreiben,
// Metadaten nur IDs/Codes/Rollen, keine Namen/E-Mails/Freitexte.
require_once __DIR__ . '/../public/api/stations-lib.php';
require_once __DIR__ . '/../public/api/teams-lib.php';
require_once __DIR__ . '/../public/api/places-lib.php';
require_once __DIR__ . '/../public/api/clinical-lists-lib.php';
require_once __DIR__ . '/../public/api/cases-lib.php';
require_once __DIR__ . '/../public/api/case-contacts-lib.php';
function assertTrue(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { echo "audit coverage tests ok (sqlite skipped)\n"; exit(0); }
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys = ON');
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT, name TEXT)');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, display_name TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, role_key TEXT, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT, UNIQUE(tenant_id, id))');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT, PRIMARY KEY (membership_id, role_key))');
$db->exec('CREATE TABLE stations (id INTEGER PRIMARY KEY, tenant_id INTEGER, slug TEXT, name TEXT, code TEXT, is_active INTEGER NOT NULL DEFAULT 1, updated_at TEXT, UNIQUE(tenant_id, slug), UNIQUE(tenant_id, code), UNIQUE(tenant_id, id))');
$db->exec('CREATE TABLE teams (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER, name TEXT, is_active INTEGER DEFAULT 1, UNIQUE (tenant_id, name))');
$db->exec('CREATE TABLE team_members (tenant_id INTEGER, team_id INTEGER, membership_id INTEGER, team_role TEXT, PRIMARY KEY (team_id, membership_id))');
$db->exec("CREATE TABLE places (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, station_id INTEGER NOT NULL,
  owner_membership_id INTEGER NULL, created_by_membership_id INTEGER NULL, name TEXT NOT NULL,
  location_kind TEXT NOT NULL, notes TEXT NULL, capacity INTEGER NOT NULL DEFAULT 1,
  occupied_count INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1,
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE (tenant_id, id))");
$db->exec('CREATE TABLE place_purposes (tenant_id INTEGER NOT NULL, place_id INTEGER NOT NULL, purpose TEXT NOT NULL, PRIMARY KEY (place_id, purpose))');
$db->exec('CREATE TABLE clinical_list_items (id INTEGER PRIMARY KEY, tenant_id INTEGER, list_key TEXT, code TEXT, label TEXT, sort_order INTEGER DEFAULT 0, is_active INTEGER DEFAULT 1, UNIQUE(tenant_id, list_key, code))');
$db->exec('CREATE TABLE cases (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, station_id INTEGER NOT NULL,
  intake_at TEXT NOT NULL, case_number_year INTEGER NOT NULL, case_number_seq INTEGER NOT NULL, case_number TEXT NOT NULL, animal_name TEXT,
  intake_reason TEXT, weight_grams INTEGER, sex TEXT, age_class TEXT, condition_notes TEXT, notes TEXT,
  created_by_membership_id INTEGER NOT NULL, idempotency_key TEXT, contact_payload_state INTEGER NOT NULL DEFAULT 0,
  UNIQUE(tenant_id, id), UNIQUE(tenant_id, case_number), UNIQUE(tenant_id, idempotency_key))');
$db->exec('CREATE TABLE case_finder_details (tenant_id INTEGER NOT NULL, case_id INTEGER PRIMARY KEY, finder_name TEXT NOT NULL, find_location TEXT NOT NULL, finder_contact TEXT, delivered_by TEXT)');
$db->exec('CREATE TABLE case_contact_details (tenant_id INTEGER NOT NULL, case_id INTEGER PRIMARY KEY, name TEXT, street TEXT, postal_code TEXT, city TEXT, phone TEXT, mobile TEXT, email TEXT, relationship TEXT, note TEXT, intake_payload_hash TEXT)');
$db->exec('CREATE TABLE case_number_counters (tenant_id INTEGER NOT NULL, station_id INTEGER NOT NULL, year INTEGER NOT NULL, last_seq INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (tenant_id, station_id, year))');
$db->exec('CREATE TABLE audit_events (id INTEGER PRIMARY KEY, tenant_id INTEGER, actor_user_id INTEGER, action TEXT, event_type TEXT, entity_type TEXT, entity_id TEXT, metadata TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec("INSERT INTO tenants VALUES (1,'demo-ev','Demo e.V.')");
// Nur fiktive Demo-Daten; Namen/E-Mails duerfen nie im Audit landen.
$db->exec("INSERT INTO users VALUES (1,'admin@example.invalid','Demo Admin',1),(2,'leitung@example.invalid','Demo Leitung',1),(3,'personal@example.invalid','Demo Personal',1),(4,'innen@example.invalid','Demo Innen',1)");
$db->exec("INSERT INTO tenant_memberships VALUES (1,1,1,'member',1,NULL,NULL),(2,1,2,'member',1,NULL,NULL),(3,1,3,'member',1,NULL,NULL),(4,1,4,'member',1,NULL,NULL)");
$db->exec("INSERT INTO membership_roles VALUES (1,'admin'),(2,'stationsleitung'),(3,'stationspersonal'),(4,'innenpaeppler')");
$db->exec("INSERT INTO stations VALUES (1,1,'demo-station','Demo-Station','DEMO',1,NULL)");

$auditRows = static fn(): array => $db->query(
    'SELECT tenant_id, actor_user_id, action, event_type, entity_type, entity_id, metadata FROM audit_events ORDER BY id'
)->fetchAll();
$expectAudit = static function (array $rows, int $index, string $action, int $actor, string $entityType, string $entityId) use ($auditRows): void {
    assertTrue(isset($rows[$index]), "audit row $index exists for $action");
    $row = $rows[$index];
    assertTrue($row['action'] === $action && $row['event_type'] === $action
        && (int)$row['tenant_id'] === 1 && (int)$row['actor_user_id'] === $actor
        && $row['entity_type'] === $entityType && (string)$row['entity_id'] === $entityId,
        "audit $action tenant/actor/entity: " . json_encode($row));
};

// Stationen: anlegen, umbenennen/Kuerzel, deaktivieren, aktivieren.
$station = hogcare_station_create($db, 1, 'Zweite Demo-Station', 'DEMO2', 1);
hogcare_station_update($db, 1, $station['id'], 'Zweite Station Neu', 'NEU', true, 1);
hogcare_station_set_active($db, 1, $station['id'], false, 1);
hogcare_station_set_active($db, 1, $station['id'], true, 1);
$rows = $auditRows();
$expectAudit($rows, 0, 'station.created', 1, 'station', (string)$station['id']);
$expectAudit($rows, 1, 'station.updated', 1, 'station', (string)$station['id']);
assertTrue(json_decode($rows[1]['metadata'], true)['status'] === 'code_changed', 'station code change marked');
$expectAudit($rows, 2, 'station.deactivated', 1, 'station', (string)$station['id']);
$expectAudit($rows, 3, 'station.activated', 1, 'station', (string)$station['id']);

// Teams: anlegen, Mitglied add/Rolle/remove, umbenennen, de-/aktivieren.
$leitung = hogcare_teams_actor($db, 2, 1);
$teamId = hogcare_teams_create($db, $leitung, 'Team Demo Nord');
hogcare_teams_member_change($db, $leitung, $teamId, 4, 'add', 'leader');
hogcare_teams_member_change($db, $leitung, $teamId, 3, 'add', 'member');
hogcare_teams_member_change($db, $leitung, $teamId, 3, 'setRole', 'deputy');
hogcare_teams_member_change($db, $leitung, $teamId, 3, 'remove');
hogcare_teams_rename($db, $leitung, $teamId, 'Team Demo Nord-Ost');
hogcare_teams_set_active($db, $leitung, $teamId, false);
hogcare_teams_set_active($db, $leitung, $teamId, true);
$rows = $auditRows();
$expectAudit($rows, 4, 'team.created', 2, 'team', (string)$teamId);
$expectAudit($rows, 5, 'team.member_added', 2, 'team', (string)$teamId);
assertTrue(json_decode($rows[5]['metadata'], true) === ['team_id' => $teamId, 'membership_id' => 4, 'role' => 'leader'],
    'team member_added metadata ids+role only');
$expectAudit($rows, 6, 'team.member_added', 2, 'team', (string)$teamId);
$expectAudit($rows, 7, 'team.member_role_changed', 2, 'team', (string)$teamId);
$expectAudit($rows, 8, 'team.member_removed', 2, 'team', (string)$teamId);
$expectAudit($rows, 9, 'team.renamed', 2, 'team', (string)$teamId);
$expectAudit($rows, 10, 'team.deactivated', 2, 'team', (string)$teamId);
$expectAudit($rows, 11, 'team.activated', 2, 'team', (string)$teamId);

// Plaetze: anlegen, aendern, deaktivieren (Actor aus Mitgliedschaft).
$placeData = ['name' => 'Demo Box Geheimname', 'locationKind' => 'innen',
    'purposes' => ['box'], 'capacity' => 2, 'notes' => 'Demo Notiz', 'stationId' => 1];
$place = hogcare_place_create($db, 1, 4, false, $placeData);
hogcare_place_update($db, 1, $place['id'], 4, false, array_merge($placeData, ['capacity' => 3]));
hogcare_place_deactivate($db, 1, $place['id'], 4, false);
$rows = $auditRows();
$expectAudit($rows, 12, 'place.created', 4, 'place', (string)$place['id']);
$expectAudit($rows, 13, 'place.updated', 4, 'place', (string)$place['id']);
$expectAudit($rows, 14, 'place.deactivated', 4, 'place', (string)$place['id']);

// Klinische Listen: anlegen und aendern unterscheiden.
$item = hogcare_clinical_list_write($db, 1, 2, 2,
    ['key' => 'diagnosis', 'code' => 'demo_code', 'label' => 'Demo Bezeichnung', 'sortOrder' => 10, 'isActive' => true]);
hogcare_clinical_list_write($db, 1, 2, 2,
    ['key' => 'diagnosis', 'code' => 'demo_code', 'label' => 'Demo Bezeichnung Neu', 'sortOrder' => 11, 'isActive' => false]);
$rows = $auditRows();
$expectAudit($rows, 15, 'clinical_list.created', 2, 'clinical_list_item', (string)$item['id']);
$expectAudit($rows, 16, 'clinical_list.updated', 2, 'clinical_list_item', (string)$item['id']);
assertTrue(json_decode($rows[16]['metadata'], true) === ['kind' => 'diagnosis', 'status' => 'inactive'],
    'clinical list metadata kind+status only');

// Fallanlage: case.created, Replay schreibt kein zweites Audit.
[, $values] = hogcare_cases_validate([
    'intakeAt' => '2026-12-23T21:30', 'finderName' => 'Demo Finder Geheim',
    'findLocation' => 'Demo-Ort', 'finderContact' => 'finder@example.invalid',
    'idempotencyKey' => 'audit-coverage-1',
]);
$created = hogcare_cases_create($db, 1, 3, 1, $values, 3);
$rows = $auditRows();
$expectAudit($rows, 17, 'case.created', 3, 'case', (string)$created['case']['id']);
$before = count($rows);
assertTrue(hogcare_cases_create($db, 1, 3, 1, $values, 3)['replayed'], 'case replay');
assertTrue(count($auditRows()) === $before, 'replay writes no audit');

// Keine PII/Freitexte in irgendeiner Audit-Zeile.
$all = json_encode($auditRows());
foreach (['Demo Admin', 'Demo Leitung', 'Demo Innen', 'example.invalid', 'Geheimname',
          'Demo Notiz', 'Demo Bezeichnung', 'Demo Finder', 'Team Demo', 'Zweite Station'] as $pii) {
    assertTrue(!str_contains($all, $pii), "no PII in audit: $pii");
}
// Stationsanlage ohne Audit-Tabelle: Fehler rollt die Station zurueck,
// auch beim direkten Aufruf ohne Wrapper-Transaktion.
$db2 = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db2->exec('CREATE TABLE stations (id INTEGER PRIMARY KEY, tenant_id INTEGER, slug TEXT, name TEXT, code TEXT, is_active INTEGER NOT NULL DEFAULT 1, updated_at TEXT)');
try {
    hogcare_station_create($db2, 1, 'Demo-Station', 'DEMO', 1);
    assertTrue(false, 'audit-fehler muss werfen');
} catch (Throwable $e) {
    assertTrue((int)$db2->query('SELECT COUNT(*) FROM stations')->fetchColumn() === 0, 'station ohne audit zurueckgerollt');
}
echo "audit coverage tests ok\n";
