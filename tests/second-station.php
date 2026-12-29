<?php
declare(strict_types=1);
// Verifikation Issue #15 (Rest-Slice): zweite Station Ende-zu-Ende ueber
// Stations- und Fall-Lib, ohne Migration/UI/Verhaltensaenderung.
// Belegt: Fallnummer mit neuem Kuerzel, getrennte Zaehler je Station,
// deaktivierte Station kein Aufnahmeziel ohne Zaehlerverbrauch,
// Kuerzel case-insensitiv 409, Schreiben nur Admin, Cross-Tenant 404.
require_once __DIR__ . '/../public/api/permissions-lib.php';
require_once __DIR__ . '/../public/api/stations-lib.php';
require_once __DIR__ . '/../public/api/cases-lib.php';
function assertTrue(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }
function expectStationError(callable $fn, int $status, string $code, string $m): void {
    try {
        $fn();
    } catch (HogcareStationException $e) {
        assertTrue($e->status === $status && $e->errorCode === $code, "$m (got {$e->status}/{$e->errorCode})");
        return;
    }
    assertTrue(false, "$m (no exception)");
}

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { echo "second station tests ok (sqlite skipped)\n"; exit(0); }
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys = ON');
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT, name TEXT)');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, display_name TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, role_key TEXT, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT, UNIQUE(tenant_id, id))');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT, PRIMARY KEY (membership_id, role_key))');
// code_upper + Unique-Key spiegeln Migration 013.
$db->exec('CREATE TABLE stations (id INTEGER PRIMARY KEY, tenant_id INTEGER, slug TEXT, name TEXT, code TEXT, code_upper TEXT GENERATED ALWAYS AS (UPPER(code)) STORED, is_active INTEGER NOT NULL DEFAULT 1, updated_at TEXT, UNIQUE(tenant_id, slug), UNIQUE(tenant_id, code), UNIQUE(tenant_id, code_upper), UNIQUE(tenant_id, id))');
$db->exec('CREATE TABLE cases (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, station_id INTEGER NOT NULL,
  intake_at TEXT NOT NULL, case_number_year INTEGER NOT NULL, case_number_seq INTEGER NOT NULL, case_number TEXT NOT NULL, animal_name TEXT,
  intake_reason TEXT, weight_grams INTEGER, sex TEXT, age_class TEXT, condition_notes TEXT, notes TEXT,
  created_by_membership_id INTEGER NOT NULL, idempotency_key TEXT,
  contact_payload_state INTEGER NOT NULL DEFAULT 0,
  UNIQUE(tenant_id, id), UNIQUE(station_id, case_number_year, case_number_seq),
  UNIQUE(tenant_id, case_number), UNIQUE(tenant_id, idempotency_key),
  FOREIGN KEY (tenant_id, station_id) REFERENCES stations(tenant_id, id),
  FOREIGN KEY (tenant_id, created_by_membership_id) REFERENCES tenant_memberships(tenant_id, id))');
$db->exec('CREATE TABLE case_finder_details (tenant_id INTEGER NOT NULL, case_id INTEGER PRIMARY KEY, finder_name TEXT NOT NULL,
  find_location TEXT NOT NULL, finder_contact TEXT, delivered_by TEXT,
  FOREIGN KEY (tenant_id, case_id) REFERENCES cases(tenant_id, id) ON DELETE CASCADE)');
$db->exec('CREATE TABLE case_contact_details (tenant_id INTEGER NOT NULL, case_id INTEGER PRIMARY KEY,
  name TEXT, street TEXT, postal_code TEXT, city TEXT, phone TEXT, mobile TEXT, email TEXT,
  relationship TEXT, note TEXT, intake_payload_hash TEXT,
  FOREIGN KEY (tenant_id, case_id) REFERENCES cases(tenant_id, id) ON DELETE CASCADE)');
$db->exec('CREATE TABLE audit_events (id INTEGER PRIMARY KEY, tenant_id INTEGER, actor_user_id INTEGER, action TEXT, event_type TEXT, entity_type TEXT, entity_id TEXT, metadata TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec('CREATE TABLE case_number_counters (tenant_id INTEGER NOT NULL, station_id INTEGER NOT NULL, year INTEGER NOT NULL,
  last_seq INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (tenant_id, station_id, year),
  FOREIGN KEY (tenant_id, station_id) REFERENCES stations(tenant_id, id))');
$db->exec("INSERT INTO tenants VALUES (1,'demo-ev','Demo e.V.'),(2,'anderer-ev','Anderer e.V.')");
$db->exec("INSERT INTO users VALUES
  (1,'admin@example.invalid','Admin',1),(2,'leitung@example.invalid','Leitung',1),
  (3,'personal@example.invalid','Personal',1),(4,'innen@example.invalid','Innen',1),
  (5,'aussen@example.invalid','Aussen',1),(6,'labor@example.invalid','Labor',1),
  (7,'tierarzt@example.invalid','Tierarzt',1),(8,'fremd@example.invalid','Fremd Admin',1)");
$db->exec("INSERT INTO tenant_memberships VALUES
  (1,1,1,'member',1,NULL,NULL),(2,1,2,'member',1,NULL,NULL),(3,1,3,'member',1,NULL,NULL),
  (4,1,4,'member',1,NULL,NULL),(5,1,5,'member',1,NULL,NULL),(6,1,6,'member',1,NULL,NULL),
  (7,1,7,'member',1,NULL,NULL),(8,2,8,'member',1,NULL,NULL)");
$db->exec("INSERT INTO membership_roles VALUES
  (1,'admin'),(2,'stationsleitung'),(3,'stationspersonal'),(4,'innenpaeppler'),
  (5,'aussenpaeppler'),(6,'labor'),(7,'tierarzt'),(8,'admin')");
$db->exec("INSERT INTO stations (id, tenant_id, slug, name, code, is_active) VALUES
  (1,1,'demo-station','Demo-Station','DEMO',1),(2,2,'fremd-station','Fremd-Station','FREMD',1)");

// Lesen: stations.view nur Admin/Stationsleitung/Stationspersonal;
// Paeppler, Labor und Tierarzt haben kein Leserecht (Endpunkt: 403).
foreach ([1, 2, 3] as $userId) {
    assertTrue(hogcare_can($db, $userId, 1, 'stations.view'), "user $userId can view stations");
}
foreach ([4, 5, 6, 7] as $userId) {
    assertTrue(!hogcare_can($db, $userId, 1, 'stations.view'), "user $userId cannot view stations");
    assertTrue(!hogcare_can($db, $userId, 1, 'stations.admin'), "user $userId cannot manage stations");
}
assertTrue(!hogcare_can($db, 8, 1, 'stations.view'), 'foreign admin cannot view stations cross-tenant');

// Schreiben nur Admin: Leitung und Personal scheitern am Write-Wrapper
// mit 403, ohne dass eine Station entsteht.
foreach ([[2, 2], [3, 3]] as [$membershipId, $userId]) {
    expectStationError(
        static fn() => hogcare_station_write($db, 1, $membershipId, $userId,
            static fn() => hogcare_station_create($db, 1, 'Zweite Demo-Station', 'ZWEI', $userId)),
        403, 'stations_admin_required', "membership $membershipId cannot create station");
}
assertTrue((int)$db->query('SELECT COUNT(*) FROM stations WHERE tenant_id = 1')->fetchColumn() === 1,
    'rejected writes created no station');

// Admin legt die zweite Station an; Kuerzel wird normalisiert.
$second = hogcare_station_write($db, 1, 1, 1,
    static fn() => hogcare_station_create($db, 1, 'Zweite Demo-Station', 'zwei', 1));
assertTrue($second['code'] === 'ZWEI' && $second['isActive'] === true, 'admin creates second station active');
$secondId = (int)$second['id'];

// Kuerzel case-insensitiv doppelt 409, ungueltig 422, jeweils ohne Anlage.
expectStationError(
    static fn() => hogcare_station_write($db, 1, 1, 1,
        static fn() => hogcare_station_create($db, 1, 'Dritte Demo-Station', 'Zwei', 1)),
    409, 'code_taken', 'duplicate code other casing 409');
expectStationError(
    static fn() => hogcare_station_write($db, 1, 1, 1,
        static fn() => hogcare_station_create($db, 1, 'Dritte Demo-Station', 'demo', 1)),
    409, 'code_taken', 'duplicate first-station code other casing 409');
expectStationError(
    static fn() => hogcare_station_write($db, 1, 1, 1,
        static fn() => hogcare_station_create($db, 1, 'Dritte Demo-Station', 'DE-MO', 1)),
    422, 'code_invalid', 'invalid code 422');
assertTrue((int)$db->query('SELECT COUNT(*) FROM stations WHERE tenant_id = 1')->fetchColumn() === 2,
    'rejected creates added no station');

// Aufnahme: Fallnummern je Station mit eigenem Kuerzel und Zaehler;
// die erste Station bleibt von der zweiten unberuehrt.
$mk = static function (string $key): array {
    [$errors, $values] = hogcare_cases_validate([
        'intakeAt' => '2026-12-27T10:00', 'finderName' => 'Demo Finder',
        'findLocation' => 'Demo-Ort', 'idempotencyKey' => $key,
    ]);
    assertTrue($errors === [], 'intake validates: ' . json_encode($errors));
    return $values;
};
$counter = static function (int $stationId) use ($db): int {
    $stmt = $db->prepare('SELECT last_seq FROM case_number_counters WHERE tenant_id = 1 AND station_id = ? AND year = 2026');
    $stmt->execute([$stationId]);
    $value = $stmt->fetchColumn();
    return $value === false ? 0 : (int)$value;
};
$firstCase = hogcare_cases_create($db, 1, 3, 1, $mk('second-station-0001'), 3);
assertTrue($firstCase['case']['case_number'] === '2026-DEMO-0001', 'first station first number');
$secondCase = hogcare_cases_create($db, 1, 3, $secondId, $mk('second-station-0002'), 3);
assertTrue($secondCase['case']['case_number'] === '2026-ZWEI-0001', 'second station number uses new code');
assertTrue($counter(1) === 1 && $counter($secondId) === 1, 'counters separate per station');
$secondCase2 = hogcare_cases_create($db, 1, 3, $secondId, $mk('second-station-0003'), 3);
assertTrue($secondCase2['case']['case_number'] === '2026-ZWEI-0002', 'second station counter advances');
assertTrue($counter(1) === 1, 'first station counter unchanged by second station intake');
$firstCase2 = hogcare_cases_create($db, 1, 3, 1, $mk('second-station-0004'), 3);
assertTrue($firstCase2['case']['case_number'] === '2026-DEMO-0002', 'first station continues gapless');

// Deaktivierte Station ist kein Aufnahmeziel (DomainException, vom
// Endpunkt als 404 beantwortet) und verbraucht keinen Zaehler.
$off = hogcare_station_write($db, 1, 1, 1,
    static fn() => hogcare_station_set_active($db, 1, $secondId, false, 1));
assertTrue($off['isActive'] === false, 'admin deactivates second station');
$casesBefore = (int)$db->query('SELECT COUNT(*) FROM cases')->fetchColumn();
try {
    hogcare_cases_create($db, 1, 3, $secondId, $mk('second-station-0005'), 3);
    assertTrue(false, 'inactive station must reject intake');
} catch (DomainException $e) {
    assertTrue($e->getMessage() === 'station_not_found', 'inactive station intake domain error (endpoint 404)');
}
assertTrue((int)$db->query('SELECT COUNT(*) FROM cases')->fetchColumn() === $casesBefore,
    'inactive station intake created no case');
assertTrue($counter($secondId) === 2, 'inactive station intake consumed no counter');
// Nach Reaktivierung geht es lueckenlos weiter (kein Zaehlersprung).
$on = hogcare_station_write($db, 1, 1, 1,
    static fn() => hogcare_station_set_active($db, 1, $secondId, true, 1));
assertTrue($on['isActive'] === true, 'admin reactivates second station');
$secondCase3 = hogcare_cases_create($db, 1, 3, $secondId, $mk('second-station-0006'), 3);
assertTrue($secondCase3['case']['case_number'] === '2026-ZWEI-0003', 'reactivated station continues gapless');

// Cross-Tenant: fremde Station ist ueberall 404, nie Existenzinfo.
try {
    hogcare_cases_create($db, 1, 3, 2, $mk('second-station-0007'), 3);
    assertTrue(false, 'foreign station must reject intake');
} catch (DomainException $e) {
    assertTrue($e->getMessage() === 'station_not_found', 'foreign station intake domain error (endpoint 404)');
}
expectStationError(
    static fn() => hogcare_station_write($db, 1, 1, 1,
        static fn() => hogcare_station_update($db, 1, 2, 'Gehackt', 'FREMD', false, 1)),
    404, 'station_not_found', 'cross-tenant update 404');
expectStationError(
    static fn() => hogcare_station_write($db, 1, 1, 1,
        static fn() => hogcare_station_set_active($db, 1, 2, false, 1)),
    404, 'station_not_found', 'cross-tenant deactivate 404');
assertTrue($db->query('SELECT name FROM stations WHERE id = 2')->fetchColumn() === 'Fremd-Station',
    'foreign station untouched');
assertTrue((int)$db->query('SELECT COUNT(*) FROM cases WHERE station_id = 2')->fetchColumn() === 0,
    'no case on foreign station');

// Letzte aktive Station kann nicht deaktiviert werden (409).
hogcare_station_write($db, 1, 1, 1,
    static fn() => hogcare_station_set_active($db, 1, 1, false, 1));
expectStationError(
    static fn() => hogcare_station_write($db, 1, 1, 1,
        static fn() => hogcare_station_set_active($db, 1, $secondId, false, 1)),
    409, 'last_active_station', 'last active station protected');
hogcare_station_write($db, 1, 1, 1,
    static fn() => hogcare_station_set_active($db, 1, 1, true, 1));
assertTrue((int)$db->query('SELECT COUNT(*) FROM stations WHERE tenant_id = 1 AND is_active = 1')->fetchColumn() === 2,
    'both stations active again, nothing deleted');

// Endpunkt-Ebene: cases.php bildet die DomainException der Lib
// (station_not_found bei deaktivierter/fremder Station) auf HTTP 404 ab.
// Fokussierte Source-Assertion im Bestand-Muster (tests/cases.php), damit
// eine Regression im Mapping diesen Test rot macht.
$casesEndpoint = (string)file_get_contents(__DIR__ . '/../public/api/cases.php');
$domainCatch = strpos($casesEndpoint, 'catch (DomainException $e)');
assertTrue($domainCatch !== false, 'cases endpoint catches DomainException');
$domainBlock = substr($casesEndpoint, (int)$domainCatch, 400);
assertTrue(str_contains($domainBlock,
    "hogcare_respond(['error' => 'Verein oder Station nicht gefunden.'], 404);"),
    'cases endpoint maps DomainException to 404');
assertTrue($domainCatch < strpos($casesEndpoint, 'catch (PDOException'),
    'DomainException mapping before PDO/Runtime mapping');
echo "second station tests ok\n";
