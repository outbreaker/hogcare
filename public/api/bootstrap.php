<?php
declare(strict_types=1);
// Gemeinsamer Einstieg für API-Endpunkte. Konfiguration nur per Umgebung
// oder hogcare-config.php ausserhalb des PR-/App-Verzeichnisses (wie FeWoDashboard).
(function (): void {
    $configFile = getenv('HOGCARE_CONFIG');
    if ($configFile === false || $configFile === '') {
        $appRoot = dirname(__DIR__);
        foreach ([dirname($appRoot) . '/hogcare-config.php', $appRoot . '/hogcare-config.php'] as $candidate) {
            if (is_file($candidate)) { $configFile = $candidate; break; }
        }
    }
    if (is_string($configFile) && $configFile !== '' && is_file($configFile)) {
        $runtimeConfig = require $configFile;
        if (is_array($runtimeConfig)) {
            foreach ($runtimeConfig as $key => $value) {
                $current = is_string($key) ? getenv($key) : false;
                if (is_string($key) && is_string($value) && ($current === false || $current === '')) {
                    putenv($key . '=' . $value);
                }
            }
        }
    }
})();
function hogcare_env(string $name, ?string $default = null): ?string {
    $value = getenv($name);
    return $value === false || $value === '' ? $default : $value;
}
function hogcare_json(array $data, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
function hogcare_respond(array $data, int $status = 200): never {
    hogcare_json($data, $status);
    exit;
}
function hogcare_db(): PDO {
    static $connection;
    if ($connection instanceof PDO) { return $connection; }
    $driver = hogcare_env('DB_DRIVER', 'mysql');
    try {
        if ($driver === 'sqlite') {
            $database = hogcare_env('DB_DATABASE');
            if ($database === null) { hogcare_respond(['error' => 'Datenbank ist nicht konfiguriert.'], 500); }
            $connection = new PDO('sqlite:' . $database, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $connection->exec('PRAGMA foreign_keys = ON');
            return $connection;
        }
        if ($driver !== 'mysql') { hogcare_respond(['error' => 'Datenbanktreiber wird nicht unterstützt.'], 500); }
        $host = hogcare_env('DB_HOST', '127.0.0.1');
        $port = hogcare_env('DB_PORT', '3306');
        $database = hogcare_env('DB_DATABASE');
        $user = hogcare_env('DB_USER');
        $password = getenv('DB_PASSWORD');
        if ($database === null || $user === null || $password === false) {
            hogcare_respond(['error' => 'Datenbank ist nicht konfiguriert.'], 500);
        }
        $connection = new PDO(
            sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $database),
            $user,
            $password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );
        return $connection;
    } catch (PDOException) {
        hogcare_respond(['error' => 'Datenbank ist gerade nicht erreichbar.'], 500);
    }
}
function hogcare_request_data(): array {
    $body = file_get_contents('php://input');
    $data = json_decode($body ?: '{}', true);
    if (!is_array($data)) { hogcare_respond(['error' => 'Ungültige Anfrage.'], 400); }
    return $data;
}
function hogcare_require_method(string $method): void {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== $method) {
        header('Allow: ' . $method);
        hogcare_respond(['error' => 'Methode nicht erlaubt.'], 405);
    }
}
function hogcare_require_json_request(): void {
    // Custom header + JSON content type force a CORS preflight cross-origin,
    // which blocks login CSRF via simple requests.
    $contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
    if (!str_contains($contentType, 'application/json')
        || (string)($_SERVER['HTTP_X_HOGCARE_REQUEST'] ?? '') !== '1') {
        hogcare_respond(['error' => 'Ungültige Anfrage.'], 400);
    }
}
