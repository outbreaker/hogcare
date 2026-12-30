<?php
declare(strict_types=1);
foreach (['case-history', 'case-clinical', 'case-assignments', 'teams', 'places', 'shifts', 'lab', 'stations'] as $lib) {
    require_once __DIR__ . '/../public/api/' . $lib . '-lib.php';
}
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDERR, "write revocation tests require sqlite\n");
    exit(1);
}
$db = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY)');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, is_active INTEGER NOT NULL)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, is_active INTEGER NOT NULL, offboarded_at TEXT, offboard_label TEXT)');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)');
$db->exec('CREATE TABLE cases (id INTEGER PRIMARY KEY, tenant_id INTEGER, status TEXT)');
$db->exec("INSERT INTO cases VALUES (1,1,'aktiv')");
$db->exec('CREATE TABLE case_assignments (id INTEGER PRIMARY KEY, tenant_id INTEGER, case_id INTEGER,
    membership_id INTEGER, phase TEXT, ended_at TEXT)');
$db->exec("INSERT INTO case_assignments VALUES (1,1,1,1,'aussen',NULL)");
$db->exec('CREATE TABLE teams (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, is_active INTEGER)');
$db->exec("INSERT INTO teams VALUES (1,1,'Demo',1)");
$db->exec('CREATE TABLE team_members (tenant_id INTEGER, team_id INTEGER, membership_id INTEGER, team_role TEXT)');
$db->exec("INSERT INTO team_members VALUES (1,1,1,'member')");
$db->exec('INSERT INTO tenants VALUES (1)');
$db->exec('INSERT INTO users VALUES (1,1)');
$db->exec('INSERT INTO tenant_memberships VALUES (1,1,1,1,NULL,NULL)');
$db->exec("INSERT INTO membership_roles VALUES (1,'admin'),(1,'aussenpaeppler')");
$actor = ['id' => 1, 'membershipId' => 1, 'userId' => 1, 'tenantId' => 1,
    'roles' => ['admin', 'aussenpaeppler'], 'permissions' => ['*']];
[$historyErrors, $history] = hogcare_history_validate([
    'entryType' => 'weight', 'occurredAt' => '2026-12-24T09:00',
    'weightGrams' => 400, 'idempotencyKey' => 'revocation-history-1',
], new DateTimeImmutable('2026-12-25 10:00:00', new DateTimeZone('Europe/Berlin')));
if ($historyErrors !== []) { throw new RuntimeException('invalid history fixture'); }
$clinical = [
    'entryType' => 'treatment', 'entryKind' => 'normal', 'occurredAt' => '2026-12-24 09:00:00',
    'listItemId' => null, 'listKey' => null, 'freeText' => 'Demo',
    'correctsEntryId' => null, 'correctionReason' => null, 'idempotencyKey' => 'revocation-clinical-1',
];
$place = ['stationId' => 1, 'name' => 'Demo Platz', 'locationKind' => 'innen',
    'capacity' => 1, 'purposes' => ['box'], 'isActive' => true];
$shift = ['stationId' => 1, 'date' => '2099-01-01', 'label' => 'Demo',
    'startsAt' => '10:00', 'endsAt' => '12:00', 'capacity' => 1];
$assignment = ['caseId' => 1, 'membershipId' => 2, 'expectedCurrentAssignmentId' => null];
$mutations = [
    'history' => fn() => hogcare_history_create($db, 1, $actor, 1, $history),
    'history correction' => fn() => hogcare_history_create($db, 1, $actor, 1,
        array_replace($history, ['entryKind' => 'correction', 'correctsEntryId' => 1, 'correctionReason' => 'Demo'])),
    'clinical' => fn() => hogcare_clinical_create($db, 1, $actor, 1, $clinical),
    'clinical correction' => fn() => hogcare_clinical_create($db, 1, $actor, 1,
        array_replace($clinical, ['entryKind' => 'correction', 'correctsEntryId' => 1, 'correctionReason' => 'Demo'])),
    'assign' => fn() => hogcare_case_assign($db, 1, 1, $actor['roles'], 1, $assignment),
    'unassign' => fn() => hogcare_case_unassign($db, 1, 1, $actor['roles'], 1, $assignment),
    'decline' => fn() => hogcare_case_decline($db, 1, 1, $actor['roles'], 1,
        ['caseId' => 1, 'expectedCurrentAssignmentId' => 1, 'reason' => 'Demo']),
    'close' => fn() => hogcare_case_close($db, 1, 1, $actor['roles'], 1, ['caseId' => 1, 'closureType' => 'tod']),
    'release' => fn() => hogcare_case_mark_release($db, 1, 1, $actor['roles'], 1, ['caseId' => 1]),
    'team create' => fn() => hogcare_teams_create($db, $actor, 'Demo'),
    'team rename' => fn() => hogcare_teams_rename($db, $actor, 1, 'Demo'),
    'team deactivate' => fn() => hogcare_teams_set_active($db, $actor, 1, false),
    'team add' => fn() => hogcare_teams_member_change($db, $actor, 1, 2, 'add', 'member'),
    'team role' => fn() => hogcare_teams_member_change($db, $actor, 1, 2, 'setRole', 'member'),
    'team remove' => fn() => hogcare_teams_member_change($db, $actor, 1, 2, 'remove'),
    'case intake' => fn() => hogcare_cases_create($db, 1, 1, 1, ['idempotencyKey' => 'revocation-case-1'], 1),
    'place create' => fn() => hogcare_place_create($db, 1, 1, true, $place),
    'place update' => fn() => hogcare_place_update($db, 1, 1, 1, true, $place),
    'place deactivate' => fn() => hogcare_place_deactivate($db, 1, 1, 1, true),
    'shift create' => fn() => hogcare_shift_create($db, 1, 1, 1, $shift),
    'shift update' => fn() => hogcare_shift_update($db, 1, 1, 1, $shift + ['slotId' => 1]),
    'shift deactivate' => fn() => hogcare_shift_deactivate($db, 1, 1, 1, ['slotId' => 1]),
    'shift reactivate' => fn() => hogcare_shift_reactivate($db, 1, 1, 1, ['slotId' => 1]),
    'shift join' => fn() => hogcare_shift_join($db, 1, 1, 1, 1),
    'shift leave' => fn() => hogcare_shift_leave($db, 1, 1, 1, ['slotId' => 1]),
    'shift assign' => fn() => hogcare_shift_assign($db, 1, 1, 1, ['slotId' => 1, 'membershipId' => 2]),
    'shift remove' => fn() => hogcare_shift_remove($db, 1, 1, 1, ['slotId' => 1, 'membershipId' => 2]),
    'demand template save' => fn() => hogcare_shift_demand_template_save($db, 1, 1, 1,
        ['stationId' => 1, 'weekday' => 1, 'startsAt' => '16:00', 'endsAt' => '19:00', 'minPersons' => 1, 'maxPersons' => 1]),
    'demand template delete' => fn() => hogcare_shift_demand_template_delete($db, 1, 1, 1, ['id' => 1]),
    'demand override save' => fn() => hogcare_shift_demand_override_save($db, 1, 1, 1,
        ['stationId' => 1, 'date' => '2099-01-01', 'windows' => []]),
    'demand override reset' => fn() => hogcare_shift_demand_override_reset($db, 1, 1, 1,
        ['stationId' => 1, 'date' => '2099-01-01']),
    'sample create' => fn() => hogcare_lab_create($db, 1, $actor,
        ['caseId' => 1, 'targetKind' => 'labor', 'sampleType' => 'kot', 'idempotencyKey' => 'revocation-sample-1']),
    'sample receive' => fn() => hogcare_lab_receive($db, 1, $actor, 1),
    'sample finding' => fn() => hogcare_lab_finding($db, 1, $actor, 1, ['finding' => 'Demo']),
    'sample reject' => fn() => hogcare_lab_reject($db, 1, $actor, 1, ['reason' => 'Demo']),
    'sample cancel' => fn() => hogcare_lab_cancel($db, 1, $actor, 1),
    'contact save' => fn() => hogcare_case_contact_save($db, 1, 1, $actor['roles'], 1, 1, ['name' => 'Demo']),
    'contact remove' => fn() => hogcare_case_contact_save($db, 1, 1, $actor['roles'], 1, 1, [], null, null, true),
    'station write' => fn() => hogcare_station_write($db, 1, 1, 1, fn() => throw new LogicException('domain_reached')),
    'clinical list' => fn() => hogcare_clinical_list_write($db, 1, 1, 1, []),
];
foreach (['membership', 'user', 'roles'] as $revocation) {
    $db->exec('UPDATE tenant_memberships SET is_active = 1');
    $db->exec('UPDATE users SET is_active = 1');
    $db->exec('DELETE FROM membership_roles');
    if ($revocation !== 'roles') { $db->exec("INSERT INTO membership_roles VALUES (1,'admin'),(1,'aussenpaeppler')"); }
    if ($revocation === 'membership') { $db->exec('UPDATE tenant_memberships SET is_active = 0'); }
    if ($revocation === 'user') { $db->exec('UPDATE users SET is_active = 0'); }
    foreach ($mutations as $name => $mutate) {
        try {
            $mutate();
            throw new LogicException('unexpected_success');
        } catch (Throwable $e) {
            $forbidden = $e instanceof PDOException || ($e instanceof LogicException && !$e instanceof DomainException)
                || (($e->status ?? null) !== null && !in_array($e->status, [403, 404], true))
                || ($e instanceof InvalidArgumentException && !$e instanceof DomainException)
                || (($e->status ?? null) === null && !in_array($e->getMessage(), [
                    'history_forbidden', 'clinical_forbidden', 'case_not_found',
                    'cases_forbidden', 'clinical_list_forbidden',
                ], true));
            if ($forbidden || $db->inTransaction()) {
                fwrite(STDERR, "FAIL: $revocation / $name: " . $e->getMessage() . "\n");
                exit(1);
            }
        }
    }
}
echo 'write revocation tests ok (' . count($mutations) . " mutations, membership/user/roles)\n";
