<?php
declare(strict_types=1);
require_once __DIR__ . '/retention-lib.php';
hogcare_require_method_any(['GET', 'POST']);
$db = hogcare_db();
$session = hogcare_require_auth($db);
try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        $tenantId = filter_input(INPUT_GET, 'tenantId', FILTER_VALIDATE_INT);
        if (!$tenantId || $tenantId < 1) { hogcare_respond(['error' => 'Verein fehlt.'], 422); }
        $actor = hogcare_retention_actor($db, (int)$session['user']['id'], $tenantId);
        hogcare_respond(hogcare_retention_dry_run($db, $actor));
    }
    hogcare_require_json_request();
    hogcare_require_csrf($session);
    $data = hogcare_request_data();
    $tenantId = is_int($data['tenantId'] ?? null) ? $data['tenantId'] : 0;
    if ($tenantId < 1) { hogcare_respond(['error' => 'Verein fehlt.'], 422); }
    $actor = hogcare_retention_actor($db, (int)$session['user']['id'], $tenantId);
    $action = is_string($data['action'] ?? null) ? $data['action'] : '';
    if ($action === 'delete_eligible') {
        hogcare_respond(hogcare_retention_delete_eligible($db, $actor));
    }
    if ($action !== '') { hogcare_respond(['error' => 'Unbekannte Aktion.'], 422); }
    hogcare_respond(hogcare_retention_update($db, $actor, $data['retentionYears'] ?? null));
} catch (HogcareRetentionException $e) {
    hogcare_respond(['error' => $e->getMessage()], $e->status);
} catch (PDOException $e) {
    error_log('retention: ' . $e->getMessage());
    hogcare_respond(['error' => 'Aufbewahrung konnte nicht verarbeitet werden.'], 500);
}
