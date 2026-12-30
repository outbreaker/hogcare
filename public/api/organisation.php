<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/organisation-lib.php';

/**
 * Organisations-Baum (Issue #208): nur Lesen (GET).
 * Sichtbarkeit prueft organisation-lib.php serverseitig anhand der
 * bestehenden Berechtigungen; fremder Verein 404, ohne Zugang 403.
 * Keine Kontakt-/Finder-PII in der Antwort.
 */
$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET') {
    header('Allow: GET');
    hogcare_respond(['error' => 'Methode nicht erlaubt.'], 405);
}
$db = hogcare_db();
$session = hogcare_require_auth($db);
try {
    $tenantId = filter_input(INPUT_GET, 'tenantId', FILTER_VALIDATE_INT);
    if ($tenantId === false || $tenantId === null || $tenantId < 1) {
        hogcare_respond(['error' => 'Verein fehlt.'], 422);
    }
    $actor = hogcare_organisation_actor($db, (int)$session['user']['id'], $tenantId);
    hogcare_respond(hogcare_organisation_tree($db, $actor));
} catch (HogcareOrganisationException $e) {
    hogcare_respond(['error' => $e->getMessage()], $e->status);
}
