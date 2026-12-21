<?php
declare(strict_types=1);
// Gemeinsamer Einstieg für spätere API-Endpunkte. Konfiguration nur per Umgebung.
function hogcare_env(string $name, ?string $default = null): ?string {
    $value = getenv($name);
    return $value === false || $value === '' ? $default : $value;
}
function hogcare_json(array $data, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
}
