<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';

final class HogcareStatisticsSettingsException extends RuntimeException {
    public function __construct(string $message, public readonly int $status) { parent::__construct($message); }
}

/** Nur Admin (statistics.configure) darf die Statistik-Sichtbarkeit
 * sehen/aendern (#160), damit sich Stationsleitung nicht selbst
 * Rechte erweitert: fremder Verein 404, Mitglied ohne Admin-Rolle
 * (Stationsleitung, Labor, Paeppler, ...) 403. */
function hogcare_statistics_settings_actor(PDO $db, int $userId, int $tenantId): array {
    $stmt = $db->prepare('SELECT m.id FROM tenant_memberships m
        JOIN users u ON u.id = m.user_id
        WHERE m.tenant_id = ? AND m.user_id = ?
          AND m.is_active = 1 AND m.offboarded_at IS NULL AND m.offboard_label IS NULL
          AND u.is_active = 1');
    $stmt->execute([$tenantId, $userId]);
    $id = $stmt->fetchColumn();
    if ($id === false) { throw new HogcareStatisticsSettingsException('Verein nicht gefunden.', 404); }
    $roles = hogcare_membership_roles($db, (int)$id);
    $can = false;
    foreach ($roles as $role) { $can = $can || hogcare_role_can($role, 'statistics.configure'); }
    if (!$can) { throw new HogcareStatisticsSettingsException('Dafür fehlt die Berechtigung.', 403); }
    return ['userId' => $userId, 'tenantId' => $tenantId, 'membershipId' => (int)$id, 'roles' => $roles];
}

function hogcare_statistics_settings_payload(PDO $db, int $tenantId, bool $changed = false): array {
    $state = hogcare_statistics_settings_state($db, $tenantId);
    $available = [];
    foreach (HOGCARE_ROLES as $key => $label) {
        $available[] = ['key' => $key, 'label' => $label];
    }
    return [
        'roles' => $state['roles'],
        'defaultRoles' => HOGCARE_STATISTICS_DEFAULT_ROLES,
        'isDefault' => $state['isDefault'],
        'availableRoles' => $available,
        'changed' => $changed,
    ];
}

function hogcare_statistics_settings_get(PDO $db, array $actor): array {
    return hogcare_statistics_settings_payload($db, (int)$actor['tenantId']);
}

/** Rollenliste validieren: nur bekannte Rollen-Codes, sonst 422 ohne
 * Teiländerung. Admin wird immer ergaenzt (kein Aussperren), die
 * Reihenfolge folgt HOGCARE_ROLES, Duplikate fallen weg. */
function hogcare_statistics_settings_validate(mixed $value): array {
    if (!is_array($value) || !array_is_list($value)) {
        throw new HogcareStatisticsSettingsException('Die Rollenliste ist ungültig.', 422);
    }
    foreach ($value as $role) {
        if (!is_string($role) || !isset(HOGCARE_ROLES[$role])) {
            throw new HogcareStatisticsSettingsException('Unbekannte Rolle in der Liste.', 422);
        }
    }
    $roles = [];
    foreach (array_keys(HOGCARE_ROLES) as $role) {
        if ($role === 'admin' || in_array($role, $value, true)) { $roles[] = $role; }
    }
    return $roles;
}

/** Speichern oder auf Default zuruecksetzen (Zeile loeschen).
 * Rechte unter Sperren frisch pruefen; Audit nur bei echter
 * Aenderung, mit alter/neuer Rollenliste (Codes, keine PII). */
function hogcare_statistics_settings_update(PDO $db, array $actor, array $data): array {
    $reset = ($data['reset'] ?? null) === true;
    $roles = $reset ? HOGCARE_STATISTICS_DEFAULT_ROLES
        : hogcare_statistics_settings_validate($data['roles'] ?? null);
    $tenantId = (int)$actor['tenantId'];
    $db->beginTransaction();
    try {
        $fresh = hogcare_write_actor($db, $tenantId, (int)$actor['membershipId'], (int)$actor['userId']);
        $can = false;
        foreach (($fresh['roles'] ?? []) as $role) {
            $can = $can || hogcare_role_can($role, 'statistics.configure');
        }
        if ($fresh === null || !$can) {
            throw new HogcareStatisticsSettingsException('Dafür fehlt die Berechtigung.', 403);
        }
        $previous = hogcare_statistics_settings_state($db, $tenantId);
        $changed = $reset ? $previous['stored']
            : (!$previous['stored'] || !$previous['valid'] || $previous['roles'] !== $roles);
        if (!$changed) {
            $db->commit();
            return hogcare_statistics_settings_payload($db, $tenantId, false);
        }
        if ($reset) {
            $db->prepare('DELETE FROM tenant_statistics_settings WHERE tenant_id = ?')
                ->execute([$tenantId]);
        } else {
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            $sql = $driver === 'mysql'
                ? 'INSERT INTO tenant_statistics_settings (tenant_id, roles_json, updated_by_membership_id)
                   VALUES (?, ?, ?)
                   ON DUPLICATE KEY UPDATE roles_json = VALUES(roles_json),
                     updated_by_membership_id = VALUES(updated_by_membership_id)'
                : 'INSERT INTO tenant_statistics_settings (tenant_id, roles_json, updated_by_membership_id)
                   VALUES (?, ?, ?)
                   ON CONFLICT(tenant_id) DO UPDATE SET roles_json = excluded.roles_json,
                     updated_by_membership_id = excluded.updated_by_membership_id';
            $db->prepare($sql)->execute([$tenantId, json_encode($roles), (int)$actor['membershipId']]);
        }
        hogcare_audit_log($db, $tenantId, (int)$actor['userId'], 'statistics.settings_updated',
            'tenant', $tenantId, ['previous_roles' => $previous['roles'], 'roles' => $roles]);
        $payload = hogcare_statistics_settings_payload($db, $tenantId, true);
        $db->commit();
        return $payload;
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}
