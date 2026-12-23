<?php
declare(strict_types=1);
// Gemeinsamer Einstieg für API-Endpunkte. Konfiguration per Umgebung oder
// hogcare-config.php im App-Verzeichnis; eine Datei im Parent bleibt kompatibel.
(function (): void {
    $configFile = getenv('HOGCARE_CONFIG');
    if ($configFile === false || $configFile === '') {
        $appRoot = dirname(__DIR__);
        foreach ([$appRoot . '/hogcare-config.php', dirname($appRoot) . '/hogcare-config.php'] as $candidate) {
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

/*
 * Audit-Log-Grundlage (Issue #20). Bewusst hier statt in einer neuen
 * api-Datei, damit keine Deploy-Allowlist angefasst werden muss und
 * offene PRs an auth-/permissions-lib nicht kollidieren. Spaeter als
 * audit-lib.php extrahierbar, sobald die Allowlisten ohnehin angefasst
 * werden.
 *
 * Regeln: nur anfuegen, nie aendern/loeschen (Trigger in Migration 008).
 * Keine PII/Secrets: Metadaten sind auf Codes, IDs und Zahlen begrenzt,
 * sensible Schluessel und Freitext werden verworfen statt gespeichert.
 */
function hogcare_audit_sanitize_metadata(array $metadata, int $depth = 0): array {
    if ($depth > 2) { return []; }
    $clean = [];
    foreach ($metadata as $key => $value) {
        if (count($clean) >= 20) { break; }
        if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/', $key)) { continue; }
        if (preg_match('/password|passwd|token|secret|cookie|csrf|email|e_mail|phone|address|finder|display_name|full_name|first_name|last_name|(^|_)name$/', $key)) { continue; }
        if (is_bool($value) || is_int($value) || (is_float($value) && is_finite($value)) || $value === null) {
            $clean[$key] = $value;
        } elseif (is_string($value) && preg_match('/^[A-Za-z0-9_.:-]{1,80}$/', $value)) {
            // Nur Code-artige Werte (Status, Rolle, Kuerzel). Freitext,
            // E-Mail-Adressen und Namen fallen durch das Muster.
            $clean[$key] = $value;
        } elseif (is_array($value)) {
            $nested = hogcare_audit_sanitize_metadata($value, $depth + 1);
            if ($nested !== []) { $clean[$key] = $nested; }
        }
    }
    return $clean;
}
function hogcare_audit_log(
    PDO $db,
    ?int $tenantId,
    ?int $actorUserId,
    string $action,
    string $entityType,
    int|string|null $entityId = null,
    array $metadata = []
): int {
    foreach ([$tenantId, $actorUserId] as $id) {
        if ($id !== null && $id <= 0) { throw new InvalidArgumentException('audit id'); }
    }
    if (!preg_match('/^[a-z][a-z0-9_.-]{2,79}$/', $action)
        || !preg_match('/^[a-z][a-z0-9_.-]{2,79}$/', $entityType)) {
        throw new InvalidArgumentException('audit action/entity');
    }
    $entityId = $entityId === null ? null : (string)$entityId;
    if ($entityId !== null && !preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $entityId)) {
        throw new InvalidArgumentException('audit entity id');
    }
    $clean = hogcare_audit_sanitize_metadata($metadata);
    $db->prepare(
        'INSERT INTO audit_events (tenant_id, actor_user_id, action, entity_type, entity_id, metadata)
         VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([
        $tenantId, $actorUserId, $action, $entityType, $entityId,
        $clean === [] ? null : json_encode($clean, JSON_UNESCAPED_SLASHES),
    ]);
    return (int)$db->lastInsertId();
}
