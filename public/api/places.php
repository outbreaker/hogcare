<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/places-lib.php';

/**
 * Plaetze eines Vereins (Issue #32).
 * - Eigene Plaetze: places.view_own / places.manage_own
 *   (Stationsleitung, Stationspersonal, Innen-/Aussenpaeppler).
 * - Alle Plaetze des Vereins: places.view_all / places.manage_all
 *   (nur Stationsleitung, Admin ueber '*').
 * - Labor hat bewusst keine Platz-Rechte und erhaelt keine
 *   Platzdaten (403 ohne Daten); Mehrfachrolle Labor+Paeppler
 *   sieht Plaetze nur ueber die Paeppler-Rolle.
 * - Fremder Verein und fremder Platz: 404, keine Existenzinfo.
 * Fall-Zuweisung/Belegung ist hier nicht enthalten (#33); die
 * freie Zahl kommt automatisch aus Kapazitaet minus Belegung.
 */
$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
if (!in_array($method, ['GET', 'POST', 'PATCH', 'DELETE'], true)) {
    header('Allow: GET, POST, PATCH, DELETE');
    hogcare_respond(['error' => 'Methode nicht erlaubt.'], 405);
}

$db = hogcare_db();
$session = hogcare_require_auth($db);
$userId = (int)$session['user']['id'];

$data = [];
if ($method === 'GET') {
    $tenantId = filter_input(INPUT_GET, 'tenantId', FILTER_VALIDATE_INT);
} else {
    hogcare_require_json_request();
    hogcare_require_csrf($session);
    $data = hogcare_request_data();
    $tenantId = $data['tenantId'] ?? null;
}
if (!is_int($tenantId) || $tenantId < 1) {
    hogcare_respond(['error' => 'Bitte einen Verein auswählen.', 'code' => 'tenant_invalid'], 422);
}

// Mitgliedschaft entscheidet zwischen 404 (kein Mitglied / fremder
// Verein) und 403 (Mitglied ohne Platz-Rechte, z. B. nur Labor).
$stmt = $db->prepare(
    'SELECT t.id, t.name, m.id AS membership_id
     FROM tenant_memberships m
     JOIN tenants t ON t.id = m.tenant_id
     JOIN users u ON u.id = m.user_id
     WHERE m.user_id = ? AND m.tenant_id = ? AND m.is_active = 1 AND m.offboarded_at IS NULL AND m.offboard_label IS NULL AND u.is_active = 1 LIMIT 1'
);
$stmt->execute([$userId, $tenantId]);
$tenant = $stmt->fetch();
if (!$tenant) {
    hogcare_respond(['error' => 'Verein nicht gefunden.', 'code' => 'tenant_not_found'], 404);
}
$membershipId = (int)$tenant['membership_id'];
$viewerRoles = hogcare_membership_roles($db, $membershipId);
$permissions = hogcare_permissions_for_roles($viewerRoles);
$has = static fn(string $permission): bool =>
    in_array('*', $permissions, true) || in_array($permission, $permissions, true);
$canViewAll = $has('places.view_all');
$canManageAll = $has('places.manage_all');
$canViewOwn = $has('places.view_own');
$canViewSummary = $has('places.view_summary');
$canManageOwn = $has('places.manage_own');

$isOverview = $method === 'GET'
    && filter_input(INPUT_GET, 'overview', FILTER_VALIDATE_INT) === 1;
if ($method === 'GET' && !$canViewAll && !$canViewOwn
    && !($isOverview && $canViewSummary)) {
    hogcare_respond([
        'error' => 'Plätze sind für Ihre Rolle nicht verfügbar.',
        'code' => 'places_forbidden',
    ], 403);
}
if ($method !== 'GET' && !$canManageAll && !$canManageOwn) {
    hogcare_respond([
        'error' => 'Plätze pflegen dürfen nur Personen mit einer entsprechenden Rolle.',
        'code' => 'places_forbidden',
    ], 403);
}

try {
    if ($isOverview) {
        // Uebersicht-Aggregate (#243/#248) sind mandantenweite Summen
        // ohne Personen-/Finderdaten und brauchen places.view_summary
        // (Admin/Stationsleitung/Stationspersonal). Paeppler mit nur
        // places.view_own und Labor/Tierarzt erhalten keine Aggregate
        // (403 ohne Daten). places.view_all allein genuegt nicht als
        // Ersatz, damit die Matrix die einzige Quelle bleibt.
        if (!$canViewSummary) {
            hogcare_respond([
                'error' => 'Plätze sind für Ihre Rolle nicht verfügbar.',
                'code' => 'places_forbidden',
            ], 403);
        }
        hogcare_respond(['overviewSummary' => hogcare_places_overview_summary($db, $tenantId)]);
    }
    if ($method === 'GET') {
        $stations = $db->prepare(
            'SELECT id, name, code FROM stations WHERE tenant_id = ? AND is_active = 1 ORDER BY name'
        );
        $stations->execute([$tenantId]);
        $members = [];
        if ($canManageAll) {
            // Personenliste nur fuer die Stationsleitung, damit sie
            // Plaetze fuer andere anlegen/anpassen kann.
            $memberStmt = $db->prepare(
                'SELECT m.id, COALESCE(m.offboard_label, u.display_name) AS display_name FROM tenant_memberships m
                 JOIN users u ON u.id = m.user_id
                 WHERE m.tenant_id = ? AND m.is_active = 1 AND m.offboarded_at IS NULL AND m.offboard_label IS NULL AND u.is_active = 1
                 ORDER BY display_name, m.id'
            );
            $memberStmt->execute([$tenantId]);
            $memberRows = $memberStmt->fetchAll(PDO::FETCH_ASSOC);
            // Rollen aller Personen gebuendelt laden statt je Person
            // eine eigene Abfrage (N+1) auszufuehren.
            $rolesByMembership = hogcare_membership_roles_map(
                $db,
                array_map(static fn(array $row): int => (int)$row['id'], $memberRows)
            );
            $members = array_map(static fn(array $row): array => [
                'membershipId' => (int)$row['id'],
                'displayName' => (string)$row['display_name'],
                'roles' => $rolesByMembership[(int)$row['id']] ?? [],
            ], $memberRows);
        }
        hogcare_respond([
            'tenant' => ['id' => (int)$tenant['id'], 'name' => (string)$tenant['name']],
            'viewerMembershipId' => $membershipId,
            'canManageAll' => $canManageAll,
            'viewerRoles' => $viewerRoles,
            // Stationsuebersicht je Paeppler nur Station/Leitung/Admin,
            // nie Labor/Tierarzt/Paeppler (#184).
            'caregiverSummary' => array_intersect($viewerRoles, ['admin', 'stationsleitung', 'stationspersonal']) !== []
                ? hogcare_places_caregiver_summary($db, $tenantId) : [],
            'places' => hogcare_places_list($db, $tenantId, $membershipId, $canViewAll, $canManageOwn, $canManageAll),
            'stations' => array_map(static fn(array $row): array => [
                'id' => (int)$row['id'],
                'name' => (string)$row['name'],
                'code' => (string)$row['code'],
            ], $stations->fetchAll(PDO::FETCH_ASSOC)),
            'members' => $members,
            'purposes' => array_map(
                static fn(string $key, string $label): array => ['key' => $key, 'label' => $label],
                array_keys(HOGCARE_PLACE_PURPOSES),
                array_values(HOGCARE_PLACE_PURPOSES)
            ),
            'locations' => array_map(
                static fn(string $key, string $label): array => ['key' => $key, 'label' => $label],
                array_keys(HOGCARE_PLACE_LOCATIONS),
                array_values(HOGCARE_PLACE_LOCATIONS)
            ),
        ]);
    }
    if ($method === 'POST') {
        $place = hogcare_place_create($db, $tenantId, $membershipId, $canManageAll, $data);
        hogcare_respond(['place' => $place], 201);
    }
    $placeId = $data['id'] ?? null;
    if (!is_int($placeId) || $placeId < 1) {
        hogcare_respond(['error' => 'Platz nicht gefunden.', 'code' => 'place_not_found'], 404);
    }
    if ($method === 'PATCH') {
        $place = hogcare_place_update($db, $tenantId, $placeId, $membershipId, $canManageAll, $data);
        hogcare_respond(['place' => $place]);
    }
    // DELETE deaktiviert nur (kein hartes Loeschen, Historie bleibt).
    $place = hogcare_place_deactivate($db, $tenantId, $placeId, $membershipId, $canManageAll);
    hogcare_respond(['place' => $place]);
} catch (HogcarePlaceException $e) {
    $payload = ['error' => $e->getMessage()];
    if ($e->errorCode !== '') {
        $payload['code'] = $e->errorCode;
    }
    hogcare_respond($payload, $e->status);
}
