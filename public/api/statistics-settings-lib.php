<?php
declare(strict_types=1);

/**
 * Legacy-Shim (#259): Die fruehere Statistik-Einstellung ist in die
 * Berechtigungsmatrix umgezogen. Diese Datei wird bewusst weiter
 * ausgeliefert, damit der Prod-Deploy ohne --delete die alte,
 * schreibende Implementierung ueberschreibt statt sie aufrufbar zu
 * lassen. Kein Bootstrap, keine Authentifizierung, kein DB-Zugriff
 * und kein Schreibpfad: Jede Anfrage endet fail-closed mit 410.
 * Erst nach einem geprueften Remote-Cleanup duerfen Shim und
 * Allowlist-Eintraege gemeinsam entfernt werden.
 */
http_response_code(410);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
echo json_encode(
    ['error' => 'Diese Funktion wurde in die Berechtigungsmatrix verschoben.'],
    JSON_UNESCAPED_UNICODE
);
