<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/shifts-lib.php';

function assertTrue(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
}
function assertShiftError(callable $callback, int $status, string $code, string $message): void {
    try {
        $callback();
    } catch (HogcareShiftException $e) {
        assertTrue($e->status === $status && $e->errorCode === $code, "$message ({$e->status}/{$e->errorCode})");
        return;
    }
    assertTrue(false, "$message (no exception)");
}
function assertShiftErrorContains(callable $callback, int $status, string $code, array $needles, string $message): void {
    try {
        $callback();
    } catch (HogcareShiftException $e) {
        assertTrue($e->status === $status && $e->errorCode === $code, "$message ({$e->status}/{$e->errorCode})");
        foreach ($needles as $needle) {
            assertTrue(str_contains($e->getMessage(), $needle),
                "$message (Meldung ohne '$needle': {$e->getMessage()})");
        }
        return;
    }
    assertTrue(false, "$message (no exception)");
}

assertTrue(hogcare_role_can('stationsleitung', 'shifts.manage'), 'Stationsleitung kann verwalten');
assertTrue(hogcare_role_can('stationsleitung', 'shifts.assign'), 'Stationsleitung kann zuteilen');
// Bedarf (#211) nur Stationsleitung (Admin via *), kein Personal.
assertTrue(hogcare_role_can('stationsleitung', 'shifts.demand'), 'Stationsleitung kann Bedarf festlegen');
assertTrue(hogcare_role_can('admin', 'shifts.demand'), 'Admin kann Bedarf festlegen');
assertTrue(!hogcare_role_can('stationspersonal', 'shifts.demand'), 'Stationspersonal ohne shifts.demand');
// Sichtbar fuer alle Rollen, editierbar nur Admin/Stationsleitung/
// Stationspersonal (Entscheidung 29.12.).
foreach (['shifts.manage', 'shifts.assign', 'shifts.participate'] as $permission) {
    assertTrue(hogcare_role_can('stationspersonal', $permission), "Stationspersonal kann $permission");
}
foreach (['innenpaeppler', 'aussenpaeppler', 'labor', 'tierarzt'] as $role) {
    assertTrue(hogcare_role_can($role, 'shifts.view'), "$role sieht Schichten");
    foreach (['shifts.manage', 'shifts.assign', 'shifts.participate', 'shifts.demand'] as $permission) {
        assertTrue(!hogcare_role_can($role, $permission), "$role ohne $permission");
    }
}

// Zeitumstellung (DST): Intervall in Epoch-Minuten aus Berliner
// Wandzeit, gleiche Konvention wie Frontend absMinutes.
[$dstStart, $dstEnd] = hogcare_shift_interval_minutes('2026-10-25', '00:00', '04:00');
assertTrue($dstEnd - $dstStart === 5 * 60, 'Herbsttag Fenster 00-04 = 5 Stunden');
[$dstStart, $dstEnd] = hogcare_shift_interval_minutes('2026-03-29', '00:00', '04:00');
assertTrue($dstEnd - $dstStart === 3 * 60, 'Fruehjahrstag Fenster 00-04 = 3 Stunden');
[$dstStart] = hogcare_shift_interval_minutes('2026-10-25', '02:30', '03:30');
assertTrue($dstStart * 60 === 1792891800, 'doppelte Stunde als Winterzeit');
[$dstStart, $dstEnd] = hogcare_shift_interval_minutes('2026-03-28', '22:00', '06:00');
assertTrue($dstEnd - $dstStart === 7 * 60, 'Uebernacht in Sommerzeit 7 Stunden');
assertTrue(hogcare_shift_is_past(
    ['shift_date' => '2026-03-29', 'starts_at' => '02:30:00', 'ends_at' => '03:30:00'],
    new DateTimeImmutable('2026-03-29 04:00', new DateTimeZone('Europe/Berlin'))
), 'nicht existierender Beginn macht Schicht nicht +1 Tag');
// Template-Ueberschneidung an Umstellungssonntagen: Wandzeiten
// sehen frei aus, wirksame Zeitpunkte kollidieren (Fruehjahr:
// Uebernacht-Ende 02:30 wird wirksam 03:30).
$dstTemplate = static fn(int $weekday, string $startsAt, string $endsAt): array => [
    'weekday' => $weekday, 'startsAt' => $startsAt, 'endsAt' => $endsAt,
];
assertShiftErrorContains(
    fn() => hogcare_shift_demand_assert_template_week_free([
        $dstTemplate(6, '23:00', '02:30'),
        $dstTemplate(7, '03:00', '04:00'),
    ], 'Demo-Station'),
    422, 'demand_overlap',
    ['Template Sonntag 03:00–04:00 Uhr',
     'kollidiert mit Template Samstag 23:00–02:30 Uhr'],
    'Fruehjahrs-Spill Sa->So als Template-Ueberschneidung abgelehnt'
);
// Anschlusszeiten an der Umstellung bleiben frei: Sa 23:00-
// So 02:00 endet im Fruehjahr wirksam 03:00, So 01:30-02:30
// endet im Herbst an der Winterzeit 02:30.
hogcare_shift_demand_assert_template_week_free([
    $dstTemplate(6, '23:00', '02:00'),
    $dstTemplate(7, '03:00', '04:00'),
]);
hogcare_shift_demand_assert_template_week_free([
    $dstTemplate(7, '01:30', '02:30'),
    $dstTemplate(7, '02:30', '03:30'),
]);
assertTrue(true, 'DST-Anschlusszeiten als Template erlaubt');

// Nur echte gemeinsame Starttage kollidieren: Sommer-Fenster ohne
// Umstellungssonntag und Zeitraum-Ueberschneidung nur an einem
// anderen Wochentag sind frei, Spill ueber die Periodengrenze
// (Sa nur Samstag, So nur Sonntag) kollidiert dagegen.
$datedTemplate = static fn(int $weekday, string $startsAt, string $endsAt,
    ?string $startsOn, ?string $endsOn): array => [
    'weekday' => $weekday, 'startsAt' => $startsAt, 'endsAt' => $endsAt,
    'startsOn' => $startsOn, 'endsOn' => $endsOn,
];
hogcare_shift_demand_assert_template_week_free([
    $datedTemplate(6, '23:00', '02:30', '2026-06-01', '2026-08-31'),
    $datedTemplate(7, '03:00', '04:00', '2026-06-01', '2026-08-31'),
]);
hogcare_shift_demand_assert_template_week_free([
    $datedTemplate(1, '08:00', '12:00', '2026-01-05', '2026-01-06'),
    $datedTemplate(1, '08:00', '12:00', '2026-01-06', '2026-01-12'),
]);
hogcare_shift_demand_assert_template_week_free([
    $datedTemplate(7, '02:30', '03:00', '2026-03-29', '2026-03-29'),
    $datedTemplate(7, '02:45', '04:00', '2026-03-29', '2026-03-29'),
]);
assertTrue(true, 'Sommer/kein gemeinsamer Wochentag/leeres DST-Fenster frei');
assertShiftError(
    fn() => hogcare_shift_demand_assert_template_week_free([
        $datedTemplate(6, '23:00', '02:30', '2026-03-28', '2026-03-28'),
        $datedTemplate(7, '03:00', '04:00', '2026-03-29', '2026-03-29'),
    ]),
    422, 'demand_overlap',
    'Spill ueber Periodengrenze am Umstellungssonntag abgelehnt'
);
assertShiftError(
    fn() => hogcare_shift_demand_assert_template_week_free([
        $datedTemplate(6, '22:00', '02:00', '2026-06-06', '2026-06-06'),
        $datedTemplate(7, '01:00', '03:00', '2026-06-07', '2026-06-07'),
    ]),
    422, 'demand_overlap', 'Spill ueber Periodengrenze ohne DST abgelehnt'
);
// Nie wirksame Fenster und Limit nur gleichzeitig wirksam.
assertTrue(!hogcare_shift_demand_template_has_occurrence(
    $datedTemplate(5, '08:00', '12:00', '2026-12-30', '2026-12-30')),
    'Freitag-Fenster nur Mittwoch nie wirksam');
assertTrue(!hogcare_shift_demand_template_has_occurrence(
    $datedTemplate(7, '02:30', '03:00', '2026-03-29', '2026-03-29')),
    'leeres Fenster nur am Umstellungssonntag nie wirksam');
$sequentialWednesdays = [];
for ($index = 0; $index < 12; $index++) {
    $date = date('Y-m-d', strtotime('2026-01-07') + $index * 7 * 86400);
    $sequentialWednesdays[] = $datedTemplate(3, '08:00', '12:00', $date, $date);
}
assertTrue(hogcare_shift_demand_template_max_simultaneous(
    $datedTemplate(3, '13:00', '14:00', '2026-01-01', '2026-12-31'),
    $sequentialWednesdays) === 2,
    'nacheinander abgelaufene Fenster zaehlen nicht gleichzeitig');

$valid = [
    'stationId' => 1, 'date' => date('Y-m-d', time() + 86400),
    'label' => 'Frühschicht', 'startsAt' => '08:00', 'endsAt' => '12:00', 'capacity' => 1,
];
foreach ([
    [['date' => '2026-02-30'], 'date_invalid'],
    [['startsAt' => '25:00'], 'time_invalid'],
    [['startsAt' => '08:00', 'endsAt' => '08:00'], 'time_invalid'],
    [['capacity' => 0], 'capacity_invalid'],
    [['capacity' => 2], 'capacity_invalid'],
    [['capacity' => 501], 'capacity_invalid'],
    [['notes' => str_repeat('x', 501)], 'notes_invalid'],
] as [$changes, $code]) {
    assertShiftError(
        fn() => hogcare_shift_validate_slot(array_merge($valid, $changes)),
        422,
        $code,
        "invalid slot " . $code
    );
}
$normalized = hogcare_shift_validate_slot(array_merge($valid, ['notes' => '  Übergabe  ']));
assertTrue($normalized['label'] === 'Schicht' && $normalized['notes'] === 'Übergabe', 'label intern Schicht, notes getrimmt');
assertTrue(hogcare_shift_validate_slot($valid)['notes'] === null, 'notes optional');
// Bearbeiten behaelt die bestehende Bezeichnung, Anlegen fest 'Schicht'.
assertTrue(
    hogcare_shift_validate_slot($valid, 'Demo-Schicht')['label'] === 'Demo-Schicht',
    'bestehende Bezeichnung bleibt beim Bearbeiten erhalten'
);
assertTrue(
    hogcare_shift_validate_slot($valid, '  ')['label'] === 'Schicht',
    'leere bestehende Bezeichnung faellt auf Schicht zurueck'
);

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "shift tests ok (sqlite skipped)\n";
    exit(0);
}
$db = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec('PRAGMA foreign_keys = ON');
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, name TEXT)');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, display_name TEXT NOT NULL, is_active INTEGER NOT NULL)');
$db->exec('CREATE TABLE tenant_memberships (
    id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, user_id INTEGER NOT NULL,
    is_active INTEGER NOT NULL, UNIQUE (tenant_id, id),
    FOREIGN KEY (tenant_id) REFERENCES tenants(id),
    FOREIGN KEY (user_id) REFERENCES users(id)
)');
$db->exec('CREATE TABLE membership_roles (
    membership_id INTEGER NOT NULL, role_key TEXT NOT NULL,
    PRIMARY KEY (membership_id, role_key),
    FOREIGN KEY (membership_id) REFERENCES tenant_memberships(id)
)');
$db->exec('CREATE TABLE stations (
    id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, name TEXT NOT NULL, is_active INTEGER NOT NULL,
    UNIQUE (tenant_id, id), FOREIGN KEY (tenant_id) REFERENCES tenants(id)
)');
$db->exec('CREATE TABLE shift_series (
    id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL,
    created_by_membership_id INTEGER NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (tenant_id, id),
    FOREIGN KEY (tenant_id) REFERENCES tenants(id),
    FOREIGN KEY (tenant_id, created_by_membership_id) REFERENCES tenant_memberships(tenant_id, id)
)');
$db->exec("CREATE TABLE shift_slots (
    id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, station_id INTEGER NOT NULL, series_id INTEGER NULL,
    shift_date TEXT NOT NULL, label TEXT NOT NULL, notes TEXT NULL, starts_at TEXT NOT NULL, ends_at TEXT NOT NULL,
    capacity INTEGER NOT NULL, is_active INTEGER NOT NULL DEFAULT 1,
    created_by_membership_id INTEGER NOT NULL, updated_by_membership_id INTEGER NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (tenant_id, id),
    FOREIGN KEY (tenant_id, station_id) REFERENCES stations(tenant_id, id),
    FOREIGN KEY (tenant_id, series_id) REFERENCES shift_series(tenant_id, id),
    FOREIGN KEY (tenant_id, created_by_membership_id) REFERENCES tenant_memberships(tenant_id, id),
    FOREIGN KEY (tenant_id, updated_by_membership_id) REFERENCES tenant_memberships(tenant_id, id),
    CHECK (capacity BETWEEN 1 AND 500), CHECK (starts_at <> ends_at)
)");
$db->exec("CREATE TABLE shift_participations (
    id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, slot_id INTEGER NOT NULL,
    membership_id INTEGER NOT NULL, assigned_by_membership_id INTEGER NOT NULL,
    replaces_membership_id INTEGER NULL, assigned_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ended_at TEXT NULL, ended_by_membership_id INTEGER NULL, end_reason TEXT NULL,
    active_membership_id INTEGER GENERATED ALWAYS AS (CASE WHEN ended_at IS NULL THEN membership_id ELSE NULL END) STORED,
    UNIQUE (tenant_id, slot_id, active_membership_id),
    FOREIGN KEY (tenant_id, slot_id) REFERENCES shift_slots(tenant_id, id),
    FOREIGN KEY (tenant_id, membership_id) REFERENCES tenant_memberships(tenant_id, id),
    FOREIGN KEY (tenant_id, assigned_by_membership_id) REFERENCES tenant_memberships(tenant_id, id),
    FOREIGN KEY (tenant_id, replaces_membership_id) REFERENCES tenant_memberships(tenant_id, id),
    FOREIGN KEY (tenant_id, ended_by_membership_id) REFERENCES tenant_memberships(tenant_id, id),
    CHECK ((ended_at IS NULL AND ended_by_membership_id IS NULL AND end_reason IS NULL)
        OR (ended_at IS NOT NULL AND ended_by_membership_id IS NOT NULL
            AND end_reason IN ('self_leave', 'removed', 'substituted')))
)");
$db->exec("CREATE TABLE shift_demand_templates (
    id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, station_id INTEGER NOT NULL,
    weekday INTEGER NOT NULL, starts_on TEXT NULL, ends_on TEXT NULL,
    starts_at TEXT NOT NULL, ends_at TEXT NOT NULL,
    min_persons INTEGER NOT NULL, max_persons INTEGER NOT NULL, notes TEXT NULL,
    created_by_membership_id INTEGER NOT NULL, updated_by_membership_id INTEGER NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (tenant_id, id),
    FOREIGN KEY (tenant_id) REFERENCES tenants(id),
    FOREIGN KEY (tenant_id, station_id) REFERENCES stations(tenant_id, id),
    FOREIGN KEY (tenant_id, created_by_membership_id) REFERENCES tenant_memberships(tenant_id, id),
    FOREIGN KEY (tenant_id, updated_by_membership_id) REFERENCES tenant_memberships(tenant_id, id),
    CHECK (starts_on IS NULL OR ends_on IS NULL OR ends_on >= starts_on),
    CHECK (weekday BETWEEN 1 AND 7),
    CHECK (min_persons >= 0 AND max_persons >= min_persons AND max_persons <= 100),
    CHECK (starts_at <> ends_at)
)");
$db->exec("CREATE TABLE shift_demand_override_days (
    tenant_id INTEGER NOT NULL, station_id INTEGER NOT NULL, demand_date TEXT NOT NULL,
    created_by_membership_id INTEGER NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (tenant_id, station_id, demand_date),
    FOREIGN KEY (tenant_id) REFERENCES tenants(id),
    FOREIGN KEY (tenant_id, station_id) REFERENCES stations(tenant_id, id),
    FOREIGN KEY (tenant_id, created_by_membership_id) REFERENCES tenant_memberships(tenant_id, id)
)");
$db->exec("CREATE TABLE shift_demand_overrides (
    id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, station_id INTEGER NOT NULL,
    demand_date TEXT NOT NULL, starts_at TEXT NOT NULL, ends_at TEXT NOT NULL,
    min_persons INTEGER NOT NULL, max_persons INTEGER NOT NULL, notes TEXT NULL,
    created_by_membership_id INTEGER NOT NULL, updated_by_membership_id INTEGER NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (tenant_id, id),
    FOREIGN KEY (tenant_id) REFERENCES tenants(id),
    FOREIGN KEY (tenant_id, station_id) REFERENCES stations(tenant_id, id),
    FOREIGN KEY (tenant_id, station_id, demand_date)
        REFERENCES shift_demand_override_days(tenant_id, station_id, demand_date),
    FOREIGN KEY (tenant_id, created_by_membership_id) REFERENCES tenant_memberships(tenant_id, id),
    FOREIGN KEY (tenant_id, updated_by_membership_id) REFERENCES tenant_memberships(tenant_id, id),
    CHECK (min_persons >= 0 AND max_persons >= min_persons AND max_persons <= 100),
    CHECK (starts_at <> ends_at)
)");
$db->exec('CREATE TABLE audit_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER, actor_user_id INTEGER,
    action TEXT, event_type TEXT, entity_type TEXT NOT NULL, entity_id TEXT,
    metadata TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
)');
$db->exec("INSERT INTO tenants VALUES (1,'Demo e.V.'),(2,'Anderer e.V.')");
$db->exec("INSERT INTO users VALUES
    (1,'Leitung Demo',1),(2,'Personal A',1),(3,'Personal B',1),
    (4,'Päppler Demo',1),(5,'Inaktives Personal',0),(6,'Inaktives Mitglied',1),
    (7,'Verwaltung',1),(8,'Personal Fremdverein',1)");
$db->exec('INSERT INTO tenant_memberships VALUES
    (11,1,1,1),(12,1,2,1),(13,1,3,1),(14,1,4,1),(15,1,5,1),(16,1,6,0),(17,1,7,1),(21,2,8,1)');
$db->exec('ALTER TABLE tenant_memberships ADD COLUMN offboard_label TEXT');
$db->exec('ALTER TABLE tenant_memberships ADD COLUMN offboarded_at TEXT');
$db->exec("INSERT INTO membership_roles VALUES
    (11,'stationsleitung'),(12,'stationspersonal'),(13,'stationspersonal'),
    (14,'innenpaeppler'),(15,'stationspersonal'),(16,'stationspersonal'),
    (17,'admin'),(21,'stationspersonal')");
$db->exec("INSERT INTO stations VALUES (1,1,'Demo-Station',1),(2,2,'Fremd-Station',1),(3,1,'Inaktive Station',0)");

$assertedEligible = hogcare_shift_participant_is_eligible($db, 1, 12);
assertTrue($assertedEligible, 'active staff eligible');
assertTrue(!hogcare_shift_participant_is_eligible($db, 1, 14), 'carer is not eligible without station role');
assertTrue(!hogcare_shift_participant_is_eligible($db, 1, 15), 'inactive user is not eligible');
assertTrue(!hogcare_shift_participant_is_eligible($db, 1, 16), 'inactive membership is not eligible');
assertTrue(!hogcare_shift_participant_is_eligible($db, 1, 21), 'foreign tenant member is not eligible');

$leadRoles = ['stationsleitung'];
$staffRoles = ['stationspersonal'];
$future = date('Y-m-d', time() + 86400);
// Jede Fixture-Schicht an einem eigenen Tag, damit Doppelbelegung
// derselben Person nicht mit anderen Faellen kollidiert.
$createSeq = 0;
$create = function (array $overrides = []) use ($db, $valid, $future, &$createSeq) {
    $date = $overrides['date']
        ?? date('Y-m-d', strtotime($future) + $createSeq++ * 86400);
    return hogcare_shift_create(
        $db, 1, 11, 1, array_merge($valid, ['date' => $date], $overrides)
    );
};
$capacityDate = date('Y-m-d', strtotime($future) + 86400);
// Vergangenheits-Fixtures direkt einfuegen: die API darf keine bereits
// beendeten Schichten anlegen (Regression Copilot-Review #102).
$insertPastSlot = function (string $date) use ($db): int {
    $db->prepare(
        'INSERT INTO shift_slots
            (tenant_id, station_id, shift_date, label, starts_at, ends_at, capacity,
             created_by_membership_id, updated_by_membership_id)
         VALUES (1, 1, ?, ?, ?, ?, 1, 11, 11)'
    )->execute([$date, 'Frühschicht', '08:00', '12:00']);
    return (int)$db->lastInsertId();
};
assertShiftError(
    fn() => $create(['date' => date('Y-m-d', time() - 86400)]),
    422,
    'shift_past',
    'already ended slot cannot be created'
);
$slotId = $create(['capacity' => 1])['slotId'];
assertShiftError(
    fn() => hogcare_shift_create($db, 1, 11, 1, array_merge($valid, ['stationId' => 2])),
    404,
    'station_not_found',
    'cross-tenant station hidden'
);
assertShiftError(
    fn() => hogcare_shift_create($db, 1, 11, 1, array_merge($valid, ['stationId' => 3])),
    404,
    'station_not_found',
    'inactive station hidden from slot creation'
);

hogcare_shift_assign($db, 1, 11, 1, ['slotId' => $slotId, 'membershipId' => 12]);
assertShiftError(
    fn() => hogcare_shift_assign($db, 1, 11, 1, ['slotId' => $slotId, 'membershipId' => 13]),
    409,
    'shift_full',
    'last slot cannot be overbooked'
);
assertShiftError(
    fn() => hogcare_shift_assign($db, 1, 11, 1, ['slotId' => $slotId, 'membershipId' => 12]),
    409,
    'already_joined',
    'duplicate active assignment rejected'
);
assertShiftError(
    fn() => hogcare_shift_assign($db, 1, 11, 1, ['slotId' => $slotId, 'membershipId' => 14]),
    422,
    'membership_invalid',
    'non-station role cannot be assigned'
);
assertShiftError(
    fn() => hogcare_shift_assign($db, 1, 11, 1, ['slotId' => $slotId, 'membershipId' => 16]),
    422,
    'membership_invalid',
    'inactive membership cannot be assigned'
);
$listed = hogcare_shift_list($db, 1, 12, $staffRoles);
assertTrue($listed['slots'][0]['isJoined'] && !$listed['slots'][0]['canJoin'], 'view includes own assignment and no join when full');
assertTrue($listed['canAssign'] && $listed['canManage'] && count($listed['members']) === 3, 'staff can assign/manage (drei editierende Rollen)');
$managed = hogcare_shift_list($db, 1, 11, $leadRoles);
assertTrue($managed['canManage'] && $managed['canAssign'] && count($managed['members']) === 3, 'lead receives eligible candidates');

$capacitySlot = $create(['capacity' => 1])['slotId'];
hogcare_shift_assign($db, 1, 11, 1, ['slotId' => $capacitySlot, 'membershipId' => 12]);
// Zweite Person zur gleichen Zeit: eigener Eintrag statt zweiter
// Person in derselben Schicht.
$secondEntrySlot = $create(['date' => $capacityDate, 'capacity' => 1])['slotId'];
hogcare_shift_assign($db, 1, 11, 1, ['slotId' => $secondEntrySlot, 'membershipId' => 13]);
assertTrue($secondEntrySlot !== $capacitySlot, 'second person gets own entry at same time');
$db->exec("UPDATE tenant_memberships SET offboard_label = 'Z Ehemaliges Mitglied #12' WHERE id = 12");
$maskedSlots = hogcare_shift_list($db, 1, 11, $leadRoles)['slots'];
$maskedSlot = array_values(array_filter($maskedSlots, static fn($s) => $s['id'] === $capacitySlot))[0];
assertTrue(array_column($maskedSlot['participants'], 'membershipId') === [12]
    && $maskedSlot['participants'][0]['displayName'] === 'Z Ehemaliges Mitglied #12'
    && $maskedSlot['capacity'] === 1 && $maskedSlot['free'] === 0,
    'one person per entry, pseudonym for display');
$db->exec('UPDATE tenant_memberships SET offboard_label = NULL WHERE id = 12');
// Altbestand mit zwei Personen in einem Eintrag ist nicht editierbar,
// bis auf eine Person reduziert wurde.
$db->prepare('INSERT INTO shift_participations (tenant_id, slot_id, membership_id, assigned_by_membership_id) VALUES (1, ?, 13, 11)')
    ->execute([$capacitySlot]);
assertShiftError(
    fn() => hogcare_shift_update($db, 1, 11, 1, [
        'slotId' => $capacitySlot, 'stationId' => 1, 'date' => $capacityDate,
        'label' => 'Frühschicht', 'startsAt' => '08:00', 'endsAt' => '12:00', 'capacity' => 1,
    ]),
    409,
    'capacity_below_occupancy',
    'legacy multi-person entry without person choice is rejected'
);
// Mit Person-Auswahl reduziert das Formular atomar auf eine Person.
hogcare_shift_update($db, 1, 11, 1, [
    'slotId' => $capacitySlot, 'stationId' => 1, 'date' => $capacityDate,
    'label' => 'Frühschicht', 'startsAt' => '08:00', 'endsAt' => '12:00', 'capacity' => 1,
    'membershipId' => 12,
]);
assertTrue((int)$db->query("SELECT COUNT(*) FROM shift_participations WHERE slot_id = $capacitySlot AND ended_at IS NULL")->fetchColumn() === 1,
    'legacy multi-person entry reduced to chosen person');
$updatedCapacity = hogcare_shift_update($db, 1, 11, 1, [
    'slotId' => $capacitySlot, 'stationId' => 1, 'date' => $capacityDate,
    'label' => 'Frühschicht geändert', 'startsAt' => '07:00', 'endsAt' => '12:00', 'capacity' => 1,
]);
assertTrue($updatedCapacity['slotId'] === $capacitySlot, 'manager can update future slot');
assertShiftError(
    fn() => hogcare_shift_update($db, 1, 11, 1, [
        'slotId' => $capacitySlot, 'stationId' => 1,
        'date' => date('Y-m-d', time() - 86400),
        'label' => 'Frühschicht', 'startsAt' => '08:00', 'endsAt' => '12:00', 'capacity' => 1,
    ]),
    422,
    'shift_past',
    'open slot cannot be moved into the past'
);
$unchanged = $db->query("SELECT shift_date FROM shift_slots WHERE id = $capacitySlot")->fetchColumn();
assertTrue($unchanged === $capacityDate, 'rejected move into the past leaves slot unchanged');

$removableSlot = $create()['slotId'];
hogcare_shift_assign($db, 1, 11, 1, ['slotId' => $removableSlot, 'membershipId' => 12]);
hogcare_shift_remove($db, 1, 11, 1, ['slotId' => $removableSlot, 'membershipId' => 12]);
$removedRow = $db->query("SELECT ended_at, end_reason FROM shift_participations WHERE slot_id = $removableSlot")->fetch(PDO::FETCH_ASSOC);
assertTrue($removedRow['ended_at'] !== null && $removedRow['end_reason'] === 'removed', 'manager removal preserves participation history');

$selfSlot = $create(['capacity' => 1])['slotId'];
hogcare_shift_join($db, 1, 12, 2, $selfSlot);
assertShiftError(
    fn() => hogcare_shift_join($db, 1, 12, 2, $selfSlot),
    409,
    'already_joined',
    'self-entry cannot duplicate'
);
hogcare_shift_leave($db, 1, 12, 2, ['slotId' => $selfSlot, 'reason' => 'termin']);
assertTrue((int)$db->query("SELECT COUNT(*) FROM shift_participations WHERE slot_id = $selfSlot") ->fetchColumn() === 1, 'self-abmeldung preserves history');
assertTrue((string)$db->query("SELECT end_reason FROM shift_participations WHERE slot_id = $selfSlot") ->fetchColumn() === 'self_leave', 'self-abmeldung is marked');

$personChangeSlot = $create(['capacity' => 1])['slotId'];
hogcare_shift_assign($db, 1, 11, 1, ['slotId' => $personChangeSlot, 'membershipId' => 12]);
// Person wechseln = entfernen + neu eintragen, keine Vertretung.
hogcare_shift_remove($db, 1, 11, 1, ['slotId' => $personChangeSlot, 'membershipId' => 12]);
hogcare_shift_assign($db, 1, 11, 1, ['slotId' => $personChangeSlot, 'membershipId' => 13]);
$personRows = $db->query("SELECT membership_id, ended_at, replaces_membership_id FROM shift_participations WHERE slot_id = $personChangeSlot ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
assertTrue(count($personRows) === 2 && $personRows[0]['ended_at'] !== null, 'person change keeps original history');
assertTrue((int)$personRows[1]['membership_id'] === 13 && $personRows[1]['replaces_membership_id'] === null, 'new person without replacement link');
assertShiftError(
    fn() => hogcare_shift_remove($db, 1, 11, 1, ['slotId' => $personChangeSlot, 'membershipId' => 12]),
    404,
    'participation_not_found',
    'cannot remove an ended entry'
);

$pastSlot = $insertPastSlot(date('Y-m-d', time() - 86400));
assertShiftError(
    fn() => hogcare_shift_join($db, 1, 12, 2, $pastSlot),
    409,
    'shift_past',
    'past slot cannot be joined'
);
assertShiftError(
    fn() => hogcare_shift_update($db, 1, 11, 1, [
        'slotId' => $pastSlot, 'stationId' => 1, 'date' => $future,
        'label' => 'Frühschicht', 'startsAt' => '08:00', 'endsAt' => '12:00', 'capacity' => 1,
    ]),
    409,
    'shift_past',
    'past slot cannot be moved back into the future'
);
$stationInactiveSlot = $create()['slotId'];
hogcare_shift_assign($db, 1, 11, 1, ['slotId' => $stationInactiveSlot, 'membershipId' => 12]);
$db->exec('UPDATE stations SET is_active = 0 WHERE tenant_id = 1 AND id = 1');
$inactiveStationList = hogcare_shift_list($db, 1, 12, $staffRoles);
$inactiveStationCard = array_values(array_filter(
    $inactiveStationList['slots'],
    static fn(array $row): bool => $row['id'] === $stationInactiveSlot
))[0];
assertTrue(!$inactiveStationCard['stationActive'] && !$inactiveStationCard['canJoin'], 'deactivated station cannot be joined');
assertShiftError(
    fn() => hogcare_shift_join($db, 1, 12, 2, $stationInactiveSlot),
    409,
    'station_inactive',
    'shift at deactivated station cannot be joined'
);
assertShiftError(
    fn() => hogcare_shift_update($db, 1, 11, 1, [
        'slotId' => $stationInactiveSlot, 'stationId' => 1, 'date' => $future,
        'label' => 'Frühschicht', 'startsAt' => '08:00', 'endsAt' => '12:00', 'capacity' => 1,
    ]),
    409,
    'station_inactive',
    'slot at deactivated station cannot be moved'
);
hogcare_shift_remove($db, 1, 11, 1, ['slotId' => $stationInactiveSlot, 'membershipId' => 12]);
$db->exec('UPDATE stations SET is_active = 1 WHERE tenant_id = 1 AND id = 1');
$inactiveSlot = $create()['slotId'];
hogcare_shift_deactivate($db, 1, 11, 1, ['slotId' => $inactiveSlot]);
assertShiftError(
    fn() => hogcare_shift_join($db, 1, 12, 2, $inactiveSlot),
    409,
    'shift_inactive',
    'inactive slot cannot be joined'
);
assertShiftError(
    fn() => hogcare_shift_update($db, 1, 11, 1, [
        'slotId' => $inactiveSlot, 'stationId' => 1, 'date' => $future,
        'label' => 'Frühschicht', 'startsAt' => '08:00', 'endsAt' => '12:00', 'capacity' => 1,
    ]),
    409,
    'shift_inactive',
    'deactivated slot cannot be edited back into service'
);
$reactivated = hogcare_shift_reactivate($db, 1, 11, 1, ['slotId' => $inactiveSlot]);
assertTrue($reactivated['isActive'] === true
    && (int)$db->query("SELECT is_active FROM shift_slots WHERE id = $inactiveSlot")->fetchColumn() === 1,
    'deactivated slot can be reactivated');
hogcare_shift_deactivate($db, 1, 11, 1, ['slotId' => $inactiveSlot]);
// Aktivieren darf keine Doppelbelegung erzeugen: Person ist
// inzwischen in einer ueberschneidenden aktiven Schicht.
$inactiveDate = (string)$db->query("SELECT shift_date FROM shift_slots WHERE id = $inactiveSlot")->fetchColumn();
$db->prepare('INSERT INTO shift_participations (tenant_id, slot_id, membership_id, assigned_by_membership_id) VALUES (1, ?, 12, 11)')
    ->execute([$inactiveSlot]);
$overlapActiveSlot = $create(['date' => $inactiveDate, 'capacity' => 1])['slotId'];
hogcare_shift_assign($db, 1, 11, 1, ['slotId' => $overlapActiveSlot, 'membershipId' => 12]);
assertShiftError(
    fn() => hogcare_shift_reactivate($db, 1, 11, 1, ['slotId' => $inactiveSlot]),
    409,
    'shift_person_conflict',
    'reactivate double-booking a participant rejected'
);
hogcare_shift_remove($db, 1, 11, 1, ['slotId' => $overlapActiveSlot, 'membershipId' => 12]);
hogcare_shift_reactivate($db, 1, 11, 1, ['slotId' => $inactiveSlot]);
hogcare_shift_deactivate($db, 1, 11, 1, ['slotId' => $inactiveSlot]);
// Altbestand mit zwei Personen darf nicht als Ein-Personen-Schicht
// reaktiviert werden (Copilot-Fund auf 151c9fc).
$db->prepare('INSERT INTO shift_participations (tenant_id, slot_id, membership_id, assigned_by_membership_id) VALUES (1, ?, 13, 11)')
    ->execute([$inactiveSlot]);
assertShiftError(
    fn() => hogcare_shift_reactivate($db, 1, 11, 1, ['slotId' => $inactiveSlot]),
    409,
    'capacity_below_occupancy',
    'reactivate legacy slot with two persons rejected'
);
assertTrue((int)$db->query("SELECT is_active FROM shift_slots WHERE id = $inactiveSlot")->fetchColumn() === 0,
    'legacy slot with two persons stays inactive');
$db->exec("UPDATE shift_participations SET ended_at = CURRENT_TIMESTAMP, ended_by_membership_id = 11, end_reason = 'removed' WHERE tenant_id = 1 AND slot_id = $inactiveSlot AND membership_id = 13");
$adminSlot = $create(['capacity' => 1])['slotId'];
$adminList = hogcare_shift_list($db, 1, 17, ['admin']);
$adminCard = array_values(array_filter(
    $adminList['slots'],
    static fn(array $row): bool => $row['id'] === $adminSlot
))[0];
assertTrue($adminList['canManage'] && $adminList['canAssign'], 'admin alone can manage and assign');
assertTrue(!$adminCard['canJoin'] && !$adminCard['canLeave'], 'admin alone cannot participate');
$oldDate = date('Y-m-d', time() - 30 * 86400);
$oldSlot = $insertPastSlot($oldDate);
$windowIds = array_column(hogcare_shift_list($db, 1, 12, $staffRoles)['slots'], 'id');
assertTrue(!in_array($oldSlot, $windowIds, true), 'list window excludes slots older than 14 days');
assertTrue(in_array($adminSlot, $windowIds, true), 'list window includes future slots');
// Explizites Fenster (#178): aeltere Woche gezielt laden, Zukunft draussen.
$explicitIds = array_column(
    hogcare_shift_list($db, 1, 12, $staffRoles, null, $oldDate, $oldDate)['slots'], 'id');
assertTrue(in_array($oldSlot, $explicitIds, true), 'explicit window includes old slot');
assertTrue(!in_array($adminSlot, $explicitIds, true), 'explicit window excludes future slots');

// Konfliktpruefung serverseitig in der Transaktion (#178):
// Doppelbelegung derselben Person, auch Uebernacht; Anschluss ist
// frei. Gleiche Zeit/Station ist erlaubt (eigener Eintrag je Person).
$conflictDate = date('Y-m-d', time() + 30 * 86400);
$conflictNext = date('Y-m-d', time() + 31 * 86400);
$conflictSlot = $create(['date' => $conflictDate, 'label' => 'Konflikt A', 'capacity' => 1])['slotId'];
$sameTimeSlot = $create(['date' => $conflictDate, 'capacity' => 1])['slotId'];
assertTrue($sameTimeSlot !== $conflictSlot, 'same station/time allowed as own entry per person');
hogcare_shift_assign($db, 1, 11, 1, ['slotId' => $conflictSlot, 'membershipId' => 12]);
$overlapSlot = $create([
    'date' => $conflictDate, 'label' => 'Konflikt B',
    'startsAt' => '10:00', 'endsAt' => '14:00', 'capacity' => 1,
])['slotId'];
assertShiftError(
    fn() => hogcare_shift_assign($db, 1, 11, 1, ['slotId' => $overlapSlot, 'membershipId' => 12]),
    409,
    'shift_person_conflict',
    'double booking rejected on assign'
);
assertShiftError(
    fn() => hogcare_shift_join($db, 1, 12, 2, $overlapSlot),
    409,
    'shift_person_conflict',
    'double booking rejected on self-join'
);
$sameTimeUpdate = hogcare_shift_update($db, 1, 11, 1, [
    'slotId' => $overlapSlot, 'stationId' => 1, 'date' => $conflictDate,
    'label' => 'Konflikt A', 'startsAt' => '08:00', 'endsAt' => '12:00', 'capacity' => 1,
]);
assertTrue($sameTimeUpdate['slotId'] === $overlapSlot, 'update to same station/time allowed (own entry)');
hogcare_shift_update($db, 1, 11, 1, [
    'slotId' => $overlapSlot, 'stationId' => 1, 'date' => $conflictDate,
    'label' => 'Konflikt B', 'startsAt' => '10:00', 'endsAt' => '14:00', 'capacity' => 1,
]);
$adjacentSlot = $create([
    'date' => $conflictDate, 'label' => 'Konflikt C',
    'startsAt' => '12:00', 'endsAt' => '16:00', 'capacity' => 1,
])['slotId'];
hogcare_shift_assign($db, 1, 11, 1, ['slotId' => $adjacentSlot, 'membershipId' => 12]);
assertShiftError(
    fn() => hogcare_shift_update($db, 1, 11, 1, [
        'slotId' => $adjacentSlot, 'stationId' => 1, 'date' => $conflictDate,
        'label' => 'Konflikt C', 'startsAt' => '11:00', 'endsAt' => '15:00', 'capacity' => 1,
    ]),
    409,
    'shift_person_conflict',
    'update double-booking a participant rejected'
);
assertTrue(
    (string)$db->query("SELECT starts_at FROM shift_slots WHERE id = $adjacentSlot")->fetchColumn() === '12:00',
    'rejected conflict update leaves slot unchanged'
);
$nightSlot = $create([
    'date' => $conflictDate, 'label' => 'Nachtschicht',
    'startsAt' => '22:00', 'endsAt' => '06:00', 'capacity' => 1,
])['slotId'];
hogcare_shift_assign($db, 1, 11, 1, ['slotId' => $nightSlot, 'membershipId' => 13]);
$earlySlot = $create([
    'date' => $conflictNext, 'label' => 'Frühdienst',
    'startsAt' => '05:00', 'endsAt' => '09:00', 'capacity' => 1,
])['slotId'];
assertShiftError(
    fn() => hogcare_shift_assign($db, 1, 11, 1, ['slotId' => $earlySlot, 'membershipId' => 13]),
    409,
    'shift_person_conflict',
    'overnight double booking into next day rejected'
);

// Serientermine (#212): woechentlich erzeugen, einzeln/alle/ab Tag
// aendern und loeschen, Konflikt lehnt atomar ab.
$seriesStart = date('Y-m-d', time() + 60 * 86400);
$seriesWeekday = (int)(new DateTimeImmutable($seriesStart))->format('N');
$seriesUntil = date('Y-m-d', strtotime($seriesStart) + 21 * 86400);
$series = hogcare_shift_create($db, 1, 11, 1, array_merge($valid, [
    'date' => $seriesStart, 'startsAt' => '08:00', 'endsAt' => '12:00',
    'membershipId' => 12,
    'series' => ['frequency' => 'weekly', 'until' => $seriesUntil,
        'weekdays' => [$seriesWeekday]],
]));
assertTrue($series['count'] === 4 && $series['seriesId'] !== null,
    'weekly series creates 4 occurrences with series id');
$seriesRows = $db->query(
    "SELECT id, shift_date, series_id FROM shift_slots WHERE series_id = {$series['seriesId']} ORDER BY shift_date"
)->fetchAll(PDO::FETCH_ASSOC);
assertTrue(count($seriesRows) === 4
    && $seriesRows[0]['shift_date'] === $seriesStart
    && $seriesRows[3]['shift_date'] === $seriesUntil,
    'series occurrences span start to until weekly');
assertTrue((int)$db->query(
    "SELECT COUNT(*) FROM shift_participations WHERE slot_id IN ("
    . implode(',', array_column($seriesRows, 'id')) . ") AND membership_id = 12 AND ended_at IS NULL"
)->fetchColumn() === 4, 'series person assigned to every occurrence');
$listedSeries = hogcare_shift_list($db, 1, 12, $staffRoles, null, $seriesStart, $seriesUntil);
assertTrue(array_filter($listedSeries['slots'],
    static fn(array $row): bool => $row['seriesId'] === $series['seriesId']) !== [],
    'list exposes seriesId');
// Konflikt an einem Termin: ganze Serie wird abgelehnt.
$conflictSeriesStart = date('Y-m-d', strtotime($seriesStart) + 7 * 86400);
assertShiftError(
    fn() => hogcare_shift_create($db, 1, 11, 1, array_merge($valid, [
        'date' => $conflictSeriesStart, 'startsAt' => '10:00', 'endsAt' => '14:00',
        'membershipId' => 12,
        'series' => ['frequency' => 'weekly',
            'until' => date('Y-m-d', strtotime($conflictSeriesStart) + 14 * 86400),
            'weekdays' => [$seriesWeekday]],
    ])),
    409, 'shift_person_conflict', 'series conflict rejected atomically'
);
assertTrue((int)$db->query(
    "SELECT COUNT(*) FROM shift_slots WHERE shift_date > '$seriesUntil' AND starts_at = '10:00'"
)->fetchColumn() === 0, 'rejected series created no occurrence');
assertShiftError(
    fn() => hogcare_shift_create($db, 1, 11, 1, array_merge($valid, [
        'date' => $seriesStart,
        'series' => ['frequency' => 'daily',
            'until' => date('Y-m-d', strtotime($seriesStart) + 400 * 86400)],
    ])),
    422, 'series_too_long', 'oversized series rejected'
);
// Einzelnen Termin aendern: loest ihn aus der Serie.
$secondId = (int)$seriesRows[1]['id'];
hogcare_shift_update($db, 1, 11, 1, [
    'slotId' => $secondId, 'stationId' => 1,
    'date' => $seriesRows[1]['shift_date'], 'notes' => 'Ausnahme',
    'startsAt' => '13:00', 'endsAt' => '17:00', 'capacity' => 1,
    'membershipId' => 13, 'scope' => 'single',
]);
$secondRow = $db->query("SELECT series_id, starts_at FROM shift_slots WHERE id = $secondId")
    ->fetch(PDO::FETCH_ASSOC);
assertTrue($secondRow['series_id'] === null && $secondRow['starts_at'] === '13:00',
    'single edit detaches occurrence from series');
// Alle Termine aendern: Ausnahme bleibt unberuehrt.
$firstId = (int)$seriesRows[0]['id'];
$allUpdate = hogcare_shift_update($db, 1, 11, 1, [
    'slotId' => $firstId, 'stationId' => 1, 'date' => $seriesStart,
    'notes' => 'Alle neu', 'startsAt' => '09:00', 'endsAt' => '13:00',
    'capacity' => 1, 'membershipId' => 12, 'scope' => 'all',
]);
assertTrue($allUpdate['count'] === 3, 'all-scope updates remaining series occurrences');
assertTrue((string)$db->query("SELECT starts_at FROM shift_slots WHERE id = $secondId")
    ->fetchColumn() === '13:00', 'detached exception untouched by all-scope edit');
// Ab angeklicktem Tag aendern: fruehere Termine bleiben, Serie trennt sich.
$thirdId = (int)$seriesRows[2]['id'];
$followingUpdate = hogcare_shift_update($db, 1, 11, 1, [
    'slotId' => $thirdId, 'stationId' => 1,
    'date' => $seriesRows[2]['shift_date'], 'notes' => 'Ab hier',
    'startsAt' => '14:00', 'endsAt' => '18:00', 'capacity' => 1,
    'membershipId' => 12, 'scope' => 'following',
]);
assertTrue($followingUpdate['count'] === 2
    && $followingUpdate['seriesId'] !== $series['seriesId'],
    'following-scope splits series from clicked day');
assertTrue((string)$db->query("SELECT starts_at FROM shift_slots WHERE id = $firstId")
    ->fetchColumn() === '09:00', 'earlier occurrence untouched by following-scope edit');
// Loeschen ab Tag, dann alle restlichen.
$deletedFollowing = hogcare_shift_deactivate($db, 1, 11, 1,
    ['slotId' => $thirdId, 'scope' => 'following']);
assertTrue($deletedFollowing['count'] === 2, 'following-scope delete deactivates clicked and later');
$deletedAll = hogcare_shift_deactivate($db, 1, 11, 1,
    ['slotId' => $firstId, 'scope' => 'all']);
assertTrue($deletedAll['count'] === 1, 'all-scope delete deactivates remaining active occurrence');
assertTrue((int)$db->query("SELECT is_active FROM shift_slots WHERE id = $secondId")
    ->fetchColumn() === 1, 'detached exception stays active after series delete');
assertShiftError(
    fn() => hogcare_shift_update($db, 1, 11, 1, [
        'slotId' => $secondId, 'stationId' => 1,
        'date' => $seriesRows[1]['shift_date'], 'startsAt' => '13:00',
        'endsAt' => '17:00', 'capacity' => 1, 'scope' => 'kaputt',
    ]),
    422, 'scope_invalid', 'invalid scope rejected'
);

// Bedarf (#211): Template + Tages-Overrides, nur Stationsleitung/
// Admin, effektiver Bedarf nie ueberlappend.
// Deadlock-Retry: vereinsuebergreifende Gap-/User-Locks koennen
// eine Demand-Transaktion als Deadlock-Opfer zurueckrollen
// (1213/1205); die Vollzustands-Operation wird begrenzt
// wiederholt, andere Fehler nicht.
$demandRetryAttempts = 0;
$demandRetryResult = hogcare_shift_demand_retry($db,
    function () use (&$demandRetryAttempts): array {
        $demandRetryAttempts++;
        if ($demandRetryAttempts < 3) {
            $deadlock = new PDOException('Deadlock found');
            $deadlock->errorInfo = ['40001', 1213, 'Deadlock found'];
            throw $deadlock;
        }
        return ['ok' => true];
    });
assertTrue($demandRetryResult === ['ok' => true] && $demandRetryAttempts === 3,
    'Deadlock wird begrenzt wiederholt');
$demandRetryAttempts = 0;
try {
    hogcare_shift_demand_retry($db,
        function () use (&$demandRetryAttempts): array {
            $demandRetryAttempts++;
            $other = new PDOException('Duplicate entry');
            $other->errorInfo = ['23000', 1062, 'Duplicate entry'];
            throw $other;
        });
    assertTrue(false, 'anderer PDO-Fehler wird nicht wiederholt');
} catch (PDOException) {
    assertTrue($demandRetryAttempts === 1,
        'anderer PDO-Fehler wird nicht wiederholt');
}
$demandCursor = strtotime($future) + 14 * 86400;
while ((int)date('N', $demandCursor) !== 1) { $demandCursor += 86400; }
$demandMonday = date('Y-m-d', $demandCursor);
$demandSunday = date('Y-m-d', $demandCursor - 86400);
$demandTuesday = date('Y-m-d', $demandCursor + 86400);
$demandWednesday = date('Y-m-d', $demandCursor + 2 * 86400);
$demandMondayLabel = date('d.m.Y', $demandCursor);
$demandSundayLabel = date('d.m.Y', $demandCursor - 86400);
$demandWindow = ['startsAt' => '08:00', 'endsAt' => '12:00', 'minPersons' => 1, 'maxPersons' => 2];
assertShiftError(
    fn() => hogcare_shift_demand_template_save($db, 1, 12, 2,
        ['stationId' => 1, 'weekday' => 1, ...$demandWindow]),
    403, 'demand_forbidden', 'personal darf keinen Bedarf festlegen (Template)'
);
assertShiftError(
    fn() => hogcare_shift_demand_override_save($db, 1, 12, 2,
        ['stationId' => 1, 'date' => $demandMonday, 'windows' => [$demandWindow]]),
    403, 'demand_forbidden', 'personal darf keinen Bedarf festlegen (Override)'
);
foreach ([
    [['stationId' => 1, 'weekday' => 1, ...$demandWindow, 'minPersons' => 3, 'maxPersons' => 2], 'persons_invalid', 'min groesser max abgelehnt'],
    [['stationId' => 1, 'weekday' => 1, ...$demandWindow, 'maxPersons' => 101], 'persons_invalid', 'max ueber 100 abgelehnt'],
    [['stationId' => 1, 'weekday' => 8, ...$demandWindow], 'weekday_invalid', 'Wochentag 8 abgelehnt'],
    [['stationId' => 1, 'weekdays' => [], ...$demandWindow], 'weekday_invalid', 'kein Wochentag abgelehnt'],
    [['stationId' => 1, 'weekdays' => [1, 8], ...$demandWindow], 'weekday_invalid', 'Wochentag 8 in Liste abgelehnt'],
    [['stationId' => 1, 'weekdays' => '1,2', ...$demandWindow], 'weekday_invalid', 'Wochentage als String abgelehnt'],
    [['stationId' => 1, 'weekday' => 1, ...$demandWindow, 'endsAt' => '08:00'], 'time_invalid', 'Start gleich Ende abgelehnt'],
    [['stationId' => 1, 'weekday' => 1, ...$demandWindow, 'notes' => str_repeat('x', 501)], 'notes_invalid', 'notes zu lang abgelehnt'],
    [['stationId' => 0, 'weekday' => 1, ...$demandWindow], 'station_invalid', 'Station fehlt abgelehnt'],
] as [$payload, $code, $message]) {
    assertShiftError(
        fn() => hogcare_shift_demand_template_save($db, 1, 11, 1, $payload),
        422, $code, $message
    );
}
assertShiftError(
    fn() => hogcare_shift_demand_override_save($db, 1, 11, 1,
        ['stationId' => 1, 'date' => $demandMonday,
         'windows' => array_fill(0, 13, $demandWindow)]),
    422, 'windows_invalid', 'mehr als 12 Fenster abgelehnt'
);
assertShiftError(
    fn() => hogcare_shift_demand_override_save($db, 1, 11, 1,
        ['stationId' => 1, 'date' => '2026-02-30', 'windows' => []]),
    422, 'date_invalid', 'ungueltiges Override-Datum abgelehnt'
);
assertShiftError(
    fn() => hogcare_shift_demand_template_save($db, 1, 11, 1,
        ['stationId' => 2, 'weekday' => 1, ...$demandWindow]),
    404, 'station_not_found', 'cross-tenant Station beim Template versteckt'
);
assertShiftError(
    fn() => hogcare_shift_demand_override_save($db, 1, 11, 1,
        ['stationId' => 2, 'date' => $demandMonday, 'windows' => []]),
    404, 'station_not_found', 'cross-tenant Station beim Override versteckt'
);
assertShiftError(
    fn() => hogcare_shift_demand_override_reset($db, 1, 11, 1,
        ['stationId' => 2, 'date' => $demandMonday]),
    404, 'station_not_found', 'cross-tenant Station beim Reset versteckt'
);
assertShiftError(
    fn() => hogcare_shift_demand_template_save($db, 1, 11, 1,
        ['stationId' => 3, 'weekday' => 1, ...$demandWindow]),
    409, 'station_inactive', 'Template an inaktiver Station abgelehnt'
);
assertShiftError(
    fn() => hogcare_shift_demand_override_save($db, 1, 11, 1,
        ['stationId' => 3, 'date' => $demandMonday, 'windows' => []]),
    409, 'station_inactive', 'Override an inaktiver Station abgelehnt'
);
// Template-CRUD inkl. 0/0 und Admin.
$demandMondayTemplate = hogcare_shift_demand_template_save($db, 1, 11, 1,
    ['stationId' => 1, 'weekday' => 1, ...$demandWindow, 'notes' => '  Früh  ']);
assertTrue($demandMondayTemplate['id'] > 0 && $demandMondayTemplate['notes'] === 'Früh',
    'Template angelegt, notes getrimmt');
$demandTuesdayTemplate = hogcare_shift_demand_template_save($db, 1, 11, 1,
    ['stationId' => 1, 'weekday' => 2, 'startsAt' => '08:00', 'endsAt' => '12:00',
     'minPersons' => 0, 'maxPersons' => 0]);
assertTrue($demandTuesdayTemplate['minPersons'] === 0 && $demandTuesdayTemplate['maxPersons'] === 0,
    'Template 0/0 erlaubt');
$demandAdminTemplate = hogcare_shift_demand_template_save($db, 1, 17, 7,
    ['stationId' => 1, 'weekday' => 3, ...$demandWindow]);
hogcare_shift_demand_template_delete($db, 1, 17, 7, ['id' => $demandAdminTemplate['id']]);
$demandDeleteAuditId = (int)$db->query(
    "SELECT MAX(id) FROM audit_events WHERE action = 'shift_demand.template_deleted'"
    . " AND entity_id = '{$demandAdminTemplate['id']}'"
)->fetchColumn();
assertTrue((int)$db->query(
    "SELECT COUNT(*) FROM shift_demand_templates WHERE id = {$demandAdminTemplate['id']}"
)->fetchColumn() === 0, 'Admin darf Bedarf anlegen und loeschen');
assertShiftErrorContains(
    fn() => hogcare_shift_demand_template_save($db, 1, 11, 1,
        ['stationId' => 1, 'weekday' => 1, 'startsAt' => '11:00', 'endsAt' => '13:00',
         'minPersons' => 1, 'maxPersons' => 1]),
    422, 'demand_overlap',
    ['Bedarfsfenster überschneiden sich', 'Template Montag 11:00–13:00 Uhr',
     'kollidiert mit Template Montag 08:00–12:00 Uhr', 'Station: Demo-Station'],
    'Template-Ueberschneidung mit Ortsangabe abgelehnt'
);
$demandAdjacent = hogcare_shift_demand_template_save($db, 1, 11, 1,
    ['stationId' => 1, 'weekday' => 1, 'startsAt' => '12:00', 'endsAt' => '16:00',
     'minPersons' => 1, 'maxPersons' => 1]);
hogcare_shift_demand_template_delete($db, 1, 11, 1, ['id' => $demandAdjacent['id']]);
assertShiftError(
    fn() => hogcare_shift_demand_template_delete($db, 1, 11, 1, ['id' => $demandAdjacent['id']]),
    404, 'demand_not_found', 'geloeschtes Template nicht erneut loeschbar'
);
$demandUpdated = hogcare_shift_demand_template_save($db, 1, 11, 1,
    ['id' => $demandMondayTemplate['id'], 'stationId' => 1, 'weekday' => 1,
     'startsAt' => '08:00', 'endsAt' => '11:00', 'minPersons' => 2, 'maxPersons' => 3,
     'notes' => 'Früh']);
assertTrue($demandUpdated['id'] === $demandMondayTemplate['id']
    && $demandUpdated['endsAt'] === '11:00', 'Template aktualisiert');
// Geltungszeitraum (Beginn-Datum/Enddatum): ungueltig abgelehnt,
// leer = ohne Begrenzung, wirksam nur an Tagen im Zeitraum.
foreach ([
    [['startsOn' => '2026-02-30'], 'ungueltiges Beginn-Datum abgelehnt'],
    [['endsOn' => '30.12.2026'], 'Enddatum im falschen Format abgelehnt'],
    [['startsOn' => 20261230], 'Beginn-Datum als Zahl abgelehnt'],
    [['startsOn' => $demandWednesday, 'endsOn' => $demandTuesday],
     'Enddatum vor Beginn-Datum abgelehnt'],
] as [$changes, $message]) {
    assertShiftError(
        fn() => hogcare_shift_demand_template_save($db, 1, 11, 1,
            ['stationId' => 1, 'weekday' => 3, ...$demandWindow, ...$changes]),
        422, 'date_invalid', $message
    );
}
$demandDated = hogcare_shift_demand_template_save($db, 1, 11, 1,
    ['stationId' => 1, 'weekday' => 3, ...$demandWindow,
     'startsOn' => $demandWednesday, 'endsOn' => $demandWednesday]);
assertTrue($demandDated['startsOn'] === $demandWednesday
    && $demandDated['endsOn'] === $demandWednesday,
    'Template mit Beginn-/Enddatum angelegt');
assertTrue(hogcare_shift_demand_template_active_on($demandDated, $demandWednesday)
    && !hogcare_shift_demand_template_active_on(
        $demandDated, date('Y-m-d', $demandCursor + 9 * 86400)),
    'datiertes Template nur im Zeitraum wirksam');
$demandDatedAudit = (string)$db->query(
    "SELECT metadata FROM audit_events WHERE action = 'shift_demand.template_saved'"
    . " AND entity_id = '{$demandDated['id']}' ORDER BY id DESC LIMIT 1"
)->fetchColumn();
assertTrue(str_contains($demandDatedAudit,
    '"starts_on":' . str_replace('-', '', $demandWednesday)),
    'Geltungszeitraum im Audit');
// Gleiche Zeit, getrennter Zeitraum (naechster Mittwoch): erlaubt.
$demandSuccessor = hogcare_shift_demand_template_save($db, 1, 11, 1,
    ['stationId' => 1, 'weekday' => 3, ...$demandWindow,
     'startsOn' => date('Y-m-d', $demandCursor + 9 * 86400),
     'endsOn' => date('Y-m-d', $demandCursor + 9 * 86400)]);
assertTrue($demandSuccessor['id'] !== $demandDated['id'],
    'Nachfolger mit getrenntem Zeitraum trotz gleicher Zeit erlaubt');
// Ueberschneidender Zeitraum mit gleicher Zeit: weiter abgelehnt.
assertShiftError(
    fn() => hogcare_shift_demand_template_save($db, 1, 11, 1,
        ['stationId' => 1, 'weekday' => 3, ...$demandWindow,
         'startsOn' => $demandWednesday, 'endsOn' => null]),
    422, 'demand_overlap', 'ueberschneidender Zeitraum mit gleicher Zeit abgelehnt'
);
// Override am Folgemittwoch kollidiert nicht mit dem dann
// abgelaufenen Template (nur der Nachfolger gilt dort und wird
// durch den Override ersetzt).
$demandNextWednesday = date('Y-m-d', $demandCursor + 9 * 86400);
hogcare_shift_demand_override_save($db, 1, 11, 1,
    ['stationId' => 1, 'date' => $demandNextWednesday, 'windows' => [
        ['startsAt' => '08:00', 'endsAt' => '12:00', 'minPersons' => 1, 'maxPersons' => 1],
    ]]);
hogcare_shift_demand_override_reset($db, 1, 11, 1,
    ['stationId' => 1, 'date' => $demandNextWednesday]);
// Leere Daten = ohne Begrenzung (wie Bestand/alter Client).
$demandUnbounded = hogcare_shift_demand_template_save($db, 1, 11, 1,
    ['stationId' => 1, 'weekday' => 6, 'startsAt' => '08:00', 'endsAt' => '09:00',
     'minPersons' => 1, 'maxPersons' => 1, 'startsOn' => '', 'endsOn' => '']);
assertTrue($demandUnbounded['startsOn'] === null && $demandUnbounded['endsOn'] === null,
    'leere Daten als ohne Begrenzung gespeichert');
foreach ([$demandDated['id'], $demandSuccessor['id'], $demandUnbounded['id']] as $demandDatedId) {
    hogcare_shift_demand_template_delete($db, 1, 11, 1, ['id' => $demandDatedId]);
}
// Nie wirksame Fenster werden nicht still gespeichert (auch nicht
// als tote Zusatzzeile eines Mehrtage-Saves).
assertShiftError(
    fn() => hogcare_shift_demand_template_save($db, 1, 11, 1,
        ['stationId' => 1, 'weekday' => 5, ...$demandWindow,
         'startsOn' => $demandWednesday, 'endsOn' => $demandWednesday]),
    422, 'date_invalid', 'Freitag-Fenster nur Mittwoch abgelehnt'
);
assertShiftError(
    fn() => hogcare_shift_demand_template_save($db, 1, 11, 1,
        ['stationId' => 1, 'weekdays' => [3, 5], ...$demandWindow,
         'startsOn' => $demandWednesday, 'endsOn' => $demandWednesday]),
    422, 'date_invalid', 'Mehrtage-Save mit totem Wochentag abgelehnt'
);
assertShiftError(
    fn() => hogcare_shift_demand_template_save($db, 1, 11, 1,
        ['stationId' => 1, 'weekday' => 7, 'startsAt' => '02:30',
         'endsAt' => '03:00', 'minPersons' => 1, 'maxPersons' => 1,
         'startsOn' => '2026-03-29', 'endsOn' => '2026-03-29']),
    422, 'date_invalid', 'leeres Fenster nur am Umstellungssonntag abgelehnt'
);
// Sommer-Fenster ohne Umstellungssonntag duerfen sich in Wandzeit
// beruehren, Spill ueber die Periodengrenze wird abgelehnt.
$demandSummerSaturday = hogcare_shift_demand_template_save($db, 1, 11, 1,
    ['stationId' => 1, 'weekday' => 6, 'startsAt' => '23:00',
     'endsAt' => '02:30', 'minPersons' => 1, 'maxPersons' => 1,
     'startsOn' => '2026-06-01', 'endsOn' => '2026-08-31']);
$demandSummerSunday = hogcare_shift_demand_template_save($db, 1, 11, 1,
    ['stationId' => 1, 'weekday' => 7, 'startsAt' => '03:00',
     'endsAt' => '04:00', 'minPersons' => 1, 'maxPersons' => 1,
     'startsOn' => '2026-06-01', 'endsOn' => '2026-08-31']);
assertTrue($demandSummerSunday['id'] !== $demandSummerSaturday['id'],
    'Sommer-Fenster ohne Umstellungssonntag erlaubt');
hogcare_shift_demand_template_delete($db, 1, 11, 1, ['id' => $demandSummerSunday['id']]);
hogcare_shift_demand_template_delete($db, 1, 11, 1, ['id' => $demandSummerSaturday['id']]);
$demandBoundarySaturday = hogcare_shift_demand_template_save($db, 1, 11, 1,
    ['stationId' => 1, 'weekday' => 6, 'startsAt' => '23:00',
     'endsAt' => '02:30', 'minPersons' => 1, 'maxPersons' => 1,
     'startsOn' => '2026-03-28', 'endsOn' => '2026-03-28']);
assertShiftError(
    fn() => hogcare_shift_demand_template_save($db, 1, 11, 1,
        ['stationId' => 1, 'weekday' => 7, 'startsAt' => '03:00',
         'endsAt' => '04:00', 'minPersons' => 1, 'maxPersons' => 1,
         'startsOn' => '2026-03-29', 'endsOn' => '2026-03-29']),
    422, 'demand_overlap',
    'Spill ueber Periodengrenze beim Speichern abgelehnt'
);
hogcare_shift_demand_template_delete($db, 1, 11, 1, ['id' => $demandBoundarySaturday['id']]);
// Mehrere Wochentage in einem Fenster: je Tag eine Zeile, atomar.
$demandMulti = hogcare_shift_demand_template_save($db, 1, 11, 1,
    ['stationId' => 1, 'weekdays' => [5, 4, 4], 'startsAt' => '18:00',
     'endsAt' => '20:00', 'minPersons' => 1, 'maxPersons' => 2]);
assertTrue($demandMulti['weekdays'] === [4, 5]
    && count($demandMulti['ids']) === 2
    && count($demandMulti['templates']) === 2
    && $demandMulti['templates'][0]['weekday'] === 4
    && $demandMulti['templates'][1]['weekday'] === 5,
    'Template fuer mehrere Wochentage angelegt (Duplikat entfernt)');
assertTrue((int)$db->query(
    "SELECT COUNT(*) FROM shift_demand_templates WHERE station_id = 1"
    . " AND weekday IN (4, 5) AND starts_at = '18:00'"
)->fetchColumn() === 2, 'je gewaehltem Wochentag eine Template-Zeile');
// Atomar: ein kollidierender Tag (Montag 08-11) lehnt alle ab,
// der freie Donnerstag bekommt keine Zeile dazu.
assertShiftError(
    fn() => hogcare_shift_demand_template_save($db, 1, 11, 1,
        ['stationId' => 1, 'weekdays' => [4, 1], 'startsAt' => '10:00',
         'endsAt' => '13:00', 'minPersons' => 1, 'maxPersons' => 1]),
    422, 'demand_overlap', 'Mehrtag-Fenster mit Kollision an einem Tag abgelehnt'
);
assertTrue((int)$db->query(
    "SELECT COUNT(*) FROM shift_demand_templates WHERE station_id = 1"
    . " AND weekday = 4 AND starts_at = '10:00'"
)->fetchColumn() === 0, 'abgelehntes Mehrtag-Fenster legt keinen Tag an');
// Bearbeiten + weiteren Wochentag dazuwaehlen: vorhandene Zeile
// bleibt, der neue Tag bekommt eine eigene Zeile mit denselben Werten.
$demandExpanded = hogcare_shift_demand_template_save($db, 1, 11, 1,
    ['id' => $demandMulti['ids'][0], 'stationId' => 1, 'weekdays' => [4, 6],
     'startsAt' => '18:00', 'endsAt' => '20:00',
     'minPersons' => 1, 'maxPersons' => 2]);
assertTrue($demandExpanded['id'] === $demandMulti['ids'][0]
    && $demandExpanded['weekdays'] === [4, 6]
    && count($demandExpanded['ids']) === 2
    && $demandExpanded['ids'][1] !== $demandMulti['ids'][0],
    'Bearbeiten mit zusaetzlichem Wochentag legt weitere Zeile an');
foreach ([...$demandMulti['ids'], $demandExpanded['ids'][1]] as $demandMultiId) {
    hogcare_shift_demand_template_delete($db, 1, 11, 1, ['id' => $demandMultiId]);
}
$demandUpdateAuditId = (int)$db->query(
    "SELECT MAX(id) FROM audit_events WHERE action = 'shift_demand.template_saved'"
    . " AND entity_id = '{$demandMondayTemplate['id']}'"
)->fetchColumn();
// Zirkulare Woche: Sonntag Uebernacht spillt in den Montag.
$demandSundayTemplate = hogcare_shift_demand_template_save($db, 1, 11, 1,
    ['stationId' => 1, 'weekday' => 7, 'startsAt' => '22:00', 'endsAt' => '06:00',
     'minPersons' => 1, 'maxPersons' => 1]);
assertShiftErrorContains(
    fn() => hogcare_shift_demand_template_save($db, 1, 11, 1,
        ['stationId' => 1, 'weekday' => 1, 'startsAt' => '05:00', 'endsAt' => '07:00',
         'minPersons' => 1, 'maxPersons' => 1]),
    422, 'demand_overlap',
    ['Template Montag 05:00–07:00 Uhr', 'kollidiert mit Template Sonntag 22:00–06:00 Uhr',
     'Station: Demo-Station'],
    'So->Mo Spill-Ueberschneidung mit Ortsangabe abgelehnt'
);
$demandAfterSpill = hogcare_shift_demand_template_save($db, 1, 11, 1,
    ['stationId' => 1, 'weekday' => 1, 'startsAt' => '06:00', 'endsAt' => '08:00',
     'minPersons' => 1, 'maxPersons' => 1]);
hogcare_shift_demand_template_delete($db, 1, 11, 1, ['id' => $demandAfterSpill['id']]);
assertShiftErrorContains(
    fn() => hogcare_shift_demand_template_save($db, 1, 11, 1,
        ['id' => $demandSundayTemplate['id'], 'stationId' => 1, 'weekday' => 7,
         'startsAt' => '22:00', 'endsAt' => '09:00', 'minPersons' => 1, 'maxPersons' => 1]),
    422, 'demand_overlap',
    ['Template Montag 08:00–11:00 Uhr', 'kollidiert mit Template Sonntag 22:00–09:00 Uhr'],
    'Spill-Verlaengerung in Montag-Template mit Ortsangabe abgelehnt'
);
assertTrue((string)$db->query(
    "SELECT ends_at FROM shift_demand_templates WHERE id = {$demandSundayTemplate['id']}"
)->fetchColumn() === '06:00', 'abgelehntes Template-Update unveraendert');
// Cross-Tenant-Template: weder loeschbar noch aktualisierbar noch sichtbar.
$db->prepare(
    'INSERT INTO shift_demand_templates
        (tenant_id, station_id, weekday, starts_at, ends_at, min_persons, max_persons,
         created_by_membership_id, updated_by_membership_id)
     VALUES (2, 2, 3, ?, ?, 1, 1, 21, 21)'
)->execute(['08:00', '10:00']);
$demandForeignId = (int)$db->lastInsertId();
assertShiftError(
    fn() => hogcare_shift_demand_template_delete($db, 1, 11, 1, ['id' => $demandForeignId]),
    404, 'demand_not_found', 'cross-tenant Template beim Loeschen versteckt'
);
assertShiftError(
    fn() => hogcare_shift_demand_template_save($db, 1, 11, 1,
        ['id' => $demandForeignId, 'stationId' => 1, 'weekday' => 3, ...$demandWindow]),
    404, 'demand_not_found', 'cross-tenant Template beim Update versteckt'
);
// Inaktive Station: Liste mit Filter, Loeschen/Reset erlaubt.
$db->prepare(
    'INSERT INTO shift_demand_templates
        (tenant_id, station_id, weekday, starts_at, ends_at, min_persons, max_persons,
         created_by_membership_id, updated_by_membership_id)
     VALUES (1, 3, 4, ?, ?, 1, 1, 11, 11)'
)->execute(['08:00', '10:00']);
$demandInactiveId = (int)$db->lastInsertId();
$demandInactiveList = hogcare_shift_list($db, 1, 11, $leadRoles, 3, $demandMonday, $demandMonday);
assertTrue(count($demandInactiveList['demandTemplates']) === 1
    && $demandInactiveList['demandTemplates'][0]['stationActive'] === false,
    'stationId-Filter zeigt nur inaktive Station mit stationActive false');
hogcare_shift_demand_template_delete($db, 1, 11, 1, ['id' => $demandInactiveId]);
$db->prepare(
    'INSERT INTO shift_demand_override_days (tenant_id, station_id, demand_date, created_by_membership_id)
     VALUES (1, 3, ?, 11)'
)->execute([$demandMonday]);
$db->prepare(
    'INSERT INTO shift_demand_overrides
        (tenant_id, station_id, demand_date, starts_at, ends_at, min_persons, max_persons,
         created_by_membership_id, updated_by_membership_id)
     VALUES (1, 3, ?, ?, ?, 1, 1, 11, 11)'
)->execute([$demandMonday, '08:00', '10:00']);
$demandInactiveReset = hogcare_shift_demand_override_reset($db, 1, 11, 1,
    ['stationId' => 3, 'date' => $demandMonday]);
assertTrue($demandInactiveReset['existed'] === true
    && (int)$db->query('SELECT COUNT(*) FROM shift_demand_override_days WHERE station_id = 3')->fetchColumn() === 0,
    'Reset an inaktiver Station erlaubt');
// Liste: canDemand, Felder, Personal sieht Bedarf nur.
$demandList = hogcare_shift_list($db, 1, 11, $leadRoles, 1, $demandMonday, $demandMonday);
assertTrue($demandList['canDemand'] === true, 'Stationsleitung canDemand in Liste');
$demandListedMonday = array_values(array_filter(
    $demandList['demandTemplates'],
    static fn(array $row): bool => $row['id'] === $demandMondayTemplate['id']
))[0];
assertTrue($demandListedMonday['stationName'] === 'Demo-Station'
    && $demandListedMonday['stationActive'] === true
    && $demandListedMonday['weekday'] === 1
    && $demandListedMonday['startsAt'] === '08:00'
    && $demandListedMonday['endsAt'] === '11:00'
    && $demandListedMonday['minPersons'] === 2
    && $demandListedMonday['maxPersons'] === 3
    && $demandListedMonday['notes'] === 'Früh'
    && $demandListedMonday['startsOn'] === null
    && $demandListedMonday['endsOn'] === null,
    'demandTemplates Felder in Liste');
assertTrue(!in_array($demandForeignId, array_column($demandList['demandTemplates'], 'id'), true),
    'cross-tenant Template nicht in Liste');
$demandStaffList = hogcare_shift_list($db, 1, 12, $staffRoles, 1, $demandMonday, $demandMonday);
assertTrue($demandStaffList['canDemand'] === false
    && $demandStaffList['demandTemplates'] !== [],
    'Personal sieht Bedarf, canDemand false');
// Override ersetzt Template des Starttags vollstaendig (06-09
// ueberlappt das Montag-Template 08-11, ist aber ersetzt; Spill
// Sonntag endet 06:00, Anschluss ist frei).
$demandOverride = hogcare_shift_demand_override_save($db, 1, 11, 1,
    ['stationId' => 1, 'date' => $demandMonday, 'windows' => [
        ['startsAt' => '06:00', 'endsAt' => '09:00', 'minPersons' => 2, 'maxPersons' => 2],
    ]]);
assertTrue($demandOverride['windowCount'] === 1
    && $demandOverride['windows'][0]['date'] === $demandMonday,
    'Override ersetzt Template des Tages');
$demandOverrideAuditId = (int)$db->query(
    "SELECT MAX(id) FROM audit_events WHERE action = 'shift_demand.override_saved'"
    . " AND entity_id = '1:$demandMonday'"
)->fetchColumn();
$demandOverrideList = hogcare_shift_list($db, 1, 11, $leadRoles, 1, $demandMonday, $demandMonday);
assertTrue(count($demandOverrideList['demandOverrides']) === 1
    && $demandOverrideList['demandOverrides'][0]['date'] === $demandMonday
    && $demandOverrideList['demandOverrides'][0]['weekday'] === 1
    && $demandOverrideList['demandOverrides'][0]['stationName'] === 'Demo-Station'
    && count($demandOverrideList['demandOverrideDays']) === 1
    && $demandOverrideList['demandOverrideDays'][0]['date'] === $demandMonday,
    'demandOverrides und Marker in Liste');
$demandSpillList = hogcare_shift_list($db, 1, 11, $leadRoles, 1, $demandTuesday, $demandTuesday);
assertTrue(array_column($demandSpillList['demandOverrides'], 'date') === [$demandMonday],
    'Override-Fenster des Vortags (from-1) in Liste');
$demandLaterList = hogcare_shift_list($db, 1, 11, $leadRoles, 1, $demandWednesday, $demandWednesday);
assertTrue($demandLaterList['demandOverrides'] === []
    && $demandLaterList['demandOverrideDays'] === [],
    'Override ausserhalb des Fensters nicht in Liste');
assertShiftErrorContains(
    fn() => hogcare_shift_demand_override_save($db, 1, 11, 1,
        ['stationId' => 1, 'date' => $demandMonday, 'windows' => [
            ['startsAt' => '07:00', 'endsAt' => '10:00', 'minPersons' => 1, 'maxPersons' => 1],
            ['startsAt' => '09:00', 'endsAt' => '11:00', 'minPersons' => 1, 'maxPersons' => 1],
        ]]),
    422, 'demand_overlap',
    ["Override $demandMondayLabel 09:00–11:00 Uhr",
     "kollidiert mit Override $demandMondayLabel 07:00–10:00 Uhr", 'Station: Demo-Station'],
    'Override-Fenster untereinander mit Ortsangabe abgelehnt'
);
assertTrue((string)$db->query(
    "SELECT starts_at FROM shift_demand_overrides WHERE station_id = 1 AND demand_date = '$demandMonday'"
)->fetchColumn() === '06:00', 'abgelehnter Override unveraendert');
assertShiftErrorContains(
    fn() => hogcare_shift_demand_override_save($db, 1, 11, 1,
        ['stationId' => 1, 'date' => $demandMonday, 'windows' => [
            ['startsAt' => '05:00', 'endsAt' => '07:00', 'minPersons' => 1, 'maxPersons' => 1],
        ]]),
    422, 'demand_overlap',
    ["Override $demandMondayLabel 05:00–07:00 Uhr",
     'kollidiert mit Template Sonntag 22:00–06:00 Uhr'],
    'Override gegen Spill des Vortags mit Ortsangabe abgelehnt'
);
assertShiftErrorContains(
    fn() => hogcare_shift_demand_override_save($db, 1, 11, 1,
        ['stationId' => 1, 'date' => $demandMonday, 'windows' => [
            ['startsAt' => '22:00', 'endsAt' => '09:00', 'minPersons' => 1, 'maxPersons' => 1],
        ]]),
    422, 'demand_overlap',
    ['Template Dienstag 08:00–12:00 Uhr',
     "kollidiert mit Override $demandMondayLabel 22:00–09:00 Uhr"],
    'Override-Spill gegen Template des Folgetags mit Ortsangabe abgelehnt'
);
// Leerer Override = neutraler Tag, Marker bleibt.
hogcare_shift_demand_override_save($db, 1, 11, 1,
    ['stationId' => 1, 'date' => $demandMonday, 'windows' => []]);
$demandOverrideEmptyAuditId = (int)$db->query(
    "SELECT MAX(id) FROM audit_events WHERE action = 'shift_demand.override_saved'"
    . " AND entity_id = '1:$demandMonday'"
)->fetchColumn();
$demandNeutralList = hogcare_shift_list($db, 1, 11, $leadRoles, 1, $demandMonday, $demandMonday);
assertTrue($demandNeutralList['demandOverrides'] === []
    && count($demandNeutralList['demandOverrideDays']) === 1,
    'leerer Override ist Marker ohne Fenster');
// Fruehjahrs-Umstellungstag: Fenster in der nicht existierenden
// Stunde haetten keine wirksame Dauer (02:30 wird 03:30) und
// werden abgelehnt statt wirkungslos gespeichert.
foreach ([['02:30', '03:00'], ['02:30', '03:30']] as [$dstStart, $dstEnd]) {
    assertShiftErrorContains(
        fn() => hogcare_shift_demand_override_save($db, 1, 11, 1,
            ['stationId' => 1, 'date' => '2026-03-29', 'windows' => [
                ['startsAt' => $dstStart, 'endsAt' => $dstEnd,
                 'minPersons' => 1, 'maxPersons' => 1],
            ]]),
        422, 'time_invalid', ['keine wirksame Dauer', 'Zeitumstellung'],
        "leeres DST-Override-Fenster $dstStart-$dstEnd abgelehnt"
    );
}
assertTrue((int)$db->query(
    "SELECT COUNT(*) FROM shift_demand_override_days
     WHERE station_id = 1 AND demand_date = '2026-03-29'"
)->fetchColumn() === 0, 'abgelehntes DST-Fenster ohne Marker');
// Reset-Guard: Sonntag-Override spillt in den neutralen Montag;
// Reset wuerde das Montag-Template gegen den Spill stellen.
hogcare_shift_demand_override_save($db, 1, 11, 1,
    ['stationId' => 1, 'date' => $demandSunday, 'windows' => [
        ['startsAt' => '22:00', 'endsAt' => '09:00', 'minPersons' => 1, 'maxPersons' => 1],
    ]]);
assertShiftErrorContains(
    fn() => hogcare_shift_demand_override_reset($db, 1, 11, 1,
        ['stationId' => 1, 'date' => $demandMonday]),
    422, 'demand_overlap',
    ['Template Montag 08:00–11:00 Uhr',
     "kollidiert mit Override $demandSundayLabel 22:00–09:00 Uhr", 'Station: Demo-Station'],
    'Reset gegen Spill des Vortags mit Ortsangabe abgelehnt'
);
assertTrue((int)$db->query(
    "SELECT COUNT(*) FROM shift_demand_override_days WHERE station_id = 1 AND demand_date = '$demandMonday'"
)->fetchColumn() === 1, 'abgelehnter Reset behaelt Marker');
hogcare_shift_demand_override_reset($db, 1, 11, 1,
    ['stationId' => 1, 'date' => $demandSunday]);
$demandReset = hogcare_shift_demand_override_reset($db, 1, 11, 1,
    ['stationId' => 1, 'date' => $demandMonday]);
assertTrue($demandReset['existed'] === true, 'Reset entfernt Marker');
$demandResetAgain = hogcare_shift_demand_override_reset($db, 1, 11, 1,
    ['stationId' => 1, 'date' => $demandMonday]);
assertTrue($demandResetAgain['existed'] === false, 'Reset ohne Marker idempotent');
// Template-Save gegen Override-Tage: Montag-Override spillt in
// den Dienstag; neues Dienstag-Template wuerde effektiv stossen,
// obwohl die Template-Woche allein frei waere.
hogcare_shift_demand_template_delete($db, 1, 11, 1, ['id' => $demandTuesdayTemplate['id']]);
hogcare_shift_demand_override_save($db, 1, 11, 1,
    ['stationId' => 1, 'date' => $demandMonday, 'windows' => [
        ['startsAt' => '22:00', 'endsAt' => '09:00', 'minPersons' => 1, 'maxPersons' => 1],
    ]]);
assertShiftErrorContains(
    fn() => hogcare_shift_demand_template_save($db, 1, 11, 1,
        ['stationId' => 1, 'weekday' => 2, 'startsAt' => '08:00', 'endsAt' => '12:00',
         'minPersons' => 0, 'maxPersons' => 0]),
    422, 'demand_overlap',
    ['Template Dienstag 08:00–12:00 Uhr',
     "kollidiert mit Override $demandMondayLabel 22:00–09:00 Uhr"],
    'Template gegen Override-Spill mit Ortsangabe abgelehnt'
);
hogcare_shift_demand_override_reset($db, 1, 11, 1,
    ['stationId' => 1, 'date' => $demandMonday]);
$demandOverrideResetAuditId = (int)$db->query(
    "SELECT MAX(id) FROM audit_events WHERE action = 'shift_demand.override_reset'"
    . " AND entity_id = '1:$demandMonday'"
)->fetchColumn();
hogcare_shift_demand_template_save($db, 1, 11, 1,
    ['stationId' => 1, 'weekday' => 2, 'startsAt' => '08:00', 'endsAt' => '12:00',
     'minPersons' => 0, 'maxPersons' => 0]);
// Ohne to begrenzt die Liste Overrides auf from+62.
$demandFarDate = date('Y-m-d', $demandCursor + 70 * 86400);
hogcare_shift_demand_override_save($db, 1, 11, 1,
    ['stationId' => 1, 'date' => $demandFarDate, 'windows' => []]);
$demandNoToList = hogcare_shift_list($db, 1, 11, $leadRoles, 1, $demandMonday, null);
assertTrue(!in_array($demandFarDate, array_column($demandNoToList['demandOverrideDays'], 'date'), true),
    'ohne to Overrides nur bis from+62');
$demandFarList = hogcare_shift_list($db, 1, 11, $leadRoles, 1, $demandMonday, $demandFarDate);
assertTrue(in_array($demandFarDate, array_column($demandFarList['demandOverrideDays'], 'date'), true),
    'mit to ferner Marker in Liste');
hogcare_shift_demand_override_reset($db, 1, 11, 1,
    ['stationId' => 1, 'date' => $demandFarDate]);
// Datumsbereich 2000-2100 gilt nur fuer Bedarfs-Daten:
// Override-Datum ausserhalb wird mit date_invalid abgelehnt, die
// Randdaten selbst sind erlaubt. Listen-Grenzen dagegen nur
// syntaktisch geprueft (Regression Copilot #227): Wochen am
// Jahresrand und Bestandsschichten ausserhalb bleiben lesbar,
// nur die Override-Abfragen werden an den Bereich geklemmt.
foreach (['1999-12-31', '2101-01-01'] as $demandOutOfRange) {
    assertShiftError(
        fn() => hogcare_shift_demand_override_save($db, 1, 11, 1,
            ['stationId' => 1, 'date' => $demandOutOfRange, 'windows' => []]),
        422, 'date_invalid', "Override-Datum $demandOutOfRange abgelehnt"
    );
    assertShiftError(
        fn() => hogcare_shift_demand_override_reset($db, 1, 11, 1,
            ['stationId' => 1, 'date' => $demandOutOfRange]),
        422, 'date_invalid', "Reset-Datum $demandOutOfRange abgelehnt"
    );
}
foreach (['2026-02-30', 'kein-datum'] as $invalidBound) {
    assertShiftError(
        fn() => hogcare_shift_list($db, 1, 11, $leadRoles, 1,
            $invalidBound, $demandMonday),
        422, 'date_invalid', "Listen-From $invalidBound syntaktisch abgelehnt"
    );
    assertShiftError(
        fn() => hogcare_shift_list($db, 1, 11, $leadRoles, 1,
            $demandMonday, $invalidBound),
        422, 'date_invalid', "Listen-To $invalidBound syntaktisch abgelehnt"
    );
}
foreach (['2000-01-01', '2100-12-31'] as $demandBoundary) {
    hogcare_shift_demand_override_save($db, 1, 11, 1,
        ['stationId' => 1, 'date' => $demandBoundary, 'windows' => []]);
}
$demandMinList = hogcare_shift_list($db, 1, 11, $leadRoles, 1,
    '2000-01-01', '2000-01-01');
assertTrue(in_array('2000-01-01',
    array_column($demandMinList['demandOverrideDays'], 'date'), true),
    'Randdatum 2000-01-01 in Liste');
$demandMaxList = hogcare_shift_list($db, 1, 11, $leadRoles, 1,
    '2100-12-31', null);
assertTrue(in_array('2100-12-31',
    array_column($demandMaxList['demandOverrideDays'], 'date'), true),
    'Randdatum 2100-12-31 in Liste ohne to');
// Wochen am Jahresrand: Bestandsschichten ausserhalb 2000-2100
// lesbar, Override-Marker am Rand ueber die Klemmung enthalten.
$insertPastSlot('1999-12-30');
$insertPastSlot('2101-01-02');
$demandLowerEdgeList = hogcare_shift_list($db, 1, 11, $leadRoles, 1,
    '1999-12-27', '2000-01-02');
assertTrue(in_array('1999-12-30',
    array_column($demandLowerEdgeList['slots'], 'date'), true),
    'Bestandsschicht 1999 in Woche ab 03.01.2000 lesbar');
assertTrue(in_array('2000-01-01',
    array_column($demandLowerEdgeList['demandOverrideDays'], 'date'), true),
    'Override-Marker 2000-01-01 trotz From 1999 enthalten');
$demandUpperEdgeList = hogcare_shift_list($db, 1, 11, $leadRoles, 1,
    '2100-12-27', '2101-01-02');
assertTrue(in_array('2101-01-02',
    array_column($demandUpperEdgeList['slots'], 'date'), true),
    'Bestandsschicht 2101 in Randwoche lesbar');
assertTrue(in_array('2100-12-31',
    array_column($demandUpperEdgeList['demandOverrideDays'], 'date'), true),
    'Override-Marker 2100-12-31 trotz To 2101 enthalten');
// Fenster komplett ausserhalb: Liste ok, aber keine Marker vom
// geklemmten Randtag.
foreach ([['1990-01-01', '1990-01-07'], ['2200-01-03', '2200-01-09']] as $outsideWindow) {
    $demandOutsideList = hogcare_shift_list($db, 1, 11, $leadRoles, 1,
        $outsideWindow[0], $outsideWindow[1]);
    assertTrue($demandOutsideList['demandOverrideDays'] === []
        && $demandOutsideList['demandOverrides'] === [],
        "Fenster {$outsideWindow[0]} ohne Override-Marker");
}
foreach (['2000-01-01', '2100-12-31'] as $demandBoundary) {
    hogcare_shift_demand_override_reset($db, 1, 11, 1,
        ['stationId' => 1, 'date' => $demandBoundary]);
}
// Template-Limit: max. 12 Fenster je Station+Wochentag (Donnerstag
// mit 12 Stundenfenstern fuellen), Update bei 12 bleibt erlaubt,
// Neu und Wechsel (Wochentag wie Station) in die volle Gruppe nicht.
$db->exec("INSERT INTO stations VALUES (4,1,'Zweite Demo-Station',1)");
$demandLimitIds = [];
for ($hour = 0; $hour < 12; $hour++) {
    $demandLimitIds[] = hogcare_shift_demand_template_save($db, 1, 11, 1,
        ['stationId' => 1, 'weekday' => 4,
         'startsAt' => sprintf('%02d:00', $hour), 'endsAt' => sprintf('%02d:00', $hour + 1),
         'minPersons' => 1, 'maxPersons' => 1])['id'];
}
assertShiftErrorContains(
    fn() => hogcare_shift_demand_template_save($db, 1, 11, 1,
        ['stationId' => 1, 'weekday' => 4, 'startsAt' => '12:00', 'endsAt' => '13:00',
         'minPersons' => 1, 'maxPersons' => 1]),
    422, 'windows_invalid',
    ['höchstens 12 Bedarfsfenster pro Station und Wochentag'],
    '13. Template-Fenster an Station+Wochentag abgelehnt'
);
$demandLimitUpdated = hogcare_shift_demand_template_save($db, 1, 11, 1,
    ['id' => $demandLimitIds[0], 'stationId' => 1, 'weekday' => 4,
     'startsAt' => '00:00', 'endsAt' => '01:00', 'minPersons' => 2, 'maxPersons' => 2]);
assertTrue($demandLimitUpdated['minPersons'] === 2,
    'Update eines vorhandenen Fensters bei 12 erlaubt');
$demandLimitFriday = hogcare_shift_demand_template_save($db, 1, 11, 1,
    ['stationId' => 1, 'weekday' => 5, 'startsAt' => '08:00', 'endsAt' => '09:00',
     'minPersons' => 1, 'maxPersons' => 1]);
assertShiftError(
    fn() => hogcare_shift_demand_template_save($db, 1, 11, 1,
        ['id' => $demandLimitFriday['id'], 'stationId' => 1, 'weekday' => 4,
         'startsAt' => '12:00', 'endsAt' => '13:00', 'minPersons' => 1, 'maxPersons' => 1]),
    422, 'windows_invalid', 'Wechsel auf vollen Wochentag abgelehnt'
);
$demandLimitOtherStation = hogcare_shift_demand_template_save($db, 1, 11, 1,
    ['stationId' => 4, 'weekday' => 5, 'startsAt' => '08:00', 'endsAt' => '09:00',
     'minPersons' => 1, 'maxPersons' => 1]);
assertShiftError(
    fn() => hogcare_shift_demand_template_save($db, 1, 11, 1,
        ['id' => $demandLimitOtherStation['id'], 'stationId' => 1, 'weekday' => 4,
         'startsAt' => '12:00', 'endsAt' => '13:00', 'minPersons' => 1, 'maxPersons' => 1]),
    422, 'windows_invalid', 'Wechsel auf volle Station+Wochentag abgelehnt'
);
assertTrue((int)$db->query(
    'SELECT COUNT(*) FROM shift_demand_templates WHERE station_id = 1 AND weekday = 4'
)->fetchColumn() === 12, 'volle Gruppe bleibt bei 12 Fenstern');
// Teilnehmer isActive: Mitgliedschaft, Offboarding-Label, User.
$demandParticipantDate = date('Y-m-d', $demandCursor + 140 * 86400);
$demandParticipantSlot = $create(['date' => $demandParticipantDate])['slotId'];
hogcare_shift_assign($db, 1, 11, 1,
    ['slotId' => $demandParticipantSlot, 'membershipId' => 12]);
$demandParticipant = static function () use ($db, $leadRoles, $demandParticipantDate, $demandParticipantSlot): array {
    $listed = hogcare_shift_list($db, 1, 11, $leadRoles, 1, $demandParticipantDate, $demandParticipantDate);
    $slot = array_values(array_filter(
        $listed['slots'], static fn(array $row): bool => $row['id'] === $demandParticipantSlot
    ))[0];
    return $slot['participants'][0];
};
assertTrue($demandParticipant()['isActive'] === true, 'aktiver Teilnehmer isActive true');
$db->exec("UPDATE tenant_memberships SET offboard_label = 'Z Ehemaliges Mitglied #12' WHERE id = 12");
assertTrue($demandParticipant()['isActive'] === false, 'Offboarding-Label isActive false');
$db->exec('UPDATE tenant_memberships SET offboard_label = NULL WHERE id = 12');
$db->exec('UPDATE users SET is_active = 0 WHERE id = 2');
assertTrue($demandParticipant()['isActive'] === false, 'inaktiver User isActive false');
$db->exec('UPDATE users SET is_active = 1 WHERE id = 2');
$db->exec('UPDATE tenant_memberships SET is_active = 0 WHERE id = 12');
assertTrue($demandParticipant()['isActive'] === false, 'inaktive Mitgliedschaft isActive false');
$db->exec('UPDATE tenant_memberships SET is_active = 1 WHERE id = 12');
// Audit: Aktionen, Entity, sanitizer-taugliche Metadaten ohne notes.
$demandAudit = $db->query(
    "SELECT action, entity_type, entity_id, metadata FROM audit_events
     WHERE action LIKE 'shift_demand.%' ORDER BY id"
)->fetchAll(PDO::FETCH_ASSOC);
$demandAuditActions = array_column($demandAudit, 'action');
foreach (['shift_demand.template_saved', 'shift_demand.template_deleted',
          'shift_demand.override_saved', 'shift_demand.override_reset'] as $action) {
    assertTrue(in_array($action, $demandAuditActions, true), "$action im Audit-Log");
}
foreach ($demandAudit as $row) {
    assertTrue(!str_contains((string)$row['metadata'], 'Früh'),
        'keine notes im Demand-Audit');
}
$demandAuditRow = static function (int $id) use ($db): array {
    $row = $db->query(
        "SELECT action, entity_type, entity_id, metadata FROM audit_events WHERE id = $id"
    )->fetch(PDO::FETCH_ASSOC);
    assertTrue(is_array($row), "Audit-Eintrag $id vorhanden");
    $row['meta'] = json_decode((string)$row['metadata'], true);
    return $row;
};
// Konkreter Update-Eintrag: Zeitwechsel 08-12 -> 08-11, min/max 1/2 -> 2/3.
$demandUpdateAudit = $demandAuditRow($demandUpdateAuditId);
assertTrue($demandUpdateAudit['action'] === 'shift_demand.template_saved'
    && $demandUpdateAudit['entity_type'] === 'shift_demand_template'
    && $demandUpdateAudit['entity_id'] === (string)$demandMondayTemplate['id']
    && $demandUpdateAudit['meta']['station_id'] === 1
    && $demandUpdateAudit['meta']['previous_station_id'] === 1
    && $demandUpdateAudit['meta']['scope'] === 'template'
    && $demandUpdateAudit['meta']['weekday'] === 1
    && $demandUpdateAudit['meta']['previous_weekday'] === 1
    && $demandUpdateAudit['meta']['start_minute'] === 480
    && $demandUpdateAudit['meta']['end_minute'] === 660
    && $demandUpdateAudit['meta']['previous_start_minute'] === 480
    && $demandUpdateAudit['meta']['previous_end_minute'] === 720
    && $demandUpdateAudit['meta']['min_count'] === 2
    && $demandUpdateAudit['meta']['max_count'] === 3
    && $demandUpdateAudit['meta']['previous_min_count'] === 1
    && $demandUpdateAudit['meta']['previous_max_count'] === 2
    && $demandUpdateAudit['meta']['window_count'] === 1
    && $demandUpdateAudit['meta']['previous_window_count'] === 1,
    'template_saved Update-Audit alt/neu rekonstruierbar: ' . $demandUpdateAudit['metadata']);
// Konkreter Delete-Eintrag: Mittwoch 08-12 (min/max 1/2) entfernt,
// Neustand null/0.
$demandDeleteAudit = $demandAuditRow($demandDeleteAuditId);
assertTrue($demandDeleteAudit['action'] === 'shift_demand.template_deleted'
    && $demandDeleteAudit['entity_type'] === 'shift_demand_template'
    && $demandDeleteAudit['entity_id'] === (string)$demandAdminTemplate['id']
    && array_key_exists('station_id', $demandDeleteAudit['meta'])
    && $demandDeleteAudit['meta']['station_id'] === null
    && $demandDeleteAudit['meta']['previous_station_id'] === 1
    && $demandDeleteAudit['meta']['weekday'] === null
    && $demandDeleteAudit['meta']['previous_weekday'] === 3
    && $demandDeleteAudit['meta']['start_minute'] === null
    && $demandDeleteAudit['meta']['end_minute'] === null
    && $demandDeleteAudit['meta']['previous_start_minute'] === 480
    && $demandDeleteAudit['meta']['previous_end_minute'] === 720
    && $demandDeleteAudit['meta']['min_count'] === 0
    && $demandDeleteAudit['meta']['max_count'] === 0
    && $demandDeleteAudit['meta']['previous_min_count'] === 1
    && $demandDeleteAudit['meta']['previous_max_count'] === 2
    && $demandDeleteAudit['meta']['window_count'] === 0
    && $demandDeleteAudit['meta']['previous_window_count'] === 1,
    'template_deleted Audit mit Wochentag/Zeiten des Altstands: ' . $demandDeleteAudit['metadata']);
// Konkrete Override-Eintraege: Save mit Fenster-Code, danach leerer
// Save und Reset mit previous_windows.
$demandOverrideAudit = $demandAuditRow($demandOverrideAuditId);
assertTrue($demandOverrideAudit['action'] === 'shift_demand.override_saved'
    && $demandOverrideAudit['entity_type'] === 'shift_demand_override'
    && $demandOverrideAudit['entity_id'] === '1:' . $demandMonday
    && $demandOverrideAudit['meta']['station_id'] === 1
    && $demandOverrideAudit['meta']['scope'] === 'override'
    && $demandOverrideAudit['meta']['windows'] === ['w0600-0900-2-2']
    && $demandOverrideAudit['meta']['previous_windows'] === []
    // Effektiver Altstand ist das ersetzte Montag-Template 08-11.
    && $demandOverrideAudit['meta']['previous_effective_windows'] === ['w0800-1100-2-3']
    && $demandOverrideAudit['meta']['effective_windows'] === ['w0600-0900-2-2']
    && $demandOverrideAudit['meta']['min_count'] === 2
    && $demandOverrideAudit['meta']['max_count'] === 2
    && $demandOverrideAudit['meta']['previous_min_count'] === 0
    && $demandOverrideAudit['meta']['previous_max_count'] === 0
    && $demandOverrideAudit['meta']['window_count'] === 1
    && $demandOverrideAudit['meta']['previous_window_count'] === 0,
    'override_saved Audit mit windows/previous_windows: ' . $demandOverrideAudit['metadata']);
$demandOverrideEmptyAudit = $demandAuditRow($demandOverrideEmptyAuditId);
assertTrue($demandOverrideEmptyAudit['meta']['windows'] === []
    && $demandOverrideEmptyAudit['meta']['previous_windows'] === ['w0600-0900-2-2']
    && $demandOverrideEmptyAudit['meta']['previous_effective_windows'] === ['w0600-0900-2-2']
    && $demandOverrideEmptyAudit['meta']['effective_windows'] === [],
    'override_saved leer Audit mit previous_windows: ' . $demandOverrideEmptyAudit['metadata']);
$demandOverrideResetAudit = $demandAuditRow($demandOverrideResetAuditId);
assertTrue($demandOverrideResetAudit['action'] === 'shift_demand.override_reset'
    && $demandOverrideResetAudit['entity_id'] === '1:' . $demandMonday
    && $demandOverrideResetAudit['meta']['windows'] === []
    && $demandOverrideResetAudit['meta']['previous_windows'] === ['w2200-0900-1-1']
    // Effektiver Neustand ist das wieder wirksame Montag-Template.
    && $demandOverrideResetAudit['meta']['previous_effective_windows'] === ['w2200-0900-1-1']
    && $demandOverrideResetAudit['meta']['effective_windows'] === ['w0800-1100-2-3'],
    'override_reset Audit mit windows/previous_windows: ' . $demandOverrideResetAudit['metadata']);

$auditActions = $db->query('SELECT action FROM audit_events ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
foreach (['shift.created', 'shift.updated', 'shift.assigned', 'shift.removed', 'shift.self_joined', 'shift.self_left', 'shift.deactivated', 'shift.reactivated', 'shift_demand.template_saved', 'shift_demand.template_deleted', 'shift_demand.override_saved', 'shift_demand.override_reset'] as $action) {
    assertTrue(in_array($action, $auditActions, true), "$action recorded in audit log");
}
assertTrue(hogcare_shift_lock($db) === '', 'SQLite tests do not emit MySQL row-lock syntax');
// #17: Anlagepfade sperren Akteur plus Ziel-Mitgliedschaft
// als eine aufsteigend sortierte Union (hogcare_write_actor), nie den
// Akteur einzeln vor einem Ziel - sonst koennten parallele
// Zuweisungen A->B und B->A verklemmen (Copilot-Fund PR #138).
$shiftLib = (string)file_get_contents(__DIR__ . '/../public/api/shifts-lib.php');
$permissionsLib = (string)file_get_contents(__DIR__ . '/../public/api/permissions-lib.php');
assertTrue(str_contains($permissionsLib, 'array $alsoLockMembershipIds = []'),
    'write_actor nimmt Zusatz-Mitgliedschaften fuer die Union-Sperre');
assertTrue(str_contains($permissionsLib, 'sort($lockIds)')
    && str_contains($permissionsLib, 'ORDER BY id'),
    'Union-Sperre aufsteigend sortiert in einer Abfrage');
assertTrue(!str_contains($shiftLib, 'hogcare_shift_lock_membership'),
    'keine Einzel-Sperre der Ziel-Mitgliedschaft mehr');
foreach (["hogcare_shift_write_actor(\$db, \$tenantId, \$actorMembershipId, \$actorUserId, 'shifts.assign', [\$memberId])"] as $call) {
    assertTrue(str_contains($shiftLib, $call), "Union-Sperre im Anlagepfad: $call");
}
// Sperrreihenfolge: Union-Sperre (im write_actor) vor der Slot-Sperre,
// sonst rutscht eine uncommittete Teilnahme an der Team-Blocker-
// Zaehlung vorbei.
foreach (['hogcare_shift_join', 'hogcare_shift_leave', 'hogcare_shift_assign',
          'hogcare_shift_remove'] as $fn) {
    $start = strpos($shiftLib, "function $fn(");
    $body = substr($shiftLib, $start, strpos($shiftLib, "\nfunction ", $start) - $start);
    $lockPos = strpos($body, 'hogcare_shift_write_actor');
    $slotPos = strpos($body, 'hogcare_shift_slot($db, $tenantId, $slotId, true)');
    assertTrue($lockPos !== false && $slotPos !== false && $lockPos < $slotPos,
        "Mitgliedschafts-Sperre vor Slot-Sperre in $fn");
}
$systemTimezone = date_default_timezone_get();
date_default_timezone_set('UTC');
// Feste Berliner Zeit kurz nach Mitternacht (UTC noch Vortag), damit
// der Test nicht von der Ausfuehrungs-Uhrzeit abhaengt.
$berlinNow = new DateTimeImmutable('2026-07-02 00:30:00', new DateTimeZone('Europe/Berlin'));
assertTrue(hogcare_shift_is_past([
    'shift_date' => '2026-07-01',
    'starts_at' => '23:00:00',
    'ends_at' => '23:59:00',
], $berlinNow), 'past check uses Berlin local time regardless of PHP default timezone');
assertTrue(!hogcare_shift_is_past([
    'shift_date' => '2026-07-01',
    'starts_at' => '23:00:00',
    'ends_at' => '01:00:00',
], $berlinNow), 'running shift is not past and stays open for person change');
assertTrue(!hogcare_shift_is_past([
    'shift_date' => '2026-07-02',
    'starts_at' => '23:00:00',
    'ends_at' => '23:59:00',
], $berlinNow), 'later shift today is not past');
date_default_timezone_set($systemTimezone);
$shiftCalendar = (string)file_get_contents(__DIR__ . '/../src/features/shifts/ShiftCalendar.tsx');
assertTrue(
    str_contains($shiftCalendar, 'min={editingId === null ? localDateString() : undefined}'),
    'running overnight shift stays editable (date min only on create)'
);
assertTrue(
    str_contains($shiftCalendar, "event.key !== 'Tab'")
        && str_contains($shiftCalendar, 'dialogElement.contains(document.activeElement)')
        && str_contains($shiftCalendar, "document.addEventListener('keydown', onKeyDown, true)"),
    'confirmation dialog traps keyboard focus (aria-modal)'
);
assertTrue(
    str_contains($shiftCalendar, 'returnFocusRef.current = document.activeElement')
        && str_contains($shiftCalendar, 'opener.focus({ preventScroll: true })')
        // Vier Bestaetigungsaktionen: Schicht loeschen, Bedarfs-
        // Template-Fenster loeschen, Override zuruecksetzen und
        // ungespeicherte Bedarfs-Eingaben verwerfen (#211).
        // Detail ist reine Ansicht, Person nur im Formular (#178).
        && substr_count($shiftCalendar, 'openConfirmation({') === 4,
    'confirmation dialog returns focus to the opening button'
);
assertTrue(
    substr_count($shiftCalendar, 'closeConfirmation') >= 3
        && str_contains($shiftCalendar, 'onClick={closeConfirmation}'),
    'cancelling the confirmation dialog clears its error message'
);
echo "shift tests ok\n";
