<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/case-assignments-lib.php';
require_once __DIR__ . '/medication-lib.php';
require_once __DIR__ . '/tasks-lib.php';

hogcare_require_method('GET');
$db = hogcare_db();
$session = hogcare_require_auth($db);
$tenantId = filter_input(INPUT_GET, 'tenantId', FILTER_VALIDATE_INT);
if (!is_int($tenantId) || $tenantId < 1) {
    hogcare_respond(['error' => 'Bitte einen Verein auswählen.', 'code' => 'tenant_invalid'], 422);
}
$membership = hogcare_cases_membership($db, (int)$session['user']['id'], $tenantId);
if ($membership === null) {
    hogcare_respond(['error' => 'Verein nicht gefunden.', 'code' => 'tenant_not_found'], 404);
}

$window = hogcare_tasks_today_window();
$tasks = [];
$pageSize = 200;
$caseCursor = null;
try {
    do {
        $filters = [
            'status' => 'aktiv',
            'limit' => $pageSize,
        ];
        if ($caseCursor !== null) {
            $filters['cursorIntakeAt'] = $caseCursor['intakeAt'];
            $filters['cursorCaseId'] = $caseCursor['caseId'];
        }
        $page = hogcare_case_list($db, $tenantId, $membership['id'], $membership['roles'], $filters);
        foreach ($page['cases'] as $case) {
            $caseTasks = [];
            $cursor = null;
            for ($pageNumber = 0; $pageNumber < 100; $pageNumber++) {
                try {
                    $state = hogcare_medication_get(
                        $db, $tenantId, $membership, $case['id'], $window['from'], $window['until'], $cursor
                    );
                } catch (DomainException) {
                    // In der Zwischenzeit übergebene Fälle gehören nicht mehr
                    // in die aktuelle Aufgabenliste dieses Mitglieds.
                    continue 2;
                }
                foreach ($state['due'] as $due) {
                    $task = hogcare_tasks_due_dto($case, $due, $state);
                    if ($task !== null) { $caseTasks[] = $task; }
                }
                $cursor = $state['dueWindow']['nextCursor'];
                if (!$state['dueWindow']['truncated'] || $cursor === null) { break; }
                if ($pageNumber === 99) {
                    hogcare_respond(['error' => 'Die Tagesliste enthält zu viele Fälligkeiten. Bitte öffnen Sie die Fallakte.'], 422);
                }
            }
            $tasks = array_merge($tasks, $caseTasks);
        }
        if (count($page['cases']) === $pageSize) {
            $lastCase = $page['cases'][array_key_last($page['cases'])];
            $caseCursor = ['intakeAt'=>$lastCase['intakeAt'], 'caseId'=>$lastCase['id']];
        }
    } while (count($page['cases']) === $pageSize);
} catch (HogcareCaseAssignmentException $e) {
    hogcare_respond(['error' => $e->getMessage(), 'code' => $e->errorCode], $e->status);
} catch (PDOException $e) {
    error_log('hogcare tasks read failed: ' . $e->getCode());
    hogcare_respond(['error' => 'Die Tagesliste konnte nicht geladen werden.'], 500);
}

$visibleCases = [];
try {
    $currentMembership = hogcare_cases_membership($db, (int)$session['user']['id'], $tenantId);
    if ($currentMembership === null) {
        hogcare_respond(['error' => 'Verein nicht gefunden.', 'code' => 'tenant_not_found'], 404);
    }
    foreach ($tasks as $task) {
        if (!array_key_exists($task['caseId'], $visibleCases)) {
            try {
                $access = hogcare_medication_access($db, $tenantId, $currentMembership, $task['caseId']);
                $active = hogcare_tasks_case_is_active($access);
                $handover = $active && hogcare_tasks_assignment_needs_handover(
                    $db,
                    $tenantId,
                    $task['caseId'],
                    $access['assignment'] === null ? null : (int)$access['assignment']['id']
                );
                $visibleCases[$task['caseId']] = [
                    'active' => $active,
                    'handoverToStationLead' => $handover,
                ];
            } catch (DomainException) {
                $visibleCases[$task['caseId']] = ['active'=>false, 'handoverToStationLead'=>false];
            }
        }
    }
} catch (PDOException $e) {
    error_log('hogcare tasks access recheck failed: ' . $e->getCode());
    hogcare_respond(['error' => 'Die Tagesliste konnte nicht geladen werden.'], 500);
}
$currentTasks = [];
foreach ($tasks as $task) {
    $caseState = $visibleCases[$task['caseId']] ?? null;
    if (($caseState['active'] ?? false) !== true) continue;
    $task = hogcare_tasks_route_due(
        $task,
        $caseState['handoverToStationLead'],
        $currentMembership['roles']
    );
    if ($task !== null) $currentTasks[] = $task;
}
$tasks = $currentTasks;

usort($tasks, static fn(array $a, array $b): int =>
    [$a['dueAt'], $a['caseId'], $a['orderId'], $a['versionId']]
    <=> [$b['dueAt'], $b['caseId'], $b['orderId'], $b['versionId']]
);
hogcare_respond(['date' => $window['date'], 'tasks' => $tasks]);
