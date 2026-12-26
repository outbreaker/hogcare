<?php
declare(strict_types=1);
require_once __DIR__ . '/export-lib.php';
hogcare_require_method('GET');
$db = hogcare_db();
$session = hogcare_require_auth($db);
try {
    $tenantId = filter_input(INPUT_GET, 'tenantId', FILTER_VALIDATE_INT);
    if (!$tenantId || $tenantId < 1) { hogcare_respond(['error' => 'Verein fehlt.'], 422); }
    $stationId = null;
    if (isset($_GET['stationId']) && $_GET['stationId'] !== '') {
        $stationId = filter_input(INPUT_GET, 'stationId', FILTER_VALIDATE_INT);
        if (!$stationId || $stationId < 1) { hogcare_respond(['error' => 'Station ist ungültig.'], 422); }
    }
    $includeFinder = false;
    if (isset($_GET['includeFinder'])) {
        if ($_GET['includeFinder'] === '1') { $includeFinder = true; }
        elseif ($_GET['includeFinder'] !== '0') {
            hogcare_respond(['error' => 'Ungültige Anfrage.'], 422);
        }
    }
    $actor = hogcare_export_actor($db, (int)$session['user']['id'], $tenantId, $includeFinder);
    hogcare_export_cases_csv($db, $actor, [
        'stationId' => $stationId,
        'from' => $_GET['from'] ?? null,
        'to' => $_GET['to'] ?? null,
        'includeFinder' => $includeFinder,
    ], static function (string $csv): void {
        // Läuft unter den Berechtigungssperren (siehe export-lib).
        http_response_code(200);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="hogcare-faelle.csv"');
        header('Cache-Control: no-store');
        echo $csv;
    });
} catch (HogcareExportException $e) {
    hogcare_respond(['error' => $e->getMessage()], $e->status);
} catch (Throwable $e) {
    error_log('export: ' . $e->getMessage());
    hogcare_respond(['error' => 'Export konnte nicht erstellt werden.'], 500);
}
