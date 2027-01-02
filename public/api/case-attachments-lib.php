<?php
declare(strict_types=1);
require_once __DIR__ . '/case-assignments-lib.php';

/**
 * Bilder und Dokumente in der Fallakte (Issue #29).
 *
 * Storage wie bei FeWoDashboard: Hauptordner hogcare-storage im
 * Document Root (Vorschau hogcare.test/hogcare-storage, Produktion
 * hogcare/hogcare-storage), per .htaccess-Guard (Require all
 * denied) vor Direktzugriff geschuetzt. Pfad ueber
 * HOGCARE_STORAGE_PATH (Runtime-Konfiguration/Secrets je Umgebung;
 * relativ zum Webspace-Root, also Parent des Document Roots, oder
 * absolut), sonst hogcare-storage im Document Root: Produktion
 * liegt im Document Root, Vorschau in <Document Root>/pr-<nr>,
 * deren Document Root der Parent ist.
 * Ablage: <Hauptordner>/<Stationsname>-<Stations-ID>/<Aktennummer>/
 * fotos|dokumente/<zufall>.<ext>. Stationsname/Aktennummer kommen
 * aus der DB (nie vom Client) und werden sanitisiert; die Stations-ID
 * verhindert Kollisionen gleichnamiger Stationen verschiedener
 * Vereine. Auslieferung nur ueber den rechtegeprueften Endpunkt,
 * keine Direktlinks. Mitgliedschaften mit Labor-Rolle sehen nie
 * Anhaenge (Dokumente/Bilder koennen Finder-/Kontakt-PII tragen),
 * auch nicht ueber Zusatz- oder eigene Rollen; probenbezogene
 * Labor-Anhaenge sind ein spaeterer Slice.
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
    // Nur mit Verknuepfung (Migration 048/049): Bilder an einer
    // Auffaelligkeitsmeldung, einem klinischen Eintrag (alle Arten)
    // bzw. einer Beobachtung (Verlaufseintrag).
    'auffaelligkeit' => 'Auffälligkeit',
    'behandlung' => 'Behandlung',
    'beobachtung' => 'Beobachtung',
];
const HOGCARE_ATTACHMENT_MAX_BYTES = 10 * 1024 * 1024;
const HOGCARE_ATTACHMENT_MAX_PER_CASE = 200;
const HOGCARE_ATTACHMENT_MAX_PER_LINK = 20;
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

function hogcare_attachment_storage_root(?string $appRoot = null): string {
    $configured = hogcare_env('HOGCARE_STORAGE_PATH');
    $appRoot ??= dirname(__DIR__);
    // Vorschau-Layout <Document Root>/pr-<nr>: der Document Root
    // ist der Parent (hogcare.test), Produktion liegt direkt im
    // Document Root (hogcare).
    $isPreview = (bool)preg_match('/^pr-\d+$/', basename($appRoot));
    $documentRoot = $isPreview ? dirname($appRoot) : $appRoot;
    if ($configured !== null && trim($configured) !== '') {
        $root = rtrim(trim($configured), "/\\");
        // Auch an der Runtime-Grenze validieren, nicht nur in der
        // generierten Konfiguration. Relativ ist erlaubt und wird
        // gegen den Webspace-Root (Parent des Document Roots)
        // aufgeloest: hogcare.test/hogcare-storage (Vorschau) und
        // hogcare/hogcare-storage (Produktion) zeigen damit in den
        // jeweiligen Document Root wie bei FeWoDashboard.
        // Backslashes/Windows-Pfade fallen raus (auf Linux relativ
        // zum Arbeitsverzeichnis), Punktsegmente ebenfalls.
        if ($root === '' || str_contains($root, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $root)
            || preg_match('#^[A-Za-z]:/#', $root)) {
            throw new HogcareAttachmentException(
                'Dateispeicher ist nicht verfügbar. Bitte den Betreiber kontaktieren.', 500);
        }
        foreach (explode('/', trim($root, '/')) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new HogcareAttachmentException(
                    'Dateispeicher ist nicht verfügbar. Bitte den Betreiber kontaktieren.', 500);
            }
        }
        if (!str_starts_with($root, '/')) {
            $root = dirname($documentRoot) . DIRECTORY_SEPARATOR
                . str_replace('/', DIRECTORY_SEPARATOR, $root);
        }
    } else {
        // Wie FeWoDashboard: hogcare-storage im Document Root,
        // per .htaccess-Guard vor Direktzugriff geschuetzt.
        $root = $documentRoot . DIRECTORY_SEPARATOR . 'hogcare-storage';
    }
    // Fail-closed: Storage strikt innerhalb des eigenen Website-
    // Roots und nur exakt der geschuetzte Hauptordner
    // hogcare-storage -- kein ../ in andere Pages (z. B.
    // hogcare/... aus der Vorschau oder hogcare.test/... aus der
    // Produktion) und kein anderer Ordner im Document Root
    // (sonst waeren Dateien direkt per URL erreichbar). Existiert
    // der Ordner schon, zaehlt der aufgeloeste Pfad (Symlinks);
    // existierende Vorfahren aufloesen, damit auch ein Symlink im
    // Pfad nicht unbemerkt in den Webroot zeigen kann.
    $ancestor = $root;
    $rest = [];
    while (!file_exists($ancestor) && dirname($ancestor) !== $ancestor) {
        $rest[] = basename($ancestor);
        $ancestor = dirname($ancestor);
    }
    $realAncestor = realpath($ancestor);
    $resolvedRoot = $realAncestor !== false
        ? $realAncestor . ($rest === [] ? '' : DIRECTORY_SEPARATOR
            . implode(DIRECTORY_SEPARATOR, array_reverse($rest)))
        : $root;
    $normalizedRoot = str_replace('\\', '/', $resolvedRoot);
    $realApp = realpath($documentRoot);
    $normalizedApp = str_replace('\\', '/', $realApp !== false ? $realApp : $documentRoot);
    if ($normalizedRoot !== $normalizedApp . '/hogcare-storage') {
        throw new HogcareAttachmentException(
            'Dateispeicher ist nicht verfügbar. Bitte den Betreiber kontaktieren.', 500);
    }
    return $root;
}

/**
 * Direktzugriffs-Guard im Storage-Hauptordner sicherstellen.
 *
 * Der Hauptordner liegt bewusst im Document Root (FeWo-Muster),
 * damit ist der .htaccess-Guard Teil der Vertraulichkeitsgrenze:
 * Uploads duerfen nur laufen, wenn beide Schutzdateien mit exakt
 * dem erwarteten Inhalt existieren. Fehlgeschlagenes Erstellen,
 * fremder/veraenderter Inhalt, Symlinks oder nicht lesbare Dateien
 * brechen fail-closed mit 500 ab, statt die Datei ungeschuetzt
 * abzulegen.
 */
function hogcare_attachment_ensure_storage_guard(string $root): void {
    $fail = static fn(): HogcareAttachmentException => new HogcareAttachmentException(
        'Dateispeicher ist nicht verfügbar. Bitte den Betreiber kontaktieren.', 500);
    if (is_link($root)) throw $fail();
    if (!is_dir($root) && !@mkdir($root, 0700, true) && !is_dir($root)) {
        throw $fail();
    }
    if (is_link($root) || !is_dir($root)) throw $fail();
    // Bestehender Hauptordner kann zu offene Rechte haben (z. B.
    // per FTP angelegt): auf 0700 korrigieren oder fail-closed.
    clearstatcache(true, $root);
    if (!@chmod($root, 0700)) throw $fail();
    clearstatcache(true, $root);
    if ((@fileperms($root) & 0777) !== 0700) throw $fail();
    foreach (['.htaccess' => "Require all denied\n", 'index.html' => ''] as $guard => $content) {
        $guardFile = $root . DIRECTORY_SEPARATOR . $guard;
        if (is_link($guardFile)) throw $fail();
        if (!is_file($guardFile)) {
            $written = @file_put_contents($guardFile, $content, LOCK_EX);
            // Paralleler Upload kann die Datei inzwischen angelegt
            // haben; entscheidend ist die Validierung unten.
            if ($written !== strlen($content) && !is_file($guardFile)) {
                throw $fail();
            }
        }
        if (is_link($guardFile) || !is_file($guardFile)) throw $fail();
        $actual = @file_get_contents($guardFile);
        if ($actual !== $content) throw $fail();
    }
}

/**
 * Zielordner unter dem Storage-Hauptordner anlegen und jede
 * Komponente (Station/Akte/fotos|dokumente) auf 0700 bringen.
 * mkdir(..., true) allein reicht nicht: vorhandene Ordner behalten
 * ihre Rechte und neue Elternordner folgen der umask. Symlinks
 * oder nicht korrigierbare Rechte brechen fail-closed ab.
 */
function hogcare_attachment_ensure_private_directory(
    string $root, string $directory
): void {
    $fail = static fn(): HogcareAttachmentException => new HogcareAttachmentException(
        'Dateispeicher ist nicht verfügbar. Bitte den Betreiber kontaktieren.', 500);
    $prefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if (!str_starts_with($directory, $prefix)) throw $fail();
    $current = rtrim($root, DIRECTORY_SEPARATOR);
    foreach (explode(DIRECTORY_SEPARATOR, substr($directory, strlen($prefix))) as $segment) {
        if ($segment === '' || $segment === '.' || $segment === '..') throw $fail();
        $current .= DIRECTORY_SEPARATOR . $segment;
        if (is_link($current)) throw $fail();
        if (!is_dir($current) && !@mkdir($current, 0700) && !is_dir($current)) {
            throw $fail();
        }
        if (is_link($current) || !is_dir($current)) throw $fail();
        clearstatcache(true, $current);
        if (!@chmod($current, 0700)) throw $fail();
        clearstatcache(true, $current);
        if ((@fileperms($current) & 0777) !== 0700) throw $fail();
    }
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

function hogcare_attachment_validate_key(string $storageKey): void {
    // Key kommt aus der DB, wird aber trotzdem gegen Traversal
    // geprueft, bevor er einen Pfad bildet.
    // Punktsegmente ausdruecklich ablehnen: die Regex allein liesse
    // ../x/fotos/<hex>.jpg als gueltigen Key durch.
    foreach (explode('/', $storageKey) as $segment) {
        if ($segment === '.' || $segment === '..') {
            throw new HogcareAttachmentException('Anhang nicht gefunden.', 404);
        }
    }
    if (!preg_match('#^[A-Za-z0-9._-]+/[A-Za-z0-9._-]+/(fotos|dokumente)/[a-f0-9]{48}\.(jpg|jpeg|png|webp|pdf)$#', $storageKey)) {
        throw new HogcareAttachmentException('Anhang nicht gefunden.', 404);
    }
}

function hogcare_attachment_file_path(string $storageKey): string {
    hogcare_attachment_validate_key($storageKey);
    return hogcare_attachment_storage_root() . DIRECTORY_SEPARATOR
        . str_replace('/', DIRECTORY_SEPARATOR, $storageKey);
}

/**
 * Vorhandene Anhangdatei fuer die Auslieferung oeffnen, ohne je
 * einem Symlink zu folgen: Storage-Hauptordner und jede Komponente
 * des Keys (Station/Akte/fotos|dokumente/Datei) duerfen kein Link
 * sein, der aufgeloeste Pfad muss unter dem aufgeloesten
 * Storage-Hauptordner liegen, und das geoeffnete Handle muss
 * dieselbe Datei (Device/Inode) sein wie der gepruefte Pfad --
 * sonst koennte ein untergeschobener Symlink mit gueltigem
 * Dateinamen eine Datei ausserhalb des Storage ausliefern.
 * Jeder Zweifel ist ein 404 wie eine fehlende Datei.
 *
 * @return array{path: string, handle: resource, size: int}
 */
function hogcare_attachment_open_existing(string $storageKey): array {
    $notFound = static fn(): HogcareAttachmentException =>
        new HogcareAttachmentException('Anhangdatei wurde nicht gefunden.', 404);
    hogcare_attachment_validate_key($storageKey);
    $root = hogcare_attachment_storage_root();
    clearstatcache(true);
    if (is_link($root) || !is_dir($root)) throw $notFound();
    $realRoot = realpath($root);
    if ($realRoot === false) throw $notFound();
    $current = $root;
    $segments = explode('/', $storageKey);
    foreach ($segments as $index => $segment) {
        $current .= DIRECTORY_SEPARATOR . $segment;
        clearstatcache(true, $current);
        if (is_link($current)) throw $notFound();
        if ($index < count($segments) - 1) {
            if (!is_dir($current)) throw $notFound();
        } elseif (!is_file($current)) {
            throw $notFound();
        }
    }
    $realPath = realpath($current);
    if ($realPath === false
        || !str_starts_with($realPath, $realRoot . DIRECTORY_SEPARATOR)) {
        throw $notFound();
    }
    $before = @lstat($current);
    $handle = @fopen($current, 'rb');
    if ($before === false || $handle === false) {
        if (is_resource($handle)) fclose($handle);
        throw $notFound();
    }
    $stat = fstat($handle);
    // 0100000 = regulaere Datei; Device/Inode muessen zur geprueften
    // Datei gehoeren (kein Austausch zwischen Pruefung und Oeffnen).
    if ($stat === false
        || ((int)$stat['mode'] & 0170000) !== 0100000
        || (int)$stat['dev'] !== (int)$before['dev']
        || (int)$stat['ino'] !== (int)$before['ino']) {
        fclose($handle);
        throw $notFound();
    }
    return ['path' => $realPath, 'handle' => $handle,
        'size' => (int)$stat['size']];
}

/**
 * Pfad fuer das Entfernen der Datei nach dem Loeschen: die
 * Ordner-Komponenten duerfen keine Symlinks sein und der
 * aufgeloeste Elternordner muss im Storage liegen, damit unlink
 * nie eine Datei ausserhalb trifft. Ein Symlink als Datei selbst
 * ist unkritisch (unlink entfernt nur den Link), fehlende Datei
 * liefert null.
 */
function hogcare_attachment_delete_path(string $storageKey): ?string {
    hogcare_attachment_validate_key($storageKey);
    $root = hogcare_attachment_storage_root();
    clearstatcache(true);
    if (is_link($root) || !is_dir($root)) return null;
    $realRoot = realpath($root);
    if ($realRoot === false) return null;
    $segments = explode('/', $storageKey);
    $current = $root;
    foreach (array_slice($segments, 0, -1) as $segment) {
        $current .= DIRECTORY_SEPARATOR . $segment;
        clearstatcache(true, $current);
        if (is_link($current) || !is_dir($current)) return null;
    }
    $realParent = realpath($current);
    if ($realParent === false
        || !str_starts_with($realParent, $realRoot . DIRECTORY_SEPARATOR)) {
        return null;
    }
    $path = $current . DIRECTORY_SEPARATOR . end($segments);
    clearstatcache(true, $path);
    return (is_link($path) || is_file($path)) ? $path : null;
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
        // Signatur muss am Dateianfang stehen: ein Marker irgendwo
        // in den ersten Bytes macht aus PHP/HTML kein PDF.
        $header = @file_get_contents($file, false, null, 0, 8);
        return is_string($header)
            && (bool)preg_match('/^%PDF-\d\.\d/', $header) ? $expected : null;
    }
    $image = @getimagesize($file);
    if ($image === false || ($image['mime'] ?? '') !== $expected) return null;
    // Pixel-Bomben ablehnen, bevor GD sie dekodiert.
    if ((int)$image[0] < 1 || (int)$image[1] < 1
        || (int)$image[0] * (int)$image[1] > 40_000_000) return null;
    return $expected;
}

/** Vollstaendige EXIF-Orientierung 1-8 auf das Bild anwenden. */
function hogcare_attachment_apply_orientation(GdImage $image, int $orientation): GdImage {
    $flip = static function (GdImage $img, int $mode): GdImage {
        imageflip($img, $mode);
        return $img;
    };
    $rotate = static function (GdImage $img, int $angle): GdImage {
        $rotated = imagerotate($img, $angle, 0);
        return $rotated === false ? $img : $rotated;
    };
    return match ($orientation) {
        2 => $flip($image, IMG_FLIP_HORIZONTAL),
        3 => $rotate($image, 180),
        4 => $flip($image, IMG_FLIP_VERTICAL),
        // 5 Transpose (Hauptdiagonale), 7 Transverse (Nebendiagonale).
        5 => $flip($rotate($image, -90), IMG_FLIP_HORIZONTAL),
        6 => $rotate($image, -90),
        7 => $flip($rotate($image, -90), IMG_FLIP_VERTICAL),
        8 => $rotate($image, 90),
        default => $image,
    };
}

/**
 * EXIF-Orientierung (Tag 0x0112) direkt aus dem JPEG-APP1-Segment
 * lesen, unabhaengig von der EXIF-Erweiterung: fehlt sie, darf die
 * Orientierung nicht still uebersprungen werden. Kein EXIF-Segment
 * oder kein Tag bedeutet Orientierung 1; kaputte Strukturen werden
 * als 1 gewertet, das Re-Encoding entfernt die Metadaten ohnehin.
 */
function hogcare_attachment_jpeg_orientation(string $file): int {
    $data = @file_get_contents($file, false, null, 0, 262144);
    if ($data === false || strlen($data) < 4
        || $data[0] !== "\xFF" || $data[1] !== "\xD8") {
        return 1;
    }
    $length = strlen($data);
    $offset = 2;
    while ($offset + 4 <= $length) {
        if ($data[$offset] !== "\xFF") return 1;
        $marker = ord($data[$offset + 1]);
        // SOS/EOI: ab hier keine Metadaten-Segmente mehr.
        if ($marker === 0xDA || $marker === 0xD9) return 1;
        $segmentLength = (ord($data[$offset + 2]) << 8) | ord($data[$offset + 3]);
        if ($segmentLength < 2 || $offset + 2 + $segmentLength > $length) return 1;
        $segment = substr($data, $offset + 4, $segmentLength - 2);
        if ($marker === 0xE1 && str_starts_with($segment, "Exif\0\0")) {
            $tiff = substr($segment, 6);
            if (strlen($tiff) < 8) return 1;
            $littleEndian = str_starts_with($tiff, "II");
            if (!$littleEndian && !str_starts_with($tiff, "MM")) return 1;
            $u16 = static fn(int $at): ?int => $at + 2 <= strlen($tiff)
                ? unpack($littleEndian ? 'v' : 'n', substr($tiff, $at, 2))[1] : null;
            $u32 = static fn(int $at): ?int => $at + 4 <= strlen($tiff)
                ? unpack($littleEndian ? 'V' : 'N', substr($tiff, $at, 4))[1] : null;
            if ($u16(2) !== 42) return 1;
            $ifd = $u32(4);
            if ($ifd === null) return 1;
            $entries = $u16($ifd);
            if ($entries === null || $entries > 512) return 1;
            for ($i = 0; $i < $entries; $i++) {
                $entry = $ifd + 2 + $i * 12;
                if ($u16($entry) !== 0x0112) continue;
                // SHORT, ein Wert: steht linksbuendig im Wertfeld.
                if ($u16($entry + 2) !== 3 || $u32($entry + 4) !== 1) return 1;
                $orientation = $u16($entry + 8);
                return $orientation !== null && $orientation >= 1 && $orientation <= 8
                    ? $orientation : 1;
            }
            return 1;
        }
        $offset += 2 + $segmentLength;
    }
    return 1;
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
    if ($mime === 'image/jpeg') {
        // Eigener Parser statt exif_read_data: ohne EXIF-Erweiterung
        // wuerde die Orientierung sonst still uebersprungen.
        $image = hogcare_attachment_apply_orientation(
            $image, hogcare_attachment_jpeg_orientation($file));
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
        'alertId' => ($row['alert_id'] ?? null) === null ? null : (int)$row['alert_id'],
        'clinicalEntryId' => ($row['clinical_entry_id'] ?? null) === null
            ? null : (int)$row['clinical_entry_id'],
        'historyEntryId' => ($row['history_entry_id'] ?? null) === null
            ? null : (int)$row['history_entry_id'],
        'origin' => ($row['alert_id'] ?? null) !== null ? 'auffaelligkeit'
            : (($row['clinical_entry_id'] ?? null) !== null ? 'behandlung'
            : (($row['history_entry_id'] ?? null) !== null
                ? 'beobachtung' : 'allgemein')),
        'originLabel' => ($row['alert_id'] ?? null) !== null
            ? 'Auffälligkeitsmeldung'
            : (($row['clinical_entry_id'] ?? null) !== null
                ? 'Klinischer Eintrag / Behandlung'
                : (($row['history_entry_id'] ?? null) !== null
                    ? 'Beobachtung' : 'Allgemeiner Anhang')),
        'isCasePhoto' => (int)($row['is_case_photo'] ?? 0) === 1,
        // Nur die Anhaenge-Liste setzt canDelete je Betrachter;
        // Batch-/Cover-DTOs bieten kein Loeschen an.
        'canDelete' => (bool)($row['can_delete'] ?? false),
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

function hogcare_attachment_assert_no_labor(array $membership): void {
    if (hogcare_roles_include_labor($membership['roles'] ?? [])) {
        throw new DomainException('case_not_found');
    }
}

function hogcare_attachment_access(PDO $db, int $tenantId, array $membership, int $caseId): array {
    hogcare_attachment_assert_no_labor($membership);
    $access = hogcare_case_access($db, $tenantId, (int)$membership['id'], $membership['roles'], $caseId);
    if ($access === null) {
        throw new DomainException('case_not_found');
    }
    return $access;
}

/**
 * Zugriff fuer Uploads: normaler Fallzugriff oder -- nur fuer
 * Bilder an der eigenen Meldung -- die enge Melder-Ausnahme wie
 * beim Lesen (eigene Meldung bleibt nach Uebergabe sichtbar,
 * #215). Status/Aktivitaet prueft der Aufrufer bzw.
 * hogcare_attachment_link_target(forUpload) danach erneut,
 * damit ein Idempotenz-Replay auch nach Entscheidung geht.
 */
function hogcare_attachment_upload_access(
    PDO $db, int $tenantId, array $membership, int $caseId, ?int $alertId
): array {
    // Vor der Melder-Ausnahme: Labor-Mitgliedschaften nie Anhaenge.
    hogcare_attachment_assert_no_labor($membership);
    try {
        return hogcare_attachment_access($db, $tenantId, $membership, $caseId);
    } catch (DomainException $error) {
        if ($alertId === null) throw $error;
        $target = hogcare_attachment_link_target(
            $db, $tenantId, $membership, $caseId, $alertId, null, null, false);
        if ((int)$target['reporter_membership_id'] !== (int)$membership['id']) {
            throw $error;
        }
        $case = hogcare_case_find($db, $tenantId, $caseId);
        if ($case === null) throw $error;
        return ['case' => $case, 'reporterUpload' => true];
    }
}

/**
 * Verknuepfung normalisieren: hoechstens Meldung ODER klinischer
 * Eintrag ODER Beobachtung (Verlaufseintrag), positive IDs.
 * Rueckgabe [alertId, clinicalEntryId, historyEntryId].
 */
function hogcare_attachment_link(array $link): array {
    $alertId = $link['alertId'] ?? null;
    $clinicalEntryId = $link['clinicalEntryId'] ?? null;
    $historyEntryId = $link['historyEntryId'] ?? null;
    $set = 0;
    foreach ([$alertId, $clinicalEntryId, $historyEntryId] as $value) {
        if ($value !== null && (!is_int($value) || $value < 1)) {
            throw new HogcareAttachmentException('Bitte prüfen Sie die Eingaben.', 400);
        }
        if ($value !== null) $set++;
    }
    if ($set > 1) {
        throw new HogcareAttachmentException('Bitte prüfen Sie die Eingaben.', 400);
    }
    return [$alertId, $clinicalEntryId, $historyEntryId];
}

/**
 * Ziel der Verknuepfung laden und gegen Verein + Fall pruefen.
 * Fremdes Ziel = 404 (Existenz nicht verraten). $forUpload
 * verlangt zusaetzlich: Meldung eigene + offen/dokumentiert,
 * klinischer Eintrag (alle Arten: Diagnose/Befund/Behandlung/
 * Wundversorgung/Kontrolle) bzw. Beobachtung eigener + kein
 * Storno + noch nicht korrigiert/storniert (append-only: Bilder
 * an den aktuellen Eintrag, nicht an ersetzte Staende).
 */
function hogcare_attachment_is_staff(array $roles): bool {
    return array_intersect($roles,
        ['admin', 'stationsleitung', 'stationspersonal']) !== [];
}

function hogcare_attachment_link_target(
    PDO $db, int $tenantId, array $membership, int $caseId,
    ?int $alertId, ?int $clinicalEntryId, ?int $historyEntryId, bool $forUpload
): ?array {
    if ($alertId !== null) {
        $stmt = $db->prepare(
            'SELECT id, case_id, reporter_membership_id, status FROM case_alerts
             WHERE tenant_id = ? AND id = ? LIMIT 1');
        $stmt->execute([$tenantId, $alertId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int)$row['case_id'] !== $caseId) {
            throw new DomainException('case_not_found');
        }
        if ($forUpload && ((int)$row['reporter_membership_id'] !== (int)$membership['id']
            || !in_array((string)$row['status'], ['offen', 'dokumentiert'], true))) {
            throw new HogcareAttachmentException(
                'An diese Meldung können keine Bilder mehr angehängt werden.', 409);
        }
        return $row;
    }
    if ($clinicalEntryId !== null) {
        $stmt = $db->prepare(
            'SELECT id, case_id, entry_type, entry_kind, author_membership_id
             FROM case_clinical_entries WHERE tenant_id = ? AND id = ? LIMIT 1');
        $stmt->execute([$tenantId, $clinicalEntryId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int)$row['case_id'] !== $caseId) {
            throw new DomainException('case_not_found');
        }
        if ($forUpload) {
            $head = $db->prepare(
                'SELECT id FROM case_clinical_entries
                 WHERE tenant_id = ? AND corrects_entry_id = ? LIMIT 1');
            $head->execute([$tenantId, $clinicalEntryId]);
            if ((int)$row['author_membership_id'] !== (int)$membership['id']
                || (string)$row['entry_kind'] === 'void'
                || $head->fetchColumn() !== false) {
                throw new HogcareAttachmentException(
                    'An diesen Eintrag können keine Bilder mehr angehängt werden.', 409);
            }
        }
        return $row;
    }
    if ($historyEntryId !== null) {
        $stmt = $db->prepare(
            'SELECT id, case_id, entry_type, entry_kind, author_membership_id
             FROM case_history_entries WHERE tenant_id = ? AND id = ? LIMIT 1');
        $stmt->execute([$tenantId, $historyEntryId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int)$row['case_id'] !== $caseId) {
            throw new DomainException('case_not_found');
        }
        if ($forUpload) {
            $head = $db->prepare(
                'SELECT id FROM case_history_entries
                 WHERE tenant_id = ? AND corrects_entry_id = ? LIMIT 1');
            $head->execute([$tenantId, $historyEntryId]);
            if ((int)$row['author_membership_id'] !== (int)$membership['id']
                || (string)($row['entry_type'] ?? '') !== 'observation'
                || (string)$row['entry_kind'] === 'void'
                || $head->fetchColumn() !== false) {
                throw new HogcareAttachmentException(
                    'An diese Beobachtung können keine Bilder mehr angehängt werden.', 409);
            }
        }
        return $row;
    }
    return null;
}

/**
 * Verknuepfte Bilder vieler Meldungen/Eintraege in EINER Abfrage
 * (Listenansichten mounten sonst je Zeile einen Request, N+1).
 * Sichtbarkeit wie bei der Einzel-Liste: Meldungsbilder nur
 * Station + Melder, klinische/Beobachtungsbilder nur mit
 * Fallzugriff (Labor allein nie). Nicht sichtbare/fremde Ziele
 * fehlen in der Antwort (leere Liste), Existenz wird nicht
 * verraten. Rueckgabe: ['alert:<id>'|'clinical:<id>'|
 * 'history:<id>' => DTO[]].
 */
function hogcare_attachments_linked_batch(
    PDO $db, int $tenantId, array $membership, array $links
): array {
    $alertIds = [];
    $clinicalIds = [];
    $historyIds = [];
    foreach ($links as $link) {
        [$alertId, $clinicalEntryId, $historyEntryId] =
            hogcare_attachment_link($link);
        if ($alertId !== null) $alertIds[$alertId] = true;
        if ($clinicalEntryId !== null) $clinicalIds[$clinicalEntryId] = true;
        if ($historyEntryId !== null) $historyIds[$historyEntryId] = true;
    }
    if (count($alertIds) + count($clinicalIds) + count($historyIds) > 200) {
        throw new HogcareAttachmentException('Bitte prüfen Sie die Eingaben.', 400);
    }
    $result = [];
    foreach (array_keys($alertIds) as $id) $result['alert:' . $id] = [];
    foreach (array_keys($clinicalIds) as $id) $result['clinical:' . $id] = [];
    foreach (array_keys($historyIds) as $id) $result['history:' . $id] = [];
    if (hogcare_roles_include_labor($membership['roles'] ?? [])) {
        return ['linked' => $result];
    }
    $allowedAlerts = [];
    if ($alertIds !== []) {
        $ids = array_keys($alertIds);
        $stmt = $db->prepare(
            'SELECT id, reporter_membership_id FROM case_alerts
             WHERE tenant_id = ? AND id IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute([$tenantId, ...$ids]);
        $staff = hogcare_attachment_is_staff($membership['roles']);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($staff
                || (int)$row['reporter_membership_id'] === (int)$membership['id']) {
                $allowedAlerts[] = (int)$row['id'];
            }
        }
    }
    // Klinische und Beobachtungsbilder: Fallzugriff entscheidet
    // (Labor allein hat keinen, Tierarzt sieht Beobachtungen).
    $allowedClinical = [];
    $allowedHistory = [];
    $caseAccess = [];
    foreach ([['case_clinical_entries', $clinicalIds, &$allowedClinical],
              ['case_history_entries', $historyIds, &$allowedHistory]]
             as [$table, $idSet, &$allowed]) {
        if ($idSet === []) continue;
        $ids = array_keys($idSet);
        $stmt = $db->prepare(
            'SELECT id, case_id FROM ' . $table . '
             WHERE tenant_id = ? AND id IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute([$tenantId, ...$ids]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $caseId = (int)$row['case_id'];
            if (!array_key_exists($caseId, $caseAccess)) {
                $caseAccess[$caseId] = hogcare_case_access(
                    $db, $tenantId, (int)$membership['id'],
                    $membership['roles'], $caseId) !== null;
            }
            if ($caseAccess[$caseId]) $allowed[] = (int)$row['id'];
        }
    }
    unset($allowed);
    if ($allowedAlerts === [] && $allowedClinical === []
        && $allowedHistory === []) {
        return ['linked' => $result];
    }
    $where = [];
    $params = [$tenantId];
    if ($allowedAlerts !== []) {
        $where[] = 'a.alert_id IN ('
            . implode(',', array_fill(0, count($allowedAlerts), '?')) . ')';
        $params = [...$params, ...$allowedAlerts];
    }
    if ($allowedClinical !== []) {
        $where[] = 'a.clinical_entry_id IN ('
            . implode(',', array_fill(0, count($allowedClinical), '?')) . ')';
        $params = [...$params, ...$allowedClinical];
    }
    if ($allowedHistory !== []) {
        $where[] = 'a.history_entry_id IN ('
            . implode(',', array_fill(0, count($allowedHistory), '?')) . ')';
        $params = [...$params, ...$allowedHistory];
    }
    $stmt = $db->prepare(
        'SELECT a.*, u.display_name AS uploaded_by_name
         FROM case_attachments a
         JOIN tenant_memberships m ON m.tenant_id = a.tenant_id AND m.id = a.uploaded_by_membership_id
         JOIN users u ON u.id = m.user_id
         WHERE a.tenant_id = ? AND (' . implode(' OR ', $where) . ')
         ORDER BY a.created_at DESC, a.id DESC LIMIT 4000'
    );
    $stmt->execute($params);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $key = ($row['alert_id'] ?? null) !== null
            ? 'alert:' . (int)$row['alert_id']
            : (($row['clinical_entry_id'] ?? null) !== null
                ? 'clinical:' . (int)$row['clinical_entry_id']
                : 'history:' . (int)$row['history_entry_id']);
        if (isset($result[$key])) $result[$key][] = hogcare_attachment_dto($row);
    }
    return ['linked' => $result];
}

/**
 * Aktenfoto je Fall fuer Listen-Karten (Fallliste/Tagesliste):
 * markiertes Stern-Bild, sonst aeltestes unverknuepftes
 * Eingangsbild bzw. unverknuepftes Bild. Ein Stern an einem
 * Meldungsbild macht es nur fuer Station/Melder zum Aktenfoto
 * (eigene Sichtbarkeit bleibt), andere sehen den Fallback;
 * klinische/Beobachtungsbilder folgen dem Fallzugriff, PDF
 * nie. Nur mit Fallzugriff (Labor allein nie, Paeppler nur
 * zugeordnet); fremde Faelle liefern null statt Existenzverrat.
 * Eine Abfrage je Liste.
 */
function hogcare_attachments_cover_batch(
    PDO $db, int $tenantId, array $membership, array $caseIds
): array {
    $ids = [];
    foreach ($caseIds as $caseId) {
        if (!is_int($caseId) || $caseId < 1) {
            throw new HogcareAttachmentException('Bitte prüfen Sie die Eingaben.', 400);
        }
        $ids[$caseId] = true;
    }
    if ($ids === [] || count($ids) > 200) {
        throw new HogcareAttachmentException('Bitte prüfen Sie die Eingaben.', 400);
    }
    $result = [];
    $allowed = [];
    foreach (array_keys($ids) as $caseId) {
        $result[$caseId] = null;
        if (hogcare_roles_include_labor($membership['roles'] ?? [])) continue;
        if (hogcare_case_access($db, $tenantId, (int)$membership['id'],
                $membership['roles'], $caseId) !== null) {
            $allowed[] = $caseId;
        }
    }
    if ($allowed === []) return ['covers' => $result];
    $stmt = $db->prepare(
        'SELECT a.*, u.display_name AS uploaded_by_name,
                al.reporter_membership_id AS alert_reporter_membership_id
         FROM case_attachments a
         JOIN tenant_memberships m ON m.tenant_id = a.tenant_id AND m.id = a.uploaded_by_membership_id
         JOIN users u ON u.id = m.user_id
         LEFT JOIN case_alerts al ON al.tenant_id = a.tenant_id AND al.id = a.alert_id
         WHERE a.tenant_id = ? AND a.case_id IN ('
        . implode(',', array_fill(0, count($allowed), '?')) . ')
           AND a.mime_type LIKE \'image/%\'
           AND (a.is_case_photo = 1
                OR (a.alert_id IS NULL AND a.clinical_entry_id IS NULL
                    AND a.history_entry_id IS NULL))
         ORDER BY a.case_id ASC, a.is_case_photo DESC,
                  (a.category = \'eingang\') DESC,
                  a.created_at ASC, a.id ASC'
    );
    $stmt->execute([$tenantId, ...$allowed]);
    $staff = hogcare_attachment_is_staff($membership['roles']);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $caseId = (int)$row['case_id'];
        if ($result[$caseId] !== null) continue;
        // Stern an Meldungsbild: Sichtbarkeit der Meldung bleibt
        // (Station + Melder), sonst Fallback statt Leak/404-Bild.
        if (($row['alert_id'] ?? null) !== null && !$staff
            && (int)($row['alert_reporter_membership_id'] ?? 0)
                !== (int)$membership['id']) {
            continue;
        }
        $result[$caseId] = hogcare_attachment_dto($row);
    }
    return ['covers' => $result];
}

function hogcare_attachments_list(
    PDO $db, int $tenantId, array $membership, int $caseId, array $link = []
): array {
    [$alertId, $clinicalEntryId, $historyEntryId] =
        hogcare_attachment_link($link);
    hogcare_attachment_assert_no_labor($membership);
    // Eigene Meldung bleibt auch nach Uebergabe sichtbar (#215);
    // ihre Bilder dann ebenfalls fuer den Melder, sonst Fallzugriff.
    $reporterRead = false;
    try {
        $access = hogcare_attachment_access($db, $tenantId, $membership, $caseId);
    } catch (DomainException $error) {
        if ($alertId === null) throw $error;
        $target = hogcare_attachment_link_target(
            $db, $tenantId, $membership, $caseId, $alertId, null, null, false);
        if ((int)$target['reporter_membership_id'] !== (int)$membership['id']) {
            throw $error;
        }
        $access = ['case' => ['status' => 'abgeschlossen']];
        $reporterRead = true;
    }
    if ($alertId !== null || $clinicalEntryId !== null
        || $historyEntryId !== null) {
        $target = hogcare_attachment_link_target(
            $db, $tenantId, $membership, $caseId, $alertId,
            $clinicalEntryId, $historyEntryId, false);
        // Meldungsbilder erben die Meldungs-Sichtbarkeit (Station
        // + Melder), nicht den allgemeinen Fallzugriff: Tierarzt
        // und neuer Paeppler sehen fremde Meldungen nicht.
        if ($alertId !== null && !$reporterRead
            && !hogcare_attachment_is_staff($membership['roles'])
            && (int)$target['reporter_membership_id'] !== (int)$membership['id']) {
            throw new DomainException('case_not_found');
        }
    }
    $where = 'a.tenant_id = ? AND a.case_id = ?';
    $params = [$tenantId, $caseId];
    if ($reporterRead) {
        // Melder ohne Fallzugriff (nach Uebergabe): nur Bilder der
        // eigenen Meldung, nie unverknuepfte Anhaenge der Akte.
        $where .= ' AND a.alert_id = ?';
        $params[] = $alertId;
    } elseif (!hogcare_attachment_is_staff($membership['roles'])) {
        $where .= ' AND (a.alert_id IS NULL OR al.reporter_membership_id = ?)';
        $params[] = (int)$membership['id'];
    }
    if ($alertId !== null && !$reporterRead) {
        $where .= ' AND a.alert_id = ?'; $params[] = $alertId;
    }
    if ($clinicalEntryId !== null) {
        $where .= ' AND a.clinical_entry_id = ?'; $params[] = $clinicalEntryId;
    }
    if ($historyEntryId !== null) {
        $where .= ' AND a.history_entry_id = ?'; $params[] = $historyEntryId;
    }
    $stmt = $db->prepare(
        'SELECT a.*, u.display_name AS uploaded_by_name
         FROM case_attachments a
         JOIN tenant_memberships m ON m.tenant_id = a.tenant_id AND m.id = a.uploaded_by_membership_id
         JOIN users u ON u.id = m.user_id
         LEFT JOIN case_alerts al ON al.tenant_id = a.tenant_id AND al.id = a.alert_id
         WHERE ' . $where . '
         ORDER BY a.created_at DESC, a.id DESC LIMIT 200'
    );
    $stmt->execute($params);
    // Loeschen darf, wer hochgeladen hat, plus Admin/
    // Stationsleitung (fremde Uploads aufraeumen); nur aktive
    // Akte, Melder-Leseausnahme ohne Fallzugriff nie.
    $canDeleteAny = array_intersect($membership['roles'],
        ['admin', 'stationsleitung']) !== [];
    $attachments = array_map(
        static function (array $row) use (
            $membership, $reporterRead, $access, $canDeleteAny
        ): array {
            $row['can_delete'] = !$reporterRead
                && ($access['case']['status'] ?? 'aktiv') === 'aktiv'
                && ($canDeleteAny
                    || (int)$row['uploaded_by_membership_id']
                        === (int)$membership['id']);
            return hogcare_attachment_dto($row);
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    $coverAttachmentId = null;
    foreach ($attachments as $attachment) {
        if ($attachment['isCasePhoto']) {
            $coverAttachmentId = $attachment['id'];
            break;
        }
    }
    return [
        'attachments' => $attachments,
        'canUpload' => !$reporterRead
            && ($access['case']['status'] ?? 'aktiv') === 'aktiv',
        'canSetCover' => !$reporterRead
            && ($access['case']['status'] ?? 'aktiv') === 'aktiv',
        'coverAttachmentId' => $coverAttachmentId,
        'categories' => array_map(
            static fn(string $key, string $label): array => ['key' => $key, 'label' => $label],
            array_keys(HOGCARE_ATTACHMENT_CATEGORIES),
            array_values(HOGCARE_ATTACHMENT_CATEGORIES),
        ),
        'maxBytes' => HOGCARE_ATTACHMENT_MAX_BYTES,
    ];
}

/** Bereinigte Temp-Datei in den Storage bewegen (kein Upload). */
function hogcare_attachment_move_cleaned(string $from, string $to): bool {
    if (@rename($from, $to)) return true;
    // Temp- und Storage-Ordner koennen auf verschiedenen
    // Dateisystemen liegen: dann kopieren und Quelle entfernen.
    if (!@copy($from, $to)) return false;
    @unlink($from);
    return true;
}

/** Idempotenz-Treffer oder null; Konflikt bei anderem Fall/Inhalt. */
function hogcare_attachment_idempotent_existing(
    PDO $db, int $tenantId, string $idempotencyKey, int $caseId, string $hash,
    ?int $alertId = null, ?int $clinicalEntryId = null,
    ?int $historyEntryId = null,
    ?array $match = null
): ?array {
    $stmt = $db->prepare(
        'SELECT a.*, u.display_name AS uploaded_by_name FROM case_attachments a
         JOIN tenant_memberships m ON m.tenant_id = a.tenant_id AND m.id = a.uploaded_by_membership_id
         JOIN users u ON u.id = m.user_id
         WHERE a.tenant_id = ? AND a.idempotency_key = ? LIMIT 1');
    $stmt->execute([$tenantId, $idempotencyKey]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$existing) return null;
    if ((int)$existing['case_id'] !== $caseId || (string)$existing['sha256'] !== $hash
        || (($existing['alert_id'] ?? null) === null ? null : (int)$existing['alert_id']) !== $alertId
        || (($existing['clinical_entry_id'] ?? null) === null
            ? null : (int)$existing['clinical_entry_id']) !== $clinicalEntryId
        || (($existing['history_entry_id'] ?? null) === null
            ? null : (int)$existing['history_entry_id']) !== $historyEntryId
        || ($match !== null && (
            (int)$existing['uploaded_by_membership_id'] !== (int)$match['membershipId']
            || (string)$existing['category'] !== (string)$match['category']
            || (($existing['description'] ?? null) === null ? ''
                : (string)$existing['description']) !== (string)$match['description']))) {
        throw new HogcareAttachmentException(
            'Dieser Upload wurde bereits mit anderen Angaben gespeichert. Bitte laden Sie die Seite neu.', 409);
    }
    return $existing;
}

/**
 * Upload: erst Rechte + Validierung, Datei atomar in den Storage,
 * dann DB-Zeile in Transaktion; DB-Fehler raeumt die Datei weg.
 * $mover ist fuer Tests injizierbar (Default move_uploaded_file).
 */
function hogcare_attachments_create(
    PDO $db, int $tenantId, array $membership, int $caseId,
    string $category, string $description, array $file,
    ?string $idempotencyKey = null, ?callable $mover = null, array $link = []
): array {
    [$alertId, $clinicalEntryId, $historyEntryId] =
        hogcare_attachment_link($link);
    $linked = $alertId !== null || $clinicalEntryId !== null
        || $historyEntryId !== null;
    if ($linked
        && ($idempotencyKey === null || $idempotencyKey === '')) {
        throw new HogcareAttachmentException('Ungültige Anfrage.', 400);
    }
    $access = hogcare_attachment_upload_access($db, $tenantId, $membership, $caseId, $alertId);
    // Verknuepfte Bilder: Kategorie folgt der Verknuepfung, nie
    // frei waehlbar; umgekehrt brauchen die Kategorien ein Ziel.
    if ($alertId !== null) $category = 'auffaelligkeit';
    if ($clinicalEntryId !== null) $category = 'behandlung';
    if ($historyEntryId !== null) $category = 'beobachtung';
    if (!isset(HOGCARE_ATTACHMENT_CATEGORIES[$category])
        || ($alertId === null && $category === 'auffaelligkeit')
        || ($clinicalEntryId === null && $category === 'behandlung')
        || ($historyEntryId === null && $category === 'beobachtung')) {
        throw new HogcareAttachmentException('Bitte eine Kategorie wählen.', 422);
    }
    // Beschreibung steht an Meldung/Eintrag, nicht doppelt am Bild.
    if ($linked) $description = '';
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
    if ($linked && !str_starts_with($mime, 'image/')) {
        throw new HogcareAttachmentException(
            'An Meldungen, Einträge und Beobachtungen können nur Bilder angehängt werden (JPG, PNG, WebP).', 422);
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
            $existing = hogcare_attachment_idempotent_existing(
                $db, $tenantId, $idempotencyKey, $caseId, $hash,
                    $alertId, $clinicalEntryId, $historyEntryId,
                    ['membershipId' => (int)$membership['id'],
                     'category' => $category, 'description' => $description]);
            if ($existing !== null) {
                return ['attachment' => hogcare_attachment_dto($existing), 'replayed' => true];
            }
        }

        // Erst nach dem Replay: Abschluss/entschiedene Meldung/
        // korrigierter Eintrag blockieren neue Bilder, nicht die
        // Wiederholung eines bereits gespeicherten Uploads.
        if (($access['case']['status'] ?? 'aktiv') !== 'aktiv') {
            throw new HogcareAttachmentException(
                'Der Fall ist abgeschlossen. Anhänge sind nur lesbar.', 409);
        }
        hogcare_attachment_link_target(
            $db, $tenantId, $membership, $caseId, $alertId,
            $clinicalEntryId, $historyEntryId, true);
        $stationStmt = $db->prepare('SELECT id, name FROM stations WHERE tenant_id = ? AND id = ? LIMIT 1');
        $stationStmt->execute([$tenantId, (int)$access['case']['station_id']]);
        $station = $stationStmt->fetch(PDO::FETCH_ASSOC);
        if (!$station) throw new DomainException('case_not_found');

        $storageKey = hogcare_attachment_storage_key($station, $access['case'], $mime, $extension);
        $target = hogcare_attachment_file_path($storageKey);
        // Guard zuerst und fail-closed: der Hauptordner liegt im
        // Document Root, ohne wirksamen .htaccess-Guard darf keine
        // Datei (und kein Zielordner) angelegt werden.
        $storageRoot = hogcare_attachment_storage_root();
        hogcare_attachment_ensure_storage_guard($storageRoot);
        hogcare_attachment_ensure_private_directory(
            $storageRoot, dirname($target));

        $db->beginTransaction();
        $committed = false;
        try {
            // Frische Rollen + Fallzeile sperren, danach Zugriff,
            // Status und Verknuepfung erneut pruefen (Abschluss/
            // Uebergabe/Rollenentzug dazwischen zaehlen).
            if (function_exists('hogcare_write_actor')) {
                $fresh = hogcare_write_actor(
                    $db, $tenantId, (int)$membership['id'],
                    isset($membership['userId']) ? (int)$membership['userId'] : null);
                if ($fresh === null) throw new DomainException('case_not_found');
                $membership = $fresh;
            }
            $lockedCase = hogcare_case_find($db, $tenantId, $caseId, true);
            $access = hogcare_attachment_upload_access($db, $tenantId, $membership, $caseId, $alertId);
            if ((($lockedCase['status'] ?? $access['case']['status'] ?? 'aktiv')) !== 'aktiv') {
                throw new HogcareAttachmentException(
                    'Der Fall ist abgeschlossen. Anhänge sind nur lesbar.', 409);
            }
            // Verknuepfung unter der Sperre erneut pruefen: Meldung
            // kann inzwischen entschieden, Eintrag korrigiert sein.
            hogcare_attachment_link_target(
                $db, $tenantId, $membership, $caseId, $alertId,
                $clinicalEntryId, $historyEntryId, true);
            // Idempotenz unter der Sperre erneut pruefen: ein
            // paralleler gleicher Upload kann inzwischen committet
            // haben; das ist ein Replay, kein Unique-Fehler (500).
            if ($idempotencyKey !== null && $idempotencyKey !== '') {
                $existing = hogcare_attachment_idempotent_existing(
                    $db, $tenantId, $idempotencyKey, $caseId, $hash,
                    $alertId, $clinicalEntryId, $historyEntryId,
                    ['membershipId' => (int)$membership['id'],
                     'category' => $category, 'description' => $description]);
                if ($existing !== null) {
                    $db->rollBack();
                    return ['attachment' => hogcare_attachment_dto($existing), 'replayed' => true];
                }
            }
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
            if ($linked) {
                $linkQuota = $db->prepare(
                    'SELECT COUNT(*) FROM case_attachments WHERE tenant_id = ? AND '
                    . ($alertId !== null ? 'alert_id = ?'
                        : ($clinicalEntryId !== null
                            ? 'clinical_entry_id = ?' : 'history_entry_id = ?')));
                $linkQuota->execute([$tenantId,
                    $alertId ?? $clinicalEntryId ?? $historyEntryId]);
                if ((int)$linkQuota->fetchColumn() >= HOGCARE_ATTACHMENT_MAX_PER_LINK) {
                    throw new HogcareAttachmentException(
                        'Für diese Meldung bzw. diesen Eintrag sind keine weiteren Bilder möglich (Limit erreicht).', 409);
                }
            }
            // Re-encodierte Bilder sind Temp-Dateien, keine Uploads:
            // move_uploaded_file wuerde sie ablehnen. Nur das
            // unveraenderte PDF kommt direkt aus dem Upload.
            $move = $mover ?? ($cleaned !== null
                ? hogcare_attachment_move_cleaned(...)
                : static fn(string $from, string $to): bool => move_uploaded_file($from, $to));
            if (!$move($source, $target) || !@chmod($target, 0600)) {
                throw new HogcareAttachmentException(
                    'Dateispeicher ist nicht verfügbar. Bitte den Betreiber kontaktieren.', 500);
            }
            try {
                $db->prepare(
                    'INSERT INTO case_attachments
                       (tenant_id, case_id, alert_id, clinical_entry_id,
                        history_entry_id, category, description,
                        original_name, mime_type, size_bytes, sha256, storage_key,
                        uploaded_by_membership_id, idempotency_key)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([
                    $tenantId, $caseId, $alertId, $clinicalEntryId,
                    $historyEntryId,
                    $category, $description === '' ? null : $description,
                    $originalName, $mime, $size, $hash, $storageKey,
                    (int)$membership['id'],
                    $idempotencyKey === null || $idempotencyKey === '' ? null : $idempotencyKey,
                ]);
            } catch (PDOException $error) {
                // Gleicher Key parallel in einem anderen Fall: die
                // Unique-Verletzung ist ein Konflikt, kein 500.
                if ((string)$error->getCode() === '23000'
                    && (str_contains($error->getMessage(), 'uq_attachment_tenant_idempotency')
                        || str_contains($error->getMessage(), 'case_attachments.tenant_id'))) {
                    throw new HogcareAttachmentException(
                        'Dieser Upload wurde bereits mit anderen Angaben gespeichert. Bitte laden Sie die Seite neu.', 409);
                }
                throw $error;
            }
            $attachmentId = (int)$db->lastInsertId();
            hogcare_case_assignment_audit($db, $tenantId, (int)$membership['userId'],
                'case.attachment_created', $caseId,
                ['attachment_id' => $attachmentId, 'kind' => $category,
                 'alert_id' => $alertId,
                 'clinical_entry_id' => $clinicalEntryId,
                 'history_entry_id' => $historyEntryId],
                'case_attachment');
            // Ab hier ist der Ausgang mehrdeutig: commit() kann
            // serverseitig durchgehen und trotzdem werfen (z. B.
            // Verbindungsabbruch beim Zurueckmelden). Die Datei
            // bleibt dann liegen (ggf. Waise zur Nachbereinigung),
            // statt eine committete Zeile ins Leere zeigen zu lassen.
            $committed = true;
            $db->commit();
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            // Nach Commit-Versuch nicht loeschen: Zeile koennte
            // trotz Fehler committet sein, Waisen-Datei ist
            // harmloser als eine Zeile ins Leere.
            if (!$committed && is_file($target)) @unlink($target);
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

/**
 * Stern als Aktenfoto setzen/entfernen (Anhaenge-Tab): nur
 * Bilder, nur aktive Akte, nur mit Fallzugriff. Meldungsbilder
 * nur fuer Station/Melder (Sichtbarkeit wie Liste/Download);
 * der Stern aendert diese Sichtbarkeit nicht, andere sehen im
 * Aktenfoto den Fallback. Genau ein Stern je Akte, Wechsel in
 * einer Transaktion unter der Fall-Sperre, Audit nur IDs.
 */
function hogcare_attachments_set_cover(
    PDO $db, int $tenantId, array $membership, int $caseId,
    int $attachmentId, bool $isCasePhoto
): array {
    if ($attachmentId < 1) {
        throw new HogcareAttachmentException('Bitte prüfen Sie die Eingaben.', 400);
    }
    $db->beginTransaction();
    try {
        if (function_exists('hogcare_write_actor')) {
            $fresh = hogcare_write_actor(
                $db, $tenantId, (int)$membership['id'],
                isset($membership['userId']) ? (int)$membership['userId'] : null);
            if ($fresh === null) throw new DomainException('case_not_found');
            $membership = $fresh;
        }
        $lockedCase = hogcare_case_find($db, $tenantId, $caseId, true);
        if ($lockedCase === null) throw new DomainException('case_not_found');
        hogcare_attachment_access($db, $tenantId, $membership, $caseId);
        if ((string)($lockedCase['status'] ?? 'aktiv') !== 'aktiv') {
            throw new HogcareAttachmentException(
                'Der Fall ist abgeschlossen. Anhänge sind nur lesbar.', 409);
        }
        $stmt = $db->prepare(
            'SELECT * FROM case_attachments
             WHERE tenant_id = ? AND case_id = ? AND id = ? LIMIT 1');
        $stmt->execute([$tenantId, $caseId, $attachmentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new HogcareAttachmentException('Anhang nicht gefunden.', 404);
        }
        if (!str_starts_with((string)$row['mime_type'], 'image/')) {
            throw new HogcareAttachmentException(
                'Nur ein Bild kann Aktenfoto sein, kein Dokument.', 422);
        }
        $alertId = ($row['alert_id'] ?? null) === null
            ? null : (int)$row['alert_id'];
        if ($alertId !== null
            && !hogcare_attachment_is_staff($membership['roles'])) {
            $target = hogcare_attachment_link_target(
                $db, $tenantId, $membership, $caseId, $alertId, null, null, false);
            if ((int)$target['reporter_membership_id'] !== (int)$membership['id']) {
                throw new HogcareAttachmentException('Anhang nicht gefunden.', 404);
            }
        }
        $db->prepare(
            'UPDATE case_attachments SET is_case_photo = 0
             WHERE tenant_id = ? AND case_id = ? AND is_case_photo = 1'
        )->execute([$tenantId, $caseId]);
        if ($isCasePhoto) {
            $db->prepare(
                'UPDATE case_attachments SET is_case_photo = 1
                 WHERE tenant_id = ? AND case_id = ? AND id = ?'
            )->execute([$tenantId, $caseId, $attachmentId]);
        }
        hogcare_case_assignment_audit($db, $tenantId, (int)$membership['userId'],
            $isCasePhoto ? 'case.attachment_cover_set'
                : 'case.attachment_cover_cleared',
            $caseId, ['attachment_id' => $attachmentId], 'case_attachment');
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
    $stmt = $db->prepare(
        'SELECT a.*, u.display_name AS uploaded_by_name FROM case_attachments a
         JOIN tenant_memberships m ON m.tenant_id = a.tenant_id AND m.id = a.uploaded_by_membership_id
         JOIN users u ON u.id = m.user_id
         WHERE a.tenant_id = ? AND a.case_id = ? AND a.id = ? LIMIT 1');
    $stmt->execute([$tenantId, $caseId, $attachmentId]);
    return [
        'attachment' => hogcare_attachment_dto($stmt->fetch(PDO::FETCH_ASSOC)),
        'coverAttachmentId' => $isCasePhoto ? $attachmentId : null,
    ];
}

/**
 * Anhang loeschen (roter Muelleimer im Anhaenge-Tab, nur nach
 * Bestaetigung in der UI): nur aktive Akte und nur mit
 * Fallzugriff; loeschen darf, wer hochgeladen hat, plus Admin/
 * Stationsleitung. Meldungsbilder bleiben fuer andere als
 * Station/Melder unsichtbar (404 statt Existenzverrat), sichtbare
 * fremde Uploads ohne Loeschrecht bekommen 403. DB-Zeile und
 * Audit laufen in einer Transaktion unter der Fall-Sperre; die
 * Datei wird erst nach dem Commit entfernt, damit keine Zeile
 * ins Leere zeigt. Fehlt die Datei schon (Altbestand), wird die
 * Zeile trotzdem entfernt; schlaegt das Entfernen fehl, bleibt
 * eine unerreichbare Waise im geschuetzten Storage (Log), der
 * Anhang ist weg. War das Bild Aktenfoto, gilt danach wieder
 * der Fallback (aeltestes Eingangs-/unverknuepftes Bild).
 */
function hogcare_attachments_delete(
    PDO $db, int $tenantId, array $membership, int $caseId,
    int $attachmentId
): array {
    if ($attachmentId < 1) {
        throw new HogcareAttachmentException('Bitte prüfen Sie die Eingaben.', 400);
    }
    $storageKey = null;
    $db->beginTransaction();
    try {
        if (function_exists('hogcare_write_actor')) {
            $fresh = hogcare_write_actor(
                $db, $tenantId, (int)$membership['id'],
                isset($membership['userId']) ? (int)$membership['userId'] : null);
            if ($fresh === null) throw new DomainException('case_not_found');
            $membership = $fresh;
        }
        $lockedCase = hogcare_case_find($db, $tenantId, $caseId, true);
        if ($lockedCase === null) throw new DomainException('case_not_found');
        hogcare_attachment_access($db, $tenantId, $membership, $caseId);
        if ((string)($lockedCase['status'] ?? 'aktiv') !== 'aktiv') {
            throw new HogcareAttachmentException(
                'Der Fall ist abgeschlossen. Anhänge sind nur lesbar.', 409);
        }
        $stmt = $db->prepare(
            'SELECT * FROM case_attachments
             WHERE tenant_id = ? AND case_id = ? AND id = ? LIMIT 1');
        $stmt->execute([$tenantId, $caseId, $attachmentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new HogcareAttachmentException('Anhang nicht gefunden.', 404);
        }
        $alertId = ($row['alert_id'] ?? null) === null
            ? null : (int)$row['alert_id'];
        if ($alertId !== null
            && !hogcare_attachment_is_staff($membership['roles'])) {
            $target = hogcare_attachment_link_target(
                $db, $tenantId, $membership, $caseId, $alertId, null, null, false);
            if ((int)$target['reporter_membership_id'] !== (int)$membership['id']) {
                throw new HogcareAttachmentException('Anhang nicht gefunden.', 404);
            }
        }
        if ((int)$row['uploaded_by_membership_id'] !== (int)$membership['id']
            && array_intersect($membership['roles'],
                ['admin', 'stationsleitung']) === []) {
            throw new HogcareAttachmentException(
                'Diesen Anhang darf nur löschen, wer ihn hochgeladen hat, '
                . 'oder Admin/Stationsleitung.', 403);
        }
        $storageKey = (string)$row['storage_key'];
        $db->prepare(
            'DELETE FROM case_attachments
             WHERE tenant_id = ? AND case_id = ? AND id = ?'
        )->execute([$tenantId, $caseId, $attachmentId]);
        hogcare_case_assignment_audit($db, $tenantId, (int)$membership['userId'],
            'case.attachment_deleted', $caseId,
            ['attachment_id' => $attachmentId,
             'kind' => (string)$row['category'],
             'alert_id' => $alertId,
             'clinical_entry_id' => ($row['clinical_entry_id'] ?? null) === null
                 ? null : (int)$row['clinical_entry_id'],
             'history_entry_id' => ($row['history_entry_id'] ?? null) === null
                 ? null : (int)$row['history_entry_id']],
            'case_attachment');
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
    // Erst nach dem Commit die Datei entfernen (s. o.). Key aus
    // der DB trotzdem gegen Traversal pruefen; ungueltiger Key
    // loescht nichts ausserhalb des Storage.
    try {
        $path = hogcare_attachment_delete_path((string)$storageKey);
        if ($path !== null && !@unlink($path)) {
            error_log('hogcare attachment file delete failed: ' . $attachmentId);
        }
    } catch (HogcareAttachmentException) {
        error_log('hogcare attachment delete invalid key: ' . $attachmentId);
    }
    return ['deleted' => true, 'attachmentId' => $attachmentId];
}

/**
 * Anhang nur nach Fallzugriff; fremd/nicht zugewiesen/Labor = 404.
 * Ausnahme: Bilder der eigenen Auffaelligkeitsmeldung bleiben fuer
 * den Melder lesbar, auch nach Uebergabe des Falls (#215).
 */
function hogcare_attachments_find(PDO $db, int $tenantId, array $membership, int $caseId, int $attachmentId): array {
    hogcare_attachment_assert_no_labor($membership);
    $stmt = $db->prepare(
        'SELECT * FROM case_attachments WHERE tenant_id = ? AND case_id = ? AND id = ? LIMIT 1');
    $stmt->execute([$tenantId, $caseId, $attachmentId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new HogcareAttachmentException('Anhang nicht gefunden.', 404);
    try {
        hogcare_attachment_access($db, $tenantId, $membership, $caseId);
        $alertId = ($row['alert_id'] ?? null) === null ? null : (int)$row['alert_id'];
        if ($alertId !== null
            && !hogcare_attachment_is_staff($membership['roles'])) {
            $target = hogcare_attachment_link_target(
                $db, $tenantId, $membership, $caseId, $alertId, null, null, false);
            if ((int)$target['reporter_membership_id'] !== (int)$membership['id']) {
                throw new HogcareAttachmentException('Anhang nicht gefunden.', 404);
            }
        }
    } catch (DomainException $error) {
        $alertId = ($row['alert_id'] ?? null) === null ? null : (int)$row['alert_id'];
        if ($alertId === null) throw $error;
        $target = hogcare_attachment_link_target(
            $db, $tenantId, $membership, $caseId, $alertId, null, null, false);
        if ((int)$target['reporter_membership_id'] !== (int)$membership['id']) {
            throw $error;
        }
    }
    // Kein Symlink-Folgen bei der Auslieferung: geprueftes Handle
    // statt blossem Pfad (s. hogcare_attachment_open_existing).
    $opened = hogcare_attachment_open_existing((string)$row['storage_key']);
    return ['row' => $row, 'path' => $opened['path'],
        'handle' => $opened['handle'], 'size' => $opened['size']];
}
