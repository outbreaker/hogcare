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
    $publicUrl = hogcare_env('HOGCARE_PUBLIC_URL');
    // Mail nur, wenn sie nach der Antwort laufen kann (PHP-FPM):
    // ohne fastcgi_finish_request() wuerde mail() im Shutdown vor
    // Antwortende laufen und bekannte Adressen per Latenz verraten
    // (Copilot #123). Sonst kein Versand, Admin-Link bleibt Fallback.
    if ($token !== null && $from !== null && hogcare_valid_email($from) && $publicUrl !== null
        && function_exists('fastcgi_finish_request')) {
        // Nur konfigurierte kanonische URL, nie HTTP_HOST (Copilot #123).
        $parts = parse_url($publicUrl);
        // Reset-Token nur ueber HTTPS versenden; http nur lokal (Copilot #123).
        $isLocal = in_array(strtolower((string)($parts['host'] ?? '')), ['localhost', '127.0.0.1', '::1'], true);
        if (is_array($parts) && (($parts['scheme'] ?? '') === 'https' || (($parts['scheme'] ?? '') === 'http' && $isLocal))
            && !empty($parts['host']) && !isset($parts['user']) && !isset($parts['pass'])
            && !isset($parts['query']) && !isset($parts['fragment'])) {
            $url = rtrim($publicUrl, '/') . '/#reset=' . rawurlencode($token);
            register_shutdown_function(static function () use ($email, $url, $from): void { fastcgi_finish_request(); @mail($email, 'HogCare: Passwort zurücksetzen', "Setzen Sie Ihr Passwort innerhalb von 60 Minuten zurück:\n$url\n\nFalls Sie das nicht angefordert haben, ignorieren Sie diese E-Mail.", 'From: ' . $from . "\r\nContent-Type: text/plain; charset=utf-8"); });
        }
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
