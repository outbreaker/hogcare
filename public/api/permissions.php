<?php
declare(strict_types=1);
require_once __DIR__ . '/permissions-view-lib.php';

hogcare_require_method('GET');
$db = hogcare_db();
$session = hogcare_require_auth($db);
try {
    $tenantId = filter_input(INPUT_GET, 'tenantId', FILTER_VALIDATE_INT);
    if (!$tenantId || $tenantId < 1) { hogcare_respond(['error' => 'Verein fehlt.'], 422); }
    $actor = hogcare_permissions_actor($db, (int)$session['user']['id'], $tenantId);
    hogcare_respond(hogcare_permission_matrix_payload($db, $actor['tenantId']));
} catch (HogcarePermissionsException $e) {
    hogcare_respond(['error' => $e->getMessage()], $e->status);
} catch (PDOException $e) {
    error_log('permissions: ' . $e->getMessage());
    hogcare_respond(['error' => 'Berechtigungen konnten nicht geladen werden.'], 500);
}
