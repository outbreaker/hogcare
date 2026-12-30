<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';

// Actor-Grenze der Matrix-Ansicht (#165) bewusst in eigener Lib:
// Das Permission-Literal hier wuerde in der geteilten
// permissions-lib.php die Abhaengigkeits-Huelle aller Endpoints
// veraendern (Inventar in tests/permission-matrix.php).

final class HogcarePermissionsException extends RuntimeException {
    public function __construct(string $message, public readonly int $status) { parent::__construct($message); }
}

/** Matrix-Ansicht (#165): nur aktive Mitgliedschaft mit stations.view
 * (Admin, Stationsleitung, Stationspersonal). Fremder Verein 404,
 * eigene Mitgliedschaft ohne Recht 403, Labor/Päppler nie. */
function hogcare_permissions_actor(PDO $db, int $userId, int $tenantId): array {
    $stmt = $db->prepare('SELECT m.id FROM tenant_memberships m
        JOIN users u ON u.id = m.user_id
        WHERE m.tenant_id = ? AND m.user_id = ?
          AND m.is_active = 1 AND m.offboarded_at IS NULL AND m.offboard_label IS NULL
          AND u.is_active = 1');
    $stmt->execute([$tenantId, $userId]);
    $id = $stmt->fetchColumn();
    if ($id === false) { throw new HogcarePermissionsException('Verein nicht gefunden.', 404); }
    $roles = hogcare_membership_roles($db, (int)$id);
    $can = false;
    foreach ($roles as $role) { $can = $can || hogcare_role_can($role, 'stations.view'); }
    if (!$can) { throw new HogcarePermissionsException('Dafür fehlt die Berechtigung.', 403); }
    return ['userId' => $userId, 'tenantId' => $tenantId, 'membershipId' => (int)$id, 'roles' => $roles];
}

