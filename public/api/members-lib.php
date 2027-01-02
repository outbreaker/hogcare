<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';

final class HogcareMembersException extends RuntimeException {
    public function __construct(string $message, public readonly int $status) { parent::__construct($message); }
}

function hogcare_members_lock(PDO $db): string {
    return $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
}

function hogcare_members_actor(PDO $db, int $userId, int $tenantId, bool $lock = false): array {
    $stmt = $db->prepare('SELECT id FROM tenant_memberships
        WHERE tenant_id = ? AND user_id = ? AND is_active = 1 AND offboarded_at IS NULL AND offboard_label IS NULL'
        . ($lock ? hogcare_members_lock($db) : ''));
    $stmt->execute([$tenantId, $userId]);
    $id = $stmt->fetchColumn();
    if ($id === false) { throw new HogcareMembersException('Verein nicht gefunden.', 404); }
    $user = $db->prepare('SELECT id FROM users WHERE id = ? AND is_active = 1'
        . ($lock ? hogcare_members_lock($db) : ''));
    $user->execute([$userId]);
    if ($user->fetchColumn() === false) { throw new HogcareMembersException('Verein nicht gefunden.', 404); }
    $roles = hogcare_membership_roles($db, (int)$id, $lock);
    // Matrix-Rechte wirken (#259): Mitglieder verwalten braucht
    // members.manage, Rollen vergeben roles.assign (Admin via *).
    $permissions = hogcare_tenant_permissions_for_roles($db, $tenantId, $roles);
    if (!in_array('*', $permissions, true)
        && !in_array('members.manage', $permissions, true)
        && !in_array('roles.assign', $permissions, true)) {
        throw new HogcareMembersException('Dafür fehlt die Berechtigung.', 403);
    }
    return ['userId' => $userId, 'tenantId' => $tenantId, 'membershipId' => (int)$id,
        'roles' => $roles, 'permissions' => $permissions];
}

function hogcare_members_require(array $actor, string $permission): void {
    if (!in_array('*', $actor['permissions'] ?? [], true)
        && !in_array($permission, $actor['permissions'] ?? [], true)) {
        throw new HogcareMembersException('Dafür fehlt die Berechtigung.', 403);
    }
}

function hogcare_members_list(PDO $db, array $actor, ?DateTimeImmutable $nowBerlin = null): array {
    $tenantId = $actor['tenantId'];
    // shift_date/starts_at sind Berliner Wandzeit; CURRENT_DATE/TIME
    // waeren in der UTC-MySQL-Session um Mitternacht der falsche Tag.
    $nowBerlin = ($nowBerlin ?? hogcare_berlin_now())->setTimezone(new DateTimeZone('Europe/Berlin'));
    $stmt = $db->prepare('SELECT m.id, m.user_id, m.is_active, m.offboarded_at, m.offboard_label, u.display_name, u.email,
        u.is_active AS user_active, u.memberships_disabled
        FROM tenant_memberships m JOIN users u ON u.id = m.user_id WHERE m.tenant_id = ? ORDER BY m.id');
    $stmt->execute([$tenantId]);
    $members = [];
    $teams = $db->prepare('SELECT t.id, t.name, tm.team_role FROM team_members tm
        JOIN teams t ON t.id = tm.team_id AND t.tenant_id = tm.tenant_id
        WHERE tm.tenant_id = ? AND tm.membership_id = ? ORDER BY t.name');
    $cases = $db->prepare("SELECT c.id, c.case_number FROM case_assignments a
        JOIN cases c ON c.id = a.case_id AND c.tenant_id = a.tenant_id
        WHERE a.tenant_id = ? AND a.membership_id = ? AND a.ended_at IS NULL AND c.status = 'aktiv' ORDER BY c.id");
    $places = $db->prepare('SELECT id, name FROM places
        WHERE tenant_id = ? AND owner_membership_id = ? AND is_active = 1 ORDER BY name, id');
    $shifts = $db->prepare('SELECT p.id, s.id AS slot_id, s.shift_date, s.label FROM shift_participations p
        JOIN shift_slots s ON s.id = p.slot_id AND s.tenant_id = p.tenant_id
        WHERE p.tenant_id = ? AND p.membership_id = ? AND p.ended_at IS NULL
          AND s.is_active = 1 AND (s.shift_date > ?
              OR (s.shift_date = ? AND s.starts_at > ?))
        ORDER BY s.shift_date, s.id');
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $id = (int)$row['id'];
        $teams->execute([$tenantId, $id]);
        $memberTeams = array_map(static fn(array $v): array => [
            'id' => (int)$v['id'], 'name' => (string)$v['name'], 'teamRole' => (string)$v['team_role'],
        ], $teams->fetchAll(PDO::FETCH_ASSOC));
        $cases->execute([$tenantId, $id]);
        $memberCases = array_map(static fn(array $v): array => [
            'id' => (int)$v['id'], 'caseNumber' => (string)$v['case_number'],
        ], $cases->fetchAll(PDO::FETCH_ASSOC));
        $places->execute([$tenantId, $id]);
        $memberPlaces = array_map(static fn(array $v): array => [
            'id' => (int)$v['id'], 'name' => (string)$v['name'],
        ], $places->fetchAll(PDO::FETCH_ASSOC));
        $shifts->execute([$tenantId, $id, $nowBerlin->format('Y-m-d'), $nowBerlin->format('Y-m-d'), $nowBerlin->format('H:i:s')]);
        $memberShifts = array_map(static fn(array $v): array => [
            'id' => (int)$v['id'], 'slotId' => (int)$v['slot_id'], 'date' => (string)$v['shift_date'], 'label' => (string)$v['label'],
        ], $shifts->fetchAll(PDO::FETCH_ASSOC));
        $roles = hogcare_membership_roles($db, $id);
        $members[] = [
            'id' => $id, 'userId' => $row['offboard_label'] === null ? (int)$row['user_id'] : null,
            'displayName' => (string)($row['offboard_label'] ?? $row['display_name']),
            'email' => $row['offboard_label'] === null ? (string)$row['email'] : null,
            'isActive' => (int)$row['is_active'] === 1,
            'isOffboarded' => $row['offboarded_at'] !== null,
            'canReactivate' => (int)$row['is_active'] !== 1 && $row['offboarded_at'] === null
                && ((int)$row['user_active'] === 1 || (int)$row['memberships_disabled'] === 1)
                && (int)$row['user_id'] !== $actor['userId']
                && (!in_array('admin', $roles, true) || in_array('admin', $actor['roles'], true)),
            'canEditRoles' => (in_array('*', $actor['permissions'] ?? [], true)
                || in_array('roles.assign', $actor['permissions'] ?? [], true))
                && (int)$row['is_active'] === 1 && (int)$row['user_active'] === 1
                && $row['offboarded_at'] === null && $row['offboard_label'] === null
                && (!in_array('admin', $roles, true) || in_array('admin', $actor['roles'], true)),
            'roles' => $roles,
            'teams' => $memberTeams, 'cases' => $memberCases, 'places' => $memberPlaces, 'shifts' => $memberShifts,
        ];
    }
    $availableRoles = [];
    foreach (hogcare_tenant_role_labels($db, $tenantId) as $key => $label) {
        $availableRoles[] = ['key' => $key, 'label' => $label,
            'isCustom' => !isset(HOGCARE_ROLES[$key])];
    }
    return ['members' => $members, 'availableRoles' => $availableRoles,
        'canManageMembers' => in_array('*', $actor['permissions'] ?? [], true)
            || in_array('members.manage', $actor['permissions'] ?? [], true),
        'canAssignRoles' => in_array('*', $actor['permissions'] ?? [], true)
            || in_array('roles.assign', $actor['permissions'] ?? [], true)];
}

function hogcare_members_transition(PDO $db, int $actorUserId, int $tenantId, int $membershipId, string $action): void {
    if (!in_array($action, ['deactivate', 'reactivate', 'offboard'], true)) {
        throw new HogcareMembersException('Ungültige Aktion.', 422);
    }
    $lock = hogcare_members_lock($db);
    $db->beginTransaction();
    try {
        // The tenant lock serializes invitations and all last-admin checks.
        $tenant = $db->prepare('SELECT id FROM tenants WHERE id = ?' . $lock);
        $tenant->execute([$tenantId]);
        if (!$tenant->fetchColumn()) { throw new HogcareMembersException('Verein nicht gefunden.', 404); }
        $actor = hogcare_members_actor($db, $actorUserId, $tenantId, true);
        hogcare_members_require($actor, 'members.manage');
        $targetStmt = $db->prepare('SELECT id, user_id, is_active, offboarded_at
            FROM tenant_memberships WHERE tenant_id = ? AND id = ?' . $lock);
        $targetStmt->execute([$tenantId, $membershipId]);
        $target = $targetStmt->fetch(PDO::FETCH_ASSOC);
        if (!$target) { throw new HogcareMembersException('Mitglied nicht gefunden.', 404); }
        // Session creation takes this same lock before inserting.
        $userStmt = $db->prepare('SELECT email, is_active, memberships_disabled FROM users WHERE id = ?' . $lock);
        $userStmt->execute([(int)$target['user_id']]);
        $user = $userStmt->fetch(PDO::FETCH_ASSOC);
        if (!$user) { throw new HogcareMembersException('Mitglied nicht gefunden.', 404); }
        $roles = hogcare_membership_roles($db, $membershipId, true);
        if (in_array('admin', $roles, true) && !in_array('admin', $actor['roles'], true)) {
            throw new HogcareMembersException('Nur ein Admin darf ein Admin-Konto verwalten.', 403);
        }
        $active = (int)$target['is_active'] === 1;
        $offboarded = $target['offboarded_at'] !== null;
        if ($offboarded && $action !== 'offboard') {
            throw new HogcareMembersException('Dieses Mitglied wurde endgültig verabschiedet.', 409);
        }
        if ($active && $action !== 'reactivate' && in_array('admin', $roles, true)) {
            $stmt = $db->prepare("SELECT COUNT(*) FROM tenant_memberships m JOIN users u ON u.id = m.user_id
                JOIN membership_roles r ON r.membership_id = m.id AND r.role_key = 'admin'
                WHERE m.tenant_id = ? AND m.is_active = 1 AND m.offboarded_at IS NULL AND m.offboard_label IS NULL AND u.is_active = 1");
            $stmt->execute([$tenantId]);
            if ((int)$stmt->fetchColumn() <= 1) { throw new HogcareMembersException('Der letzte aktive Admin kann nicht deaktiviert werden.', 409); }
        }
        if ((int)$target['user_id'] === $actorUserId) { throw new HogcareMembersException('Eigene Mitgliedschaft kann nicht geändert werden.', 403); }
        if (($action === 'offboard' && $offboarded) || ($action === 'deactivate' && !$active) || ($action === 'reactivate' && $active)) {
            $db->commit();
            return;
        }
        if ($action === 'reactivate' && (int)$user['is_active'] !== 1 && (int)$user['memberships_disabled'] !== 1) {
            throw new HogcareMembersException('Das Benutzerkonto ist deaktiviert.', 409);
        }
        // DATETIME-Felder sind Berliner Wandzeit, nicht UTC-Sessionzeit.
        $berlinWallTime = hogcare_berlin_wall_time();
        if ($action === 'reactivate') {
            // Inactive memberships may have received new links; none may
            // become effective merely because the membership is restored.
            $db->prepare('UPDATE invitations SET revoked_at = CURRENT_TIMESTAMP WHERE tenant_id = ?
                AND LOWER(TRIM(email)) = ? AND accepted_at IS NULL AND revoked_at IS NULL')
                ->execute([$tenantId, hogcare_normalize_email((string)$user['email'])]);
            $db->prepare('UPDATE tenant_memberships SET is_active = 1, reactivated_at = ?, reactivated_by_user_id = ? WHERE id = ? AND tenant_id = ?')
                ->execute([$berlinWallTime, $actorUserId, $membershipId, $tenantId]);
            if ((int)$user['memberships_disabled'] === 1) {
                $db->prepare('UPDATE users SET is_active = 1, memberships_disabled = 0 WHERE id = ?')->execute([(int)$target['user_id']]);
            }
        } else {
            if ($active) {
                $db->prepare('UPDATE tenant_memberships SET is_active = 0, deactivated_at = ?, deactivated_by_user_id = ? WHERE id = ? AND tenant_id = ?')
                    ->execute([$berlinWallTime, $actorUserId, $membershipId, $tenantId]);
            }
            if ($action === 'offboard') {
                $db->prepare('UPDATE tenant_memberships SET offboarded_at = ?, offboarded_by_user_id = ?,
                    pseudonymized_at = ?, pseudonymized_by_user_id = ?, offboard_label = ?, role_key = ? WHERE id = ? AND tenant_id = ?')
                    ->execute([$berlinWallTime, $actorUserId, $berlinWallTime, $actorUserId, 'Ehemaliges Mitglied #' . $membershipId, 'member', $membershipId, $tenantId]);
                $db->prepare('DELETE FROM membership_roles WHERE membership_id = ?')->execute([$membershipId]);
                hogcare_audit_log($db, $tenantId, $actorUserId, 'member.pseudonymized', 'membership', $membershipId);
            }
            hogcare_revoke_user_sessions($db, (int)$target['user_id']);
            $remaining = $db->prepare('SELECT id FROM tenant_memberships WHERE user_id = ? AND is_active = 1 AND offboarded_at IS NULL AND offboard_label IS NULL' . $lock);
            $remaining->execute([(int)$target['user_id']]);
            if ($remaining->fetchColumn() === false && (int)$user['is_active'] === 1) {
                $db->prepare('UPDATE users SET is_active = 0, memberships_disabled = 1 WHERE id = ?')->execute([(int)$target['user_id']]);
            }
            $db->prepare('UPDATE invitations SET revoked_at = CURRENT_TIMESTAMP WHERE tenant_id = ?
                AND LOWER(TRIM(email)) = ? AND accepted_at IS NULL AND revoked_at IS NULL')
                ->execute([$tenantId, hogcare_normalize_email((string)$user['email'])]);
            $pending = hogcare_members_list($db, $actor);
            foreach ($pending['members'] as $member) {
                if ($member['id'] !== $membershipId) { continue; }
                foreach (['cases' => 'case', 'shifts' => 'shift_participation', 'teams' => 'team'] as $key => $type) {
                    foreach ($member[$key] as $entry) {
                        hogcare_audit_log($db, $tenantId, $actorUserId, 'member.handover_pending', $type, $entry['id'], ['membership_id' => $membershipId]);
                    }
                }
                break;
            }
        }
        hogcare_audit_log($db, $tenantId, $actorUserId, 'member.' . $action, 'membership', $membershipId,
            ['previous_roles' => $roles]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}

function hogcare_members_password_reset_link(PDO $db, int $actorUserId, int $tenantId, int $membershipId): string {
    $lock = hogcare_members_lock($db);
    $db->beginTransaction();
    try {
        // Tenant first, matching invitation/member-transition lock order;
        // opposite-direction resets then serialize instead of deadlocking.
        $tenant = $db->prepare('SELECT id FROM tenants WHERE id = ?' . $lock);
        $tenant->execute([$tenantId]);
        if (!$tenant->fetchColumn()) { throw new HogcareMembersException('Verein nicht gefunden.', 404); }
        $actor = hogcare_members_actor($db, $actorUserId, $tenantId, true);
        hogcare_members_require($actor, 'members.manage');
        $stmt = $db->prepare('SELECT user_id, is_active, offboarded_at, offboard_label FROM tenant_memberships WHERE tenant_id = ? AND id = ?' . $lock);
        $stmt->execute([$tenantId, $membershipId]);
        $target = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$target || (int)$target['is_active'] !== 1 || $target['offboarded_at'] !== null || $target['offboard_label'] !== null) {
            throw new HogcareMembersException('Mitglied nicht gefunden.', 404);
        }
        if ((int)$target['user_id'] === $actorUserId) throw new HogcareMembersException('Für das eigene Konto bitte „Passwort vergessen“ nutzen.', 403);
        // User-Zeile VOR der Cross-Tenant-Pruefung sperren: Einladungsannahme
        // sperrt denselben User, bevor sie eine Mitgliedschaft anlegt. So kann
        // keine neue Mitgliedschaft zwischen Pruefung und Link-Erstellung
        // committen (Copilot Re-Review #123).
        $user = $db->prepare('SELECT is_active FROM users WHERE id = ?' . $lock);
        $user->execute([(int)$target['user_id']]);
        if ((int)$user->fetchColumn() !== 1) throw new HogcareMembersException('Das Benutzerkonto ist deaktiviert.', 409);
        // Passwort/Sessions sind global: Reset-Link nur, wenn alle aktiven
        // Mitgliedschaften des Ziels in diesem Verein liegen (Copilot #123).
        $outside = $db->prepare('SELECT id FROM tenant_memberships WHERE user_id = ? AND tenant_id <> ? AND is_active = 1 AND offboarded_at IS NULL AND offboard_label IS NULL' . $lock);
        $outside->execute([(int)$target['user_id'], $tenantId]);
        if ($outside->fetchColumn() !== false) {
            throw new HogcareMembersException('Das Konto gehört auch zu einem anderen Verein; bitte „Passwort vergessen“ nutzen.', 403);
        }
        $roles = hogcare_membership_roles($db, $membershipId, true);
        if (in_array('admin', $roles, true) && !in_array('admin', $actor['roles'], true)) {
            throw new HogcareMembersException('Nur ein Admin darf für ein Admin-Konto einen Reset-Link erstellen.', 403);
        }
        $token = hogcare_create_password_reset($db, (int)$target['user_id'], 'admin', $tenantId, $actorUserId);
        $db->commit();
        return $token;
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
}

function hogcare_members_update_roles(PDO $db, int $actorUserId, int $tenantId, int $membershipId, mixed $rolesInput, mixed $expectedInput = null): void {
    if (!is_array($rolesInput)) { throw new HogcareMembersException('Rollen fehlen.', 422); }
    $knownRoles = hogcare_tenant_role_labels($db, $tenantId);
    $newRoles = [];
    foreach ($rolesInput as $role) {
        if (!is_string($role) || !isset($knownRoles[$role])) {
            throw new HogcareMembersException('Unbekannte Rolle.', 422);
        }
        if (!in_array($role, $newRoles, true)) { $newRoles[] = $role; }
    }
    if ($newRoles === []) { throw new HogcareMembersException('Eine aktive Person braucht mindestens eine Rolle.', 422); }
    if ($expectedInput === null) {
        throw new HogcareMembersException('Die Rollen wurden inzwischen geändert. Bitte neu laden und erneut prüfen.', 409);
    }
    $expectedRoles = null;
    if ($expectedInput !== null) {
        if (!is_array($expectedInput)) { throw new HogcareMembersException('Veralteter Stand.', 409); }
        $expectedRoles = [];
        foreach ($expectedInput as $role) {
            if (!is_string($role) || !isset($knownRoles[$role])) { throw new HogcareMembersException('Veralteter Stand.', 409); }
            if (!in_array($role, $expectedRoles, true)) { $expectedRoles[] = $role; }
        }
        sort($expectedRoles);
    }
    sort($newRoles);
    $lock = hogcare_members_lock($db);
    $db->beginTransaction();
    try {
        $tenant = $db->prepare('SELECT id FROM tenants WHERE id = ?' . $lock);
        $tenant->execute([$tenantId]);
        if (!$tenant->fetchColumn()) { throw new HogcareMembersException('Verein nicht gefunden.', 404); }
        hogcare_permission_context_load($db, $tenantId, true);
        $actor = hogcare_members_actor($db, $actorUserId, $tenantId, true);
        hogcare_members_require($actor, 'roles.assign');
        $targetStmt = $db->prepare('SELECT id, user_id, is_active, offboarded_at, offboard_label
            FROM tenant_memberships WHERE tenant_id = ? AND id = ?' . $lock);
        $targetStmt->execute([$tenantId, $membershipId]);
        $target = $targetStmt->fetch(PDO::FETCH_ASSOC);
        if (!$target) { throw new HogcareMembersException('Mitglied nicht gefunden.', 404); }
        if ($target['offboarded_at'] !== null || $target['offboard_label'] !== null) {
            throw new HogcareMembersException('Dieses Mitglied wurde endgültig verabschiedet.', 409);
        }
        if ((int)$target['is_active'] !== 1) {
            throw new HogcareMembersException('Deaktivierte Personen bitte zuerst reaktivieren.', 409);
        }
        $userStmt = $db->prepare('SELECT is_active FROM users WHERE id = ?' . $lock);
        $userStmt->execute([(int)$target['user_id']]);
        if ((int)$userStmt->fetchColumn() !== 1) {
            throw new HogcareMembersException('Das Benutzerkonto ist deaktiviert.', 409);
        }
        $oldRoles = hogcare_membership_roles($db, $membershipId, true);
        sort($oldRoles);
        if ($expectedRoles !== null && $expectedRoles !== $oldRoles) {
            throw new HogcareMembersException('Die Rollen wurden inzwischen geändert. Bitte neu laden und erneut prüfen.', 409);
        }
        $actorIsAdmin = in_array('admin', $actor['roles'], true);
        if (!$actorIsAdmin && (in_array('admin', $oldRoles, true) || in_array('admin', $newRoles, true))) {
            throw new HogcareMembersException('Nur ein Admin darf Admin-Rollen vergeben oder entziehen und Admin-Personen bearbeiten.', 403);
        }
        // Obergrenze auch bei der Vergabe (#259): Nicht-Admins
        // geben sich selbst keine neuen Rollen und vergeben keine
        // Rolle mit Hochrisiko-Rechten, die sie selbst nicht haben.
        $addedRoles = array_values(array_diff($newRoles, $oldRoles));
        if (!$actorIsAdmin && $addedRoles !== []) {
            if ((int)$target['user_id'] === $actorUserId) {
                throw new HogcareMembersException(
                    'Eigene Rollen kann nur ein Admin erweitern.', 403);
            }
            if (hogcare_high_risk_excess($actor['roles'], $addedRoles) !== []) {
                throw new HogcareMembersException(
                    'Diese Rolle enthält Berechtigungen, die nur ein Admin vergeben darf.', 403);
            }
        }
        if ((int)$target['user_id'] === $actorUserId) {
            foreach (['admin', 'stationsleitung'] as $critical) {
                if (in_array($critical, $oldRoles, true) && !in_array($critical, $newRoles, true)) {
                    throw new HogcareMembersException('Die eigene Admin- oder Stationsleitungsrolle kann hier nicht entfernt werden.', 403);
                }
            }
        }
        if (in_array('admin', $oldRoles, true) && !in_array('admin', $newRoles, true)) {
            $stmt = $db->prepare("SELECT COUNT(*) FROM tenant_memberships m JOIN users u ON u.id = m.user_id
                JOIN membership_roles r ON r.membership_id = m.id AND r.role_key = 'admin'
                WHERE m.tenant_id = ? AND m.is_active = 1 AND m.offboarded_at IS NULL AND m.offboard_label IS NULL AND u.is_active = 1");
            $stmt->execute([$tenantId]);
            if ((int)$stmt->fetchColumn() <= 1) {
                throw new HogcareMembersException('Der letzte aktive Admin bleibt erhalten.', 409);
            }
        }
        if ($oldRoles === $newRoles) { $db->commit(); return; }
        $db->prepare('DELETE FROM membership_roles WHERE membership_id = ?')->execute([$membershipId]);
        $insert = $db->prepare('INSERT INTO membership_roles (membership_id, role_key) VALUES (?, ?)');
        foreach ($newRoles as $role) { $insert->execute([$membershipId, $role]); }
        $db->prepare('UPDATE tenant_memberships SET role_key = ? WHERE id = ? AND tenant_id = ?')
            ->execute([in_array('admin', $newRoles, true) ? 'admin' : 'member', $membershipId, $tenantId]);
        hogcare_audit_log($db, $tenantId, $actorUserId, 'member.roles_updated', 'membership', $membershipId,
            ['previous_roles' => $oldRoles, 'new_roles' => $newRoles]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}
