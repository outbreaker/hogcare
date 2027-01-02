<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/permissions-lib.php';
require_once __DIR__ . '/shifts-lib.php';

/**
 * Teams-Verwaltung (Issue #17). Teams sind unabhaengig von Rollen und
 * stationsuebergreifend; Teamwechsel aendert keine Fallrechte.
 * Rechte serverseitig: Anlegen/Umbenennen/(De-)Aktivieren nur mit
 * teams.manage (Admin/Stationsleitung). Mitglieder pflegen darf zusaetzlich
 * der Teamleiter und sein Stellvertreter im eigenen Team; ein
 * Stellvertreter darf die Leiterrolle weder vergeben noch entziehen.
 * Der letzte Teamleiter kann erst nach Uebergabe (weiterer Leiter)
 * entfernt oder herabgestuft werden. Entfernen und Deaktivieren sind
 * blockiert (409, keine Teiländerung), solange betroffene Mitglieder
 * aktive Fälle (aktive Zuweisung, Fall aktiv), offene/zukünftige
 * Schichten oder offene Aufgaben haben. Offene Aufgaben sind im
 * Bestand offene Auffälligkeitsmeldungen der Person (#34); die
 * Tagesliste (Medikations-Fälligkeiten) hängt an der Fallzuweisung
 * und ist damit über die aktiven Fälle abgedeckt. Erst Übergabe,
 * Abschluss, Schichtende (Endzeit Europe/Berlin, Nachtschicht
 * inklusive) oder Entscheidung macht den Weg frei; die
 * 409-Meldung nennt je Kategorie den Lösungsweg.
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
    // Fail-closed statt TypeError, falls ein Actor ohne
    // permissions uebergeben wird (Copilot #271, gleicher Pfad).
    $permissions = $actor['permissions'] ?? [];
    return in_array('*', $permissions, true)
        || in_array($permission, $permissions, true);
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
    // Platz-Zahlen je Mitglied (#166): nur mit places.view_all oder
    // fuer die eigene Person mit places.view_own; Labor/Tierarzt
    // haben kein Platz-Recht und erhalten null statt Zahlen.
    $canViewAllPlaces = hogcare_teams_actor_can($actor, 'places.view_all');
    $canViewOwnPlaces = hogcare_teams_actor_can($actor, 'places.view_own');
    $placeCounts = [];
    if (hogcare_teams_table_exists($db, 'places')) {
        $placeStmt = $db->prepare(
            'SELECT owner_membership_id, location_kind, SUM(capacity) AS capacity,
                    SUM(occupied_count) AS occupied
             FROM places WHERE tenant_id = ? AND is_active = 1
               AND owner_membership_id IS NOT NULL
             GROUP BY owner_membership_id, location_kind'
        );
        $placeStmt->execute([$actor['tenantId']]);
        foreach ($placeStmt->fetchAll() as $placeRow) {
            $capacity = (int)$placeRow['capacity'];
            $occupied = (int)$placeRow['occupied'];
            $placeCounts[(int)$placeRow['owner_membership_id']][(string)$placeRow['location_kind']] = [
                'capacity' => $capacity, 'occupied' => $occupied,
                'free' => max(0, $capacity - $occupied),
            ];
        }
    }
    $emptyCounts = ['capacity' => 0, 'occupied' => 0, 'free' => 0];
    $managesAny = $canManage;
    foreach ($stmt->fetchAll() as $row) {
        $ownRole = $row['own_role'] === null ? null : (string)$row['own_role'];
        $canManageMembers = $canManage || $ownRole === 'leader' || $ownRole === 'deputy';
        $managesAny = $managesAny || $canManageMembers;
        $memberStmt->execute([$actor['tenantId'], (int)$row['id']]);
        $members = [];
        $teamCapacity = ['innen' => $emptyCounts, 'aussen' => $emptyCounts];
        foreach ($memberStmt->fetchAll() as $m) {
            $membershipId = (int)$m['membership_id'];
            $places = null;
            if ($canViewAllPlaces || ($canViewOwnPlaces && $membershipId === $actor['membershipId'])) {
                $places = [
                    'innen' => $placeCounts[$membershipId]['innen'] ?? $emptyCounts,
                    'aussen' => $placeCounts[$membershipId]['aussen'] ?? $emptyCounts,
                ];
            }
            if ($canViewAllPlaces) {
                foreach (['innen', 'aussen'] as $kind) {
                    $counts = $placeCounts[$membershipId][$kind] ?? $emptyCounts;
                    $teamCapacity[$kind]['capacity'] += $counts['capacity'];
                    $teamCapacity[$kind]['occupied'] += $counts['occupied'];
                    $teamCapacity[$kind]['free'] += $counts['free'];
                }
            }
            $members[] = [
                'membershipId' => $membershipId,
                'displayName' => (string)$m['display_name'],
                'teamRole' => (string)$m['team_role'],
                'isRoleActive' => (int)$m['role_active'] === 1,
                'places' => $places,
            ];
        }
        $teams[] = [
            'id' => (int)$row['id'], 'name' => (string)$row['name'],
            'isActive' => (int)$row['is_active'] === 1,
            'ownRole' => $ownRole, 'canManageMembers' => $canManageMembers,
            'members' => $members,
            // Team-Summen nur mit places.view_all, sonst null (keine
            // fremden Kapazitaeten ableitbar).
            'capacity' => $canViewAllPlaces ? $teamCapacity : null,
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
    // Mitglieder ohne Team nur fuer Leitung/Admin (#166).
    $withoutTeam = [];
    if ($canManage) {
        $stmt = $db->prepare(
            'SELECT m.id, COALESCE(m.offboard_label, u.display_name) AS display_name
             FROM tenant_memberships m JOIN users u ON u.id = m.user_id
             WHERE m.tenant_id = ? AND m.is_active = 1 AND m.offboard_label IS NULL
               AND u.is_active = 1
               AND NOT EXISTS (SELECT 1 FROM team_members tm JOIN teams t
                     ON t.id = tm.team_id AND t.tenant_id = tm.tenant_id AND t.is_active = 1
                   WHERE tm.tenant_id = m.tenant_id AND tm.membership_id = m.id)
             ORDER BY display_name, m.id'
        );
        $stmt->execute([$actor['tenantId']]);
        $withoutTeam = array_map(static fn(array $c): array => [
            'membershipId' => (int)$c['id'], 'displayName' => (string)$c['display_name'],
        ], $stmt->fetchAll());
    }
    return ['teams' => $teams, 'candidates' => $candidates, 'canCreate' => $canManage,
        'withoutTeam' => $withoutTeam];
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

function hogcare_teams_table_exists(PDO $db, string $table): bool {
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $stmt = $db->prepare(
            "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?"
        );
    } else {
        $stmt = $db->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
        );
    }
    $stmt->execute([$table]);
    return (int)$stmt->fetchColumn() > 0;
}

/**
 * Schutzregeln (#17): aktive Fälle, offene/zukünftige Schichten und
 * offene Aufgaben (offene Auffälligkeitsmeldungen) der angegebenen
 * Mitgliedschaften. Läuft in der Transaktion des Aufrufers und sperrt
 * zuerst die Mitgliedschaftszeilen (ID-Reihenfolge): Die
 * Fallzuweisung sperrt die Ziel-Mitgliedschaft ebenfalls, damit eine
 * parallele Zuweisung nicht am Entfernen vorbeirutscht. Fallnummern
 * nur für Akteure mit cases.view_all, nie Finder-Daten.
 */
function hogcare_teams_blockers(PDO $db, array $actor, array $membershipIds, ?DateTimeImmutable $now = null): array {
    $blockers = ['cases' => 0, 'caseNumbers' => [], 'shifts' => 0, 'tasks' => 0];
    $membershipIds = array_values(array_unique(array_map('intval', $membershipIds)));
    if ($membershipIds === []) { return $blockers; }
    sort($membershipIds);
    $marks = implode(',', array_fill(0, count($membershipIds), '?'));
    $stmt = $db->prepare(
        "SELECT id FROM tenant_memberships WHERE tenant_id = ? AND id IN ($marks) ORDER BY id"
        . hogcare_teams_lock($db)
    );
    $stmt->execute([$actor['tenantId'], ...$membershipIds]);
    $stmt->fetchAll();

    if (hogcare_teams_table_exists($db, 'case_assignments')
        && hogcare_teams_table_exists($db, 'cases')) {
        $stmt = $db->prepare(
            "SELECT DISTINCT c.case_number FROM case_assignments a
             JOIN cases c ON c.tenant_id = a.tenant_id AND c.id = a.case_id
             WHERE a.tenant_id = ? AND a.membership_id IN ($marks)
               AND a.ended_at IS NULL AND c.status = 'aktiv'
             ORDER BY c.case_number"
        );
        $stmt->execute([$actor['tenantId'], ...$membershipIds]);
        $numbers = array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        $blockers['cases'] = count($numbers);
        if (hogcare_teams_actor_can($actor, 'cases.view_all')) {
            $blockers['caseNumbers'] = $numbers;
        }
    }
    if (hogcare_teams_table_exists($db, 'shift_participations')
        && hogcare_teams_table_exists($db, 'shift_slots')) {
        // Endzeit wie hogcare_shift_is_past bewerten (Europe/Berlin,
        // Nachtschicht endet am Folgetag): heute bereits beendete
        // Schichten blockieren nicht. Kandidaten ab gestern, damit
        // eine laufende Nachtschicht erfasst wird.
        $berlinNow = ($now ?? new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin')))
            ->setTimezone(new DateTimeZone('Europe/Berlin'));
        $fromDate = $berlinNow->modify('-1 day')->format('Y-m-d');
        $stmt = $db->prepare(
            "SELECT s.shift_date, s.starts_at, s.ends_at FROM shift_participations p
             JOIN shift_slots s ON s.tenant_id = p.tenant_id AND s.id = p.slot_id
             WHERE p.tenant_id = ? AND p.membership_id IN ($marks)
               AND p.ended_at IS NULL AND s.is_active = 1 AND s.shift_date >= ?"
        );
        $stmt->execute([$actor['tenantId'], ...$membershipIds, $fromDate]);
        foreach ($stmt->fetchAll() as $slot) {
            if (!hogcare_shift_is_past($slot, $berlinNow)) {
                $blockers['shifts']++;
            }
        }
    }
    if (hogcare_teams_table_exists($db, 'case_alerts')) {
        // Offene Meldung ist ein eigener Vorgang ohne Fallstatus:
        // auch an einem abgeschlossenen Fall blockiert sie, daher
        // bewusst kein cases-Join und keine Statusbedingung.
        $stmt = $db->prepare(
            "SELECT COUNT(*) FROM case_alerts a
             WHERE a.tenant_id = ? AND a.reporter_membership_id IN ($marks)
               AND a.status = 'offen'"
        );
        $stmt->execute([$actor['tenantId'], ...$membershipIds]);
        $blockers['tasks'] = (int)$stmt->fetchColumn();
    }
    return $blockers;
}

function hogcare_teams_blockers_message(array $blockers, string $subject): ?string {
    $parts = [];
    $hints = [];
    if ($blockers['cases'] > 0) {
        $part = $blockers['cases'] . ($blockers['cases'] === 1
            ? ' aktiver Fall' : ' aktive Fälle');
        if ($blockers['caseNumbers'] !== []) {
            $part .= ' (' . implode(', ', $blockers['caseNumbers']) . ')';
        }
        $parts[] = $part;
        $hints[] = 'aktive Fälle übergeben oder abschließen';
    }
    if ($blockers['shifts'] > 0) {
        $parts[] = $blockers['shifts'] . ($blockers['shifts'] === 1
            ? ' offene oder zukünftige Schicht' : ' offene oder zukünftige Schichten');
        $hints[] = 'offene Schichtteilnahmen beenden oder die Person im Schicht-Eintrag ändern';
    }
    if ($blockers['tasks'] > 0) {
        $parts[] = $blockers['tasks'] . ($blockers['tasks'] === 1
            ? ' offene Aufgabe (Auffälligkeitsmeldung)'
            : ' offene Aufgaben (Auffälligkeitsmeldungen)');
        $hints[] = 'offene Auffälligkeitsmeldungen entscheiden oder zurückziehen';
    }
    if ($parts === []) { return null; }
    return $subject . ' ist nicht möglich: ' . implode(', ', $parts)
        . '. Bitte zuerst: ' . implode('; ', $hints) . '.';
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
        $team = hogcare_teams_load($db, $actor, $teamId, true);
        if (!$active && (int)$team['is_active'] === 1) {
            $stmt = $db->prepare(
                'SELECT membership_id FROM team_members WHERE tenant_id = ? AND team_id = ?'
            );
            $stmt->execute([$actor['tenantId'], $teamId]);
            $message = hogcare_teams_blockers_message(
                hogcare_teams_blockers(
                    $db, $actor, $stmt->fetchAll(PDO::FETCH_COLUMN)),
                'Das Deaktivieren dieses Teams');
            if ($message !== null) {
                throw new HogcareTeamsException($message, 409);
            }
        }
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
            $message = hogcare_teams_blockers_message(
                hogcare_teams_blockers($db, $actor, [$membershipId]),
                'Das Entfernen dieser Person aus dem Team');
            if ($message !== null) {
                throw new HogcareTeamsException($message, 409);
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
