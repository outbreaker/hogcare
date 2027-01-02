<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/permissions-lib.php';

/** Endpoint boundary: station helpers below are transaction-aware primitives. */
function hogcare_station_write(PDO $db, int $tenantId, int $membershipId, int $userId, callable $write, string $requiredPermission = 'stations.admin'): array {
    $db->beginTransaction();
    try {
        $actor = hogcare_write_actor($db, $tenantId, $membershipId, $userId);
        // Fail-closed statt TypeError ohne permissions (Copilot #271).
        $permissions = $actor['permissions'] ?? [];
        $allowed = $actor !== null && (in_array('*', $permissions, true)
            || in_array('stations.admin', $permissions, true)
            || ($requiredPermission === 'stations.manage'
                && in_array('stations.manage', $permissions, true)));
        if (!$allowed) {
            throw new HogcareStationException(
                $requiredPermission === 'stations.manage'
                    ? 'Dafür fehlt die Berechtigung „Stationsbetrieb verwalten“.'
                    : 'Dafür fehlt die Berechtigung „Stationen anlegen und ändern“.',
                403, 'stations_admin_required');
        }
        $result = $write();
        $db->commit();
        return $result;
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}

/**
 * Stationen verwalten (Issue #15): listen, anlegen, bearbeiten,
 * deaktivieren/aktivieren. Kein hartes Loeschen, damit Fallnummern
 * und Historie spaeter stabil bleiben.
 *
 * Rechte prueft der Endpunkt (stations.admin bzw. stations.manage
 * nur fuer Umbenennen, Matrix #259);
 * diese Lib erzwingt zusaetzlich die Vereinsgrenze: Eine Station
 * eines anderen Vereins ist hier schlicht "nicht gefunden" (404),
 * nie ein Hinweis auf ihre Existenz.
 */
final class HogcareStationException extends RuntimeException {
    public function __construct(
        string $message,
        public readonly int $status,
        public readonly string $errorCode = '',
    ) {
        parent::__construct($message);
    }
}

function hogcare_station_payload(array $row): array {
    return [
        'id' => (int)$row['id'],
        'slug' => (string)$row['slug'],
        'name' => (string)$row['name'],
        'code' => (string)$row['code'],
        'isActive' => (int)($row['is_active'] ?? 1) === 1,
    ];
}

/** Name normalisieren und validieren; Rueckgabe ist der Speicherwert. */
function hogcare_station_valid_name(string $name): string {
    $name = trim((string)preg_replace('/\s+/u', ' ', $name));
    $length = mb_strlen($name);
    if ($length < 2 || $length > 160) {
        throw new HogcareStationException('Der Stationsname muss 2 bis 160 Zeichen lang sein.', 422, 'name_invalid');
    }
    return $name;
}

/**
 * Kuerzel fuer Fallnummern (Jahr-Kuerzel-Nummer): 2-10 Zeichen,
 * beginnt mit einem Buchstaben, danach Buchstaben/Ziffern, ohne
 * Bindestrich oder Umlaute, damit die Fallnummer eindeutig bleibt.
 * Eingaben werden in Grossbuchstaben normalisiert.
 */
function hogcare_station_valid_code(string $code): string {
    $code = strtoupper(trim($code));
    if (!preg_match('/^[A-Z][A-Z0-9]{1,9}$/', $code)) {
        throw new HogcareStationException(
            'Das Stationskürzel muss 2 bis 10 Zeichen lang sein, mit einem Buchstaben beginnen und nur aus Buchstaben und Ziffern bestehen (z. B. DEMO).',
            422,
            'code_invalid'
        );
    }
    return $code;
}

function hogcare_station_slug(string $name): string {
    $slug = mb_strtolower($name);
    $slug = strtr($slug, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
    $slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', $slug), '-');
    if ($slug === '') {
        $slug = 'station';
    }
    return mb_substr($slug, 0, 70);
}

function hogcare_stations_list(PDO $db, int $tenantId): array {
    $stmt = $db->prepare(
        'SELECT id, slug, name, code, is_active FROM stations
         WHERE tenant_id = ? ORDER BY is_active DESC, name'
    );
    $stmt->execute([$tenantId]);
    return array_map('hogcare_station_payload', $stmt->fetchAll(PDO::FETCH_ASSOC));
}

function hogcare_station_find(PDO $db, int $tenantId, int $stationId, bool $forUpdate = false): array {
    $lock = $forUpdate && $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $stmt = $db->prepare(
        'SELECT id, slug, name, code, is_active FROM stations WHERE id = ? AND tenant_id = ?' . $lock
    );
    $stmt->execute([$stationId, $tenantId]);
    $row = $stmt->fetch();
    if (!$row) {
        // Auch fuer fremde Vereine: 404 statt 403, keine Existenzinfo.
        throw new HogcareStationException('Station nicht gefunden.', 404, 'station_not_found');
    }
    return $row;
}

/**
 * Freundliche Vorabpruefung fuer die 409-Meldung. Die atomare
 * Garantie liefert der Unique-Key auf der generierten Spalte
 * code_upper (Migration 013): Parallele Anlagen mit Schreibweisen-
 * Varianten (DEMO/demo) scheitern dort mit 23000 und werden in
 * Create/Update ebenfalls auf 409 abgebildet.
 */
function hogcare_station_code_taken(PDO $db, int $tenantId, string $code, ?int $exceptStationId): bool {
    $sql = 'SELECT COUNT(*) FROM stations WHERE tenant_id = ? AND UPPER(code) = ?';
    $params = [$tenantId, strtoupper($code)];
    if ($exceptStationId !== null) {
        $sql .= ' AND id <> ?';
        $params[] = $exceptStationId;
    }
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return (int)$stmt->fetchColumn() > 0;
}

function hogcare_station_create(PDO $db, int $tenantId, string $name, string $code, ?int $actorUserId = null): array {
    // Eigene Transaktion, wenn der Aufrufer keine offen hat: Station und
    // Audit-Eintrag sind atomar, auch fuer direkte Aufrufer ohne Wrapper.
    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) { $db->beginTransaction(); }
    try {
        $station = hogcare_station_create_inner($db, $tenantId, $name, $code, $actorUserId);
        if ($ownTransaction) { $db->commit(); }
        return $station;
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}

function hogcare_station_create_inner(PDO $db, int $tenantId, string $name, string $code, ?int $actorUserId = null): array {
    $name = hogcare_station_valid_name($name);
    $code = hogcare_station_valid_code($code);
    if (hogcare_station_code_taken($db, $tenantId, $code, null)) {
        throw new HogcareStationException('Dieses Stationskürzel ist in diesem Verein bereits vergeben.', 409, 'code_taken');
    }
    // Slug ist interne Kennung und bleibt nach dem Anlegen stabil;
    // Kollisionen loest ein numerisches Suffix, kein Fehler fuer Admins.
    // Rennen paralleler Anlagen: Unique-Verletzung erneut versuchen,
    // ausser das Kuerzel wurde inzwischen wirklich vergeben.
    $baseSlug = hogcare_station_slug($name);
    for ($attempt = 0; ; $attempt++) {
        $slug = $baseSlug;
        for ($suffix = 2; ; $suffix++) {
            $stmt = $db->prepare('SELECT COUNT(*) FROM stations WHERE tenant_id = ? AND slug = ?');
            $stmt->execute([$tenantId, $slug]);
            if ((int)$stmt->fetchColumn() === 0) {
                break;
            }
            $slug = $baseSlug . '-' . $suffix;
        }
        try {
            $db->prepare('INSERT INTO stations (tenant_id, slug, name, code, is_active) VALUES (?, ?, ?, ?, 1)')
                ->execute([$tenantId, $slug, $name, $code]);
            break;
        } catch (PDOException $e) {
            if ((string)$e->getCode() !== '23000') {
                throw $e;
            }
            if (hogcare_station_code_taken($db, $tenantId, $code, null)) {
                throw new HogcareStationException('Dieses Stationskürzel ist in diesem Verein bereits vergeben.', 409, 'code_taken');
            }
            if ($attempt >= 4) {
                throw new HogcareStationException('Die Station konnte gerade nicht angelegt werden. Bitte erneut versuchen.', 409, 'station_conflict');
            }
        }
    }
    $stationId = (int)$db->lastInsertId();
    // Audit in derselben Transaktion wie die Mutation (eigene
    // Transaktion oder die des Wrappers); nur IDs, kein Stationsname.
    hogcare_audit_log($db, $tenantId, $actorUserId, 'station.created', 'station', $stationId,
        ['station_id' => $stationId]);
    return hogcare_station_payload(hogcare_station_find($db, $tenantId, $stationId));
}

function hogcare_station_update(
    PDO $db,
    int $tenantId,
    int $stationId,
    string $name,
    string $code,
    bool $confirmCodeChange,
    ?int $actorUserId = null,
): array {
    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) { $db->beginTransaction(); }
    try {
    // Erst die Station im Verein laden (404), dann Felder validieren:
    // fehlende/fremde Stationen antworten unabhaengig von der
    // Gueltigkeit der gesendeten Felder mit 404, nicht mit 422.
    $existing = hogcare_station_find($db, $tenantId, $stationId, true);
    $name = hogcare_station_valid_name($name);
    $currentCode = (string)$existing['code'];
    if (strtoupper(trim($code)) === strtoupper($currentCode)) {
        // Unveraendertes Kuerzel exakt behalten: Alt-Kuerzel aus der
        // Migration (z. B. mit Bindestrich) bleiben gueltig und werden
        // nicht still in eine neue Schreibweise ueberfuehrt.
        $code = $currentCode;
    } else {
        $code = hogcare_station_valid_code($code);
        if (!$confirmCodeChange) {
            throw new HogcareStationException(
                'Das Stationskürzel steckt in Fallnummern. Bitte bestätigen Sie die Änderung ausdrücklich.',
                422,
                'code_change_confirmation_required'
            );
        }
        if (hogcare_station_code_taken($db, $tenantId, $code, $stationId)) {
            throw new HogcareStationException('Dieses Stationskürzel ist in diesem Verein bereits vergeben.', 409, 'code_taken');
        }
    }
    try {
        $db->prepare('UPDATE stations SET name = ?, code = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND tenant_id = ?')
            ->execute([$name, $code, $stationId, $tenantId]);
    } catch (PDOException $e) {
        if ((string)$e->getCode() === '23000') {
            throw new HogcareStationException('Dieses Stationskürzel ist in diesem Verein bereits vergeben.', 409, 'code_taken');
        }
        throw $e;
    }
    hogcare_audit_log($db, $tenantId, $actorUserId, 'station.updated', 'station', $stationId,
        ['station_id' => $stationId, 'status' => $code !== $currentCode ? 'code_changed' : 'updated']);
    $station = hogcare_station_payload(hogcare_station_find($db, $tenantId, $stationId));
    if ($ownTransaction) { $db->commit(); }
    return $station;
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}

function hogcare_station_set_active(PDO $db, int $tenantId, int $stationId, bool $isActive, ?int $actorUserId = null): array {
    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) { $db->beginTransaction(); }
    try {
        // Alle Stationen des Vereins sperren (MySQL), damit zwei
        // parallele Deaktivierungen nicht beide die letzte aktive
        // Station abschalten koennen.
        $lock = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $stmt = $db->prepare('SELECT id, is_active FROM stations WHERE tenant_id = ?' . $lock);
        $stmt->execute([$tenantId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $target = null;
        $activeCount = 0;
        foreach ($rows as $row) {
            if ((int)$row['is_active'] === 1) { $activeCount++; }
            if ((int)$row['id'] === $stationId) { $target = $row; }
        }
        if ($target === null) {
            throw new HogcareStationException('Station nicht gefunden.', 404, 'station_not_found');
        }
        if (!$isActive && (int)$target['is_active'] === 1 && $activeCount <= 1) {
            throw new HogcareStationException(
                'Die letzte aktive Station kann nicht deaktiviert werden. Legen Sie zuerst eine weitere Station an oder aktivieren Sie eine andere.',
                409,
                'last_active_station'
            );
        }
        $db->prepare('UPDATE stations SET is_active = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND tenant_id = ?')
            ->execute([$isActive ? 1 : 0, $stationId, $tenantId]);
        hogcare_audit_log($db, $tenantId, $actorUserId,
            $isActive ? 'station.activated' : 'station.deactivated', 'station', $stationId,
            ['station_id' => $stationId, 'status' => $isActive ? 'active' : 'inactive']);
        $station = hogcare_station_payload(hogcare_station_find($db, $tenantId, $stationId));
        if ($ownTransaction) { $db->commit(); }
        return $station;
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}
