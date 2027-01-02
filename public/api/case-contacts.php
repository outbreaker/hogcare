<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/case-assignments-lib.php';
require_once __DIR__ . '/case-contacts-lib.php';

$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
if (!in_array($method, ['PUT', 'DELETE'], true)) {
    header('Allow: PUT, DELETE');
    hogcare_respond(['error' => 'Methode nicht erlaubt.'], 405);
}
hogcare_require_json_request();
$db = hogcare_db();
$session = hogcare_require_auth($db);
hogcare_require_csrf($session);
if ($method === 'PUT') {
    $data = hogcare_request_data();
    $tenantId = $data['tenantId'] ?? null;
    $caseId = $data['caseId'] ?? null;
} else {
    $data = [];
    $tenantId = filter_input(INPUT_GET, 'tenantId', FILTER_VALIDATE_INT);
    $caseId = filter_input(INPUT_GET, 'caseId', FILTER_VALIDATE_INT);
}
if (!is_int($tenantId) || $tenantId < 1 || !is_int($caseId) || $caseId < 1) {
    hogcare_respond(['error' => 'Bitte prüfen Sie die Eingaben.', 'fields' => [
        'tenantId' => !is_int($tenantId) || $tenantId < 1 ? 'Verein fehlt.' : null,
        'caseId' => !is_int($caseId) || $caseId < 1 ? 'Fall fehlt.' : null,
    ]], 400);
}
$userId = (int)$session['user']['id'];
$membership = hogcare_cases_membership($db, $userId, $tenantId);
if ($membership === null) {
    hogcare_respond(['error' => 'Fall nicht gefunden.', 'code' => 'case_not_found'], 404);
}

if ($method === 'PUT') {
    $contactInput = $data['contact'] ?? null;
    $missingContactKeys = is_array($contactInput)
        ? array_diff(array_keys(HOGCARE_CASE_CONTACT_FIELDS), array_keys($contactInput))
        : array_keys(HOGCARE_CASE_CONTACT_FIELDS);
    if (!is_array($contactInput) || $missingContactKeys !== []) {
        hogcare_respond(['error' => 'Bitte prüfen Sie die Kontaktangaben.',
            'fields' => ['contact' => 'Bitte übermitteln Sie alle Kontaktfelder.']], 400);
    }
    [$errors, $values] = hogcare_case_contact_validate($contactInput);
    if ($errors !== []) {
        hogcare_respond(['error' => 'Bitte prüfen Sie die Eingaben.', 'fields' => $errors], 400);
    }
    if (hogcare_case_contact_is_empty($values)) {
        hogcare_respond(['error' => 'Bitte füllen Sie mindestens ein Kontaktfeld aus.',
            'fields' => ['contact' => 'Eine leere Kontaktperson kann nicht gespeichert werden.']], 400);
    }
} else {
    [, $values] = hogcare_case_contact_validate([]);
}
try {
    $contact = hogcare_case_contact_save(
        $db, $tenantId, $membership['id'], $membership['roles'], $userId, $caseId, $values,
        remove: $method === 'DELETE'
    );
    hogcare_respond(['contactPerson' => $contact]);
} catch (DomainException $e) {
    if ($e->getMessage() === 'known_contact_not_found') { hogcare_respond(['error'=>'Bekannter Kontakt nicht gefunden. Bitte erneut auswählen.'],422); }
    hogcare_respond(['error' => 'Fall nicht gefunden.', 'code' => 'case_not_found'], 404);
} catch (PDOException $e) {
    error_log('hogcare case contact failed: ' . $e->getCode());
    hogcare_respond(['error' => 'Die Kontaktperson konnte nicht gespeichert werden. Bitte erneut versuchen.'], 500);
} catch (LogicException $e) {
    error_log('hogcare case contact audit failed: ' . $e->getMessage());
    hogcare_respond(['error' => 'Die Kontaktperson konnte nicht gespeichert werden. Bitte erneut versuchen.'], 500);
} catch (RuntimeException $e) {
    if ($e->getMessage() === 'contact_forbidden') {
        hogcare_respond(['error' => 'Sie dürfen diese Kontaktperson nicht bearbeiten.'], 403);
    }
    if ($e->getMessage() === 'contact_closed') {
        hogcare_respond(['error' => 'Abgeschlossene Fälle können nicht mehr bearbeitet werden.'], 409);
    }
    hogcare_respond(['error' => 'Die Kontaktperson konnte nicht gespeichert werden. Bitte erneut versuchen.'], 500);
}
