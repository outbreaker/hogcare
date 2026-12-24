<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/cases-lib.php';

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
if ($errors !== []) {
    hogcare_respond(['error' => 'Bitte prüfen Sie die Eingaben.', 'fields' => $errors], 400);
}
try {
    $result = hogcare_cases_create($db, $tenantId, $membership['id'], $stationId, $values);
} catch (DomainException) {
    hogcare_respond(['error' => 'Verein oder Station nicht gefunden.'], 404);
} catch (PDOException $e) {
    // PDOException erbt von RuntimeException: vor dem 409-Zweig fangen,
    // sonst werden DB-Fehler als Konflikt fehlberichtet und nicht geloggt.
    error_log('hogcare cases create failed: ' . $e->getCode());
    hogcare_respond(['error' => 'Der Fall konnte nicht angelegt werden. Bitte erneut versuchen.'], 500);
} catch (RuntimeException $e) {
    if ($e->getMessage() === 'idempotency_conflict') {
        // Gleicher Key, geaenderte Angaben: nicht still den alten Fall
        // bestaetigen, sondern bewusst neu anlegen lassen (neuer Key).
        hogcare_respond(['error' => 'Diese Aufnahme wurde bereits mit anderen Angaben gespeichert. Bitte laden Sie die Seite neu und legen Sie den Fall bei Bedarf neu an.'], 409);
    }
    hogcare_respond(['error' => 'Der Fall konnte nicht angelegt werden. Bitte erneut versuchen.'], 409);
}
// Finder-Daten nur mit finder.view laden und ausgeben (Labor: nie).
$finder = hogcare_cases_finder($db, $tenantId, (int)$result['case']['id'], $membership['roles']);
// ANNAHME (im PR markiert): Neuanlage 201, Idempotency-Replay 200.
hogcare_respond(
    ['case' => hogcare_cases_dto($result['case'], $finder), 'replayed' => $result['replayed']],
    $result['replayed'] ? 200 : 201
);
