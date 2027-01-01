<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/permissions-lib.php';
require_once __DIR__ . '/../public/api/places-lib.php';
function assertTrue(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }
function assertPlaceError(callable $fn, int $status, string $code, string $m): void {
    try {
        $fn();
    } catch (HogcarePlaceException $e) {
        assertTrue($e->status === $status && $e->errorCode === $code,
            "$m (got {$e->status}/{$e->errorCode}: {$e->getMessage()})");
        return;
    }
    assertTrue(false, "$m (no exception)");
}

// Rechte-Matrix (#32): eigene Plaetze fuer Paeppler/Station/Leitung,
// alle Plaetze nur Leitung, Labor/Tierarzt keine Platzdaten.
foreach (['stationsleitung', 'stationspersonal', 'innenpaeppler', 'aussenpaeppler'] as $role) {
    assertTrue(hogcare_role_can($role, 'places.view_own'), "$role places view own");
    assertTrue(hogcare_role_can($role, 'places.manage_own'), "$role places manage own");
}
assertTrue(hogcare_role_can('stationsleitung', 'places.view_all'), 'leitung places view all');
// #243/#248: Vereins-Aggregate nur mit places.view_summary
// (Admin via *, Leitung, Stationspersonal); Paeppler nur view_own,
// Labor/Tierarzt keine Platz-Summen. places.view_all bleibt
// Leitung/Admin und wird durch view_summary nicht erweitert.
foreach (['admin', 'stationsleitung', 'stationspersonal'] as $role) {
    assertTrue(hogcare_role_can($role, 'places.view_summary'), "$role places view summary");
}
foreach (['innenpaeppler', 'aussenpaeppler', 'labor', 'tierarzt'] as $role) {
    assertTrue(!hogcare_role_can($role, 'places.view_summary'), "$role no places view summary");
}
foreach (['admin', 'stationsleitung'] as $role) {
    assertTrue(hogcare_role_can($role, 'places.view_all'), "$role places view all");
}
assertTrue(!hogcare_role_can('stationspersonal', 'places.view_all'),
    'stationspersonal summary without view all');
assertTrue(hogcare_role_can('stationsleitung', 'places.manage_all'), 'leitung places manage all');
foreach (['stationspersonal', 'innenpaeppler', 'aussenpaeppler'] as $role) {
    assertTrue(!hogcare_role_can($role, 'places.view_all'), "$role no places view all");
    assertTrue(!hogcare_role_can($role, 'places.manage_all'), "$role no places manage all");
}
foreach (['labor', 'tierarzt'] as $role) {
    foreach (['places.view_own', 'places.manage_own', 'places.view_summary', 'places.view_all', 'places.manage_all'] as $permission) {
        assertTrue(!hogcare_role_can($role, $permission), "$role no $permission");
    }
}
// Mehrfachrolle Labor+Innenpaeppler: Plaetze nur ueber die Zusatzrolle.
$multi = hogcare_permissions_for_roles(['labor', 'innenpaeppler']);
assertTrue(in_array('places.view_own', $multi, true), 'labor+innen places via Zusatzrolle');
assertTrue(!in_array('places.view_all', $multi, true), 'labor+innen no places view all');
assertTrue(!in_array('places.view_summary', $multi, true), 'labor+innen no places view summary');
assertTrue(hogcare_permissions_for_roles(['labor']) === ['dashboard.view', 'samples.result', 'samples.view_pending', 'shifts.view'],
    'labor alone has no place permissions');

// Validierung ohne DB.
$valid = [
    'name' => 'Box 1', 'locationKind' => 'innen', 'purposes' => ['box'],
    'capacity' => 1, 'notes' => null, 'stationId' => 1,
];
// Name optional (#184): 1 Zeichen erlaubt, leer bekommt Vorbelegung,
// nur zu lang/kein String ist ungueltig.
assertTrue(hogcare_place_validate(array_merge($valid, ['name' => 'x']))['name'] === 'x', 'one-char name allowed');
assertTrue(hogcare_place_validate(array_merge($valid, ['name' => '']))['name'] === 'Innenplatz Box', 'empty name default');
assertPlaceError(fn() => hogcare_place_validate(array_merge($valid, ['name' => str_repeat('a', 161)])), 422, 'name_invalid', 'name too long');
assertPlaceError(fn() => hogcare_place_validate(array_merge($valid, ['name' => 42])), 422, 'name_invalid', 'name not string');
assertPlaceError(fn() => hogcare_place_validate(array_merge($valid, ['locationKind' => 'draussen'])), 422, 'location_invalid', 'location invalid');
assertPlaceError(fn() => hogcare_place_validate(array_merge($valid, ['purposes' => []])), 422, 'purposes_invalid', 'purposes empty');
assertPlaceError(fn() => hogcare_place_validate(array_merge($valid, ['purposes' => ['pool']])), 422, 'purposes_invalid', 'purpose unknown');
assertPlaceError(fn() => hogcare_place_validate(array_merge($valid, ['capacity' => 0])), 422, 'capacity_invalid', 'capacity zero');
assertPlaceError(fn() => hogcare_place_validate(array_merge($valid, ['capacity' => 1001])), 422, 'capacity_invalid', 'capacity too large');
assertPlaceError(fn() => hogcare_place_validate(array_merge($valid, ['capacity' => 1.5])), 422, 'capacity_invalid', 'capacity float');
assertPlaceError(fn() => hogcare_place_validate(array_merge($valid, ['capacity' => '2'])), 422, 'capacity_invalid', 'capacity string');
assertPlaceError(fn() => hogcare_place_validate(array_merge($valid, ['notes' => str_repeat('a', 2001)])), 422, 'notes_invalid', 'notes too long');
assertPlaceError(fn() => hogcare_place_validate(array_merge($valid, ['stationId' => 0])), 422, 'station_invalid', 'station invalid');
$normalized = hogcare_place_validate(array_merge($valid, [
    'name' => "  Box   1 ", 'purposes' => ['winterschlaf', 'gehege', 'gehege'], 'notes' => '  ',
]));
assertTrue($normalized['name'] === 'Box 1', 'name normalized');
assertTrue($normalized['purposes'] === ['gehege', 'winterschlaf'], 'purposes deduped canonical order');
assertTrue($normalized['notes'] === null, 'empty notes null');

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { echo "place tests ok (sqlite skipped)\n"; exit(0); }
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys = ON');
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT, name TEXT)');
$db->exec('CREATE TABLE audit_events (id INTEGER PRIMARY KEY, tenant_id INTEGER, actor_user_id INTEGER, action TEXT, event_type TEXT, entity_type TEXT, entity_id TEXT, metadata TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, display_name TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, role_key TEXT, is_active INTEGER, UNIQUE (tenant_id, id))');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT, PRIMARY KEY (membership_id, role_key))');
$db->exec('CREATE TABLE stations (id INTEGER PRIMARY KEY, tenant_id INTEGER, slug TEXT, name TEXT, code TEXT, is_active INTEGER NOT NULL DEFAULT 1, UNIQUE (tenant_id, id))');
// Spiegel der Migration 011 (SQLite-Dialekt, gleiche Constraints).
$db->exec("CREATE TABLE places (
  id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, station_id INTEGER NOT NULL,
  owner_membership_id INTEGER NULL, created_by_membership_id INTEGER NULL,
  name TEXT NOT NULL, location_kind TEXT NOT NULL, notes TEXT NULL,
  capacity INTEGER NOT NULL DEFAULT 1, occupied_count INTEGER NOT NULL DEFAULT 0,
  is_active INTEGER NOT NULL DEFAULT 1,
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE (tenant_id, id),
  FOREIGN KEY (tenant_id, station_id) REFERENCES stations(tenant_id, id),
  FOREIGN KEY (tenant_id, owner_membership_id) REFERENCES tenant_memberships(tenant_id, id),
  FOREIGN KEY (tenant_id, created_by_membership_id) REFERENCES tenant_memberships(tenant_id, id),
  CHECK (location_kind IN ('innen', 'aussen')),
  CHECK (capacity BETWEEN 1 AND 1000),
  CHECK (occupied_count <= capacity)
)");
$db->exec("CREATE TABLE place_purposes (
  tenant_id INTEGER NOT NULL, place_id INTEGER NOT NULL, purpose TEXT NOT NULL,
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (place_id, purpose),
  FOREIGN KEY (tenant_id, place_id) REFERENCES places(tenant_id, id) ON DELETE CASCADE,
  CHECK (purpose IN ('box','gehege','raum','intensiv','aussengehege','winterschlaf','auswilderung'))
)");
// Demo e.V. (1) mit Leitung (11), Innenpaeppler (12), Labor (13);
// Anderer e.V. (2) mit Innenpaeppler (21). Nur fiktive Daten.
$db->exec("INSERT INTO tenants VALUES (1,'demo-ev','Demo e.V.'),(2,'anderer-ev','Anderer e.V.')");
$db->exec("INSERT INTO users VALUES
  (1,'leitung@example.invalid','Demo Leitung',1),
  (2,'innen@example.invalid','Demo Innen',1),
  (3,'labor@example.invalid','Demo Labor',1),
  (4,'fremd@example.invalid','Fremd Innen',1),
  (5,'aussen@example.invalid','Demo Außen',1),
  (6,'beide@example.invalid','Demo Beide',1)");
$db->exec("INSERT INTO tenant_memberships VALUES
  (11,1,1,'member',1),(12,1,2,'member',1),(13,1,3,'member',1),(21,2,4,'member',1),(14,1,5,'member',1),(15,1,6,'member',1)");
$db->exec('ALTER TABLE tenant_memberships ADD COLUMN offboard_label TEXT');
$db->exec('ALTER TABLE tenant_memberships ADD COLUMN offboarded_at TEXT');
$db->exec("INSERT INTO membership_roles VALUES
  (11,'stationsleitung'),(12,'innenpaeppler'),(13,'labor'),(21,'innenpaeppler'),(14,'aussenpaeppler'),(15,'innenpaeppler'),(15,'aussenpaeppler')");
$db->exec("INSERT INTO stations VALUES
  (1,1,'demo-station','Demo-Station','DEMO',1),(2,2,'fremd-station','Fremd-Station','FREMD',1),(3,1,'alt-station','Alte Station','ALT',0)");

// Eigener Platz anlegen: freie Zahl automatisch = Kapazitaet.
$own = hogcare_place_create($db, 1, 12, false, [
    'name' => 'Box zuhause', 'locationKind' => 'innen',
    'purposes' => ['box'], 'capacity' => 2,
    'notes' => 'Ruhiger Raum', 'stationId' => 1,
]);
assertTrue($own['ownerMembershipId'] === 12 && $own['ownerName'] === 'Demo Innen', 'own place owner');
assertTrue($own['capacity'] === 2 && $own['occupied'] === 0 && $own['free'] === 2, 'free automatic');
assertTrue($own['purposes'] === ['box'], 'innen box purpose');
assertTrue($own['purposeLabels'] === ['Box'], 'purpose labels');
assertTrue($own['canEdit'] === true, 'own place editable');
$db->exec("UPDATE tenant_memberships SET is_active = 0 WHERE id = 12");
assertTrue(hogcare_place_get($db, 1, $own['id'], 11, true)['ownerName'] === 'Demo Innen',
    'deactivation alone retains owner name');
$db->exec("UPDATE tenant_memberships SET offboard_label = 'Ehemaliges Mitglied #12' WHERE id = 12");
$masked = hogcare_place_get($db, 1, $own['id'], 11, true);
assertTrue($masked['ownerName'] === 'Ehemaliges Mitglied #12' && $masked['ownerMembershipId'] === 12,
    'offboarded owner name masked and ID retained');
$db->exec('UPDATE tenant_memberships SET is_active = 1, offboard_label = NULL WHERE id = 12');

// Fremd anlegen ohne Leitung: 403. Stationsplatz ohne Leitung: 403.
assertPlaceError(fn() => hogcare_place_create($db, 1, 12, false, array_merge($valid, ['ownerMembershipId' => 11])),
    403, 'place_owner_forbidden', 'create for other forbidden');
assertPlaceError(fn() => hogcare_place_create($db, 1, 12, false, array_merge($valid, ['ownerMembershipId' => null])),
    403, 'place_owner_forbidden', 'create station place forbidden');
// Station/Person eines anderen Vereins: 422, keine Anlage.
assertPlaceError(fn() => hogcare_place_create($db, 1, 12, false, array_merge($valid, ['stationId' => 2])),
    422, 'station_invalid', 'cross-tenant station rejected');
assertPlaceError(fn() => hogcare_place_create($db, 1, 11, true, array_merge($valid, ['ownerMembershipId' => 21])),
    422, 'owner_invalid', 'cross-tenant owner rejected');
// Deaktivierte Station ist kein neues Platzziel (wie Fallaufnahme).
assertPlaceError(fn() => hogcare_place_create($db, 1, 12, false, array_merge($valid, ['stationId' => 3])),
    422, 'station_invalid', 'inactive station create rejected');

// Leitung: Stationsplatz und Platz fuer andere Person.
$stationPlace = hogcare_place_create($db, 1, 11, true, [
    'name' => 'Intensivraum', 'locationKind' => 'innen', 'purposes' => ['raum', 'intensiv'],
    'capacity' => 3, 'notes' => null, 'stationId' => 1, 'ownerMembershipId' => null,
]);
assertTrue($stationPlace['ownerMembershipId'] === null && $stationPlace['ownerName'] === null, 'station place no owner');
$forOther = hogcare_place_create($db, 1, 11, true, [
    'name' => '', 'locationKind' => 'aussen',
    'purposes' => ['gehege', 'auswilderung'],
    'capacity' => 4, 'notes' => 'Zaun geprüft', 'stationId' => 1, 'ownerMembershipId' => 14,
]);
assertTrue($forOther['ownerMembershipId'] === 14, 'leitung creates for other');
assertTrue($forOther['name'] === 'Außenplatz Gehege', 'optional name default');

// Listen: eigene Sicht nur eigene, Leitung alle im Verein.
$ownList = hogcare_places_list($db, 1, 12, false);
assertTrue(count($ownList) === 1, 'own list only own places');
$allList = hogcare_places_list($db, 1, 11, true, true, true);
assertTrue(count($allList) === 3, 'leitung list all tenant places');
assertTrue(hogcare_places_list($db, 2, 21, false) === [], 'cross-tenant list empty');
// Labor hat keine Rechte (Matrix oben); selbst mit Mitgliedschaft
// liefert die eigene Sicht keine fremden Plaetze.
assertTrue(hogcare_places_list($db, 1, 13, false) === [], 'labor membership sees no places');
// Team-Zuordnung fuer den Team-Filter (#166), nur aktive Teams.
$db->exec('CREATE TABLE teams (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE team_members (tenant_id INTEGER, team_id INTEGER, membership_id INTEGER, team_role TEXT)');
$db->exec("INSERT INTO teams VALUES (1,1,'Team Nord',1),(2,1,'Team Alt',0)");
$db->exec("INSERT INTO team_members VALUES (1,1,12,'member'),(1,2,12,'member'),(1,1,14,'leader')");
$teamList = hogcare_places_list($db, 1, 11, true, true, true);
$byOwner = [];
foreach ($teamList as $place) { $byOwner[$place['ownerMembershipId'] ?? 0] = $place['ownerTeams']; }
assertTrue($byOwner[12] === [['id' => 1, 'name' => 'Team Nord']], 'owner teams active only');
assertTrue($byOwner[0] === [], 'station place has no owner teams');

// Fremder Platz gleicher Verein und fremder Verein: 404.
assertPlaceError(fn() => hogcare_place_get($db, 1, $stationPlace['id'], 12, false),
    404, 'place_not_found', 'station place hidden from paeppler');
assertPlaceError(fn() => hogcare_place_get($db, 2, $own['id'], 21, true),
    404, 'place_not_found', 'cross-tenant place 404 even for leitung of other tenant');
assertPlaceError(fn() => hogcare_place_update($db, 1, $stationPlace['id'], 12, false, $valid),
    404, 'place_not_found', 'foreign place update 404');
assertPlaceError(fn() => hogcare_place_deactivate($db, 2, $own['id'], 21, true),
    404, 'place_not_found', 'cross-tenant deactivate 404');
// PATCH: Ziel/Autorisierung vor Payload-Validierung, sonst waeren
// fremde Plaetze ueber 422 statt 404 unterscheidbar.
assertPlaceError(fn() => hogcare_place_update($db, 2, $own['id'], 21, true, ['name' => str_repeat('a', 161)]),
    404, 'place_not_found', 'cross-tenant invalid patch 404');
assertPlaceError(fn() => hogcare_place_update($db, 1, 999999, 12, false, ['name' => str_repeat('a', 161)]),
    404, 'place_not_found', 'nonexistent invalid patch 404');
assertPlaceError(fn() => hogcare_place_update($db, 1, $own['id'], 12, false, ['name' => str_repeat('a', 161)]),
    422, 'name_invalid', 'own invalid patch 422');

// Eigenen Platz bearbeiten, Zwecke ersetzen; Besitzerwechsel nur Leitung.
$updated = hogcare_place_update($db, 1, $own['id'], 12, false, [
    'name' => 'Box zuhause neu', 'locationKind' => 'innen', 'purposes' => ['gehege'],
    'capacity' => 2, 'notes' => null, 'stationId' => 1, 'isActive' => true,
]);
assertTrue($updated['name'] === 'Box zuhause neu' && $updated['purposes'] === ['gehege'], 'update own place');
assertPlaceError(fn() => hogcare_place_update($db, 1, $own['id'], 12, false, array_merge($valid, ['ownerMembershipId' => 11])),
    403, 'place_owner_forbidden', 'owner change forbidden without leitung');
// Leitung darf fremden Platz anpassen und umhaengen.
$adjusted = hogcare_place_update($db, 1, $own['id'], 11, true, [
    'name' => 'Box zuhause neu', 'locationKind' => 'innen', 'purposes' => ['box'],
    'capacity' => 2, 'notes' => 'Von Leitung geprüft', 'stationId' => 1,
    'ownerMembershipId' => 12, 'isActive' => true,
]);
assertTrue($adjusted['notes'] === 'Von Leitung geprüft', 'leitung adjusts foreign place');

// Kapazitaet/Belegung: Reserve bis voll, nie Ueberbuchung.
$reserved = hogcare_place_reserve($db, 1, $own['id']);
assertTrue($reserved['occupied'] === 1 && $reserved['free'] === 1, 'reserve one');
$reserved = hogcare_place_reserve($db, 1, $own['id']);
assertTrue($reserved['occupied'] === 2 && $reserved['free'] === 0, 'reserve to capacity');
assertPlaceError(fn() => hogcare_place_reserve($db, 1, $own['id']), 409, 'place_full', 'no overbooking');
assertPlaceError(fn() => hogcare_place_reserve($db, 2, $own['id']), 404, 'place_not_found', 'reserve cross-tenant 404');
assertPlaceError(fn() => hogcare_place_reserve($db, 1, $own['id'], 0), 422, 'place_count_invalid', 'reserve zero invalid');
// Kapazitaet unter Belegung senken und belegten Platz deaktivieren: 409.
assertPlaceError(fn() => hogcare_place_update($db, 1, $own['id'], 12, false, array_merge($valid, ['capacity' => 1])),
    409, 'capacity_below_occupied', 'capacity below occupied rejected');
assertPlaceError(fn() => hogcare_place_deactivate($db, 1, $own['id'], 12, false),
    409, 'place_occupied', 'deactivate occupied rejected');
// Freigeben, zu viel freigeben: 409.
$released = hogcare_place_release($db, 1, $own['id'], 2);
assertTrue($released['occupied'] === 0 && $released['free'] === 2, 'release all');
assertPlaceError(fn() => hogcare_place_release($db, 1, $own['id']), 409, 'place_release_invalid', 'release too much rejected');

// Primitive in fremder Transaktion: Rollback des Aufrufers wirkt mit
// (so bleibt die spaetere Zuweisung atomar zur Belegung).
$db->beginTransaction();
hogcare_place_reserve($db, 1, $own['id']);
assertTrue($db->inTransaction(), 'reserve joins caller transaction');
$db->rollBack();
assertTrue(hogcare_place_get($db, 1, $own['id'], 12, false)['occupied'] === 0, 'caller rollback undoes reserve');

// Deaktivieren/Aktivieren; deaktiviert nicht belegbar.
$inactive = hogcare_place_deactivate($db, 1, $own['id'], 12, false);
assertTrue($inactive['isActive'] === false, 'deactivate free place');
assertPlaceError(fn() => hogcare_place_reserve($db, 1, $own['id']), 409, 'place_inactive', 'reserve inactive rejected');
$reactivated = hogcare_place_update($db, 1, $own['id'], 12, false, array_merge($valid, ['capacity' => 2, 'isActive' => true]));
assertTrue($reactivated['isActive'] === true, 'reactivate place');
// Stationswechsel auf deaktivierte Station: 422. Historischer Platz an
// inzwischen deaktivierter Station bleibt mit gleicher Station editierbar.
assertPlaceError(fn() => hogcare_place_update($db, 1, $own['id'], 12, false, array_merge($valid, ['stationId' => 3])),
    422, 'station_invalid', 'inactive station update rejected');
$db->exec('UPDATE stations SET is_active = 0 WHERE id = 1');
$historical = hogcare_place_update($db, 1, $own['id'], 12, false, array_merge($valid, ['capacity' => 2, 'notes' => 'Historisch']));
assertTrue($historical['stationId'] === 1 && $historical['notes'] === 'Historisch', 'historical inactive station editable');
$db->exec('UPDATE stations SET is_active = 1 WHERE id = 1');


// #184: rollenabhaengige Art/Zwecke serverseitig.
assertPlaceError(fn() => hogcare_place_create($db, 1, 12, false, array_merge($valid, ['locationKind' => 'aussen', 'purposes' => ['gehege']])),
    422, 'place_kind_forbidden', 'innen cannot create aussen');
assertPlaceError(fn() => hogcare_place_create($db, 1, 12, false, array_merge($valid, ['purposes' => ['intensiv']])),
    422, 'place_purpose_forbidden', 'innen only box/gehege');
assertPlaceError(fn() => hogcare_place_create($db, 1, 14, false, array_merge($valid, ['locationKind' => 'aussen', 'purposes' => ['winterschlaf']])),
    422, 'place_purpose_forbidden', 'aussen winterschlaf needs gehege');
assertPlaceError(fn() => hogcare_place_create($db, 1, 14, false, array_merge($valid, ['locationKind' => 'aussen', 'purposes' => ['auswilderung']])),
    422, 'place_purpose_forbidden', 'aussen gehege required');
$bothIn = hogcare_place_create($db, 1, 15, false, array_merge($valid, ['name' => '', 'purposes' => ['box', 'gehege'], 'capacity' => 2]));
$bothOut = hogcare_place_create($db, 1, 15, false, array_merge($valid, ['name' => 'Garten', 'locationKind' => 'aussen', 'purposes' => ['gehege'], 'capacity' => 3]));
assertTrue($bothIn['name'] === 'Innenplatz Box', 'both roles innen optional name');
hogcare_place_reserve($db, 1, $bothOut['id']);
$summary = hogcare_places_caregiver_summary($db, 1);
$byId = [];
foreach ($summary as $row) { $byId[$row['membershipId']] = $row; }
assertTrue($byId[15]['innen'] === ['places' => 1, 'capacity' => 2, 'occupied' => 0, 'free' => 2], 'summary innen');
assertTrue($byId[15]['aussen'] === ['places' => 1, 'capacity' => 3, 'occupied' => 1, 'free' => 2], 'summary aussen');
assertTrue(!isset($byId[13]), 'summary no labor');
// Legacy: direkt angelegter Alt-Zweck bleibt unveraendert editierbar,
// geaenderte unzulaessige Kombination wird abgelehnt.
$db->exec("INSERT INTO places (id, tenant_id, station_id, owner_membership_id, created_by_membership_id, name, location_kind, notes, capacity, occupied_count, is_active)
  VALUES (900, 1, 1, 12, 12, 'Altplatz', 'innen', NULL, 1, 0, 1)");
$db->exec("INSERT INTO place_purposes VALUES (1, 900, 'intensiv', CURRENT_TIMESTAMP)");
$legacy = hogcare_place_update($db, 1, 900, 12, false, array_merge($valid, ['name' => 'Altplatz neu', 'purposes' => ['intensiv']]));
assertTrue($legacy['purposes'] === ['intensiv'], 'legacy purpose retained');
assertPlaceError(fn() => hogcare_place_update($db, 1, 900, 12, false, array_merge($valid, ['purposes' => ['raum']])),
    422, 'place_purpose_forbidden', 'legacy changed invalid rejected');

$winterOut = hogcare_place_create($db, 1, 14, false, array_merge($valid, ['name' => 'Wintergehege', 'locationKind' => 'aussen', 'purposes' => ['gehege', 'winterschlaf']]));
assertTrue($winterOut['purposes'] === ['gehege', 'winterschlaf'], 'aussen winter purpose allowed');
$shortName = hogcare_place_create($db, 1, 14, false, array_merge($valid, ['name' => 'G', 'locationKind' => 'aussen', 'purposes' => ['gehege']]));
assertTrue($shortName['name'] === 'G', 'short personal name allowed');


// #243: Uebersicht-Aggregate je Kategorie, nur aktive Plaetze,
// Kapazitaet > 1, deaktiviert/inaktive Station/fremder Verein zaehlen
// nicht. IDs ab 910: Nach dem Altplatz (900) vergibt SQLite die
// naechsten Auto-IDs 901/902 an Winter-/Kurzname-Platz, explizite
// 901+ wuerden hier mit UNIQUE places.id kollidieren (Exit 255).
// Persoenliche Plaetze ohne passende Paeppler-Rolle zaehlen nicht als
// Paeppler-Kapazitaet: Leitung (11) ohne Paeppler-Rolle innen/aussen,
// Innenpaeppler (12) mit Aussen-Altbestand, Aussenpaeppler (14) mit
// Innen-Altbestand. Erwartungen unten bleiben dadurch unveraendert.
$db->exec("INSERT INTO places (id, tenant_id, station_id, owner_membership_id, created_by_membership_id, name, location_kind, notes, capacity, occupied_count, is_active)
  VALUES (910, 1, 1, NULL, 11, 'Stationsbox', 'innen', NULL, 4, 2, 1),
         (911, 1, 1, NULL, 11, 'Inaktive Stationsbox', 'innen', NULL, 9, 0, 0),
         (912, 1, 3, NULL, 11, 'Alte Stationsbox', 'innen', NULL, 9, 0, 1),
         (913, 2, 2, NULL, 21, 'Fremde Stationsbox', 'innen', NULL, 7, 1, 1),
         (914, 1, 1, 11, 11, 'Leitungsbox innen', 'innen', NULL, 6, 3, 1),
         (915, 1, 1, 11, 11, 'Leitungsgehege aussen', 'aussen', NULL, 5, 2, 1),
         (916, 1, 1, 12, 12, 'Innenpaeppler Aussen-Altbestand', 'aussen', NULL, 7, 1, 1),
         (917, 1, 1, 14, 14, 'Aussenpaeppler Innen-Altbestand', 'innen', NULL, 8, 1, 1)");
$overview = hogcare_places_overview_summary($db, 1);
assertTrue($overview['innen'] === ['places' => 3, 'capacity' => 5, 'occupied' => 0, 'free' => 5], 'overview innen');
assertTrue($overview['aussen'] === ['places' => 4, 'capacity' => 9, 'occupied' => 1, 'free' => 8], 'overview aussen');
assertTrue($overview['station'] === ['places' => 2, 'capacity' => 7, 'occupied' => 2, 'free' => 5], 'overview station');
assertTrue(hogcare_places_overview_summary($db, 99) === [
    'innen' => ['places' => 0, 'capacity' => 0, 'occupied' => 0, 'free' => 0],
    'aussen' => ['places' => 0, 'capacity' => 0, 'occupied' => 0, 'free' => 0],
    'station' => ['places' => 0, 'capacity' => 0, 'occupied' => 0, 'free' => 0],
], 'overview empty tenant zeros');

echo "place tests ok\n";
