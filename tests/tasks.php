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
tasksAssert(array_keys($dto) === ['caseId','caseNumber','stationName','orderId','versionId','dueAt','medication','event'], 'DTO enthält nur freigegebene Felder');
tasksAssert(hogcare_tasks_due_dto($case, [
    'orderId'=>5, 'versionId'=>404, 'dueAt'=>'2026-03-29T01:00:00Z', 'eventId'=>null,
], $state) === null, 'unbekannte Version wird verworfen');

echo "tasks tests ok\n";
