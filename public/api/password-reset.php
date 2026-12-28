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
    $from = hogcare_env('HOGCARE_MAIL_FROM');
    $fromHeader = hogcare_mail_from_header($from, hogcare_env('HOGCARE_MAIL_FROM_NAME'));
    $publicUrl = hogcare_env('HOGCARE_PUBLIC_URL');
    // Mail nur, wenn sie nach der Antwort laufen kann (PHP-FPM):
    // ohne fastcgi_finish_request() wuerde mail() im Shutdown vor
    // Antwortende laufen und bekannte Adressen per Latenz verraten
    // (Copilot #123). Sonst kein Versand, Admin-Link bleibt Fallback.
    $url = $token !== null ? hogcare_password_reset_mail_url($from, $publicUrl, $token) : null;
    if ($url !== null && $fromHeader !== null && function_exists('fastcgi_finish_request')) {
        register_shutdown_function(static function () use ($email, $url, $fromHeader): void { fastcgi_finish_request(); @mail($email, 'HogCare: Passwort zurücksetzen', "Setzen Sie Ihr Passwort innerhalb von 60 Minuten zurück:\n$url\n\nFalls Sie das nicht angefordert haben, ignorieren Sie diese E-Mail.", 'From: ' . $fromHeader . "\r\nContent-Type: text/plain; charset=utf-8"); });
    }
    // Mindestantwortzeit: bekannte/unbekannte Adressen gleich schnell.
    $elapsedMs = (microtime(true) - $startedAt) * 1000;
    if ($elapsedMs < 300) { usleep((int)((300 - $elapsedMs) * 1000)); }
    hogcare_respond(['ok' => true, 'message' => 'Falls ein aktives Konto existiert und E-Mail-Versand eingerichtet ist, wurde ein Link gesendet. Sonst hilft die Stationsleitung mit einem Reset-Link.']);
}
if ($action === 'redeem') {
    $ok = hogcare_redeem_password_reset($db, is_string($data['token'] ?? null) ? $data['token'] : '', is_string($data['password'] ?? null) ? $data['password'] : '');
    if (!$ok) hogcare_respond(['error' => 'Der Link ist ungültig oder abgelaufen, oder das Passwort ist zu kurz (mindestens 12 Zeichen).'], 422);
    hogcare_clear_session_cookie();
    hogcare_respond(['ok' => true]);
}
hogcare_respond(['error' => 'Ungültige Aktion.'], 422);
