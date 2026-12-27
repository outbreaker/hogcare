<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';

/**
 * Audit-Lese-API (Issue #20, nur API, keine UI).
 *
 * Vertrag:
 * - Nur audit.view (Stationsleitung, Admin via *). Keine aktive
 *   Mitgliedschaft im Verein = 404 (Cross-Tenant), Mitgliedschaft
 *   ohne audit.view = 403. Labor hat audit.view nicht (403).
 * - Nur Ereignisse des eigenen Vereins (tenant_id), neueste zuerst,
 *   Keyset-Pagination ueber (created_at, id) statt OFFSET.
 * - Zeitraum [from, to] als Daten (JJJJ-MM-TT), beide inklusiv,
 *   beide optional. audit_events.created_at ist TIMESTAMP; die
 *   MySQL-Session ist UTC (bootstrap.php), Filtergrenzen werden
 *   von Berliner Tagen nach UTC umgerechnet. createdAt ist
 *   UTC-Instant mit Z, UI zeigt Europe/Berlin.
 * - Keine PII/Secrets: Metadaten werden beim Lesen erneut durch
 *   hogcare_audit_sanitize_metadata() (Allowlist) geschickt, damit
 *   auch Alt-/Fremdwerte keine Freitexte, Finder-Daten oder Tokens
 *   ausgeben. Kein Join auf Finder-/Kontakt-Tabellen, keine E-Mail.
 *   Akteur nur als ID und Anzeigename, wenn eine Mitgliedschaft im
 *   Verein besteht (Offboarding-Label statt Name); ohne Mitgliedschaft
 *   nur die ID, kein Klarname. action/entityType/entityId werden
 *   beim Lesen gegen Code-Muster geprueft, sonst leer/null.
 */
final class HogcareAuditException extends RuntimeException {
    public function __construct(string $message, public readonly int $status) { parent::__construct($message); }
}

function hogcare_audit_actor(PDO $db, int $userId, int $tenantId): array {
    $stmt = $db->prepare('SELECT m.id FROM tenant_memberships m
        JOIN users u ON u.id = m.user_id
        WHERE m.tenant_id = ? AND m.user_id = ?
          AND m.is_active = 1 AND m.offboarded_at IS NULL AND m.offboard_label IS NULL
          AND u.is_active = 1');
    $stmt->execute([$tenantId, $userId]);
    $id = $stmt->fetchColumn();
    if ($id === false) { throw new HogcareAuditException('Verein nicht gefunden.', 404); }
    $roles = hogcare_membership_roles($db, (int)$id);
    $can = false;
    foreach ($roles as $role) { $can = $can || hogcare_role_can($role, 'audit.view'); }
    if (!$can) { throw new HogcareAuditException('Dafür fehlt die Berechtigung.', 403); }
    return ['userId' => $userId, 'tenantId' => $tenantId, 'membershipId' => (int)$id, 'roles' => $roles];
}

/** Filter validieren; alle Angaben optional, ungueltig = 422 deutsch. */
function hogcare_audit_filters(array $query): array {
    $filters = ['from' => null, 'to' => null, 'action' => null,
        'entityType' => null, 'entityId' => null, 'actorUserId' => null,
        'limit' => 50, 'cursor' => null];
    foreach (['from', 'to'] as $key) {
        if (!isset($query[$key])) { continue; }
        $value = $query[$key];
        $parsed = is_string($value)
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('Europe/Berlin'))
            : false;
        if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
            throw new HogcareAuditException('Zeitraum ist ungültig (Datum als JJJJ-MM-TT).', 422);
        }
        $filters[$key] = $value;
    }
    if ($filters['from'] !== null && $filters['to'] !== null && $filters['from'] > $filters['to']) {
        throw new HogcareAuditException('Zeitraum ist ungültig (Beginn nach Ende).', 422);
    }
    foreach (['action', 'entityType'] as $key) {
        if (!isset($query[$key])) { continue; }
        $value = $query[$key];
        if (!is_string($value) || !preg_match('/^[a-z][a-z0-9_.-]{2,79}$/', $value)) {
            throw new HogcareAuditException('Filter ist ungültig.', 422);
        }
        $filters[$key] = $value;
    }
    if (isset($query['entityId'])) {
        $value = $query['entityId'];
        if (!is_string($value) || !preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $value)) {
            throw new HogcareAuditException('Filter ist ungültig.', 422);
        }
        $filters['entityId'] = $value;
    }
    if (isset($query['actorUserId'])) {
        $value = filter_var($query['actorUserId'], FILTER_VALIDATE_INT);
        if ($value === false || $value < 1) {
            throw new HogcareAuditException('Akteur ist ungültig.', 422);
        }
        $filters['actorUserId'] = $value;
    }
    if (isset($query['limit'])) {
        $value = filter_var($query['limit'], FILTER_VALIDATE_INT);
        if ($value === false || $value < 1 || $value > 200) {
            throw new HogcareAuditException('Limit ist ungültig (1 bis 200).', 422);
        }
        $filters['limit'] = $value;
    }
    if (isset($query['cursor'])) {
        $filters['cursor'] = hogcare_audit_cursor_decode(
            is_string($query['cursor']) ? $query['cursor'] : '');
    }
    return $filters;
}

function hogcare_audit_cursor_decode(string $cursor): array {
    $json = base64_decode(strtr($cursor, '-_', '+/'), true);
    $data = $json === false ? null : json_decode($json, true);
    if (!is_array($data)
        || !is_string($data['c'] ?? null)
        || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(\.\d{1,6})?$/', $data['c'])
        || !is_int($data['i'] ?? null) || $data['i'] < 1) {
        throw new HogcareAuditException('Die Anfrage ist ungültig. Bitte laden Sie die Seite neu.', 422);
    }
    return ['c' => $data['c'], 'i' => $data['i']];
}

function hogcare_audit_cursor_encode(array $row): string {
    $json = json_encode(['c' => (string)$row['created_at'], 'i' => (int)$row['id']]);
    return rtrim(strtr(base64_encode((string)$json), '+/', '-_'), '=');
}

function hogcare_audit_dto(array $row): array {
    $metadata = null;
    if (is_string($row['metadata'] ?? null) && $row['metadata'] !== '') {
        $decoded = json_decode($row['metadata'], true);
        if (is_array($decoded)) {
            // Defensiv erneut allowlisten: Altwerte duerfen keine
            // Freitexte/PII/Secrets in die Ausgabe bringen.
            $clean = hogcare_audit_sanitize_metadata($decoded);
            $metadata = $clean === [] ? null : $clean;
        }
    }
    // Defensiv: Alt-/Fremdwerte in Code-Feldern nur ausgeben, wenn sie
    // dem Code-Muster entsprechen (kein Freitext/PII in der Ausgabe).
    $action = (string)($row['action'] ?? $row['event_type'] ?? '');
    $entityType = (string)($row['entity_type'] ?? '');
    $entityId = $row['entity_id'] === null ? null : (string)$row['entity_id'];
    return [
        'id' => (int)$row['id'],
        'action' => preg_match('/^[a-z][a-z0-9_.-]{2,79}$/', $action) ? $action : '',
        'entityType' => preg_match('/^[a-z][a-z0-9_.-]{2,79}$/', $entityType) ? $entityType : '',
        'entityId' => $entityId !== null && preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $entityId)
            ? $entityId : null,
        'actorUserId' => $row['actor_user_id'] === null ? null : (int)$row['actor_user_id'],
        'actorName' => $row['actor_name'] === null ? null : (string)$row['actor_name'],
        'metadata' => $metadata,
        'createdAt' => (string)$row['created_at'],
    ];
}

/** @return array{events:array,hasMore:bool,limit:int,nextCursor:?string} */
function hogcare_audit_list(PDO $db, array $actor, array $filters): array {
    $where = ['a.tenant_id = ?'];
    $params = [(int)$actor['tenantId']];
    if ($filters['from'] !== null) {
        $where[] = 'a.created_at >= ?';
        $params[] = (new DateTimeImmutable($filters['from'].' 00:00:00', new DateTimeZone('Europe/Berlin')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
    if ($filters['to'] !== null) {
        $until = (new DateTimeImmutable($filters['to'].' 00:00:00', new DateTimeZone('Europe/Berlin')))
            ->modify('+1 day')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $where[] = 'a.created_at < ?';
        $params[] = $until;
    }
    if ($filters['action'] !== null) {
        $where[] = '(a.action = ? OR a.event_type = ?)';
        $params[] = $filters['action'];
        $params[] = $filters['action'];
    }
    if ($filters['entityType'] !== null) {
        $where[] = 'a.entity_type = ?';
        $params[] = $filters['entityType'];
    }
    if ($filters['entityId'] !== null) {
        $where[] = 'a.entity_id = ?';
        $params[] = $filters['entityId'];
    }
    if ($filters['actorUserId'] !== null) {
        $where[] = 'a.actor_user_id = ?';
        $params[] = $filters['actorUserId'];
    }
    if ($filters['cursor'] !== null) {
        $where[] = '(a.created_at < ? OR (a.created_at = ? AND a.id < ?))';
        $params[] = $filters['cursor']['c'];
        $params[] = $filters['cursor']['c'];
        $params[] = $filters['cursor']['i'];
    }
    $limit = (int)$filters['limit'];
    $stmt = $db->prepare(
        'SELECT a.id, a.action, a.event_type, a.entity_type, a.entity_id,
                a.actor_user_id, a.metadata, a.created_at,
                CASE WHEN m.id IS NULL THEN NULL
                     ELSE COALESCE(m.offboard_label, u.display_name) END AS actor_name
         FROM audit_events a
         LEFT JOIN users u ON u.id = a.actor_user_id
         LEFT JOIN tenant_memberships m
           ON m.tenant_id = a.tenant_id AND m.user_id = a.actor_user_id
         WHERE ' . implode(' AND ', $where) . '
         ORDER BY a.created_at DESC, a.id DESC
         LIMIT ' . ($limit + 1)
    );
    foreach ($params as $index => $value) {
        $stmt->bindValue($index + 1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $hasMore = count($rows) > $limit;
    $pageRows = array_slice($rows, 0, $limit);
    return [
        'events' => array_map('hogcare_audit_dto', $pageRows),
        'hasMore' => $hasMore,
        'limit' => $limit,
        'nextCursor' => $hasMore && $pageRows !== []
            ? hogcare_audit_cursor_encode($pageRows[array_key_last($pageRows)]) : null,
    ];
}
