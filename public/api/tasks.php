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

$scope = filter_input(INPUT_GET, 'scope', FILTER_UNSAFE_RAW);
if ($scope === null || $scope === false || $scope === '') $scope = 'alle';
if (!is_string($scope) || !in_array($scope, HOGCARE_TASKS_SCOPES, true)) {
    hogcare_respond(['error' => 'Bitte einen gültigen Filter wählen.', 'code' => 'scope_invalid'], 422);
}
$date = filter_input(INPUT_GET, 'date', FILTER_UNSAFE_RAW);
if ($date === null || $date === false || $date === '') {
    $window = hogcare_tasks_today_window();
} elseif (is_string($date) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m)
    && checkdate((int)$m[2], (int)$m[3], (int)$m[1])
    && (int)$m[1] >= 2000 && (int)$m[1] <= 2100) {
    $window = hogcare_tasks_day_window($date);
} else {
    hogcare_respond(['error' => 'Bitte ein gültiges Datum wählen.', 'code' => 'date_invalid'], 422);
}
$caseIdRaw = filter_input(INPUT_GET, 'caseId', FILTER_UNSAFE_RAW);
$caseId = null;
if ($caseIdRaw !== null && $caseIdRaw !== false && $caseIdRaw !== '') {
    $caseId = filter_var($caseIdRaw, FILTER_VALIDATE_INT);
    if ($caseId === false || $caseId < 1) {
        hogcare_respond(['error' => 'Fall nicht gefunden.', 'code' => 'case_not_found'], 404);
    }
}
try {
    $tasks = hogcare_tasks_load($db, $tenantId, $membership, $window,
        static fn(): ?array => hogcare_cases_membership($db, (int)$session['user']['id'], $tenantId),
        $scope, null, $caseId);
} catch (HogcareCaseAssignmentException $e) {
    hogcare_respond(['error' => $e->getMessage(), 'code' => $e->errorCode], $e->status);
} catch (PDOException $e) {
    error_log('hogcare tasks read failed: ' . $e->getCode());
    hogcare_respond(['error' => 'Die Tagesliste konnte nicht geladen werden.'], 500);
}

hogcare_respond(['date' => $window['date'], 'today' => hogcare_tasks_today_window()['date'], 'scope' => $scope, 'tasks' => $tasks]);
