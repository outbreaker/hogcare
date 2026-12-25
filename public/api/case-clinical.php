<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/case-clinical-lib.php';
if (is_file(__DIR__ . '/case-assignments-lib.php')) require_once __DIR__ . '/case-assignments-lib.php';

hogcare_require_method_any(['GET', 'POST']);
$db = hogcare_db();
$session = hogcare_require_auth($db);
$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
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
    hogcare_respond(['error' => 'Bitte prüfen Sie die Eingaben.', 'fields' => ['tenantId' => 'Verein fehlt.', 'caseId' => 'Fall fehlt.']], 400);
}
$membership = hogcare_clinical_membership($db, (int)$session['user']['id'], $tenantId);
if (!$membership) hogcare_respond(['error' => 'Fall nicht gefunden.'], 404);
try {
    if ($method === 'GET') {
        hogcare_respond(['entries' => hogcare_clinical_list_entries($db, $tenantId, $membership, $caseId)]);
    }
    [$errors, $values] = hogcare_clinical_validate($data);
    if ($errors !== []) hogcare_respond(['error' => 'Bitte prüfen Sie die Eingaben.', 'fields' => $errors], 400);
    $result = hogcare_clinical_create($db, $tenantId, $membership, $caseId, $values);
    hogcare_respond(
        ['entry' => $result['entry'], 'replayed' => $result['replayed'] ?? false],
        ($result['replayed'] ?? false) ? 200 : 201
    );
} catch (DomainException) {
    hogcare_respond(['error' => 'Fall nicht gefunden.'], 404);
} catch (InvalidArgumentException) {
    hogcare_respond(['error' => 'Die Auswahl ist ungültig oder nicht mehr aktiv.', 'fields' => ['listItemId' => 'Bitte eine gültige Auswahl wählen.']], 400);
} catch (PDOException $e) {
    // PDOException erbt von RuntimeException: zuerst fangen.
    error_log('hogcare case clinical failed: ' . $e->getCode());
    hogcare_respond(['error' => 'Der Eintrag konnte nicht gespeichert werden. Bitte erneut versuchen.'], 500);
} catch (RuntimeException $e) {
    if ($e->getMessage() === 'clinical_forbidden') hogcare_respond(['error' => 'Sie dürfen diesen Fall nicht fachlich bearbeiten.'], 403);
    if ($e->getMessage() === 'clinical_idempotency_conflict') hogcare_respond(['error' => 'Dieser Eintrag wurde bereits mit anderen Angaben gespeichert. Bitte laden Sie die Seite neu.'], 409);
    hogcare_respond(['error' => 'Der Eintrag konnte nicht gespeichert werden. Bitte erneut versuchen.'], 409);
}
