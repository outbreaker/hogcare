<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/permissions-lib.php';

/**
 * Teams-Verwaltung (Issue #17). Teams sind unabhaengig von Rollen und
 * stationsuebergreifend; Teamwechsel aendert keine Fallrechte.
 * Rechte serverseitig: Anlegen/Umbenennen/(De-)Aktivieren nur mit
 * teams.manage (Admin/Stationsleitung). Mitglieder pflegen darf zusaetzlich
 * der Teamleiter und sein Stellvertreter im eigenen Team; ein
 * Stellvertreter darf die Leiterrolle weder vergeben noch entziehen.
 * Der letzte Teamleiter kann erst nach Uebergabe (weiterer Leiter)
 * entfernt oder herabgestuft werden. Aktive Faelle koennen das Entfernen
 * erst blockieren, wenn die Fallakte (#22) auf main ist; bis dahin gibt
 * es keine Fallzuweisung, die hier geprueft werden koennte.
 */
final class HogcareTeamsException extends RuntimeException {
    public function __construct(string $message, public readonly int $status) {
        parent::__construct($message);
    }
}

const HOGCARE_TEAM_ROLES = ['leader', 'deputy', 'member'];

function hogcare_teams_lock(PDO $db): string {
    return $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
}

/** Aktive Mitgliedschaft des Akteurs im Verein inkl. Berechtigungen. */
function hogcare_teams_actor(PDO $db, int $userId, int $tenantId): array {
    $stmt = $db->prepare(
        'SELECT m.id FROM tenant_memberships m JOIN users u ON u.id = m.user_id
         WHERE m.user_id = ? AND m.tenant_id = ? AND m.is_active = 1 AND m.offboarded_at IS NULL AND m.offboard_label IS NULL AND u.is_active = 1 LIMIT 1'
    );
    $stmt->execute([$userId, $tenantId]);
    $membershipId = $stmt->fetchColumn();
    if ($membershipId === false) {
        // Kein Unterschied zwischen fremdem und unbekanntem Verein.
        throw new HogcareTeamsException('Verein nicht gefunden.', 404);
    }
    $roles = hogcare_membership_roles($db, (int)$membershipId);
    return [
        'userId' => $userId, 'tenantId' => $tenantId,
        'membershipId' => (int)$membershipId,
        'permissions' => hogcare_permissions_for_roles($roles),
    ];
}

function hogcare_teams_actor_can(array $actor, string $permission): bool {
    return in_array('*', $actor['permissions'], true)
        || in_array($permission, $actor['permissions'], true);
}

/** Teamrolle des Akteurs in diesem Team oder null. */
function hogcare_teams_actor_team_role(PDO $db, array $actor, int $teamId): ?string {
    $stmt = $db->prepare(
        'SELECT team_role FROM team_members WHERE tenant_id = ? AND team_id = ? AND membership_id = ?'
    );
    $stmt->execute([$actor['tenantId'], $teamId, $actor['membershipId']]);
    $role = $stmt->fetchColumn();
    return $role === false ? null : (string)$role;
}

function hogcare_teams_require_manage(array $actor): void {
    if (!hogcare_teams_actor_can($actor, 'teams.manage')) {
        throw new HogcareTeamsException('Dafür fehlt die Berechtigung (Admin oder Stationsleitung).', 403);
    }
}

/** Team des Vereins laden; fremde/unbekannte Teams sind 404. */
function hogcare_teams_load(PDO $db, array $actor, int $teamId, bool $lock = false): array {
    $stmt = $db->prepare(
        'SELECT id, name, is_active FROM teams WHERE id = ? AND tenant_id = ?'
        . ($lock ? hogcare_teams_lock($db) : '')
    );
    $stmt->execute([$teamId, $actor['tenantId']]);
    $team = $stmt->fetch();
    if (!$team) {
        throw new HogcareTeamsException('Team nicht gefunden.', 404);
    }
    return $team;
}

function hogcare_teams_valid_name(mixed $name): string {
    $name = is_string($name) ? trim($name) : '';
    $length = function_exists('mb_strlen') ? mb_strlen($name) : strlen($name);
    if ($length < 2 || $length > 160) {
        throw new HogcareTeamsException('Der Teamname muss 2 bis 160 Zeichen lang sein.', 422);
    }
    return $name;
}

function hogcare_teams_valid_role(mixed $role): string {
    if (!is_string($role) || !in_array($role, HOGCARE_TEAM_ROLES, true)) {
        throw new HogcareTeamsException('Ungültige Teamrolle.', 422);
    }
    return $role;
}

/**
 * Sichtbare Teams: teams.view/manage sehen alle (manage auch inaktive),
 * sonst nur eigene Teams. Kandidaten (aktive Mitglieder, nur Namen)
 * nur fuer Verwalter und Leiter/Stellvertreter eines Teams.
 */
function hogcare_teams_list(PDO $db, array $actor): array {
    $canManage = hogcare_teams_actor_can($actor, 'teams.manage');
    $canViewAll = $canManage || hogcare_teams_actor_can($actor, 'teams.view');
    $sql = 'SELECT t.id, t.name, t.is_active, own.team_role AS own_role
            FROM teams t
            LEFT JOIN team_members own ON own.team_id = t.id AND own.tenant_id = t.tenant_id
              AND own.membership_id = ?
            WHERE t.tenant_id = ?';
    if (!$canManage) { $sql .= ' AND t.is_active = 1'; }
    if (!$canViewAll) { $sql .= ' AND own.membership_id IS NOT NULL'; }
    $sql .= ' ORDER BY t.name';
    $stmt = $db->prepare($sql);
    $stmt->execute([$actor['membershipId'], $actor['tenantId']]);
    $teams = [];
    $memberStmt = $db->prepare(
        'SELECT tm.membership_id, tm.team_role, COALESCE(m.offboard_label, u.display_name) AS display_name,
                CASE WHEN m.is_active = 1 AND u.is_active = 1 AND m.offboard_label IS NULL
                     THEN 1 ELSE 0 END AS role_active
         FROM team_members tm
         JOIN tenant_memberships m ON m.id = tm.membership_id AND m.tenant_id = tm.tenant_id
         JOIN users u ON u.id = m.user_id
         WHERE tm.tenant_id = ? AND tm.team_id = ?
         ORDER BY CASE tm.team_role WHEN \'leader\' THEN 0 WHEN \'deputy\' THEN 1 ELSE 2 END, display_name, tm.membership_id'
    );
    $managesAny = $canManage;
    foreach ($stmt->fetchAll() as $row) {
        $ownRole = $row['own_role'] === null ? null : (string)$row['own_role'];
        $canManageMembers = $canManage || $ownRole === 'leader' || $ownRole === 'deputy';
        $managesAny = $managesAny || $canManageMembers;
        $memberStmt->execute([$actor['tenantId'], (int)$row['id']]);
        $teams[] = [
            'id' => (int)$row['id'], 'name' => (string)$row['name'],
            'isActive' => (int)$row['is_active'] === 1,
            'ownRole' => $ownRole, 'canManageMembers' => $canManageMembers,
            'members' => array_map(static fn(array $m): array => [
                'membershipId' => (int)$m['membership_id'],
                'displayName' => (string)$m['display_name'],
                'teamRole' => (string)$m['team_role'],
                'isRoleActive' => (int)$m['role_active'] === 1,
            ], $memberStmt->fetchAll()),
        ];
    }
    $candidates = [];
    if ($managesAny) {
        $stmt = $db->prepare(
            'SELECT m.id, COALESCE(m.offboard_label, u.display_name) AS display_name FROM tenant_memberships m
             JOIN users u ON u.id = m.user_id
             WHERE m.tenant_id = ? AND m.is_active = 1 AND m.offboard_label IS NULL AND u.is_active = 1
             ORDER BY display_name, m.id'
        );
        $stmt->execute([$actor['tenantId']]);
        $candidates = array_map(static fn(array $c): array => [
            'membershipId' => (int)$c['id'], 'displayName' => (string)$c['display_name'],
        ], $stmt->fetchAll());
    }
    return ['teams' => $teams, 'candidates' => $candidates, 'canCreate' => $canManage];
}

function hogcare_teams_create(PDO $db, array $actor, mixed $name): int {
    hogcare_teams_require_manage($actor);
    $name = hogcare_teams_valid_name($name);
    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) { $db->beginTransaction(); }
    try {
        $actor = hogcare_teams_write_actor($db, $actor);
        hogcare_teams_require_manage($actor);
        $db->prepare('INSERT INTO teams (tenant_id, name, is_active) VALUES (?, ?, 1)')
            ->execute([$actor['tenantId'], $name]);
        $id = (int)$db->lastInsertId();
        hogcare_audit_log($db, (int)$actor['tenantId'], (int)$actor['userId'],
            'team.created', 'team', $id, ['team_id' => $id]);
        if ($ownTransaction) { $db->commit(); }
        return $id;
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) { $db->rollBack(); }
        if ($e instanceof PDOException && (string)$e->getCode() === '23000') {
            throw new HogcareTeamsException('Ein Team mit diesem Namen gibt es bereits.', 409);
        }
        throw $e;
    }
}

function hogcare_teams_write_actor(PDO $db, array $actor): array {
    $fresh = hogcare_write_actor($db, (int)$actor['tenantId'], (int)$actor['membershipId'], (int)$actor['userId']);
    if ($fresh === null) { throw new HogcareTeamsException('Verein nicht gefunden.', 404); }
    return $fresh;
}

function hogcare_teams_rename(PDO $db, array $actor, int $teamId, mixed $name): void {
    hogcare_teams_require_manage($actor);
    $name = hogcare_teams_valid_name($name);
    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) { $db->beginTransaction(); }
    try {
        $actor = hogcare_teams_write_actor($db, $actor);
        hogcare_teams_require_manage($actor);
        hogcare_teams_load($db, $actor, $teamId, true);
        $db->prepare('UPDATE teams SET name = ? WHERE id = ? AND tenant_id = ?')
            ->execute([$name, $teamId, $actor['tenantId']]);
        hogcare_audit_log($db, (int)$actor['tenantId'], (int)$actor['userId'],
            'team.renamed', 'team', $teamId, ['team_id' => $teamId]);
        if ($ownTransaction) { $db->commit(); }
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) { $db->rollBack(); }
        if ($e instanceof PDOException && (string)$e->getCode() === '23000') {
            throw new HogcareTeamsException('Ein Team mit diesem Namen gibt es bereits.', 409);
        }
        throw $e;
    }
}

/** isActive muss ein JSON-Boolean sein; alles andere ist 422 statt still false. */
function hogcare_teams_valid_is_active(mixed $value): bool {
    if (!is_bool($value)) {
        throw new HogcareTeamsException('isActive muss true oder false sein.', 422);
    }
    return $value;
}

function hogcare_teams_set_active(PDO $db, array $actor, int $teamId, bool $active): void {
    hogcare_teams_require_manage($actor);
    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) { $db->beginTransaction(); }
    try {
        $actor = hogcare_teams_write_actor($db, $actor);
        hogcare_teams_require_manage($actor);
        hogcare_teams_load($db, $actor, $teamId, true);
        $db->prepare('UPDATE teams SET is_active = ? WHERE id = ? AND tenant_id = ?')
            ->execute([$active ? 1 : 0, $teamId, $actor['tenantId']]);
        hogcare_audit_log($db, (int)$actor['tenantId'], (int)$actor['userId'],
            $active ? 'team.activated' : 'team.deactivated', 'team', $teamId,
            ['team_id' => $teamId, 'status' => $active ? 'active' : 'inactive']);
        if ($ownTransaction) { $db->commit(); }
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}

/**
 * Mitglied hinzufuegen, Teamrolle aendern oder entfernen.
 * $action: add|setRole|remove. Laeuft in einer Transaktion mit Sperre
 * auf der Teamzeile, damit Letzter-Leiter- und Stellvertreter-Pruefung
 * nicht durch parallele Aenderungen umgangen werden.
 */
function hogcare_teams_member_change(PDO $db, array $actor, int $teamId, int $membershipId, string $action, mixed $role = null): void {
    $newRole = $action === 'remove' ? null : hogcare_teams_valid_role($role);
    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) { $db->beginTransaction(); }
    try {
        $actor = hogcare_teams_write_actor($db, $actor);
        $team = hogcare_teams_load($db, $actor, $teamId, true);
        if ((int)$team['is_active'] !== 1) {
            throw new HogcareTeamsException('Dieses Team ist deaktiviert.', 409);
        }
        $canManage = hogcare_teams_actor_can($actor, 'teams.manage');
        $actorRole = hogcare_teams_actor_team_role($db, $actor, $teamId);
        if (!$canManage && $actorRole !== 'leader' && $actorRole !== 'deputy') {
            throw new HogcareTeamsException('Nur Admin, Stationsleitung, Teamleiter oder Stellvertreter dürfen Mitglieder pflegen.', 403);
        }
        if ($action === 'add' || $action === 'setRole') {
            $stmt = $db->prepare(
                'SELECT m.id FROM tenant_memberships m JOIN users u ON u.id = m.user_id
                 WHERE m.id = ? AND m.tenant_id = ? AND m.is_active = 1
                   AND m.offboard_label IS NULL AND u.is_active = 1'
                . hogcare_teams_lock($db)
            );
            $stmt->execute([$membershipId, $actor['tenantId']]);
            if ($stmt->fetchColumn() === false) {
                throw new HogcareTeamsException('Mitglied nicht gefunden.', 404);
            }
        }
        $stmt = $db->prepare(
            'SELECT team_role FROM team_members WHERE tenant_id = ? AND team_id = ? AND membership_id = ?'
            . hogcare_teams_lock($db)
        );
        $stmt->execute([$actor['tenantId'], $teamId, $membershipId]);
        $currentRole = $stmt->fetchColumn();
        $currentRole = $currentRole === false ? null : (string)$currentRole;

        // Stellvertreter pflegen Mitglieder, aber nicht die Leiterrolle.
        if (!$canManage && $actorRole === 'deputy'
            && ($currentRole === 'leader' || $newRole === 'leader')) {
            throw new HogcareTeamsException('Stellvertreter dürfen die Teamleiter-Rolle nicht ändern.', 403);
        }
        // Letzter Leiter: erst Uebergabe, dann entfernen/herabstufen.
        if ($currentRole === 'leader' && $newRole !== 'leader') {
            $stmt = $db->prepare(
                "SELECT COUNT(*) FROM team_members tm
                 JOIN tenant_memberships m ON m.tenant_id = tm.tenant_id AND m.id = tm.membership_id
                 JOIN users u ON u.id = m.user_id
                 WHERE tm.tenant_id = ? AND tm.team_id = ? AND tm.team_role = 'leader'
                   AND tm.membership_id <> ? AND m.is_active = 1 AND m.offboard_label IS NULL
                   AND u.is_active = 1"
                . hogcare_teams_lock($db)
            );
            $stmt->execute([$actor['tenantId'], $teamId, $membershipId]);
            if ((int)$stmt->fetchColumn() === 0) {
                throw new HogcareTeamsException(
                    'Der letzte Teamleiter kann erst entfernt werden, wenn ein weiterer Teamleiter festgelegt ist (Übergabe).', 409);
            }
        }

        if ($action === 'add') {
            if ($currentRole !== null) {
                throw new HogcareTeamsException('Diese Person ist bereits im Team.', 409);
            }
            $db->prepare('INSERT INTO team_members (tenant_id, team_id, membership_id, team_role) VALUES (?, ?, ?, ?)')
                ->execute([$actor['tenantId'], $teamId, $membershipId, $newRole]);
        } elseif ($action === 'setRole') {
            if ($currentRole === null) {
                throw new HogcareTeamsException('Diese Person ist nicht im Team.', 404);
            }
            $db->prepare('UPDATE team_members SET team_role = ? WHERE tenant_id = ? AND team_id = ? AND membership_id = ?')
                ->execute([$newRole, $actor['tenantId'], $teamId, $membershipId]);
        } elseif ($action === 'remove') {
            if ($currentRole === null) {
                throw new HogcareTeamsException('Diese Person ist nicht im Team.', 404);
            }
            $db->prepare('DELETE FROM team_members WHERE tenant_id = ? AND team_id = ? AND membership_id = ?')
                ->execute([$actor['tenantId'], $teamId, $membershipId]);
        } else {
            throw new HogcareTeamsException('Ungültige Aktion.', 422);
        }
        // Nur IDs und Teamrolle (Code), keine Namen.
        hogcare_audit_log($db, (int)$actor['tenantId'], (int)$actor['userId'],
            match ($action) {
                'add' => 'team.member_added',
                'setRole' => 'team.member_role_changed',
                default => 'team.member_removed',
            },
            'team', $teamId,
            ['team_id' => $teamId, 'membership_id' => $membershipId,
             'role' => $newRole ?? $currentRole]);
        if ($ownTransaction) { $db->commit(); }
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}
