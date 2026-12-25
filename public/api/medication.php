<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/medication-lib.php';

hogcare_require_method_any(['GET', 'POST']);
$db = hogcare_db();
$session = hogcare_require_auth($db);
$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method === 'GET') {
    $tenantId = filter_input(INPUT_GET, 'tenantId', FILTER_VALIDATE_INT);
    $caseId = filter_input(INPUT_GET, 'caseId', FILTER_VALIDATE_INT);
    $fromRaw = $_GET['from'] ?? null;
    $untilRaw = $_GET['until'] ?? null;
    $from = $fromRaw === null ? null : hogcare_medication_time($fromRaw);
    $until = $untilRaw === null ? null : hogcare_medication_time($untilRaw);
    if (($fromRaw === null) !== ($untilRaw === null) || ($fromRaw !== null && ($from === null || $until === null || strtotime($until) <= strtotime($from) || strtotime($until) - strtotime($from) > 14 * 86400 + 3600))) {
        hogcare_respond(['error'=>'Ungültiger Zeitraum.', 'fields'=>['from'=>'Bitte einen Zeitraum mit Offset von höchstens 14 Tagen (plus Zeitumstellungsstunde) wählen.']], 400);
    }
    $cursor = null;
    if (isset($_GET['afterDueAt']) || isset($_GET['afterOrderId']) || isset($_GET['afterVersionId'])) {
        $cursorTime = hogcare_medication_time($_GET['afterDueAt'] ?? null);
        $cursorOrder = filter_input(INPUT_GET, 'afterOrderId', FILTER_VALIDATE_INT);
        $cursorVersion = filter_input(INPUT_GET, 'afterVersionId', FILTER_VALIDATE_INT);
        if ($from === null || $cursorTime === null || $cursorTime < $from || $cursorTime >= $until || !$cursorOrder || $cursorOrder < 1 || !$cursorVersion || $cursorVersion < 1) hogcare_respond(['error'=>'Ungültiger Seitenzeiger.'], 400);
        $cursor = ['dueAt'=>$cursorTime, 'orderId'=>$cursorOrder, 'versionId'=>$cursorVersion];
    }
} else {
    hogcare_require_json_request();
    hogcare_require_csrf($session);
    $data = hogcare_request_data();
    $tenantId = $data['tenantId'] ?? null;
    $caseId = $data['caseId'] ?? null;
}
if (!is_int($tenantId) || $tenantId < 1 || !is_int($caseId) || $caseId < 1) hogcare_respond(['error'=>'Bitte prüfen Sie die Eingaben.'], 400);
$membership = hogcare_clinical_membership($db, (int)$session['user']['id'], $tenantId);
if (!$membership) hogcare_respond(['error'=>'Fall nicht gefunden.'], 404);
try {
    if ($method === 'GET') hogcare_respond(hogcare_medication_get($db, $tenantId, $membership, $caseId, $from, $until, $cursor));
    [$errors, $values] = hogcare_medication_validate($data);
    if ($errors !== []) hogcare_respond(['error'=>'Bitte prüfen Sie die Eingaben.', 'fields'=>$errors], 400);
    $result = hogcare_medication_write($db, $tenantId, $membership, $caseId, $values);
    hogcare_respond($result, $result['replayed'] ? 200 : 201);
} catch (DomainException) {
    hogcare_respond(['error'=>'Fall nicht gefunden.'], 404);
} catch (HogcareMedicationWarning $e) {
    hogcare_respond(['error'=>'Eine weitere Gabe liegt innerhalb des Intervalls. Bitte prüfen und ausdrücklich bestätigen.', 'code'=>'near_administration', 'warnings'=>$e->warnings], 409);
} catch (PDOException $e) {
    error_log('hogcare medication failed: ' . $e->getCode());
    if ((string)$e->getCode() === '23000') hogcare_respond(['error'=>'Die Anfrage steht in Konflikt mit einer bestehenden Änderung.'], 409);
    hogcare_respond(['error'=>'Die Änderung konnte nicht gespeichert werden.'], 500);
} catch (RuntimeException $e) {
    if ($e->getMessage() === 'forbidden') hogcare_respond(['error'=>'Sie dürfen diese Aktion nicht ausführen.'], 403);
    hogcare_respond(['error'=>hogcare_medication_conflict_message($e->getMessage())], 409);
}
