<?php
declare(strict_types=1);
require_once __DIR__ . '/statistics-lib.php';
hogcare_require_method('GET');
$db = hogcare_db();
$session = hogcare_require_auth($db);
try {
    $tenantId = filter_input(INPUT_GET, 'tenantId', FILTER_VALIDATE_INT);
    if (!$tenantId || $tenantId < 1) { hogcare_respond(['error' => 'Verein fehlt.'], 422); }
    $stationRaw = filter_input(INPUT_GET, 'stationId', FILTER_VALIDATE_INT);
    if (isset($_GET['stationId']) && (!$stationRaw || $stationRaw < 1)) {
        hogcare_respond(['error' => 'Station ist ungültig.'], 422);
    }
    $from = isset($_GET['from']) && is_string($_GET['from']) ? $_GET['from'] : null;
    $to = isset($_GET['to']) && is_string($_GET['to']) ? $_GET['to'] : null;
    if ((isset($_GET['from']) && $from === null) || (isset($_GET['to']) && $to === null)) {
        hogcare_respond(['error' => 'Zeitraum ist ungültig (Datum als JJJJ-MM-TT).'], 422);
    }
    $actor = hogcare_statistics_actor($db, (int)$session['user']['id'], $tenantId);
    $period = hogcare_statistics_period($from, $to);
    hogcare_respond(hogcare_statistics($db, $actor, $period, $stationRaw ?: null));
} catch (HogcareStatisticsException $e) {
    hogcare_respond(['error' => $e->getMessage()], $e->status);
} catch (PDOException $e) {
    error_log('statistics: ' . $e->getMessage());
    hogcare_respond(['error' => 'Statistik konnte nicht verarbeitet werden.'], 500);
}
