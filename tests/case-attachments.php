<?php
declare(strict_types=1);
// Anhaenge (#29): Storage ausserhalb Webroot (FeWoDashboard-Muster),
// Rechte ueber hogcare_case_access, Typ/Groesse, EXIF-Strip,
// Idempotenz, Traversal-Schutz. Bewusst keine Finder-Tabelle.
// Storage strikt im Website-Root: Test nutzt hogcare-storage
// in public/ (Document Root des Repo-Layouts), Cleanup unten.
$storage = dirname(__DIR__) . '/public/hogcare-storage';
putenv('HOGCARE_STORAGE_PATH=' . $storage);
require_once __DIR__ . '/../public/api/case-attachments-lib.php';
set_exception_handler(static function (Throwable $e): void {
    fwrite(STDERR, '::error title=Anhaenge-Test::' . $e::class . ': ' . $e->getMessage()
        . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n");
    exit(1);
});
function assertTrue(bool $c, string $m): void {
    if (!$c) { fwrite(STDERR, "::error title=Anhaenge-Test::FAIL: $m\n"); exit(1); }
}
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "case attachments tests ok (sqlite skipped)\n"; exit(0);
}
$db = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY)');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, display_name TEXT, is_active INTEGER NOT NULL DEFAULT 1)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
  is_active INTEGER NOT NULL DEFAULT 1, offboarded_at TEXT, offboard_label TEXT, UNIQUE(tenant_id, id))');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)');
$db->exec('CREATE TABLE stations (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, UNIQUE(tenant_id, id))');
$db->exec("CREATE TABLE cases (id INTEGER PRIMARY KEY, tenant_id INTEGER, station_id INTEGER,
  case_number TEXT, status TEXT NOT NULL DEFAULT 'aktiv', UNIQUE(tenant_id, id))");
$db->exec('CREATE TABLE case_assignments (id INTEGER PRIMARY KEY, tenant_id INTEGER, case_id INTEGER,
  membership_id INTEGER, phase TEXT, ended_at TEXT)');
$db->exec('CREATE TABLE case_alerts (id INTEGER PRIMARY KEY, tenant_id INTEGER, case_id INTEGER,
  reporter_membership_id INTEGER, status TEXT)');
$db->exec('CREATE TABLE case_clinical_entries (id INTEGER PRIMARY KEY, tenant_id INTEGER, case_id INTEGER,
  entry_type TEXT, entry_kind TEXT, author_membership_id INTEGER, corrects_entry_id INTEGER)');
$db->exec('CREATE TABLE case_history_entries (id INTEGER PRIMARY KEY, tenant_id INTEGER, case_id INTEGER,
  entry_type TEXT, entry_kind TEXT, author_membership_id INTEGER, corrects_entry_id INTEGER)');
$db->exec('CREATE TABLE case_attachments (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL,
  case_id INTEGER NOT NULL, alert_id INTEGER, clinical_entry_id INTEGER,
  history_entry_id INTEGER, is_case_photo INTEGER NOT NULL DEFAULT 0,
  category TEXT NOT NULL, description TEXT, original_name TEXT NOT NULL,
  mime_type TEXT NOT NULL, size_bytes INTEGER NOT NULL, sha256 TEXT NOT NULL, storage_key TEXT NOT NULL,
  uploaded_by_membership_id INTEGER NOT NULL, idempotency_key TEXT,
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE(storage_key), UNIQUE(tenant_id, idempotency_key))');
$db->exec('CREATE TABLE audit_events (id INTEGER PRIMARY KEY, tenant_id INTEGER, actor_user_id INTEGER,
  action TEXT, event_type TEXT, entity_type TEXT, entity_id TEXT, metadata TEXT)');
$db->exec('INSERT INTO tenants VALUES (1),(2)');
$db->exec("INSERT INTO users (id, display_name) VALUES (1,'Demo Station'),(2,'Demo Innen'),
  (3,'Demo Aussen'),(4,'Demo Labor'),(5,'Demo Tierarzt'),(6,'Demo Admin')");
$db->exec('INSERT INTO tenant_memberships (id, tenant_id, user_id) VALUES (1,1,1),(2,1,2),(3,1,3),(4,1,4),(5,1,5),(6,1,6)');
$db->exec("INSERT INTO membership_roles VALUES (1,'stationspersonal'),(2,'innenpaeppler'),
  (3,'aussenpaeppler'),(4,'labor'),(5,'tierarzt'),(6,'admin')");
$db->exec("INSERT INTO stations VALUES (1,1,'Demo-Station Süd'),(2,2,'Demo-Station Süd')");
$db->exec("INSERT INTO cases VALUES (1,1,1,'2026-DEMO-0001','aktiv'),(2,1,1,'2026-DEMO-0002','abgeschlossen')");
$db->exec("INSERT INTO case_assignments VALUES (1,1,1,2,'innen',NULL)");
$db->exec("INSERT INTO case_alerts VALUES (1,1,1,2,'offen'),(2,1,1,2,'entschieden'),(3,1,2,2,'offen')");
$db->exec("INSERT INTO case_clinical_entries VALUES (1,1,1,'treatment','normal',2,NULL),
  (2,1,1,'treatment','normal',1,NULL),(3,1,1,'treatment','correction',2,1),
  (4,1,1,'treatment','void',2,NULL),(5,1,1,'diagnosis','normal',1,NULL),
  (6,1,1,'finding','normal',1,NULL),(7,1,1,'woundcare','normal',1,NULL),
  (8,1,1,'control','normal',1,NULL)");
$db->exec("INSERT INTO case_history_entries VALUES
  (1,1,1,'observation','normal',2,NULL),(2,1,1,'weight','normal',2,NULL),
  (3,1,1,'observation','correction',2,1),(4,1,1,'observation','void',2,NULL),
  (5,1,1,'observation','normal',1,NULL),(6,1,2,'observation','normal',2,NULL)");

$station = ['id' => 1, 'userId' => 1, 'roles' => ['stationspersonal']];
$assigned = ['id' => 2, 'userId' => 2, 'roles' => ['innenpaeppler']];
$unassigned = ['id' => 3, 'userId' => 3, 'roles' => ['aussenpaeppler']];
$lab = ['id' => 4, 'userId' => 4, 'roles' => ['labor']];
$vet = ['id' => 5, 'userId' => 5, 'roles' => ['tierarzt']];
$mover = static fn(string $from, string $to): bool => rename($from, $to);
$upload = static function (string $name, string $content): array {
    $tmp = tempnam(sys_get_temp_dir(), 'hogcare-upload-');
    file_put_contents($tmp, $content);
    return ['tmp_name' => $tmp, 'name' => $name, 'size' => strlen($content), 'error' => UPLOAD_ERR_OK];
};
// 1x1 PNG.
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAAC0lEQVR4nGNgAAIAAAUAAXpeqz8AAAAASUVORK5CYII=');

// Segment-Sanitizing: kein Traversal aus DB-Werten.
assertTrue(hogcare_attachment_segment('../../etc/passwd', 'x') === 'etc-passwd', 'segment traversal');
assertTrue(hogcare_attachment_segment('Demo-Station Süd', 'x') === 'Demo-Station-Sued', 'segment umlaut');
assertTrue(hogcare_attachment_storage_root() === $storage, 'storage root aus env');
// Runtime-Validierung: Punktsegmente, Steuerzeichen, Windows-
// Pfade und andere Ordner im Document Root fallen raus; relativ
// zum Webspace-Root ist erlaubt (FeWo-Muster).
foreach (['../public', './storage', 'hogcare.test/pr-250/storage',
          '/tmp/../public', "/tmp/sto\x01rage",
          'C:/uploads', 'C:\\uploads', '\\\\server\\share', '\\tmp\\storage'] as $badPath) {
    putenv('HOGCARE_STORAGE_PATH=' . $badPath);
    try {
        hogcare_attachment_storage_root('/srv/www/hogcare.test/pr-250');
        assertTrue(false, 'storage pfad abgelehnt: ' . $badPath);
    } catch (HogcareAttachmentException $e) { assertTrue($e->status === 500, 'storage pfad 500'); }
}
// Relativ erlaubt: Vorschau hogcare.test/hogcare-storage,
// Produktion hogcare/hogcare-storage, jeweils im Document Root.
putenv('HOGCARE_STORAGE_PATH=hogcare.test/hogcare-storage');
assertTrue(hogcare_attachment_storage_root('/srv/www/hogcare.test/pr-250')
    === '/srv/www/hogcare.test/hogcare-storage', 'storage relativ vorschau');
putenv('HOGCARE_STORAGE_PATH=hogcare/hogcare-storage');
assertTrue(hogcare_attachment_storage_root('/srv/www/hogcare')
    === '/srv/www/hogcare/hogcare-storage', 'storage relativ produktion');
// Absolut in den geschuetzten Hauptordner ebenfalls erlaubt,
// anderer Ordner im Document Root nicht.
putenv('HOGCARE_STORAGE_PATH=/srv/www/hogcare.test/hogcare-storage');
assertTrue(hogcare_attachment_storage_root('/srv/www/hogcare.test/pr-250')
    === '/srv/www/hogcare.test/hogcare-storage', 'storage absolut docroot');
putenv('HOGCARE_STORAGE_PATH=/srv/www/hogcare.test/anderer-ordner');
try {
    hogcare_attachment_storage_root('/srv/www/hogcare.test/pr-250');
    assertTrue(false, 'storage anderer docroot ordner abgelehnt');
} catch (HogcareAttachmentException $e) {
    assertTrue($e->status === 500, 'storage anderer docroot ordner 500');
}
// Default ohne Konfiguration: hogcare-storage im Document Root
// wie FeWoDashboard (Vorschau und Produktion getrennt).
putenv('HOGCARE_STORAGE_PATH=');
assertTrue(hogcare_attachment_storage_root('/srv/www/hogcare')
    === '/srv/www/hogcare/hogcare-storage', 'storage fallback prod');
assertTrue(hogcare_attachment_storage_root('/srv/www/hogcare.test/pr-250')
    === '/srv/www/hogcare.test/hogcare-storage', 'storage fallback vorschau');
putenv('HOGCARE_STORAGE_PATH=' . $storage);
// Strikt innerhalb des eigenen Website-Roots: kein ../ in andere
// Pages und kein Geschwisterordner ausserhalb.
foreach ([
    ['hogcare/hogcare-storage', '/srv/www/hogcare.test/pr-250'],
    ['hogcare.test/hogcare-storage', '/srv/www/hogcare'],
    ['hogcare-storage', '/srv/www/hogcare.test/pr-250'],
    ['/srv/www/hogcare-storage', '/srv/www/hogcare.test/pr-250'],
    ['/srv/www/hogcare/hogcare-storage', '/srv/www/hogcare.test/pr-250'],
] as [$badPath, $badAppRoot]) {
    putenv('HOGCARE_STORAGE_PATH=' . $badPath);
    try {
        hogcare_attachment_storage_root($badAppRoot);
        assertTrue(false, 'storage ausserhalb website-root abgelehnt: ' . $badPath);
    } catch (HogcareAttachmentException $e) {
        assertTrue($e->status === 500, 'storage ausserhalb website-root 500');
    }
}
putenv('HOGCARE_STORAGE_PATH=' . $storage);
// Upload Foto durch Station: Ablage Hauptordner/Station-ID/Akte/fotos.
$created = hogcare_attachments_create($db, 1, $station, 1, 'eingang', 'Demo-Foto',
    $upload('eingang.png', $png), 'attachment-key-0001', $mover);
assertTrue($created['replayed'] === false, 'upload neu');
assertTrue($created['attachment']['categoryLabel'] === 'Eingang', 'kategorie label');
$key = (string)$db->query('SELECT storage_key FROM case_attachments')->fetchColumn();
assertTrue((bool)preg_match('#^Demo-Station-Sued-1/2026-DEMO-0001/fotos/[a-f0-9]{48}\.png$#', $key),
    'storage key struktur: ' . $key);
$path = hogcare_attachment_file_path($key);
assertTrue(is_file($path), 'datei im storage');
assertTrue((fileperms($path) & 0777) === 0600, 'datei 0600');
assertTrue(is_file($storage . '/.htaccess'), 'htaccess guard');
assertTrue(file_get_contents($storage . '/.htaccess') === "Require all denied\n",
    'htaccess guard inhalt');
assertTrue(is_file($storage . '/index.html')
    && file_get_contents($storage . '/index.html') === '', 'index guard');
// Guard ist Vertraulichkeitsgrenze (Storage im Document Root):
// manipulierter Inhalt oder blockierte Schutzdatei brechen den
// Upload fail-closed ab, statt ungeschuetzt zu speichern.
$attachmentCount = (int)$db->query('SELECT COUNT(*) FROM case_attachments')->fetchColumn();
file_put_contents($storage . '/.htaccess', "Require all granted\n");
try {
    hogcare_attachments_create($db, 1, $station, 1, 'verlauf', '',
        $upload('guard.png', $png), null, $mover);
    assertTrue(false, 'guard manipuliert upload verboten');
} catch (HogcareAttachmentException $e) {
    assertTrue($e->status === 500, 'guard manipuliert 500');
}
assertTrue((int)$db->query('SELECT COUNT(*) FROM case_attachments')->fetchColumn()
    === $attachmentCount, 'guard manipuliert keine db zeile');
file_put_contents($storage . '/.htaccess', "Require all denied\n");
unlink($storage . '/index.html');
mkdir($storage . '/index.html');
try {
    hogcare_attachments_create($db, 1, $station, 1, 'verlauf', '',
        $upload('guard.png', $png), null, $mover);
    assertTrue(false, 'guard blockiert upload verboten');
} catch (HogcareAttachmentException $e) {
    assertTrue($e->status === 500, 'guard blockiert 500');
}
assertTrue((int)$db->query('SELECT COUNT(*) FROM case_attachments')->fetchColumn()
    === $attachmentCount, 'guard blockiert keine db zeile');
rmdir($storage . '/index.html');
hogcare_attachment_ensure_storage_guard($storage);
assertTrue(is_file($storage . '/index.html'), 'guard wiederhergestellt');
// Zu offene Rechte vorhandener Ordner werden vor dem Upload auf
// 0700 korrigiert (Hauptordner und Station/Akte/fotos), statt
// ungeschuetzt weiterzuschreiben.
chmod($storage, 0755);
$caseDir = dirname($path);
chmod($caseDir, 0777);
chmod(dirname($caseDir), 0777);
chmod(dirname(dirname($caseDir)), 0777);
hogcare_attachments_create($db, 1, $station, 1, 'verlauf', '',
    $upload('rechte.png', $png), null, $mover);
foreach ([$storage, dirname(dirname($caseDir)), dirname($caseDir), $caseDir] as $dir) {
    clearstatcache(true, $dir);
    assertTrue((fileperms($dir) & 0777) === 0700, 'ordner 0700: ' . $dir);
}
// DTO ohne Storage-Key/Pfad.
assertTrue(!isset($created['attachment']['storageKey']), 'dto ohne storage key');

// Replay gleicher Key+Inhalt, Konflikt bei anderem Inhalt.
$replay = hogcare_attachments_create($db, 1, $station, 1, 'eingang', 'Demo-Foto',
    $upload('eingang.png', $png), 'attachment-key-0001', $mover);
assertTrue($replay['replayed'] === true
    && $replay['attachment']['id'] === $created['attachment']['id'], 'replay');
try {
    hogcare_attachments_create($db, 1, $station, 1, 'eingang', 'Demo-Foto',
        $upload('bericht.pdf', "%PDF-1.4\nDemo\n"), 'attachment-key-0001', $mover);
    assertTrue(false, 'idempotenz konflikt');
} catch (HogcareAttachmentException $e) { assertTrue($e->status === 409, 'idempotenz konflikt 409'); }

// PDF durch zugeordneten Paeppler + Tierarzt lesen; Liste ohne Finder.
$pdf = hogcare_attachments_create($db, 1, $assigned, 1, 'tierarzt', '',
    $upload('../bericht.pdf', "%PDF-1.4\nDemo\n"), null, $mover);
assertTrue($pdf['attachment']['originalName'] === 'bericht.pdf', 'originalname basename');
$pdfKey = (string)$db->query('SELECT storage_key FROM case_attachments WHERE id = ' . (int)$pdf['attachment']['id'])->fetchColumn();
assertTrue(str_contains($pdfKey, '/dokumente/'), 'pdf in dokumente');
assertTrue(count(hogcare_attachments_list($db, 1, $vet, 1)['attachments']) === 3, 'tierarzt liest liste');
$found = hogcare_attachments_find($db, 1, $assigned, 1, (int)$pdf['attachment']['id']);
assertTrue(is_file($found['path']), 'download pfad nach rechtepruefung');
assertTrue(stream_get_contents($found['handle']) === "%PDF-1.4\nDemo\n",
    'download handle inhalt');
fclose($found['handle']);
// Symlink mit gueltigem Dateinamen darf nie nach ausserhalb des
// Storage zeigen: Auslieferung 404 statt fremder Datei, und das
// Loeschen-Pfadziel bleibt der Link selbst (Ziel unangetastet).
$pdfPath = hogcare_attachment_file_path($pdfKey);
$outside = tempnam(sys_get_temp_dir(), 'hogcare-outside-');
file_put_contents($outside, 'geheim');
rename($pdfPath, $pdfPath . '.bak');
symlink($outside, $pdfPath);
try {
    hogcare_attachments_find($db, 1, $assigned, 1, (int)$pdf['attachment']['id']);
    assertTrue(false, 'symlink download verboten');
} catch (HogcareAttachmentException $e) {
    assertTrue($e->status === 404, 'symlink download 404');
}
assertTrue(hogcare_attachment_delete_path($pdfKey) === $pdfPath,
    'symlink delete pfad ist link selbst');
unlink($pdfPath);
rename($pdfPath . '.bak', $pdfPath);
unlink($outside);
// Auch ein Symlink als Ordner-Komponente wird nicht gefolgt.
$caseDirLink = dirname(dirname($pdfPath));
rename($caseDirLink, $caseDirLink . '.bak');
symlink(dirname($caseDirLink . '.bak'), $caseDirLink);
try {
    hogcare_attachments_find($db, 1, $assigned, 1, (int)$pdf['attachment']['id']);
    assertTrue(false, 'ordner-symlink download verboten');
} catch (HogcareAttachmentException $e) {
    assertTrue($e->status === 404, 'ordner-symlink download 404');
}
assertTrue(hogcare_attachment_delete_path($pdfKey) === null,
    'ordner-symlink delete pfad null');
unlink($caseDirLink);
rename($caseDirLink . '.bak', $caseDirLink);
// Nicht zugeordnet + Labor + cross-tenant: 404, Existenz verborgen.
foreach ([$unassigned, $lab] as $member) {
    try {
        hogcare_attachments_list($db, 1, $member, 1);
        assertTrue(false, 'fremd/labor liste verboten');
    } catch (DomainException $e) { assertTrue(true, 'fremd/labor 404'); }
    try {
        hogcare_attachments_find($db, 1, $member, 1, (int)$pdf['attachment']['id']);
        assertTrue(false, 'fremd/labor download verboten');
    } catch (DomainException $e) { assertTrue(true, 'fremd/labor download 404'); }
}
try {
    hogcare_attachments_list($db, 2, $station, 1);
    assertTrue(false, 'cross tenant');
} catch (DomainException $e) { assertTrue(true, 'cross tenant 404'); }

// Unerlaubte Typen: PHP/SVG als Bild getarnt, falsche Erweiterung.
foreach ([['shell.php', '<?php echo 1;'], ['bild.svg', '<svg onload=alert(1)>'],
          ['foto.jpg', $png], ['bericht.pdf', 'kein pdf'],
          ['bericht.pdf', "<?php echo 1; ?>%PDF-1.4\n"]] as [$name, $content]) {
    try {
        hogcare_attachments_create($db, 1, $station, 1, 'sonstiges', '',
            $upload($name, $content), null, $mover);
        assertTrue(false, "typ abgelehnt $name");
    } catch (HogcareAttachmentException $e) { assertTrue($e->status === 422, "typ 422 $name"); }
}
// Zu gross + abgeschlossener Fall + falsche Kategorie.
try {
    hogcare_attachments_create($db, 1, $station, 1, 'sonstiges', '',
        $upload('gross.pdf', "%PDF-1.4\n" . str_repeat('x', HOGCARE_ATTACHMENT_MAX_BYTES)), null, $mover);
    assertTrue(false, 'zu gross');
} catch (HogcareAttachmentException $e) { assertTrue($e->status === 413, 'zu gross 413'); }
try {
    hogcare_attachments_create($db, 1, $station, 2, 'verlauf', '',
        $upload('foto.png', $png), null, $mover);
    assertTrue(false, 'abgeschlossen');
} catch (HogcareAttachmentException $e) { assertTrue($e->status === 409, 'abgeschlossen 409'); }
try {
    hogcare_attachments_create($db, 1, $station, 1, 'unbekannt', '',
        $upload('foto.png', $png), null, $mover);
    assertTrue(false, 'kategorie');
} catch (HogcareAttachmentException $e) { assertTrue($e->status === 422, 'kategorie 422'); }
// Traversal-Key aus DB wird nie Pfad, auch nicht mit gueltigem Rest.
foreach (['../../etc/passwd',
          '../x/fotos/' . str_repeat('a', 48) . '.jpg',
          'station/../fotos/' . str_repeat('a', 48) . '.jpg',
          './x/fotos/' . str_repeat('a', 48) . '.jpg'] as $badKey) {
    try {
        hogcare_attachment_file_path($badKey);
        assertTrue(false, 'traversal key: ' . $badKey);
    } catch (HogcareAttachmentException $e) { assertTrue($e->status === 404, 'traversal key 404'); }
}
// Bild ohne injizierten Mover: re-encodierte Temp-Datei muss mit dem
// Default-Mover im Storage landen (move_uploaded_file wuerde sie
// ablehnen, weil sie kein Upload ist).
$defaultMoved = hogcare_attachments_create($db, 1, $station, 1, 'verlauf', '',
    $upload('verlauf.png', $png), 'attachment-key-default-mover');
assertTrue($defaultMoved['replayed'] === false, 'default mover bild');
$defaultKey = (string)$db->query('SELECT storage_key FROM case_attachments WHERE id = '
    . (int)$defaultMoved['attachment']['id'])->fetchColumn();
assertTrue(is_file(hogcare_attachment_file_path($defaultKey)), 'default mover datei im storage');
// EXIF-Orientierungen 4/5/7 vollstaendig (nicht nur horizontal).
if (extension_loaded('gd')) {
    $probe = static function (int $orientation): array {
        $img = imagecreatetruecolor(2, 1);
        imagesetpixel($img, 0, 0, imagecolorallocate($img, 255, 0, 0));
        imagesetpixel($img, 1, 0, imagecolorallocate($img, 0, 0, 255));
        $out = hogcare_attachment_apply_orientation($img, $orientation);
        $pixels = [];
        for ($y = 0; $y < imagesy($out); $y++) {
            for ($x = 0; $x < imagesx($out); $x++) {
                $pixels[] = ((imagecolorat($out, $x, $y) >> 16) & 0xFF) > 128 ? 'R' : 'B';
            }
        }
        return [imagesx($out), imagesy($out), $pixels];
    };
    // 5 Transpose: 2x1 -> 1x2, rot oben, blau unten.
    assertTrue($probe(5) === [1, 2, ['R', 'B']], 'exif 5 transpose');
    // 7 Transverse: 2x1 -> 1x2, blau oben, rot unten.
    assertTrue($probe(7) === [1, 2, ['B', 'R']], 'exif 7 transverse');
    // 4 vertikal spiegeln: Zeile bleibt, Reihenfolge unveraendert.
    assertTrue($probe(4) === [2, 1, ['R', 'B']], 'exif 4 vertikal');
}
// Orientierung ohne EXIF-Erweiterung: eigener APP1-Parser, beide
// Byte-Reihenfolgen, kein EXIF = 1 (nicht still ueberspringen).
$exifJpeg = static function (bool $littleEndian, int $orientation): string {
    $u16 = static fn(int $v): string => pack($littleEndian ? 'v' : 'n', $v);
    $u32 = static fn(int $v): string => pack($littleEndian ? 'V' : 'N', $v);
    $tiff = ($littleEndian ? 'II' : 'MM') . $u16(42) . $u32(8)
        . $u16(1) . $u16(0x0112) . $u16(3) . $u32(1)
        . $u16($orientation) . "\0\0" . $u32(0);
    $segment = "Exif\0\0" . $tiff;
    $path = tempnam(sys_get_temp_dir(), 'hogcare-exif-test-');
    file_put_contents($path, "\xFF\xD8\xFF\xE1"
        . pack('n', strlen($segment) + 2) . $segment . "\xFF\xD9");
    return $path;
};
foreach ([[true, 6], [false, 8]] as [$littleEndian, $orientation]) {
    $path = $exifJpeg($littleEndian, $orientation);
    assertTrue(hogcare_attachment_jpeg_orientation($path) === $orientation,
        'exif parser ' . ($littleEndian ? 'little' : 'big') . ' endian');
    @unlink($path);
}
$noExif = tempnam(sys_get_temp_dir(), 'hogcare-exif-test-');
file_put_contents($noExif, "\xFF\xD8\xFF\xD9");
assertTrue(hogcare_attachment_jpeg_orientation($noExif) === 1, 'exif parser ohne exif');
@unlink($noExif);
// Bilder an Meldung + Behandlungseintrag (Migration 048):
// Kategorie folgt der Verknuepfung, DTO traegt die IDs.
$alertImage = hogcare_attachments_create($db, 1, $assigned, 1, 'verlauf', '',
    $upload('meldung.png', $png), 'attachment-key-alert', $mover, ['alertId' => 1]);
assertTrue($alertImage['attachment']['category'] === 'auffaelligkeit'
    && $alertImage['attachment']['alertId'] === 1
    && $alertImage['attachment']['clinicalEntryId'] === null, 'bild an meldung');
$clinicalImage = hogcare_attachments_create($db, 1, $station, 1, 'verlauf', '',
    $upload('behandlung.png', $png), 'attachment-key-clinical', $mover,
    ['clinicalEntryId' => 2]);
assertTrue($clinicalImage['attachment']['category'] === 'behandlung'
    && $clinicalImage['attachment']['clinicalEntryId'] === 2, 'bild an behandlung');
// Alle klinischen Arten (Diagnose/Befund/Wundversorgung/Kontrolle)
// nehmen Bilder, nicht nur Behandlung.
foreach ([5 => 'diagnose', 6 => 'befund', 7 => 'wundversorgung',
          8 => 'kontrolle'] as $entryId => $label) {
    $img = hogcare_attachments_create($db, 1, $station, 1, 'verlauf', '',
        $upload($label . '.png', $png), 'attachment-key-clinical-' . $entryId,
        $mover, ['clinicalEntryId' => $entryId]);
    assertTrue($img['attachment']['category'] === 'behandlung'
        && $img['attachment']['clinicalEntryId'] === $entryId,
        'bild an ' . $label);
}
// Beobachtung (Verlaufseintrag): Autor haengt an, Kategorie
// Beobachtung, DTO traegt die Verknuepfung. Eintrag 1 ist durch
// Korrektur 3 ersetzt, daher an der Korrektur (aktueller Kopf).
$observationImage = hogcare_attachments_create($db, 1, $assigned, 1,
    'verlauf', '', $upload('beobachtung.png', $png),
    'attachment-key-observation', $mover, ['historyEntryId' => 3]);
assertTrue($observationImage['attachment']['category'] === 'beobachtung'
    && $observationImage['attachment']['historyEntryId'] === 3
    && $observationImage['attachment']['alertId'] === null
    && $observationImage['attachment']['clinicalEntryId'] === null,
    'bild an beobachtung');
assertTrue(count(hogcare_attachments_list($db, 1, $station, 1,
    ['historyEntryId' => 3])['attachments']) === 1, 'liste beobachtungsbilder');
assertTrue(is_file(hogcare_attachments_find($db, 1, $vet, 1,
    (int)$observationImage['attachment']['id'])['path']),
    'tierarzt liest beobachtungsbild');
// Gefilterte Listen + Gesamtliste enthaelt verknuepfte Bilder.
assertTrue(count(hogcare_attachments_list($db, 1, $station, 1,
    ['alertId' => 1])['attachments']) === 1, 'liste meldungsbilder');
assertTrue(count(hogcare_attachments_list($db, 1, $station, 1,
    ['clinicalEntryId' => 2])['attachments']) === 1, 'liste behandlungsbilder');
// Melder liest eigene Meldungsbilder auch ohne Fallzugriff
// (nach Uebergabe), fremde Paeppler/Labor nicht.
assertTrue(count(hogcare_attachments_list($db, 1, $assigned, 1,
    ['alertId' => 1])['attachments']) === 1, 'melder liest meldungsbild');
$db->exec('DELETE FROM case_assignments WHERE id = 1');
$reporterList = hogcare_attachments_list($db, 1, $assigned, 1,
    ['alertId' => 1])['attachments'];
assertTrue(count($reporterList) === 1
    && (int)$reporterList[0]['id'] === (int)$alertImage['attachment']['id']
    && $reporterList[0]['alertId'] === 1,
    'melder liest nach uebergabe nur eigene meldungsbilder');
assertTrue(is_file(hogcare_attachments_find($db, 1, $assigned, 1,
    (int)$alertImage['attachment']['id'])['path']), 'melder download nach uebergabe');
// Unverknuepfter Anhang derselben Akte bleibt fuer den Melder
// ohne Fallzugriff unsichtbar (Liste oben) und nicht ladbar.
try {
    hogcare_attachments_find($db, 1, $assigned, 1,
        (int)$defaultMoved['attachment']['id']);
    assertTrue(false, 'melder unverknuepft download verboten');
} catch (DomainException $e) {
    assertTrue(true, 'melder unverknuepft download 404');
}
foreach ([$unassigned, $lab] as $member) {
    try {
        hogcare_attachments_list($db, 1, $member, 1, ['alertId' => 1]);
        assertTrue(false, 'fremd/labor meldungsbilder verboten');
    } catch (DomainException $e) { assertTrue(true, 'fremd/labor meldungsbilder 404'); }
}
$db->exec("INSERT INTO case_assignments VALUES (1,1,1,2,'innen',NULL)");
// PDF an Meldung, fremdes Ziel, entschiedene Meldung, fremder
// Melder/Autor, korrigierter + stornierter Eintrag: abgelehnt.
$linkRejects = [
    [$assigned, 'auffaelligkeit', 'bericht.pdf', "%PDF-1.4\nDemo\n", ['alertId' => 1], 422],
    [$assigned, 'auffaelligkeit', 'x.png', $png, ['alertId' => 3], 404],
    [$assigned, 'auffaelligkeit', 'x.png', $png, ['alertId' => 2], 409],
    [$station, 'auffaelligkeit', 'x.png', $png, ['alertId' => 1], 409],
    [$assigned, 'behandlung', 'x.png', $png, ['clinicalEntryId' => 2], 409],
    [$assigned, 'behandlung', 'x.png', $png, ['clinicalEntryId' => 1], 409],
    [$assigned, 'behandlung', 'x.png', $png, ['clinicalEntryId' => 4], 409],
    [$station, 'auffaelligkeit', 'x.png', $png, [], 422],
    [$station, 'beobachtung', 'x.png', $png, [], 422],
    [$assigned, 'beobachtung', 'bericht.pdf', "%PDF-1.4\nDemo\n", ['historyEntryId' => 3], 422],
    [$assigned, 'beobachtung', 'x.png', $png, ['historyEntryId' => 6], 404],
    [$assigned, 'beobachtung', 'x.png', $png, ['historyEntryId' => 1], 409],
    [$assigned, 'beobachtung', 'x.png', $png, ['historyEntryId' => 2], 409],
    [$assigned, 'beobachtung', 'x.png', $png, ['historyEntryId' => 4], 409],
    [$station, 'beobachtung', 'x.png', $png, ['historyEntryId' => 3], 409],
];
foreach ($linkRejects as $rejectIndex => [$member, $cat, $name, $content, $link, $status]) {
    try {
        hogcare_attachments_create($db, 1, $member, 1, $cat, '',
            $upload($name, $content), 'attachment-key-reject-' . $rejectIndex, $mover, $link);
        assertTrue(false, "verknuepfung abgelehnt $cat $status");
    } catch (HogcareAttachmentException $e) {
        assertTrue($e->status === $status, "verknuepfung $cat status $status");
    } catch (DomainException $e) {
        assertTrue($status === 404, "verknuepfung $cat 404");
    }
}
// Meldungsbilder erben Meldungs-Sichtbarkeit: Tierarzt hat
// Fallzugriff, sieht fremdes Meldungsbild aber nirgends.
$vetList = hogcare_attachments_list($db, 1, $vet, 1)['attachments'];
assertTrue(array_filter($vetList,
    static fn(array $a): bool => $a['alertId'] !== null) === [],
    'tierarzt ohne meldungsbild in liste');
try {
    hogcare_attachments_list($db, 1, $vet, 1, ['alertId' => 1]);
    assertTrue(false, 'tierarzt meldungsbilder verboten');
} catch (DomainException $e) { assertTrue(true, 'tierarzt meldungsbilder 404'); }
try {
    hogcare_attachments_find($db, 1, $vet, 1, (int)$alertImage['attachment']['id']);
    assertTrue(false, 'tierarzt meldungsbild download verboten');
} catch (HogcareAttachmentException $e) {
    assertTrue($e->status === 404, 'tierarzt meldungsbild download 404');
}
// Verknuepfter Upload ohne Idempotenz-Key ist ungueltig.
try {
    hogcare_attachments_create($db, 1, $assigned, 1, 'auffaelligkeit', '',
        $upload('ohne-key.png', $png), null, $mover, ['alertId' => 1]);
    assertTrue(false, 'verknuepft ohne key');
} catch (HogcareAttachmentException $e) {
    assertTrue($e->status === 400, 'verknuepft ohne key 400');
}
// Replay desselben Uploads geht auch nach Entscheidung durch,
// neue Bilder an entschiedener Meldung nicht (oben 409).
$db->exec("UPDATE case_alerts SET status = 'entschieden' WHERE id = 1");
$alertReplay = hogcare_attachments_create($db, 1, $assigned, 1, 'auffaelligkeit', '',
    $upload('meldung.png', $png), 'attachment-key-alert', $mover, ['alertId' => 1]);
assertTrue($alertReplay['replayed'] === true, 'replay nach entscheidung');
$db->exec("UPDATE case_alerts SET status = 'offen' WHERE id = 1");
// Idempotenz-Key mit anderer Verknuepfung ist Konflikt.
try {
    hogcare_attachments_create($db, 1, $assigned, 1, 'behandlung', '',
        $upload('meldung.png', $png), 'attachment-key-alert', $mover,
        ['clinicalEntryId' => 3]);
    assertTrue(false, 'idempotenz verknuepfung konflikt');
} catch (HogcareAttachmentException $e) {
    assertTrue($e->status === 409, 'idempotenz verknuepfung 409');
}

// Melder laedt nach Uebergabe (kein Fallzugriff mehr) weiter an
// die eigene offene Meldung hoch (Copilot); fremde nicht.
$db->exec('DELETE FROM case_assignments WHERE id = 1');
$handoverImage = hogcare_attachments_create($db, 1, $assigned, 1,
    'auffaelligkeit', '', $upload('nach-uebergabe.png', $png),
    'attachment-key-handover', $mover, ['alertId' => 1]);
assertTrue($handoverImage['replayed'] === false, 'melder upload nach uebergabe');
try {
    hogcare_attachments_create($db, 1, $unassigned, 1,
        'auffaelligkeit', '', $upload('fremd.png', $png),
        'attachment-key-foreign-reporter', $mover, ['alertId' => 1]);
    assertTrue(false, 'fremder melder upload verboten');
} catch (DomainException $e) { assertTrue(true, 'fremder melder upload 404'); }
$db->exec("INSERT INTO case_assignments VALUES (1,1,1,2,'innen',NULL)");

// Batch verknuepfte Bilder: eine Abfrage, Sichtbarkeit je Ziel.
$batch = hogcare_attachments_linked_batch($db, 1, $station,
    [['alertId' => 1], ['clinicalEntryId' => 2], ['alertId' => 999],
     ['historyEntryId' => 3]])['linked'];
assertTrue(count($batch['alert:1']) >= 2 && count($batch['clinical:2']) === 1
    && count($batch['history:3']) === 1
    && $batch['alert:999'] === [], 'batch station');
$batchVet = hogcare_attachments_linked_batch($db, 1, $vet,
    [['alertId' => 1], ['clinicalEntryId' => 2]])['linked'];
assertTrue($batchVet['alert:1'] === [] && count($batchVet['clinical:2']) === 1,
    'batch tierarzt ohne meldungsbild');
$db->exec('DELETE FROM case_assignments WHERE id = 1');
$batchReporter = hogcare_attachments_linked_batch($db, 1, $assigned,
    [['alertId' => 1], ['clinicalEntryId' => 2]])['linked'];
assertTrue(count($batchReporter['alert:1']) >= 2
    && $batchReporter['clinical:2'] === [], 'batch melder nach uebergabe');
$batchLab = hogcare_attachments_linked_batch($db, 1, $lab,
    [['alertId' => 1], ['clinicalEntryId' => 2],
     ['historyEntryId' => 3]])['linked'];
assertTrue($batchLab['alert:1'] === [] && $batchLab['clinical:2'] === []
    && $batchLab['history:3'] === [], 'batch labor leer');
$batchVet = hogcare_attachments_linked_batch($db, 1, $vet,
    [['historyEntryId' => 3]])['linked'];
assertTrue(count($batchVet['history:3']) === 1, 'batch tierarzt beobachtung');
$db->exec("INSERT INTO case_assignments VALUES (1,1,1,2,'innen',NULL)");

// Aktenfoto-Batch fuer Listen-Karten: Eingangsbild der Akte,
// fremde Faelle/Labor leer statt Existenzverrat, verknuepfte
// Bilder und PDF nie Aktenfoto.
$covers = hogcare_attachments_cover_batch($db, 1, $station, [1, 2, 999])['covers'];
assertTrue($covers[1]['id'] === $created['attachment']['id']
    && $covers[1]['category'] === 'eingang'
    && $covers[2] === null && $covers[999] === null, 'cover station eingang');
$coversLab = hogcare_attachments_cover_batch($db, 1, $lab, [1])['covers'];
assertTrue($coversLab[1] === null, 'cover labor leer');
$coversUnassigned = hogcare_attachments_cover_batch($db, 1, $unassigned, [1])['covers'];
assertTrue($coversUnassigned[1] === null, 'cover fremd leer');
$coversVet = hogcare_attachments_cover_batch($db, 1, $vet, [1])['covers'];
assertTrue($coversVet[1]['id'] === $created['attachment']['id'],
    'cover tierarzt mit fallzugriff');

// Stern/Aktenfoto (Migration 050): Liste traegt Herkunft aller
// Anhaenge (allgemein/Meldung/Behandlung/Beobachtung), Stern an
// Behandlungsbild gewinnt gegen Eingangs-Fallback, Wechsel auf
// Meldungsbild bleibt fuer Tierarzt unsichtbar (Fallback),
// PDF/Fremde/Labor/abgeschlossene Akte abgelehnt.
$allOrigins = array_unique(array_column(
    hogcare_attachments_list($db, 1, $station, 1)['attachments'], 'origin'));
sort($allOrigins);
assertTrue($allOrigins === ['allgemein', 'auffaelligkeit', 'behandlung',
    'beobachtung'], 'liste alle herkuenfte');
$starred = hogcare_attachments_set_cover($db, 1, $station, 1,
    (int)$clinicalImage['attachment']['id'], true);
assertTrue($starred['attachment']['isCasePhoto'] === true
    && $starred['coverAttachmentId'] === (int)$clinicalImage['attachment']['id'],
    'stern behandlungsbild');
assertTrue(hogcare_attachments_cover_batch($db, 1, $vet, [1])['covers'][1]['id']
    === (int)$clinicalImage['attachment']['id'], 'cover stern behandlung tierarzt');
assertTrue(hogcare_attachments_list($db, 1, $station, 1)['coverAttachmentId']
    === (int)$clinicalImage['attachment']['id'], 'liste cover id');
hogcare_attachments_set_cover($db, 1, $station, 1,
    (int)$alertImage['attachment']['id'], true);
assertTrue((int)$db->query('SELECT COUNT(*) FROM case_attachments '
    . 'WHERE tenant_id = 1 AND case_id = 1 AND is_case_photo = 1')
    ->fetchColumn() === 1, 'genau ein stern');
assertTrue(hogcare_attachments_cover_batch($db, 1, $station, [1])['covers'][1]['id']
    === (int)$alertImage['attachment']['id'], 'cover stern meldung station');
assertTrue(hogcare_attachments_cover_batch($db, 1, $vet, [1])['covers'][1]['id']
    === (int)$created['attachment']['id'],
    'cover stern meldung tierarzt fallback kein leak');
try {
    hogcare_attachments_set_cover($db, 1, $vet, 1,
        (int)$alertImage['attachment']['id'], true);
    assertTrue(false, 'tierarzt stern meldungsbild verboten');
} catch (HogcareAttachmentException $e) {
    assertTrue($e->status === 404, 'tierarzt stern meldungsbild 404');
}
try {
    hogcare_attachments_set_cover($db, 1, $station, 1,
        (int)$pdf['attachment']['id'], true);
    assertTrue(false, 'pdf stern verboten');
} catch (HogcareAttachmentException $e) {
    assertTrue($e->status === 422, 'pdf stern 422');
}
foreach ([$unassigned, $lab] as $member) {
    try {
        hogcare_attachments_set_cover($db, 1, $member, 1,
            (int)$created['attachment']['id'], true);
        assertTrue(false, 'fremd/labor stern verboten');
    } catch (DomainException $e) { assertTrue(true, 'fremd/labor stern 404'); }
}
try {
    hogcare_attachments_set_cover($db, 1, $station, 2,
        (int)$created['attachment']['id'], true);
    assertTrue(false, 'stern fremde/abgeschlossene akte verboten');
} catch (HogcareAttachmentException $e) {
    assertTrue($e->status === 409, 'stern abgeschlossen 409');
}
hogcare_attachments_set_cover($db, 1, $station, 1,
    (int)$alertImage['attachment']['id'], false);
assertTrue(hogcare_attachments_cover_batch($db, 1, $station, [1])['covers'][1]['id']
    === (int)$created['attachment']['id'], 'stern entfernt fallback eingang');

// Loeschen (roter Muelleimer + Bestaetigung in der UI): nur
// Uploader oder Admin/Stationsleitung, nur aktive Akte,
// Meldungsbild fuer Tierarzt unsichtbar (404), Labor/fremd 404,
// Datei und Zeile weg, Stern-Bild loeschen -> Fallback.
$listStation = hogcare_attachments_list($db, 1, $station, 1)['attachments'];
$canDeleteById = array_column($listStation, 'canDelete', 'id');
assertTrue(($canDeleteById[(int)$created['attachment']['id']] ?? null) === true,
    'liste canDelete eigener upload');
assertTrue(($canDeleteById[(int)$pdf['attachment']['id']] ?? null) === false,
    'liste canDelete fremder upload stationspersonal nein');
try {
    hogcare_attachments_delete($db, 1, $station, 1,
        (int)$pdf['attachment']['id']);
    assertTrue(false, 'stationspersonal fremden anhang loeschen verboten');
} catch (HogcareAttachmentException $e) {
    assertTrue($e->status === 403, 'fremder upload loeschen 403');
}
try {
    hogcare_attachments_delete($db, 1, $vet, 1,
        (int)$alertImage['attachment']['id']);
    assertTrue(false, 'tierarzt meldungsbild loeschen verboten');
} catch (HogcareAttachmentException $e) {
    assertTrue($e->status === 404, 'tierarzt meldungsbild loeschen 404');
}
foreach ([$unassigned, $lab] as $member) {
    try {
        hogcare_attachments_delete($db, 1, $member, 1,
            (int)$created['attachment']['id']);
        assertTrue(false, 'fremd/labor loeschen verboten');
    } catch (DomainException $e) { assertTrue(true, 'fremd/labor loeschen 404'); }
}
try {
    hogcare_attachments_delete($db, 1, $station, 2,
        (int)$created['attachment']['id']);
    assertTrue(false, 'loeschen abgeschlossene akte verboten');
} catch (HogcareAttachmentException $e) {
    assertTrue($e->status === 409, 'loeschen abgeschlossen 409');
}
// Stern-Bild loeschen: Zeile + Datei weg, Cover faellt zurueck.
hogcare_attachments_set_cover($db, 1, $station, 1,
    (int)$clinicalImage['attachment']['id'], true);
$clinicalKey = (string)$db->query(
    'SELECT storage_key FROM case_attachments WHERE id = '
    . (int)$clinicalImage['attachment']['id'])->fetchColumn();
$clinicalPath = hogcare_attachment_file_path($clinicalKey);
assertTrue(is_file($clinicalPath), 'datei vor loeschen da');
$deleted = hogcare_attachments_delete($db, 1, $station, 1,
    (int)$clinicalImage['attachment']['id']);
assertTrue($deleted['deleted'] === true
    && !is_file($clinicalPath)
    && (int)$db->query('SELECT COUNT(*) FROM case_attachments WHERE id = '
        . (int)$clinicalImage['attachment']['id'])->fetchColumn() === 0,
    'anhang zeile und datei geloescht');
assertTrue(hogcare_attachments_cover_batch($db, 1, $station, [1])['covers'][1]['id']
    === (int)$created['attachment']['id'], 'cover fallback nach stern-loeschen');
try {
    hogcare_attachments_delete($db, 1, $station, 1,
        (int)$clinicalImage['attachment']['id']);
    assertTrue(false, 'erneut loeschen verboten');
} catch (HogcareAttachmentException $e) {
    assertTrue($e->status === 404, 'erneut loeschen 404');
}
// Admin darf fremde Uploads loeschen (Aufraeumen).
$admin = ['id' => 6, 'userId' => 6, 'roles' => ['admin']];
hogcare_attachments_delete($db, 1, $admin, 1,
    (int)$pdf['attachment']['id']);
assertTrue((int)$db->query('SELECT COUNT(*) FROM case_attachments WHERE id = '
    . (int)$pdf['attachment']['id'])->fetchColumn() === 0,
    'admin loescht fremden anhang');
assertTrue((int)$db->query("SELECT COUNT(*) FROM audit_events "
    . "WHERE action = 'case.attachment_deleted'")->fetchColumn() === 2,
    'audit loeschen nur ids');

// Audit ohne Dateiname/Freitext.
$audit = (string)$db->query('SELECT metadata FROM audit_events LIMIT 1')->fetchColumn();
assertTrue(!str_contains($audit, 'eingang.png') && !str_contains($audit, 'Demo-Foto'), 'audit ohne pii');

// Test-Storage in public/ wieder entfernen.
$cleanup = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($storage, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST);
foreach ($cleanup as $item) {
    $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
}
rmdir($storage);

echo "case attachments tests ok\n";
