<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/teams-lib.php';

// Teams-Verwaltung (Issue #17): GET listet sichtbare Teams,
// POST fuehrt eine Aktion aus. Rechte prueft teams-lib.php serverseitig.
$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET' && $method !== 'POST') {
    header('Allow: GET, POST');
    hogcare_respond(['error' => 'Methode nicht erlaubt.'], 405);
}
$db = hogcare_db();
$session = hogcare_require_auth($db);
try {
    if ($method === 'GET') {
        $tenantId = filter_input(INPUT_GET, 'tenantId', FILTER_VALIDATE_INT);
        if ($tenantId === false || $tenantId === null) {
            hogcare_respond(['error' => 'Verein fehlt.'], 422);
        }
        $actor = hogcare_teams_actor($db, (int)$session['user']['id'], $tenantId);
        hogcare_respond(hogcare_teams_list($db, $actor));
    }
    hogcare_require_json_request();
    hogcare_require_csrf($session);
    $data = hogcare_request_data();
    $tenantId = is_int($data['tenantId'] ?? null) ? $data['tenantId'] : 0;
    $actor = hogcare_teams_actor($db, (int)$session['user']['id'], $tenantId);
    $action = is_string($data['action'] ?? null) ? $data['action'] : '';
    $teamId = is_int($data['teamId'] ?? null) ? $data['teamId'] : 0;
    $membershipId = is_int($data['membershipId'] ?? null) ? $data['membershipId'] : 0;
    switch ($action) {
        case 'create':
            hogcare_respond(['id' => hogcare_teams_create($db, $actor, $data['name'] ?? null)], 201);
        case 'rename':
            hogcare_teams_rename($db, $actor, $teamId, $data['name'] ?? null);
            break;
        case 'setActive':
            $isActive = hogcare_teams_valid_is_active($data['isActive'] ?? null);
            hogcare_teams_set_active($db, $actor, $teamId, $isActive);
            break;
        case 'addMember':
            hogcare_teams_member_change($db, $actor, $teamId, $membershipId, 'add', $data['teamRole'] ?? null);
            break;
        case 'setMemberRole':
            hogcare_teams_member_change($db, $actor, $teamId, $membershipId, 'setRole', $data['teamRole'] ?? null);
            break;
        case 'removeMember':
            hogcare_teams_member_change($db, $actor, $teamId, $membershipId, 'remove');
            break;
        default:
            hogcare_respond(['error' => 'Ungültige Aktion.'], 422);
    }
    hogcare_respond(hogcare_teams_list($db, $actor));
} catch (HogcareTeamsException $e) {
    hogcare_respond(['error' => $e->getMessage()], $e->status);
}
