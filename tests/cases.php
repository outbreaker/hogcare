<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/cases-lib.php';
function assertTrue(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }

// Rechte-Matrix #22: nur Station/Admin legt an und sieht Finder-Daten.
foreach (['admin', 'stationsleitung', 'stationspersonal'] as $role) {
    assertTrue(hogcare_role_can($role, 'cases.create'), "$role create");
    assertTrue(hogcare_role_can($role, 'finder.view'), "$role finder");
}
foreach (['labor', 'innenpaeppler', 'aussenpaeppler', 'tierarzt'] as $role) {
    assertTrue(!hogcare_role_can($role, 'cases.create'), "$role no create");
    assertTrue(!hogcare_role_can($role, 'finder.view'), "$role no finder");
}
assertTrue(hogcare_cases_roles_can(['labor', 'stationspersonal'], 'cases.create'), 'multi-role union create');
assertTrue(hogcare_cases_format_number(2026, 'DEMO', 1) === '2026-DEMO-0001', 'number format');
assertTrue(hogcare_cases_format_number(2026, 'DEMO', 12345) === '2026-DEMO-12345', 'number grows past padding');

// Validierung: Pflichtfelder, optionale leer -> null, Gewicht, Datum.
[$errors, $values] = hogcare_cases_validate([]);
assertTrue(isset($errors['intakeAt'], $errors['finderName'], $errors['findLocation']), 'required fields');
[$errors, $values] = hogcare_cases_validate([
    'intakeAt' => '2026-12-23T21:30', 'finderName' => ' Demo Finder ',
    'findLocation' => 'Demo-Ort', 'finderContact' => '', 'weightGrams' => '450', 'idempotencyKey' => 'test-key-valid',
]);
assertTrue($errors === [], 'valid intake: ' . json_encode($errors));
assertTrue($values['finderName'] === 'Demo Finder' && $values['finderContact'] === null, 'trim + optional null');
assertTrue($values['weightGrams'] === 450 && $values['intakeYear'] === 2026, 'weight + year');
assertTrue($values['intakeAt'] === '2026-12-23 21:30:00', 'intake normalized');
foreach (['2026-02-30T10:00', '2026-12-23T24:00', '23.12.2026', ''] as $bad) {
    [$errors] = hogcare_cases_validate(['intakeAt' => $bad, 'finderName' => 'A', 'findLocation' => 'B']);
    assertTrue(isset($errors['intakeAt']), "bad date $bad");
}
foreach ([0, -5, 'abc', '1,5', 100001] as $bad) {
    [$errors] = hogcare_cases_validate([
        'intakeAt' => '2026-12-23T10:00', 'finderName' => 'A', 'findLocation' => 'B', 'weightGrams' => $bad,
    ]);
    assertTrue(isset($errors['weightGrams']), 'bad weight ' . var_export($bad, true));
}
[$errors] = hogcare_cases_validate([
    'intakeAt' => '2026-12-23T10:00', 'finderName' => str_repeat('a', 191), 'findLocation' => 'B',
    'idempotencyKey' => 'kurz',
]);
assertTrue(isset($errors['finderName'], $errors['idempotencyKey']), 'length + key format');

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { echo "case tests ok (sqlite skipped)\n"; exit(0); }
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys = ON');
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT, name TEXT)');
$db->exec('CREATE TABLE stations (id INTEGER PRIMARY KEY, tenant_id INTEGER, slug TEXT, name TEXT, code TEXT, is_active INTEGER NOT NULL DEFAULT 1, UNIQUE(tenant_id, id))');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, display_name TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, role_key TEXT, is_active INTEGER, UNIQUE(tenant_id, id))');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT, PRIMARY KEY (membership_id, role_key))');
$db->exec('CREATE TABLE cases (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, station_id INTEGER NOT NULL,
  intake_at TEXT NOT NULL, case_number_year INTEGER NOT NULL, case_number_seq INTEGER NOT NULL, case_number TEXT NOT NULL,
  intake_reason TEXT, weight_grams INTEGER, sex TEXT, age_class TEXT, condition_notes TEXT, notes TEXT,
  created_by_membership_id INTEGER NOT NULL, idempotency_key TEXT,
  UNIQUE(tenant_id, id), UNIQUE(station_id, case_number_year, case_number_seq),
  UNIQUE(tenant_id, case_number), UNIQUE(tenant_id, idempotency_key),
  FOREIGN KEY (tenant_id, station_id) REFERENCES stations(tenant_id, id),
  FOREIGN KEY (tenant_id, created_by_membership_id) REFERENCES tenant_memberships(tenant_id, id))');
$db->exec('CREATE TABLE case_finder_details (tenant_id INTEGER NOT NULL, case_id INTEGER PRIMARY KEY, finder_name TEXT NOT NULL,
  find_location TEXT NOT NULL, finder_contact TEXT, delivered_by TEXT,
  FOREIGN KEY (tenant_id, case_id) REFERENCES cases(tenant_id, id) ON DELETE CASCADE)');
$db->exec('CREATE TABLE case_number_counters (tenant_id INTEGER NOT NULL, station_id INTEGER NOT NULL, year INTEGER NOT NULL,
  last_seq INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (tenant_id, station_id, year),
  FOREIGN KEY (tenant_id, station_id) REFERENCES stations(tenant_id, id))');
$db->exec("INSERT INTO tenants VALUES (1,'demo-ev','Demo e.V.'),(2,'anderer','Anderer e.V.')");
$db->exec("INSERT INTO stations VALUES (1,1,'demo','Demo-Station','DEMO',1),(2,2,'fremd','Fremde Station','FREMD',1),(3,1,'zweite','Zweite Station','ZWEI',1),(4,1,'inaktiv','Inaktive Station','INAKTIV',0)");
$db->exec("INSERT INTO users VALUES (1,'a@example.invalid','A',1),(2,'b@example.invalid','B',1)");
$db->exec("INSERT INTO tenant_memberships VALUES (1,1,1,'member',1),(2,1,2,'member',1)");
$db->exec("INSERT INTO membership_roles VALUES (1,'stationspersonal'),(2,'labor')");

$membership = hogcare_cases_membership($db, 1, 1);
assertTrue($membership !== null && $membership['id'] === 1, 'membership loaded');
assertTrue(hogcare_cases_membership($db, 1, 2) === null, 'foreign tenant no membership');
$db->exec('UPDATE tenant_memberships SET is_active = 0 WHERE id = 2');
assertTrue(hogcare_cases_membership($db, 2, 1) === null, 'inactive membership rejected');
assertTrue(hogcare_cases_station($db, 1, 2) === null, 'foreign station hidden');
assertTrue(hogcare_cases_station($db, 1, 4) === null, 'inactive station not a case target');

$mk = static function (array $over = []): array {
    [, $values] = hogcare_cases_validate(array_merge([
        'intakeAt' => '2026-12-23T21:30', 'finderName' => 'Demo Finder', 'findLocation' => 'Demo-Ort',
        'finderContact' => 'demo@example.invalid', 'idempotencyKey' => 'test-key-0001',
    ], $over));
    return $values;
};
$first = hogcare_cases_create($db, 1, 1, 1, $mk());
assertTrue(!$first['replayed'] && $first['case']['case_number'] === '2026-DEMO-0001', 'first seq is 1');
$replay = hogcare_cases_create($db, 1, 1, 1, $mk());
assertTrue($replay['replayed'] && (int)$replay['case']['id'] === (int)$first['case']['id'], 'idempotent replay same case');
$second = hogcare_cases_create($db, 1, 1, 1, $mk(['idempotencyKey' => 'test-key-0002']));
assertTrue($second['case']['case_number'] === '2026-DEMO-0002', 'replay consumed no seq');
// Gleicher Key + geaenderte Payload/Station: Konflikt (Endpunkt: 409),
// kein zweiter Fall und keine Seq verbraucht. Identisch bleibt Replay.
foreach ([
    'finder' => [1, $mk(['finderName' => 'Anderer Finder'])],
    'fundort' => [1, $mk(['findLocation' => 'Anderer Ort'])],
    'station' => [3, $mk()],
    'gewicht' => [1, $mk(['weightGrams' => '450'])],
] as $label => [$stationId, $changed]) {
    try {
        hogcare_cases_create($db, 1, 1, $stationId, $changed);
        assertTrue(false, "changed $label with same key must conflict");
    } catch (RuntimeException $e) {
        assertTrue($e->getMessage() === 'idempotency_conflict', "changed $label conflict code");
    }
}
assertTrue((int)$db->query('SELECT COUNT(*) FROM cases')->fetchColumn() === 2, 'conflict created no case');
$third = hogcare_cases_create($db, 1, 1, 1, $mk(['idempotencyKey' => 'test-key-0006']));
assertTrue($third['case']['case_number'] === '2026-DEMO-0003', 'conflict consumed no seq');
$nextYear = hogcare_cases_create($db, 1, 1, 1, $mk(['intakeAt' => '2027-01-01T00:30', 'idempotencyKey' => 'test-key-0003']));
assertTrue($nextYear['case']['case_number'] === '2027-DEMO-0001', 'year counter restarts');
$otherStation = hogcare_cases_create($db, 1, 1, 3, $mk(['idempotencyKey' => 'test-key-0004']));
assertTrue($otherStation['case']['case_number'] === '2026-ZWEI-0001', 'station counter separate');
try {
    hogcare_cases_create($db, 1, 1, 2, $mk(['idempotencyKey' => 'test-key-0005']));
    assertTrue(false, 'foreign station must throw');
} catch (DomainException $e) {
    assertTrue($e->getMessage() === 'station_not_found', 'foreign station domain error');
}
try {
    hogcare_cases_create($db, 1, 1, 4, $mk(['idempotencyKey' => 'test-key-0007']));
    assertTrue(false, 'inactive station must throw');
} catch (DomainException $e) {
    assertTrue($e->getMessage() === 'station_not_found', 'inactive station domain error');
}
assertTrue((int)$db->query('SELECT COUNT(*) FROM cases')->fetchColumn() === 5, 'no case for foreign/inactive station');
// Replay eines bereits angelegten Falls bleibt auch nach Deaktivierung
// seiner Station die Antwort (kein neuer Fall, keine Seq verbraucht).
$db->exec('UPDATE stations SET is_active = 0 WHERE id = 3');
$replayInactive = hogcare_cases_create($db, 1, 1, 3, $mk(['idempotencyKey' => 'test-key-0004']));
assertTrue($replayInactive['replayed'] && (int)$replayInactive['case']['id'] === (int)$otherStation['case']['id'], 'replay after deactivation returns existing case');
assertTrue((int)$db->query('SELECT COUNT(*) FROM cases')->fetchColumn() === 5, 'replay after deactivation created no case');
assertTrue((int)$db->query('SELECT COUNT(*) FROM case_finder_details')->fetchColumn() === 5, 'finder rows separate');

// DTO: ohne finder.view keine Finder-Felder (Labor-Pfad), mit schon.
$dtoNoFinder = hogcare_cases_dto($first['case'], null);
assertTrue(!array_key_exists('finder', $dtoNoFinder), 'dto without finder fields');
assertTrue(!str_contains(json_encode($dtoNoFinder), 'Demo Finder'), 'no finder PII in dto');
$finder = hogcare_cases_finder($db, 1, (int)$first['case']['id'], ['stationspersonal']);
assertTrue(hogcare_cases_finder($db, 1, (int)$first['case']['id'], ['labor']) === null, 'finder helper blocks labor');
$dto = hogcare_cases_dto($first['case'], $finder);
assertTrue($dto['finder']['name'] === 'Demo Finder' && $dto['caseNumber'] === '2026-DEMO-0001', 'dto with finder');
assertTrue(hogcare_cases_finder($db, 2, (int)$first['case']['id'], ['stationspersonal']) === null, 'finder tenant-scoped');
// Copilot-Regressionen: PDO vor Runtime (500 statt 409), Berlin-Default,
// mobiles Intake-Layout nach der Basisregel.
$endpoint = (string)file_get_contents(__DIR__ . '/../public/api/cases.php');
assertTrue(strpos($endpoint, 'catch (PDOException') < strpos($endpoint, 'catch (RuntimeException'), 'PDOException caught before RuntimeException');
assertTrue(str_contains($endpoint, "'idempotency_conflict'") && str_contains($endpoint, 'anderen Angaben gespeichert'), 'idempotency conflict maps to 409 message');
$app = (string)file_get_contents(__DIR__ . '/../src/App.tsx');
assertTrue(str_contains($app, "timeZone: 'Europe/Berlin'"), 'intake default in Europe/Berlin');
assertTrue(str_contains($app, 'tenant.stations.filter(s => s.isActive !== false)') && str_contains($app, '{activeStations.map'), 'intake selector only active stations');
$lib = (string)file_get_contents(__DIR__ . '/../public/api/cases-lib.php');
// Copilot-Regression: kein Legacy-role_key als 3. Argument (nach #84 ist der
// 3. Parameter bool $forUpdate, strict_types wuerde einen TypeError werfen).
assertTrue(str_contains($lib, "hogcare_membership_roles(\$db, (int)\$row['id'])") && !str_contains($lib, 'm.role_key'), 'membership roles without legacy role_key argument');
$css = (string)file_get_contents(__DIR__ . '/../src/styles.css');
assertTrue(strpos($css, '.intake-form{max-width:none') < strpos($css, '@media(max-width:640px)'), 'intake base rule before mobile override');
echo "case tests ok\n";
