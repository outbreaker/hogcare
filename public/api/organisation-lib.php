<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/permissions-lib.php';

/**
 * Organisations-Baum (Issue #208), reine Leseansicht.
 *
 * Ehrliche Beziehungen aus dem Datenmodell, keine erfundene Hierarchie:
 * - Verein -> Stationen (stations.tenant_id). Personen sind keiner
 *   Station fest zugeordnet; Stationsleitung/-personal sind
 *   vereinsweite Rollen. Deshalb haengen unter einer Station keine
 *   Personen und keine Teams.
 * - Teams sind unabhaengig und stationsuebergreifend (teams,
 *   team_members mit leader/deputy/member); sie stehen als eigener
 *   Zweig neben den Stationen, nie unter einer Station.
 * - Personen (tenant_memberships) koennen mehrere Rollen
 *   (membership_roles) und mehrere Teammitgliedschaften haben und
 *   erscheinen in jedem zutreffenden Kontext mit derselben
 *   membershipId. Personen ohne Team liefert die API als eigene
 *   Liste, damit die UI sie unter "Nicht zugeordnet" zeigen kann.
 *
 * Sichtbarkeit folgt den bestehenden Berechtigungen, serverseitig:
 * - Stationen nur mit stations.view (Admin/Stationsleitung/
 *   Stationspersonal), inkl. inaktiver Stationen wie in der
 *   Stationsliste, dort als inaktiv gekennzeichnet.
 * - Alle Teams nur mit teams.view/teams.manage; inaktive Teams nur
 *   mit teams.manage (wie hogcare_teams_list). Sonst nur eigene
 *   Teams (teams.view_own oder eigene Teammitgliedschaft, z. B.
 *   Labor als Teammitglied).
 * - Alle Personen (inkl. "Nicht zugeordnet") nur mit teams.view/
 *   teams.manage; inaktive Personen nur fuer Admin/Stationsleitung
 *   (wie die Mitgliederliste) - auch als Teammitglieder, sonst
 *   wuerden sie ueber den Teamzweig doch sichtbar. Fuer diese
 *   Rollen bleiben sie gekennzeichnet, Offgeboardete nur mit
 *   maskiertem Label.
 * - Ohne jeden dieser Zugriffe 403, fremder/unbekannter Verein 404.
 * Keine E-Mail-, Telefon-, Finder- oder Kontakt-PII im DTO.
 */
final class HogcareOrganisationException extends RuntimeException {
    public function __construct(string $message, public readonly int $status) {
        parent::__construct($message);
    }
}

/** Aktive Mitgliedschaft des Akteurs im Verein inkl. Rollen/Rechten. */
function hogcare_organisation_actor(PDO $db, int $userId, int $tenantId): array {
    $stmt = $db->prepare(
        'SELECT m.id, t.name AS tenant_name FROM tenant_memberships m
         JOIN tenants t ON t.id = m.tenant_id
         JOIN users u ON u.id = m.user_id
         WHERE m.user_id = ? AND m.tenant_id = ? AND m.is_active = 1
           AND m.offboarded_at IS NULL AND m.offboard_label IS NULL
           AND u.is_active = 1 LIMIT 1'
    );
    $stmt->execute([$userId, $tenantId]);
    $row = $stmt->fetch();
    if (!$row) {
        // Kein Unterschied zwischen fremdem und unbekanntem Verein.
        throw new HogcareOrganisationException('Verein nicht gefunden.', 404);
    }
    $roles = hogcare_membership_roles($db, (int)$row['id']);
    return [
        'userId' => $userId, 'tenantId' => $tenantId,
        'membershipId' => (int)$row['id'],
        'tenantName' => (string)$row['tenant_name'],
        'roles' => $roles,
        'permissions' => hogcare_permissions_for_roles($roles),
    ];
}

function hogcare_organisation_can(array $actor, string $permission): bool {
    // Fail-closed statt TypeError, falls ein Actor ohne
    // permissions uebergeben wird (Copilot #271, gleicher Pfad).
    $permissions = $actor['permissions'] ?? [];
    return in_array('*', $permissions, true)
        || in_array($permission, $permissions, true);
}

/** Rollen einer Person als Schluessel + deutsche Labels. */
function hogcare_organisation_role_payload(array $roles, ?array $labels = null): array {
    $custom = $GLOBALS['hogcare_permission_context']['customRoles'] ?? [];
    if ($labels !== null) {
        return [
            'roles' => $roles,
            'roleLabels' => array_map(
                static fn(string $role): string => $labels[$role] ?? $role, $roles),
        ];
    }
    return [
        'roles' => $roles,
        'roleLabels' => array_map(
            static fn(string $role): string => HOGCARE_ROLES[$role]
                ?? $custom[$role]['label'] ?? $role,
            $roles
        ),
    ];
}

function hogcare_organisation_tree(PDO $db, array $actor): array {
    $tenantId = $actor['tenantId'];
    $canViewStations = hogcare_organisation_can($actor, 'stations.view');
    $canManageTeams = hogcare_organisation_can($actor, 'teams.manage');
    $canViewAllTeams = $canManageTeams || hogcare_organisation_can($actor, 'teams.view');
    $canViewOwnTeams = hogcare_organisation_can($actor, 'teams.view_own');
    // Mitgliederliste (inkl. inaktiver Personen) ist Admin/
    // Stationsleitung vorbehalten; der Baum folgt dieser Grenze.
    $canViewInactivePersons = in_array('admin', $actor['roles'], true)
        || in_array('stationsleitung', $actor['roles'], true);

    // Eigene Teams (fuer die Sichtbarkeitsentscheidung und den
    // eigenen Zweig). Inaktive eigene Teams zaehlen nicht als
    // Zugang, sie bleiben teams.manage vorbehalten.
    $stmt = $db->prepare(
        'SELECT tm.team_id FROM team_members tm
         JOIN teams t ON t.id = tm.team_id AND t.tenant_id = tm.tenant_id
         WHERE tm.tenant_id = ? AND tm.membership_id = ? AND t.is_active = 1'
    );
    $stmt->execute([$tenantId, $actor['membershipId']]);
    $ownTeamIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

    if (!$canViewStations && !$canViewAllTeams && !$canViewOwnTeams && $ownTeamIds === []) {
        throw new HogcareOrganisationException(
            'Die Organisationsansicht ist für Ihre Rolle in diesem Verein nicht freigeschaltet.',
            403
        );
    }

    $stations = [];
    if ($canViewStations) {
        $stmt = $db->prepare(
            'SELECT id, name, code, is_active FROM stations
             WHERE tenant_id = ? ORDER BY is_active DESC, name, id'
        );
        $stmt->execute([$tenantId]);
        foreach ($stmt->fetchAll() as $row) {
            $stations[] = [
                'id' => (int)$row['id'],
                'name' => (string)$row['name'],
                'code' => (string)$row['code'],
                'isActive' => (int)$row['is_active'] === 1,
            ];
        }
    }

    $teamSql = 'SELECT id, name, is_active FROM teams WHERE tenant_id = ?';
    $teamParams = [$tenantId];
    if (!$canManageTeams) { $teamSql .= ' AND is_active = 1'; }
    if (!$canViewAllTeams) {
        if ($ownTeamIds === []) {
            $teamSql .= ' AND 1 = 0';
        } else {
            $teamSql .= ' AND id IN (' . implode(',', array_fill(0, count($ownTeamIds), '?')) . ')';
            $teamParams = [...$teamParams, ...$ownTeamIds];
        }
    }
    $teamSql .= ' ORDER BY is_active DESC, name, id';
    $stmt = $db->prepare($teamSql);
    $stmt->execute($teamParams);
    $teamRows = $stmt->fetchAll();
    $visibleTeamIds = array_map(static fn(array $row): int => (int)$row['id'], $teamRows);

    // Teammitglieder aller sichtbaren Teams in einer Abfrage.
    $membersByTeam = [];
    $personIds = [];
    if ($visibleTeamIds !== []) {
        $marks = implode(',', array_fill(0, count($visibleTeamIds), '?'));
        $stmt = $db->prepare(
            "SELECT tm.team_id, tm.membership_id, tm.team_role,
                    COALESCE(m.offboard_label, u.display_name) AS display_name,
                    CASE WHEN m.is_active = 1 AND u.is_active = 1
                          AND m.offboarded_at IS NULL AND m.offboard_label IS NULL
                         THEN 1 ELSE 0 END AS person_active
             FROM team_members tm
             JOIN tenant_memberships m ON m.id = tm.membership_id AND m.tenant_id = tm.tenant_id
             JOIN users u ON u.id = m.user_id
             WHERE tm.tenant_id = ? AND tm.team_id IN ($marks)" .
            ($canViewInactivePersons ? '' :
             ' AND m.is_active = 1 AND u.is_active = 1
               AND m.offboarded_at IS NULL AND m.offboard_label IS NULL') . "
             ORDER BY tm.team_id,
                      CASE tm.team_role WHEN 'leader' THEN 0 WHEN 'deputy' THEN 1 ELSE 2 END,
                      display_name, tm.membership_id"
        );
        $stmt->execute([$tenantId, ...$visibleTeamIds]);
        foreach ($stmt->fetchAll() as $row) {
            $membershipId = (int)$row['membership_id'];
            $personIds[$membershipId] = true;
            $membersByTeam[(int)$row['team_id']][] = [
                'membershipId' => $membershipId,
                'displayName' => (string)$row['display_name'],
                'teamRole' => (string)$row['team_role'],
                'isActive' => (int)$row['person_active'] === 1,
            ];
        }
    }

    // Alle Personen nur fuer teams.view/manage; sonst wuerde die
    // Liste Personen ausserhalb der eigenen Teams verraten.
    $persons = [];
    if ($canViewAllTeams) {
        $personSql = 'SELECT m.id, COALESCE(m.offboard_label, u.display_name) AS display_name,
                             CASE WHEN m.is_active = 1 AND u.is_active = 1
                                   AND m.offboarded_at IS NULL AND m.offboard_label IS NULL
                                  THEN 1 ELSE 0 END AS person_active,
                             (SELECT COUNT(*) FROM team_members tm
                              JOIN teams t ON t.id = tm.team_id AND t.tenant_id = tm.tenant_id
                              WHERE tm.tenant_id = m.tenant_id AND tm.membership_id = m.id
                                AND (' . ($canManageTeams ? '1' : 't.is_active') . ' = 1)) AS team_count
                      FROM tenant_memberships m
                      JOIN users u ON u.id = m.user_id
                      WHERE m.tenant_id = ?';
        if (!$canViewInactivePersons) {
            $personSql .= ' AND m.is_active = 1 AND u.is_active = 1
                            AND m.offboarded_at IS NULL AND m.offboard_label IS NULL';
        }
        $personSql .= ' ORDER BY display_name, m.id';
        $stmt = $db->prepare($personSql);
        // teamCount zaehlt nur fuer den Akteur sichtbare Teams:
        // inaktive Teams nur mit teams.manage. So verraten weder
        // Anzahl noch "Nicht zugeordnet" ausgeblendete Teams, und
        // eine Person nur in einem inaktiven Team verschwindet fuer
        // andere nicht still aus der Uebersicht.
        $stmt->execute([$tenantId]);
        foreach ($stmt->fetchAll() as $row) {
            $membershipId = (int)$row['id'];
            $personIds[$membershipId] = true;
            $persons[] = [
                'membershipId' => $membershipId,
                'displayName' => (string)$row['display_name'],
                'isActive' => (int)$row['person_active'] === 1,
                'teamCount' => (int)$row['team_count'],
            ];
        }
    }

    $rolesByMembership = hogcare_membership_roles_map($db, array_keys($personIds));
    $roleLabels = hogcare_tenant_role_labels($db, $tenantId);

    $teams = [];
    foreach ($teamRows as $row) {
        $members = [];
        foreach ($membersByTeam[(int)$row['id']] ?? [] as $member) {
            $members[] = [
                ...$member,
                ...hogcare_organisation_role_payload($rolesByMembership[$member['membershipId']] ?? [], $roleLabels),
            ];
        }
        $teams[] = [
            'id' => (int)$row['id'],
            'name' => (string)$row['name'],
            'isActive' => (int)$row['is_active'] === 1,
            'members' => $members,
        ];
    }
    foreach ($persons as $index => $person) {
        $persons[$index] = [
            ...$person,
            ...hogcare_organisation_role_payload($rolesByMembership[$person['membershipId']] ?? [], $roleLabels),
        ];
    }

    return [
        'tenant' => ['id' => $tenantId, 'name' => $actor['tenantName']],
        'scope' => [
            'canViewStations' => $canViewStations,
            'canViewAllTeams' => $canViewAllTeams,
            'canViewAllPersons' => $canViewAllTeams,
            'includesInactiveTeams' => $canManageTeams,
            'includesInactivePersons' => $canViewAllTeams && $canViewInactivePersons,
        ],
        'stations' => $stations,
        'teams' => $teams,
        'persons' => $persons,
    ];
}
