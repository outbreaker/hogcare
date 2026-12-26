<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/tasks-lib.php';

function tasksAssert(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException('Tageslisten-Test fehlgeschlagen: ' . $message);
}

$spring = hogcare_tasks_today_window(new DateTimeImmutable('2026-03-29T12:00:00+02:00'));
tasksAssert($spring['from'] === '2026-03-28T23:00:00Z', 'Frühling beginnt um Mitternacht Berlin');
tasksAssert($spring['until'] === '2026-03-29T22:00:00Z', 'Frühlingstag hat 23 Stunden');

$autumn = hogcare_tasks_today_window(new DateTimeImmutable('2026-10-25T12:00:00+01:00'));
tasksAssert($autumn['from'] === '2026-10-24T22:00:00Z', 'Herbst beginnt um Mitternacht Berlin');
tasksAssert($autumn['until'] === '2026-10-25T23:00:00Z', 'Herbsttag hat 25 Stunden');
tasksAssert(hogcare_tasks_case_is_active(['case'=>['status'=>'aktiv']]), 'aktive Fälle bleiben sichtbar');
tasksAssert(!hogcare_tasks_case_is_active(['case'=>['status'=>'abgeschlossen']]), 'abgeschlossene Fälle werden ausgeblendet');
tasksAssert(!hogcare_tasks_case_is_active(null), 'nicht mehr zugängliche Fälle werden ausgeblendet');
$openTask = ['event'=>null, 'caseId'=>42];
$completedTask = ['event'=>['status'=>'gegeben'], 'caseId'=>42];
tasksAssert(hogcare_tasks_route_due($openTask, true, ['stationsleitung']) === [
    'event'=>null, 'caseId'=>42, 'handoverToStationLead'=>true,
], 'offboarded open task is routed to station leadership');
tasksAssert(hogcare_tasks_route_due($openTask, true, ['stationspersonal']) === null,
    'offboarded open task is not assigned to unrelated station roles');
tasksAssert(hogcare_tasks_route_due($completedTask, true, ['stationspersonal']) === [
    'event'=>['status'=>'gegeben'], 'caseId'=>42, 'handoverToStationLead'=>false,
],
    'completed history is not transferred as an open task');
$staleTask = $openTask + ['handoverToStationLead'=>true];
tasksAssert(hogcare_tasks_route_due($staleTask, false, ['stationspersonal']) === [
    'event'=>null, 'caseId'=>42, 'handoverToStationLead'=>false,
], 'stale handover assignment is cleared after reassignment');

$case = [
    'id' => 42,
    'caseNumber' => '2026-DEMO-1',
    'stationName' => 'Demo-Station',
    'finderName' => 'Darf nicht ausgegeben werden',
];
$state = [
    'orders' => [[
        'id' => 5,
        'history' => [[
            'id' => 7,
            'data' => ['name'=>'Testpräparat','dosage'=>'1,2','unit'=>'ml','application'=>'oral'],
        ]],
    ]],
    'events' => [[
        'id' => 9,
        'current' => ['data'=>['status'=>'gegeben','administeredAt'=>'2026-03-29T01:00:00Z']],
    ]],
];
$dto = hogcare_tasks_due_dto($case, [
    'orderId' => 5, 'versionId' => 7, 'dueAt' => '2026-03-29T01:00:00Z', 'eventId' => 9,
], $state);
tasksAssert($dto !== null, 'gültige Fälligkeit wird ausgegeben');
tasksAssert($dto['event']['status'] === 'gegeben', 'bestehendes append-only Ereignis bleibt sichtbar');
tasksAssert(!isset($dto['finderName']) && !str_contains(json_encode($dto), 'Darf nicht ausgegeben werden'), 'DTO enthält keine Finder-Daten');
tasksAssert(array_keys($dto) === ['caseId','caseNumber','stationName','orderId','versionId','dueAt','medication','event','handoverToStationLead'], 'DTO enthält nur freigegebene Felder');
tasksAssert(hogcare_tasks_due_dto($case, [
    'orderId'=>5, 'versionId'=>404, 'dueAt'=>'2026-03-29T01:00:00Z', 'eventId'=>null,
], $state) === null, 'unbekannte Version wird verworfen');

echo "tasks tests ok\n";

// Gebündeltes Laden: viele Fälle, aber konstante Abfragezahl (kein N+1).
require_once __DIR__ . '/../public/api/case-assignments-lib.php';
require_once __DIR__ . '/../public/api/medication-lib.php';
final class TasksCountingPdo extends PDO {
    public int $prepares = 0;
    public function prepare(string $query, ?array $options = null): PDOStatement|false {
        $this->prepares++;
        return parent::prepare($query, $options ?? []);
    }
}
$db = new TasksCountingPdo('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE stations (id INTEGER, tenant_id INTEGER, name TEXT)');
$db->exec('CREATE TABLE cases (id INTEGER, tenant_id INTEGER, station_id INTEGER, case_number TEXT, status TEXT)');
$db->exec('CREATE TABLE case_assignments (id INTEGER, tenant_id INTEGER, case_id INTEGER, membership_id INTEGER, ended_at TEXT)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER, tenant_id INTEGER, is_active INTEGER, offboarded_at TEXT)');
$db->exec('CREATE TABLE case_medication_records (id INTEGER, tenant_id INTEGER, case_id INTEGER, action TEXT, order_id INTEGER, target_id INTEGER, payload TEXT, recorded_at TEXT)');
$db->exec("INSERT INTO stations VALUES (1, 1, 'Demo-Station')");
$payload = json_encode(['name'=>'Testpräparat','dosage'=>'1','unit'=>'ml','application'=>'oral',
    'startsAt'=>'2026-12-26T08:00:00Z','endsAt'=>'2026-12-27T08:00:00Z','intervalMinutes'=>1440]);
for ($i = 1; $i <= 30; $i++) {
    $db->exec("INSERT INTO cases VALUES ($i, 1, 1, 'DEMO-$i', 'aktiv')");
    $stmt = $db->prepare("INSERT INTO case_medication_records VALUES (?, 1, ?, 'order', NULL, NULL, ?, '2026-12-26 07:00:00')");
    $stmt->execute([$i, $i, $payload]);
}
$db->exec("INSERT INTO cases VALUES (99, 2, 1, 'FREMD-1', 'aktiv')");
$stmt = $db->prepare("INSERT INTO case_medication_records VALUES (99, 2, 99, 'order', NULL, NULL, ?, '2026-12-26 07:00:00')");
$stmt->execute([$payload]);
$db->prepares = 0;
$loaded = hogcare_tasks_load($db, 1, ['id'=>1,'roles'=>['stationsleitung']],
    ['from'=>'2026-12-25T23:00:00Z','until'=>'2026-12-26T23:00:00Z']);
tasksAssert(count($loaded) === 30, 'alle sichtbaren Fälligkeiten, keine fremden');
tasksAssert($db->prepares === 3, 'konstante Abfragezahl statt N+1, war ' . $db->prepares);
echo "tasks batched load tests ok\n";
