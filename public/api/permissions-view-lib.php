<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';

// Actor-Grenze der Matrix-Ansicht (#165) bewusst in eigener Lib:
// Das Permission-Literal hier wuerde in der geteilten
// permissions-lib.php die Abhaengigkeits-Huelle aller Endpoints
// veraendern (Inventar in tests/permission-matrix.php).

final class HogcarePermissionsException extends RuntimeException {
    public function __construct(string $message, public readonly int $status) { parent::__construct($message); }
}

/** Matrix-Ansicht (#165): nur aktive Mitgliedschaft mit stations.view
 * (Admin, Stationsleitung, Stationspersonal). Fremder Verein 404,
 * eigene Mitgliedschaft ohne Recht 403, Labor/Päppler nie. */
function hogcare_permissions_actor(PDO $db, int $userId, int $tenantId): array {
    $stmt = $db->prepare('SELECT m.id FROM tenant_memberships m
        JOIN users u ON u.id = m.user_id
        WHERE m.tenant_id = ? AND m.user_id = ?
          AND m.is_active = 1 AND m.offboarded_at IS NULL AND m.offboard_label IS NULL
          AND u.is_active = 1');
    $stmt->execute([$tenantId, $userId]);
    $id = $stmt->fetchColumn();
    if ($id === false) { throw new HogcarePermissionsException('Verein nicht gefunden.', 404); }
    $roles = hogcare_membership_roles($db, (int)$id);
    // Schreibberechtigte (Admin/Stationsleitung) duerfen immer
    // lesen, auch wenn stations.view per Matrix entzogen wurde.
    $can = in_array('admin', $roles, true)
        || in_array('stationsleitung', $roles, true);
    foreach ($roles as $role) { $can = $can || hogcare_role_can($role, 'stations.view'); }
    if (!$can) { throw new HogcarePermissionsException('Dafür fehlt die Berechtigung.', 403); }
    return ['userId' => $userId, 'tenantId' => $tenantId, 'membershipId' => (int)$id, 'roles' => $roles];
}


/** Schreib-Akteur der Matrix (#259): nur Admin/Stationsleitung,
 * fremder Verein 404, sonst 403. Rollen frisch aus der DB. */
function hogcare_permissions_write_actor(PDO $db, int $userId, int $tenantId): array {
    $stmt = $db->prepare('SELECT m.id FROM tenant_memberships m
        JOIN users u ON u.id = m.user_id
        WHERE m.tenant_id = ? AND m.user_id = ?
          AND m.is_active = 1 AND m.offboarded_at IS NULL AND m.offboard_label IS NULL
          AND u.is_active = 1');
    $stmt->execute([$tenantId, $userId]);
    $id = $stmt->fetchColumn();
    if ($id === false) { throw new HogcarePermissionsException('Verein nicht gefunden.', 404); }
    $roles = hogcare_membership_roles($db, (int)$id);
    if (!in_array('admin', $roles, true) && !in_array('stationsleitung', $roles, true)) {
        throw new HogcarePermissionsException('Dafür fehlt die Berechtigung.', 403);
    }
    return ['userId' => $userId, 'tenantId' => $tenantId, 'membershipId' => (int)$id, 'roles' => $roles];
}

function hogcare_matrix_lock(PDO $db): string {
    return $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
}

/** Version unter Vereins-Sperre pruefen und erhoehen. Muss in
 * einer Transaktion laufen; veralteter Stand = 409 ohne Aenderung. */
/** Version nur pruefen (unter Vereins-Sperre, in Transaktion). */
function hogcare_matrix_check_version(PDO $db, int $tenantId, mixed $expected): void {
    if (!is_int($expected) || $expected < 1) {
        throw new HogcarePermissionsException(
            'Die Berechtigungen wurden inzwischen geändert. Bitte neu laden und erneut prüfen.', 409);
    }
    $stmt = $db->prepare('SELECT version FROM tenant_permission_matrix_state WHERE tenant_id = ?'
        . hogcare_matrix_lock($db));
    $stmt->execute([$tenantId]);
    $current = $stmt->fetchColumn();
    if ($expected !== ($current === false ? 1 : max(1, (int)$current))) {
        throw new HogcarePermissionsException(
            'Die Berechtigungen wurden inzwischen geändert. Bitte neu laden und erneut prüfen.', 409);
    }
}

function hogcare_matrix_bump_version(PDO $db, int $tenantId, int $userId, mixed $expected): int {
    if (!is_int($expected) || $expected < 1) {
        throw new HogcarePermissionsException(
            'Die Berechtigungen wurden inzwischen geändert. Bitte neu laden und erneut prüfen.', 409);
    }
    $stmt = $db->prepare('SELECT version FROM tenant_permission_matrix_state WHERE tenant_id = ?'
        . hogcare_matrix_lock($db));
    $stmt->execute([$tenantId]);
    $current = $stmt->fetchColumn();
    $currentVersion = $current === false ? 1 : max(1, (int)$current);
    if ($expected !== $currentVersion) {
        throw new HogcarePermissionsException(
            'Die Berechtigungen wurden inzwischen geändert. Bitte neu laden und erneut prüfen.', 409);
    }
    $next = $currentVersion + 1;
    if ($current === false) {
        $db->prepare('INSERT INTO tenant_permission_matrix_state (tenant_id, version, updated_by_user_id) VALUES (?, ?, ?)')
            ->execute([$tenantId, $next, $userId]);
    } else {
        $db->prepare('UPDATE tenant_permission_matrix_state SET version = ?, updated_by_user_id = ? WHERE tenant_id = ?')
            ->execute([$next, $userId, $tenantId]);
    }
    return $next;
}

/** Matrix speichern (#259): grants = Rolle -> Liste erlaubter
 * Berechtigungen fuer jede editierbare Rolle. Schutzregeln
 * serverseitig: Admin-Spalte unveraenderlich, Stationsleitung
 * keine Admin-/Leitungs-Spalte und keine Hochrisiko-Vergabe,
 * Labor nie Finder-PII, Kernrecht bleibt. Statistik sehen ist
 * setzbar und schreibt dieselbe Rollenliste wie die
 * frueheren Statistik-Sichtbarkeit (#160), keine zweite Quelle. */
function hogcare_permissions_update_matrix(PDO $db, int $userId, int $tenantId, mixed $grantsInput, mixed $expectedVersion): array {
    if (!is_array($grantsInput)) {
        throw new HogcarePermissionsException('Berechtigungen fehlen.', 422);
    }
    $db->beginTransaction();
    try {
        $tenant = $db->prepare('SELECT id FROM tenants WHERE id = ?' . hogcare_matrix_lock($db));
        $tenant->execute([$tenantId]);
        if (!$tenant->fetchColumn()) { throw new HogcarePermissionsException('Verein nicht gefunden.', 404); }
        $actor = hogcare_permissions_write_actor($db, $userId, $tenantId);
        $actorIsAdmin = in_array('admin', $actor['roles'], true);
        hogcare_permission_context_load($db, $tenantId, true);
        // Version zuerst: veralteter Client bekommt 409 (neu laden),
        // nicht 422 wegen inzwischen angelegter Rollen.
        hogcare_matrix_check_version($db, $tenantId, $expectedVersion);
        $labels = hogcare_tenant_role_labels($db, $tenantId);
        // Validieren, bevor irgendetwas geschrieben wird.
        $desired = [];
        foreach ($grantsInput as $role => $permissions) {
            if (!is_string($role) || !isset($labels[$role]) || !is_array($permissions)) {
                throw new HogcarePermissionsException('Unbekannte Rolle.', 422);
            }
            $list = [];
            foreach ($permissions as $permission) {
                if (!is_string($permission) || !isset(HOGCARE_PERMISSION_CATALOG[$permission])) {
                    throw new HogcarePermissionsException('Unbekannte Berechtigung.', 422);
                }
                if (!in_array($permission, $list, true)) { $list[] = $permission; }
            }
            $desired[$role] = $list;
        }
        foreach (array_keys($labels) as $role) {
            if ($role === 'admin') { continue; }
            if (!$actorIsAdmin && $role === 'stationsleitung') { continue; }
            if (!array_key_exists($role, $desired)) {
                throw new HogcarePermissionsException('Die Berechtigungen sind unvollständig. Bitte neu laden.', 422);
            }
        }
        if (array_key_exists('admin', $desired)) {
            throw new HogcarePermissionsException('Die Admin-Rolle behält immer vollen Zugriff und ist nicht änderbar.', 403);
        }
        if (!$actorIsAdmin && array_key_exists('stationsleitung', $desired)) {
            throw new HogcarePermissionsException('Die Stationsleitung darf die eigene Spalte nicht ändern.', 403);
        }
        $changes = [];
        foreach ($desired as $role => $list) {
            foreach (HOGCARE_MATRIX_CORE_PERMISSIONS as $core) {
                if (!in_array($core, $list, true)) { $list[] = $core; }
            }
            if ($role === 'labor') {
                foreach (HOGCARE_MATRIX_LABOR_FORBIDDEN as $forbidden) {
                    if (in_array($forbidden, $list, true)) {
                        throw new HogcarePermissionsException(
                            $forbidden === 'privacy.retention'
                                ? 'Labor erhält niemals Datenschutz- und Löschrechte.'
                                : 'Labor erhält niemals Finder- oder Kontaktdaten.',
                            403);
                    }
                }
            }
            if (!$actorIsAdmin) {
                foreach (HOGCARE_MATRIX_HIGH_RISK_PERMISSIONS as $risky) {
                    $wasGranted = in_array($risky, hogcare_matrix_role_grants($role), true);
                    if (!$wasGranted && in_array($risky, $list, true)) {
                        throw new HogcarePermissionsException(
                            'Diese Berechtigung darf nur ein Admin vergeben.', 403);
                    }
                }
            }
            $before = hogcare_matrix_role_grants($role);
            $after = $list;
            sort($before); sort($after);
            if ($before !== $after) {
                $changes[$role] = ['before' => $before, 'after' => $after];
            }
            $desired[$role] = $after;
        }
        // Ohne Aenderung kein Versionssprung und kein Audit.
        if ($changes !== []) {
            hogcare_matrix_bump_version($db, $tenantId, $userId, $expectedVersion);
            $delete = $db->prepare('DELETE FROM tenant_role_permission_overrides WHERE tenant_id = ? AND role_key = ?');
            $insert = $db->prepare('INSERT INTO tenant_role_permission_overrides
                (tenant_id, role_key, permission_key, is_granted, updated_by_user_id) VALUES (?, ?, ?, ?, ?)');
            $statisticsChanged = false;
            foreach ($changes as $change) {
                if (in_array(HOGCARE_STATISTICS_VIEW_PERMISSION, $change['before'], true)
                    !== in_array(HOGCARE_STATISTICS_VIEW_PERMISSION, $change['after'], true)) {
                    $statisticsChanged = true;
                }
            }
            if ($statisticsChanged) {
                $previousStatisticsRoles = hogcare_statistics_allowed_roles($db, $tenantId);
                $statisticsRoles = ['admin'];
                foreach (array_keys($labels) as $role) {
                    if ($role === 'admin') { continue; }
                    $granted = array_key_exists($role, $desired)
                        ? in_array(HOGCARE_STATISTICS_VIEW_PERMISSION, $desired[$role], true)
                        : in_array($role, $previousStatisticsRoles, true);
                    if ($granted) { $statisticsRoles[] = $role; }
                }
                hogcare_statistics_roles_store($db, $tenantId, $statisticsRoles, $actor['membershipId']);
                hogcare_audit_log($db, $tenantId, $userId, 'statistics.settings_updated',
                    'tenant', $tenantId, [
                        'previous_roles' => $previousStatisticsRoles,
                        'roles' => $statisticsRoles,
                    ]);
            }
            foreach (array_keys($changes) as $role) {
                $delete->execute([$tenantId, $role]);
                $isCustom = !isset(HOGCARE_ROLES[$role]);
                foreach (array_keys(HOGCARE_PERMISSION_CATALOG) as $permission) {
                    if ($permission === HOGCARE_STATISTICS_VIEW_PERMISSION) { continue; }
                    $granted = in_array($permission, $desired[$role], true);
                    $default = $isCustom ? false
                        : in_array($permission, HOGCARE_PERMISSIONS[$role] ?? [], true);
                    if (in_array($permission, HOGCARE_MATRIX_CORE_PERMISSIONS, true)) {
                        $granted = true; $default = true;
                    }
                    if ($granted !== $default) {
                        $insert->execute([$tenantId, $role, $permission, $granted ? 1 : 0, $userId]);
                    }
                }
                hogcare_audit_log($db, $tenantId, $userId, 'permissions.matrix_updated',
                    'role', $role, [
                        'role' => $role,
                        'previous_permissions' => $changes[$role]['before'],
                        'new_permissions' => $changes[$role]['after'],
                    ]);
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
    hogcare_permission_context_invalidate($db, $tenantId);
    $actor = hogcare_permissions_write_actor($db, $userId, $tenantId);
    return hogcare_permission_matrix_payload($db, $tenantId, $actor['roles']);
}

/** Auf Standardwerte zuruecksetzen: alle Abweichungen der
 * editierbaren Rollen entfernen. Eigene Rollen bleiben bestehen
 * (nur ihre Berechtigungen fallen auf das Kernrecht zurueck);
 * Admin/Leitungs-Spalte wie beim Speichern geschuetzt. */
function hogcare_permissions_reset_matrix(PDO $db, int $userId, int $tenantId, mixed $expectedVersion): array {
    $db->beginTransaction();
    try {
        $tenant = $db->prepare('SELECT id FROM tenants WHERE id = ?' . hogcare_matrix_lock($db));
        $tenant->execute([$tenantId]);
        if (!$tenant->fetchColumn()) { throw new HogcarePermissionsException('Verein nicht gefunden.', 404); }
        $actor = hogcare_permissions_write_actor($db, $userId, $tenantId);
        $actorIsAdmin = in_array('admin', $actor['roles'], true);
        hogcare_permission_context_load($db, $tenantId, true);
        hogcare_matrix_check_version($db, $tenantId, $expectedVersion);
        $labels = hogcare_tenant_role_labels($db, $tenantId);
        $before = [];
        foreach (array_keys($labels) as $role) {
            if ($role === 'admin') { continue; }
            if (!$actorIsAdmin && $role === 'stationsleitung') { continue; }
            $before[$role] = hogcare_matrix_role_grants($role);
        }
        // Standardwerte je Rolle fuer Audit alt/neu.
        $defaults = [];
        foreach (array_keys($before) as $role) {
            $defaults[$role] = array_values(array_filter(
                array_keys(HOGCARE_PERMISSION_CATALOG),
                static fn(string $p): bool => ($p === HOGCARE_STATISTICS_VIEW_PERMISSION
                        ? $role === 'stationsleitung'
                        : in_array($p, HOGCARE_MATRIX_CORE_PERMISSIONS, true)
                        || (!isset($labels[$role]) ? false
                            : in_array($p, HOGCARE_PERMISSIONS[$role] ?? [], true)
                            && !($role === 'labor'
                                && in_array($p, HOGCARE_MATRIX_LABOR_FORBIDDEN, true))))));
            sort($defaults[$role]);
            $sortedBefore = $before[$role]; sort($sortedBefore);
            $before[$role] = $sortedBefore;
        }
        $changedRoles = array_keys(array_filter(
            $before, static fn(array $perms, string $role): bool => $perms !== $defaults[$role],
            ARRAY_FILTER_USE_BOTH));
        if ($changedRoles !== []) {
            hogcare_matrix_bump_version($db, $tenantId, $userId, $expectedVersion);
            foreach (array_keys($before) as $role) {
                $db->prepare('DELETE FROM tenant_role_permission_overrides WHERE tenant_id = ? AND role_key = ?')
                    ->execute([$tenantId, $role]);
            }
            $previousStatisticsRoles = hogcare_statistics_allowed_roles($db, $tenantId);
            $statisticsRoles = ['admin'];
            if (!$actorIsAdmin && in_array('stationsleitung', $previousStatisticsRoles, true)) {
                $statisticsRoles[] = 'stationsleitung';
            } elseif ($actorIsAdmin) {
                $statisticsRoles[] = 'stationsleitung';
            }
            if ($statisticsRoles !== $previousStatisticsRoles) {
                hogcare_statistics_roles_store($db, $tenantId, $statisticsRoles, $actor['membershipId']);
                hogcare_audit_log($db, $tenantId, $userId, 'statistics.settings_updated',
                    'tenant', $tenantId, [
                        'previous_roles' => $previousStatisticsRoles,
                        'roles' => $statisticsRoles,
                    ]);
            }
            foreach ($changedRoles as $role) {
                hogcare_audit_log($db, $tenantId, $userId, 'permissions.matrix_reset',
                    'role', $role, [
                        'role' => $role,
                        'previous_permissions' => $before[$role],
                        'new_permissions' => $defaults[$role],
                    ]);
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
    hogcare_permission_context_invalidate($db, $tenantId);
    $actor = hogcare_permissions_write_actor($db, $userId, $tenantId);
    return hogcare_permission_matrix_payload($db, $tenantId, $actor['roles']);
}

/** Neue eigene Rolle anlegen (#259): nur Name/Beschreibung, sie
 * startet mit dem Kernrecht; Berechtigungen werden danach in der
 * Matrix vergeben. Stationsleitung darf anlegen, aber keine
 * Hochrisiko-Rechte vergeben (Matrix-Regel oben). */
function hogcare_permissions_create_role(PDO $db, int $userId, int $tenantId, mixed $labelInput, mixed $descriptionInput, mixed $expectedVersion): array {
    $label = is_string($labelInput)
        ? trim((string)preg_replace('/\s+/u', ' ', $labelInput)) : '';
    $description = is_string($descriptionInput) ? trim($descriptionInput) : '';
    if (preg_match('/[\x00-\x1F\x7F\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $label . $description)) {
        throw new HogcarePermissionsException('Bitte einen gültigen Rollennamen angeben.', 422);
    }
    if (mb_strlen($label) < 2 || mb_strlen($label) > 80) {
        throw new HogcarePermissionsException('Bitte einen Rollennamen mit 2 bis 80 Zeichen angeben.', 422);
    }
    if (mb_strlen($description) > 255) {
        throw new HogcarePermissionsException('Die Beschreibung darf höchstens 255 Zeichen lang sein.', 422);
    }
    $db->beginTransaction();
    try {
        $tenant = $db->prepare('SELECT id FROM tenants WHERE id = ?' . hogcare_matrix_lock($db));
        $tenant->execute([$tenantId]);
        if (!$tenant->fetchColumn()) { throw new HogcarePermissionsException('Verein nicht gefunden.', 404); }
        $actor = hogcare_permissions_write_actor($db, $userId, $tenantId);
        hogcare_permission_context_load($db, $tenantId, true);
        hogcare_matrix_check_version($db, $tenantId, $expectedVersion);
        $labels = hogcare_tenant_role_labels($db, $tenantId);
        if (count($labels) - count(HOGCARE_ROLES) >= 20) {
            throw new HogcarePermissionsException(
                'Es sind bereits 20 eigene Rollen angelegt. Bitte eine bestehende Rolle verwenden.', 409);
        }
        foreach ($labels as $existing) {
            if (mb_strtolower($existing) === mb_strtolower($label)) {
                throw new HogcarePermissionsException('Eine Rolle mit diesem Namen gibt es bereits.', 409);
            }
        }
        // Stabiler, kollisionsfreier Schluessel aus dem Namen.
        $slug = mb_strtolower($label);
        $slug = strtr($slug, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
        $slug = trim((string)preg_replace('/[^a-z0-9]+/', '_', $slug), '_');
        if ($slug === '') { $slug = 'rolle'; }
        $roleKey = 'custom_' . substr($slug, 0, 38);
        $suffix = 2;
        while (isset($labels[$roleKey])) {
            $roleKey = 'custom_' . substr($slug, 0, 34) . '_' . $suffix;
            $suffix++;
        }
        hogcare_matrix_bump_version($db, $tenantId, $userId, $expectedVersion);
        try {
            $db->prepare('INSERT INTO tenant_custom_roles (tenant_id, role_key, label, description, created_by_user_id)
                VALUES (?, ?, ?, ?, ?)')
                ->execute([$tenantId, $roleKey, $label, $description, $userId]);
        } catch (PDOException $e) {
            // Akzent-/Case-Variante oder parallele Anlage: Unique-Key
            // der DB ist massgeblich, Antwort bleibt 409 statt 500.
            if ((string)($e->errorInfo[0] ?? '') === '23000') {
                throw new HogcarePermissionsException(
                    'Eine Rolle mit diesem Namen gibt es bereits.', 409);
            }
            throw $e;
        }
        hogcare_audit_log($db, $tenantId, $userId, 'permissions.role_created', 'role', $roleKey, [
            'role' => $roleKey,
        ]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
    hogcare_permission_context_invalidate($db, $tenantId);
    $actor = hogcare_permissions_write_actor($db, $userId, $tenantId);
    return hogcare_permission_matrix_payload($db, $tenantId, $actor['roles']);
}
