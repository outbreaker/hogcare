<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/shifts-lib.php';

$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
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

$stmt = $db->prepare(
    'SELECT m.id AS membership_id
     FROM tenant_memberships m
     JOIN users u ON u.id = m.user_id
     WHERE m.user_id = ? AND m.tenant_id = ? AND m.is_active = 1 AND m.offboarded_at IS NULL AND m.offboard_label IS NULL AND u.is_active = 1 LIMIT 1'
);
$stmt->execute([$userId, $tenantId]);
$membership = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$membership) {
    hogcare_respond(['error' => 'Verein nicht gefunden.', 'code' => 'tenant_not_found'], 404);
}
$membershipId = (int)$membership['membership_id'];
$roles = hogcare_membership_roles($db, $membershipId);
if (!hogcare_shift_roles_can($roles, 'shifts.view')
    && !hogcare_shift_roles_can($roles, 'shifts.manage')
    && !hogcare_shift_roles_can($roles, 'shifts.assign')
    && !hogcare_shift_roles_can($roles, 'shifts.participate')
    && !hogcare_shift_roles_can($roles, 'shifts.demand')) {
    hogcare_respond(['error' => 'Der Schichtkalender ist für Ihre Rolle nicht verfügbar.', 'code' => 'shifts_forbidden'], 403);
}

try {
    if ($method === 'GET') {
        $stationId = filter_input(INPUT_GET, 'stationId', FILTER_VALIDATE_INT);
        if ($stationId === false) {
            hogcare_respond(['error' => 'Ungültige Station.', 'code' => 'station_invalid'], 422);
        }
        if ($stationId !== null) {
            if (!is_int($stationId) || $stationId < 1
                || !hogcare_shift_station_exists($db, $tenantId, $stationId, false)) {
                hogcare_respond(['error' => 'Station nicht gefunden.', 'code' => 'station_not_found'], 404);
            }
        } else {
            $stationId = null;
        }
        // Optionales sichtbares Fenster des Wochenkalenders (#178).
        $fromDate = filter_input(INPUT_GET, 'from', FILTER_UNSAFE_RAW);
        $toDate = filter_input(INPUT_GET, 'to', FILTER_UNSAFE_RAW);
        foreach ([$fromDate, $toDate] as $bound) {
            if ($bound !== null && (!is_string($bound)
                || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $bound)
                || !checkdate((int)substr($bound, 5, 2), (int)substr($bound, 8, 2), (int)substr($bound, 0, 4)))) {
                hogcare_respond(['error' => 'Ungültiger Zeitraum.', 'code' => 'date_invalid'], 422);
            }
        }
        // Nur beide Grenzen zusammen: eine einzelne Grenze liesse das
        // Fenster zur anderen Seite unbegrenzt (gesamte Historie bzw.
        // Zukunft inkl. Teilnehmenden-Namen in einer Antwort).
        if (($fromDate === null) !== ($toDate === null)) {
            hogcare_respond(['error' => 'Ungültiger Zeitraum.', 'code' => 'date_invalid'], 422);
        }
        if ($fromDate !== null && $toDate !== null
            && ($fromDate > $toDate
                || (new DateTimeImmutable($fromDate))->diff(new DateTimeImmutable($toDate))->days > 62)) {
            hogcare_respond(['error' => 'Ungültiger Zeitraum.', 'code' => 'date_invalid'], 422);
        }
        $stations = $db->prepare(
            'SELECT id, name FROM stations WHERE tenant_id = ? AND is_active = 1 ORDER BY name'
        );
        $stations->execute([$tenantId]);
        $result = hogcare_shift_list($db, $tenantId, $membershipId, $roles, $stationId, $fromDate, $toDate);
        hogcare_respond([
            'viewerMembershipId' => $membershipId,
            'stations' => array_map(static fn(array $row): array => [
                'id' => (int)$row['id'],
                'name' => (string)$row['name'],
            ], $stations->fetchAll(PDO::FETCH_ASSOC)),
            ...$result,
        ]);
    }

    $action = $data['action'] ?? null;
    if (in_array($action, ['create', 'update', 'deactivate', 'reactivate'], true)
        && !hogcare_shift_roles_can($roles, 'shifts.manage')) {
        throw new HogcareShiftException('Nur Admin, Stationsleitung und Stationspersonal dürfen Schichten verwalten.', 403, 'manage_forbidden');
    }
    if (in_array($action, ['assign', 'remove'], true)
        && !hogcare_shift_roles_can($roles, 'shifts.assign')) {
        throw new HogcareShiftException('Nur Admin, Stationsleitung und Stationspersonal dürfen eine Person eintragen oder entfernen.', 403, 'assign_forbidden');
    }
    if (in_array($action, ['join', 'leave'], true)
        && !hogcare_shift_roles_can($roles, 'shifts.participate')) {
        throw new HogcareShiftException('Nur Stationsleitung und Stationspersonal können sich eintragen.', 403, 'participate_forbidden');
    }
    // Bedarf (#211) nur Admin/Stationsleitung; die Lib prueft die
    // Permission in der Schreibtransaktion erneut (Rollen-Snapshot
    // des Requests allein autorisiert nie).
    if (in_array($action, ['demandTemplateSave', 'demandTemplateDelete', 'demandOverrideSave', 'demandOverrideReset'], true)
        && !hogcare_shift_roles_can($roles, 'shifts.demand')) {
        throw new HogcareShiftException('Nur Admin und Stationsleitung dürfen den Bedarf festlegen.', 403, 'demand_forbidden');
    }
    if ($action === 'join' && (!is_int($data['slotId'] ?? null) || $data['slotId'] < 1)) {
        throw new HogcareShiftException('Schicht nicht gefunden.', 404, 'shift_not_found');
    }
    $result = match ($action) {
        'create' => hogcare_shift_create($db, $tenantId, $membershipId, $userId, $data),
        'update' => hogcare_shift_update($db, $tenantId, $membershipId, $userId, $data),
        'deactivate' => hogcare_shift_deactivate($db, $tenantId, $membershipId, $userId, $data),
        'reactivate' => hogcare_shift_reactivate($db, $tenantId, $membershipId, $userId, $data),
        'join' => hogcare_shift_join($db, $tenantId, $membershipId, $userId, $data['slotId'] ?? 0),
        'leave' => hogcare_shift_leave($db, $tenantId, $membershipId, $userId, $data),
        'assign' => hogcare_shift_assign($db, $tenantId, $membershipId, $userId, $data),
        'remove' => hogcare_shift_remove($db, $tenantId, $membershipId, $userId, $data),
        'demandTemplateSave' => hogcare_shift_demand_template_save($db, $tenantId, $membershipId, $userId, $data),
        'demandTemplateDelete' => hogcare_shift_demand_template_delete($db, $tenantId, $membershipId, $userId, $data),
        'demandOverrideSave' => hogcare_shift_demand_override_save($db, $tenantId, $membershipId, $userId, $data),
        'demandOverrideReset' => hogcare_shift_demand_override_reset($db, $tenantId, $membershipId, $userId, $data),
        default => throw new HogcareShiftException('Ungültige Aktion.', 422, 'action_invalid'),
    };
    hogcare_respond(['result' => $result]);
} catch (HogcareShiftException $e) {
    $payload = ['error' => $e->getMessage()];
    if ($e->errorCode !== '') {
        $payload['code'] = $e->errorCode;
    }
    hogcare_respond($payload, $e->status);
} catch (PDOException $e) {
    error_log('hogcare shifts failed: ' . $e->getCode());
    if ((string)$e->getCode() === '23000') {
        hogcare_respond(['error' => 'Der Eintrag wurde gleichzeitig geändert. Bitte neu laden.', 'code' => 'shift_conflict'], 409);
    }
    hogcare_respond(['error' => 'Die Schicht konnte nicht geändert werden. Bitte erneut versuchen.'], 500);
}
