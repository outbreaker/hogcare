<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/case-attachments-lib.php';

/**
 * Anhaenge der Fallakte (Issue #29): GET Liste, Batch verknuepfter
 * Bilder (batch=alert:<id>,clinical:<id>,history:<id>, eine Abfrage je Liste
 * statt N+1), Aktenfoto-Batch fuer Listen-Karten
 * (cover=<caseId>,<caseId>) oder Datei (attachmentId, inline=1),
 * POST Multipart-Upload, action=setCover (Stern/Aktenfoto)
 * oder action=delete (Anhang loeschen, UI fragt vorher nach).
 * Fallzugriff nur ueber hogcare_case_access; Labor allein nie,
 * Paeppler nur zugeordnete Faelle, fremd/cross-tenant 404.
 * Dateien liegen ausserhalb des Webroots (FeWoDashboard-Muster),
 * Auslieferung nur hier nach Rechtepruefung, keine Direktlinks.
 */
$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    hogcare_respond(['error' => 'Methode nicht erlaubt.'], 405);
}
$db = hogcare_db();
$session = hogcare_require_auth($db);
$userId = (int)$session['user']['id'];

if ($method === 'GET') {
    $tenantId = filter_input(INPUT_GET, 'tenantId', FILTER_VALIDATE_INT);
    $caseId = filter_input(INPUT_GET, 'caseId', FILTER_VALIDATE_INT);
    $attachmentRaw = filter_input(INPUT_GET, 'attachmentId', FILTER_VALIDATE_INT);
    $attachmentId = $attachmentRaw === false || $attachmentRaw === null ? null : $attachmentRaw;
    // Optionale Verknuepfung: Bilder einer Meldung/eines Eintrags.
    $link = [];
    foreach (['alertId', 'clinicalEntryId', 'historyEntryId'] as $field) {
        if (!isset($_GET[$field])) continue;
        $value = filter_input(INPUT_GET, $field, FILTER_VALIDATE_INT);
        if (!is_int($value) || $value < 1) {
            hogcare_respond(['error' => 'Bitte prüfen Sie die Eingaben.'], 400);
        }
        $link[$field] = $value;
    }
    // Batch verknuepfte Bilder: kein caseId, Ziele werden
    // serverseitig je Meldung/Eintrag rechtegeprueft.
    $batchLinks = null;
    if (isset($_GET['batch'])) {
        $batchLinks = [];
        foreach (explode(',', (string)$_GET['batch']) as $part) {
            if (!preg_match('/^(alert|clinical|history):([1-9][0-9]*)$/', trim($part), $m)) {
                hogcare_respond(['error' => 'Bitte prüfen Sie die Eingaben.'], 400);
            }
            $batchLinks[] = $m[1] === 'alert'
                ? ['alertId' => (int)$m[2]]
                : ($m[1] === 'clinical'
                    ? ['clinicalEntryId' => (int)$m[2]]
                    : ['historyEntryId' => (int)$m[2]]);
        }
        if ($batchLinks === [] || count($batchLinks) > 200) {
            hogcare_respond(['error' => 'Bitte prüfen Sie die Eingaben.'], 400);
        }
    }
    // Aktenfoto-Batch: cover=<caseId>,<caseId>, kein caseId.
    $coverCaseIds = null;
    if (isset($_GET['cover'])) {
        $coverCaseIds = [];
        foreach (explode(',', (string)$_GET['cover']) as $part) {
            if (!preg_match('/^[1-9][0-9]*$/', trim($part))) {
                hogcare_respond(['error' => 'Bitte prüfen Sie die Eingaben.'], 400);
            }
            $coverCaseIds[] = (int)trim($part);
        }
        if ($coverCaseIds === [] || count($coverCaseIds) > 200) {
            hogcare_respond(['error' => 'Bitte prüfen Sie die Eingaben.'], 400);
        }
    }
    if (!is_int($tenantId) || $tenantId < 1
        || ($batchLinks === null && $coverCaseIds === null
            && (!is_int($caseId) || $caseId < 1))
        || (isset($_GET['attachmentId']) && ($attachmentId === null || $attachmentId < 1))) {
        hogcare_respond(['error' => 'Bitte prüfen Sie die Eingaben.'], 400);
    }
} else {
    // Multipart statt JSON: Custom-Header + CSRF wie sonst, der
    // Header erzwingt cross-origin einen Preflight (CSRF-Schutz).
    if ((string)($_SERVER['HTTP_X_HOGCARE_REQUEST'] ?? '') !== '1') {
        hogcare_respond(['error' => 'Ungültige Anfrage.'], 400);
    }
    hogcare_require_csrf($session);
    if (empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        hogcare_respond(['error' => 'Der Upload überschreitet das Serverlimit. Bitte eine kleinere Datei wählen.'], 413);
    }
    $tenantId = filter_var($_POST['tenantId'] ?? null, FILTER_VALIDATE_INT);
    $caseId = filter_var($_POST['caseId'] ?? null, FILTER_VALIDATE_INT);
    $link = [];
    foreach (['alertId', 'clinicalEntryId', 'historyEntryId'] as $field) {
        if (!isset($_POST[$field]) || $_POST[$field] === '') continue;
        $value = filter_var($_POST[$field], FILTER_VALIDATE_INT);
        if (!is_int($value) || $value < 1) {
            hogcare_respond(['error' => 'Bitte prüfen Sie die Eingaben.'], 400);
        }
        $link[$field] = $value;
    }
    if (!is_int($tenantId) || $tenantId < 1 || !is_int($caseId) || $caseId < 1) {
        hogcare_respond(['error' => 'Bitte prüfen Sie die Eingaben.'], 400);
    }
}
// Fremder/nicht vorhandener Verein: 404, Existenz nicht verraten.
$stmt = $db->prepare(
    'SELECT m.id FROM tenant_memberships m
     JOIN users u ON u.id = m.user_id
     WHERE m.user_id = ? AND m.tenant_id = ? AND m.is_active = 1 AND m.offboarded_at IS NULL AND m.offboard_label IS NULL AND u.is_active = 1 LIMIT 1'
);
$stmt->execute([$userId, $tenantId]);
$row = $stmt->fetch();
if (!$row) {
    hogcare_respond(['error' => 'Fall nicht gefunden.'], 404);
}
$membership = [
    'id' => (int)$row['id'],
    'userId' => $userId,
    'roles' => hogcare_membership_roles($db, (int)$row['id']),
];

try {
    if ($method === 'GET' && $batchLinks !== null) {
        hogcare_respond(hogcare_attachments_linked_batch(
            $db, $tenantId, $membership, $batchLinks));
    }
    if ($method === 'GET' && $coverCaseIds !== null) {
        hogcare_respond(hogcare_attachments_cover_batch(
            $db, $tenantId, $membership, $coverCaseIds));
    }
    if ($method === 'GET' && $attachmentId === null) {
        hogcare_respond(hogcare_attachments_list($db, $tenantId, $membership, $caseId, $link));
    }
    if ($method === 'GET') {
        $found = hogcare_attachments_find($db, $tenantId, $membership, $caseId, $attachmentId);
        $attachment = $found['row'];
        $inline = filter_input(INPUT_GET, 'inline', FILTER_VALIDATE_INT) === 1
            && in_array($attachment['mime_type'],
                ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true);
        header('Content-Type: ' . $attachment['mime_type']);
        header('Content-Length: ' . $found['size']);
        header('X-Content-Type-Options: nosniff');
        if ($inline) {
            // Hochgeladene PDFs koennen Skripte enthalten; Sandbox
            // neutralisiert sie (Muster FeWoDashboard).
            header("Content-Security-Policy: default-src 'none'; sandbox");
        }
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment')
            . '; filename="anhang"; filename*=UTF-8\'\''
            . rawurlencode((string)$attachment['original_name']));
        header('Cache-Control: private, no-store');
        session_write_close();
        // Geprueftes Handle ausliefern, nicht den Pfad erneut
        // oeffnen (Symlink-Austausch zwischen Pruefung und Lesen).
        stream_copy_to_stream($found['handle'], fopen('php://output', 'wb'));
        fclose($found['handle']);
        exit;
    }
    if (($_POST['action'] ?? '') === 'setCover') {
        $coverAttachmentId = filter_var(
            $_POST['attachmentId'] ?? null, FILTER_VALIDATE_INT);
        $isCasePhoto = filter_var(
            $_POST['isCasePhoto'] ?? null, FILTER_VALIDATE_INT);
        if (!is_int($coverAttachmentId) || $coverAttachmentId < 1
            || !in_array($isCasePhoto, [0, 1], true)) {
            hogcare_respond(['error' => 'Bitte prüfen Sie die Eingaben.'], 400);
        }
        hogcare_respond(hogcare_attachments_set_cover(
            $db, $tenantId, $membership, $caseId,
            $coverAttachmentId, $isCasePhoto === 1));
    }
    if (($_POST['action'] ?? '') === 'delete') {
        $deleteAttachmentId = filter_var(
            $_POST['attachmentId'] ?? null, FILTER_VALIDATE_INT);
        if (!is_int($deleteAttachmentId) || $deleteAttachmentId < 1) {
            hogcare_respond(['error' => 'Bitte prüfen Sie die Eingaben.'], 400);
        }
        hogcare_respond(hogcare_attachments_delete(
            $db, $tenantId, $membership, $caseId, $deleteAttachmentId));
    }
    $upload = $_FILES['file'] ?? null;
    $uploadError = is_array($upload) ? (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
    if (in_array($uploadError, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
        hogcare_respond(['error' => 'Die Datei ist zu groß. Erlaubt sind maximal 10 MB.'], 413);
    }
    if ($uploadError === UPLOAD_ERR_PARTIAL) {
        hogcare_respond(['error' => 'Die Datei wurde nur teilweise übertragen. Bitte erneut hochladen.'], 422);
    }
    if (!is_array($upload) || $uploadError !== UPLOAD_ERR_OK
        || !is_uploaded_file((string)($upload['tmp_name'] ?? ''))) {
        hogcare_respond(['error' => 'Bitte eine Datei wählen.'], 422);
    }
    $idempotencyKey = trim((string)($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? ''));
    if ($idempotencyKey !== '' && !preg_match('/^[A-Za-z0-9._-]{8,128}$/', $idempotencyKey)) {
        hogcare_respond(['error' => 'Ungültige Anfrage.'], 400);
    }
    $result = hogcare_attachments_create(
        $db, $tenantId, $membership, $caseId,
        trim((string)($_POST['category'] ?? '')),
        (string)($_POST['description'] ?? ''),
        $upload,
        $idempotencyKey === '' ? null : $idempotencyKey,
        null,
        $link,
    );
    hogcare_respond($result, $result['replayed'] ? 200 : 201);
} catch (DomainException) {
    hogcare_respond(['error' => 'Fall nicht gefunden.'], 404);
} catch (HogcareAttachmentException $e) {
    hogcare_respond(['error' => $e->getMessage()], $e->status);
} catch (PDOException $e) {
    error_log('hogcare case attachments failed: ' . $e->getCode());
    hogcare_respond(['error' => 'Anhänge konnten nicht verarbeitet werden. Bitte erneut versuchen.'], 500);
}
