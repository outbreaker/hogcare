<?php
declare(strict_types=1);
require_once __DIR__ . '/members-lib.php';

hogcare_require_method_any(['GET', 'POST']);
$db = hogcare_db();
$session = hogcare_require_auth($db);
try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        $tenantId = filter_input(INPUT_GET, 'tenantId', FILTER_VALIDATE_INT);
        if (!$tenantId || $tenantId < 1) { hogcare_respond(['error' => 'Verein fehlt.'], 422); }
        $actor = hogcare_members_actor($db, (int)$session['user']['id'], $tenantId);
        hogcare_respond(hogcare_members_list($db, $actor));
    }
    hogcare_require_json_request();
    hogcare_require_csrf($session);
    $data = hogcare_request_data();
    $tenantId = is_int($data['tenantId'] ?? null) ? $data['tenantId'] : 0;
    $membershipId = is_int($data['membershipId'] ?? null) ? $data['membershipId'] : 0;
    $action = is_string($data['action'] ?? null) ? $data['action'] : '';
    if ($tenantId < 1 || $membershipId < 1) { hogcare_respond(['error' => 'Verein oder Mitglied fehlt.'], 422); }
    if ($action === 'password_reset_link') {
        $token = hogcare_members_password_reset_link($db, (int)$session['user']['id'], $tenantId, $membershipId);
        hogcare_respond(['resetToken' => $token, 'expiresInMinutes' => HOGCARE_PASSWORD_RESET_MINUTES]);
    }
    if ($action === 'update_roles') {
        hogcare_members_update_roles($db, (int)$session['user']['id'], $tenantId, $membershipId,
            $data['roles'] ?? null, $data['expectedRoles'] ?? null);
    } else {
        hogcare_members_transition($db, (int)$session['user']['id'], $tenantId, $membershipId, $action);
    }
    $actor = hogcare_members_actor($db, (int)$session['user']['id'], $tenantId);
    hogcare_respond(hogcare_members_list($db, $actor));
} catch (HogcareMembersException $e) {
    hogcare_respond(['error' => $e->getMessage()], $e->status);
}
