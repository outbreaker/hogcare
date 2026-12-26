<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/bootstrap.php';
require_once __DIR__ . '/../public/api/medication-lib.php';

function medAssert(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $message);
}
function medValues(array $v): array {
    [$errors, $values] = hogcare_medication_validate($v);
    medAssert($errors === [], 'unexpected validation errors: ' . json_encode($errors));
    return $values;
}
function medThrows(callable $fn, string $class, ?string $message = null): void {
    try { $fn(); } catch (Throwable $e) {
        if ($e instanceof $class && ($message === null || $e->getMessage() === $message)) return;
        throw $e;
    }
    throw new RuntimeException("expected $class $message");
}

$now = intdiv(time(), 60) * 60;
$base = ['action'=>'order','idempotencyKey'=>'medication-order-1','name'=>'Demo', 'dosage'=>'1,25', 'unit'=>'ml', 'application'=>'oral', 'intervalMinutes'=>2, 'startsAt'=>gmdate('Y-m-d\TH:i:s\Z', $now), 'endsAt'=>gmdate('Y-m-d\TH:i:s\Z', $now + 7200), 'reason'=>'Anordnung'];
medAssert(medValues($base)['dosage'] === '1.25', 'German decimal normalized');
foreach (['0','-1','foo','1 ml','1,2.3',''] as $dose) {
    [$errors] = hogcare_medication_validate(array_replace($base, ['dosage'=>$dose]));
    medAssert(isset($errors['dosage']), 'invalid dose rejected');
}
[$errors] = hogcare_medication_validate(array_replace($base, ['unit'=>'', 'startsAt'=>'2026-03-29T02:30']));
medAssert(isset($errors['unit'], $errors['startsAt']), 'missing unit and ambiguous local time rejected');
[$errors] = hogcare_medication_validate(array_replace($base, ['endsAt'=>null]));
medAssert(isset($errors['endsAt']), 'end is required');
[$errors] = hogcare_medication_validate(array_replace($base, ['endsAt'=>$base['startsAt']]));
medAssert(isset($errors['endsAt']), 'end must follow start');
medAssert(hogcare_medication_time('2026-10-25T02:30:00+02:00') !== hogcare_medication_time('2026-10-25T02:30:00+01:00'), 'DST offsets distinguish repeated hour');
medAssert(hogcare_medication_time('2026-02-31T02:30:00+01:00') === null, 'invalid date rejected');
medAssert(hogcare_medication_time('2026-10-25T02:30:01+01:00') === null, 'seconds rejected');
$validationEvent = ['action'=>'event','idempotencyKey'=>'missing-reason-1','orderId'=>1,'versionId'=>1,'dueAt'=>'2026-10-25T01:00Z','administeredAt'=>'2026-10-25T02:00Z'];
foreach (['vergessen','verspaetet','abgelehnt'] as $status) {
    [$errors] = hogcare_medication_validate($validationEvent + ['status'=>$status, 'reason'=>'  ']);
    medAssert(isset($errors['reason']), "$status needs reason");
    [$errors] = hogcare_medication_validate(['action'=>'correct','idempotencyKey'=>'missing-reason-2','orderId'=>1,'eventId'=>1,'eventVersionId'=>1,'kind'=>'correction','status'=>$status,'administeredAt'=>'2026-10-25T02:00Z','reason'=>'  ']);
    medAssert(isset($errors['reason']), "$status correction needs reason");
}
[$errors] = hogcare_medication_validate($validationEvent + ['status'=>'gegeben']);
medAssert(!isset($errors['reason']), 'given reason optional');

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) throw new RuntimeException('pdo_sqlite required');
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
foreach ([
    'CREATE TABLE tenants (id INTEGER PRIMARY KEY)',
    'CREATE TABLE users (id INTEGER PRIMARY KEY, is_active INTEGER, display_name TEXT)',
    'CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT)',
    'CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)',
    'CREATE TABLE cases (id INTEGER PRIMARY KEY, tenant_id INTEGER, status TEXT)',
    'CREATE TABLE case_assignments (id INTEGER PRIMARY KEY, tenant_id INTEGER, case_id INTEGER, membership_id INTEGER, ended_at TEXT)',
    'CREATE TABLE audit_events (id INTEGER PRIMARY KEY, tenant_id INTEGER, actor_user_id INTEGER, action TEXT, event_type TEXT, entity_type TEXT, entity_id TEXT, metadata TEXT)',
    'CREATE TABLE case_medication_records (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER, case_id INTEGER, author_membership_id INTEGER, action TEXT, order_id INTEGER, target_id INTEGER, payload TEXT, warnings TEXT, idempotency_key TEXT, recorded_at TEXT, UNIQUE(tenant_id,idempotency_key))',
    "CREATE TRIGGER medication_no_update BEFORE UPDATE ON case_medication_records BEGIN SELECT RAISE(ABORT, 'append-only'); END",
    "CREATE TRIGGER medication_no_delete BEFORE DELETE ON case_medication_records BEGIN SELECT RAISE(ABORT, 'append-only'); END",
    'INSERT INTO tenants VALUES (1),(2)',
    "INSERT INTO users VALUES (1,1,'Station'),(2,1,'Pflege'),(3,1,'Labor'),(4,1,'Tierarzt'),(5,1,'Fremd'),(6,1,'Leitung')",
    'INSERT INTO tenant_memberships VALUES (1,1,1,1,NULL,NULL),(2,1,2,1,NULL,NULL),(3,1,3,1,NULL,NULL),(4,1,4,1,NULL,NULL),(5,2,5,1,NULL,NULL),(6,1,6,1,NULL,NULL)',
    "INSERT INTO membership_roles VALUES (1,'stationspersonal'),(2,'innenpaeppler'),(3,'labor'),(4,'tierarzt'),(5,'stationspersonal'),(6,'stationsleitung')",
    "INSERT INTO cases VALUES (1,1,'aktiv'),(2,1,'aktiv'),(3,2,'aktiv')",
    'INSERT INTO case_assignments VALUES (1,1,1,2,NULL)',
] as $sql) $db->exec($sql);
$staff = ['id'=>1,'userId'=>1,'roles'=>['stationspersonal']];
$carer = ['id'=>2,'userId'=>2,'roles'=>['innenpaeppler']];
$labor = ['id'=>3,'userId'=>3,'roles'=>['labor']];
$vet = ['id'=>4,'userId'=>4,'roles'=>['tierarzt']];
$lead = ['id'=>6,'userId'=>6,'roles'=>['stationsleitung']];
$tick = $now;
$write = static function (array $actor, array $v, int $case = 1) use ($db, &$tick): array {
    return hogcare_medication_write($db, 1, $actor, $case, medValues($v), new DateTimeImmutable('@' . $tick));
};
$order = $write($staff, $base)['result']['id'];
$state = hogcare_medication_state(hogcare_medication_rows($db, 1, 1), new DateTimeImmutable('@' . $now));
medAssert($state['due'][0]['dueAt'] === $base['startsAt'], 'initial current-minute occurrence retained');
medAssert($state['orders'][0]['nextDueAt'] === $base['startsAt'], 'next pending due time exposed');
medAssert($write($staff, $base)['replayed'], 'same request replays');
medThrows(fn() => $write($staff, array_replace($base, ['dosage'=>'2'])), RuntimeException::class, 'idempotency_conflict');
medThrows(fn() => $write($staff, array_replace($base, ['idempotencyKey'=>'old-start-00001', 'startsAt'=>gmdate('Y-m-d\TH:i:s\Z', $now - 60)])), RuntimeException::class, 'invalid_start');
medThrows(fn() => hogcare_medication_get($db, 1, $labor, 1), DomainException::class);
medThrows(fn() => hogcare_medication_get($db, 1, $carer, 2), DomainException::class);
medThrows(fn() => hogcare_medication_get($db, 1, $staff, 3), DomainException::class);
medThrows(fn() => $write($carer, array_replace($base, ['idempotencyKey'=>'carer-order-0001'])), RuntimeException::class, 'forbidden');
$vetOrder = $write($vet, array_replace($base, ['idempotencyKey'=>'vet-order-0001','name'=>'  dEmO  ']))['result']['id'];
medAssert($vetOrder !== $order, 'vet can order');
medAssert($write($lead, array_replace($base, ['idempotencyKey'=>'lead-order-0001','name'=>'Anderes Präparat']))['result']['id'] > 0, 'station lead can order');
$event = ['action'=>'event','idempotencyKey'=>'med-event-0001','orderId'=>$order,'versionId'=>$order,'dueAt'=>gmdate('Y-m-d\TH:i:s\Z', $now), 'administeredAt'=>gmdate('Y-m-d\TH:i:s\Z', $now), 'status'=>'gegeben'];
medThrows(fn() => $write($carer, $event), RuntimeException::class, 'forbidden');
medThrows(fn() => $write($staff, array_replace($event, ['idempotencyKey'=>'wrong-case-version','versionId'=>$vetOrder])), RuntimeException::class, 'stale_version');
medThrows(fn() => $write($staff, ['action'=>'grant','idempotencyKey'=>'bad-grant-00001','personId'=>4,'reason'=>'Demo']), RuntimeException::class, 'conflict');
$grant = ['action'=>'grant','idempotencyKey'=>'med-grant-0001','personId'=>2,'reason'=>'Demo'];
$write($staff, $grant);
medAssert($write($staff, $grant)['replayed'], 'grant replays without recomputing assignment');
$detail = hogcare_medication_get($db, 1, $staff, 1);
medAssert($detail['eligibleAssignee']['personId'] === 2 && $detail['grants'][0]['active'], 'active foster exposed for grant');
medAssert(isset($detail['eligibleAssignee']['displayName']), 'staff can see eligible assignee name');
$carerDetail = hogcare_medication_get($db, 1, $carer, 1);
medAssert($carerDetail['eligibleAssignee']['personId'] === 2 && !isset($carerDetail['eligibleAssignee']['displayName']), 'assigned carer sees own grant without name disclosure');
$vetDetail = hogcare_medication_get($db, 1, $vet, 1);
medAssert($vetDetail['eligibleAssignee'] === null, 'vet does not receive assignee identity');
medThrows(fn() => $write($carer, array_replace($event, ['idempotencyKey'=>'before-start-0001','administeredAt'=>gmdate('Y-m-d\TH:i:s\Z', $now - 60)])), RuntimeException::class, 'invalid_administration');
medThrows(fn() => $write($carer, array_replace($event, ['idempotencyKey'=>'after-end-000001','administeredAt'=>gmdate('Y-m-d\TH:i:s\Z', $now + 7260)])), RuntimeException::class, 'invalid_administration');
medThrows(fn() => $write($staff, array_replace($event, ['idempotencyKey'=>'missed-at-due-001','status'=>'vergessen','reason'=>'Grund'])), RuntimeException::class, 'invalid_administration');

$minuteOrder = array_replace($base, [
    'idempotencyKey'=>'minute-window-order',
    'name'=>'Minute window',
    'intervalMinutes'=>1,
    'startsAt'=>gmdate('Y-m-d\TH:i:s\Z', $now - 180),
    'endsAt'=>gmdate('Y-m-d\TH:i:s\Z', $now - 60),
]);
$revisionOrder = array_replace($minuteOrder, [
    'idempotencyKey'=>'minute-revision-order',
    'name'=>'Minute revision',
    'endsAt'=>gmdate('Y-m-d\TH:i:s\Z', $now + 7200),
]);
$stopOrder = array_replace($minuteOrder, [
    'idempotencyKey'=>'minute-stop-order',
    'name'=>'Minute stop',
    'endsAt'=>gmdate('Y-m-d\TH:i:s\Z', $now + 7200),
]);
$tick = $now - 121;
$minuteOrderId = $write($staff, $minuteOrder, 2)['result']['id'];
$revisionOrderId = $write($staff, $revisionOrder, 2)['result']['id'];
$stopOrderId = $write($staff, $stopOrder, 2)['result']['id'];

$tick = $now + 60;
$endEvent = [
    'action'=>'event','idempotencyKey'=>'late-after-end','orderId'=>$minuteOrderId,'versionId'=>$minuteOrderId,
    'dueAt'=>gmdate('Y-m-d\TH:i:s\Z', $now - 120),'administeredAt'=>gmdate('Y-m-d\TH:i:s\Z', $now + 60),
    'status'=>'verspaetet','reason'=>'Nachgetragen',
];
medAssert($write($staff, $endEvent, 2)['result']['id'] > 0, 'late administration remains recordable after order end');

$revision = array_replace($revisionOrder, [
    'action'=>'revise','idempotencyKey'=>'minute-revision',
    'orderId'=>$revisionOrderId,'versionId'=>$revisionOrderId,
    'startsAt'=>gmdate('Y-m-d\TH:i:s\Z', $now + 60),
]);
$tick = $now + 90;
$revisionVersionId = $write($staff, $revision, 2)['result']['id'];
medAssert($revisionVersionId !== $revisionOrderId, 'revision start in current minute is accepted');
medThrows(fn() => $write($staff, array_replace($revision, [
    'idempotencyKey'=>'revision-same-start', 'versionId'=>$revisionVersionId,
]), 2), RuntimeException::class, 'invalid_start');
$dueBeforeRevision = gmdate('Y-m-d\TH:i:s\Z', $now - 120);
$givenLate = [
    'action'=>'event','idempotencyKey'=>'given-well-after-due','orderId'=>$revisionOrderId,'versionId'=>$revisionOrderId,
    'dueAt'=>$dueBeforeRevision,'administeredAt'=>gmdate('Y-m-d\TH:i:s\Z', $now - 60),'status'=>'gegeben',
];
medThrows(fn() => $write($staff, $givenLate, 2), RuntimeException::class, 'invalid_administration');
$revisionLate = array_replace($givenLate, [
    'idempotencyKey'=>'late-after-revision',
    'administeredAt'=>gmdate('Y-m-d\TH:i:s\Z', $now + 120),
    'status'=>'verspaetet','reason'=>'Nachgetragen',
]);
$tick = $now + 120;
$revisionLateId = $write($staff, $revisionLate, 2)['result']['id'];
medAssert($revisionLateId > 0, 'late administration remains recordable after revision takes effect');
$givenBeforeDue = array_replace($givenLate, [
    'idempotencyKey'=>'given-before-due',
    'dueAt'=>gmdate('Y-m-d\TH:i:s\Z', $now - 60),
    'administeredAt'=>gmdate('Y-m-d\TH:i:s\Z', $now - 120),
]);
medThrows(fn() => $write($staff, $givenBeforeDue, 2), RuntimeException::class, 'invalid_administration');
$correctionBeforeDue = [
    'action'=>'correct','idempotencyKey'=>'correction-before-due','orderId'=>$revisionOrderId,
    'eventId'=>$revisionLateId,'eventVersionId'=>$revisionLateId,'kind'=>'correction',
    'reason'=>'Berichtigung','status'=>'gegeben','administeredAt'=>gmdate('Y-m-d\TH:i:s\Z', $now - 180),
];
medThrows(fn() => $write($staff, $correctionBeforeDue, 2), RuntimeException::class, 'invalid_administration');
$earlyLate = array_replace($givenLate, [
    'idempotencyKey'=>'late-before-due',
    'dueAt'=>gmdate('Y-m-d\TH:i:s\Z', $now - 60),
    'administeredAt'=>gmdate('Y-m-d\TH:i:s\Z', $now - 120),
    'status'=>'verspaetet','reason'=>'Nachgetragen',
]);
medThrows(fn() => $write($staff, $earlyLate, 2), RuntimeException::class, 'invalid_administration');

$tick = $now + 60;
$write($staff, ['action'=>'stop','idempotencyKey'=>'minute-stop','orderId'=>$stopOrderId,'versionId'=>$stopOrderId,'reason'=>'Ende'], 2);
$stopLate = [
    'action'=>'event','idempotencyKey'=>'late-after-stop','orderId'=>$stopOrderId,'versionId'=>$stopOrderId,
    'dueAt'=>gmdate('Y-m-d\TH:i:s\Z', $now - 60),'administeredAt'=>gmdate('Y-m-d\TH:i:s\Z', $now + 120),
    'status'=>'verspaetet','reason'=>'Nachgetragen',
];
$tick = $now + 120;
medAssert($write($staff, $stopLate, 2)['result']['id'] > 0, 'late administration remains recordable after order stop');

$tick = $now + 7201;
$missed = $write($carer, array_replace($event, ['idempotencyKey'=>'expired-order-001','status'=>'vergessen','reason'=>'Nachgetragen','administeredAt'=>gmdate('Y-m-d\TH:i:s\Z', $now + 7200)]))['result']['id'];
medAssert($missed > 0, 'missed may be recorded after end');
medThrows(fn() => $write($carer, ['action'=>'correct','idempotencyKey'=>'expired-void-carer','orderId'=>$order,'eventId'=>$missed,'eventVersionId'=>$missed,'kind'=>'void','reason'=>'Berichtigung']), RuntimeException::class, 'forbidden');
$write($staff, ['action'=>'correct','idempotencyKey'=>'expired-void-0001','orderId'=>$order,'eventId'=>$missed,'eventVersionId'=>$missed,'kind'=>'void','reason'=>'Berichtigung']);
medThrows(fn() => $db->exec("DELETE FROM case_medication_records WHERE id = $missed"), PDOException::class);
medThrows(fn() => $db->exec("UPDATE case_medication_records SET action = 'stop' WHERE id = $missed"), PDOException::class);
$warningOrderBase = array_replace($base, ['idempotencyKey'=>'warning-order-0001','startsAt'=>gmdate('Y-m-d\TH:i:s\Z', $now - 60)]);
$staffWarningOrderBase = array_replace($base, ['idempotencyKey'=>'staff-warning-order-01','startsAt'=>gmdate('Y-m-d\TH:i:s\Z', $now - 60)]);
$tick = $now - 1;
$warningOrderId = $write($staff, $warningOrderBase)['result']['id'];
$staffWarningOrderId = $write($staff, $staffWarningOrderBase)['result']['id'];
$tick = $now;
$first = $write($carer, $event)['result']['id'];
medThrows(fn() => $write($carer, array_replace($event, ['idempotencyKey'=>'duplicate-slot-0001'])), RuntimeException::class, 'conflict');
$near = array_replace($event, [
    'idempotencyKey'=>'med-event-0002','orderId'=>$warningOrderId,'versionId'=>$warningOrderId,
    'dueAt'=>gmdate('Y-m-d\TH:i:s\Z', $now + 60),'administeredAt'=>gmdate('Y-m-d\TH:i:s\Z', $now + 60),
]);
medThrows(fn() => $write($carer, $near), RuntimeException::class, 'invalid_due');
$tick += 60;
try {
    $write($carer, $near);
    throw new RuntimeException('expected warning');
} catch (HogcareMedicationWarning $warning) {
    medAssert($warning->warnings === [[
        'code'=>'near_administration', 'eventId'=>$first, 'medication'=>'Demo',
        'dueAt'=>$event['dueAt'], 'administeredAt'=>$event['administeredAt'], 'status'=>'gegeben',
    ]], 'warning contains current event context');
}
medThrows(fn() => $write($carer, $near + ['warningEventIds'=>[9999]]), HogcareMedicationWarning::class);
medAssert((int)$db->query("SELECT COUNT(*) FROM case_medication_records WHERE idempotency_key = 'med-event-0002'")->fetchColumn() === 0, 'warning precedes insertion');
$second = $write($carer, $near + ['warningEventIds'=>[$first]])['result']['id'];
medAssert($second !== $first, 'explicit confirmation records second event');
$duplicateReplay = $write($carer, $near + ['warningEventIds'=>[$first]]);
medAssert($duplicateReplay['replayed'] && count($duplicateReplay['result']['warnings']) === 1, 'replay preserves warnings');
$staffEvent = array_replace($event, [
    'idempotencyKey'=>'staff-event-0001','orderId'=>$staffWarningOrderId,'versionId'=>$staffWarningOrderId,
    'dueAt'=>gmdate('Y-m-d\TH:i:s\Z', $now + 60),'administeredAt'=>gmdate('Y-m-d\TH:i:s\Z', $now + 60),
]);
medThrows(fn() => $write($staff, $staffEvent), HogcareMedicationWarning::class);
$staffEventId = $write($staff, $staffEvent + ['warningEventIds'=>[$first, $second]])['result']['id'];
medThrows(fn() => $write($carer, ['action'=>'correct','idempotencyKey'=>'foreign-event-0001','orderId'=>$staffWarningOrderId,'eventId'=>$staffEventId,'eventVersionId'=>$staffEventId,'kind'=>'void','reason'=>'Fremd']), RuntimeException::class, 'forbidden');
$correctStaff = ['action'=>'correct','idempotencyKey'=>'staff-correct-001','orderId'=>$staffWarningOrderId,'eventId'=>$staffEventId,'eventVersionId'=>$staffEventId,'kind'=>'correction','reason'=>'Berichtigung','status'=>'gegeben','administeredAt'=>gmdate('Y-m-d\TH:i:s\Z', $now + 60),'warningEventIds'=>[$first,$second]];
$correctedStaff = $write($staff, $correctStaff)['result']['id'];
$tick += 60;
$nextEvent = array_replace($event, ['idempotencyKey'=>'changed-warning-001','dueAt'=>gmdate('Y-m-d\TH:i:s\Z', $tick),'administeredAt'=>gmdate('Y-m-d\TH:i:s\Z', $tick)]);
medThrows(fn() => $write($carer, $nextEvent + ['warningEventIds'=>[$first,$second,$staffEventId]]), HogcareMedicationWarning::class);
$nextEventId = $write($carer, $nextEvent + ['warningEventIds'=>[$second,$correctedStaff]])['result']['id'];
medAssert($nextEventId > 0, 'warning retry binds current versions');
$revision = array_replace($base, ['action'=>'revise','idempotencyKey'=>'med-revision-0001','orderId'=>$vetOrder,'versionId'=>$vetOrder,'startsAt'=>gmdate('Y-m-d\TH:i:s\Z', $tick + 240)]);
$newVersion = $write($vet, $revision)['result']['id'];
medThrows(fn() => $write($staff, array_replace($revision, ['idempotencyKey'=>'stale-revision-001'])), RuntimeException::class, 'stale_version');
medThrows(fn() => $write($staff, array_replace($staffEvent, ['idempotencyKey'=>'stale-event-00001'])), RuntimeException::class, 'conflict');
medAssert($newVersion !== $vetOrder, 'separate version identity');
$oldFuture = array_replace($staffEvent, ['idempotencyKey'=>'wrong-version-01','dueAt'=>gmdate('Y-m-d\TH:i:s\Z', $tick + 240)]);
medThrows(fn() => $write($staff, $oldFuture), RuntimeException::class, 'invalid_due');
$tick += 60;
$oldMissed = array_replace($event, ['idempotencyKey'=>'old-version-missed','orderId'=>$vetOrder,'versionId'=>$vetOrder,'dueAt'=>gmdate('Y-m-d\TH:i:s\Z', $now + 120),'administeredAt'=>gmdate('Y-m-d\TH:i:s\Z', $tick),'status'=>'vergessen','reason'=>'Nachgetragen','warningEventIds'=>[9999]]);
medAssert($write($staff, $oldMissed)['result']['id'] > 0, 'old schedule stays active until future revision');
$correction = ['action'=>'correct','idempotencyKey'=>'med-correct-0001','orderId'=>$order,'eventId'=>$first,'eventVersionId'=>$first,'kind'=>'void','reason'=>'Fehler'];
medThrows(fn() => $write($carer, $correction), RuntimeException::class, 'forbidden');
$void = $write($staff, $correction)['result']['id'];
medThrows(fn() => $write($staff, array_replace($correction, ['idempotencyKey'=>'med-correct-0002','eventVersionId'=>$void])), RuntimeException::class, 'stale_version');
$stop = ['action'=>'stop','idempotencyKey'=>'med-stop-00001','orderId'=>$order,'versionId'=>$order,'reason'=>'Ende'];
$write($staff, $stop);
$stoppedState = hogcare_medication_state(hogcare_medication_rows($db, 1, 1),
    new DateTimeImmutable('@' . $tick), gmdate('Y-m-d\TH:i:s\Z', $now - 3600), gmdate('Y-m-d\TH:i:s\Z', $now + 7200));
medAssert(array_filter($stoppedState['due'], static fn($due) => $due['orderId'] === $order && $due['eventId'] === null) === [],
    'stopped order exposes no open due items');
medAssert(array_filter($stoppedState['due'], static fn($due) => $due['orderId'] === $order && $due['eventId'] !== null) !== [],
    'stopped order keeps documented due items');
$fixAfterStop = ['action'=>'correct','idempotencyKey'=>'med-correct-0003','orderId'=>$order,'eventId'=>$nextEventId,'eventVersionId'=>$nextEventId,'kind'=>'void','reason'=>'Fehler'];
medThrows(fn() => $write($carer, $fixAfterStop), RuntimeException::class, 'forbidden');
$write($staff, $fixAfterStop);
medThrows(fn() => $write($carer, array_replace($event, ['idempotencyKey'=>'given-after-stop','administeredAt'=>gmdate('Y-m-d\TH:i:s\Z', $tick)])), RuntimeException::class, 'invalid_administration');
$replacement = array_replace($event, ['idempotencyKey'=>'med-event-replacement','status'=>'vergessen','reason'=>'Nachgetragen','administeredAt'=>gmdate('Y-m-d\TH:i:s\Z', $tick)]);
medAssert($write($carer, $replacement)['result']['id'] > 0, 'voided slot may be replaced after stop');
medThrows(fn() => $write($carer, array_replace($near, ['idempotencyKey'=>'med-event-stopped','administeredAt'=>gmdate('Y-m-d\TH:i:s\Z', $tick)])), RuntimeException::class, 'conflict');
$write($staff, ['action'=>'revoke','idempotencyKey'=>'med-revoke-0001','personId'=>2,'reason'=>'Ende']);
medThrows(fn() => $write($carer, array_replace($event, ['idempotencyKey'=>'med-event-revoked','orderId'=>$vetOrder,'versionId'=>$vetOrder])), RuntimeException::class, 'forbidden');
$write($staff, array_replace($grant, ['idempotencyKey'=>'med-grant-0002']));
$db->exec('UPDATE case_assignments SET ended_at = CURRENT_TIMESTAMP WHERE id = 1');
$db->exec('INSERT INTO case_assignments VALUES (2,1,1,2,NULL)');
medThrows(fn() => $write($carer, array_replace($event, ['idempotencyKey'=>'med-event-stale','orderId'=>$vetOrder,'versionId'=>$vetOrder])), RuntimeException::class, 'forbidden');
$db->exec('UPDATE tenant_memberships SET is_active = 0 WHERE id = 1');
medThrows(fn() => $write($staff, array_replace($base, ['idempotencyKey'=>'offboard-000001'])), RuntimeException::class, 'forbidden');
$db->exec('UPDATE tenant_memberships SET is_active = 1 WHERE id = 1');
$closureFrom = gmdate('Y-m-d\TH:i:s\Z', $now);
$closureUntil = gmdate('Y-m-d\TH:i:s\Z', $now + 1200);
$openCaseState = hogcare_medication_get($db, 1, $staff, 1, $closureFrom, $closureUntil);
medAssert(array_filter($openCaseState['due'], static fn($due) => $due['eventId'] === null) !== [],
    'active case has open medication due items before closure');
$db->exec("UPDATE cases SET status = 'abgeschlossen' WHERE id = 1");
medAssert($write($staff, $base)['replayed'], 'closed case retry replays existing write');
medThrows(fn() => $write($staff, array_replace($base, ['idempotencyKey'=>'closed-case-0001'])), RuntimeException::class, 'case_closed');
$closedState = hogcare_medication_get($db, 1, $staff, 1, $closureFrom, $closureUntil);
medAssert($closedState['due'] === [],
    'case closure cancels open medication due items');
medAssert(array_filter($closedState['orders'], static fn($order) => $order['nextDueAt'] !== null) === [],
    'closed case exposes no next due time');
medAssert(!$closedState['dueWindow']['truncated'] && $closedState['dueWindow']['nextCursor'] === null,
    'closed case does not report canceled open due items as truncated');
medAssert($closedState['events'] !== [], 'closed case keeps completed medication history');
foreach (['case_closed'=>'abgeschlossen', 'invalid_start'=>'Beginn', 'invalid_due'=>'Fälligkeit',
    'invalid_administration'=>'Zeitpunkt', 'stale_version'=>'nicht mehr aktuell'] as $code=>$text) {
    medAssert(str_contains(hogcare_medication_conflict_message($code), $text), 'actionable conflict message for ' . $code);
}
$audit = $db->query('SELECT metadata FROM audit_events')->fetchAll(PDO::FETCH_COLUMN);
foreach ($audit as $entry) medAssert(!str_contains((string)$entry, 'Demo'), 'audit excludes free text');

$synthetic = [
    ['id'=>10,'action'=>'order','orderId'=>null,'targetId'=>null,'data'=>['startsAt'=>'2026-10-25T00:00:00Z','endsAt'=>'2026-10-26T00:00:00Z','intervalMinutes'=>1], 'recordedAt'=>'2026-10-25T00:00:00Z'],
    ['id'=>11,'action'=>'order','orderId'=>null,'targetId'=>null,'data'=>['startsAt'=>'2026-10-25T00:00:00Z','endsAt'=>'2026-10-26T00:00:00Z','intervalMinutes'=>1], 'recordedAt'=>'2026-10-25T00:00:00Z'],
    ['id'=>12,'action'=>'revise','orderId'=>10,'targetId'=>10,'data'=>['startsAt'=>'2026-10-25T02:00:00Z','endsAt'=>'2026-10-26T00:00:00Z','intervalMinutes'=>1], 'recordedAt'=>'2026-10-25T01:00:00Z'],
];
$from = '2026-10-25T00:00:00Z'; $until = '2026-10-26T00:00:00Z';
$page = hogcare_medication_state($synthetic, null, $from, $until);
medAssert(count($page['due']) === 500 && $page['dueWindow']['truncated'], 'due bounded with continuation');
$nextDueState = hogcare_medication_state($synthetic, new DateTimeImmutable($from), $from, $until);
medAssert($nextDueState['orders'][0]['nextDueAt'] === $from, 'next due exists beyond selected due window');
$next = hogcare_medication_state($synthetic, null, $from, $until, $page['dueWindow']['nextCursor']);
medAssert($page['due'][499] !== $next['due'][0], 'pagination does not repeat boundary');
foreach ($page['due'] as $due) {
    if ($due['orderId'] === 10) medAssert(($due['dueAt'] < '2026-10-25T02:00:00Z') === ($due['versionId'] === 10), 'version-effective scheduling');
}
$prior = hogcare_medication_state($synthetic, new DateTimeImmutable('2026-10-27T00:00:00Z'), $from, $until);
medAssert($prior['due'][0]['dueAt'] === $from, 'previous Berlin dates remain retrievable');
$later = hogcare_medication_state($synthetic, null, '2026-10-25T01:30:00Z', '2026-10-25T02:30:00Z');
$atBoundary = array_values(array_filter($later['due'], fn($d) => $d['orderId'] === 10 && $d['dueAt'] === '2026-10-25T02:00:00Z'));
medAssert(count($atBoundary) === 1 && $atBoundary[0]['versionId'] === 12, 'revision starts at future startsAt');
echo "medication tests ok\n";
