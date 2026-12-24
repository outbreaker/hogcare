<?php
declare(strict_types=1);
require_once __DIR__ . '/invitations-lib.php';

// Oeffentliche Annahme: POST {action:"preview"} = Vorschau fuer das
// Formular, POST ohne action = Beitritt. Der Token steht bewusst nur
// im JSON-Body, nie in der URL (sonst landet er in Access-Logs).
// Der Token im Link ist das Geheimnis; zusaetzlich Rate-Limit je
// IP/Token und der JSON-Header gegen einfache Cross-Origin-POSTs.
$db = hogcare_db();
$ipHash = hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'));

try {
    hogcare_require_method('POST');
    hogcare_require_json_request();
    $data = hogcare_request_data();
    $token = is_string($data['token'] ?? null) ? $data['token'] : '';

    if (($data['action'] ?? null) === 'preview') {
        $attemptId = hogcare_reserve_invitation_attempt($db, $ipHash, hogcare_token_hash($token));
        if ($attemptId === null) {
            hogcare_respond(['error' => 'Zu viele Versuche. Bitte warten Sie 15 Minuten.'], 429);
        }
        $preview = hogcare_invitation_preview($db, $token);
        if ($preview === null) {
            hogcare_respond([
                'error' => 'Diese Einladung ist ungültig oder abgelaufen. Bitte fordern Sie einen neuen Link an.',
                'code' => 'invite_invalid',
            ], 404);
        }
        hogcare_finish_invitation_attempt($db, $attemptId);
        hogcare_respond(['invitation' => $preview]);
    }

    $displayName = is_string($data['displayName'] ?? null) ? $data['displayName'] : '';
    $password = is_string($data['password'] ?? null) ? $data['password'] : '';
    if (strlen($password) > 1024) {
        hogcare_respond(['error' => 'Ungültige Anfrage.'], 400);
    }
    // Identitaet ohne Tenant-Pflicht: bestehender Nutzer ohne aktive
    // Mitgliedschaft kann sich nicht anmelden, aber per Link beitreten.
    $identity = hogcare_session_identity($db);
    $result = hogcare_accept_invitation(
        $db,
        $token,
        $displayName,
        $password,
        $identity === null ? null : $identity['userId'],
        $ipHash
    );
    $stmt = $db->prepare('SELECT id, email, display_name FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$result['userId']]);
    $user = $stmt->fetch();
    if (!$user) {
        hogcare_respond(['error' => 'Beitritt fehlgeschlagen. Bitte laden Sie die Seite neu.'], 500);
    }
    // Neues Konto direkt anmelden; bestehendes Konto bekommt wegen des
    // Rechtezuwachses eine rotierte Sitzung (alte wird widerrufen).
    $csrf = $result['isNewUser']
        ? hogcare_start_session($db, $result['userId'])
        : hogcare_rotate_session($db, $result['userId']);
    hogcare_respond([
        'user' => hogcare_user_payload($db, $user),
        'csrfToken' => $csrf,
        'tenantId' => $result['tenantId'],
    ]);
} catch (HogcareInviteException $e) {
    hogcare_respond(['error' => $e->getMessage(), 'code' => $e->errorCode], $e->status);
}
