<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';
hogcare_require_method('GET');
$db = hogcare_db();
$session = hogcare_current_session($db);
if ($session !== null) {
    hogcare_respond(['user' => $session['user'], 'csrfToken' => $session['csrfToken']]);
}
// Tenantlose, aber gueltige Sitzung (kein aktiver Verein): weiterhin
// 401 (kein regulaerer Zugang), aber mit Identitaet + CSRF, damit die
// UI sie auf der Einladungsseite zuordnen bzw. abmelden kann statt
// die Person in eine Sackgasse laufen zu lassen.
$identity = hogcare_session_identity($db);
if ($identity !== null) {
    hogcare_respond([
        'error' => 'Ihr Konto ist derzeit keinem Verein zugeordnet.',
        'code' => 'tenantless_session',
        'email' => $identity['email'],
        'csrfToken' => $identity['csrfToken'],
    ], 401);
}
hogcare_respond(['error' => 'Bitte melden Sie sich an.'], 401);
