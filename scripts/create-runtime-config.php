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
$publicUrlRaw = getenv('HOGCARE_PUBLIC_URL');
// Nur Whitespace ist gesetzt, aber leer: fail-closed ablehnen statt
// still als "keine Mail-Konfiguration" zu behandeln.
foreach ([$mailFromRaw, $publicUrlRaw] as $raw) {
    if ($raw !== false && $raw !== '' && trim($raw) === '') {
        fwrite(STDERR, "HOGCARE_MAIL_FROM/HOGCARE_PUBLIC_URL ungueltig (nur Whitespace).\n");
        exit(1);
    }
}
$mailFrom = $mailFromRaw === false ? '' : trim($mailFromRaw);
$publicUrl = $publicUrlRaw === false ? '' : trim($publicUrlRaw);
if (($mailFrom === '') !== ($publicUrl === '')) {
    fwrite(STDERR, "HOGCARE_MAIL_FROM und HOGCARE_PUBLIC_URL muessen zusammen gesetzt sein.\n");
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
    if (strlen($mailFrom) > 190 || filter_var($mailFrom, FILTER_VALIDATE_EMAIL) === false || !$urlOk) {
        fwrite(STDERR, "HOGCARE_MAIL_FROM/HOGCARE_PUBLIC_URL ungueltig (Absender-E-Mail, kanonische HTTPS-URL ohne Zugangsdaten/Query/Fragment).\n");
        exit(1);
    }
    $config['HOGCARE_MAIL_FROM'] = $mailFrom;
    $config['HOGCARE_PUBLIC_URL'] = $publicUrl;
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
