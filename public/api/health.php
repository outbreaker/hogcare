<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
// Vereinsname/Produkt aus der zentralen Branding-Konfiguration
// (public/branding/branding.json, Issue #37); Demo-Werte als Fallback.
$app = 'HogCare';
$tenant = 'Demo e.V.';
$configFile = __DIR__ . '/../branding/branding.json';
if (is_readable($configFile)) {
    $config = json_decode((string) file_get_contents($configFile), true);
    if (is_array($config)) {
        // Gleiche Limits wie die Frontend-Normalisierung (src/branding.ts):
        // productName 40, clubName 160 Zeichen (wie tenants.name), erst
        // kuerzen, dann pruefen.
        foreach (['productName' => [&$app, 40], 'clubName' => [&$tenant, 160]] as $key => [&$target, $max]) {
            $value = $config[$key] ?? null;
            if (is_string($value)) {
                $clean = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', ' ', $value));
                $clean = function_exists('mb_substr') ? mb_substr($clean, 0, $max) : substr($clean, 0, $max);
                // Produktname bleibt erkennbar HogCare (wie Frontend).
                if ($clean !== '' && ($key !== 'productName' || stripos($clean, 'hogcare') !== false)) {
                    $target = $clean;
                }
            }
        }
        unset($target);
    }
}
// Mail-Diagnose ohne Werte (#122): nur ob die Runtime-Config die
// Variablen enthaelt und welche PHP-SAPI laeuft, damit ein fehlender
// Versand von aussen einzuordnen ist. Keine Adressen/URLs ausgeben.
$mailConfig = ['mailFromSet' => false, 'mailFromNameSet' => false, 'publicUrlSet' => false];
// Nur Schluesselpraesenz im Config-Text pruefen, Datei nicht ausfuehren.
// Gleiche Config-Suche wie bootstrap.php: HOGCARE_CONFIG hat Vorrang
// und ersetzt die Standardorte (kein Fallback, wenn gesetzt).
$envConfigFile = getenv('HOGCARE_CONFIG');
$configCandidates = ($envConfigFile !== false && $envConfigFile !== '')
    ? [$envConfigFile]
    : [__DIR__ . '/../hogcare-config.php', __DIR__ . '/../../hogcare-config.php'];
foreach ($configCandidates as $candidate) {
    if (is_readable($candidate)) {
        $configText = (string) file_get_contents($candidate);
        $mailConfig['mailFromSet'] = str_contains($configText, "'HOGCARE_MAIL_FROM' =>");
        $mailConfig['mailFromNameSet'] = str_contains($configText, "'HOGCARE_MAIL_FROM_NAME' =>");
        $mailConfig['publicUrlSet'] = str_contains($configText, "'HOGCARE_PUBLIC_URL' =>");
        break;
    }
}
foreach (['HOGCARE_MAIL_FROM' => 'mailFromSet', 'HOGCARE_MAIL_FROM_NAME' => 'mailFromNameSet', 'HOGCARE_PUBLIC_URL' => 'publicUrlSet'] as $envName => $key) {
    $envValue = getenv($envName);
    if ($envValue !== false && $envValue !== '') $mailConfig[$key] = true;
}
echo json_encode(['status' => 'ok', 'app' => $app, 'tenant' => $tenant, 'mail' => $mailConfig + [
    'fastcgiFinishRequest' => function_exists('fastcgi_finish_request'),
    'sapi' => PHP_SAPI,
]], JSON_UNESCAPED_UNICODE);
