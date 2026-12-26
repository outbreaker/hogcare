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
// Kein aktiver Verein: Passwort ist geprueft, also Sitzung ausstellen
// und Identitaet melden statt generischem 401. Nur so kann die Person
// eine Einladung fuer diese E-Mail annehmen (oder sich abmelden);
// regulaerer Zugang bleibt ohne Verein ausgeschlossen (me.php 401).
$tenantless = $payload['tenants'] === [];
// Rehash nur vorbereiten; angewendet wird er in hogcare_complete_login
// unter der User-Sperre auf dem verifizierten Hash (Reset-Race).
$rehashHash = password_needs_rehash($hash, PASSWORD_ARGON2ID)
    ? password_hash($password, PASSWORD_ARGON2ID) : null;
$token = hogcare_token();
$csrf = hogcare_csrf_token($token);
$expires = time() + HOGCARE_SESSION_DAYS * 86400;
// Sitzung und Audit-Eintrag atomar: keine Anmeldung ohne Audit-Spur,
// kein Audit-Eintrag ohne Sitzung. Keine E-Mail/IP im Audit-Log.
// hogcare_create_session sperrt die Nutzerzeile (Deaktivierungs-Race, #21)
// und nutzt die umgebende Transaktion mit.
try {
    if (!hogcare_complete_login($db, (int)$user['id'], $attemptId, $token, $expires, count($payload['tenants']), $hash, $rehashHash)) {
        hogcare_respond(['error' => 'E-Mail oder Passwort ist nicht korrekt.'], 401);
    }
} catch (Throwable) {
    hogcare_respond(['error' => 'Anmeldung ist gerade nicht möglich. Bitte versuchen Sie es erneut.'], 500);
}
hogcare_set_session_cookie($token, $expires);
if ($tenantless) {
    hogcare_respond([
        'user' => null, 'code' => 'tenantless_session',
        'email' => (string)$user['email'], 'csrfToken' => $csrf,
    ]);
}
hogcare_respond(['user' => $payload, 'csrfToken' => $csrf]);
