<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';
hogcare_require_method('GET');
$db = hogcare_db();
$session = hogcare_require_auth($db);
// Rotate CSRF token so the frontend can keep it in memory after a reload.
$csrf = hogcare_token();
$db->prepare('UPDATE auth_sessions SET csrf_hash = ? WHERE id = ?')
    ->execute([hogcare_token_hash($csrf), $session['sessionId']]);
hogcare_respond(['user' => $session['user'], 'csrfToken' => $csrf]);
