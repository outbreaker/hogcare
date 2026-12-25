<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/clinical-lists-lib.php';

hogcare_require_method_any(['GET', 'POST']);
$db = hogcare_db();
$session = hogcare_require_auth($db);
$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
$tenantId = $method === 'GET'
    ? filter_input(INPUT_GET, 'tenantId', FILTER_VALIDATE_INT)
    : null;
$data = [];
if ($method === 'POST') {
    hogcare_require_json_request();
    hogcare_require_csrf($session);
    $data = hogcare_request_data();
    $tenantId = $data['tenantId'] ?? null;
}
if (!is_int($tenantId) || $tenantId < 1) hogcare_respond(['error' => 'Bitte prüfen Sie die Eingaben.', 'fields' => ['tenantId' => 'Verein fehlt.']], 400);
$membership = hogcare_clinical_membership($db, (int)$session['user']['id'], $tenantId);
if (!$membership) hogcare_respond(['error' => 'Liste nicht gefunden.'], 404);
if ($method === 'GET') {
    $canManage = hogcare_clinical_can_manage($membership['roles']);
    // Deaktivierte Eintraege sehen nur Admin/Stationsleitung.
    hogcare_respond(['items' => hogcare_clinical_list($db, $tenantId, null, !$canManage), 'canManage' => $canManage]);
}
if (!hogcare_clinical_can_manage($membership['roles'])) hogcare_respond(['error' => 'Sie dürfen diese Listen nicht pflegen.'], 403);
try {
    $item = hogcare_clinical_list_write($db, $tenantId, (int)$membership['id'], (int)$session['user']['id'], $data);
    hogcare_respond(['item' => $item], 200);
} catch (InvalidArgumentException $e) {
    $payload = json_decode($e->getMessage(), true);
    hogcare_respond(['error' => 'Bitte prüfen Sie die Eingaben.', 'fields' => $payload['fields'] ?? []], 400);
} catch (PDOException $e) {
    throw $e;
} catch (RuntimeException $e) {
    if ($e->getMessage() !== 'clinical_list_forbidden') { throw $e; }
    hogcare_respond(['error' => 'Sie dürfen diese Listen nicht pflegen.'], 403);
}
