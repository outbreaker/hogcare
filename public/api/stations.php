<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/stations-lib.php';

/**
 * Stationen eines Vereins verwalten (Issue #15).
 * Lesen (GET) mit stations.view, stations.manage oder
 * stations.admin (wer umbenennen darf, muss die Liste laden
 * koennen, auch ohne stations.view); Anlegen/Kuerzel/Deaktivieren nur
 * mit stations.admin, bestehende Station umbenennen auch mit
 * stations.manage (Stationsbetrieb, Matrix #259).
 * Fremder Verein und fremde Station: 404, keine Existenzinfo.
 * Vereinsname wird nur lesend mitgegeben; Branding/Stammdaten
 * folgen getrennt (#37), damit hier nichts kollidiert.
 */
$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
if (!in_array($method, ['GET', 'POST', 'PATCH'], true)) {
    header('Allow: GET, POST, PATCH');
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
// Verein) und 403 (Mitglied ohne die nötige Berechtigung).
$stmt = $db->prepare(
    'SELECT t.id, t.name, m.id AS membership_id FROM tenant_memberships m
     JOIN tenants t ON t.id = m.tenant_id
     JOIN users u ON u.id = m.user_id
     WHERE m.user_id = ? AND m.tenant_id = ? AND m.is_active = 1 AND m.offboarded_at IS NULL AND m.offboard_label IS NULL AND u.is_active = 1 LIMIT 1'
);
$stmt->execute([$userId, $tenantId]);
$tenant = $stmt->fetch();
if (!$tenant) {
    hogcare_respond(['error' => 'Verein nicht gefunden.', 'code' => 'tenant_not_found'], 404);
}
$canStationAdmin = hogcare_can($db, $userId, $tenantId, 'stations.admin');
$canStationManage = $canStationAdmin
    || hogcare_can($db, $userId, $tenantId, 'stations.manage');
if ($method === 'GET' && !$canStationManage
    && !hogcare_can($db, $userId, $tenantId, 'stations.view')) {
    hogcare_respond([
        'error' => 'Stationen ansehen dürfen nur mit der Berechtigung „Stationen ansehen“ oder „Stationsbetrieb verwalten“.',
        'code' => 'stations_view_required',
    ], 403);
}

try {
    if ($method === 'GET') {
        hogcare_respond([
            'tenant' => ['id' => (int)$tenant['id'], 'name' => (string)$tenant['name']],
            'stations' => hogcare_stations_list($db, $tenantId),
        ]);
    }
    if ($method === 'POST') {
        if (!$canStationAdmin) {
            hogcare_respond(['error' => 'Stationen anlegen darf nur mit der Berechtigung „Stationen anlegen und ändern“.', 'code' => 'stations_admin_required'], 403);
        }
        $name = $data['name'] ?? null;
        $code = $data['code'] ?? null;
        if (!is_string($name) || !is_string($code)) {
            hogcare_respond(['error' => 'Bitte Stationsname und Stationskürzel angeben.', 'code' => 'station_invalid'], 422);
        }
        $station = hogcare_station_write($db, $tenantId, (int)$tenant['membership_id'], $userId,
            static fn(): array => hogcare_station_create($db, $tenantId, $name, $code, $userId));
        hogcare_respond(['station' => $station], 201);
    }
    // PATCH: entweder Bearbeiten (name/code) oder Aktiv-Status, nie beides.
    $stationId = $data['id'] ?? null;
    if (!is_int($stationId) || $stationId < 1) {
        hogcare_respond(['error' => 'Station nicht gefunden.', 'code' => 'station_not_found'], 404);
    }
    $hasStatus = array_key_exists('isActive', $data);
    $hasFields = array_key_exists('name', $data) || array_key_exists('code', $data);
    if ($hasStatus === $hasFields) {
        hogcare_respond(['error' => 'Ungültige Anfrage.', 'code' => 'station_invalid'], 422);
    }
    if ($hasStatus) {
        if (!$canStationAdmin) {
            hogcare_respond(['error' => 'Stationen aktivieren oder deaktivieren darf nur mit der Berechtigung „Stationen anlegen und ändern“.', 'code' => 'stations_admin_required'], 403);
        }
        if (!is_bool($data['isActive'])) {
            hogcare_respond(['error' => 'Ungültige Anfrage.', 'code' => 'station_invalid'], 422);
        }
        $station = hogcare_station_write($db, $tenantId, (int)$tenant['membership_id'], $userId,
            static fn(): array => hogcare_station_set_active($db, $tenantId, $stationId, $data['isActive'], $userId));
    } else {
        $name = $data['name'] ?? null;
        $code = $data['code'] ?? null;
        $confirm = $data['confirmCodeChange'] ?? false;
        if (!is_string($name) || !is_string($code) || !is_bool($confirm)) {
            hogcare_respond(['error' => 'Bitte Stationsname und Stationskürzel angeben.', 'code' => 'station_invalid'], 422);
        }
        $current = null;
        foreach (hogcare_stations_list($db, $tenantId) as $row) {
            if ($row['id'] === $stationId) { $current = $row; }
        }
        if ($current === null) {
            hogcare_respond(['error' => 'Station nicht gefunden.', 'code' => 'station_not_found'], 404);
        }
        $codeUnchanged = strtoupper(trim($code)) === strtoupper($current['code']);
        if (!$canStationAdmin && (!$canStationManage || !$codeUnchanged)) {
            hogcare_respond(['error' => $codeUnchanged
                ? 'Stationen umbenennen darf nur mit der Berechtigung „Stationsbetrieb verwalten“.'
                : 'Das Stationskürzel ändern darf nur mit der Berechtigung „Stationen anlegen und ändern“.', 'code' => 'stations_admin_required'], 403);
        }
        $station = hogcare_station_write($db, $tenantId, (int)$tenant['membership_id'], $userId,
            static fn(): array => hogcare_station_update($db, $tenantId, $stationId, $name, $code, $confirm, $userId),
            $canStationAdmin ? 'stations.admin' : 'stations.manage');
    }
    hogcare_respond(['station' => $station]);
} catch (HogcareStationException $e) {
    $payload = ['error' => $e->getMessage()];
    if ($e->errorCode !== '') {
        $payload['code'] = $e->errorCode;
    }
    hogcare_respond($payload, $e->status);
}
