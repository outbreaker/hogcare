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

// Schichten (#178): sichtbar fuer alle Rollen (shifts.view), editierbar
// (manage/assign/participate) nur Admin, Stationsleitung, Stationspersonal.
// Bedarf (#211, shifts.demand: Template + Tages-Overrides) dagegen nur
// Stationsleitung (Admin via *), Stationspersonal darf ihn nur sehen.
// cases.create/finder.view (#22): nur Stationsleitung/-personal (+ Admin
// via *). ANNAHME, offen: ob Paeppler/Tierarzt Finder-Daten sehen, ist
// nicht entschieden. Harte Labor-Sperre: Eine Mitgliedschaft mit der
// Rolle labor erhaelt Finder-/Kontakt-PII nie, auch nicht ueber eine
// zusaetzliche Fach- oder eigene Rolle oder Admin.
// cases.edit_master_data (#261): Stammdaten inkl. Kontaktperson in der
// bestehenden Akte nur Stationsleitung/-personal (+ Admin via *);
// Paeppler lesen vorhandene Kontaktdaten nur, Labor nie Finder-PII.
const HOGCARE_PERMISSIONS = [
    // stations.admin bewusst nur hier: Stationen anlegen/deaktivieren
    // und Kuerzel aendern ist Admin-Sache (#15); stations.manage
    // erlaubt den Stationsbetrieb (bestehende Station umbenennen).
    'admin' => ['*', 'dashboard.view', 'stations.admin', 'branding.manage', 'statistics.view'],
    // Statistik (#39/#160/#259): statistics.view ist je Verein in
    // der Matrix setzbar (Default Admin + Stationsleitung, Admin
    // immer); gespeichert wird dieselbe Rollenliste wie in der
    // Statistik-Sichtbarkeit, keine zweite Quelle.
    // Plaetze (#32): eigene Plaetze selbst pflegen, Stationsleitung alle;
    // Labor/Tierarzt bewusst keine Platz-Rechte (nur Zusatzrolle).
    // Vereinsweite Platz-Aggregate (#243/#248) nur mit
    // places.view_summary (Admin/Stationsleitung/Stationspersonal);
    // places.view_all bleibt alle Plaetze sehen (Leitung/Admin),
    // Team-Summen (#166) bleiben an places.view_all gebunden.
    // cases.reopen bewusst nur Stationsleitung (+ Admin via *):
    // Stationspersonal darf mit cases.close abschliessen, aber einen
    // abgeschlossenen Fall nicht wieder oeffnen.
    'stationsleitung' => [
        'dashboard.view', 'stations.view', 'stations.manage', 'cases.view_all',
        'cases.assign', 'cases.close', 'cases.reopen', 'cases.create', 'cases.edit_master_data', 'finder.view',
        'teams.view', 'teams.manage',
        'members.invite', 'members.manage', 'roles.assign', 'export.run', 'audit.view', 'samples.manage', 'privacy.retention',
        'medication.order', 'care.document',
        'places.view_own', 'places.manage_own', 'places.view_summary',
        'places.view_all', 'places.manage_all',
        'shifts.view', 'shifts.manage', 'shifts.assign', 'shifts.participate', 'shifts.demand',
    ],
    'stationspersonal' => [
        'dashboard.view', 'stations.view', 'cases.view_all', 'cases.assign',
        'cases.close', 'cases.create', 'cases.edit_master_data', 'finder.view', 'teams.view',
        'medication.order', 'care.document', 'tasks.assign',
        'samples.manage', 'places.view_own', 'places.manage_own', 'places.view_summary',
        'shifts.view', 'shifts.manage', 'shifts.assign', 'shifts.participate',
    ],
    'innenpaeppler' => [
        'dashboard.view', 'cases.view_assigned', 'care.document',
        'samples.submit', 'teams.view_own',
        'places.view_own', 'places.manage_own', 'shifts.view',
    ],
    'aussenpaeppler' => [
        'dashboard.view', 'cases.view_assigned', 'care.document',
        'samples.submit', 'teams.view_own',
        'places.view_own', 'places.manage_own', 'shifts.view',
    ],
    'labor' => ['dashboard.view', 'samples.view_pending', 'samples.result', 'shifts.view'],
    'tierarzt' => [
        'dashboard.view', 'cases.view_all', 'medication.order', 'vet.document', 'shifts.view',
    ],
];

// Editierbare Matrix je Verein (#259 Scheibe 2): Abweichungen und
// eigene Rollen stehen in der DB (Migration 056), die Konstanten
// oben bleiben die sicheren Standardwerte. Harte Grenzen sind nie
// konfigurierbar: Admin behaelt '*', Labor erhaelt nie Finder-/
// Kontakt-PII, dashboard.view bleibt jeder Rolle (Kernrecht).
// statistics.view ist in der Matrix setzbar; neu vergeben darf es
// nur ein Admin (Hochrisiko-Grenze),
// damit Stationsleitung die Sichtbarkeit nicht selbst erweitert.
const HOGCARE_MATRIX_HIGH_RISK_PERMISSIONS = [
    'stations.admin', 'members.manage', 'roles.assign', 'audit.view',
    'export.run', 'privacy.retention', 'branding.manage', 'statistics.view',
];
const HOGCARE_MATRIX_LABOR_FORBIDDEN = ['finder.view', 'cases.edit_master_data', 'privacy.retention'];
const HOGCARE_MATRIX_CORE_PERMISSIONS = ['dashboard.view'];

/** Tabellen fehlen in Alt-Schemata/Tests vor Migration 056: dann
 * gelten die Standardwerte (rueckwaertskompatibel). Echte
 * DB-Fehler werden weitergereicht. */
function hogcare_matrix_table_missing(PDOException $e): bool {
    $sqlState = (string)($e->errorInfo[0] ?? $e->getCode());
    $driverCode = (int)($e->errorInfo[1] ?? 0);
    return $sqlState === '42S02' || $driverCode === 1146
        || str_contains($e->getMessage(), 'no such table: tenant_custom_roles')
        || str_contains($e->getMessage(), 'no such table: tenant_role_permission_overrides')
        || str_contains($e->getMessage(), 'no such table: tenant_permission_matrix_state');
}

/** Vereins-Kontext der Matrix laden und als aktuellen Kontext
 * setzen. Alle bestehenden Pruefhelfer (hogcare_role_can,
 * hogcare_permissions_for_roles und die darauf aufbauenden
 * Fall-/Schicht-/Labor-Helfer) lesen danach dieselbe gespeicherte
 * Matrix dieses Vereins statt nur der Konstanten. Der Kontext
 * wird bei jedem Rollen-Laden einer Mitgliedschaft neu gesetzt,
 * damit Vereine sich nie vermischen. */
function hogcare_permission_context_load(PDO $db, int $tenantId, bool $force = false): array {
    // WeakMap statt Objekt-ID: eine wiederverwendete ID einer
    // freigegebenen Verbindung darf nie einen fremden Kontext liefern.
    $cache = $GLOBALS['hogcare_permission_context_cache'] ?? new WeakMap();
    $byTenant = $cache[$db] ?? [];
    if (!$force && isset($byTenant[$tenantId])) {
        $GLOBALS['hogcare_permission_context'] = $byTenant[$tenantId];
        return $byTenant[$tenantId];
    }
    $context = ['tenantId' => $tenantId, 'customRoles' => [], 'overrides' => [], 'version' => 1,
        'statisticsRoles' => HOGCARE_STATISTICS_DEFAULT_ROLES];
    try {
        $stmt = $db->prepare('SELECT role_key, label, description FROM tenant_custom_roles WHERE tenant_id = ? ORDER BY label, role_key');
        $stmt->execute([$tenantId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $key = (string)$row['role_key'];
            if (!isset(HOGCARE_ROLES[$key])) {
                $context['customRoles'][$key] = [
                    'label' => (string)$row['label'],
                    'description' => (string)($row['description'] ?? ''),
                ];
            }
        }
        $stmt = $db->prepare('SELECT role_key, permission_key, is_granted FROM tenant_role_permission_overrides WHERE tenant_id = ?');
        $stmt->execute([$tenantId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $context['overrides'][(string)$row['role_key']][(string)$row['permission_key']]
                = (int)$row['is_granted'] === 1;
        }
        $stmt = $db->prepare('SELECT version FROM tenant_permission_matrix_state WHERE tenant_id = ?');
        $stmt->execute([$tenantId]);
        $version = $stmt->fetchColumn();
        if ($version !== false) { $context['version'] = max(1, (int)$version); }
    } catch (PDOException $e) {
        if (!hogcare_matrix_table_missing($e)) { throw $e; }
        $context = ['tenantId' => $tenantId, 'customRoles' => [], 'overrides' => [], 'version' => 1,
            'statisticsRoles' => HOGCARE_STATISTICS_DEFAULT_ROLES];
    }
    try {
        $stmt = $db->prepare('SELECT roles_json FROM tenant_statistics_settings WHERE tenant_id = ?');
        $stmt->execute([$tenantId]);
        $rawStats = $stmt->fetchColumn();
        if ($rawStats !== false) {
            $decoded = json_decode((string)$rawStats, true);
            if (is_array($decoded) && array_is_list($decoded)) {
                $known = array_merge(array_keys(HOGCARE_ROLES), array_keys($context['customRoles']));
                $context['statisticsRoles'] = array_values(array_filter(
                    $known,
                    static fn(string $role): bool => $role === 'admin' || in_array($role, $decoded, true)));
            }
        }
    } catch (PDOException $e) {
        $sqlState = (string)($e->errorInfo[0] ?? $e->getCode());
        if (!($sqlState === '42S02' || str_contains($e->getMessage(), 'no such table: tenant_statistics_settings'))) {
            throw $e;
        }
    }
    $byTenant[$tenantId] = $context;
    $cache[$db] = $byTenant;
    $GLOBALS['hogcare_permission_context_cache'] = $cache;
    $GLOBALS['hogcare_permission_context'] = $context;
    return $context;
}

function hogcare_permission_context_invalidate(PDO $db, int $tenantId): void {
    $cache = $GLOBALS['hogcare_permission_context_cache'] ?? null;
    if ($cache instanceof WeakMap && isset($cache[$db])) {
        $byTenant = $cache[$db];
        unset($byTenant[$tenantId]);
        $cache[$db] = $byTenant;
    }
    if (($GLOBALS['hogcare_permission_context']['tenantId'] ?? null) === $tenantId) {
        unset($GLOBALS['hogcare_permission_context']);
    }
}

/** Alle Rollen des Vereins: die sieben Fachrollen plus eigene. */
function hogcare_tenant_role_labels(PDO $db, int $tenantId): array {
    $context = hogcare_permission_context_load($db, $tenantId);
    $labels = HOGCARE_ROLES;
    foreach ($context['customRoles'] as $key => $role) { $labels[$key] = $role['label']; }
    return $labels;
}

function hogcare_tenant_role_is_known(PDO $db, int $tenantId, string $roleKey): bool {
    return isset(hogcare_tenant_role_labels($db, $tenantId)[$roleKey]);
}

/** Wirksame Berechtigungen einer Rolle im aktuellen Kontext. */
function hogcare_role_grants(string $roleKey): array {
    if ($roleKey === 'admin') {
        return array_merge(['*'], array_keys(HOGCARE_PERMISSION_CATALOG));
    }
    $context = $GLOBALS['hogcare_permission_context'] ?? null;
    $isCustom = is_array($context) && isset($context['customRoles'][$roleKey]);
    if (!isset(HOGCARE_ROLES[$roleKey]) && !$isCustom) { return []; }
    $grants = [];
    foreach (array_keys(HOGCARE_PERMISSION_CATALOG) as $permission) {
        if ($permission === HOGCARE_STATISTICS_VIEW_PERMISSION) { continue; }
        $granted = $isCustom
            ? false
            : in_array($permission, HOGCARE_PERMISSIONS[$roleKey] ?? [], true);
        if (is_array($context) && array_key_exists($permission, $context['overrides'][$roleKey] ?? [])) {
            $granted = $context['overrides'][$roleKey][$permission];
        }
        if (in_array($permission, HOGCARE_MATRIX_CORE_PERMISSIONS, true)) { $granted = true; }
        if ($roleKey === 'labor' && in_array($permission, HOGCARE_MATRIX_LABOR_FORBIDDEN, true)) {
            $granted = false;
        }
        if ($granted) { $grants[] = $permission; }
    }
    return $grants;
}


/** Matrix-Sicht einer Rolle inkl. statistics.view aus derselben
 * gespeicherten Rollenliste wie die Statistik-Sichtbarkeit. */
function hogcare_matrix_role_grants(string $roleKey): array {
    $grants = hogcare_role_grants($roleKey);
    $context = $GLOBALS['hogcare_permission_context'] ?? null;
    $statisticsRoles = is_array($context) && isset($context['statisticsRoles'])
        ? $context['statisticsRoles'] : HOGCARE_STATISTICS_DEFAULT_ROLES;
    if ($roleKey === 'admin' || in_array($roleKey, $statisticsRoles, true)) {
        if (!in_array(HOGCARE_STATISTICS_VIEW_PERMISSION, $grants, true)) {
            $grants[] = HOGCARE_STATISTICS_VIEW_PERMISSION;
        }
    }
    return $grants;
}

function hogcare_roles_include_labor(array $roles): bool {
    return in_array('labor', $roles, true);
}

/** Effektive Rechte einer Mitgliedschaft (Rollen-Union): Die
 * Labor-Sperre gilt auf Mitgliedschaftsebene und schlaegt jede
 * andere Rolle, auch eigene Rollen und Admin. Nur so bleibt
 * finder.view/cases.edit_master_data fuer Labor-Mitglieder hart
 * gesperrt, obwohl die eigene Rolle die Rechte in der Matrix
 * fuer Nicht-Labor-Mitglieder tragen darf. */
function hogcare_membership_roles_can(array $roles, string $permission): bool {
    if (hogcare_roles_include_labor($roles)
        && in_array($permission, HOGCARE_MATRIX_LABOR_FORBIDDEN, true)) {
        return false;
    }
    foreach ($roles as $role) {
        if (hogcare_role_can((string)$role, $permission)) { return true; }
    }
    return false;
}

function hogcare_permissions_for_roles(array $roleKeys): array {
    // Fail-closed: keine bekannte Rolle = keine Berechtigung, auch kein
    // dashboard.view. Mit geladenem Vereins-Kontext gelten die
    // gespeicherten Matrix-Abweichungen und eigenen Rollen (#259);
    // ohne Kontext die Standardwerte. statistics.view bleibt fuer
    // Nicht-Admins dynamisch (#160) und steht hier nicht.
    $permissions = [];
    foreach ($roleKeys as $roleKey) {
        foreach (hogcare_role_grants((string)$roleKey) as $permission) {
            if ($permission === HOGCARE_STATISTICS_VIEW_PERMISSION && $roleKey !== 'admin') {
                continue;
            }
            $permissions[$permission] = true;
        }
    }
    if (hogcare_roles_include_labor($roleKeys)) {
        foreach (HOGCARE_MATRIX_LABOR_FORBIDDEN as $forbidden) {
            unset($permissions[$forbidden]);
        }
        // '*' wuerde die gesperrten Rechte wieder implizieren;
        // Admin-Rechte stehen daneben einzeln im Katalog.
        unset($permissions['*']);
    }
    $list = array_keys($permissions);
    sort($list);
    return $list;
}

/** Tenant-sicher: Kontext dieses Vereins laden, dann pruefen. */
function hogcare_tenant_permissions_for_roles(PDO $db, int $tenantId, array $roleKeys): array {
    hogcare_permission_context_load($db, $tenantId);
    return hogcare_permissions_for_roles($roleKeys);
}

/** Hochrisiko-Rechte der Kandidaten-Rollen, die der Akteur selbst
 * nicht wirksam hat. Nicht-Admins duerfen solche Rollen weder
 * vergeben noch per Einladung weitergeben (#259 Pre-PR-Review):
 * sonst liesse sich die Matrix-Obergrenze ueber eine vom Admin
 * konfigurierte Rolle aushebeln. Admin: nie ein Ueberschuss. */
function hogcare_high_risk_excess(array $actorRoles, array $candidateRoles): array {
    if (in_array('admin', $actorRoles, true)) { return []; }
    $actorPermissions = hogcare_permissions_for_roles($actorRoles);
    foreach ($actorRoles as $role) {
        $actorPermissions = array_merge($actorPermissions, hogcare_matrix_role_grants((string)$role));
    }
    $candidatePermissions = hogcare_permissions_for_roles($candidateRoles);
    foreach ($candidateRoles as $role) {
        $candidatePermissions = array_merge($candidatePermissions, hogcare_matrix_role_grants((string)$role));
    }
    if (hogcare_roles_include_labor($actorRoles)) {
        $actorPermissions = array_diff($actorPermissions, HOGCARE_MATRIX_LABOR_FORBIDDEN, ['*']);
    }
    if (hogcare_roles_include_labor($candidateRoles)) {
        $candidatePermissions = array_diff($candidatePermissions, HOGCARE_MATRIX_LABOR_FORBIDDEN, ['*']);
    }
    $excess = [];
    foreach (array_unique($candidatePermissions) as $permission) {
        if (in_array($permission, HOGCARE_MATRIX_HIGH_RISK_PERMISSIONS, true)
            && !in_array($permission, $actorPermissions, true)) {
            $excess[] = $permission;
        }
    }
    return $excess;
}

function hogcare_role_can(string $roleKey, string $permission): bool {
    if ($roleKey === 'admin') { return true; }
    if ($roleKey === 'labor' && in_array($permission, HOGCARE_MATRIX_LABOR_FORBIDDEN, true)) {
        return false;
    }
    return in_array($permission, hogcare_role_grants($roleKey), true);
}

/** Statistik-Sichtbarkeit je Verein (#160): Default Admin +
 * Stationsleitung. Ohne Zeile in tenant_statistics_settings (oder
 * ohne Tabelle in Alt-Schemata vor Migration 034) gilt der Default;
 * eine gespeicherte Liste gilt woertlich (auch leer = nur Admin),
 * unbekannte Eintraege werden verworfen, kaputte Daten fallen auf
 * den Default zurueck. Admin ist immer enthalten (kein Aussperren),
 * auch wenn er in der gespeicherten Liste fehlt. Echte DB-Fehler
 * werden weitergereicht statt still zum Default zu werden. */
const HOGCARE_STATISTICS_DEFAULT_ROLES = ['admin', 'stationsleitung'];
const HOGCARE_STATISTICS_VIEW_PERMISSION = 'statistics.view';

function hogcare_statistics_settings_state(PDO $db, int $tenantId): array {
    try {
        $stmt = $db->prepare('SELECT roles_json FROM tenant_statistics_settings WHERE tenant_id = ?');
        $stmt->execute([$tenantId]);
        $raw = $stmt->fetchColumn();
    } catch (PDOException $e) {
        $sqlState = (string)($e->errorInfo[0] ?? $e->getCode());
        $driverCode = (int)($e->errorInfo[1] ?? 0);
        if ($sqlState === '42S02' || $driverCode === 1146
            || str_contains($e->getMessage(), 'no such table: tenant_statistics_settings')) {
            return ['roles' => HOGCARE_STATISTICS_DEFAULT_ROLES, 'isDefault' => true, 'stored' => false, 'valid' => true];
        }
        throw $e;
    }
    if ($raw === false) {
        return ['roles' => HOGCARE_STATISTICS_DEFAULT_ROLES, 'isDefault' => true, 'stored' => false, 'valid' => true];
    }
    $decoded = json_decode((string)$raw, true);
    if (!is_array($decoded) || !array_is_list($decoded)) {
        return ['roles' => HOGCARE_STATISTICS_DEFAULT_ROLES, 'isDefault' => true, 'stored' => true, 'valid' => false];
    }
    $known = array_keys(HOGCARE_ROLES);
    try {
        $custom = $db->prepare('SELECT role_key FROM tenant_custom_roles WHERE tenant_id = ? ORDER BY label, role_key');
        $custom->execute([$tenantId]);
        $known = array_merge($known, array_map('strval', $custom->fetchAll(PDO::FETCH_COLUMN)));
    } catch (PDOException $e) {
        if (!hogcare_matrix_table_missing($e)) { throw $e; }
    }
    $roles = [];
    foreach ($known as $role) {
        if ($role === 'admin' || in_array($role, $decoded, true)) { $roles[] = $role; }
    }
    return ['roles' => $roles, 'isDefault' => $roles === HOGCARE_STATISTICS_DEFAULT_ROLES, 'stored' => true, 'valid' => true];
}

function hogcare_statistics_allowed_roles(PDO $db, int $tenantId): array {
    $context = hogcare_permission_context_load($db, $tenantId);
    return $context['statisticsRoles'] ?? hogcare_statistics_settings_state($db, $tenantId)['roles'];
}

/** Mehrfachrollen als Union: eine erlaubte Rolle genuegt, Admin immer. */
function hogcare_statistics_roles_can(array $roles, array $allowedRoles): bool {
    foreach ($roles as $role) {
        if ($role === 'admin' || in_array($role, $allowedRoles, true)) { return true; }
    }
    return false;
}

/** Einzige Speicherquelle der Statistik-Sichtbarkeit: Matrix
 * (#259) schreibt die Rollenliste der frueheren
 * Statistik-Sichtbarkeit (#160); Standard = keine Zeile. Muss in Transaktion laufen,
 * wenn der Aufrufer Atomizitaet mit anderen Writes braucht. */
function hogcare_statistics_roles_store(PDO $db, int $tenantId, array $roles, ?int $membershipId): void {
    if ($roles === HOGCARE_STATISTICS_DEFAULT_ROLES) {
        $db->prepare('DELETE FROM tenant_statistics_settings WHERE tenant_id = ?')
            ->execute([$tenantId]);
        return;
    }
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
    $db->prepare($sql)->execute([$tenantId, json_encode(array_values($roles)), $membershipId]);
}

function hogcare_statistics_can_view(PDO $db, array $roles, int $tenantId): bool {
    return hogcare_statistics_roles_can($roles, hogcare_statistics_allowed_roles($db, $tenantId));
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
    $tenantStmt = $db->prepare('SELECT tenant_id FROM tenant_memberships WHERE id = ?');
    $tenantStmt->execute([$membershipId]);
    $tenantId = $tenantStmt->fetchColumn();
    $known = HOGCARE_ROLES;
    if ($tenantId !== false) {
        // Kontext setzen: nachfolgende Rechtepruefungen dieses
        // Requests nutzen die gespeicherte Matrix dieses Vereins.
        $known = hogcare_tenant_role_labels($db, (int)$tenantId);
    }
    $stmt = $db->prepare('SELECT role_key FROM membership_roles WHERE membership_id = ? ORDER BY role_key' . $lock);
    $stmt->execute([$membershipId]);
    return array_values(array_filter(
        array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)),
        static fn(string $role): bool => isset($known[$role])
    ));
}

/**
 * Rollen mehrerer Mitgliedschaften in einer Abfrage (kein N+1 bei
 * Personenlisten). Rueckgabe enthaelt jede angefragte gueltige ID,
 * auch ohne Rollen, damit Aufrufer nicht einzeln nachladen muessen.
 * Unbekannte Rollen bleiben wie oben fail-closed ausgeblendet.
 *
 * @param int[] $membershipIds
 * @return array<int, string[]>
 */
function hogcare_membership_roles_map(PDO $db, array $membershipIds): array {
    $ids = [];
    foreach ($membershipIds as $membershipId) {
        $membershipId = (int)$membershipId;
        if ($membershipId > 0) $ids[$membershipId] = true;
    }
    $ids = array_keys($ids);
    if ($ids === []) return [];
    $rolesByMembership = array_fill_keys($ids, []);
    // Kontext des Aufrufers sichern: das Laden je Verein darf den
    // globalen Kontext nicht auf dem letzten Verein stehen lassen.
    $previousContext = $GLOBALS['hogcare_permission_context'] ?? null;
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $db->prepare(
        "SELECT r.membership_id, r.role_key, m.tenant_id FROM membership_roles r
         JOIN tenant_memberships m ON m.id = r.membership_id
         WHERE r.membership_id IN ($marks) ORDER BY r.membership_id, r.role_key"
    );
    $stmt->execute($ids);
    $knownByTenant = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $role = (string)$row['role_key'];
        $tenantId = (int)$row['tenant_id'];
        $knownByTenant[$tenantId] ??= hogcare_tenant_role_labels($db, $tenantId);
        if (isset($knownByTenant[$tenantId][$role])) {
            $rolesByMembership[(int)$row['membership_id']][] = $role;
        }
    }
    if ($previousContext === null) {
        unset($GLOBALS['hogcare_permission_context']);
    } else {
        $GLOBALS['hogcare_permission_context'] = $previousContext;
    }
    return $rolesByMembership;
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
    // Nach der Vereins-Sperre Matrix frisch laden: ein parallel
    // committeter Entzug darf nicht am Auth-Snapshot vorbeilaufen.
    hogcare_permission_context_load($db, $tenantId, true);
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
        'roles' => $roles, 'permissions' => hogcare_tenant_permissions_for_roles($db, $tenantId, $roles),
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
    $roles = hogcare_membership_roles($db, (int)$membership['id']);
    hogcare_permission_context_load($db, $tenantId);
    // Statistik ist je Verein konfiguriert (#160), nicht statisch.
    if ($permission === HOGCARE_STATISTICS_VIEW_PERMISSION) {
        return hogcare_statistics_can_view($db, $roles, $tenantId);
    }
    return hogcare_membership_roles_can($roles, $permission);
}

/**
 * Anzeigekatalog der Berechtigungen (Issue #165): deutsche Labels,
 * Gruppen und kurze Erklaerungen fuer die Matrix-UI. Die Schluessel
 * muessen exakt den Permissions aus HOGCARE_PERMISSIONS entsprechen
 * (Test in tests/permissions-ui.php); die Matrix selbst bleibt die
 * einzige Rechte-Quelle, hier steht keine zweite Vergabe-Logik.
 */
const HOGCARE_PERMISSION_CATALOG = [
    'dashboard.view' => ['Übersicht', 'Übersicht sehen', 'Startseite mit den eigenen Bereichen öffnen.'],
    'stations.view' => ['Stationen', 'Stationen sehen', 'Stationen des Vereins und die Verwaltung lesend öffnen.'],
    'stations.manage' => ['Stationen', 'Stationsbetrieb verwalten', 'Bestehende Stationen umbenennen. Anlegen, Kürzel ändern und Deaktivieren bleibt „Stationen anlegen und ändern“.'],
    'stations.admin' => ['Stationen', 'Stationen anlegen und ändern', 'Stationen anlegen, bearbeiten, deaktivieren und Kürzel ändern.'],
    'cases.view_all' => ['Fälle', 'Alle Fälle sehen', 'Alle Fälle des Vereins sehen, nicht nur eigene.'],
    'cases.view_assigned' => ['Fälle', 'Zugeordnete Fälle sehen', 'Nur Fälle sehen, die der eigenen Person zugeordnet sind.'],
    'cases.create' => ['Fälle', 'Fälle aufnehmen', 'Neue Fälle mit Aufnahme- und Funddaten anlegen.'],
    'cases.edit_master_data' => ['Fälle', 'Stammdaten und Kontaktperson bearbeiten', 'Stammdaten und Kontaktperson bestehender Fälle ändern. Nur Admin, Stationsleitung und Stationspersonal; Päppler lesen nur.'],
    'cases.assign' => ['Fälle', 'Fälle zuweisen', 'Fälle an Station, Päppler oder Tierarzt übergeben.'],
    'cases.close' => ['Fälle', 'Fälle abschließen', 'Fälle mit Abschlussart beenden.'],
    'cases.reopen' => ['Fälle', 'Fälle wieder öffnen', 'Abgeschlossene Fälle wieder öffnen. Nur Admin und Stationsleitung.'],
    'finder.view' => ['Fälle', 'Finder- und Kontaktdaten sehen', 'Personenbezogene Finder-, Kontakt- und Überbringerdaten sehen. Labor erhält diese Daten nie.'],
    'care.document' => ['Pflege und Behandlung', 'Pflege dokumentieren', 'Gewicht, Fütterung und Beobachtungen eintragen. Station und zugeordnete Pflegepersonen brauchen dieses Recht zusätzlich zu ihrer Rolle beziehungsweise Zuweisung.'],
    'vet.document' => ['Pflege und Behandlung', 'Tierärztlich dokumentieren', 'Diagnosen, Behandlung und Kontrollen eintragen.'],
    'medication.order' => ['Pflege und Behandlung', 'Medikation anordnen', 'Medikamente anordnen, ändern und absetzen. Päppler geben nur freigegebene Gaben.'],
    'tasks.assign' => ['Pflege und Behandlung', 'Aufgaben zuweisen', 'Für die spätere Aufgabenvergabe vorgesehen; aktuell gibt es noch keine Vergabe-Aktion, das Recht wird gespeichert.'],
    'samples.submit' => ['Labor', 'Proben einreichen', 'Proben zu eigenen Fällen an das Labor geben.'],
    'samples.view_pending' => ['Labor', 'Offene Proben sehen', 'Eingereichte Proben ohne Finder- und Kontaktdaten sehen.'],
    'samples.result' => ['Labor', 'Laborbefunde eintragen', 'Ergebnisse zu Proben dokumentieren.'],
    'samples.manage' => ['Labor', 'Proben verwalten', 'Proben anlegen, annehmen, ablehnen und stornieren.'],
    'places.view_own' => ['Plätze', 'Eigene Plätze sehen', 'Die eigenen Pflegeplätze und ihre Belegung sehen.'],
    'places.manage_own' => ['Plätze', 'Eigene Plätze pflegen', 'Eigene Pflegeplätze anlegen und ändern.'],
    'places.view_summary' => ['Plätze', 'Platz-Aggregate sehen', 'Nur Frei/Belegt-Summen Innen/Außen/Station auf der Übersicht sehen, keine einzelnen Plätze anderer Personen.'],
    'places.view_all' => ['Plätze', 'Alle Plätze sehen', 'Plätze aller Personen des Vereins sehen.'],
    'places.manage_all' => ['Plätze', 'Alle Plätze pflegen', 'Plätze aller Personen anlegen und ändern.'],
    'teams.view' => ['Teams', 'Alle Teams sehen', 'Alle Teams des Vereins sehen.'],
    'teams.view_own' => ['Teams', 'Eigene Teams sehen', 'Nur Teams sehen, in denen die eigene Person Mitglied ist.'],
    'teams.manage' => ['Teams', 'Teams verwalten', 'Teams anlegen, umbenennen und Mitglieder pflegen.'],
    'shifts.view' => ['Schichten', 'Schichtplan sehen', 'Den Schichtplan der Stationen sehen.'],
    'shifts.manage' => ['Schichten', 'Schichten verwalten', 'Schichten und Serien anlegen, ändern und löschen.'],
    'shifts.assign' => ['Schichten', 'Personen eintragen', 'Personen in Schichten eintragen oder austragen.'],
    'shifts.participate' => ['Schichten', 'Selbst eintragen', 'Sich selbst in offene Schichten eintragen und wieder austragen.'],
    'shifts.demand' => ['Schichten', 'Schicht-Bedarf pflegen', 'Wochen-Template und Tages-Overrides für den Schicht-Bedarf je Station festlegen.'],
    'members.invite' => ['Verwaltung', 'Mitglieder einladen', 'Einladungslinks mit Rollen erstellen und widerrufen.'],
    'members.manage' => ['Verwaltung', 'Mitglieder verwalten', 'Mitglieder deaktivieren, reaktivieren und offboarden.'],
    'roles.assign' => ['Verwaltung', 'Rollen vergeben', 'Rollen bei Einladungen und Mitgliedern vergeben.'],
    'branding.manage' => ['Verwaltung', 'Vereinsauftritt ändern', 'Name, Logo und Farben des Vereins pflegen.'],
    'audit.view' => ['Verwaltung', 'Änderungsverlauf sehen', 'Das Audit-Log des Vereins lesen. Historie wird nie geändert.'],
    'privacy.retention' => ['Verwaltung', 'Datenschutz und Löschung', 'Aufbewahrungsfristen sehen und fällige Daten löschen.'],
    'statistics.view' => ['Statistik und Export', 'Statistik sehen', 'Statistik dieses Vereins sehen. Standard ist Admin und Stationsleitung; neu vergeben darf es nur ein Admin.'],
    'export.run' => ['Statistik und Export', 'Daten exportieren', 'Falldaten als Datei herunterladen.'],
];

const HOGCARE_ROLE_DESCRIPTIONS = [
    'admin' => 'Voller Zugriff im eigenen Verein, inklusive Stationen, Rollen und Einstellungen.',
    'stationsleitung' => 'Leitet die Station: Fälle zuweisen und abschließen, Mitglieder und Teams verwalten.',
    'stationspersonal' => 'Arbeitet in der Station: Fälle aufnehmen, zuweisen, pflegen und Schichten planen.',
    'innenpaeppler' => 'Pflegt zugeordnete Igel innen und dokumentiert Gewicht, Fütterung und Beobachtungen.',
    'aussenpaeppler' => 'Pflegt zugeordnete Igel außen und dokumentiert Gewicht, Fütterung und Beobachtungen.',
    'labor' => 'Untersucht Proben und trägt Befunde ein, ohne Finder- oder Kontaktdaten zu sehen.',
    'tierarzt' => 'Sieht alle Fälle, ordnet Medikation an und dokumentiert Behandlung.',
];

/**
 * Matrix-Payload aus derselben Quelle wie die serverseitige Prüfung:
 * HOGCARE_PERMISSIONS plus Statistik-Sichtbarkeit (#160/#259).
 * Admin erhält alle Katalog-Rechte (Matrix '*'), nur im eigenen
 * Verein. Mitgliedszahlen sind reine Aggregate aktiver Mitglieder,
 * keine Namen oder E-Mail-Adressen.
 */
function hogcare_permission_matrix_payload(PDO $db, int $tenantId, array $actorRoles = []): array {
    $context = hogcare_permission_context_load($db, $tenantId);
    $labels = hogcare_tenant_role_labels($db, $tenantId);
    $counts = array_fill_keys(array_keys($labels), 0);
    $stmt = $db->prepare('SELECT r.role_key, COUNT(DISTINCT m.id) AS member_count
        FROM tenant_memberships m
        JOIN users u ON u.id = m.user_id AND u.is_active = 1
        JOIN membership_roles r ON r.membership_id = m.id
        WHERE m.tenant_id = ? AND m.is_active = 1
          AND m.offboarded_at IS NULL AND m.offboard_label IS NULL
        GROUP BY r.role_key');
    $stmt->execute([$tenantId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (isset($counts[(string)$row['role_key']])) {
            $counts[(string)$row['role_key']] = (int)$row['member_count'];
        }
    }
    $grants = [];
    foreach (array_keys($labels) as $role) {
        $grants[$role] = [];
        foreach (array_keys(HOGCARE_PERMISSION_CATALOG) as $permission) {
            $allowed = in_array($permission, hogcare_matrix_role_grants($role), true);
            if ($allowed) { $grants[$role][] = $permission; }
        }
    }
    $actorIsAdmin = in_array('admin', $actorRoles, true);
    $actorIsLeitung = in_array('stationsleitung', $actorRoles, true);
    $roles = [];
    foreach ($labels as $key => $label) {
        $isCustom = isset($context['customRoles'][$key]);
        // Admin-Spalte nie editierbar (voller Zugriff bleibt);
        // Stationsleitung aendert weder Admin- noch
        // Stationsleitungs-Spalte (#259 Schutzregeln).
        $editable = $key !== 'admin'
            && ($actorIsAdmin || ($actorIsLeitung && $key !== 'stationsleitung'));
        $roles[] = [
            'key' => $key, 'label' => $label,
            'description' => $isCustom
                ? $context['customRoles'][$key]['description']
                : (HOGCARE_ROLE_DESCRIPTIONS[$key] ?? ''),
            'memberCount' => $counts[$key],
            'permissions' => $grants[$key],
            'isCustom' => $isCustom,
            'editable' => $editable,
        ];
    }
    $permissions = [];
    foreach (HOGCARE_PERMISSION_CATALOG as $key => [$group, $label, $description]) {
        $allowedRoles = [];
        foreach (array_keys($labels) as $role) {
            if (in_array($key, $grants[$role], true)) { $allowedRoles[] = $role; }
        }
        $permissions[] = [
            'key' => $key, 'group' => $group, 'label' => $label,
            'description' => $description, 'roles' => $allowedRoles,
            'core' => in_array($key, HOGCARE_MATRIX_CORE_PERMISSIONS, true),
            'highRisk' => in_array($key, HOGCARE_MATRIX_HIGH_RISK_PERMISSIONS, true),
        ];
    }
    return [
        'roles' => $roles, 'permissions' => $permissions,
        'version' => $context['version'],
        'canEdit' => $actorIsAdmin || $actorIsLeitung,
        'canCreateRole' => $actorIsAdmin || $actorIsLeitung,
        'actorIsAdmin' => $actorIsAdmin,
    ];
}
