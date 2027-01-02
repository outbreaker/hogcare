<?php
declare(strict_types=1);
require_once __DIR__ . '/permissions-view-lib.php';

hogcare_require_method_any(['GET', 'POST']);
$db = hogcare_db();
$session = hogcare_require_auth($db);
try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        $tenantId = filter_input(INPUT_GET, 'tenantId', FILTER_VALIDATE_INT);
        if (!$tenantId || $tenantId < 1) { hogcare_respond(['error' => 'Verein fehlt.'], 422); }
        $actor = hogcare_permissions_actor($db, (int)$session['user']['id'], $tenantId);
        hogcare_respond(hogcare_permission_matrix_payload($db, $actor['tenantId'], $actor['roles']));
    }
    hogcare_require_json_request();
    hogcare_require_csrf($session);
    $data = hogcare_request_data();
    $tenantId = is_int($data['tenantId'] ?? null) ? $data['tenantId'] : 0;
    if ($tenantId < 1) { hogcare_respond(['error' => 'Verein fehlt.'], 422); }
    $action = is_string($data['action'] ?? null) ? $data['action'] : '';
    $userId = (int)$session['user']['id'];
    if ($action === 'update_matrix') {
        hogcare_respond(hogcare_permissions_update_matrix(
            $db, $userId, $tenantId, $data['grants'] ?? null, $data['expectedVersion'] ?? null));
    }
    if ($action === 'reset_matrix') {
        hogcare_respond(hogcare_permissions_reset_matrix(
            $db, $userId, $tenantId, $data['expectedVersion'] ?? null));
    }
    if ($action === 'create_role') {
        hogcare_respond(hogcare_permissions_create_role(
            $db, $userId, $tenantId, $data['label'] ?? null,
            $data['description'] ?? null, $data['expectedVersion'] ?? null));
    }
    hogcare_respond(['error' => 'Ungültige Aktion.'], 422);
} catch (HogcarePermissionsException $e) {
    hogcare_respond(['error' => $e->getMessage()], $e->status);
} catch (PDOException $e) {
    error_log('permissions: ' . $e->getMessage());
    hogcare_respond(['error' => ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
        ? 'Berechtigungen konnten nicht geladen werden.'
        : 'Berechtigungen konnten nicht gespeichert werden.'], 500);
}
