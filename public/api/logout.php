<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';
hogcare_require_method('POST');
hogcare_require_json_request();
$db = hogcare_db();
$session = hogcare_require_auth($db);
hogcare_require_csrf($session);
$db->prepare('UPDATE auth_sessions SET revoked_at = CURRENT_TIMESTAMP WHERE id = ?')
    ->execute([$session['sessionId']]);
hogcare_clear_session_cookie();
hogcare_respond(['ok' => true]);
