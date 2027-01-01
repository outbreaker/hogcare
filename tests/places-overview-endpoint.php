<?php
declare(strict_types=1);
// Endpoint-Level-Test (#243/#248): GET overview=1 liefert
// mandantenweite Aggregate nur mit places.view_summary
// (Admin/Stationsleitung/Stationspersonal -> 200 mit
// overviewSummary, alle drei Kategorien Innen/Außen/Station).
// Paeppler (nur places.view_own) und Labor/Tierarzt
// -> 403 ohne overviewSummary, fremder Verein -> 404. Echter
// HTTP-Aufruf gegen den PHP-Built-in-Server mit SQLite, kein
// Source-Pattern.
function assertTrue(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { echo "places overview endpoint ok (sqlite skipped)\n"; exit(0); }

$root = dirname(__DIR__);
$dbFile = tempnam(sys_get_temp_dir(), 'hogcare-places-overview-');
assertTrue(is_string($dbFile), 'temp db file');
$db = new PDO('sqlite:' . $dbFile, null, null,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
foreach ([
    'CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT, name TEXT)',
    'CREATE TABLE stations (id INTEGER PRIMARY KEY, tenant_id INTEGER, slug TEXT, name TEXT, code TEXT, is_active INTEGER NOT NULL DEFAULT 1)',
    'CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, display_name TEXT, is_active INTEGER)',
    'CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, role_key TEXT, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT, mobile_nav_order TEXT)',
    'CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT, PRIMARY KEY (membership_id, role_key))',
    'CREATE TABLE teams (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, is_active INTEGER NOT NULL DEFAULT 1)',
    'CREATE TABLE team_members (tenant_id INTEGER, team_id INTEGER, membership_id INTEGER, team_role TEXT)',
    'CREATE TABLE auth_sessions (id INTEGER PRIMARY KEY, user_id INTEGER, token_hash TEXT, csrf_hash TEXT, expires_at TEXT, last_seen_at TEXT, revoked_at TEXT)',
    'CREATE TABLE places (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, station_id INTEGER NOT NULL,
      owner_membership_id INTEGER, name TEXT NOT NULL, location_kind TEXT NOT NULL,
      capacity INTEGER NOT NULL DEFAULT 1, occupied_count INTEGER NOT NULL DEFAULT 0,
      is_active INTEGER NOT NULL DEFAULT 1)',
] as $sql) { $db->exec($sql); }
$db->exec("INSERT INTO tenants VALUES (1,'demo-ev','Demo e.V.'),(2,'anderer-ev','Anderer e.V.')");
$db->exec("INSERT INTO stations VALUES (1,1,'demo','Demo-Station','DEMO',1),(2,2,'fremd','Fremde Station','FREMD',1)");
// Je eine Person pro Rolle in Verein 1.
$roles = [1 => 'admin', 2 => 'stationsleitung', 3 => 'stationspersonal',
    4 => 'innenpaeppler', 5 => 'aussenpaeppler', 6 => 'labor', 7 => 'tierarzt'];
foreach ($roles as $id => $role) {
    $db->exec("INSERT INTO users VALUES ($id,'$role@example.invalid','Demo $role',1)");
    $db->exec("INSERT INTO tenant_memberships (id,tenant_id,user_id,role_key,is_active) VALUES ($id,1,$id,'member',1)");
    $db->exec("INSERT INTO membership_roles VALUES ($id,'$role')");
}
// Stationsbox (Kapazitaet 4, belegt 2) + Innenplatz des
// Innenpaepplers + Aussenplatz des Aussenpaepplers.
$db->exec("INSERT INTO places VALUES
  (1,1,1,NULL,'Stationsbox','innen',4,2,1),(2,1,1,4,'Innen zuhause','innen',3,1,1),
  (3,2,2,NULL,'Fremde Box','innen',7,1,1),(4,1,1,5,'Aussen zuhause','aussen',5,2,1)");
$expires = gmdate('Y-m-d H:i:s', time() + 86400);
$lastSeen = gmdate('Y-m-d H:i:s');
foreach ($roles as $userId => $role) {
    $token = 'overview-' . $role . '-token';
    $db->prepare('INSERT INTO auth_sessions (user_id, token_hash, csrf_hash, expires_at, last_seen_at) VALUES (?, ?, ?, ?, ?)')
        ->execute([$userId, hash('sha256', $token), hash('sha256', 'csrf-' . $token), $expires, $lastSeen]);
}
$db = null;

$socket = stream_socket_server('tcp://127.0.0.1:0');
assertTrue($socket !== false, 'port socket');
$name = (string)stream_socket_get_name($socket, false);
fclose($socket);
$port = (int)substr($name, strrpos($name, ':') + 1);
$env = array_merge(getenv(), [
    'DB_DRIVER' => 'sqlite', 'DB_DATABASE' => $dbFile, 'HOGCARE_CONFIG' => '/nonexistent/hogcare-config.php',
]);
$server = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root . '/public'],
    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
    $pipes, $root, $env
);
assertTrue(is_resource($server), 'php server started');
register_shutdown_function(static function () use ($server, $dbFile): void {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    @unlink($dbFile);
});

$request = static function (string $role, int $tenantId) use ($port): array {
    $context = stream_context_create(['http' => [
        'method' => 'GET', 'ignore_errors' => true, 'timeout' => 5,
        'header' => 'Cookie: hogcare_session=overview-' . $role . '-token',
    ]]);
    $body = @file_get_contents(
        'http://127.0.0.1:' . $port . '/api/places.php?tenantId=' . $tenantId . '&overview=1',
        false, $context);
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+ (\d+)#', $line, $m)) { $status = (int)$m[1]; }
    }
    return [$status, json_decode((string)$body, true), (string)$body];
};
$ready = false;
for ($i = 0; $i < 50 && !$ready; $i++) {
    [$status] = $request('stationsleitung', 1);
    $ready = $status !== 0;
    if (!$ready) { usleep(100000); }
}
assertTrue($ready, 'php server reachable');

// places.view_summary (Admin/Stationsleitung/Stationspersonal):
// 200 nur mit Aggregaten, keine Personen-/Finderdaten.
foreach (['admin', 'stationsleitung', 'stationspersonal'] as $role) {
    [$status, $payload, $raw] = $request($role, 1);
    assertTrue($status === 200, "$role 200 (got $status: $raw)");
    assertTrue(array_keys($payload ?? []) === ['overviewSummary'], "$role only overviewSummary");
    assertTrue(($payload['overviewSummary']['station'] ?? null)
        === ['places' => 1, 'capacity' => 4, 'occupied' => 2, 'free' => 2],
        "$role station aggregate");
    assertTrue(($payload['overviewSummary']['innen'] ?? null)
        === ['places' => 1, 'capacity' => 3, 'occupied' => 1, 'free' => 2],
        "$role innen aggregate");
    assertTrue(($payload['overviewSummary']['aussen'] ?? null)
        === ['places' => 1, 'capacity' => 5, 'occupied' => 2, 'free' => 3],
        "$role aussen aggregate");
}

// Nur places.view_own bzw. keine Platz-Rechte: 403 ohne Aggregate.
foreach (['innenpaeppler', 'aussenpaeppler', 'labor', 'tierarzt'] as $role) {
    [$status, $payload, $raw] = $request($role, 1);
    assertTrue($status === 403 && ($payload['code'] ?? null) === 'places_forbidden'
        && !isset($payload['overviewSummary']),
        "$role 403 without overviewSummary (got $status: $raw)");
}

// Fremder Verein: 404, auch fuer places.view_summary (keine Existenzinfo).
[$status, $payload, $raw] = $request('stationsleitung', 2);
assertTrue($status === 404 && ($payload['code'] ?? null) === 'tenant_not_found'
    && !isset($payload['overviewSummary']),
    "foreign tenant 404 (got $status: $raw)");

proc_terminate($server);
proc_close($server);
@unlink($dbFile);
echo "places overview endpoint ok\n";
