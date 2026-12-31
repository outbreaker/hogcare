<?php
declare(strict_types=1);
require_once __DIR__ . '/case-assignments-lib.php';

/**
 * Bilder und Dokumente in der Fallakte (Issue #29).
 *
 * Storage wie bei FeWoDashboard: Hauptordner im Root des Webspace,
 * ausserhalb des oeffentlich ausgelieferten Webroots. Pfad ueber
 * HOGCARE_STORAGE_PATH (Runtime-Konfiguration/Secrets je Umgebung),
 * sonst <Parent des App-Ordners>/hogcare-storage -- Produktion und
 * Vorschau haben verschiedene Parents und bleiben damit getrennt.
 * Ablage: <Hauptordner>/<Stationsname>-<Stations-ID>/<Aktennummer>/
 * fotos|dokumente/<zufall>.<ext>. Stationsname/Aktennummer kommen
 * aus der DB (nie vom Client) und werden sanitisiert; die Stations-ID
 * verhindert Kollisionen gleichnamiger Stationen verschiedener
 * Vereine. Auslieferung nur ueber den rechtegeprueften Endpunkt,
 * keine Direktlinks. Labor allein hat keinen Fallzugriff
 * (hogcare_case_access) und sieht keine Anhaenge/Finder-PII;
 * probenbezogene Labor-Anhaenge sind ein spaeterer Slice.
 */

const HOGCARE_ATTACHMENT_CATEGORIES = [
    'eingang' => 'Eingang',
    'verletzung' => 'Verletzung',
    'verlauf' => 'Verlauf',
    'auswilderung' => 'Auswilderung',
    'labor' => 'Labor',
    'roentgen' => 'Röntgen',
    'tierarzt' => 'Tierarzt',
    'behoerde' => 'Behörde',
    'sonstiges' => 'Sonstiges',
];
const HOGCARE_ATTACHMENT_MAX_BYTES = 10 * 1024 * 1024;
const HOGCARE_ATTACHMENT_MAX_PER_CASE = 200;
const HOGCARE_ATTACHMENT_MAX_CASE_BYTES = 200 * 1024 * 1024;
// Erweiterung => MIME (Inhalt wird gesnifft, nie dem Client geglaubt).
const HOGCARE_ATTACHMENT_TYPES = [
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png' => 'image/png',
    'webp' => 'image/webp',
    'pdf' => 'application/pdf',
];

final class HogcareAttachmentException extends RuntimeException {
    public function __construct(string $message, public readonly int $status) {
        parent::__construct($message);
    }
}

/** Pfadsegment aus DB-Werten: nur [A-Za-z0-9._-], kein .., nicht leer. */
function hogcare_attachment_segment(string $value, string $fallback): string {
    $value = strtr($value, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue',
        'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ß' => 'ss']);
    $value = preg_replace('/[^A-Za-z0-9._-]+/', '-', $value) ?? '';
    $value = trim($value, '.-_');
    $value = preg_replace('/\.{2,}/', '.', $value) ?? '';
    if ($value === '' || $value === '.' || $value === '..') return $fallback;
    return mb_substr($value, 0, 80);
}

function hogcare_attachment_storage_root(): string {
    $configured = hogcare_env('HOGCARE_STORAGE_PATH');
    $appRoot = dirname(__DIR__);
    $root = $configured !== null && trim($configured) !== ''
        ? rtrim(trim($configured), DIRECTORY_SEPARATOR)
        : dirname($appRoot) . DIRECTORY_SEPARATOR . 'hogcare-storage';
    // Fail-closed: Storage darf nie im App-/Webroot-Ordner liegen,
    // sonst waeren Dateien direkt per URL erreichbar.
    $normalizedRoot = str_replace('\\', '/', $root);
    $normalizedApp = str_replace('\\', '/', $appRoot);
    if ($normalizedRoot === $normalizedApp
        || str_starts_with($normalizedRoot . '/', $normalizedApp . '/')) {
        throw new HogcareAttachmentException(
            'Dateispeicher ist nicht verfügbar. Bitte den Betreiber kontaktieren.', 500);
    }
    return $root;
}

/** Relativer Storage-Key aus DB-Werten (Station/Fall), nie Client. */
function hogcare_attachment_storage_key(array $station, array $case, string $mime, string $extension): string {
    $stationSegment = hogcare_attachment_segment((string)($station['name'] ?? ''), 'station')
        . '-' . (int)($station['id'] ?? 0);
    $caseSegment = hogcare_attachment_segment((string)($case['case_number'] ?? ''), 'fall-' . (int)($case['id'] ?? 0));
    $folder = $mime === 'application/pdf' ? 'dokumente' : 'fotos';
    return $stationSegment . '/' . $caseSegment . '/' . $folder . '/'
        . bin2hex(random_bytes(24)) . '.' . $extension;
}

function hogcare_attachment_file_path(string $storageKey): string {
    // Key kommt aus der DB, wird aber trotzdem gegen Traversal
    // geprueft, bevor er einen Pfad bildet.
    if (!preg_match('#^[A-Za-z0-9._-]+/[A-Za-z0-9._-]+/(fotos|dokumente)/[a-f0-9]{48}\.(jpg|jpeg|png|webp|pdf)$#', $storageKey)) {
        throw new HogcareAttachmentException('Anhang nicht gefunden.', 404);
    }
    return hogcare_attachment_storage_root() . DIRECTORY_SEPARATOR
        . str_replace('/', DIRECTORY_SEPARATOR, $storageKey);
}

/**
 * Typ aus Inhalt + Erweiterung (Muster FeWoDashboard
 * document_upload_mime): Erweiterung allein reicht nie, SVG/HTML/
 * ausfuehrbare Inhalte fallen raus.
 */
function hogcare_attachment_mime(string $file, string $extension): ?string {
    $expected = HOGCARE_ATTACHMENT_TYPES[$extension] ?? null;
    if ($expected === null || !is_file($file)) return null;
    if ($expected === 'application/pdf') {
        $header = @file_get_contents($file, false, null, 0, 1024);
        return is_string($header) && str_contains($header, '%PDF-') ? $expected : null;
    }
    $image = @getimagesize($file);
    if ($image === false || ($image['mime'] ?? '') !== $expected) return null;
    // Pixel-Bomben ablehnen, bevor GD sie dekodiert.
    if ((int)$image[0] < 1 || (int)$image[1] < 1
        || (int)$image[0] * (int)$image[1] > 40_000_000) return null;
    return $expected;
}

/**
 * Bilder re-encodieren: EXIF (GPS!) und eingebettete Zusatzdaten
 * fallen weg, Orientierung wird angewendet. Ohne GD fail-closed,
 * statt das Original mit Metadaten zu speichern.
 * Rueckgabe: Pfad der bereinigten Temp-Datei.
 */
function hogcare_attachment_reencode_image(string $file, string $mime): string {
    if (!extension_loaded('gd')) {
        throw new HogcareAttachmentException(
            'Bildverarbeitung ist nicht verfügbar. Bitte den Betreiber kontaktieren.', 500);
    }
    $image = match ($mime) {
        'image/jpeg' => @imagecreatefromjpeg($file),
        'image/png' => @imagecreatefrompng($file),
        'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($file) : false,
        default => false,
    };
    if ($image === false) {
        throw new HogcareAttachmentException(
            'Die Datei konnte nicht als Bild gelesen werden. Erlaubt sind JPG, PNG, WebP und PDF.', 422);
    }
    if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
        $exif = @exif_read_data($file);
        $orientation = is_array($exif) ? (int)($exif['Orientation'] ?? 1) : 1;
        $rotated = match ($orientation) {
            3 => imagerotate($image, 180, 0),
            6 => imagerotate($image, -90, 0),
            8 => imagerotate($image, 90, 0),
            default => $image,
        };
        if ($rotated !== false) $image = $rotated;
        if (in_array($orientation, [2, 4, 5, 7], true)) imageflip($image, IMG_FLIP_HORIZONTAL);
    }
    $tmp = tempnam(sys_get_temp_dir(), 'hogcare-attachment-');
    if ($tmp === false) {
        throw new HogcareAttachmentException('Dateispeicher ist nicht verfügbar.', 500);
    }
    if ($mime === 'image/png' || $mime === 'image/webp') {
        imagealphablending($image, false);
        imagesavealpha($image, true);
    }
    $ok = match ($mime) {
        'image/jpeg' => imagejpeg($image, $tmp, 88),
        'image/png' => imagepng($image, $tmp, 6),
        'image/webp' => function_exists('imagewebp') && imagewebp($image, $tmp, 88),
        default => false,
    };
    imagedestroy($image);
    if (!$ok || !is_file($tmp) || filesize($tmp) < 1) {
        @unlink($tmp);
        throw new HogcareAttachmentException(
            'Die Datei konnte nicht als Bild gelesen werden. Erlaubt sind JPG, PNG, WebP und PDF.', 422);
    }
    return $tmp;
}

function hogcare_attachment_dto(array $row): array {
    return [
        'id' => (int)$row['id'],
        'caseId' => (int)$row['case_id'],
        'category' => (string)$row['category'],
        'categoryLabel' => HOGCARE_ATTACHMENT_CATEGORIES[$row['category']] ?? (string)$row['category'],
        'description' => $row['description'] === null ? null : (string)$row['description'],
        'originalName' => (string)$row['original_name'],
        'mimeType' => (string)$row['mime_type'],
        'isImage' => str_starts_with((string)$row['mime_type'], 'image/'),
        'sizeBytes' => (int)$row['size_bytes'],
        'uploadedByName' => isset($row['uploaded_by_name']) && $row['uploaded_by_name'] !== null
            ? (string)$row['uploaded_by_name'] : null,
        'createdAt' => str_replace(' ', 'T', (string)$row['created_at']),
    ];
}

function hogcare_attachment_access(PDO $db, int $tenantId, array $membership, int $caseId): array {
    $access = hogcare_case_access($db, $tenantId, (int)$membership['id'], $membership['roles'], $caseId);
    if ($access === null) {
        throw new DomainException('case_not_found');
    }
    return $access;
}

function hogcare_attachments_list(PDO $db, int $tenantId, array $membership, int $caseId): array {
    $access = hogcare_attachment_access($db, $tenantId, $membership, $caseId);
    $stmt = $db->prepare(
        'SELECT a.*, u.display_name AS uploaded_by_name
         FROM case_attachments a
         JOIN tenant_memberships m ON m.tenant_id = a.tenant_id AND m.id = a.uploaded_by_membership_id
         JOIN users u ON u.id = m.user_id
         WHERE a.tenant_id = ? AND a.case_id = ?
         ORDER BY a.created_at DESC, a.id DESC LIMIT 200'
    );
    $stmt->execute([$tenantId, $caseId]);
    return [
        'attachments' => array_map('hogcare_attachment_dto', $stmt->fetchAll(PDO::FETCH_ASSOC)),
        'canUpload' => ($access['case']['status'] ?? 'aktiv') === 'aktiv',
        'categories' => array_map(
            static fn(string $key, string $label): array => ['key' => $key, 'label' => $label],
            array_keys(HOGCARE_ATTACHMENT_CATEGORIES),
            array_values(HOGCARE_ATTACHMENT_CATEGORIES),
        ),
        'maxBytes' => HOGCARE_ATTACHMENT_MAX_BYTES,
    ];
}

/**
 * Upload: erst Rechte + Validierung, Datei atomar in den Storage,
 * dann DB-Zeile in Transaktion; DB-Fehler raeumt die Datei weg.
 * $mover ist fuer Tests injizierbar (Default move_uploaded_file).
 */
function hogcare_attachments_create(
    PDO $db, int $tenantId, array $membership, int $caseId,
    string $category, string $description, array $file,
    ?string $idempotencyKey = null, ?callable $mover = null
): array {
    $access = hogcare_attachment_access($db, $tenantId, $membership, $caseId);
    if (($access['case']['status'] ?? 'aktiv') !== 'aktiv') {
        throw new HogcareAttachmentException(
            'Der Fall ist abgeschlossen. Anhänge sind nur lesbar.', 409);
    }
    if (!isset(HOGCARE_ATTACHMENT_CATEGORIES[$category])) {
        throw new HogcareAttachmentException('Bitte eine Kategorie wählen.', 422);
    }
    $description = trim($description);
    if (mb_strlen($description) > 500) {
        throw new HogcareAttachmentException('Die Beschreibung ist zu lang (max. 500 Zeichen).', 422);
    }
    $tmpName = (string)($file['tmp_name'] ?? '');
    $originalName = mb_substr(basename((string)($file['name'] ?? 'datei')), 0, 255);
    $size = is_file($tmpName) ? (int)filesize($tmpName) : 0;
    if ($tmpName === '' || $size < 1) {
        throw new HogcareAttachmentException('Bitte eine Datei wählen.', 422);
    }
    if ($size > HOGCARE_ATTACHMENT_MAX_BYTES) {
        throw new HogcareAttachmentException('Die Datei ist zu groß. Erlaubt sind maximal 10 MB.', 413);
    }
    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $mime = hogcare_attachment_mime($tmpName, $extension);
    if ($mime === null) {
        throw new HogcareAttachmentException('Erlaubt sind JPG, PNG, WebP und PDF.', 422);
    }
    if ($extension === 'jpeg') $extension = 'jpg';

    // Bilder bereinigt speichern (EXIF/GPS raus), PDF unveraendert.
    $source = $tmpName;
    $cleaned = null;
    if ($mime !== 'application/pdf') {
        $cleaned = hogcare_attachment_reencode_image($tmpName, $mime);
        $source = $cleaned;
        $size = (int)filesize($source);
        if ($size > HOGCARE_ATTACHMENT_MAX_BYTES) {
            @unlink($cleaned);
            throw new HogcareAttachmentException('Die Datei ist zu groß. Erlaubt sind maximal 10 MB.', 413);
        }
    }
    $hash = hash_file('sha256', $source);
    if ($hash === false) {
        if ($cleaned !== null) @unlink($cleaned);
        throw new HogcareAttachmentException('Dateispeicher ist nicht verfügbar.', 500);
    }

    try {
        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $stmt = $db->prepare(
                'SELECT a.*, u.display_name AS uploaded_by_name FROM case_attachments a
                 JOIN tenant_memberships m ON m.tenant_id = a.tenant_id AND m.id = a.uploaded_by_membership_id
                 JOIN users u ON u.id = m.user_id
                 WHERE a.tenant_id = ? AND a.idempotency_key = ? LIMIT 1');
            $stmt->execute([$tenantId, $idempotencyKey]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                if ((int)$existing['case_id'] !== $caseId || (string)$existing['sha256'] !== $hash) {
                    throw new HogcareAttachmentException(
                        'Dieser Upload wurde bereits mit anderen Angaben gespeichert. Bitte laden Sie die Seite neu.', 409);
                }
                return ['attachment' => hogcare_attachment_dto($existing), 'replayed' => true];
            }
        }

        $stationStmt = $db->prepare('SELECT id, name FROM stations WHERE tenant_id = ? AND id = ? LIMIT 1');
        $stationStmt->execute([$tenantId, (int)$access['case']['station_id']]);
        $station = $stationStmt->fetch(PDO::FETCH_ASSOC);
        if (!$station) throw new DomainException('case_not_found');

        $storageKey = hogcare_attachment_storage_key($station, $access['case'], $mime, $extension);
        $target = hogcare_attachment_file_path($storageKey);
        $directory = dirname($target);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new HogcareAttachmentException(
                'Dateispeicher ist nicht verfügbar. Bitte den Betreiber kontaktieren.', 500);
        }
        // Verteidigung in der Tiefe, falls der Hauptordner doch einmal
        // unter einem Webroot landet (Muster FeWoDashboard .htaccess).
        $root = hogcare_attachment_storage_root();
        foreach (['.htaccess' => "Require all denied\n", 'index.html' => ''] as $guard => $content) {
            $guardFile = $root . DIRECTORY_SEPARATOR . $guard;
            if (!is_file($guardFile)) @file_put_contents($guardFile, $content, LOCK_EX);
        }

        $db->beginTransaction();
        try {
            // Fallzeile sperren: Quota + Idempotenz race-frei pruefen.
            hogcare_case_find($db, $tenantId, $caseId, true);
            $quota = $db->prepare(
                'SELECT COUNT(*) AS n, COALESCE(SUM(size_bytes), 0) AS bytes
                 FROM case_attachments WHERE tenant_id = ? AND case_id = ?');
            $quota->execute([$tenantId, $caseId]);
            $quotaRow = $quota->fetch(PDO::FETCH_ASSOC);
            if ((int)$quotaRow['n'] >= HOGCARE_ATTACHMENT_MAX_PER_CASE
                || (int)$quotaRow['bytes'] + $size > HOGCARE_ATTACHMENT_MAX_CASE_BYTES) {
                throw new HogcareAttachmentException(
                    'Für diese Akte sind keine weiteren Anhänge möglich (Limit erreicht).', 409);
            }
            $move = $mover ?? static fn(string $from, string $to): bool => move_uploaded_file($from, $to);
            if (!$move($source, $target) || !@chmod($target, 0600)) {
                throw new HogcareAttachmentException(
                    'Dateispeicher ist nicht verfügbar. Bitte den Betreiber kontaktieren.', 500);
            }
            $db->prepare(
                'INSERT INTO case_attachments
                   (tenant_id, case_id, category, description, original_name, mime_type,
                    size_bytes, sha256, storage_key, uploaded_by_membership_id, idempotency_key)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $tenantId, $caseId, $category, $description === '' ? null : $description,
                $originalName, $mime, $size, $hash, $storageKey,
                (int)$membership['id'],
                $idempotencyKey === null || $idempotencyKey === '' ? null : $idempotencyKey,
            ]);
            $attachmentId = (int)$db->lastInsertId();
            hogcare_case_assignment_audit($db, $tenantId, (int)$membership['userId'],
                'case.attachment_created', $caseId,
                ['attachment_id' => $attachmentId, 'kind' => $category], 'case_attachment');
            $db->commit();
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            if (is_file($target)) @unlink($target);
            throw $error;
        }
    } finally {
        if ($cleaned !== null && is_file($cleaned)) @unlink($cleaned);
    }

    $stmt = $db->prepare(
        'SELECT a.*, u.display_name AS uploaded_by_name FROM case_attachments a
         JOIN tenant_memberships m ON m.tenant_id = a.tenant_id AND m.id = a.uploaded_by_membership_id
         JOIN users u ON u.id = m.user_id
         WHERE a.tenant_id = ? AND a.id = ? LIMIT 1');
    $stmt->execute([$tenantId, $attachmentId]);
    return ['attachment' => hogcare_attachment_dto($stmt->fetch(PDO::FETCH_ASSOC)), 'replayed' => false];
}

/** Anhang nur nach Fallzugriff; fremd/nicht zugewiesen/Labor = 404. */
function hogcare_attachments_find(PDO $db, int $tenantId, array $membership, int $caseId, int $attachmentId): array {
    hogcare_attachment_access($db, $tenantId, $membership, $caseId);
    $stmt = $db->prepare(
        'SELECT * FROM case_attachments WHERE tenant_id = ? AND case_id = ? AND id = ? LIMIT 1');
    $stmt->execute([$tenantId, $caseId, $attachmentId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new HogcareAttachmentException('Anhang nicht gefunden.', 404);
    $path = hogcare_attachment_file_path((string)$row['storage_key']);
    if (!is_file($path)) {
        throw new HogcareAttachmentException('Anhangdatei wurde nicht gefunden.', 404);
    }
    return ['row' => $row, 'path' => $path];
}
