<?php
declare(strict_types=1);
require_once __DIR__ . '/audit-lib.php';
hogcare_require_method('GET');
$db = hogcare_db();
$session = hogcare_require_auth($db);
try {
    $tenantId = filter_input(INPUT_GET, 'tenantId', FILTER_VALIDATE_INT);
    if (!$tenantId || $tenantId < 1) { hogcare_respond(['error' => 'Verein fehlt.'], 422); }
    $actor = hogcare_audit_actor($db, (int)$session['user']['id'], $tenantId);
    $filters = hogcare_audit_filters($_GET);
    hogcare_respond(hogcare_audit_list($db, $actor, $filters));
} catch (HogcareAuditException $e) {
    hogcare_respond(['error' => $e->getMessage()], $e->status);
} catch (PDOException $e) {
    error_log('audit: ' . $e->getMessage());
    hogcare_respond(['error' => 'Audit-Log konnte nicht verarbeitet werden.'], 500);
}
