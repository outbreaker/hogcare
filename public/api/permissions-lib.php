<?php
declare(strict_types=1);

/**
 * Rollenmodell und Berechtigungsmatrix (Issue #16).
 * Serverseitig ist diese Matrix die einzige Quelle; die UI erhaelt
 * Berechtigungen nur zur Sichtbarkeit aus me.php und entscheidet nie selbst.
 * Mehrfachrollen: Berechtigungen der Rollen eines Vereins werden vereint,
 * Fallzugriff bleibt zusaetzlich an Zuweisung/Phase gebunden (#18/#19).
 */
const HOGCARE_ROLES = [
    'admin' => 'Admin',
    'stationsleitung' => 'Stationsleitung',
    'stationspersonal' => 'Stationspersonal',
    'innenpaeppler' => 'Innenpäppler',
    'aussenpaeppler' => 'Außenpäppler',
    'labor' => 'Labor',
    'tierarzt' => 'Tierarzt',
];

// cases.create/finder.view (#22): nur Stationsleitung/-personal (+ Admin
// via *). ANNAHME, offen: ob Paeppler/Tierarzt Finder-Daten sehen, ist
// nicht entschieden; Labor sieht sie nie (ausser Zusatzrolle Station).
const HOGCARE_PERMISSIONS = [
    // stations.admin bewusst nur hier: Stationen anlegen/deaktivieren
    // und Kuerzel aendern ist Admin-Sache (#15); Stationsleitung hat
    // stations.manage fuer den spaeteren Stationsbetrieb.
    'admin' => ['*', 'dashboard.view', 'stations.admin', 'branding.manage'],
    // Statistik (#39): nur Stationsleitung/-personal (+ Admin via *);
    // Labor und Paeppler bekommen keine Vereinsstatistik.
    // Plaetze (#32): eigene Plaetze selbst pflegen, Stationsleitung alle;
    // Labor/Tierarzt bewusst keine Platz-Rechte (nur Zusatzrolle).
    'stationsleitung' => [
        'dashboard.view', 'stations.view', 'stations.manage', 'cases.view_all',
        'cases.assign', 'cases.close', 'cases.create', 'finder.view',
        'teams.view', 'teams.manage',
        'members.invite', 'members.manage', 'roles.assign', 'export.run', 'statistics.view', 'audit.view', 'samples.manage', 'privacy.retention',
        'medication.order',
        'places.view_own', 'places.manage_own',
        'places.view_all', 'places.manage_all',
        'shifts.view', 'shifts.manage', 'shifts.assign', 'shifts.participate',
    ],
    'stationspersonal' => [
        'dashboard.view', 'stations.view', 'cases.view_all', 'cases.assign',
        'cases.close', 'cases.create', 'finder.view', 'teams.view',
        'medication.order', 'tasks.assign', 'statistics.view',
        'samples.manage', 'places.view_own', 'places.manage_own',
        'shifts.view', 'shifts.participate',
    ],
    'innenpaeppler' => [
        'dashboard.view', 'cases.view_assigned', 'care.document',
        'samples.submit', 'teams.view_own',
        'places.view_own', 'places.manage_own',
    ],
    'aussenpaeppler' => [
        'dashboard.view', 'cases.view_assigned', 'care.document',
        'samples.submit', 'teams.view_own',
        'places.view_own', 'places.manage_own',
    ],
    'labor' => ['dashboard.view', 'samples.view_pending', 'samples.result'],
    'tierarzt' => [
        'dashboard.view', 'cases.view_all', 'medication.order', 'vet.document',
    ],
];

function hogcare_permissions_for_roles(array $roleKeys): array {
    // Fail-closed: keine bekannte Rolle = keine Berechtigung, auch kein
    // dashboard.view. Jede bekannte Rolle fuehrt dashboard.view explizit
    // in der Matrix oben (Admin zusaetzlich zu '*').
    $permissions = [];
    foreach ($roleKeys as $roleKey) {
        foreach (HOGCARE_PERMISSIONS[$roleKey] ?? [] as $permission) {
            $permissions[$permission] = true;
        }
    }
    $list = array_keys($permissions);
    sort($list);
    return $list;
}

function hogcare_role_can(string $roleKey, string $permission): bool {
    $grants = HOGCARE_PERMISSIONS[$roleKey] ?? [];
    return in_array('*', $grants, true) || in_array($permission, $grants, true);
}

/**
 * Rollen einer aktiven Mitgliedschaft. Einzige Quelle ist
 * membership_roles (Backfill in Migration 004); das Legacy-Feld
 * tenant_memberships.role_key verleiht bewusst keine Rechte mehr,
 * sonst wuerde ein entzogener Admin bei leerer Rollenliste
 * wieder Admin (Audit Epic #55, P1.1).
 */
function hogcare_membership_roles(PDO $db, int $membershipId, bool $forUpdate = false): array {
    // FOR UPDATE nur in Transaktionen (Einladung erstellen/annehmen),
    // damit ein paralleler Rollenentzug nicht am Snapshot vorbeilaeuft.
    $lock = $forUpdate && $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $stmt = $db->prepare('SELECT role_key FROM membership_roles WHERE membership_id = ? ORDER BY role_key' . $lock);
    $stmt->execute([$membershipId]);
    return array_values(array_filter(
        array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)),
        static fn(string $role): bool => isset(HOGCARE_ROLES[$role])
    ));
}

/**
 * Refresh a write actor under locks held until the caller commits.
 * Offboarding uses the same tenant -> membership -> user -> roles order.
 * Never authorize a mutation from the request's earlier role snapshot.
 *
 * Globale Sperrreihenfolge (#17): erst die Vereinszeile, dann alle
 * beteiligten Mitgliedschaften (Akteur plus $alsoLockMembershipIds)
 * in einer einzigen aufsteigend sortierten Sperre, danach User und
 * Rollen des Akteurs. Alle Schreibpfade (Team, Fall, Meldung,
 * Schicht) sperren die Vereinszeile zuerst und serialisieren damit
 * je Verein; wer zusaetzliche Mitgliedschaften braucht, uebergibt
 * sie hier statt sie spaeter einzeln zu sperren, damit nie Akteur A
 * vor Ziel B und parallel Akteur B vor Ziel A gesperrt wird.
 */
function hogcare_write_actor(PDO $db, int $tenantId, int $membershipId, ?int $userId = null, array $alsoLockMembershipIds = []): ?array {
    if (!$db->inTransaction()) {
        throw new LogicException('write_actor_requires_transaction');
    }
    $lock = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $stmt = $db->prepare('SELECT id FROM tenants WHERE id = ?' . $lock);
    $stmt->execute([$tenantId]);
    if ($stmt->fetchColumn() === false) { return null; }
    $lockIds = array_values(array_unique(array_map('intval', [$membershipId, ...$alsoLockMembershipIds])));
    sort($lockIds);
    $marks = implode(',', array_fill(0, count($lockIds), '?'));
    $stmt = $db->prepare(
        'SELECT id, user_id, is_active, offboarded_at, offboard_label FROM tenant_memberships'
        . " WHERE tenant_id = ? AND id IN ($marks) ORDER BY id" . $lock
    );
    $stmt->execute([$tenantId, ...$lockIds]);
    $membership = null;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ((int)$row['id'] === $membershipId) { $membership = $row; }
    }
    if (!$membership || (int)$membership['is_active'] !== 1
        || ($membership['offboarded_at'] ?? null) !== null
        || ($membership['offboard_label'] ?? null) !== null
        || ($userId !== null && (int)$membership['user_id'] !== $userId)) { return null; }
    $stmt = $db->prepare('SELECT is_active FROM users WHERE id = ?' . $lock);
    $stmt->execute([(int)$membership['user_id']]);
    if ((int)$stmt->fetchColumn() !== 1) { return null; }
    $roles = hogcare_membership_roles($db, $membershipId, true);
    return [
        'id' => $membershipId, 'membershipId' => $membershipId,
        'userId' => (int)$membership['user_id'], 'tenantId' => $tenantId,
        'roles' => $roles, 'permissions' => hogcare_permissions_for_roles($roles),
    ];
}

/** Serverseitige Rechtepruefung fuer einen Verein. */
function hogcare_can(PDO $db, int $userId, int $tenantId, string $permission): bool {
    $stmt = $db->prepare(
        'SELECT m.id FROM tenant_memberships m
         JOIN users u ON u.id = m.user_id
         WHERE m.user_id = ? AND m.tenant_id = ? AND m.is_active = 1 AND m.offboarded_at IS NULL AND m.offboard_label IS NULL AND u.is_active = 1 LIMIT 1'
    );
    $stmt->execute([$userId, $tenantId]);
    $membership = $stmt->fetch();
    if (!$membership) {
        return false;
    }
    foreach (hogcare_membership_roles($db, (int)$membership['id']) as $role) {
        if (hogcare_role_can($role, $permission)) {
            return true;
        }
    }
    return false;
}
