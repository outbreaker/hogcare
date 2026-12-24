<?php
declare(strict_types=1);
require_once __DIR__ . '/invitations-lib.php';

// Einladungsverwaltung: GET = Liste, POST = erstellen/widerrufen.
// Alle Aktionen brauchen members.invite im jeweiligen Verein (Backend-Check
// in invitations-lib), Schreibzugriffe zusaetzlich CSRF.
$db = hogcare_db();
$session = hogcare_require_auth($db);
$userId = (int)$session['user']['id'];

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        $tenantId = filter_input(INPUT_GET, 'tenantId', FILTER_VALIDATE_INT);
        if ($tenantId === false || $tenantId === null || $tenantId <= 0) {
            hogcare_respond(['error' => 'Ungültige Anfrage.'], 400);
        }
        hogcare_respond(['invitations' => hogcare_list_invitations($db, $userId, $tenantId)]);
    }

    hogcare_require_method('POST');
    hogcare_require_json_request();
    hogcare_require_csrf($session);
    $data = hogcare_request_data();
    $tenantId = $data['tenantId'] ?? null;
    if (!is_int($tenantId) || $tenantId <= 0) {
        hogcare_respond(['error' => 'Ungültige Anfrage.'], 400);
    }
    $action = is_string($data['action'] ?? null) ? $data['action'] : '';
    if ($action === 'create') {
        $email = is_string($data['email'] ?? null) ? $data['email'] : '';
        $roles = is_array($data['roles'] ?? null) ? $data['roles'] : [];
        $teamId = $data['teamId'] ?? null;
        if ($teamId !== null && (!is_int($teamId) || $teamId <= 0)) {
            hogcare_respond(['error' => 'Ungültige Anfrage.'], 400);
        }
        $invitation = hogcare_create_invitation($db, $userId, $tenantId, $email, $roles, $teamId);
        hogcare_respond(['invitation' => $invitation], 201);
    }
    if ($action === 'revoke') {
        $invitationId = $data['invitationId'] ?? null;
        if (!is_int($invitationId) || $invitationId <= 0) {
            hogcare_respond(['error' => 'Ungültige Anfrage.'], 400);
        }
        hogcare_revoke_invitation($db, $userId, $tenantId, $invitationId);
        hogcare_respond(['ok' => true]);
    }
    hogcare_respond(['error' => 'Ungültige Anfrage.'], 400);
} catch (HogcareInviteException $e) {
    hogcare_respond(['error' => $e->getMessage(), 'code' => $e->errorCode], $e->status);
}
