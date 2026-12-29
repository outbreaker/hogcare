<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/cases-lib.php';
require_once __DIR__ . '/../public/api/case-contacts-lib.php';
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
// Strukturierte Kontakt-/Ueberbringer-Angaben (#159): Validierung wie
// Kontaktperson, leer = keine Angabe, Legacy+strukturiert = Fehler.
[$errors, $values] = hogcare_cases_validate([
    'intakeAt' => '2026-12-23T10:00', 'finderName' => 'A', 'findLocation' => 'B',
    'idempotencyKey' => 'test-key-person',
    'finderContactDetails' => ['name' => 'Demo Kontakt', 'email' => 'kontakt@example.invalid'],
    'deliveredByDetails' => ['name' => ''],
]);
assertTrue($errors === [] && $values['finderContactDetails']['name'] === 'Demo Kontakt'
    && $values['deliveredByDetails'] === null, 'structured person validates, empty is none');
[$errors] = hogcare_cases_validate([
    'intakeAt' => '2026-12-23T10:00', 'finderName' => 'A', 'findLocation' => 'B',
    'idempotencyKey' => 'test-key-person',
    'finderContactDetails' => ['email' => 'keine-mail'],
    'deliveredByDetails' => ['name' => str_repeat('x', 191)],
]);
assertTrue(isset($errors['finderContactDetails.email'], $errors['deliveredByDetails.name']),
    'structured person field errors carry role prefix');
[$errors] = hogcare_cases_validate([
    'intakeAt' => '2026-12-23T10:00', 'finderName' => 'A', 'findLocation' => 'B',
    'idempotencyKey' => 'test-key-person', 'finderContact' => 'legacy@example.invalid',
    'finderContactDetails' => ['name' => 'Demo Kontakt'],
]);
assertTrue(isset($errors['finderContact']), 'legacy plus structured contact rejected');

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { echo "case tests ok (sqlite skipped)\n"; exit(0); }
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys = ON');
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT, name TEXT)');
$db->exec('CREATE TABLE stations (id INTEGER PRIMARY KEY, tenant_id INTEGER, slug TEXT, name TEXT, code TEXT, is_active INTEGER NOT NULL DEFAULT 1, UNIQUE(tenant_id, id))');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, display_name TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, role_key TEXT, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT, UNIQUE(tenant_id, id))');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT, PRIMARY KEY (membership_id, role_key))');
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
$db->exec('CREATE TABLE case_person_details (tenant_id INTEGER NOT NULL, case_id INTEGER NOT NULL,
  person_role TEXT NOT NULL, name TEXT, street TEXT, postal_code TEXT, city TEXT, phone TEXT,
  mobile TEXT, email TEXT, relationship TEXT, note TEXT, PRIMARY KEY (case_id, person_role),
  FOREIGN KEY (tenant_id, case_id) REFERENCES cases(tenant_id, id) ON DELETE CASCADE)');
$db->exec('CREATE TABLE audit_events (id INTEGER PRIMARY KEY, tenant_id INTEGER, actor_user_id INTEGER, action TEXT,
  event_type TEXT, entity_type TEXT, entity_id TEXT, metadata TEXT)');
$db->exec('CREATE TABLE case_number_counters (tenant_id INTEGER NOT NULL, station_id INTEGER NOT NULL, year INTEGER NOT NULL,
  last_seq INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (tenant_id, station_id, year),
  FOREIGN KEY (tenant_id, station_id) REFERENCES stations(tenant_id, id))');
$db->exec("INSERT INTO tenants VALUES (1,'demo-ev','Demo e.V.'),(2,'anderer','Anderer e.V.')");
$db->exec("INSERT INTO stations VALUES (1,1,'demo','Demo-Station','DEMO',1),(2,2,'fremd','Fremde Station','FREMD',1),(3,1,'zweite','Zweite Station','ZWEI',1),(4,1,'inaktiv','Inaktive Station','INAKTIV',0)");
$db->exec("INSERT INTO users VALUES (1,'a@example.invalid','A',1),(2,'b@example.invalid','B',1)");
$db->exec("INSERT INTO tenant_memberships VALUES (1,1,1,'member',1,NULL,NULL),(2,1,2,'member',1,NULL,NULL)");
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
assertTrue(hogcare_case_contact_get($db, 1, (int)$first['case']['id']) === null, 'blank intake stores no contact');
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
$contactInput = ['name' => 'Demo Kontakt', 'email' => 'kontakt@example.invalid'];
[$contactErrors, $contactValues] = hogcare_case_contact_validate($contactInput);
assertTrue($contactErrors === [], 'optional contact validates');
$contactAudit = [];
$contactAuditLog = static function (...$args) use (&$contactAudit): void { $contactAudit[] = $args; };
$otherStationPayload = $mk(['idempotencyKey' => 'test-key-0004']);
$otherStationPayload['contact'] = $contactValues;
$otherStation = hogcare_cases_create($db, 1, 1, 3, $otherStationPayload, 1, $contactAuditLog);
assertTrue($otherStation['case']['case_number'] === '2026-ZWEI-0001', 'station counter separate');
assertTrue(hogcare_case_contact_get($db, 1, (int)$otherStation['case']['id'])['name'] === 'Demo Kontakt',
    'contact saved with intake');
assertTrue((int)$db->query('SELECT contact_payload_state FROM cases WHERE id=' . (int)$otherStation['case']['id'])->fetchColumn() === 1,
    'intake with contact stores fingerprint state');
assertTrue(is_string($db->query('SELECT intake_payload_hash FROM case_contact_details WHERE case_id='
    . (int)$otherStation['case']['id'])->fetchColumn()), 'contact fingerprint stays in the contact PII table');
assertTrue(count($contactAudit) === 2 && $contactAudit[0][3] === 'case.created'
    && $contactAudit[1][3] === 'case.contact.created'
    && !str_contains(json_encode($contactAudit), 'kontakt@example.invalid'), 'case+contact create audit omits PII');
assertTrue(hogcare_cases_create($db, 1, 1, 3, $otherStationPayload)['replayed'],
    'contact included in intake idempotency replay');
try {
    $changedContactPayload = $mk(['idempotencyKey' => 'test-key-0004']);
    $changedContactPayload['contact'] = [
        'name' => 'Andere Person', 'street' => null, 'postalCode' => null, 'city' => null,
        'phone' => null, 'mobile' => null, 'email' => null, 'relationship' => null, 'note' => null,
    ];
    hogcare_cases_create($db, 1, 1, 3, $changedContactPayload);
    assertTrue(false, 'changed contact with same key must conflict');
} catch (RuntimeException $e) {
    assertTrue($e->getMessage() === 'idempotency_conflict', 'changed contact idempotency conflict');
}
$db->prepare('UPDATE case_contact_details SET name = ? WHERE tenant_id = ? AND case_id = ?')
    ->execute(['Geänderter Demo Kontakt', 1, (int)$otherStation['case']['id']]);
$db->prepare('UPDATE case_contact_details SET intake_payload_hash = NULL WHERE tenant_id = ? AND case_id = ?')
    ->execute([1, (int)$otherStation['case']['id']]);
$db->prepare('UPDATE cases SET contact_payload_state = 2 WHERE tenant_id = ? AND id = ?')
    ->execute([1, (int)$otherStation['case']['id']]);
try {
    hogcare_cases_create($db, 1, 1, 3, $otherStationPayload);
    assertTrue(false, 'replay after a contact edit must not restore the intake contact');
} catch (RuntimeException $e) {
    assertTrue($e->getMessage() === 'idempotency_conflict', 'contact edit invalidates intake replay');
}
// Strukturierte Kontakt-/Ueberbringer-Angaben (#159) mit Aufnahme,
// Replay identisch, geaendert Konflikt, Audit ohne PII, DTO nur Finder.
$personAudit = [];
$personAuditLog = static function (...$args) use (&$personAudit): void { $personAudit[] = $args; };
$personPayload = $mk(['idempotencyKey' => 'test-key-person1', 'finderContact' => '']);
[, $personPayload] = hogcare_cases_validate([
    'intakeAt' => '2026-12-23T21:30', 'finderName' => 'Demo Finder', 'findLocation' => 'Demo-Ort',
    'idempotencyKey' => 'test-key-person1',
    'finderContactDetails' => ['name' => 'Demo Kontakt', 'email' => 'kontakt@example.invalid'],
    'deliveredByDetails' => ['name' => 'Demo Ueberbringer', 'phone' => '01234 567890'],
]);
$personCase = hogcare_cases_create($db, 1, 1, 3, $personPayload, 1, $personAuditLog);
$persons = hogcare_case_person_get_all($db, 1, (int)$personCase['case']['id']);
assertTrue($persons['finder_contact']['email'] === 'kontakt@example.invalid'
    && $persons['delivered_by']['name'] === 'Demo Ueberbringer', 'structured persons saved with intake');
assertTrue(hogcare_case_person_get_all($db, 2, (int)$personCase['case']['id'])
    === ['finder_contact' => null, 'delivered_by' => null], 'structured persons tenant-scoped');
assertTrue(count($personAudit) === 3
    && $personAudit[1][3] === 'case.finder_contact.created'
    && $personAudit[2][3] === 'case.delivered_by.created'
    && !str_contains(json_encode($personAudit), 'kontakt@example.invalid'),
    'person create audit omits PII');
assertTrue(hogcare_cases_create($db, 1, 1, 3, $personPayload)['replayed'],
    'structured persons included in intake replay');
[, $changedPersonPayload] = hogcare_cases_validate([
    'intakeAt' => '2026-12-23T21:30', 'finderName' => 'Demo Finder', 'findLocation' => 'Demo-Ort',
    'idempotencyKey' => 'test-key-person1',
    'finderContactDetails' => ['name' => 'Andere Person'],
]);
try {
    hogcare_cases_create($db, 1, 1, 3, $changedPersonPayload);
    assertTrue(false, 'changed structured person with same key must conflict');
} catch (RuntimeException $e) {
    assertTrue($e->getMessage() === 'idempotency_conflict', 'changed structured person conflict');
}
// Race: Unique-Verletzung erst NACH der Personen-Schleife (hier ueber
// den Kontakt-Audit simuliert). Der parallele Gewinner ist dann schon
// committet; der Catch-Pfad muss ihn ueber den Idempotency-Key als
// Replay finden. Regression: die Personen-Schleife ueberschrieb $key
// mit 'deliveredByDetails', der Lookup lief ins Leere (Konflikt).
[, $racePayload] = hogcare_cases_validate([
    'intakeAt' => '2026-12-23T21:30', 'finderName' => 'Demo Finder', 'findLocation' => 'Demo-Ort',
    'idempotencyKey' => 'test-key-race1',
    'finderContactDetails' => ['name' => 'Demo Kontakt', 'email' => 'kontakt@example.invalid'],
    'deliveredByDetails' => ['name' => 'Demo Ueberbringer', 'phone' => '01234 567890'],
]);
$racePayload['contact'] = $contactValues;
$raceWinnerId = null;
$raceAuditLog = static function ($db, $tenantId, $userId, $action, $entity, $entityId, $meta)
    use (&$raceWinnerId, $racePayload, $contactValues): void {
    if ($action !== 'case.contact.created' || $raceWinnerId !== null) { return; }
    // Verlierer-Transaktion ist in der echten Race zurueckgerollt und
    // der Gewinner committet; das hier nachstellen, dann die echte
    // Unique-Verletzung des Verlierers ausloesen.
    $db->commit();
    $db->prepare('DELETE FROM cases WHERE tenant_id = 1 AND id = ?')->execute([(int)$entityId]);
    $db->prepare(
        'INSERT INTO cases (tenant_id, station_id, intake_at, case_number_year, case_number_seq,
            case_number, created_by_membership_id, idempotency_key, contact_payload_state)
         VALUES (1, 3, ?, 2026, 900, ?, 1, ?, 1)'
    )->execute(['2026-12-23 21:30:00', '2026-ZWEI-0900', 'test-key-race1']);
    $raceWinnerId = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO case_finder_details (tenant_id, case_id, finder_name, find_location)
        VALUES (1, ?, ?, ?)')->execute([$raceWinnerId, 'Demo Finder', 'Demo-Ort']);
    hogcare_case_person_insert($db, 1, $raceWinnerId, 'finder_contact', $racePayload['finderContactDetails']);
    hogcare_case_person_insert($db, 1, $raceWinnerId, 'delivered_by', $racePayload['deliveredByDetails']);
    $db->prepare(
        'INSERT INTO case_contact_details
            (tenant_id, case_id, name, email, intake_payload_hash) VALUES (1, ?, ?, ?, ?)'
    )->execute([$raceWinnerId, $contactValues['name'], $contactValues['email'],
        hogcare_case_contact_fingerprint($contactValues)]);
    $db->prepare('INSERT INTO cases (tenant_id, station_id, intake_at, case_number_year,
        case_number_seq, case_number, created_by_membership_id, idempotency_key)
        VALUES (1, 3, ?, 2026, 901, ?, 1, ?)')
        ->execute(['2026-12-23 21:30:00', '2026-ZWEI-0901', 'test-key-race1']);
};
$raceResult = hogcare_cases_create($db, 1, 1, 3, $racePayload, 1, $raceAuditLog);
assertTrue($raceWinnerId !== null && $raceResult['replayed']
    && (int)$raceResult['case']['id'] === $raceWinnerId,
    'unique violation after person loop replays winner via idempotency key');
assertTrue((int)$db->query("SELECT COUNT(*) FROM cases WHERE idempotency_key = 'test-key-race1'")->fetchColumn() === 1,
    'race created no duplicate case');
$personFinder = hogcare_cases_finder($db, 1, (int)$personCase['case']['id'], ['stationspersonal']);
$personDto = hogcare_cases_dto($personCase['case'], $personFinder, null, $persons);
assertTrue($personDto['finder']['contactDetails']['name'] === 'Demo Kontakt'
    && $personDto['finder']['contact'] === null, 'dto carries structured contact, legacy null');
assertTrue(!str_contains(json_encode(hogcare_cases_dto($personCase['case'], null)), 'Demo Kontakt'),
    'no structured person PII without finder');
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
assertTrue((int)$db->query('SELECT COUNT(*) FROM cases')->fetchColumn() === 7, 'no case for foreign/inactive station');
// Replay eines bereits angelegten Falls bleibt auch nach Deaktivierung
// seiner Station die Antwort (kein neuer Fall, keine Seq verbraucht).
$db->exec('UPDATE stations SET is_active = 0 WHERE id = 1');
$replayInactive = hogcare_cases_create($db, 1, 1, 1, $mk());
assertTrue($replayInactive['replayed'] && (int)$replayInactive['case']['id'] === (int)$first['case']['id'], 'replay after deactivation returns existing case');
assertTrue((int)$db->query('SELECT COUNT(*) FROM cases')->fetchColumn() === 7, 'replay after deactivation created no case');
assertTrue((int)$db->query('SELECT COUNT(*) FROM case_finder_details')->fetchColumn() === 7, 'finder rows separate');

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
assertTrue(str_contains($endpoint, "if (\$e->getMessage() === 'cases_forbidden')")
    && str_contains($endpoint, "hogcare_respond(['error' => 'Sie dürfen keine Fälle aufnehmen.'], 403);"),
    'transactional actor revocation uses permission response, not conflict');
assertTrue(str_contains($endpoint, "'idempotency_conflict'")
    && str_contains($endpoint, 'Es wurde kein neuer Fall angelegt.')
    && !str_contains($endpoint, 'legen Sie den Fall bei Bedarf neu an'),
    'idempotency conflict prevents accidental duplicate case creation');
$app = (string)file_get_contents(__DIR__ . '/../src/App.tsx');
assertTrue(str_contains($app, "berlinDateTimeInput") && str_contains($app, "from './date-time'"), 'intake default in Europe/Berlin');
assertTrue(str_contains($app, 'tenant.stations.filter(s => s.isActive !== false)') && str_contains($app, '{activeStations.map'), 'intake selector only active stations');
$lib = (string)file_get_contents(__DIR__ . '/../public/api/cases-lib.php');
// Copilot-Regression: kein Legacy-role_key als 3. Argument (nach #84 ist der
// 3. Parameter bool $forUpdate, strict_types wuerde einen TypeError werfen).
assertTrue(str_contains($lib, "hogcare_membership_roles(\$db, (int)\$row['id'])") && !str_contains($lib, 'm.role_key'), 'membership roles without legacy role_key argument');
$css = (string)file_get_contents(__DIR__ . '/../src/styles.css');
assertTrue(strpos($css, '.intake-form{max-width:none') < strpos($css, '@media(max-width:640px)'), 'intake base rule before mobile override');
echo "case tests ok\n";
