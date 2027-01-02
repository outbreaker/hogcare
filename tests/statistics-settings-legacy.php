<?php
declare(strict_types=1);

function legacyAssert(bool $condition, string $message): void {
    if (!$condition) { fwrite(STDERR, "FAIL: $message\n"); exit(1); }
}

foreach (['statistics-settings.php', 'statistics-settings-lib.php'] as $file) {
    $path = __DIR__ . '/../public/api/' . $file;
    $source = (string)file_get_contents($path);
    legacyAssert(!str_contains($source, 'bootstrap.php'), "$file ohne Bootstrap");
    legacyAssert(!str_contains($source, 'auth-lib.php'), "$file ohne Authentifizierung");
    legacyAssert(!str_contains($source, 'hogcare_db'), "$file ohne DB-Zugriff");
    legacyAssert(!str_contains($source, 'tenant_statistics_settings'), "$file ohne Legacy-Schreibpfad");
    $output = [];
    $code = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($path), $output, $code);
    $data = json_decode(implode('', $output), true);
    legacyAssert($code === 0, "$file Shim laeuft");
    legacyAssert(($data['error'] ?? null) === 'Diese Funktion wurde in die Berechtigungsmatrix verschoben.',
        "$file legacy 410 shim");
}
$lib = (string)file_get_contents(__DIR__ . '/../public/api/statistics-settings-lib.php');
legacyAssert(str_contains($lib, 'http_response_code(410)'), 'Legacy-Endpunkt antwortet 410');
echo "statistics settings legacy shim tests ok\n";
