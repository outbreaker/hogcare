<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/auth-lib.php';
function assertTrue(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }

// Decode: nur 1/'1'/true eingeklappt, sonst Default ausgeklappt.
assertTrue(hogcare_sidebar_collapsed_decode(1) === true, '1 eingeklappt');
assertTrue(hogcare_sidebar_collapsed_decode('1') === true, "'1' eingeklappt");
assertTrue(hogcare_sidebar_collapsed_decode(true) === true, 'true eingeklappt');
foreach ([0, '0', false, null, '', 'ja', 2, []] as $raw) {
    assertTrue(hogcare_sidebar_collapsed_decode($raw) === false, 'default ausgeklappt: ' . json_encode($raw));
}

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { echo "sidebar collapsed tests ok (sqlite skipped)\n"; exit(0); }
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT, name TEXT)');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, password_hash TEXT, display_name TEXT, is_active INTEGER, sidebar_collapsed INTEGER NOT NULL DEFAULT 0)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, role_key TEXT, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT, mobile_nav_order TEXT)');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)');
$db->exec('CREATE TABLE stations (id INTEGER PRIMARY KEY, tenant_id INTEGER, slug TEXT, name TEXT, code TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE teams (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE team_members (team_id INTEGER, membership_id INTEGER, team_role TEXT)');
$db->exec("INSERT INTO tenants VALUES (1,'demo-ev','Demo e.V.')");
$db->exec("INSERT INTO users VALUES (1,'a@example.invalid',NULL,'A',1,0),(2,'b@example.invalid',NULL,'B',1,0)");
$db->exec("INSERT INTO tenant_memberships VALUES (1,1,1,'member',1,NULL,NULL,NULL),(2,1,2,'member',1,NULL,NULL,NULL)");
$db->exec("INSERT INTO membership_roles VALUES (1,'labor'),(2,'innenpaeppler')");

// Default ausgeklappt, speichern je Nutzer, anderer unveraendert.
assertTrue(hogcare_user_sidebar_collapsed($db, 1) === false, 'default ausgeklappt');
assertTrue(hogcare_save_sidebar_collapsed($db, 1, true), 'einklappen speichern');
assertTrue(hogcare_user_sidebar_collapsed($db, 1) === true, 'eingeklappt gelesen');
assertTrue(hogcare_user_sidebar_collapsed($db, 2) === false, 'anderer nutzer unveraendert');
$payload = hogcare_user_payload($db, ['id' => 1, 'email' => 'a@example.invalid', 'display_name' => 'A']);
assertTrue($payload['sidebarCollapsed'] === true, 'payload eingeklappt');
$payload2 = hogcare_user_payload($db, ['id' => 2, 'email' => 'b@example.invalid', 'display_name' => 'B']);
assertTrue($payload2['sidebarCollapsed'] === false, 'payload anderer default');
assertTrue(hogcare_save_sidebar_collapsed($db, 1, false), 'ausklappen speichern');
assertTrue(hogcare_user_sidebar_collapsed($db, 1) === false, 'ausgeklappt gelesen');

// Deaktiviert/unbekannt: false, nichts gespeichert.
$db->exec('UPDATE users SET is_active = 0 WHERE id = 1');
assertTrue(!hogcare_save_sidebar_collapsed($db, 1, true), 'deaktiviert false');
assertTrue(hogcare_user_sidebar_collapsed($db, 1) === false, 'deaktiviert nichts gespeichert');
assertTrue(!hogcare_save_sidebar_collapsed($db, 99, true), 'unbekannt false');
assertTrue(hogcare_user_sidebar_collapsed($db, 99) === false, 'unbekannt default');

// Fehlende Spalte vor Migration 036: Lesen Default, Speichern
// schlaegt ehrlich fehl statt still nichts zu speichern.
$legacy = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$legacy->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, is_active INTEGER)');
$legacy->exec('INSERT INTO users VALUES (1,1)');
assertTrue(hogcare_user_sidebar_collapsed($legacy, 1) === false, 'legacy ohne spalte default');
$threw = false;
try { hogcare_save_sidebar_collapsed($legacy, 1, true); } catch (PDOException) { $threw = true; }
assertTrue($threw, 'legacy speichern ehrlich fehler');

// Endpoint-Ebene: me.php als echter HTTP-Endpunkt (Muster
// mobile-nav-order.php): Session/CSRF/422/Persistenz.
$endpointDbFile = tempnam(sys_get_temp_dir(), 'hogcare-sidebar-');
$endpointLogFile = tempnam(sys_get_temp_dir(), 'hogcare-sidebar-log-');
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
    $endpointDb->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, password_hash TEXT, display_name TEXT, is_active INTEGER, sidebar_collapsed INTEGER NOT NULL DEFAULT 0)');
    $endpointDb->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, role_key TEXT, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT, mobile_nav_order TEXT)');
    $endpointDb->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)');
    $endpointDb->exec('CREATE TABLE stations (id INTEGER PRIMARY KEY, tenant_id INTEGER, slug TEXT, name TEXT, code TEXT, is_active INTEGER)');
    $endpointDb->exec('CREATE TABLE teams (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, is_active INTEGER)');
    $endpointDb->exec('CREATE TABLE team_members (team_id INTEGER, membership_id INTEGER, team_role TEXT)');
    $endpointDb->exec('CREATE TABLE auth_sessions (id INTEGER PRIMARY KEY, user_id INTEGER, token_hash TEXT, csrf_hash TEXT, expires_at TEXT, revoked_at TEXT, last_seen_at TEXT)');
    $endpointDb->exec("INSERT INTO tenants VALUES (1,'demo-ev','Demo e.V.')");
    $endpointDb->exec("INSERT INTO users VALUES (1,'a@example.invalid',NULL,'A',1,0),(2,'b@example.invalid',NULL,'B',1,0)");
    $endpointDb->exec("INSERT INTO tenant_memberships VALUES (1,1,1,'member',1,NULL,NULL,NULL)");
    $endpointDb->exec("INSERT INTO membership_roles VALUES (1,'labor')");
    $endpointToken = hogcare_token();
    $endpointCsrf = hogcare_csrf_token($endpointToken);
    $endpointDb->prepare('INSERT INTO auth_sessions (user_id, token_hash, csrf_hash, expires_at, last_seen_at) VALUES (1, ?, ?, ?, CURRENT_TIMESTAMP)')
        ->execute([hogcare_token_hash($endpointToken), hogcare_token_hash($endpointCsrf), gmdate('Y-m-d H:i:s', time() + 86400)]);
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

    $validHeaders = [
        'Content-Type: application/json',
        'X-Hogcare-Request: 1',
        'X-CSRF-Token: ' . $endpointCsrf,
        'Cookie: ' . HOGCARE_SESSION_COOKIE . '=' . $endpointToken,
    ];

    [$status] = $endpointRequest($endpointBase, 'POST', ['sidebarCollapsed' => true], [
        'Content-Type: application/json', 'X-Hogcare-Request: 1', 'X-CSRF-Token: ' . $endpointCsrf,
    ]);
    $endpointCheck($status === 401, "endpoint ohne session 401, war $status");
    [$status, $body] = $endpointRequest($endpointBase, 'POST', ['sidebarCollapsed' => true], [
        'Content-Type: application/json', 'X-Hogcare-Request: 1',
        'X-CSRF-Token: falsch',
        'Cookie: ' . HOGCARE_SESSION_COOKIE . '=' . $endpointToken,
    ]);
    $endpointCheck($status === 403 && ($body['code'] ?? null) === 'csrf_invalid', "endpoint csrf 403, war $status");
    foreach (['ja', 1, null, []] as $bad) {
        [$status] = $endpointRequest($endpointBase, 'POST', ['sidebarCollapsed' => $bad], $validHeaders);
        $endpointCheck($status === 422, 'endpoint ungueltig 422, war ' . $status);
    }
    [$status, $body] = $endpointRequest($endpointBase, 'POST', ['sidebarCollapsed' => true], $validHeaders);
    $endpointCheck($status === 200 && ($body['sidebarCollapsed'] ?? null) === true, "endpoint speichern 200, war $status");
    $checkDb = new PDO('sqlite:' . $endpointDbFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $endpointCheck((int)$checkDb->query('SELECT sidebar_collapsed FROM users WHERE id = 1')->fetchColumn() === 1, 'endpoint speichert in db');
    $endpointCheck((int)$checkDb->query('SELECT sidebar_collapsed FROM users WHERE id = 2')->fetchColumn() === 0, 'endpoint anderer unveraendert');
    // Persistenz ueber Session: GET liefert den gespeicherten Zustand.
    [$status, $body] = $endpointRequest($endpointBase, 'GET', null, [
        'Cookie: ' . HOGCARE_SESSION_COOKIE . '=' . $endpointToken,
    ]);
    $endpointCheck($status === 200 && ($body['user']['sidebarCollapsed'] ?? null) === true, "endpoint get persistenz, war $status");
    [$status, $body] = $endpointRequest($endpointBase, 'POST', ['sidebarCollapsed' => false], $validHeaders);
    $endpointCheck($status === 200 && ($body['sidebarCollapsed'] ?? null) === false, "endpoint ausklappen 200, war $status");
    $checkDb = null;
} catch (Throwable $e) {
    $endpointCleanup();
    fwrite(STDERR, 'FAIL: ' . $e->getMessage() . "\n");
    exit(1);
}
$endpointCleanup();

echo "sidebar collapsed tests ok\n";
