<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/permissions-lib.php';

/**
 * Plaetze-Grundlage (Issue #32): Innen-/Aussenplaetze mit mehreren
 * Zwecken, Notizen und Kapazitaet. Noch keine Fall-Zuweisung (#33):
 * occupied_count ist die Belegungs-Primitive, die die spaetere
 * Zuweisung in derselben Transaktion ueber hogcare_place_reserve()
 * bzw. hogcare_place_release() fortschreiben muss. So kann auch bei
 * parallelen Zuweisungen nie ueberbucht werden, auch nicht im Notfall.
 *
 * Rechte prueft der Endpunkt (places.view_own/manage_own fuer eigene
 * Plaetze, places.view_all/manage_all nur Stationsleitung, Labor hat
 * bewusst keine Platz-Rechte). Diese Lib erzwingt zusaetzlich:
 * - Vereinsgrenze: Ein Platz eines anderen Vereins ist "nicht
 *   gefunden" (404), nie ein Hinweis auf seine Existenz.
 * - Eigengrenze: Ohne manage_all ist auch ein fremder Platz im
 *   eigenen Verein 404; eigene Plaetze pflegt die Person selbst,
 *   die Stationsleitung darf alle Plaetze des Vereins anpassen.
 * - Kein hartes Loeschen: Deaktivieren erhaelt spaetere Historie.
 */

const HOGCARE_PLACE_PURPOSES = [
    'box' => 'Box',
    'gehege' => 'Gehege',
    'raum' => 'Raum',
    'intensiv' => 'Intensivplatz',
    'aussengehege' => 'Außengehege',
    'winterschlaf' => 'Winterschlafplatz',
    'auswilderung' => 'Auswilderungsplatz',
];

const HOGCARE_PLACE_LOCATIONS = [
    'innen' => 'Innenplatz',
    'aussen' => 'Außenplatz',
];

const HOGCARE_PLACE_MAX_CAPACITY = 1000;

final class HogcarePlaceException extends RuntimeException {
    public function __construct(
        string $message,
        public readonly int $status,
        public readonly string $errorCode = '',
    ) {
        parent::__construct($message);
    }
}

/**
 * Eingaben normalisieren und validieren; Rueckgabe sind Speicherwerte.
 * ownerMembershipId wird hier nur der Form nach geprueft (null =
 * Stationsplatz), die Berechtigung entscheidet create/update.
 */
function hogcare_place_validate(array $data): array {
    // Name ist persoenlich und optional (#184): leer bekommt unten
    // eine neutrale Vorbelegung aus Art/Zweck.
    $name = $data['name'] ?? '';
    if (!is_string($name)) {
        throw new HogcarePlaceException('Der Platzname ist ungültig.', 422, 'name_invalid');
    }
    $name = trim((string)preg_replace('/\s+/u', ' ', $name));
    $nameLength = mb_strlen($name);
    if ($nameLength > 160) {
        throw new HogcarePlaceException('Der Platzname darf höchstens 160 Zeichen lang sein.', 422, 'name_invalid');
    }

    $locationKind = $data['locationKind'] ?? null;
    if (!is_string($locationKind) || !isset(HOGCARE_PLACE_LOCATIONS[$locationKind])) {
        throw new HogcarePlaceException('Bitte Innenplatz oder Außenplatz auswählen.', 422, 'location_invalid');
    }

    $purposes = $data['purposes'] ?? null;
    if (!is_array($purposes) || $purposes === []) {
        throw new HogcarePlaceException('Bitte mindestens einen Zweck auswählen.', 422, 'purposes_invalid');
    }
    $selected = [];
    foreach ($purposes as $purpose) {
        if (!is_string($purpose) || !isset(HOGCARE_PLACE_PURPOSES[$purpose])) {
            throw new HogcarePlaceException('Ein ausgewählter Zweck ist unbekannt.', 422, 'purposes_invalid');
        }
        $selected[$purpose] = true;
    }
    // Kanonische Reihenfolge, Duplikate fallen weg.
    $purposes = array_values(array_filter(
        array_keys(HOGCARE_PLACE_PURPOSES),
        static fn(string $purpose): bool => isset($selected[$purpose])
    ));

    if ($name === '') {
        $name = ($locationKind === 'aussen' ? 'Außenplatz' : 'Innenplatz')
            . ' ' . (HOGCARE_PLACE_PURPOSES[$purposes[0]] ?? '');
        $name = trim($name);
    }

    $capacity = $data['capacity'] ?? null;
    if (!is_int($capacity) || $capacity < 1 || $capacity > HOGCARE_PLACE_MAX_CAPACITY) {
        throw new HogcarePlaceException(
            'Die Kapazität muss eine ganze Zahl zwischen 1 und ' . HOGCARE_PLACE_MAX_CAPACITY . ' sein.',
            422,
            'capacity_invalid'
        );
    }

    $notes = $data['notes'] ?? null;
    if ($notes !== null) {
        if (!is_string($notes)) {
            throw new HogcarePlaceException('Die Notizen sind ungültig.', 422, 'notes_invalid');
        }
        $notes = trim($notes);
        if (mb_strlen($notes) > 2000) {
            throw new HogcarePlaceException('Die Notizen dürfen höchstens 2000 Zeichen lang sein.', 422, 'notes_invalid');
        }
        if ($notes === '') {
            $notes = null;
        }
    }

    $stationId = $data['stationId'] ?? null;
    if (!is_int($stationId) || $stationId < 1) {
        throw new HogcarePlaceException('Bitte eine Station auswählen.', 422, 'station_invalid');
    }

    $hasOwner = array_key_exists('ownerMembershipId', $data);
    $ownerMembershipId = $hasOwner ? $data['ownerMembershipId'] : null;
    if ($hasOwner && $ownerMembershipId !== null
        && (!is_int($ownerMembershipId) || $ownerMembershipId < 1)) {
        throw new HogcarePlaceException('Die ausgewählte Person ist ungültig.', 422, 'owner_invalid');
    }

    $isActive = $data['isActive'] ?? true;
    if (!is_bool($isActive)) {
        throw new HogcarePlaceException('Ungültige Anfrage.', 422, 'place_invalid');
    }

    return [
        'name' => $name,
        'locationKind' => $locationKind,
        'purposes' => $purposes,
        'capacity' => $capacity,
        'notes' => $notes,
        'stationId' => $stationId,
        'hasOwner' => $hasOwner,
        'ownerMembershipId' => $ownerMembershipId,
        'isActive' => $isActive,
    ];
}

/**
 * Rollenabhaengige Art/Zweck-Regeln (#184). Stationsplaetze (ohne
 * Person) und persoenliche Plaetze ohne Paeppler-Rolle behalten alle
 * Zwecke. Persoenliche Paeppler-Plaetze: Innen nur Box/Gehege,
 * Aussen Gehege plus optional Auswilderung/Winterschlaf. Legacy-Bestand wird in
 * hogcare_place_update unveraendert toleriert.
 */
function hogcare_place_assert_role_combination(array $ownerRoles, ?int $ownerMembershipId, string $locationKind, array $purposes): void {
    if ($ownerMembershipId === null) return;
    $innen = in_array('innenpaeppler', $ownerRoles, true);
    $aussen = in_array('aussenpaeppler', $ownerRoles, true);
    if (!$innen && !$aussen) return;
    if ($locationKind === 'innen') {
        if (!$innen) throw new HogcarePlaceException('Für diese Person ist nur ein Außenplatz möglich.', 422, 'place_kind_forbidden');
        if (array_diff($purposes, ['box', 'gehege']) !== []) {
            throw new HogcarePlaceException('Bei einem Innenplatz sind nur Box oder Gehege möglich.', 422, 'place_purpose_forbidden');
        }
    } else {
        if (!$aussen) throw new HogcarePlaceException('Für diese Person ist nur ein Innenplatz möglich.', 422, 'place_kind_forbidden');
        if (!in_array('gehege', $purposes, true) || array_diff($purposes, ['gehege', 'auswilderung', 'winterschlaf']) !== []) {
            throw new HogcarePlaceException('Bei einem Außenplatz ist Gehege Standard, optional mit Auswilderung oder Winterschlaf.', 422, 'place_purpose_forbidden');
        }
    }
}

function hogcare_place_owner_roles(PDO $db, ?int $ownerMembershipId): array {
    return $ownerMembershipId === null ? [] : hogcare_membership_roles($db, $ownerMembershipId);
}

/** Uebersicht je Paeppler fuer Station/Leitung (#184), nur aktive Plaetze. */
function hogcare_places_caregiver_summary(PDO $db, int $tenantId): array {
    $stmt = $db->prepare(
        "SELECT m.id, COALESCE(m.offboard_label, u.display_name) AS display_name,
                GROUP_CONCAT(DISTINCT mr.role_key) AS roles
         FROM tenant_memberships m
         JOIN users u ON u.id = m.user_id
         JOIN membership_roles mr ON mr.membership_id = m.id
           AND mr.role_key IN ('innenpaeppler','aussenpaeppler')
         WHERE m.tenant_id = ? AND m.is_active = 1 AND m.offboarded_at IS NULL
           AND m.offboard_label IS NULL AND u.is_active = 1
         GROUP BY m.id, display_name ORDER BY display_name, m.id"
    );
    $stmt->execute([$tenantId]);
    $summary = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $empty = ['places' => 0, 'capacity' => 0, 'occupied' => 0, 'free' => 0];
        $summary[(int)$row['id']] = [
            'membershipId' => (int)$row['id'],
            'displayName' => (string)$row['display_name'],
            'roles' => explode(',', (string)$row['roles']),
            'innen' => $empty, 'aussen' => $empty,
        ];
    }
    if ($summary === []) return [];
    $stmt = $db->prepare(
        "SELECT owner_membership_id, location_kind, COUNT(*) AS places,
                SUM(capacity) AS capacity, SUM(occupied_count) AS occupied
         FROM places WHERE tenant_id = ? AND is_active = 1 AND owner_membership_id IS NOT NULL
         GROUP BY owner_membership_id, location_kind"
    );
    $stmt->execute([$tenantId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $id = (int)$row['owner_membership_id']; $kind = (string)$row['location_kind'];
        if (!isset($summary[$id][$kind])) continue;
        $capacity = (int)$row['capacity']; $occupied = (int)$row['occupied'];
        $summary[$id][$kind] = ['places' => (int)$row['places'], 'capacity' => $capacity,
            'occupied' => $occupied, 'free' => max(0, $capacity - $occupied)];
    }
    return array_values($summary);
}

/** Zusammengefasste Platz-Zahlen fuer die Uebersicht (#243), nur
 * Aggregate ohne Personen-/Finderdaten: Innen-/Aussenpaeppler-
 * Plaetze (aktive Plaetze aktiver Personen mit passender
 * Paeppler-Rolle an aktiver Station) und Stationsplaetze (ohne
 * Person, aktive Station). Persoenliche Plaetze ohne passende
 * Rolle (z. B. eigene Plaetze von Admin/Stationsleitung/
 * Stationspersonal ohne Paeppler-Rolle oder Altbestand mit
 * unpassender Art) zaehlen in keiner Kategorie. Deaktivierte
 * Plaetze sowie Plaetze inaktiver Personen/Stationen zaehlen
 * nicht (auch nicht als belegt); belegt ist die transaktions-
 * sicher aus aktiven Zuweisungen fortgeschriebene occupied_count.
 * Rechte prueft der Endpunkt (nur places.view_summary,
 * Admin/Stationsleitung/Stationspersonal). */
function hogcare_places_overview_summary(PDO $db, int $tenantId): array {
    $empty = ['places' => 0, 'capacity' => 0, 'occupied' => 0, 'free' => 0];
    $summary = ['innen' => $empty, 'aussen' => $empty, 'station' => $empty];
    $stmt = $db->prepare(
        "SELECT CASE WHEN p.owner_membership_id IS NULL THEN 'station'
                     ELSE p.location_kind END AS category,
                COUNT(p.id) AS places, SUM(p.capacity) AS capacity,
                SUM(p.occupied_count) AS occupied
         FROM places p
         JOIN stations s ON s.id = p.station_id AND s.tenant_id = p.tenant_id
           AND s.is_active = 1
         LEFT JOIN tenant_memberships om
           ON om.id = p.owner_membership_id AND om.tenant_id = p.tenant_id
           AND om.is_active = 1 AND om.offboarded_at IS NULL
           AND om.offboard_label IS NULL
         LEFT JOIN users u ON u.id = om.user_id AND u.is_active = 1
         LEFT JOIN membership_roles mr
           ON mr.membership_id = om.id
           AND mr.role_key = CASE WHEN p.location_kind = 'innen'
                                  THEN 'innenpaeppler'
                                  ELSE 'aussenpaeppler' END
         WHERE p.tenant_id = ? AND p.is_active = 1
           AND (p.owner_membership_id IS NULL
             OR (om.id IS NOT NULL AND u.id IS NOT NULL
                 AND mr.membership_id IS NOT NULL))
         GROUP BY category"
    );
    $stmt->execute([$tenantId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $category = (string)$row['category'];
        if (!isset($summary[$category])) continue;
        $capacity = (int)$row['capacity']; $occupied = (int)$row['occupied'];
        $summary[$category] = ['places' => (int)$row['places'], 'capacity' => $capacity,
            'occupied' => $occupied, 'free' => max(0, $capacity - $occupied)];
    }
    return $summary;
}

function hogcare_place_payload(array $row, array $purposes, bool $canEdit, array $ownerTeams = []): array {
    $capacity = (int)$row['capacity'];
    $occupied = (int)$row['occupied_count'];
    return [
        'id' => (int)$row['id'],
        'name' => (string)$row['name'],
        'locationKind' => (string)$row['location_kind'],
        'locationLabel' => HOGCARE_PLACE_LOCATIONS[(string)$row['location_kind']] ?? 'Platz',
        'purposes' => $purposes,
        'purposeLabels' => array_map(
            static fn(string $purpose): string => HOGCARE_PLACE_PURPOSES[$purpose] ?? 'Weiterer Zweck',
            $purposes
        ),
        'notes' => $row['notes'] === null ? null : (string)$row['notes'],
        'capacity' => $capacity,
        'occupied' => $occupied,
        // Freie Zahl immer automatisch aus Kapazitaet minus Belegung.
        'free' => max(0, $capacity - $occupied),
        'isActive' => (int)$row['is_active'] === 1,
        'stationId' => (int)$row['station_id'],
        'stationName' => isset($row['station_name']) ? (string)$row['station_name'] : null,
        'ownerMembershipId' => $row['owner_membership_id'] === null ? null : (int)$row['owner_membership_id'],
        'ownerName' => isset($row['owner_name']) && $row['owner_name'] !== null
            ? (string)$row['owner_name'] : null,
        'canEdit' => $canEdit,
        'ownerTeams' => $ownerTeams,
    ];
}

function hogcare_place_purposes_for(PDO $db, int $tenantId, array $placeIds): array {
    if ($placeIds === []) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($placeIds), '?'));
    $stmt = $db->prepare(
        "SELECT place_id, purpose FROM place_purposes
         WHERE tenant_id = ? AND place_id IN ($placeholders)"
    );
    $stmt->execute(array_merge([$tenantId], $placeIds));
    $byPlace = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $byPlace[(int)$row['place_id']][(string)$row['purpose']] = true;
    }
    foreach ($byPlace as $placeId => $selected) {
        $byPlace[$placeId] = array_values(array_filter(
            array_keys(HOGCARE_PLACE_PURPOSES),
            static fn(string $purpose): bool => isset($selected[$purpose])
        ));
    }
    return $byPlace;
}

const HOGCARE_PLACE_SELECT =
    'SELECT p.*, s.name AS station_name, COALESCE(om.offboard_label, u.display_name) AS owner_name
     FROM places p
     JOIN stations s ON s.id = p.station_id AND s.tenant_id = p.tenant_id
     LEFT JOIN tenant_memberships om
       ON om.id = p.owner_membership_id AND om.tenant_id = p.tenant_id
     LEFT JOIN users u ON u.id = om.user_id';

/** Platz vereinsgebunden laden; fremder Verein = 404. */
function hogcare_place_find(PDO $db, int $tenantId, int $placeId, bool $forUpdate = false): array {
    // FOR UPDATE nur auf der places-Zeile: Joins wuerden sonst auch
    // Station/Mitgliedschaft sperren. MySQL erlaubt FOR UPDATE OF p.
    $lock = $forUpdate && $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
        ? ' FOR UPDATE OF p' : '';
    $stmt = $db->prepare(HOGCARE_PLACE_SELECT . ' WHERE p.id = ? AND p.tenant_id = ?' . $lock);
    $stmt->execute([$placeId, $tenantId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new HogcarePlaceException('Platz nicht gefunden.', 404, 'place_not_found');
    }
    return $row;
}

/**
 * Eigengrenze: Ohne manage_all sieht und aendert eine Person nur
 * eigene Plaetze. Fremde Plaetze (auch Stationsplaetze) sind 404,
 * damit keine Existenzinfo abfliesst.
 */
function hogcare_place_assert_access(array $row, int $viewerMembershipId, bool $canManageAll): void {
    if ($canManageAll) {
        return;
    }
    if ($row['owner_membership_id'] === null
        || (int)$row['owner_membership_id'] !== $viewerMembershipId) {
        throw new HogcarePlaceException('Platz nicht gefunden.', 404, 'place_not_found');
    }
}

function hogcare_place_can_edit(array $row, int $viewerMembershipId, bool $canManageAll, bool $canManageOwn): bool {
    if ($canManageAll) {
        return true;
    }
    return $canManageOwn
        && $row['owner_membership_id'] !== null
        && (int)$row['owner_membership_id'] === $viewerMembershipId;
}

function hogcare_place_get(
    PDO $db,
    int $tenantId,
    int $placeId,
    int $viewerMembershipId,
    bool $canManageAll,
    bool $canManageOwn = true,
): array {
    $row = hogcare_place_find($db, $tenantId, $placeId);
    hogcare_place_assert_access($row, $viewerMembershipId, $canManageAll);
    $purposes = hogcare_place_purposes_for($db, $tenantId, [$placeId]);
    return hogcare_place_payload(
        $row,
        $purposes[$placeId] ?? [],
        hogcare_place_can_edit($row, $viewerMembershipId, $canManageAll, $canManageOwn)
    );
}

/**
 * Liste: Stationsleitung (canManageAll) sieht alle Plaetze des
 * Vereins, alle anderen nur ihre eigenen.
 */
function hogcare_places_list(
    PDO $db,
    int $tenantId,
    int $viewerMembershipId,
    bool $canViewAll,
    bool $canManageOwn = true,
    bool $canManageAll = false,
): array {
    $sql = HOGCARE_PLACE_SELECT . ' WHERE p.tenant_id = ?';
    $params = [$tenantId];
    if (!$canViewAll) {
        $sql .= ' AND p.owner_membership_id = ?';
        $params[] = $viewerMembershipId;
    }
    $sql .= ' ORDER BY p.is_active DESC, p.location_kind, p.name, p.id';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $purposes = hogcare_place_purposes_for(
        $db,
        $tenantId,
        array_map(static fn(array $row): int => (int)$row['id'], $rows)
    );
    // Aktive Teams der Platzbesitzer fuer den Team-Filter (#166); die
    // Liste enthaelt ohnehin nur eigene oder (view_all) alle Plaetze.
    $ownerTeams = [];
    $ownerIds = array_values(array_unique(array_filter(array_map(
        static fn(array $row): ?int => $row['owner_membership_id'] === null
            ? null : (int)$row['owner_membership_id'],
        $rows
    ))));
    $teamsExist = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? (int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'teams'")->fetchColumn() > 0
        : (int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'teams'")->fetchColumn() > 0;
    if ($ownerIds !== [] && $teamsExist) {
        $placeholders = implode(',', array_fill(0, count($ownerIds), '?'));
        $teamStmt = $db->prepare(
            "SELECT tm.membership_id, t.id, t.name FROM team_members tm
             JOIN teams t ON t.id = tm.team_id AND t.tenant_id = tm.tenant_id AND t.is_active = 1
             WHERE tm.tenant_id = ? AND tm.membership_id IN ($placeholders)
             ORDER BY t.name, t.id"
        );
        $teamStmt->execute(array_merge([$tenantId], $ownerIds));
        foreach ($teamStmt->fetchAll(PDO::FETCH_ASSOC) as $teamRow) {
            $ownerTeams[(int)$teamRow['membership_id']][] = [
                'id' => (int)$teamRow['id'], 'name' => (string)$teamRow['name'],
            ];
        }
    }
    return array_map(
        static fn(array $row): array => hogcare_place_payload(
            $row,
            $purposes[(int)$row['id']] ?? [],
            hogcare_place_can_edit($row, $viewerMembershipId, $canManageAll, $canManageOwn),
            $row['owner_membership_id'] === null
                ? [] : ($ownerTeams[(int)$row['owner_membership_id']] ?? [])
        ),
        $rows
    );
}

function hogcare_place_assert_station(
    PDO $db,
    int $tenantId,
    int $stationId,
    ?int $existingStationId = null,
): void {
    // Neue Plaetze und Stationswechsel nur an aktive Stationen (wie
    // Fallaufnahme #22). Ein historischer Platz an inzwischen
    // deaktivierter Station bleibt bearbeitbar, solange die Station
    // nicht gewechselt wird. FOR UPDATE serialisiert gegen parallele
    // Deaktivierung der Station.
    $lock = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $stmt = $db->prepare(
        'SELECT is_active FROM stations WHERE id = ? AND tenant_id = ?' . $lock
    );
    $stmt->execute([$stationId, $tenantId]);
    $isActive = $stmt->fetchColumn();
    if ($isActive === false
        || ((int)$isActive !== 1 && $stationId !== $existingStationId)) {
        throw new HogcarePlaceException(
            'Bitte eine aktive Station dieses Vereins auswählen.',
            422,
            'station_invalid'
        );
    }
}

function hogcare_place_assert_owner(PDO $db, int $tenantId, ?int $ownerMembershipId): void {
    if ($ownerMembershipId === null) {
        return;
    }
    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM tenant_memberships m
         JOIN users u ON u.id = m.user_id
         WHERE m.id = ? AND m.tenant_id = ? AND m.is_active = 1 AND m.offboarded_at IS NULL AND m.offboard_label IS NULL AND u.is_active = 1'
    );
    $stmt->execute([$ownerMembershipId, $tenantId]);
    if ((int)$stmt->fetchColumn() === 0) {
        throw new HogcarePlaceException(
            'Die ausgewählte Person gehört nicht zu diesem Verein.',
            422,
            'owner_invalid'
        );
    }
}

function hogcare_place_write_purposes(PDO $db, int $tenantId, int $placeId, array $purposes): void {
    $db->prepare('DELETE FROM place_purposes WHERE tenant_id = ? AND place_id = ?')
        ->execute([$tenantId, $placeId]);
    $insert = $db->prepare(
        'INSERT INTO place_purposes (tenant_id, place_id, purpose) VALUES (?, ?, ?)'
    );
    foreach ($purposes as $purpose) {
        $insert->execute([$tenantId, $placeId, $purpose]);
    }
}

function hogcare_place_write_actor(PDO $db, int $tenantId, int $membershipId): bool {
    $actor = hogcare_write_actor($db, $tenantId, $membershipId);
    $permissions = $actor['permissions'] ?? [];
    $all = in_array('*', $permissions, true) || in_array('places.manage_all', $permissions, true);
    if ($actor === null || (!$all && !in_array('places.manage_own', $permissions, true))) {
        throw new HogcarePlaceException('Sie dürfen keine Plätze pflegen.', 403, 'place_forbidden');
    }
    return $all;
}

/** Actor-User-ID zur Mitgliedschaft fuer das Audit-Log (nur ID). */
function hogcare_place_actor_user_id(PDO $db, int $tenantId, int $membershipId): ?int {
    $stmt = $db->prepare('SELECT user_id FROM tenant_memberships WHERE tenant_id = ? AND id = ?');
    $stmt->execute([$tenantId, $membershipId]);
    $userId = $stmt->fetchColumn();
    return $userId === false ? null : (int)$userId;
}

function hogcare_place_create(
    PDO $db,
    int $tenantId,
    int $viewerMembershipId,
    bool $canManageAll,
    array $data,
): array {
    $values = hogcare_place_validate($data);
    if (!$values['hasOwner']) {
        // Ohne Angabe: eigener Platz der anlegenden Person.
        $ownerMembershipId = $viewerMembershipId;
    } elseif (!$canManageAll && $values['ownerMembershipId'] !== $viewerMembershipId) {
        throw new HogcarePlaceException(
            'Sie können nur eigene Plätze anlegen. Stationsplätze und Plätze anderer Personen pflegt die Stationsleitung.',
            403,
            'place_owner_forbidden'
        );
    } else {
        $ownerMembershipId = $values['ownerMembershipId'];
    }

    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) { $db->beginTransaction(); }
    try {
        $canManageAll = hogcare_place_write_actor($db, $tenantId, $viewerMembershipId);
        if (!$canManageAll && $ownerMembershipId !== $viewerMembershipId) {
            throw new HogcarePlaceException('Sie können nur eigene Plätze anlegen.', 403, 'place_owner_forbidden');
        }
        hogcare_place_assert_station($db, $tenantId, $values['stationId']);
        hogcare_place_assert_owner($db, $tenantId, $ownerMembershipId);
        hogcare_place_assert_role_combination(
            hogcare_place_owner_roles($db, $ownerMembershipId), $ownerMembershipId,
            $values['locationKind'], $values['purposes']);
        $db->prepare(
            'INSERT INTO places
               (tenant_id, station_id, owner_membership_id, created_by_membership_id,
                name, location_kind, notes, capacity, occupied_count, is_active)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?)'
        )->execute([
            $tenantId,
            $values['stationId'],
            $ownerMembershipId,
            $viewerMembershipId,
            $values['name'],
            $values['locationKind'],
            $values['notes'],
            $values['capacity'],
            $values['isActive'] ? 1 : 0,
        ]);
        $placeId = (int)$db->lastInsertId();
        hogcare_place_write_purposes($db, $tenantId, $placeId, $values['purposes']);
        // Nur IDs und Innen/Aussen-Code, kein Platzname/Notizen.
        hogcare_audit_log($db, $tenantId,
            hogcare_place_actor_user_id($db, $tenantId, $viewerMembershipId),
            'place.created', 'place', $placeId,
            ['place_id' => $placeId, 'station_id' => $values['stationId'],
             'owner_membership_id' => $ownerMembershipId, 'kind' => $values['locationKind']]);
        $place = hogcare_place_get($db, $tenantId, $placeId, $viewerMembershipId, $canManageAll);
        if ($ownTransaction) { $db->commit(); }
        return $place;
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}

function hogcare_place_update(
    PDO $db,
    int $tenantId,
    int $placeId,
    int $viewerMembershipId,
    bool $canManageAll,
    array $data,
): array {
    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) { $db->beginTransaction(); }
    try {
        $canManageAll = hogcare_place_write_actor($db, $tenantId, $viewerMembershipId);
        // Ziel zuerst laden und autorisieren: Fremde/nicht vorhandene
        // Plaetze bleiben auch bei ungueltiger Payload 404 statt 422.
        // Zeilensperre: Kapazitaets-/Belegungspruefung und Update sind
        // atomar gegen parallele Reservierungen der spaeteren Zuweisung.
        $existing = hogcare_place_find($db, $tenantId, $placeId, true);
        hogcare_place_assert_access($existing, $viewerMembershipId, $canManageAll);
        $values = hogcare_place_validate($data);

        $ownerMembershipId = $existing['owner_membership_id'] === null
            ? null : (int)$existing['owner_membership_id'];
        if ($values['hasOwner'] && $values['ownerMembershipId'] !== $ownerMembershipId) {
            if (!$canManageAll) {
                throw new HogcarePlaceException(
                    'Nur die Stationsleitung kann einen Platz einer anderen Person zuordnen.',
                    403,
                    'place_owner_forbidden'
                );
            }
            $ownerMembershipId = $values['ownerMembershipId'];
        }

        if ($values['capacity'] < (int)$existing['occupied_count']) {
            throw new HogcarePlaceException(
                'Die Kapazität kann nicht kleiner sein als die aktuelle Belegung ('
                    . (int)$existing['occupied_count'] . ').',
                409,
                'capacity_below_occupied'
            );
        }
        // Belegter Platz (Fallzuweisung #18/#33): Eigentuemer, Station
        // und Innen/Aussen duerfen sich nicht unter einem aktiven Fall
        // aendern, sonst passen Zuweisung, Phase und Platz nicht mehr
        // zusammen. Erst Zuweisung beenden, dann Platz aendern.
        if ((int)$existing['occupied_count'] > 0
            && ($ownerMembershipId !== ($existing['owner_membership_id'] === null
                    ? null : (int)$existing['owner_membership_id'])
                || $values['stationId'] !== (int)$existing['station_id']
                || $values['locationKind'] !== (string)$existing['location_kind'])) {
            throw new HogcarePlaceException(
                'Dieser Platz ist noch belegt. Person, Station und Innen/Außen können erst nach Ende der Zuweisung geändert werden.',
                409,
                'place_occupied'
            );
        }
        if (!$values['isActive'] && (int)$existing['occupied_count'] > 0) {
            throw new HogcarePlaceException(
                'Dieser Platz ist noch belegt und kann nicht deaktiviert werden.',
                409,
                'place_occupied'
            );
        }

        hogcare_place_assert_station(
            $db, $tenantId, $values['stationId'], (int)$existing['station_id']
        );
        hogcare_place_assert_owner($db, $tenantId, $ownerMembershipId);
        $existingPurposes = hogcare_place_purposes_for($db, $tenantId, [$placeId])[$placeId] ?? [];
        $legacyUnchanged = $values['locationKind'] === (string)$existing['location_kind']
            && $values['purposes'] === $existingPurposes
            && $ownerMembershipId === ($existing['owner_membership_id'] === null ? null : (int)$existing['owner_membership_id']);
        if (!$legacyUnchanged) {
            hogcare_place_assert_role_combination(
                hogcare_place_owner_roles($db, $ownerMembershipId), $ownerMembershipId,
                $values['locationKind'], $values['purposes']);
        }
        $db->prepare(
            'UPDATE places
             SET station_id = ?, owner_membership_id = ?, name = ?,
                 location_kind = ?, notes = ?, capacity = ?, is_active = ?,
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = ? AND tenant_id = ?'
        )->execute([
            $values['stationId'],
            $ownerMembershipId,
            $values['name'],
            $values['locationKind'],
            $values['notes'],
            $values['capacity'],
            $values['isActive'] ? 1 : 0,
            $placeId,
            $tenantId,
        ]);
        hogcare_place_write_purposes($db, $tenantId, $placeId, $values['purposes']);
        hogcare_audit_log($db, $tenantId,
            hogcare_place_actor_user_id($db, $tenantId, $viewerMembershipId),
            'place.updated', 'place', $placeId,
            ['place_id' => $placeId, 'station_id' => $values['stationId'],
             'owner_membership_id' => $ownerMembershipId, 'kind' => $values['locationKind'],
             'status' => $values['isActive'] ? 'active' : 'inactive']);
        $place = hogcare_place_get($db, $tenantId, $placeId, $viewerMembershipId, $canManageAll);
        if ($ownTransaction) { $db->commit(); }
        return $place;
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}

/** Deaktivieren statt Loeschen; belegte Plaetze bleiben aktiv. */
function hogcare_place_deactivate(
    PDO $db,
    int $tenantId,
    int $placeId,
    int $viewerMembershipId,
    bool $canManageAll,
): array {
    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) { $db->beginTransaction(); }
    try {
        $canManageAll = hogcare_place_write_actor($db, $tenantId, $viewerMembershipId);
        $existing = hogcare_place_find($db, $tenantId, $placeId, true);
        hogcare_place_assert_access($existing, $viewerMembershipId, $canManageAll);
        if ((int)$existing['occupied_count'] > 0) {
            throw new HogcarePlaceException(
                'Dieser Platz ist noch belegt und kann nicht deaktiviert werden.',
                409,
                'place_occupied'
            );
        }
        $db->prepare(
            'UPDATE places SET is_active = 0, updated_at = CURRENT_TIMESTAMP
             WHERE id = ? AND tenant_id = ?'
        )->execute([$placeId, $tenantId]);
        hogcare_audit_log($db, $tenantId,
            hogcare_place_actor_user_id($db, $tenantId, $viewerMembershipId),
            'place.deactivated', 'place', $placeId,
            ['place_id' => $placeId, 'station_id' => (int)$existing['station_id'],
             'status' => 'inactive']);
        $place = hogcare_place_get($db, $tenantId, $placeId, $viewerMembershipId, $canManageAll);
        if ($ownTransaction) { $db->commit(); }
        return $place;
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}

/**
 * Belegung transaktionssicher erhoehen (Primitive fuer #33).
 * Laeuft der Aufrufer bereits in einer Transaktion (Zuweisung),
 * gehoert Commit/Rollback ihm und die Zeilensperre bleibt bis dahin
 * bestehen; sonst oeffnet diese Funktion eine eigene Transaktion.
 * Ueberbuchung ist ausgeschlossen: Bei voller Kapazitaet 409,
 * kein Teilzustand.
 */
function hogcare_place_reserve(PDO $db, int $tenantId, int $placeId, int $count = 1): array {
    if ($count < 1) {
        throw new HogcarePlaceException('Ungültige Anzahl.', 422, 'place_count_invalid');
    }
    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) { $db->beginTransaction(); }
    try {
        $existing = hogcare_place_find($db, $tenantId, $placeId, true);
        if ((int)$existing['is_active'] !== 1) {
            throw new HogcarePlaceException(
                'Dieser Platz ist deaktiviert und kann nicht belegt werden.',
                409,
                'place_inactive'
            );
        }
        if ((int)$existing['occupied_count'] + $count > (int)$existing['capacity']) {
            throw new HogcarePlaceException(
                'Dieser Platz ist bereits voll belegt. Eine Überbuchung ist nicht möglich.',
                409,
                'place_full'
            );
        }
        // Bedingtes Update als atomares Netz zusaetzlich zur
        // Zeilensperre: Selbst ohne wirksamen Lock (z. B. SQLite in
        // Tests) kann die Belegung die Kapazitaet nie ueberschreiten.
        $update = $db->prepare(
            'UPDATE places SET occupied_count = occupied_count + ?,
                    updated_at = CURRENT_TIMESTAMP
             WHERE id = ? AND tenant_id = ? AND is_active = 1
               AND occupied_count + ? <= capacity'
        );
        $update->execute([$count, $placeId, $tenantId, $count]);
        if ($update->rowCount() !== 1) {
            throw new HogcarePlaceException(
                'Dieser Platz ist bereits voll belegt. Eine Überbuchung ist nicht möglich.',
                409,
                'place_full'
            );
        }
        $place = hogcare_place_get($db, $tenantId, $placeId, 0, true);
        if ($ownTransaction) { $db->commit(); }
        return $place;
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}

/** Belegung transaktionssicher freigeben (Gegenstueck zu reserve). */
function hogcare_place_release(PDO $db, int $tenantId, int $placeId, int $count = 1): array {
    if ($count < 1) {
        throw new HogcarePlaceException('Ungültige Anzahl.', 422, 'place_count_invalid');
    }
    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) { $db->beginTransaction(); }
    try {
        $existing = hogcare_place_find($db, $tenantId, $placeId, true);
        if ((int)$existing['occupied_count'] - $count < 0) {
            throw new HogcarePlaceException(
                'Auf diesem Platz sind nicht so viele Plätze belegt.',
                409,
                'place_release_invalid'
            );
        }
        $update = $db->prepare(
            'UPDATE places SET occupied_count = occupied_count - ?,
                    updated_at = CURRENT_TIMESTAMP
             WHERE id = ? AND tenant_id = ? AND occupied_count >= ?'
        );
        $update->execute([$count, $placeId, $tenantId, $count]);
        if ($update->rowCount() !== 1) {
            throw new HogcarePlaceException(
                'Auf diesem Platz sind nicht so viele Plätze belegt.',
                409,
                'place_release_invalid'
            );
        }
        $place = hogcare_place_get($db, $tenantId, $placeId, 0, true);
        if ($ownTransaction) { $db->commit(); }
        return $place;
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}
