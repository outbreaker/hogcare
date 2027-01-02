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
// nicht entschieden; Labor sieht sie nie (ausser Zusatzrolle Station).
// cases.edit_master_data (#261): Stammdaten inkl. Kontaktperson in der
// bestehenden Akte nur Stationsleitung/-personal (+ Admin via *);
// Paeppler lesen vorhandene Kontaktdaten nur, Labor nie Finder-PII.
const HOGCARE_PERMISSIONS = [
    // stations.admin bewusst nur hier: Stationen anlegen/deaktivieren
    // und Kuerzel aendern ist Admin-Sache (#15); Stationsleitung hat
    // stations.manage fuer den spaeteren Stationsbetrieb.
    'admin' => ['*', 'dashboard.view', 'stations.admin', 'branding.manage', 'statistics.view', 'statistics.configure'],
    // Statistik (#39/#160): statistics.view ist keine statische
    // Rollen-Permission mehr, sondern je Verein konfigurierbar
    // (Default Admin + Stationsleitung, Admin immer). Die Matrix
    // fuehrt sie nur beim Admin; hogcare_user_payload und die
    // Statistik-API rechnen die konfigurierten Rollen dynamisch.
    // statistics.configure (Konfiguration aendern) nur Admin.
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
        'medication.order',
        'places.view_own', 'places.manage_own', 'places.view_summary',
        'places.view_all', 'places.manage_all',
        'shifts.view', 'shifts.manage', 'shifts.assign', 'shifts.participate', 'shifts.demand',
    ],
    'stationspersonal' => [
        'dashboard.view', 'stations.view', 'cases.view_all', 'cases.assign',
        'cases.close', 'cases.create', 'cases.edit_master_data', 'finder.view', 'teams.view',
        'medication.order', 'tasks.assign',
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
    $roles = [];
    foreach (array_keys(HOGCARE_ROLES) as $role) {
        if ($role === 'admin' || in_array($role, $decoded, true)) { $roles[] = $role; }
    }
    return ['roles' => $roles, 'isDefault' => $roles === HOGCARE_STATISTICS_DEFAULT_ROLES, 'stored' => true, 'valid' => true];
}

function hogcare_statistics_allowed_roles(PDO $db, int $tenantId): array {
    return hogcare_statistics_settings_state($db, $tenantId)['roles'];
}

/** Mehrfachrollen als Union: eine erlaubte Rolle genuegt, Admin immer. */
function hogcare_statistics_roles_can(array $roles, array $allowedRoles): bool {
    foreach ($roles as $role) {
        if ($role === 'admin' || in_array($role, $allowedRoles, true)) { return true; }
    }
    return false;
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
    $stmt = $db->prepare('SELECT role_key FROM membership_roles WHERE membership_id = ? ORDER BY role_key' . $lock);
    $stmt->execute([$membershipId]);
    return array_values(array_filter(
        array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)),
        static fn(string $role): bool => isset(HOGCARE_ROLES[$role])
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
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $db->prepare(
        "SELECT membership_id, role_key FROM membership_roles
         WHERE membership_id IN ($marks) ORDER BY membership_id, role_key"
    );
    $stmt->execute($ids);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $role = (string)$row['role_key'];
        if (isset(HOGCARE_ROLES[$role])) {
            $rolesByMembership[(int)$row['membership_id']][] = $role;
        }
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
    $roles = hogcare_membership_roles($db, (int)$membership['id']);
    // Statistik ist je Verein konfiguriert (#160), nicht statisch.
    if ($permission === HOGCARE_STATISTICS_VIEW_PERMISSION) {
        return hogcare_statistics_can_view($db, $roles, $tenantId);
    }
    foreach ($roles as $role) {
        if (hogcare_role_can($role, $permission)) {
            return true;
        }
    }
    return false;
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
    'stations.manage' => ['Stationen', 'Stationsbetrieb verwalten', 'Für den späteren Stationsbetrieb vorgesehen.'],
    'stations.admin' => ['Stationen', 'Stationen anlegen und ändern', 'Stationen anlegen, bearbeiten, deaktivieren und Kürzel ändern.'],
    'cases.view_all' => ['Fälle', 'Alle Fälle sehen', 'Alle Fälle des Vereins sehen, nicht nur eigene.'],
    'cases.view_assigned' => ['Fälle', 'Zugeordnete Fälle sehen', 'Nur Fälle sehen, die der eigenen Person zugeordnet sind.'],
    'cases.create' => ['Fälle', 'Fälle aufnehmen', 'Neue Fälle mit Aufnahme- und Funddaten anlegen.'],
    'cases.edit_master_data' => ['Fälle', 'Stammdaten und Kontaktperson bearbeiten', 'Stammdaten und Kontaktperson bestehender Fälle ändern. Nur Admin, Stationsleitung und Stationspersonal; Päppler lesen nur.'],
    'cases.assign' => ['Fälle', 'Fälle zuweisen', 'Fälle an Station, Päppler oder Tierarzt übergeben.'],
    'cases.close' => ['Fälle', 'Fälle abschließen', 'Fälle mit Abschlussart beenden.'],
    'cases.reopen' => ['Fälle', 'Fälle wieder öffnen', 'Abgeschlossene Fälle wieder öffnen. Nur Admin und Stationsleitung.'],
    'finder.view' => ['Fälle', 'Finder- und Kontaktdaten sehen', 'Personenbezogene Finder-, Kontakt- und Überbringerdaten sehen. Labor erhält diese Daten nie.'],
    'care.document' => ['Pflege und Behandlung', 'Pflege dokumentieren', 'Gewicht, Fütterung und Beobachtungen an zugeordneten Fällen eintragen.'],
    'vet.document' => ['Pflege und Behandlung', 'Tierärztlich dokumentieren', 'Diagnosen, Behandlung und Kontrollen eintragen.'],
    'medication.order' => ['Pflege und Behandlung', 'Medikation anordnen', 'Medikamente anordnen, ändern und absetzen. Päppler geben nur freigegebene Gaben.'],
    'tasks.assign' => ['Pflege und Behandlung', 'Aufgaben zuweisen', 'Aufgaben an andere Personen vergeben.'],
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
    'statistics.view' => ['Statistik und Export', 'Statistik sehen', 'Je Verein einstellbar; Standard ist Admin und Stationsleitung.'],
    'statistics.configure' => ['Statistik und Export', 'Statistik-Sichtbarkeit einstellen', 'Festlegen, welche Rollen die Statistik sehen.'],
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
 * HOGCARE_PERMISSIONS plus dynamischer Statistik-Sichtbarkeit (#160).
 * Admin erhält alle Katalog-Rechte (Matrix '*'), nur im eigenen
 * Verein. Mitgliedszahlen sind reine Aggregate aktiver Mitglieder,
 * keine Namen oder E-Mail-Adressen.
 */
function hogcare_permission_matrix_payload(PDO $db, int $tenantId): array {
    $statisticsRoles = hogcare_statistics_allowed_roles($db, $tenantId);
    $counts = array_fill_keys(array_keys(HOGCARE_ROLES), 0);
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
    foreach (array_keys(HOGCARE_ROLES) as $role) {
        $grants[$role] = [];
        foreach (array_keys(HOGCARE_PERMISSION_CATALOG) as $permission) {
            $allowed = $permission === HOGCARE_STATISTICS_VIEW_PERMISSION
                ? hogcare_statistics_roles_can([$role], $statisticsRoles)
                : hogcare_role_can($role, $permission);
            if ($allowed) { $grants[$role][] = $permission; }
        }
    }
    $roles = [];
    foreach (HOGCARE_ROLES as $key => $label) {
        $roles[] = [
            'key' => $key, 'label' => $label,
            'description' => HOGCARE_ROLE_DESCRIPTIONS[$key] ?? '',
            'memberCount' => $counts[$key],
            'permissions' => $grants[$key],
        ];
    }
    $permissions = [];
    foreach (HOGCARE_PERMISSION_CATALOG as $key => [$group, $label, $description]) {
        $allowedRoles = [];
        foreach (array_keys(HOGCARE_ROLES) as $role) {
            if (in_array($key, $grants[$role], true)) { $allowedRoles[] = $role; }
        }
        $permissions[] = [
            'key' => $key, 'group' => $group, 'label' => $label,
            'description' => $description, 'roles' => $allowedRoles,
        ];
    }
    return ['roles' => $roles, 'permissions' => $permissions];
}
