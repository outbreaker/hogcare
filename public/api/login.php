<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';
hogcare_require_method('POST');
hogcare_require_json_request();
$data = hogcare_request_data();
$email = hogcare_normalize_email(is_string($data['email'] ?? null) ? $data['email'] : '');
$password = is_string($data['password'] ?? null) ? $data['password'] : '';
if (!hogcare_valid_email($email) || $password === '' || strlen($password) > 1024) {
    hogcare_respond(['error' => 'E-Mail oder Passwort ist nicht korrekt.'], 401);
}
$db = hogcare_db();
$emailHash = hash('sha256', $email);
$ipHash = hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
$attemptId = hogcare_reserve_login_attempt($db, $emailHash, $ipHash);
if ($attemptId === null) {
    hogcare_respond(['error' => 'Zu viele Anmeldeversuche. Bitte warten Sie 15 Minuten.'], 429);
}
$stmt = $db->prepare('SELECT id, email, password_hash, display_name, is_active FROM users WHERE email = ? LIMIT 1');
$stmt->execute([$email]);
$user = $stmt->fetch();
// Dummy hash keeps unknown/deactivated accounts on the same verify path.
$hash = is_array($user) && is_string($user['password_hash'] ?? null)
    ? $user['password_hash']
    : '$argon2id$v=19$m=65536,t=4,p=1$c29tZXNhbHRmb3JkdW1teQ$RdescudvJCsgt3ub+b+dWRWJTmaaJObG';
$passwordOk = password_verify($password, $hash);
if (!$user || (int)$user['is_active'] !== 1 || !$passwordOk) {
    hogcare_respond(['error' => 'E-Mail oder Passwort ist nicht korrekt.'], 401);
}
$payload = hogcare_user_payload($db, $user);
if ($payload['tenants'] === []) {
    hogcare_respond(['error' => 'E-Mail oder Passwort ist nicht korrekt.'], 401);
}
if (password_needs_rehash($hash, PASSWORD_ARGON2ID)) {
    $db->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
        ->execute([password_hash($password, PASSWORD_ARGON2ID), (int)$user['id']]);
}
$token = hogcare_token();
$csrf = hogcare_csrf_token($token);
$expires = time() + HOGCARE_SESSION_DAYS * 86400;
$expiryExpression = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
    ? "datetime(?, 'unixepoch')"
    : 'FROM_UNIXTIME(?)';
$db->prepare(
    "INSERT INTO auth_sessions (user_id, token_hash, csrf_hash, expires_at, last_seen_at)
     VALUES (?, ?, ?, $expiryExpression, CURRENT_TIMESTAMP)"
)->execute([(int)$user['id'], hogcare_token_hash($token), hogcare_token_hash($csrf), $expires]);
$db->prepare('UPDATE users SET last_login_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([(int)$user['id']]);
hogcare_finish_login_attempt($db, $attemptId, true);
hogcare_set_session_cookie($token, $expires);
hogcare_respond(['user' => $payload, 'csrfToken' => $csrf]);
