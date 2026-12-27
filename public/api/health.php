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
echo json_encode(['status' => 'ok', 'app' => $app, 'tenant' => $tenant], JSON_UNESCAPED_UNICODE);
