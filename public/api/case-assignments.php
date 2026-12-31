<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/case-assignments-lib.php';

/**
 * Fallliste/Detail und Zuweisung (Issues #18/#33, Grundlage #23/#24).
 * GET ?tenantId=[&caseId=|&candidates=1|&status=&stationId=&assignment=&phase=&search=
 *      &limit=&offset=|&cursorIntakeAt=&cursorCaseId=]
 * POST {tenantId, action: assign|unassign|decline|close|markRelease|updateMasterData|rollbackMasterData|createVeterinarian, ...}
 * POST {tenantId, action: searchCases, q} Live-Suche (#179): Suchbegriff
 * nur im Body, nie als GET-Parameter (Findername in Logs/Verlauf).
 * Fremder Verein und nicht sichtbarer Fall: 404. Mitglied ohne
 * Fallrechte (z. B. nur Labor) in der Liste: 403 ohne Daten.
 * Finder-Daten nur im Detail und nur nach Zugriffspraedikat.
 * Welle 0: Datei in Deploy-Allowlists aufnehmen (package kopiert
 * public/api bereits vollstaendig, Check-Skripte listen explizit).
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
} else {
    hogcare_require_json_request();
    hogcare_require_csrf($session);
    $data = hogcare_request_data();
    $tenantId = $data['tenantId'] ?? null;
}
if (!is_int($tenantId) || $tenantId < 1) {
    hogcare_respond(['error' => 'Bitte einen Verein auswählen.', 'code' => 'tenant_invalid'], 422);
}
$membership = hogcare_cases_membership($db, $userId, $tenantId);
if ($membership === null) {
    hogcare_respond(['error' => 'Verein nicht gefunden.', 'code' => 'tenant_not_found'], 404);
}
$membershipId = $membership['id'];
$roles = $membership['roles'];

try {
    if ($method === 'GET') {
        $caseId = filter_input(INPUT_GET, 'caseId', FILTER_VALIDATE_INT);
        if (is_int($caseId) && $caseId > 0) {
            if (filter_input(INPUT_GET, 'label', FILTER_UNSAFE_RAW) === '1') {
                $label = hogcare_case_label_detail($db, $tenantId, $membershipId, $roles, $caseId);
                if ($label === null) {
                    hogcare_respond(['error' => 'Fall nicht gefunden.', 'code' => 'case_not_found'], 404);
                }
                hogcare_respond(['case' => $label]);
            }
            $detail = hogcare_case_detail($db, $tenantId, $membershipId, $roles, $caseId);
            if ($detail === null) {
                hogcare_respond(['error' => 'Fall nicht gefunden.', 'code' => 'case_not_found'], 404);
            }
            hogcare_respond([
                'case' => $detail,
                'candidates' => hogcare_case_assignment_candidates($db, $tenantId, $roles),
                'phases' => array_map(
                    static fn(string $key, string $label): array => ['key' => $key, 'label' => $label],
                    array_keys(HOGCARE_CASE_PHASES), array_values(HOGCARE_CASE_PHASES)
                ),
                'closureTypes' => array_map(
                    static fn(string $key, string $label): array => ['key' => $key, 'label' => $label],
                    array_keys(HOGCARE_CASE_CLOSURE_TYPES), array_values(HOGCARE_CASE_CLOSURE_TYPES)
                ),
            ]);
        }
        // Nur freie Stationsplätze für die Fallaufnahme (#169):
        // keine Fallliste und keine Personen-Kandidaten laden, nur
        // um freie Boxen zu zeigen. Ohne cases.assign liefert der
        // Helper null und der Endpunkt antwortet 403 ohne Daten;
        // Cross-Tenant ist oben bereits 404. Ausgeliefert werden
        // serverseitig gefiltert nur freie Stationsplätze ohne
        // Besitzer, keine Mitglieder/Tierärzte und keine Finder-PII.
        if (filter_input(INPUT_GET, 'candidates', FILTER_UNSAFE_RAW) === '1') {
            $candidates = hogcare_case_assignment_candidates($db, $tenantId, $roles);
            if ($candidates === null) {
                hogcare_respond([
                    'error' => 'Sie dürfen keine Fälle zuweisen.',
                    'code' => 'assignment_forbidden',
                ], 403);
            }
            $stationPlaces = array_values(array_filter(
                $candidates['places'] ?? [],
                static fn(array $place): bool =>
                    ($place['ownerMembershipId'] ?? null) === null
                    && (int)($place['free'] ?? 0) > 0
            ));
            hogcare_respond(['candidates' => ['places' => $stationPlaces]]);
        }
        $stationId = filter_input(INPUT_GET, 'stationId', FILTER_VALIDATE_INT);
        $result = hogcare_case_list($db, $tenantId, $membershipId, $roles, [
            'status' => filter_input(INPUT_GET, 'status', FILTER_UNSAFE_RAW),
            'stationId' => is_int($stationId) && $stationId > 0 ? $stationId : null,
            'assignment' => filter_input(INPUT_GET, 'assignment', FILTER_UNSAFE_RAW),
            'phase' => filter_input(INPUT_GET, 'phase', FILTER_UNSAFE_RAW),
            'search' => filter_input(INPUT_GET, 'search', FILTER_UNSAFE_RAW),
            'limit' => filter_input(INPUT_GET, 'limit', FILTER_VALIDATE_INT) ?: 100,
            'offset' => filter_input(INPUT_GET, 'offset', FILTER_VALIDATE_INT) ?: 0,
            // Keyset-Seitenzeiger unveraendert durchreichen; Validierung
            // (inkl. unvollstaendiger/ungueltiger Cursor -> 422) im Helper.
            'cursorIntakeAt' => filter_input(INPUT_GET, 'cursorIntakeAt', FILTER_UNSAFE_RAW),
            'cursorCaseId' => filter_input(INPUT_GET, 'cursorCaseId', FILTER_VALIDATE_INT),
        ]);
        hogcare_respond([
            'cases' => $result['cases'],
            'nextCursor' => $result['nextCursor'],
            'summary' => $result['summary'],
            'canViewAll' => $result['canViewAll'],
            'stations' => $result['stations'],
            'candidates' => hogcare_case_assignment_candidates($db, $tenantId, $roles),
        ]);
    }

    $action = $data['action'] ?? null;
    if ($action === 'searchCases') {
        $suggestions = hogcare_case_search_suggestions(
            $db, $tenantId, $membershipId, $roles,
            is_string($data['q'] ?? null) ? $data['q'] : '');
        hogcare_respond(['suggestions' => $suggestions]);
    }
    // Sichtbarkeits-Ordnung: Wer den Fall nicht sehen darf, bekommt
    // auch bei verbotenen Aktionen 404 statt 403 (keine Existenzinfo).
    if (in_array($action, ['assign', 'unassign', 'close', 'updateMasterData', 'rollbackMasterData'], true)
        && is_int($data['caseId'] ?? null)
        && hogcare_case_access($db, $tenantId, $membershipId, $roles, (int)$data['caseId']) === null) {
        hogcare_respond(['error' => 'Fall nicht gefunden.', 'code' => 'case_not_found'], 404);
    }
    if ($action === 'createVeterinarian') {
        hogcare_respond(hogcare_veterinarian_create($db, $tenantId, $membershipId, $roles, $userId, $data));
    }
    $result = match ($action) {
        'assign' => hogcare_case_assign($db, $tenantId, $membershipId, $roles, $userId, $data),
        'unassign' => hogcare_case_unassign($db, $tenantId, $membershipId, $roles, $userId, $data),
        'decline' => hogcare_case_decline($db, $tenantId, $membershipId, $roles, $userId, $data),
        'close' => hogcare_case_close($db, $tenantId, $membershipId, $roles, $userId, $data),
        'markRelease' => hogcare_case_mark_release($db, $tenantId, $membershipId, $roles, $userId, $data),
        'updateMasterData' => hogcare_case_update_master_data($db, $tenantId, $membershipId, $roles, $userId, $data),
        'rollbackMasterData' => hogcare_case_rollback_master_data($db, $tenantId, $membershipId, $roles, $userId, $data),
        default => throw new HogcareCaseAssignmentException('Ungültige Aktion.', 422, 'action_invalid'),
    };
    $detail = is_int($data['caseId'] ?? null)
        ? hogcare_case_detail($db, $tenantId, $membershipId, $roles, (int)$data['caseId'])
        : null;
    hogcare_respond(['result' => $result, 'case' => $detail]);
} catch (HogcareCaseAssignmentException $e) {
    hogcare_respond(['error' => $e->getMessage(), 'code' => $e->errorCode] + $e->extra, $e->status);
} catch (PDOException $e) {
    error_log('hogcare case assignments failed: ' . $e->getCode());
    hogcare_respond(['error' => 'Die Aktion konnte nicht ausgeführt werden. Bitte erneut versuchen.'], 500);
}
