<?php
declare(strict_types=1);
// App-Zeitzone ist Europe/Berlin: DATETIME/DATE/TIME sind Berliner
// Wandzeit, TIMESTAMP ist per UTC-Session unten ein UTC-Instant.
// Beides unabhaengig von PHP-/DB-Server-Defaults des Hostings.
date_default_timezone_set('Europe/Berlin');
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
    echo json_encode(hogcare_mark_utc_instants($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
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
        hogcare_mysql_utc_session($connection);
        return $connection;
    } catch (PDOException) {
        hogcare_respond(['error' => 'Datenbank ist gerade nicht erreichbar.'], 500);
    }
}
/**
 * MySQL-Session immer UTC (+00:00 braucht keine TZ-Tabellen; benannte
 * Zone Europe/Berlin scheitert ohne sie, DB unerreichbar). TIMESTAMP
 * ist naive UTC, DATETIME bleibt Berliner Wandzeit. hogcare_json
 * markiert Instant-Felder mit Z, UI rechnet nach Berlin um.
 */
function hogcare_mysql_utc_session(PDO $connection): void {
    $connection->exec("SET time_zone = '+00:00'");
}
/**
 * Aktueller Zeitpunkt in Europe/Berlin. Wegen der UTC-MySQL-Session
 * duerfen Wandzeit-Spalten (DATETIME/DATE/TIME) nie CURRENT_TIMESTAMP/
 * CURRENT_DATE/CURRENT_TIME nutzen; sie bekommen explizite Berlin-Werte.
 * TIMESTAMP-Spalten bleiben dagegen UTC und duerfen CURRENT_TIMESTAMP
 * weiter verwenden.
 */
function hogcare_berlin_now(?int $epoch = null): DateTimeImmutable {
    $berlin = new DateTimeZone('Europe/Berlin');
    if ($epoch === null) { return new DateTimeImmutable('now', $berlin); }
    return (new DateTimeImmutable('@' . $epoch))->setTimezone($berlin);
}
function hogcare_berlin_wall_time(?int $epoch = null): string {
    return hogcare_berlin_now($epoch)->format('Y-m-d H:i:s');
}
function hogcare_mark_utc_instants(mixed $value, ?string $key = null): mixed {
    static $instantKeys = ['createdAt','updatedAt','assignedAt','recordedAt','expiresAt','revokedAt','acceptedAt','decidedAt','endedAt','lastLoginAt','lastSeenAt','created_at','updated_at','assigned_at','recorded_at','expires_at','revoked_at','accepted_at','decided_at','ended_at'];
    if (is_array($value)) { $out=[]; foreach($value as $k=>$v){$out[$k]=hogcare_mark_utc_instants($v,is_string($k)?$k:null);} return $out; }
    if ($key!==null && in_array($key,$instantKeys,true) && is_string($value)
        && preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?$/',$value)) {
        return str_replace(' ','T',$value).'Z';
    }
    return $value;
}
/**
 * Naive DB-Zeit als Epoch lesen: MySQL-Session ist UTC (oben),
 * SQLite CURRENT_TIMESTAMP ebenfalls UTC.
 */
function hogcare_utc_timestamp_epoch(string $value): ?int {
    // Naive DB-TIMESTAMP-Werte sind UTC (MySQL-Session +00:00, SQLite
    // CURRENT_TIMESTAMP); explizite Offsets/Z bleiben massgeblich.
    // Nicht strtotime(): PHP-Default ist Europe/Berlin und wuerde
    // naive UTC-Werte um 1-2 Stunden verschieben.
    try {
        $parsed = new DateTimeImmutable($value, new DateTimeZone('UTC'));
    } catch (Throwable) {
        return null;
    }
    $errors = DateTimeImmutable::getLastErrors();
    if ($errors !== false && ($errors['warning_count'] || $errors['error_count'])) {
        return null;
    }
    return $parsed->getTimestamp();
}
function hogcare_db_timestamp_epoch(PDO $db, string $value): ?int {
    return hogcare_utc_timestamp_epoch($value);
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
function hogcare_require_method_any(array $methods): void {
    $actual = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (!in_array($actual, $methods, true)) {
        header('Allow: ' . implode(', ', $methods));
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
 * Keine PII/Secrets: Metadaten nur per Allowlist (Code-Schluessel,
 * *_count/*_id, Rollenlisten), alles andere wird verworfen.
 */
function hogcare_audit_sanitize_metadata(array $metadata, int $depth = 0): array {
    // Allowlist statt Muster: Nur bekannte Code-Schluessel duerfen
    // String-Werte tragen, und auch die nur als Kleinbuchstaben-Code.
    // Beliebige alphanumerische Werte (username, comment, ...) fallen
    // raus, damit keine PII/Freitexte im Audit landen. Zahlen/Bool/
    // NULL nur unter *_count/*_id oder Allowlist-Schluesseln,
    // verschachtelt nur Rollenlisten aus Codes.
    $codeKeys = ['status', 'reason', 'role', 'source', 'channel', 'result', 'outcome', 'method', 'scope', 'kind', 'type'];
    // Schicht-Bedarf (#211): Wochentag/Zeiten als Minuten ab
    // Mitternacht, damit Alt/Neu im Audit rekonstruierbar ist.
    $numericKeys = [
        'retention_years', 'previous_retention_years',
        'weekday', 'previous_weekday',
        'start_minute', 'end_minute',
        'previous_start_minute', 'previous_end_minute',
        // Geltungszeitraum des Templates als JJJJMMTT-Zahl.
        'starts_on', 'ends_on', 'previous_starts_on', 'previous_ends_on',
    ];
    $clean = [];
    foreach ($metadata as $key => $value) {
        if (count($clean) >= 20) { break; }
        if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/', $key)) { continue; }
        if (is_string($value)) {
            if (in_array($key, $codeKeys, true) && preg_match('/^[a-z][a-z0-9_.-]{0,79}$/', $value)) {
                $clean[$key] = $value;
            }
        } elseif (is_bool($value) || is_int($value) || (is_float($value) && is_finite($value)) || $value === null) {
            if (in_array($key, $codeKeys, true) || in_array($key, $numericKeys, true) || preg_match('/(^|_)(count|id)$/', $key)) {
                $clean[$key] = $value;
            }
        } elseif (is_array($value) && $depth === 0 && in_array($key, ['windows', 'previous_windows', 'effective_windows', 'previous_effective_windows'], true)) {
            // Bedarfsfenster nur als Code wHHMM-HHMM-min-max
            // (Uebernacht: Ende kleiner als Start), max. 12; eine
            // leere Liste bleibt erhalten (kein Fenster = Alt/Neu).
            // effective_* zeigt den effektiven Template-/Override-
            // Stand alt/neu beim Override-Save/-Reset.
            $codes = array_values(array_filter($value, static fn($v) => is_string($v)
                && preg_match('/^w[0-9]{4}-[0-9]{4}-[0-9]{1,3}-[0-9]{1,3}$/', $v)));
            $clean[$key] = array_slice($codes, 0, 12);
        } elseif (is_array($value) && $depth === 0 && in_array($key, ['roles', 'previous_roles', 'new_roles', 'changed_fields', 'previous_permissions', 'new_permissions'], true)) {
            $roles = array_values(array_filter($value, static fn($v) => is_string($v) && preg_match('/^[a-z][a-z0-9_.]{0,79}$/', $v)));
            if ($roles !== []) { $clean[$key] = array_slice($roles, 0, 60); }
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
    // action und event_type tragen denselben Wert: kanonisches Schema
    // aus 007 (#84) und 008, Alt-Schemata zieht 010 nach.
    $db->prepare(
        'INSERT INTO audit_events (tenant_id, actor_user_id, action, event_type, entity_type, entity_id, metadata)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $tenantId, $actorUserId, $action, $action, $entityType, $entityId,
        $clean === [] ? null : json_encode($clean, JSON_UNESCAPED_SLASHES),
    ]);
    return (int)$db->lastInsertId();
}
