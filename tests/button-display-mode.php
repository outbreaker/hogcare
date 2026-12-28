<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/auth-lib.php';
function assertTrue(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }

// Decode: Default Icon, unbekannt/korrupt sicher auf Default.
assertTrue(hogcare_button_display_mode_decode(null) === 'icon', 'null = icon default');
assertTrue(hogcare_button_display_mode_decode('') === 'icon', 'leer = icon');
assertTrue(hogcare_button_display_mode_decode('icon') === 'icon', 'icon');
assertTrue(hogcare_button_display_mode_decode('icon-text') === 'icon-text', 'icon-text');
assertTrue(hogcare_button_display_mode_decode('text') === 'text', 'text');
assertTrue(hogcare_button_display_mode_decode('emoji') === 'icon', 'unbekannt = icon');
assertTrue(hogcare_button_display_mode_decode(42) === 'icon', 'zahl = icon');

// Validate: nur drei Modi.
foreach (['icon', 'icon-text', 'text'] as $mode) {
    assertTrue(hogcare_button_display_mode_validate($mode) === $mode, "gueltig $mode");
}
foreach ([null, '', 'ICON', 'icon_text', 42, ['icon']] as $bad) {
    $threw = false;
    try { hogcare_button_display_mode_validate($bad); } catch (InvalidArgumentException) { $threw = true; }
    assertTrue($threw, 'ungueltig abgelehnt: ' . json_encode($bad));
}

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { echo "button display mode tests ok (sqlite skipped)\n"; exit(0); }
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT, name TEXT)');
$db->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, password_hash TEXT, display_name TEXT, is_active INTEGER, button_display_mode TEXT NOT NULL DEFAULT 'icon')");
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, role_key TEXT, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT, mobile_nav_order TEXT)');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)');
$db->exec('CREATE TABLE stations (id INTEGER PRIMARY KEY, tenant_id INTEGER, slug TEXT, name TEXT, code TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE teams (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE team_members (team_id INTEGER, membership_id INTEGER, team_role TEXT)');
$db->exec("INSERT INTO tenants VALUES (1,'demo-ev','Demo e.V.')");
$db->exec("INSERT INTO users (id,email,display_name,is_active) VALUES (1,'a@example.invalid','A',1),(2,'b@example.invalid','B',1),(3,'c@example.invalid','C',0)");
$db->exec("INSERT INTO tenant_memberships VALUES (1,1,1,'member',1,NULL,NULL,NULL),(2,1,2,'member',1,NULL,NULL,NULL)");
$db->exec("INSERT INTO membership_roles VALUES (1,'labor'),(2,'innenpaeppler')");

// Default, Speichern nur eigener Nutzer, anderer unveraendert.
assertTrue(hogcare_button_display_mode($db, 1) === 'icon', 'default icon');
assertTrue(hogcare_save_button_display_mode($db, 1, 'text'), 'speichern eigener nutzer');
assertTrue(hogcare_button_display_mode($db, 1) === 'text', 'gespeichert text');
assertTrue(hogcare_button_display_mode($db, 2) === 'icon', 'anderer nutzer unveraendert');
$payload = hogcare_user_payload($db, ['id' => 1, 'email' => 'a@example.invalid', 'display_name' => 'A']);
assertTrue($payload['buttonDisplayMode'] === 'text', 'payload modus');
$payload2 = hogcare_user_payload($db, ['id' => 2, 'email' => 'b@example.invalid', 'display_name' => 'B']);
assertTrue($payload2['buttonDisplayMode'] === 'icon', 'payload anderer default');
// Deaktiviert/unbekannt: false, keine Aenderung.
assertTrue(!hogcare_save_button_display_mode($db, 3, 'text'), 'deaktiviert false');
assertTrue(!hogcare_save_button_display_mode($db, 99, 'text'), 'unbekannt false');
// Korrupter gespeicherter Wert faellt auf Default zurueck.
$db->exec("UPDATE users SET button_display_mode = 'kaputt' WHERE id = 1");
assertTrue(hogcare_button_display_mode($db, 1) === 'icon', 'korrupt = icon');

// Fehlende Spalte vor Migration 035: Lesen = Default, kein Fehler.
$legacy = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$legacy->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, is_active INTEGER)');
$legacy->exec('INSERT INTO users VALUES (1, 1)');
assertTrue(hogcare_button_display_mode($legacy, 1) === 'icon', 'legacy ohne spalte = icon');

// Endpoint-Ebene (Copilot #181): me.php als echter HTTP-Endpunkt gegen
// eine SQLite-Datei, analog tests/mobile-nav-order.php, damit Auth-,
// CSRF-, 422-/404-Mapping und Persistenz ueber die Session nicht nur
// die Lib-Funktionen pruefen.
$endpointDbFile = tempnam(sys_get_temp_dir(), 'hogcare-me-button-');
$endpointLogFile = tempnam(sys_get_temp_dir(), 'hogcare-me-button-log-');
$endpointProcess = null;
$endpointCleanup = static function () use (&$endpointProcess, $endpointDbFile, $endpointLogFile): void {
    if (is_resource($endpointProcess)) {
        proc_terminate($endpointProcess);
        proc_close($endpointProcess);
        $endpointProcess = null;
    }
    @unlink($endpointDbFile);
    @unlink($endpointLogFile);
};
register_shutdown_function($endpointCleanup);
try {
    $endpointDb = new PDO('sqlite:' . $endpointDbFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $endpointDb->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT, name TEXT)');
    $endpointDb->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, password_hash TEXT, display_name TEXT, is_active INTEGER, button_display_mode TEXT NOT NULL DEFAULT 'icon')");
    $endpointDb->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, role_key TEXT, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT, mobile_nav_order TEXT)');
    $endpointDb->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)');
    $endpointDb->exec('CREATE TABLE stations (id INTEGER PRIMARY KEY, tenant_id INTEGER, slug TEXT, name TEXT, code TEXT, is_active INTEGER)');
    $endpointDb->exec('CREATE TABLE teams (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, is_active INTEGER)');
    $endpointDb->exec('CREATE TABLE team_members (team_id INTEGER, membership_id INTEGER, team_role TEXT)');
    $endpointDb->exec('CREATE TABLE auth_sessions (id INTEGER PRIMARY KEY, user_id INTEGER, token_hash TEXT, csrf_hash TEXT, expires_at TEXT, revoked_at TEXT, last_seen_at TEXT)');
    $endpointDb->exec("INSERT INTO tenants VALUES (1,'demo-ev','Demo e.V.')");
    $endpointDb->exec("INSERT INTO users (id,email,display_name,is_active) VALUES (1,'a@example.invalid','A',1),(2,'b@example.invalid','B',1)");
    $endpointDb->exec("INSERT INTO tenant_memberships VALUES (1,1,1,'member',1,NULL,NULL,NULL),(2,1,2,'member',1,NULL,NULL,NULL)");
    $endpointDb->exec("INSERT INTO membership_roles VALUES (1,'labor'),(2,'innenpaeppler')");
    // Zwei Sessions fuer Nutzer 1 (erneute Anmeldung/anderes Geraet),
    // eine fuer Nutzer 2 (Isolation).
    $endpointSessions = [];
    foreach ([1, 1, 2] as $sessionUserId) {
        $token = hogcare_token();
        $csrf = hogcare_csrf_token($token);
        $endpointDb->prepare('INSERT INTO auth_sessions (user_id, token_hash, csrf_hash, expires_at, last_seen_at) VALUES (?, ?, ?, ?, CURRENT_TIMESTAMP)')
            ->execute([$sessionUserId, hogcare_token_hash($token), hogcare_token_hash($csrf), gmdate('Y-m-d H:i:s', time() + 86400)]);
        $endpointSessions[] = ['userId' => $sessionUserId, 'token' => $token, 'csrf' => $csrf];
    }
    $endpointDb = null;

    $endpointRequest = static function (string $base, string $method, ?array $payload, array $headers): array {
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $payload === null ? '' : json_encode($payload),
            'ignore_errors' => true,
            'timeout' => 5,
        ]]);
        $raw = @file_get_contents($base . '/api/me.php', false, $context);
        $status = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+ (\d+)#', $line, $m)) { $status = (int)$m[1]; }
        }
        return [$status, json_decode((string)$raw, true), (string)$raw];
    };
    $endpointCheck = static function (bool $condition, string $message): void {
        if (!$condition) { throw new RuntimeException($message); }
    };

    $endpointBase = null;
    for ($attempt = 0; $attempt < 5 && $endpointBase === null; $attempt++) {
        $port = random_int(20000, 45000);
        $env = array_merge((array)getenv(), [
            'DB_DRIVER' => 'sqlite',
            'DB_DATABASE' => $endpointDbFile,
            'HOGCARE_CONFIG' => $endpointDbFile . '.missing-config',
        ]);
        $endpointProcess = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', __DIR__ . '/../public'],
            [0 => ['pipe', 'r'], 1 => ['file', $endpointLogFile, 'a'], 2 => ['file', $endpointLogFile, 'a']],
            $pipes,
            null,
            $env
        );
        if (!is_resource($endpointProcess)) { continue; }
        fclose($pipes[0]);
        for ($i = 0; $i < 50; $i++) {
            [$status] = $endpointRequest('http://127.0.0.1:' . $port, 'GET', null, []);
            if ($status === 401) { $endpointBase = 'http://127.0.0.1:' . $port; break; }
            if (!proc_get_status($endpointProcess)['running']) { break; }
            usleep(100000);
        }
        if ($endpointBase === null) {
            proc_terminate($endpointProcess);
            proc_close($endpointProcess);
            $endpointProcess = null;
        }
    }
    $endpointCheck($endpointBase !== null, 'endpoint server startet: ' . (string)@file_get_contents($endpointLogFile));

    $headersFor = static fn(array $session): array => [
        'Content-Type: application/json',
        'X-Hogcare-Request: 1',
        'X-CSRF-Token: ' . $session['csrf'],
        'Cookie: ' . HOGCARE_SESSION_COOKIE . '=' . $session['token'],
    ];
    $cookieFor = static fn(array $session): array => [
        'Cookie: ' . HOGCARE_SESSION_COOKIE . '=' . $session['token'],
    ];
    [$sessionA, $sessionA2, $sessionB] = $endpointSessions;
    $checkDb = new PDO('sqlite:' . $endpointDbFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $storedMode = static fn(int $userId): mixed => $checkDb
        ->query('SELECT button_display_mode FROM users WHERE id = ' . $userId)->fetchColumn();

    // Default ueber die Session-Payload.
    [$status, $body] = $endpointRequest($endpointBase, 'GET', null, $cookieFor($sessionA));
    $endpointCheck($status === 200 && ($body['user']['buttonDisplayMode'] ?? null) === 'icon', "endpoint default icon, war $status");

    // Ohne Session 401, nichts gespeichert.
    [$status] = $endpointRequest($endpointBase, 'POST', ['buttonDisplayMode' => 'text'], [
        'Content-Type: application/json', 'X-Hogcare-Request: 1', 'X-CSRF-Token: ' . $sessionA['csrf'],
    ]);
    $endpointCheck($status === 401, "endpoint ohne session 401, war $status");
    $endpointCheck($storedMode(1) === 'icon', 'endpoint ohne session speichert nichts');

    // CSRF falsch/fehlt 403, nichts gespeichert.
    [$status, $body] = $endpointRequest($endpointBase, 'POST', ['buttonDisplayMode' => 'text'], [
        'Content-Type: application/json', 'X-Hogcare-Request: 1',
        'X-CSRF-Token: falsch',
        'Cookie: ' . HOGCARE_SESSION_COOKIE . '=' . $sessionA['token'],
    ]);
    $endpointCheck($status === 403 && ($body['code'] ?? null) === 'csrf_invalid', "endpoint csrf falsch 403, war $status");
    [$status, $body] = $endpointRequest($endpointBase, 'POST', ['buttonDisplayMode' => 'text'], [
        'Content-Type: application/json', 'X-Hogcare-Request: 1',
        'Cookie: ' . HOGCARE_SESSION_COOKIE . '=' . $sessionA['token'],
    ]);
    $endpointCheck($status === 403 && ($body['code'] ?? null) === 'csrf_invalid', "endpoint csrf fehlt 403, war $status");
    $endpointCheck($storedMode(1) === 'icon', 'endpoint csrf speichert nichts');

    // Ungueltige Modi 422, nichts gespeichert.
    foreach (['emoji', 'ICON', '', null, 42, ['icon']] as $bad) {
        [$status] = $endpointRequest($endpointBase, 'POST', ['buttonDisplayMode' => $bad], $headersFor($sessionA));
        $endpointCheck($status === 422, 'endpoint ungueltig 422 fuer ' . json_encode($bad) . ", war $status");
    }
    $endpointCheck($storedMode(1) === 'icon', 'endpoint ungueltig speichert nichts');

    // Gueltig speichern: Antwort, DB, anderer Nutzer unveraendert.
    [$status, $body] = $endpointRequest($endpointBase, 'POST', ['buttonDisplayMode' => 'text'], $headersFor($sessionA));
    $endpointCheck($status === 200 && ($body['buttonDisplayMode'] ?? null) === 'text', "endpoint speichern 200, war $status");
    $endpointCheck($storedMode(1) === 'text', 'endpoint speichert in db');
    $endpointCheck($storedMode(2) === 'icon', 'endpoint anderer nutzer unveraendert');

    // Persistenz ueber die Session: dieselbe und eine neue Session
    // desselben Nutzers sehen den Modus, Aenderung wirkt auf beide.
    [$status, $body] = $endpointRequest($endpointBase, 'GET', null, $cookieFor($sessionA));
    $endpointCheck($status === 200 && ($body['user']['buttonDisplayMode'] ?? null) === 'text', "endpoint persistenz session, war $status");
    [$status, $body] = $endpointRequest($endpointBase, 'GET', null, $cookieFor($sessionA2));
    $endpointCheck($status === 200 && ($body['user']['buttonDisplayMode'] ?? null) === 'text', "endpoint persistenz neue session, war $status");
    [$status, $body] = $endpointRequest($endpointBase, 'POST', ['buttonDisplayMode' => 'icon-text'], $headersFor($sessionA2));
    $endpointCheck($status === 200 && ($body['buttonDisplayMode'] ?? null) === 'icon-text', "endpoint speichern neue session 200, war $status");
    [$status, $body] = $endpointRequest($endpointBase, 'GET', null, $cookieFor($sessionA));
    $endpointCheck($status === 200 && ($body['user']['buttonDisplayMode'] ?? null) === 'icon-text', "endpoint persistenz zurueck, war $status");
    [$status, $body] = $endpointRequest($endpointBase, 'GET', null, $cookieFor($sessionB));
    $endpointCheck($status === 200 && ($body['user']['buttonDisplayMode'] ?? null) === 'icon', "endpoint isolation anderer nutzer, war $status");

    // 404 deaktiviert: Deaktivierung zwischen Auth-Pruefung und
    // Speichern (Race) laesst hogcare_save_button_display_mode false
    // liefern; der Trigger simuliert sie deterministisch ueber das
    // last_seen-Update der Session-Pruefung. Wert bleibt unveraendert.
    // Erst last_seen altern lassen (sonst feuert der Trigger schon auf
    // dieses Update), dann Trigger setzen: die Session-Pruefung im
    // POST aktualisiert last_seen und deaktiviert damit den Nutzer,
    // bevor gespeichert wird.
    $checkDb->exec("UPDATE auth_sessions SET last_seen_at = datetime('now', '-1 hour') WHERE user_id = 1");
    $checkDb->exec("CREATE TRIGGER endpoint_deactivate_on_touch AFTER UPDATE OF last_seen_at ON auth_sessions
        WHEN NEW.user_id = 1
        BEGIN UPDATE users SET is_active = 0 WHERE id = 1; END");
    [$status] = $endpointRequest($endpointBase, 'POST', ['buttonDisplayMode' => 'text'], $headersFor($sessionA));
    $endpointCheck($status === 404, "endpoint deaktiviert race 404, war $status");
    $endpointCheck($storedMode(1) === 'icon-text', 'endpoint 404 speichert nichts');
    $checkDb->exec('DROP TRIGGER endpoint_deactivate_on_touch');
    $checkDb->exec('UPDATE users SET is_active = 1 WHERE id = 1');

    // Deaktivierung vor dem Request: Auth schlaegt fehl (401) und die
    // Session wird widerrufen, auch nach Reaktivierung bleibt sie tot.
    $checkDb->exec('UPDATE users SET is_active = 0 WHERE id = 1');
    [$status] = $endpointRequest($endpointBase, 'POST', ['buttonDisplayMode' => 'text'], $headersFor($sessionA));
    $endpointCheck($status === 401, "endpoint deaktiviert 401, war $status");
    $endpointCheck($storedMode(1) === 'icon-text', 'endpoint deaktiviert speichert nichts');
    $checkDb->exec('UPDATE users SET is_active = 1 WHERE id = 1');
    [$status] = $endpointRequest($endpointBase, 'GET', null, $cookieFor($sessionA));
    $endpointCheck($status === 401, "endpoint session nach deaktivierung widerrufen 401, war $status");
    $checkDb = null;
} catch (Throwable $e) {
    $endpointCleanup();
    fwrite(STDERR, 'FAIL: ' . $e->getMessage() . "\n");
    exit(1);
}
$endpointCleanup();

echo "button display mode tests ok\n";
