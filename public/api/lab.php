<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/lab-lib.php';

/**
 * Labor/Proben (Issues #19, #30).
 * GET  ?tenantId=&limit=&cursor=  sichtbare Proben (finderfreies DTO,
 *       offene zuerst, stabiler Keyset-Cursor statt stillem Abschneiden)
 * GET  ?tenantId=&sampleId=&label=1  minimales, serverseitig berechtigtes Etikett-DTO
 * GET  ?tenantId=&sampleId=&caseFile=1  finderfreie Fallakte zur sichtbaren
 *       Probe (#167: Fallbasis, Pflegeaktivitaeten, Diagnose/Befund)
 * POST {action:create, tenantId, caseId, targetKind, sampleType,
 *       collectedAt?, idempotencyKey}
 * POST {action:receive|finding|reject|cancel, tenantId, sampleId, ...}
 * Rechte: samples.manage (Stationsleitung/-personal/Admin),
 * samples.submit nur zugewiesener aktiver Fall mit Ziel Station,
 * Labor nur ausstehende Labor-Proben. DTO immer finderfrei.
 */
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

// Mitgliedschaft entscheidet zwischen 404 (kein Mitglied / fremder
// Verein) und 403 (Mitglied ohne Proben-Rechte, z. B. nur Tierarzt).
$stmt = $db->prepare(
    'SELECT m.id FROM tenant_memberships m
     JOIN users u ON u.id = m.user_id
     WHERE m.user_id = ? AND m.tenant_id = ? AND m.is_active = 1 AND m.offboarded_at IS NULL AND m.offboard_label IS NULL AND u.is_active = 1 LIMIT 1'
);
$stmt->execute([$userId, $tenantId]);
$membership = $stmt->fetch();
if (!$membership) {
    hogcare_respond(['error' => 'Verein nicht gefunden.', 'code' => 'tenant_not_found'], 404);
}
$actor = [
    'userId' => $userId,
    'membershipId' => (int)$membership['id'],
    'roles' => hogcare_membership_roles($db, (int)$membership['id']),
];

try {
    if ($method === 'GET') {
        if (filter_input(INPUT_GET, 'caseFile', FILTER_UNSAFE_RAW) === '1') {
            $sampleId = filter_input(INPUT_GET, 'sampleId', FILTER_VALIDATE_INT);
            if (!is_int($sampleId) || $sampleId < 1) {
                hogcare_respond(['error' => 'Probe nicht gefunden.', 'code' => 'sample_not_found'], 404);
            }
            hogcare_respond([
                'caseFile' => hogcare_lab_case_file($db, $tenantId, $sampleId, $actor),
            ]);
        }
        if (filter_input(INPUT_GET, 'label', FILTER_UNSAFE_RAW) === '1') {
            $sampleId = filter_input(INPUT_GET, 'sampleId', FILTER_VALIDATE_INT);
            if (!is_int($sampleId) || $sampleId < 1) {
                hogcare_respond(['error' => 'Probe nicht gefunden.', 'code' => 'sample_not_found'], 404);
            }
            hogcare_respond([
                'sample' => hogcare_lab_label_detail($db, $tenantId, $sampleId, $actor),
            ]);
        }
        $limit = filter_input(INPUT_GET, 'limit', FILTER_VALIDATE_INT);
        $cursor = filter_input(INPUT_GET, 'cursor');
        if ($limit === false || ($cursor !== null && !is_string($cursor))) {
            hogcare_respond(['error' => 'Die Anfrage ist ungültig. Bitte laden Sie die Seite neu.', 'code' => 'pagination_invalid'], 422);
        }
        // Ungueltige Cursor wirft die Lib als 422 pagination_invalid.
        $page = hogcare_lab_page($db, $tenantId, $actor, null, $limit ?? 100, $cursor);
        hogcare_respond([
            'samples' => $page['samples'],
            'hasMore' => $page['hasMore'],
            'limit' => $page['limit'],
            'nextCursor' => $page['nextCursor'],
            'targets' => array_map(
                static fn(string $k, string $l): array => ['key' => $k, 'label' => $l],
                array_keys(HOGCARE_LAB_TARGETS), array_values(HOGCARE_LAB_TARGETS)
            ),
            'sampleTypes' => array_map(
                static fn(string $k, string $l): array => ['key' => $k, 'label' => $l],
                array_keys(HOGCARE_LAB_TYPES), array_values(HOGCARE_LAB_TYPES)
            ),
        ]);
    }
    $action = $data['action'] ?? null;
    if ($action === 'create') {
        $result = hogcare_lab_create($db, $tenantId, $actor, $data);
        hogcare_respond(
            ['sample' => $result['sample'], 'replayed' => $result['replayed']],
            $result['replayed'] ? 200 : 201
        );
    }
    $sampleId = $data['sampleId'] ?? null;
    if (!is_int($sampleId) || $sampleId < 1) {
        hogcare_respond(['error' => 'Probe nicht gefunden.', 'code' => 'sample_not_found'], 404);
    }
    $sample = match ($action) {
        'receive' => hogcare_lab_receive($db, $tenantId, $actor, $sampleId),
        'finding' => hogcare_lab_finding($db, $tenantId, $actor, $sampleId, $data),
        'reject' => hogcare_lab_reject($db, $tenantId, $actor, $sampleId, $data),
        'cancel' => hogcare_lab_cancel($db, $tenantId, $actor, $sampleId),
        default => hogcare_respond(['error' => 'Ungültige Aktion.', 'code' => 'action_invalid'], 422),
    };
    hogcare_respond(['sample' => $sample]);
} catch (HogcareLabException $e) {
    hogcare_respond(['error' => $e->getMessage(), 'code' => $e->errorCode], $e->status);
} catch (PDOException $e) {
    error_log('hogcare lab failed: ' . $e->getCode());
    hogcare_respond(['error' => 'Die Probe konnte nicht gespeichert werden. Bitte erneut versuchen.'], 500);
}
