<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';
hogcare_require_method('POST');
hogcare_require_json_request();
$db = hogcare_db();
// Auch eine tenantlose Sitzung (kein aktiver Verein) muss sich
// abmelden koennen, sonst blockiert sie z. B. eine Einladung fuer
// eine andere E-Mail-Adresse endgueltig. CSRF bleibt Pflicht.
$session = hogcare_current_session($db) ?? hogcare_session_identity($db);
if ($session === null) {
    hogcare_respond(['error' => 'Bitte melden Sie sich an.'], 401);
}
hogcare_require_csrf($session);
// Audit und Widerruf atomar: schlaegt das Audit fehl, bleibt die
// Sitzung bestehen und der Logout ist wiederholbar.
try {
    $db->beginTransaction();
    hogcare_audit_log($db, null, (int)$session['user']['id'], 'auth.logout', 'auth_session', $session['sessionId']);
    $db->prepare('UPDATE auth_sessions SET revoked_at = CURRENT_TIMESTAMP WHERE id = ?')
        ->execute([$session['sessionId']]);
    $db->commit();
} catch (Throwable) {
    if ($db->inTransaction()) { $db->rollBack(); }
    hogcare_respond(['error' => 'Abmeldung ist gerade nicht möglich. Bitte versuchen Sie es erneut.'], 500);
}
hogcare_clear_session_cookie();
hogcare_respond(['ok' => true]);
