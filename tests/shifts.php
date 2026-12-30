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

assertTrue(hogcare_role_can('stationsleitung', 'shifts.manage'), 'Stationsleitung kann verwalten');
assertTrue(hogcare_role_can('stationsleitung', 'shifts.assign'), 'Stationsleitung kann zuteilen');
// Sichtbar fuer alle Rollen, editierbar nur Admin/Stationsleitung/
// Stationspersonal (Entscheidung 29.12.).
foreach (['shifts.manage', 'shifts.assign', 'shifts.participate'] as $permission) {
    assertTrue(hogcare_role_can('stationspersonal', $permission), "Stationspersonal kann $permission");
}
foreach (['innenpaeppler', 'aussenpaeppler', 'labor', 'tierarzt'] as $role) {
    assertTrue(hogcare_role_can($role, 'shifts.view'), "$role sieht Schichten");
    foreach (['shifts.manage', 'shifts.assign', 'shifts.participate'] as $permission) {
        assertTrue(!hogcare_role_can($role, $permission), "$role ohne $permission");
    }
}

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

$auditActions = $db->query('SELECT action FROM audit_events ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
foreach (['shift.created', 'shift.updated', 'shift.assigned', 'shift.removed', 'shift.self_joined', 'shift.self_left', 'shift.deactivated', 'shift.reactivated'] as $action) {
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
        // Nur noch eine Bestaetigungsaktion (Loeschen): Detail ist reine
        // Ansicht, Person wird nur im Formular geaendert (#178).
        && substr_count($shiftCalendar, 'openConfirmation({') === 1,
    'confirmation dialog returns focus to the opening button'
);
assertTrue(
    substr_count($shiftCalendar, 'closeConfirmation') >= 3
        && str_contains($shiftCalendar, 'onClick={closeConfirmation}'),
    'cancelling the confirmation dialog clears its error message'
);
echo "shift tests ok\n";
