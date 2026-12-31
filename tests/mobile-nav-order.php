<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/auth-lib.php';
function assertTrue(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }

// Decode: korrupt/unbekannt/Duplikate sicher, leer = Standard.
assertTrue(hogcare_mobile_nav_order_decode(null) === null, 'null = standard');
assertTrue(hogcare_mobile_nav_order_decode('') === null, 'leer = standard');
assertTrue(hogcare_mobile_nav_order_decode('kein-json') === null, 'korrupt = standard');
assertTrue(hogcare_mobile_nav_order_decode('{"faelle":1}') === null, 'objekt = standard');
assertTrue(hogcare_mobile_nav_order_decode('["faelle","unbekannt","faelle","labor",42]') === ['faelle', 'labor'], 'unbekannt/dup verworfen');
assertTrue(hogcare_mobile_nav_order_decode('["unbekannt"]') === null, 'nur unbekannt = standard');

// Validate: Reset, gueltig, Fehlerfaelle.
assertTrue(hogcare_mobile_nav_order_validate(null) === null, 'reset');
assertTrue(hogcare_mobile_nav_order_validate(['labor', 'faelle']) === ['labor', 'faelle'], 'teilmenge ok');
assertTrue(hogcare_mobile_nav_order_validate(['teams-organisation', 'schichten']) === ['teams-organisation', 'schichten'], 'gemeinsamer Punkt speicherbar (#237)');
// Alt-Reihenfolgen (#237): beide Alt-Schluessel migrieren auf den
// gemeinsamen Punkt und werden dedupliziert, Position bleibt.
assertTrue(hogcare_mobile_nav_order_decode('["organisation","faelle","teams"]') === ['teams-organisation', 'faelle'], 'alt-reihenfolge migriert (#237)');
assertTrue(hogcare_mobile_nav_order_validate(['teams', 'organisation', 'schichten']) === ['teams-organisation', 'schichten'], 'alt-client dedupliziert (#237)');
foreach ([[], ['faelle', 'faelle'], ['unbekannt'], [42], [['faelle']], 'faelle', ['faelle' => 'x']] as $bad) {
    $threw = false;
    try { hogcare_mobile_nav_order_validate($bad); } catch (InvalidArgumentException) { $threw = true; }
    assertTrue($threw, 'ungueltig abgelehnt: ' . json_encode($bad));
}

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { echo "mobile nav order tests ok (sqlite skipped)\n"; exit(0); }
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT, name TEXT)');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, password_hash TEXT, display_name TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, role_key TEXT, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT, mobile_nav_order TEXT)');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)');
$db->exec('CREATE TABLE stations (id INTEGER PRIMARY KEY, tenant_id INTEGER, slug TEXT, name TEXT, code TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE teams (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE team_members (team_id INTEGER, membership_id INTEGER, team_role TEXT)');
$db->exec("INSERT INTO tenants VALUES (1,'demo-ev','Demo e.V.'),(2,'anderer','Anderer e.V.')");
$db->exec("INSERT INTO users VALUES (1,'a@example.invalid',NULL,'A',1),(2,'b@example.invalid',NULL,'B',1)");
// Nutzer 1 in beiden Vereinen, Nutzer 2 nur Verein 1.
$db->exec("INSERT INTO tenant_memberships VALUES (1,1,1,'member',1,NULL,NULL,NULL),(2,2,1,'member',1,NULL,NULL,NULL),(3,1,2,'member',1,NULL,NULL,NULL)");
$db->exec("INSERT INTO membership_roles VALUES (1,'labor'),(2,'admin'),(3,'innenpaeppler')");

// Speichern/Laden pro Mitgliedschaft, Vereinswechsel getrennt.
assertTrue(hogcare_save_mobile_nav_order($db, 1, 1, ['labor', 'faelle', 'uebersicht']), 'speichern verein 1');
assertTrue(hogcare_save_mobile_nav_order($db, 1, 2, ['verwaltung', 'uebersicht']), 'speichern verein 2');
$payload = hogcare_user_payload($db, ['id' => 1, 'email' => 'a@example.invalid', 'display_name' => 'A']);
$byTenant = [];
foreach ($payload['tenants'] as $t) { $byTenant[$t['id']] = $t['mobileNavOrder']; }
assertTrue($byTenant[1] === ['labor', 'faelle', 'uebersicht'], 'payload verein 1');
assertTrue($byTenant[2] === ['verwaltung', 'uebersicht'], 'payload verein 2 getrennt');
// Fremde Mitgliedschaft bleibt unberuehrt / nicht schreibbar.
assertTrue($db->query('SELECT mobile_nav_order FROM tenant_memberships WHERE id = 3')->fetchColumn() === null, 'fremde mitgliedschaft unberuehrt');
assertTrue(!hogcare_save_mobile_nav_order($db, 2, 2, ['labor']), 'cross-tenant false');
assertTrue(!hogcare_save_mobile_nav_order($db, 99, 1, ['labor']), 'unbekannter nutzer false');
assertTrue(!hogcare_save_mobile_nav_order($db, 1, 99, ['labor']), 'unbekannter verein false');
// Reset nur eigene Einstellung.
assertTrue(hogcare_save_mobile_nav_order($db, 1, 1, null), 'reset');
$payload = hogcare_user_payload($db, ['id' => 1, 'email' => 'a@example.invalid', 'display_name' => 'A']);
foreach ($payload['tenants'] as $t) { $byTenant[$t['id']] = $t['mobileNavOrder']; }
assertTrue($byTenant[1] === null && $byTenant[2] === ['verwaltung', 'uebersicht'], 'reset nur verein 1');
// Deaktiviert/offboardet/deaktivierter Nutzer: kein Schreiben.
$db->exec('UPDATE tenant_memberships SET is_active = 0 WHERE id = 1');
assertTrue(!hogcare_save_mobile_nav_order($db, 1, 1, ['labor']), 'deaktivierte mitgliedschaft false');
$db->exec("UPDATE tenant_memberships SET is_active = 1, offboarded_at = CURRENT_TIMESTAMP, offboard_label = 'Ehemaliges Mitglied #1' WHERE id = 1");
assertTrue(!hogcare_save_mobile_nav_order($db, 1, 1, ['labor']), 'offboardet false');
$db->exec('UPDATE tenant_memberships SET offboarded_at = NULL, offboard_label = NULL WHERE id = 1');
$db->exec('UPDATE users SET is_active = 0 WHERE id = 1');
assertTrue(!hogcare_save_mobile_nav_order($db, 1, 1, ['labor']), 'deaktivierter nutzer false');

// Endpoint-Ebene (#133 Copilot): me.php als echter HTTP-Endpunkt gegen
// eine SQLite-Datei, damit Auth-, Content-Type-/Custom-Header-, CSRF-,
// tenantId- und Status-Mapping (400/401/403/404/405/422) nicht nur die
// Lib-Funktionen geprueft werden.
$endpointDbFile = tempnam(sys_get_temp_dir(), 'hogcare-me-');
$endpointLogFile = tempnam(sys_get_temp_dir(), 'hogcare-me-log-');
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
    $endpointDb->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, password_hash TEXT, display_name TEXT, is_active INTEGER)');
    $endpointDb->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, role_key TEXT, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT, mobile_nav_order TEXT)');
    $endpointDb->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)');
    $endpointDb->exec('CREATE TABLE stations (id INTEGER PRIMARY KEY, tenant_id INTEGER, slug TEXT, name TEXT, code TEXT, is_active INTEGER)');
    $endpointDb->exec('CREATE TABLE teams (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, is_active INTEGER)');
    $endpointDb->exec('CREATE TABLE team_members (team_id INTEGER, membership_id INTEGER, team_role TEXT)');
    $endpointDb->exec('CREATE TABLE auth_sessions (id INTEGER PRIMARY KEY, user_id INTEGER, token_hash TEXT, csrf_hash TEXT, expires_at TEXT, revoked_at TEXT, last_seen_at TEXT)');
    $endpointDb->exec("INSERT INTO tenants VALUES (1,'demo-ev','Demo e.V.'),(2,'anderer','Anderer e.V.')");
    $endpointDb->exec("INSERT INTO users VALUES (1,'a@example.invalid',NULL,'A',1)");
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
    $payload = ['tenantId' => 1, 'order' => ['labor', 'faelle']];

    [$status] = $endpointRequest($endpointBase, 'POST', $payload, [
        'Content-Type: application/json', 'X-Hogcare-Request: 1', 'X-CSRF-Token: ' . $endpointCsrf,
    ]);
    $endpointCheck($status === 401, "endpoint ohne session 401, war $status");

    [$status] = $endpointRequest($endpointBase, 'POST', $payload, [
        'Content-Type: text/plain', 'X-Hogcare-Request: 1',
        'X-CSRF-Token: ' . $endpointCsrf,
        'Cookie: ' . HOGCARE_SESSION_COOKIE . '=' . $endpointToken,
    ]);
    $endpointCheck($status === 400, "endpoint falscher content-type 400, war $status");

    [$status] = $endpointRequest($endpointBase, 'POST', $payload, [
        'Content-Type: application/json',
        'X-CSRF-Token: ' . $endpointCsrf,
        'Cookie: ' . HOGCARE_SESSION_COOKIE . '=' . $endpointToken,
    ]);
    $endpointCheck($status === 400, "endpoint ohne custom header 400, war $status");

    [$status, $body] = $endpointRequest($endpointBase, 'POST', $payload, [
        'Content-Type: application/json', 'X-Hogcare-Request: 1',
        'X-CSRF-Token: falsch',
        'Cookie: ' . HOGCARE_SESSION_COOKIE . '=' . $endpointToken,
    ]);
    $endpointCheck($status === 403 && ($body['code'] ?? null) === 'csrf_invalid', "endpoint csrf 403, war $status");

    [$status] = $endpointRequest($endpointBase, 'POST', ['tenantId' => '1', 'order' => ['labor']], $validHeaders);
    $endpointCheck($status === 400, "endpoint tenantId string 400, war $status");
    [$status] = $endpointRequest($endpointBase, 'POST', ['tenantId' => 1], $validHeaders);
    $endpointCheck($status === 400, "endpoint order fehlt 400, war $status");
    [$status] = $endpointRequest($endpointBase, 'POST', ['tenantId' => 1, 'order' => ['labor', 'labor']], $validHeaders);
    $endpointCheck($status === 422, "endpoint order duplikat 422, war $status");
    [$status] = $endpointRequest($endpointBase, 'POST', ['tenantId' => 1, 'order' => ['unbekannt']], $validHeaders);
    $endpointCheck($status === 422, "endpoint order unbekannt 422, war $status");
    [$status] = $endpointRequest($endpointBase, 'POST', ['tenantId' => 2, 'order' => ['labor']], $validHeaders);
    $endpointCheck($status === 404, "endpoint cross-tenant 404, war $status");
    [$status] = $endpointRequest($endpointBase, 'PUT', $payload, $validHeaders);
    $endpointCheck($status === 405, "endpoint methode 405, war $status");

    [$status, $body] = $endpointRequest($endpointBase, 'POST', $payload, $validHeaders);
    $endpointCheck($status === 200 && ($body['mobileNavOrder'] ?? null) === ['labor', 'faelle'], "endpoint speichern 200, war $status");
    $checkDb = new PDO('sqlite:' . $endpointDbFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $endpointCheck($checkDb->query('SELECT mobile_nav_order FROM tenant_memberships WHERE id = 1')->fetchColumn() === '["labor","faelle"]', 'endpoint speichert in db');
    [$status, $body] = $endpointRequest($endpointBase, 'POST', ['tenantId' => 1, 'order' => null], $validHeaders);
    $endpointCheck($status === 200 && array_key_exists('mobileNavOrder', $body) && $body['mobileNavOrder'] === null, "endpoint reset 200, war $status");
    $endpointCheck($checkDb->query('SELECT mobile_nav_order FROM tenant_memberships WHERE id = 1')->fetchColumn() === null, 'endpoint reset in db');
    $checkDb = null;
} catch (Throwable $e) {
    $endpointCleanup();
    fwrite(STDERR, 'FAIL: ' . $e->getMessage() . "\n");
    exit(1);
}
$endpointCleanup();

echo "mobile nav order tests ok\n";
