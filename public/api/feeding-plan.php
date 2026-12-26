<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/feeding-plan-lib.php';
if (is_file(__DIR__ . '/case-assignments-lib.php')) {
    require_once __DIR__ . '/case-assignments-lib.php';
}

/**
 * Fütterungsplan (Issue #26): GET Plan eines Falls (tenantId+caseId)
 * oder Übersicht für die Tagesliste (nur tenantId), POST neuer
 * Eintrag/Korrektur/Ungültig. Kein PATCH/DELETE (append-only).
 * Fallzugriff nur über hogcare_case_access; Labor nie, Päppler nur
 * zugeordnete Fälle, Schreiben nur Stationspersonal/Leitung/Admin.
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
if (!is_int($tenantId) || $tenantId < 1
    || ($method === 'POST' && (!is_int($caseId) || $caseId < 1))) {
    hogcare_respond(['error' => 'Bitte prüfen Sie die Eingaben.', 'fields' => [
        'tenantId' => !is_int($tenantId) || $tenantId < 1 ? 'Verein fehlt.' : null,
        'caseId' => $method === 'POST' && (!is_int($caseId) || $caseId < 1) ? 'Fall fehlt.' : null,
    ]], 400);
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
            hogcare_respond(['cases' => hogcare_feeding_plan_overview($db, $tenantId, $membership)]);
        }
        hogcare_respond(hogcare_feeding_plan_list($db, $tenantId, $membership, $caseId));
    }
    [$errors, $values] = hogcare_feeding_plan_validate($data);
    if ($errors !== []) {
        hogcare_respond(['error' => 'Bitte prüfen Sie die Eingaben.', 'fields' => $errors], 400);
    }
    $result = hogcare_feeding_plan_create($db, $tenantId, $membership, $caseId, $values);
    hogcare_respond(
        ['entry' => $result['entry'], 'replayed' => $result['replayed']],
        $result['replayed'] ? 200 : 201
    );
} catch (DomainException) {
    hogcare_respond(['error' => 'Fall nicht gefunden.'], 404);
} catch (PDOException $e) {
    error_log('hogcare feeding plan failed: ' . $e->getCode());
    hogcare_respond(['error' => 'Der Fütterungsplan konnte nicht verarbeitet werden. Bitte erneut versuchen.'], 500);
} catch (RuntimeException $e) {
    if ($e->getMessage() === 'feeding_plan_forbidden') {
        hogcare_respond(['error' => 'Sie dürfen den Fütterungsplan nicht bearbeiten.'], 403);
    }
    if ($e->getMessage() === 'case_closed') {
        hogcare_respond(['error' => 'Der Fall ist abgeschlossen. Der Fütterungsplan ist nur lesbar.'], 409);
    }
    if ($e->getMessage() === 'idempotency_conflict') {
        hogcare_respond(['error' => 'Dieser Eintrag wurde bereits mit anderen Angaben gespeichert. Bitte laden Sie die Seite neu.'], 409);
    }
    hogcare_respond(['error' => 'Der Fütterungsplan wurde inzwischen geändert. Bitte laden Sie ihn neu.'], 409);
}
