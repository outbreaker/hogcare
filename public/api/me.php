<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';
$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    hogcare_respond(['error' => 'Methode nicht erlaubt.'], 405);
}
$db = hogcare_db();
if ($method === 'POST') {
    // Persoenliche mobile Menue-Reihenfolge (#121): nur eigene aktive
    // Mitgliedschaft, CSRF-pflichtig. order=null stellt den Standard her.
    $session = hogcare_require_auth($db);
    hogcare_require_json_request();
    hogcare_require_csrf($session);
    $data = hogcare_request_data();
    if (array_key_exists('sidebarCollapsed', $data)) {
        // Seitenmenue eingeklappt (#183): persoenlich je Nutzer,
        // kein Verein/Rechtebezug, nur eigener Session-Nutzer.
        if (!is_bool($data['sidebarCollapsed'])) {
            hogcare_respond(['error' => 'Die Einstellung ist ungültig.'], 422);
        }
        try {
            $saved = hogcare_save_sidebar_collapsed($db, (int)$session['user']['id'], $data['sidebarCollapsed']);
        } catch (PDOException $e) {
            error_log('hogcare sidebar collapsed failed: ' . $e->getCode());
            hogcare_respond(['error' => 'Die Einstellung konnte nicht gespeichert werden. Bitte erneut versuchen.'], 500);
        }
        if (!$saved) {
            hogcare_respond(['error' => 'Konto nicht gefunden.'], 404);
        }
        hogcare_respond(['sidebarCollapsed' => $data['sidebarCollapsed']]);
    }
    if (array_key_exists('buttonDisplayMode', $data)) {
        // Persoenliche Button-Darstellung (#180): nur eigener Nutzer
        // aus der Session, kein Verein, keine Rechteaenderung.
        try {
            $mode = hogcare_button_display_mode_validate($data['buttonDisplayMode']);
        } catch (InvalidArgumentException) {
            hogcare_respond(['error' => 'Die Button-Darstellung ist ungültig.'], 422);
        }
        try {
            $saved = hogcare_save_button_display_mode($db, (int)$session['user']['id'], $mode);
        } catch (PDOException $e) {
            error_log('hogcare button display mode failed: ' . $e->getCode());
            hogcare_respond(['error' => 'Die Button-Darstellung konnte nicht gespeichert werden. Bitte erneut versuchen.'], 500);
        }
        if (!$saved) {
            hogcare_respond(['error' => 'Konto nicht gefunden.'], 404);
        }
        hogcare_respond(['buttonDisplayMode' => $mode]);
    }
    $tenantId = $data['tenantId'] ?? null;
    if (!is_int($tenantId) || $tenantId < 1 || !array_key_exists('order', $data)) {
        hogcare_respond(['error' => 'Bitte prüfen Sie die Eingaben.'], 400);
    }
    try {
        $order = hogcare_mobile_nav_order_validate($data['order']);
    } catch (InvalidArgumentException) {
        hogcare_respond(['error' => 'Die Reihenfolge ist ungültig.'], 422);
    }
    try {
        $saved = hogcare_save_mobile_nav_order($db, (int)$session['user']['id'], $tenantId, $order);
    } catch (PDOException $e) {
        error_log('hogcare mobile nav order failed: ' . $e->getCode());
        hogcare_respond(['error' => 'Die Reihenfolge konnte nicht gespeichert werden. Bitte erneut versuchen.'], 500);
    }
    if (!$saved) {
        hogcare_respond(['error' => 'Verein nicht gefunden.'], 404);
    }
    hogcare_respond(['mobileNavOrder' => $order]);
}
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
