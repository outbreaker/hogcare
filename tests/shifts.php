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
    'label' => 'Frühschicht', 'startsAt' => '08:00', 'endsAt' => '12:00', 'capacity' => 2,
];
foreach ([
    [['date' => '2026-02-30'], 'date_invalid'],
    [['startsAt' => '25:00'], 'time_invalid'],
    [['startsAt' => '08:00', 'endsAt' => '08:00'], 'time_invalid'],
    [['capacity' => 0], 'capacity_invalid'],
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
$db->exec("CREATE TABLE shift_slots (
    id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, station_id INTEGER NOT NULL,
    shift_date TEXT NOT NULL, label TEXT NOT NULL, notes TEXT NULL, starts_at TEXT NOT NULL, ends_at TEXT NOT NULL,
    capacity INTEGER NOT NULL, is_active INTEGER NOT NULL DEFAULT 1,
    created_by_membership_id INTEGER NOT NULL, updated_by_membership_id INTEGER NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (tenant_id, id),
    FOREIGN KEY (tenant_id, station_id) REFERENCES stations(tenant_id, id),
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
// Jede Fixture-Schicht an einem eigenen Tag: doppelte Schicht und
// Doppelbelegung werden serverseitig abgelehnt (#178), identische
// Fixtures am selben Tag waeren jetzt echte Konflikte.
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
         VALUES (1, 1, ?, ?, ?, ?, 2, 11, 11)'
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

$capacitySlot = $create(['capacity' => 2])['slotId'];
hogcare_shift_assign($db, 1, 11, 1, ['slotId' => $capacitySlot, 'membershipId' => 12]);
hogcare_shift_assign($db, 1, 11, 1, ['slotId' => $capacitySlot, 'membershipId' => 13]);
$db->exec("UPDATE tenant_memberships SET offboard_label = 'Z Ehemaliges Mitglied #12' WHERE id = 12");
$maskedSlots = hogcare_shift_list($db, 1, 11, $leadRoles)['slots'];
$maskedSlot = array_values(array_filter($maskedSlots, static fn($s) => $s['id'] === $capacitySlot))[0];
assertTrue(array_column($maskedSlot['participants'], 'membershipId') === [13, 12]
    && $maskedSlot['participants'][1]['displayName'] === 'Z Ehemaliges Mitglied #12',
    'shift participants use pseudonym for display and sorting');
$db->exec('UPDATE tenant_memberships SET offboard_label = NULL WHERE id = 12');
assertShiftError(
    fn() => hogcare_shift_update($db, 1, 11, 1, [
        'slotId' => $capacitySlot, 'stationId' => 1, 'date' => $capacityDate,
        'label' => 'Frühschicht', 'startsAt' => '08:00', 'endsAt' => '12:00', 'capacity' => 1,
    ]),
    409,
    'capacity_below_occupancy',
    'capacity cannot be reduced below occupancy'
);
$updatedCapacity = hogcare_shift_update($db, 1, 11, 1, [
    'slotId' => $capacitySlot, 'stationId' => 1, 'date' => $capacityDate,
    'label' => 'Frühschicht geändert', 'startsAt' => '07:00', 'endsAt' => '12:00', 'capacity' => 2,
]);
assertTrue($updatedCapacity['slotId'] === $capacitySlot, 'manager can update future slot');
assertShiftError(
    fn() => hogcare_shift_update($db, 1, 11, 1, [
        'slotId' => $capacitySlot, 'stationId' => 1,
        'date' => date('Y-m-d', time() - 86400),
        'label' => 'Frühschicht', 'startsAt' => '08:00', 'endsAt' => '12:00', 'capacity' => 2,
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

$selfSlot = $create(['capacity' => 2])['slotId'];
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

$substitutionSlot = $create(['capacity' => 1])['slotId'];
hogcare_shift_assign($db, 1, 11, 1, ['slotId' => $substitutionSlot, 'membershipId' => 12]);
hogcare_shift_substitute($db, 1, 11, 1, [
    'slotId' => $substitutionSlot, 'membershipId' => 12, 'replacementMembershipId' => 13,
]);
$substituteRows = $db->query("SELECT membership_id, ended_at, replaces_membership_id FROM shift_participations WHERE slot_id = $substitutionSlot ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
assertTrue(count($substituteRows) === 2 && $substituteRows[0]['ended_at'] !== null, 'substitution keeps original history');
assertTrue((int)$substituteRows[1]['membership_id'] === 13 && (int)$substituteRows[1]['replaces_membership_id'] === 12, 'replacement linked to replaced membership');
assertShiftError(
    fn() => hogcare_shift_remove($db, 1, 11, 1, ['slotId' => $substitutionSlot, 'membershipId' => 12]),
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
        'label' => 'Frühschicht', 'startsAt' => '08:00', 'endsAt' => '12:00', 'capacity' => 2,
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
        'label' => 'Frühschicht', 'startsAt' => '08:00', 'endsAt' => '12:00', 'capacity' => 2,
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
        'label' => 'Frühschicht', 'startsAt' => '08:00', 'endsAt' => '12:00', 'capacity' => 2,
    ]),
    409,
    'shift_inactive',
    'deactivated slot cannot be edited back into service'
);
$adminSlot = $create(['capacity' => 2])['slotId'];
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

// Konfliktpruefung serverseitig in der Transaktion (#178): doppelte
// Schicht und Doppelbelegung, auch Uebernacht; Anschluss ist frei.
$conflictDate = date('Y-m-d', time() + 30 * 86400);
$conflictNext = date('Y-m-d', time() + 31 * 86400);
$conflictSlot = $create(['date' => $conflictDate, 'label' => 'Konflikt A', 'capacity' => 2])['slotId'];
assertShiftError(
    fn() => $create(['date' => $conflictDate, 'label' => ' konflikt   a ']),
    409,
    'shift_duplicate',
    'duplicate slot rejected server-side (normalized label)'
);
hogcare_shift_assign($db, 1, 11, 1, ['slotId' => $conflictSlot, 'membershipId' => 12]);
$overlapSlot = $create([
    'date' => $conflictDate, 'label' => 'Konflikt B',
    'startsAt' => '10:00', 'endsAt' => '14:00', 'capacity' => 2,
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
assertShiftError(
    fn() => hogcare_shift_update($db, 1, 11, 1, [
        'slotId' => $overlapSlot, 'stationId' => 1, 'date' => $conflictDate,
        'label' => 'Konflikt A', 'startsAt' => '08:00', 'endsAt' => '12:00', 'capacity' => 2,
    ]),
    409,
    'shift_duplicate',
    'update into duplicate slot rejected'
);
$adjacentSlot = $create([
    'date' => $conflictDate, 'label' => 'Konflikt C',
    'startsAt' => '12:00', 'endsAt' => '16:00', 'capacity' => 2,
])['slotId'];
hogcare_shift_assign($db, 1, 11, 1, ['slotId' => $adjacentSlot, 'membershipId' => 12]);
assertShiftError(
    fn() => hogcare_shift_update($db, 1, 11, 1, [
        'slotId' => $adjacentSlot, 'stationId' => 1, 'date' => $conflictDate,
        'label' => 'Konflikt C', 'startsAt' => '11:00', 'endsAt' => '15:00', 'capacity' => 2,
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
    'startsAt' => '22:00', 'endsAt' => '06:00', 'capacity' => 2,
])['slotId'];
hogcare_shift_assign($db, 1, 11, 1, ['slotId' => $nightSlot, 'membershipId' => 13]);
$earlySlot = $create([
    'date' => $conflictNext, 'label' => 'Frühdienst',
    'startsAt' => '05:00', 'endsAt' => '09:00', 'capacity' => 2,
])['slotId'];
assertShiftError(
    fn() => hogcare_shift_assign($db, 1, 11, 1, ['slotId' => $earlySlot, 'membershipId' => 13]),
    409,
    'shift_person_conflict',
    'overnight double booking into next day rejected'
);
$subConflictDate = date('Y-m-d', time() + 32 * 86400);
$subSlotA = $create(['date' => $subConflictDate, 'label' => 'Vertretung A', 'capacity' => 2])['slotId'];
$subSlotB = $create([
    'date' => $subConflictDate, 'label' => 'Vertretung B',
    'startsAt' => '10:00', 'endsAt' => '14:00', 'capacity' => 2,
])['slotId'];
hogcare_shift_assign($db, 1, 11, 1, ['slotId' => $subSlotA, 'membershipId' => 12]);
hogcare_shift_assign($db, 1, 11, 1, ['slotId' => $subSlotB, 'membershipId' => 13]);
assertShiftError(
    fn() => hogcare_shift_substitute($db, 1, 11, 1, [
        'slotId' => $subSlotA, 'membershipId' => 12, 'replacementMembershipId' => 13,
    ]),
    409,
    'shift_person_conflict',
    'substitute double booking rejected'
);

$auditActions = $db->query('SELECT action FROM audit_events ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
foreach (['shift.created', 'shift.updated', 'shift.assigned', 'shift.removed', 'shift.self_joined', 'shift.self_left', 'shift.substituted', 'shift.deactivated'] as $action) {
    assertTrue(in_array($action, $auditActions, true), "$action recorded in audit log");
}
assertTrue(hogcare_shift_lock($db) === '', 'SQLite tests do not emit MySQL row-lock syntax');
// #17: Anlagepfade sperren Akteur plus Ziel-/Ersatz-Mitgliedschaften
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
foreach (["hogcare_shift_write_actor(\$db, \$tenantId, \$actorMembershipId, \$actorUserId, 'shifts.assign', [\$memberId])",
          "hogcare_shift_write_actor(\$db, \$tenantId, \$actorMembershipId, \$actorUserId, 'shifts.assign', [\$memberId, \$replacementId])"] as $call) {
    assertTrue(str_contains($shiftLib, $call), "Union-Sperre im Anlagepfad: $call");
}
// Sperrreihenfolge: Union-Sperre (im write_actor) vor der Slot-Sperre,
// sonst rutscht eine uncommittete Teilnahme an der Team-Blocker-
// Zaehlung vorbei.
foreach (['hogcare_shift_join', 'hogcare_shift_leave', 'hogcare_shift_assign',
          'hogcare_shift_remove', 'hogcare_shift_substitute'] as $fn) {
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
], $berlinNow), 'running shift is not past and stays open for substitution');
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
        && substr_count($shiftCalendar, 'openConfirmation({') === 2,
    'confirmation dialog returns focus to the opening button'
);
assertTrue(
    substr_count($shiftCalendar, 'closeConfirmation') >= 3
        && str_contains($shiftCalendar, 'onClick={closeConfirmation}'),
    'cancelling the confirmation dialog clears its error message'
);
echo "shift tests ok\n";
