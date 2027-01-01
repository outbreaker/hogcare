<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/permissions-lib.php';

function hogcare_clinical_list_write(PDO $db, int $tenantId, int $membershipId, int $userId, array $data): array {
    $db->beginTransaction();
    try {
        $actor = hogcare_write_actor($db, $tenantId, $membershipId, $userId);
        if ($actor === null || !hogcare_clinical_can_manage($actor['roles'])) {
            throw new RuntimeException('clinical_list_forbidden');
        }
        // Bestand vorher feststellen, damit das Audit Anlegen und
        // Aendern unterscheidet; nur Listen-Code und Status, kein Label.
        $existingId = null;
        if (is_string($data['key'] ?? null) && is_string($data['code'] ?? null)) {
            $lock = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
            $find = $db->prepare('SELECT id FROM clinical_list_items WHERE tenant_id = ? AND list_key = ? AND code = ?' . $lock);
            $find->execute([$tenantId, $data['key'], $data['code']]);
            $found = $find->fetchColumn();
            $existingId = $found === false ? null : (int)$found;
        }
        $result = hogcare_clinical_list_upsert($db, $tenantId, $data);
        hogcare_audit_log($db, $tenantId, $userId,
            $existingId === null ? 'clinical_list.created' : 'clinical_list.updated',
            'clinical_list_item', $result['id'],
            ['kind' => $result['key'], 'status' => $result['isActive'] ? 'active' : 'inactive']);
        $db->commit();
        return $result;
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}

const HOGCARE_CLINICAL_LIST_KEYS = ['intake_reason', 'diagnosis', 'finding', 'treatment'];

// Neutrale Defaults, keine Therapie-/Medikationsempfehlung. Dieselben
// Werte seedet Migration 019 fuer bestehende Vereine; diese Funktion
// sichert sie idempotent fuer spaeter angelegte Vereine.
const HOGCARE_CLINICAL_DEFAULTS = [
    ['intake_reason', 'zufallsfund', 'Zufallsfund', 10],
    ['intake_reason', 'abgabe', 'Abgabe', 20],
    ['intake_reason', 'fund_sichtung', 'Fund-/Sichtung', 30],
    ['diagnosis', 'unklar', 'Unklar', 10],
    ['diagnosis', 'untersuchung_ausstehend', 'Untersuchung ausstehend', 20],
    ['finding', 'unauffaellig', 'Unauffällig', 10],
    ['finding', 'auffaellig', 'Auffällig', 20],
    ['finding', 'untersuchung_ausstehend', 'Untersuchung ausstehend', 30],
    ['treatment', 'erstversorgung', 'Erstversorgung', 10],
    ['treatment', 'folgebehandlung', 'Folgebehandlung', 20],
    ['treatment', 'sonstige', 'Sonstige', 30],
];

function hogcare_clinical_seed_defaults(PDO $db, int $tenantId): void {
    $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'sqlite') {
        $exists = $db->query(
            "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'clinical_list_items'"
        )->fetchColumn();
    } else {
        $stmt = $db->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
        );
        $stmt->execute(['clinical_list_items']);
        $exists = $stmt->fetchColumn();
    }
    if ((int)$exists === 0) return; // Migration 019 noch nicht gelaufen.
    $ignore = $driver === 'sqlite' ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
    $insert = $db->prepare(
        "$ignore INTO clinical_list_items (tenant_id, list_key, code, label, sort_order)
         VALUES (?, ?, ?, ?, ?)"
    );
    foreach (HOGCARE_CLINICAL_DEFAULTS as [$key, $code, $label, $sortOrder]) {
        $insert->execute([$tenantId, $key, $code, $label, $sortOrder]);
    }
}

function hogcare_clinical_membership(PDO $db, int $userId, int $tenantId): ?array {
    $stmt = $db->prepare(
        'SELECT m.id FROM tenant_memberships m
         JOIN users u ON u.id = m.user_id
         WHERE m.user_id = ? AND m.tenant_id = ? AND m.is_active = 1 AND m.offboarded_at IS NULL AND m.offboard_label IS NULL AND u.is_active = 1 LIMIT 1'
    );
    $stmt->execute([$userId, $tenantId]);
    $row = $stmt->fetch();
    if (!$row) return null;
    require_once __DIR__ . '/permissions-lib.php';
    return ['id' => (int)$row['id'], 'userId' => $userId,
        'roles' => hogcare_membership_roles($db, (int)$row['id'])];
}

function hogcare_clinical_can_manage(array $roles): bool {
    return array_intersect($roles, ['admin', 'stationsleitung']) !== [];
}

function hogcare_clinical_list(PDO $db, int $tenantId, ?string $key = null, bool $activeOnly = true): array {
    $sql = 'SELECT id, tenant_id, list_key, code, label, sort_order, is_active
            FROM clinical_list_items WHERE tenant_id = ?';
    $params = [$tenantId];
    if ($key !== null) {
        $sql .= ' AND list_key = ?';
        $params[] = $key;
    }
    if ($activeOnly) $sql .= ' AND is_active = 1';
    $sql .= ' ORDER BY list_key, sort_order, label, id';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = [
            'id' => (int)$row['id'], 'key' => (string)$row['list_key'],
            'code' => (string)$row['code'], 'label' => (string)$row['label'],
            'sortOrder' => (int)$row['sort_order'], 'isActive' => (bool)$row['is_active'],
        ];
    }
    return $items;
}

function hogcare_clinical_list_upsert(PDO $db, int $tenantId, array $data): array {
    $key = $data['key'] ?? null;
    $code = $data['code'] ?? null;
    $label = $data['label'] ?? null;
    $errors = [];
    if (!is_string($key) || !in_array($key, HOGCARE_CLINICAL_LIST_KEYS, true)) $errors['key'] = 'Bitte eine gültige Liste wählen.';
    if (!is_string($code) || !preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $code)) $errors['code'] = 'Der Schlüssel ist ungültig.';
    if (!is_string($label) || mb_strlen(trim($label)) < 1 || mb_strlen(trim($label)) > 255) $errors['label'] = 'Die Bezeichnung muss 1 bis 255 Zeichen lang sein.';
    if ($errors) throw new InvalidArgumentException(json_encode(['fields' => $errors], JSON_UNESCAPED_UNICODE));
    $sortOrder = is_int($data['sortOrder'] ?? null) ? max(0, min(65535, $data['sortOrder'])) : 0;
    $active = ($data['isActive'] ?? true) !== false;
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $stmt = $db->prepare(
            'INSERT INTO clinical_list_items (tenant_id, list_key, code, label, sort_order, is_active)
             VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT(tenant_id, list_key, code) DO UPDATE SET
               label = excluded.label, sort_order = excluded.sort_order, is_active = excluded.is_active'
        );
    } else {
        $stmt = $db->prepare(
            'INSERT INTO clinical_list_items (tenant_id, list_key, code, label, sort_order, is_active)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE label = VALUES(label), sort_order = VALUES(sort_order), is_active = VALUES(is_active)'
        );
    }
    $stmt->execute([$tenantId, $key, $code, trim($label), $sortOrder, $active ? 1 : 0]);
    $find = $db->prepare('SELECT id, list_key, code, label, sort_order, is_active FROM clinical_list_items WHERE tenant_id = ? AND list_key = ? AND code = ?');
    $find->execute([$tenantId, $key, $code]);
    $row = $find->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new RuntimeException('list_save_failed');
    return ['id' => (int)$row['id'], 'key' => (string)$row['list_key'], 'code' => (string)$row['code'],
        'label' => (string)$row['label'], 'sortOrder' => (int)$row['sort_order'], 'isActive' => (bool)$row['is_active']];
}
