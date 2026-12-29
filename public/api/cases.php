<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/cases-lib.php';
require_once __DIR__ . '/case-contacts-lib.php';

// Nur Aufnahme (POST). Liste/Detail folgt in #23, Bearbeiten in #24.
hogcare_require_method('POST');
hogcare_require_json_request();
$db = hogcare_db();
$session = hogcare_require_auth($db);
hogcare_require_csrf($session);
$data = hogcare_request_data();

$intField = static function (string $key) use ($data): ?int {
    $value = $data[$key] ?? null;
    if (is_int($value) && $value > 0) { return $value; }
    if (is_string($value) && preg_match('/^\d+$/', $value) && (int)$value > 0) { return (int)$value; }
    return null;
};
$tenantId = $intField('tenantId');
$stationId = $intField('stationId');
if ($tenantId === null || $stationId === null) {
    hogcare_respond(['error' => 'Bitte prüfen Sie die Eingaben.', 'fields' => [
        'tenantId' => $tenantId === null ? 'Verein fehlt.' : null,
        'stationId' => $stationId === null ? 'Station fehlt.' : null,
    ]], 400);
}
// Fremder/nicht vorhandener Verein: 404, Existenz nicht verraten.
$membership = hogcare_cases_membership($db, (int)$session['user']['id'], $tenantId);
if ($membership === null) {
    hogcare_respond(['error' => 'Verein oder Station nicht gefunden.'], 404);
}
// Nur Station/Admin legt an; Labor/Päppler/Tierarzt bekommen 403.
if (!hogcare_cases_roles_can($membership['roles'], 'cases.create')) {
    hogcare_respond(['error' => 'Sie dürfen keine Fälle aufnehmen.'], 403);
}
// Kein Stations-Vorabcheck hier: hogcare_cases_create prueft die aktive
// Station in der Transaktion (DomainException -> 404 unten) und ein
// Idempotency-Replay eines bereits angelegten Falls bleibt auch nach
// Deaktivierung seiner Station die Antwort statt eines 404.
[$errors, $values] = hogcare_cases_validate($data);
[$contactErrors, $contact] = hogcare_case_contact_validate($data['contact'] ?? []);
$errors = array_merge($errors, $contactErrors);
if ($errors === []) { $values['contact'] = $contact; }
if ($errors !== []) {
    hogcare_respond(['error' => 'Bitte prüfen Sie die Eingaben.', 'fields' => $errors], 400);
}
try {
    $result = hogcare_cases_create($db, $tenantId, $membership['id'], $stationId, $values, (int)$session['user']['id']);
} catch (DomainException $e) {
    if ($e->getMessage() === 'known_contact_not_found') { hogcare_respond(['error'=>'Bekannter Kontakt nicht gefunden. Bitte erneut auswählen.'],422); }
    hogcare_respond(['error' => 'Verein oder Station nicht gefunden.'], 404);
} catch (PDOException $e) {
    // PDOException erbt von RuntimeException: vor dem 409-Zweig fangen,
    // sonst werden DB-Fehler als Konflikt fehlberichtet und nicht geloggt.
    error_log('hogcare cases create failed: ' . $e->getCode());
    hogcare_respond(['error' => 'Der Fall konnte nicht angelegt werden. Bitte erneut versuchen.'], 500);
} catch (LogicException $e) {
    error_log('hogcare cases contact audit failed: ' . $e->getMessage());
    hogcare_respond(['error' => 'Der Fall konnte nicht angelegt werden. Bitte erneut versuchen.'], 500);
} catch (RuntimeException $e) {
    if ($e->getMessage() === 'cases_forbidden') {
        hogcare_respond(['error' => 'Sie dürfen keine Fälle aufnehmen.'], 403);
    }
    if ($e->getMessage() === 'idempotency_conflict') {
        // Gleicher Key, geaenderte Angaben: nicht still den alten Fall
        // bestaetigen, aber auch keine versehentliche Dublette nahelegen.
        hogcare_respond(['error' => 'Zu diesem Schlüssel besteht bereits ein Fall mit abweichenden oder später geänderten Kontaktdaten. Es wurde kein neuer Fall angelegt. Bitte prüfen Sie den vorhandenen Fall.'], 409);
    }
    hogcare_respond(['error' => 'Der Fall konnte nicht angelegt werden. Bitte erneut versuchen.'], 409);
}
// Finder-Daten nur mit finder.view laden und ausgeben (Labor: nie).
$membership = hogcare_cases_membership($db, (int)$session['user']['id'], $tenantId);
if ($membership === null) {
    hogcare_respond(['error' => 'Verein oder Station nicht gefunden.'], 404);
}
$finder = hogcare_cases_finder($db, $tenantId, (int)$result['case']['id'], $membership['roles']);
$contact = $finder === null ? null
    : hogcare_case_contact_get($db, $tenantId, (int)$result['case']['id']);
$persons = $finder === null ? null
    : hogcare_case_person_get_all($db, $tenantId, (int)$result['case']['id']);
// ANNAHME (im PR markiert): Neuanlage 201, Idempotency-Replay 200.
hogcare_respond(
    ['case' => hogcare_cases_dto($result['case'], $finder, $contact, $persons), 'replayed' => $result['replayed']],
    $result['replayed'] ? 200 : 201
);
