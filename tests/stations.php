<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/permissions-lib.php';
require_once __DIR__ . '/../public/api/stations-lib.php';
function assertTrue(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }
function expectStationError(callable $fn, int $status, string $code, string $m): void {
    try {
        $fn();
    } catch (HogcareStationException $e) {
        assertTrue($e->status === $status && $e->errorCode === $code, "$m (got {$e->status}/{$e->errorCode})");
        return;
    }
    assertTrue(false, "$m (no exception)");
}

// Validierung: fallnummern-taugliche Kuerzel, deutsche Fehler.
assertTrue(hogcare_station_valid_code(' demo ') === 'DEMO', 'code normalized');
assertTrue(hogcare_station_valid_code('A1') === 'A1', 'code min length');
foreach (['A', '1AB', 'DE-MO', 'DÄMO', 'ABCDEFGHIJK', '', 'DE MO'] as $bad) {
    expectStationError(static fn() => hogcare_station_valid_code($bad), 422, 'code_invalid', "code invalid: $bad");
}
assertTrue(hogcare_station_valid_name('  Demo   Station ') === 'Demo Station', 'name normalized');
expectStationError(static fn() => hogcare_station_valid_name('x'), 422, 'name_invalid', 'name too short');
expectStationError(static fn() => hogcare_station_valid_name(str_repeat('a', 161)), 422, 'name_invalid', 'name too long');
assertTrue(hogcare_station_slug('Demo-Station Übung') === 'demo-station-uebung', 'slug umlauts');

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { echo "station tests ok (sqlite skipped)\n"; exit(0); }
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT, name TEXT)');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, display_name TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, role_key TEXT, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT)');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT, PRIMARY KEY (membership_id, role_key))');
// code_upper + Unique-Key spiegeln Migration 013 (DB-Garantie,
// unabhaengig von Kollation und API-Pruefung).
$db->exec('CREATE TABLE stations (id INTEGER PRIMARY KEY, tenant_id INTEGER, slug TEXT, name TEXT, code TEXT, code_upper TEXT GENERATED ALWAYS AS (UPPER(code)) STORED, is_active INTEGER NOT NULL DEFAULT 1, updated_at TEXT, UNIQUE(tenant_id, slug), UNIQUE(tenant_id, code), UNIQUE(tenant_id, code_upper))');
$db->exec('CREATE TABLE audit_events (id INTEGER PRIMARY KEY, tenant_id INTEGER, actor_user_id INTEGER, action TEXT, event_type TEXT, entity_type TEXT, entity_id TEXT, metadata TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec("INSERT INTO tenants VALUES (1,'demo-ev','Demo e.V.'),(2,'anderer-ev','Anderer e.V.')");
$db->exec("INSERT INTO users VALUES (1,'admin@example.invalid','Admin',1),(2,'leitung@example.invalid','Leitung',1),(3,'personal@example.invalid','Personal',1),(4,'fremd@example.invalid','Fremd Admin',1)");
$db->exec("INSERT INTO tenant_memberships VALUES (1,1,1,'member',1,NULL,NULL),(2,1,2,'member',1,NULL,NULL),(3,1,3,'member',1,NULL,NULL),(4,2,4,'member',1,NULL,NULL)");
$db->exec("INSERT INTO membership_roles VALUES (1,'admin'),(2,'stationsleitung'),(3,'stationspersonal'),(4,'admin')");
$db->exec("INSERT INTO stations (id, tenant_id, slug, name, code, is_active) VALUES (1,1,'demo-station','Demo-Station','DEMO',1),(2,2,'fremd-station','Fremd-Station','FREMD',1)");

// Rechte: Lesen (GET) mit stations.view fuer Admin, Stationsleitung
// und Stationspersonal; Verwalten nur Admin des eigenen Vereins.
$stationsEndpoint = file_get_contents(__DIR__ . '/../public/api/stations.php');
assertTrue(str_contains($stationsEndpoint, "'stations.manage'"), 'Stationsbetrieb im Endpunkt geprueft');
// Copilot #271: GET-Liste auch mit stations.manage/admin ohne
// stations.view, sonst kann Umbenennen die Liste nicht laden.
assertTrue(str_contains($stationsEndpoint, '!$canStationManage'), 'GET akzeptiert Stationsbetrieb');
assertTrue(hogcare_can($db, 1, 1, 'stations.view'), 'admin can view stations');
assertTrue(hogcare_can($db, 2, 1, 'stations.view'), 'leitung can view stations read-only');
assertTrue(hogcare_can($db, 3, 1, 'stations.view'), 'personal can view stations read-only');
assertTrue(!hogcare_can($db, 1, 2, 'stations.view'), 'admin cross-tenant cannot view');
assertTrue(!hogcare_can($db, 4, 1, 'stations.view'), 'foreign admin cannot view');
assertTrue(hogcare_can($db, 1, 1, 'stations.admin'), 'admin can manage stations');
assertTrue(!hogcare_can($db, 2, 1, 'stations.admin'), 'leitung cannot manage stations');
assertTrue(!hogcare_can($db, 3, 1, 'stations.admin'), 'personal cannot manage stations');
assertTrue(!hogcare_can($db, 1, 2, 'stations.admin'), 'admin cross-tenant cannot manage');
assertTrue(!hogcare_can($db, 4, 1, 'stations.admin'), 'foreign admin cannot manage');
assertTrue(hogcare_can($db, 2, 1, 'stations.manage'), 'leitung Stationsbetrieb');
assertTrue(!hogcare_can($db, 3, 1, 'stations.manage'), 'personal kein Stationsbetrieb');
// Stationsbetrieb: umbenennen ja, anlegen/Kuerzel/Status nein.
$renamedByLeitung = hogcare_station_write($db, 1, 2, 2,
    static fn(): array => hogcare_station_update($db, 1, 1, 'Demo-Station Betrieb', 'DEMO', false, 2),
    'stations.manage');
assertTrue($renamedByLeitung['name'] === 'Demo-Station Betrieb', 'leitung benennt um');
expectStationError(static fn() => hogcare_station_write($db, 1, 2, 2,
    static fn(): array => hogcare_station_create($db, 1, 'Neu', 'NEU1', 2)),
    403, 'stations_admin_required', 'leitung legt nicht an');
expectStationError(static fn() => hogcare_station_write($db, 1, 3, 3,
    static fn(): array => hogcare_station_update($db, 1, 1, 'Personal', 'DEMO', false, 3),
    'stations.manage'),
    403, 'stations_admin_required', 'personal benennt nicht um');

// Anlegen: zweite Station ohne Codeaenderung, Slug-Kollision suffixiert.
$second = hogcare_station_create($db, 1, 'Demo-Station', 'demo2');
assertTrue($second['code'] === 'DEMO2' && $second['isActive'] === true, 'second station created active');
assertTrue($second['slug'] === 'demo-station-2', 'slug collision suffix');
expectStationError(static fn() => hogcare_station_create($db, 1, 'Andere Station', 'demo'), 409, 'code_taken', 'duplicate code case-insensitive');
// DB-Ebene (Migration 013): Auch ein direkter Schreibzugriff ohne
// API-Pruefung kann keine Schreibweisen-Variante speichern.
try {
    $db->exec("INSERT INTO stations (tenant_id, slug, name, code, is_active) VALUES (1,'demo-klein','Demo Klein','demo',1)");
    assertTrue(false, 'db rejects case-variant code');
} catch (PDOException $e) {
    assertTrue((string)$e->getCode() === '23000', 'db rejects case-variant code');
}
expectStationError(static fn() => hogcare_station_create($db, 1, 'Andere Station', 'DE-MO'), 422, 'code_invalid', 'create invalid code');
// Gleiches Kuerzel in anderem Verein ist erlaubt (eindeutig je Verein).
$foreignSameCode = hogcare_station_create($db, 2, 'Demo-Station', 'DEMO');
assertTrue($foreignSameCode['code'] === 'DEMO', 'same code other tenant ok');

// Bearbeiten: Name frei, Kuerzel nur mit ausdruecklicher Bestaetigung.
$renamed = hogcare_station_update($db, 1, $second['id'], 'Zweite Demo-Station', 'DEMO2', false);
assertTrue($renamed['name'] === 'Zweite Demo-Station' && $renamed['code'] === 'DEMO2', 'rename keeps code');
expectStationError(static fn() => hogcare_station_update($db, 1, $second['id'], 'Zweite Demo-Station', 'NEU', false), 422, 'code_change_confirmation_required', 'code change needs confirmation');
$recoded = hogcare_station_update($db, 1, $second['id'], 'Zweite Demo-Station', 'neu', true);
assertTrue($recoded['code'] === 'NEU', 'confirmed code change');
expectStationError(static fn() => hogcare_station_update($db, 1, $second['id'], 'Zweite Demo-Station', 'DEMO', true), 409, 'code_taken', 'code change to taken code');
// Alt-Kuerzel mit Bindestrich: unveraendert behalten geht, Aenderung braucht neues Format.
$db->exec("INSERT INTO stations (id, tenant_id, slug, name, code, is_active) VALUES (9,1,'alt-station','Alt-Station','ALT-9',0)");
$legacy = hogcare_station_update($db, 1, 9, 'Alt-Station Neu', 'alt-9', false);
assertTrue($legacy['code'] === 'ALT-9', 'legacy code kept exactly');
expectStationError(static fn() => hogcare_station_update($db, 1, 9, 'Alt-Station Neu', 'ALT-10', true), 422, 'code_invalid', 'legacy code change must use new format');

// Cross-Tenant: fremde Station ist 404, nie 403/Existenzinfo.
expectStationError(static fn() => hogcare_station_update($db, 1, 2, 'Gehackt', 'FREMD', false), 404, 'station_not_found', 'cross-tenant update 404');
expectStationError(static fn() => hogcare_station_set_active($db, 1, 2, false), 404, 'station_not_found', 'cross-tenant deactivate 404');
expectStationError(static fn() => hogcare_station_update($db, 1, 999, 'Nichts', 'NICHTS', false), 404, 'station_not_found', 'missing station 404');
// 404 vor Feldvalidierung: ungueltiger Name aendert nichts am 404.
expectStationError(static fn() => hogcare_station_update($db, 1, 999, 'x', 'NICHTS', false), 404, 'station_not_found', 'missing station invalid name still 404');
expectStationError(static fn() => hogcare_station_update($db, 1, 2, 'x', 'FREMD', false), 404, 'station_not_found', 'foreign station invalid name still 404');
assertTrue($db->query('SELECT name FROM stations WHERE id = 2')->fetchColumn() === 'Fremd-Station', 'foreign station untouched');

// Deaktivieren/Aktivieren, letzte aktive Station geschuetzt, kein Loeschen.
$off = hogcare_station_set_active($db, 1, $second['id'], false);
assertTrue($off['isActive'] === false, 'deactivate second station');
expectStationError(static fn() => hogcare_station_set_active($db, 1, 1, false), 409, 'last_active_station', 'last active station protected');
$on = hogcare_station_set_active($db, 1, $second['id'], true);
assertTrue($on['isActive'] === true, 'reactivate station');
$offAgain = hogcare_station_set_active($db, 1, 1, false);
assertTrue($offAgain['isActive'] === false, 'deactivate first when second active');
assertTrue((int)$db->query('SELECT COUNT(*) FROM stations WHERE tenant_id = 1')->fetchColumn() === 3, 'deactivation deletes nothing');

// Liste: nur eigener Verein, aktive zuerst.
$list = hogcare_stations_list($db, 1);
assertTrue(count($list) === 3 && $list[0]['isActive'] === true, 'list own tenant active first');
assertTrue(!in_array('FREMD', array_column($list, 'code'), true), 'list no foreign station');
echo "station tests ok\n";
