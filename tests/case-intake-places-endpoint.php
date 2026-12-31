<?php
declare(strict_types=1);
// Endpoint-Level-Test (#169, Copilot-Fund): GET candidates=1 liefert
// nur freie besitzerlose Stationsplaetze ueber die dedizierte leichte
// Abfrage. Mitglied ohne cases.assign -> 403 ohne Daten, fremder
// Verein -> 404 (Mitgliedschaft vor Rechtepruefung, auch fuer die
// Rolle ohne Zuweisungsrecht). Echter HTTP-Aufruf gegen den
// PHP-Built-in-Server mit SQLite, kein Source-Pattern.
function assertTrue(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { echo "case intake places endpoint ok (sqlite skipped)\n"; exit(0); }

$root = dirname(__DIR__);
$dbFile = tempnam(sys_get_temp_dir(), 'hogcare-intake-places-');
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
    'CREATE TABLE place_purposes (tenant_id INTEGER, place_id INTEGER, purpose TEXT, PRIMARY KEY (place_id, purpose))',
] as $sql) { $db->exec($sql); }
$db->exec("INSERT INTO tenants VALUES (1,'demo-ev','Demo e.V.'),(2,'anderer-ev','Anderer e.V.')");
$db->exec("INSERT INTO stations VALUES (1,1,'demo','Demo-Station','DEMO',1),(2,2,'fremd','Fremde Station','FREMD',1)");
// 1 Personal (cases.assign), 2 Innenpaeppler (kein cases.assign).
$db->exec("INSERT INTO users VALUES (1,'personal@example.invalid','Demo Personal',1),(2,'innen@example.invalid','Demo Innen',1)");
$db->exec("INSERT INTO tenant_memberships (id,tenant_id,user_id,role_key,is_active) VALUES (1,1,1,'member',1),(2,1,2,'member',1)");
$db->exec("INSERT INTO membership_roles VALUES (1,'stationspersonal'),(2,'innenpaeppler')");
// 1 freie Stationsbox, 2 volle, 3 inaktive, 4 eigener freier Platz, 5 fremder Verein.
$db->exec("INSERT INTO places VALUES
  (1,1,1,NULL,'Box frei','innen',2,1,1),(2,1,1,NULL,'Box voll','innen',1,1,1),
  (3,1,1,NULL,'Box inaktiv','innen',1,0,0),(4,1,1,2,'Innen zuhause','innen',2,0,1),
  (5,2,2,NULL,'Fremde Box','innen',1,0,1)");
$db->exec("INSERT INTO place_purposes VALUES (1,1,'box')");
$expires = gmdate('Y-m-d H:i:s', time() + 86400);
$lastSeen = gmdate('Y-m-d H:i:s');
foreach ([1 => 'intake-personal-token', 2 => 'intake-innen-token'] as $userId => $token) {
    $db->prepare('INSERT INTO auth_sessions (user_id, token_hash, csrf_hash, expires_at, last_seen_at) VALUES (?, ?, ?, ?, ?)')
        ->execute([$userId, hash('sha256', $token), hash('sha256', 'csrf-' . $token), $expires, $lastSeen]);
}
$db = null;

// Freien Port finden und Built-in-Server mit SQLite-Umgebung starten.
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

$request = static function (string $token, int $tenantId) use ($port): array {
    $context = stream_context_create(['http' => [
        'method' => 'GET', 'ignore_errors' => true, 'timeout' => 5,
        'header' => 'Cookie: hogcare_session=' . $token,
    ]]);
    $body = @file_get_contents(
        'http://127.0.0.1:' . $port . '/api/case-assignments.php?tenantId=' . $tenantId . '&candidates=1',
        false, $context);
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+ (\d+)#', $line, $m)) { $status = (int)$m[1]; }
    }
    return [$status, json_decode((string)$body, true), (string)$body];
};
// Server-Start abwarten (erster Request darf noch ins Leere laufen).
$ready = false;
for ($i = 0; $i < 50 && !$ready; $i++) {
    [$status] = $request('intake-personal-token', 1);
    $ready = $status !== 0;
    if (!$ready) { usleep(100000); }
}
assertTrue($ready, 'php server reachable');

// Personal: nur die freie besitzerlose Stationsbox, keine weiteren
// Kandidaten-Schluessel (Mitglieder/Teams/Summen/Stationen/Tieraerzte).
[$status, $payload, $raw] = $request('intake-personal-token', 1);
assertTrue($status === 200, "personal 200 (got $status: $raw)");
assertTrue(array_keys($payload ?? []) === ['candidates']
    && array_keys($payload['candidates'] ?? []) === ['places'],
    'response only candidates.places');
$places = $payload['candidates']['places'] ?? null;
assertTrue(is_array($places) && array_column($places, 'id') === [1],
    'only free ownerless station place (full/inactive/own/foreign excluded)');
assertTrue($places[0]['ownerMembershipId'] === null && $places[0]['free'] === 1
    && $places[0]['stationId'] === 1 && $places[0]['purposeLabels'] === ['Box'],
    'place dto free/station/purpose');

// Innenpaeppler ohne cases.assign: 403 und keine Platzdaten.
[$status, $payload, $raw] = $request('intake-innen-token', 1);
assertTrue($status === 403 && ($payload['code'] ?? null) === 'assignment_forbidden'
    && !isset($payload['candidates']) && !str_contains($raw, 'Box frei'),
    "member without cases.assign 403 without data (got $status: $raw)");

// Fremder Verein: 404 fuer beide Rollen (Mitgliedschaft vor
// Rechtepruefung, keine Existenzinfo ueber Plaetze des Vereins).
foreach (['intake-personal-token', 'intake-innen-token'] as $token) {
    [$status, $payload, $raw] = $request($token, 2);
    assertTrue($status === 404 && ($payload['code'] ?? null) === 'tenant_not_found'
        && !isset($payload['candidates']) && !str_contains($raw, 'Fremde Box'),
        "foreign tenant 404 for $token (got $status: $raw)");
}

proc_terminate($server);
proc_close($server);
@unlink($dbFile);
echo "case intake places endpoint ok\n";
