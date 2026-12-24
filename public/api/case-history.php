<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/case-history-lib.php';
// Strang A liefert das Zugriffspraedikat. Vor dessen Merge fehlt die
// Datei im Branch: dann bleibt der Endpunkt fail-closed (404).
if (is_file(__DIR__ . '/case-assignments-lib.php')) {
    require_once __DIR__ . '/case-assignments-lib.php';
}

/**
 * Verlauf eines Falls (Issue #25): GET Liste, POST neuer Eintrag /
 * Korrektur / Ungueltig-Markierung. Kein PATCH/DELETE (append-only).
 * Fallzugriff nur ueber das A-Praedikat hogcare_case_access_context;
 * solange Strang A es nicht liefert, antwortet der Endpunkt
 * fail-closed mit 404. Vertrag: docs/verlauf-vertrag.md.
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
    $caseId = filter_input(INPUT_GET, 'caseId', FILTER_VALIDATE_INT);
} else {
    hogcare_require_json_request();
    hogcare_require_csrf($session);
    $data = hogcare_request_data();
    $tenantId = $data['tenantId'] ?? null;
    $caseId = $data['caseId'] ?? null;
}
if (!is_int($tenantId) || $tenantId < 1 || !is_int($caseId) || $caseId < 1) {
    hogcare_respond(['error' => 'Bitte prüfen Sie die Eingaben.', 'fields' => [
        'tenantId' => !is_int($tenantId) || $tenantId < 1 ? 'Verein fehlt.' : null,
        'caseId' => !is_int($caseId) || $caseId < 1 ? 'Fall fehlt.' : null,
    ]], 400);
}
// Fremder/nicht vorhandener Verein: 404, Existenz nicht verraten.
$stmt = $db->prepare(
    'SELECT m.id FROM tenant_memberships m
     JOIN users u ON u.id = m.user_id
     WHERE m.user_id = ? AND m.tenant_id = ? AND m.is_active = 1 AND u.is_active = 1 LIMIT 1'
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
        $type = filter_input(INPUT_GET, 'type', FILTER_UNSAFE_RAW);
        if ($type !== null && $type !== false && $type !== ''
            && !in_array($type, HOGCARE_HISTORY_TYPES, true)) {
            hogcare_respond(['error' => 'Bitte prüfen Sie die Eingaben.',
                'fields' => ['type' => 'Eintragsart ist ungültig.']], 400);
        }
        $cursorAt = filter_input(INPUT_GET, 'cursorOccurredAt', FILTER_UNSAFE_RAW);
        $cursorId = filter_input(INPUT_GET, 'cursorId', FILTER_VALIDATE_INT);
        $cursorAtValid = is_string($cursorAt)
            && preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?$/', $cursorAt) === 1
            && strtotime(str_replace('T', ' ', $cursorAt)) !== false;
        if (($cursorAt === null) !== ($cursorId === null || $cursorId === false)
            || ($cursorAt !== null && (!$cursorAtValid || !is_int($cursorId) || $cursorId < 1))) {
            hogcare_respond(['error' => 'Bitte prüfen Sie die Eingaben.',
                'fields' => ['cursor' => 'Cursor ist ungültig oder unvollständig.']], 400);
        }
        $entries = hogcare_history_list($db, $tenantId, $membership, $caseId, [
            'type' => is_string($type) && $type !== '' ? $type : null,
            'effectiveOnly' => filter_input(INPUT_GET, 'effectiveOnly', FILTER_VALIDATE_BOOLEAN),
            'sort' => filter_input(INPUT_GET, 'sort', FILTER_UNSAFE_RAW) === 'asc' ? 'asc' : 'desc',
            'limit' => filter_input(INPUT_GET, 'limit', FILTER_VALIDATE_INT) ?: 50,
            'cursorOccurredAt' => is_string($cursorAt)
                ? str_replace('T', ' ', $cursorAt) : null,
            'cursorId' => is_int($cursorId) && $cursorId > 0 ? $cursorId : null,
        ]);
        $last = $entries === [] ? null : $entries[count($entries) - 1];
        hogcare_respond([
            'entries' => $entries,
            'nextCursor' => $last === null ? null : [
                'cursorOccurredAt' => $last['occurredAt'],
                'cursorId' => $last['id'],
            ],
        ]);
    }
    [$errors, $values] = hogcare_history_validate($data);
    if ($errors !== []) {
        hogcare_respond(['error' => 'Bitte prüfen Sie die Eingaben.', 'fields' => $errors], 400);
    }
    $result = hogcare_history_create($db, $tenantId, $membership, $caseId, $values);
    hogcare_respond(
        ['entry' => $result['entry'], 'replayed' => $result['replayed']],
        $result['replayed'] ? 200 : 201
    );
} catch (DomainException) {
    hogcare_respond(['error' => 'Fall nicht gefunden.'], 404);
} catch (PDOException $e) {
    // PDOException erbt von RuntimeException: zuerst fangen (wie #22).
    error_log('hogcare case history failed: ' . $e->getCode());
    hogcare_respond(['error' => 'Der Eintrag konnte nicht gespeichert werden. Bitte erneut versuchen.'], 500);
} catch (RuntimeException $e) {
    if ($e->getMessage() === 'history_forbidden') {
        hogcare_respond(['error' => 'Sie dürfen diesen Verlauf nicht bearbeiten.'], 403);
    }
    if ($e->getMessage() === 'idempotency_conflict') {
        hogcare_respond(['error' => 'Dieser Eintrag wurde bereits mit anderen Angaben gespeichert. Bitte laden Sie die Seite neu.'], 409);
    }
    hogcare_respond(['error' => 'Der Eintrag wurde inzwischen korrigiert. Bitte laden Sie den Verlauf neu.'], 409);
}
