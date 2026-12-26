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

// Optional: Passwort-Reset-Mail (Copilot #123). Nur uebernehmen, wenn gesetzt.
foreach (['HOGCARE_MAIL_FROM', 'HOGCARE_PUBLIC_URL'] as $name) {
    $value = getenv($name);
    if ($value !== false && $value !== '') { $config[$name] = $value; }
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
