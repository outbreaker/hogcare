<?php
declare(strict_types=1);

$targetDirectory = $argv[1] ?? '';
if ($targetDirectory === '' || !is_dir($targetDirectory)) {
    fwrite(STDERR, "Deploy-Paket-Verzeichnis fehlt.\n");
    exit(1);
}

$config = [];
foreach (['DB_HOST', 'DB_DATABASE', 'DB_USER', 'DB_PASSWORD'] as $name) {
    $value = getenv($name);
    if ($value === false || $value === '') {
        fwrite(STDERR, "Datenbank-Secrets unvollständig; Runtime-Konfiguration nicht erzeugt.\n");
        exit(1);
    }
    $config[$name] = $value;
}

// Optional: Passwort-Reset-Mail (#122). Beide Variablen zusammen
// oder keine: halb gesetzte/ungueltige Konfiguration bricht den
// Deploy fail-closed ab, statt still ohne Mailversand zu laufen
// (Admin-Reset-Link bleibt Fallback, wenn beide fehlen).
$mailFromRaw = getenv('HOGCARE_MAIL_FROM');
$mailFromNameRaw = getenv('HOGCARE_MAIL_FROM_NAME');
$publicUrlRaw = getenv('HOGCARE_PUBLIC_URL');
// Nur Whitespace ist gesetzt, aber leer: fail-closed ablehnen statt
// still als "keine Mail-Konfiguration" zu behandeln.
foreach ([$mailFromRaw, $mailFromNameRaw, $publicUrlRaw] as $raw) {
    if ($raw !== false && $raw !== '' && trim($raw) === '') {
        fwrite(STDERR, "HOGCARE_MAIL_FROM/HOGCARE_MAIL_FROM_NAME/HOGCARE_PUBLIC_URL ungueltig (nur Whitespace).\n");
        exit(1);
    }
}
$mailFrom = $mailFromRaw === false ? '' : trim($mailFromRaw);
// Optionaler Absendername (#122): nur zusammen mit der
// Mail-Konfiguration, sonst fail-closed statt still ignoriert.
$mailFromName = $mailFromNameRaw === false ? '' : trim($mailFromNameRaw);
$publicUrl = $publicUrlRaw === false ? '' : trim($publicUrlRaw);
if (($mailFrom === '') !== ($publicUrl === '') || ($mailFromName !== '' && $mailFrom === '')) {
    fwrite(STDERR, "HOGCARE_MAIL_FROM und HOGCARE_PUBLIC_URL muessen zusammen gesetzt sein; HOGCARE_MAIL_FROM_NAME nur zusammen mit ihnen.\n");
    exit(1);
}
if ($mailFrom !== '') {
    $parts = parse_url($publicUrl);
    // parse_url liefert IPv6-Hosts mit Klammern, z. B. [::1].
    $host = is_array($parts) ? strtolower((string)($parts['host'] ?? '')) : '';
    if (str_starts_with($host, '[') && str_ends_with($host, ']')) $host = substr($host, 1, -1);
    $isLocal = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
    // Whitespace/Steuerzeichen in der URL ablehnen, auch am Rand
    // (Rohwert pruefen, trim wuerde sie sonst still entfernen).
    // Backslash ebenfalls ablehnen: Browser deuten ihn in speziellen
    // URLs als Schraegstrich um, der Host koennte abweichen.
    $urlOk = preg_match('/[\x00-\x20\x7F\\\\]/', (string)$publicUrlRaw) !== 1
        && filter_var($publicUrl, FILTER_VALIDATE_URL) !== false
        && is_array($parts) && !empty($parts['host'])
        && !isset($parts['user']) && !isset($parts['pass'])
        && !isset($parts['query']) && !isset($parts['fragment'])
        && (($parts['scheme'] ?? '') === 'https' || (($parts['scheme'] ?? '') === 'http' && $isLocal));
    // Absendername: keine Steuerzeichen/Zeilenumbrueche (Header-
    // Injection), keine spitzen Klammern, Laenge begrenzt. Umlaute
    // sind erlaubt und werden beim Versand RFC-2047-kodiert.
    // Rohwert pruefen: trim wuerde fuehrende/abschliessende CR/LF
    // sonst still entfernen statt fail-closed abzulehnen. Ungueltiges
    // UTF-8 ebenfalls hier ablehnen, sonst wuerde der Deploy laufen,
    // aber jeder Mailversand spaeter still uebersprungen.
    $nameOk = $mailFromName === ''
        || (strlen($mailFromName) <= 100
            && preg_match('//u', (string)$mailFromNameRaw) === 1
            && preg_match('/[\x00-\x1F\x7F<>]/', (string)$mailFromNameRaw) !== 1);
    if (strlen($mailFrom) > 190 || filter_var($mailFrom, FILTER_VALIDATE_EMAIL) === false || !$urlOk || !$nameOk) {
        fwrite(STDERR, "HOGCARE_MAIL_FROM/HOGCARE_MAIL_FROM_NAME/HOGCARE_PUBLIC_URL ungueltig (Absender-E-Mail, Absendername ohne Steuerzeichen/<> , kanonische HTTPS-URL ohne Zugangsdaten/Query/Fragment).\n");
        exit(1);
    }
    $config['HOGCARE_MAIL_FROM'] = $mailFrom;
    if ($mailFromName !== '') $config['HOGCARE_MAIL_FROM_NAME'] = $mailFromName;
    $config['HOGCARE_PUBLIC_URL'] = $publicUrl;
}

// Optional: Hauptordner fuer Anhaenge (#29) wie bei FeWoDashboard
// im Document Root (Vorschau hogcare.test/hogcare-storage,
// Produktion hogcare/hogcare-storage), per .htaccess-Guard
// geschuetzt. Ohne Wert leitet die API hogcare-storage im
// Document Root ab. Gesetzt darf der Wert relativ zum
// Webspace-Root (Parent des Document Roots) oder absolut sein;
// Punktsegmente/Backslashes/Steuerzeichen brechen fail-closed ab,
// statt still an unerwarteter Stelle abzulegen. Die Runtime
// prueft zusaetzlich, dass im Document Root nur exakt
// hogcare-storage erlaubt ist. Der Workflow muss das Secret erst
// durchreichen (Owner), bis dahin gilt der Default.
$storageRaw = getenv('HOGCARE_STORAGE_PATH');
if ($storageRaw !== false && $storageRaw !== '') {
    $storagePath = rtrim(trim($storageRaw), '/');
    $segments = explode('/', trim($storagePath, '/'));
    $segmentsOk = $segments !== [] && array_filter(
        $segments,
        static fn(string $segment): bool =>
            $segment === '' || $segment === '.' || $segment === '..',
    ) === [];
    if ($storagePath === '' || !$segmentsOk
        || str_contains($storagePath, '\\')
        || preg_match('/^[A-Za-z]:\//', $storagePath) === 1
        || preg_match('/[\x00-\x1F\x7F]/', $storageRaw) === 1) {
        fwrite(STDERR, "HOGCARE_STORAGE_PATH ungueltig (relativ zum Webspace-Root oder absolut, ohne Punktsegmente erforderlich).\n");
        exit(1);
    }
    $config['HOGCARE_STORAGE_PATH'] = $storagePath;
}

$configFile = rtrim($targetDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'hogcare-config.php';
$contents = "<?php\ndeclare(strict_types=1);\n\nreturn " . var_export($config, true) . ";\n";
if (file_put_contents($configFile, $contents, LOCK_EX) === false) {
    fwrite(STDERR, "Runtime-Konfiguration konnte nicht ins Deploy-Paket geschrieben werden.\n");
    exit(1);
}
if (!chmod($configFile, 0600)) {
    unlink($configFile);
    fwrite(STDERR, "Berechtigungen der Runtime-Konfiguration konnten nicht gesetzt werden.\n");
    exit(1);
}
