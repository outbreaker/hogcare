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
        foreach (['productName' => &$app, 'clubName' => &$tenant] as $key => &$target) {
            $value = $config[$key] ?? null;
            if (is_string($value)) {
                $clean = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', ' ', $value));
                // Produktname bleibt erkennbar HogCare (wie Frontend).
                if ($clean !== '' && ($key !== 'productName' || stripos($clean, 'hogcare') !== false)) {
                    $target = function_exists('mb_substr') ? mb_substr($clean, 0, 80) : substr($clean, 0, 80);
                }
            }
        }
        unset($target);
    }
}
echo json_encode(['status' => 'ok', 'app' => $app, 'tenant' => $tenant], JSON_UNESCAPED_UNICODE);
