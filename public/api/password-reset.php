<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';
hogcare_require_method('POST');
hogcare_require_json_request();
$data = hogcare_request_data();
$action = is_string($data['action'] ?? null) ? $data['action'] : '';
$db = hogcare_db();
if ($action === 'request') {
    $startedAt = microtime(true);
    $email = hogcare_normalize_email(is_string($data['email'] ?? null) ? $data['email'] : '');
    $token = hogcare_request_password_reset($db, $email, (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
    $message = $token !== null
        ? hogcare_password_reset_mail_message(hogcare_env('HOGCARE_MAIL_FROM'), hogcare_env('HOGCARE_MAIL_FROM_NAME'), hogcare_env('HOGCARE_PUBLIC_URL'), $token)
        : null;
    if ($message !== null) {
        if (function_exists('fastcgi_finish_request')) {
            // Versand erst nach der Antwort (PHP-FPM), damit bekannte
            // Adressen nicht per Latenz auffallen (Copilot #123).
            register_shutdown_function(static function () use ($email, $message): void { fastcgi_finish_request(); hogcare_send_password_reset_mail($email, $message); });
        } else {
            // Shared Hosting ohne FPM (Apache/mod_php, CGI): frueher
            // wurde hier gar nicht gesendet. Synchron senden und die
            // Mindestantwortzeit unten maskiert die Latenz.
            hogcare_send_password_reset_mail($email, $message);
        }
    }
    // Mindestantwortzeit: bekannte/unbekannte Adressen gleich schnell.
    $elapsedMs = (microtime(true) - $startedAt) * 1000;
    if ($elapsedMs < 2000) { usleep((int)((2000 - $elapsedMs) * 1000)); }
    hogcare_respond(['ok' => true, 'message' => 'Falls ein aktives Konto existiert und E-Mail-Versand eingerichtet ist, wurde ein Link gesendet. Sonst hilft die Stationsleitung mit einem Reset-Link.']);
}
if ($action === 'redeem') {
    $ok = hogcare_redeem_password_reset($db, is_string($data['token'] ?? null) ? $data['token'] : '', is_string($data['password'] ?? null) ? $data['password'] : '');
    if (!$ok) hogcare_respond(['error' => 'Der Link ist ungültig oder abgelaufen, oder das Passwort ist zu kurz (mindestens 12 Zeichen).'], 422);
    hogcare_clear_session_cookie();
    hogcare_respond(['ok' => true]);
}
hogcare_respond(['error' => 'Ungültige Aktion.'], 422);
