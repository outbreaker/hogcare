<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/case-alerts-lib.php';

/**
 * Auffaelligkeitsmeldungen (Issue #34): GET Liste (mit caseId =
 * Fallakte, ohne = offene Meldungen fuer Station bzw. eigene fuer
 * Melder), POST action=create|edit|withdraw|decide|markRead|markUnread|markReadForAll. Rechte und Fehler
 * (404/403/409) entscheidet case-alerts-lib.php serverseitig.
 */
$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    hogcare_respond(['error' => 'Methode nicht erlaubt.'], 405);
}
$db = hogcare_db();
$session = hogcare_require_auth($db);
$userId = (int)$session['user']['id'];

$data = [];
if ($method === 'GET') {
    $tenantId = filter_input(INPUT_GET, 'tenantId', FILTER_VALIDATE_INT);
    $caseRaw = filter_input(INPUT_GET, 'caseId', FILTER_VALIDATE_INT);
    $caseId = $caseRaw === false || $caseRaw === null ? null : $caseRaw;
    if (isset($_GET['caseId']) && ($caseId === null || $caseId < 1)) {
        hogcare_respond(['error' => 'Bitte prüfen Sie die Eingaben.',
            'fields' => ['caseId' => 'Fall ist ungültig.']], 400);
    }
} else {
    hogcare_require_json_request();
    hogcare_require_csrf($session);
    $data = hogcare_request_data();
    $tenantId = $data['tenantId'] ?? null;
    $caseId = $data['caseId'] ?? null;
}
if (!is_int($tenantId) || $tenantId < 1) {
    hogcare_respond(['error' => 'Bitte prüfen Sie die Eingaben.',
        'fields' => ['tenantId' => 'Verein fehlt.']], 400);
}
// Fremder/nicht vorhandener Verein: 404, Existenz nicht verraten.
$stmt = $db->prepare(
    'SELECT m.id FROM tenant_memberships m
     JOIN users u ON u.id = m.user_id
     WHERE m.user_id = ? AND m.tenant_id = ? AND m.is_active = 1 AND m.offboarded_at IS NULL AND m.offboard_label IS NULL AND u.is_active = 1 LIMIT 1'
);
$stmt->execute([$userId, $tenantId]);
$row = $stmt->fetch();
if (!$row) {
    hogcare_respond(['error' => 'Fall nicht gefunden.'], 404);
}
$membership = [
    'id' => (int)$row['id'],
    'userId' => $userId,
    'roles' => hogcare_membership_roles($db, (int)$row['id']),
];

try {
    if ($method === 'GET') {
        if ($caseId === null) {
            hogcare_respond(hogcare_case_alerts_overview($db, $tenantId, $membership));
        }
        hogcare_respond(hogcare_case_alerts_for_case($db, $tenantId, $membership, $caseId));
    }
    $action = $data['action'] ?? null;
    if ($action === 'create') {
        if (!is_int($caseId) || $caseId < 1) {
            hogcare_respond(['error' => 'Bitte prüfen Sie die Eingaben.',
                'fields' => ['caseId' => 'Fall fehlt.']], 400);
        }
        $result = hogcare_case_alert_create($db, $tenantId, $membership, $caseId, $data);
        hogcare_respond($result, $result['replayed'] ? 200 : 201);
    }
    $alertId = $data['alertId'] ?? null;
    if (!is_int($alertId) || $alertId < 1) {
        hogcare_respond(['error' => 'Bitte prüfen Sie die Eingaben.',
            'fields' => ['alertId' => 'Meldung fehlt.']], 400);
    }
    if ($action === 'edit') {
        hogcare_respond(hogcare_case_alert_edit(
            $db, $tenantId, $membership, $alertId, $data
        ));
    }
    if ($action === 'withdraw') {
        hogcare_respond(hogcare_case_alert_withdraw(
            $db, $tenantId, $membership, $alertId, $data['expectedVersion'] ?? null
        ));
    }
    if ($action === 'markRead' || $action === 'markUnread') {
        hogcare_respond(hogcare_case_alert_set_read(
            $db, $tenantId, $membership, $alertId,
            $action === 'markRead', $data['expectedVersion'] ?? null
        ));
    }
    if ($action === 'markReadForAll') {
        hogcare_respond(hogcare_case_alert_mark_read_for_all(
            $db, $tenantId, $membership, $alertId,
            $data['expectedVersion'] ?? null
        ));
    }
    if ($action === 'decide') {
        hogcare_respond(hogcare_case_alert_decide($db, $tenantId, $membership, $alertId, $data));
    }
    hogcare_respond(['error' => 'Bitte prüfen Sie die Eingaben.',
        'fields' => ['action' => 'Aktion ist ungültig.']], 400);
} catch (HogcareCaseAlertException $e) {
    hogcare_respond(['error' => $e->getMessage(), 'code' => $e->errorCode], $e->status);
} catch (PDOException $e) {
    error_log('hogcare case alerts failed: ' . $e->getCode());
    hogcare_respond(['error' => 'Die Meldung konnte nicht verarbeitet werden. Bitte erneut versuchen.'], 500);
}
