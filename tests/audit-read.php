<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/audit-lib.php';
function assertTrue(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { echo "audit read tests ok (sqlite skipped)\n"; exit(0); }
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, display_name TEXT, email TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT)');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)');
$db->exec('CREATE TABLE audit_events (id INTEGER PRIMARY KEY, tenant_id INTEGER, actor_user_id INTEGER, action TEXT, event_type TEXT, entity_type TEXT, entity_id TEXT, metadata TEXT, created_at TEXT)');
// Bewusst keine case_finder_details-Tabelle: Audit-Lese-API darf
// Finder-PII strukturell nicht lesen (Issue #20).

// 1 Admin, 2 Stationsleitung, 3 Labor, 4 Stationspersonal,
// 5 Innenpaeppler, 6 Tierarzt, 7 fremder Verein (Leitung).
$db->exec("INSERT INTO users VALUES
  (1,'Demo Admin','admin@example.invalid',1),(2,'Demo Leitung','leitung@example.invalid',1),
  (3,'Demo Labor','labor@example.invalid',1),(4,'Demo Personal','personal@example.invalid',1),
  (5,'Demo Paeppler','paeppler@example.invalid',1),(6,'Demo Tierarzt','tierarzt@example.invalid',1),
  (7,'Fremde Leitung','fremd@example.invalid',1)");
$db->exec("INSERT INTO tenant_memberships VALUES
  (1,1,1,1,NULL,NULL),(2,1,2,1,NULL,NULL),(3,1,3,1,NULL,NULL),(4,1,4,1,NULL,NULL),
  (5,1,5,1,NULL,NULL),(6,1,6,1,NULL,NULL),(7,2,7,1,NULL,NULL)");
$db->exec("INSERT INTO membership_roles VALUES
  (1,'admin'),(2,'stationsleitung'),(3,'labor'),(4,'stationspersonal'),
  (5,'innenpaeppler'),(6,'tierarzt'),(7,'stationsleitung')");

$insert = $db->prepare('INSERT INTO audit_events VALUES (?,?,?,?,?,?,?,?,?)');
// created_at ist TIMESTAMP = naive UTC (MySQL-Session +00:00, SQLite
// CURRENT_TIMESTAMP UTC). Fixture-Werte sind UTC; Berliner Tage werden
// in hogcare_audit_list nach UTC umgerechnet (Januar: [2025-12-31
// 23:00, 2026-01-31 23:00) UTC).
// Alt-Metadaten mit PII/Secret muessen beim Lesen herausfallen.
$dirty = json_encode(['status' => 'offen', 'case_id' => 10,
    'finder_name' => 'Geheimer Finder', 'token' => 'geheim-token',
    'note' => 'Freitext mit Personendaten', 'email' => 'finder@example.invalid']);
$insert->execute([1, 1, 2, 'case.created', 'case.created', 'case', '10', $dirty, '2025-12-31 23:00:00']);
$insert->execute([2, 1, 4, 'case.assigned', 'case.assigned', 'case', '10',
    json_encode(['status' => 'aktiv', 'membership_id' => 5]), '2026-01-15 11:00:00']);
$insert->execute([3, 1, 2, 'team.updated', 'team.updated', 'team', '3', null, '2026-01-31 22:59:59']);
$insert->execute([4, 1, 2, 'case.closed', 'case.closed', 'case', '10', null, '2026-01-31 23:00:00']);
$insert->execute([5, 2, 7, 'case.created', 'case.created', 'case', '99', null, '2026-01-10 09:00:00']);
$insert->execute([6, 1, null, 'auth.login', 'auth.login', 'user', '2', null, '2026-01-20 07:00:00']);

// Rechte-Matrix.
$admin = hogcare_audit_actor($db, 1, 1);
$leitung = hogcare_audit_actor($db, 2, 1);
foreach ([3 => 'labor', 4 => 'stationspersonal', 5 => 'paeppler', 6 => 'tierarzt'] as $userId => $label) {
    try { hogcare_audit_actor($db, $userId, 1); assertTrue(false, "$label verboten"); }
    catch (HogcareAuditException $e) { assertTrue($e->status === 403, "$label 403"); }
}
try { hogcare_audit_actor($db, 2, 2); assertTrue(false, 'cross tenant'); }
catch (HogcareAuditException $e) { assertTrue($e->status === 404, 'cross tenant 404'); }
try { hogcare_audit_actor($db, 7, 1); assertTrue(false, 'fremde leitung'); }
catch (HogcareAuditException $e) { assertTrue($e->status === 404, 'fremde leitung 404'); }

// Liste: nur eigener Verein, neueste zuerst, keine PII/Secrets.
$all = hogcare_audit_list($db, $leitung, hogcare_audit_filters([]));
assertTrue(array_column($all['events'], 'id') === [4, 3, 6, 2, 1], 'nur eigener verein neueste zuerst');
assertTrue($all['hasMore'] === false && $all['nextCursor'] === null, 'keine weitere seite');
$json = json_encode($all);
foreach (['Geheimer Finder', 'geheim-token', 'Freitext', 'finder@example.invalid', 'leitung@example.invalid'] as $secret) {
    assertTrue(!str_contains($json, $secret), "keine pii/secret: $secret");
}
$first = $all['events'][4];
assertTrue($first['metadata'] === ['status' => 'offen', 'case_id' => 10], 'metadaten allowlist');
assertTrue($first['actorName'] === 'Demo Leitung' && $first['actorUserId'] === 2, 'akteur id und name');
assertTrue($all['events'][2]['actorUserId'] === null && $all['events'][2]['actorName'] === null, 'ohne akteur null');

// Datumsfilter auf gespeicherte Zeit, Grenzen inklusiv, leerer Zeitraum = leere Liste.
$jan = hogcare_audit_list($db, $admin, hogcare_audit_filters(['from' => '2026-01-01', 'to' => '2026-01-31']));
assertTrue(array_column($jan['events'], 'id') === [3, 6, 2, 1], 'januar grenzen inklusiv');
$empty = hogcare_audit_list($db, $admin, hogcare_audit_filters(['from' => '2027-01-01', 'to' => '2027-01-31']));
assertTrue($empty['events'] === [] && $empty['hasMore'] === false, 'leerer zeitraum');

// Filter Aktion/Entitaet/Akteur.
$byAction = hogcare_audit_list($db, $leitung, hogcare_audit_filters(['action' => 'case.created']));
assertTrue(array_column($byAction['events'], 'id') === [1], 'filter aktion');
$byEntity = hogcare_audit_list($db, $leitung, hogcare_audit_filters(['entityType' => 'case', 'entityId' => '10']));
assertTrue(array_column($byEntity['events'], 'id') === [4, 2, 1], 'filter entitaet');
$byActor = hogcare_audit_list($db, $leitung, hogcare_audit_filters(['actorUserId' => '2']));
assertTrue(array_column($byActor['events'], 'id') === [4, 3, 1], 'filter akteur');

// Pagination: disjunkt, vollstaendig, Cursor-Fehler 422.
$page1 = hogcare_audit_list($db, $leitung, hogcare_audit_filters(['limit' => '2']));
assertTrue(array_column($page1['events'], 'id') === [4, 3] && $page1['hasMore'] === true, 'seite 1');
$page2 = hogcare_audit_list($db, $leitung, hogcare_audit_filters(['limit' => '2', 'cursor' => $page1['nextCursor']]));
assertTrue(array_column($page2['events'], 'id') === [6, 2] && $page2['hasMore'] === true, 'seite 2');
$page3 = hogcare_audit_list($db, $leitung, hogcare_audit_filters(['limit' => '2', 'cursor' => $page2['nextCursor']]));
assertTrue(array_column($page3['events'], 'id') === [1] && $page3['hasMore'] === false, 'seite 3');

// Ungueltige Parameter 422.
foreach ([
    ['from' => '2026-02-30'], ['from' => '2026-02-01', 'to' => '2026-01-01'],
    ['action' => 'Case Created'], ['entityId' => 'a b'], ['actorUserId' => '0'],
    ['limit' => '0'], ['limit' => '201'], ['limit' => 'x'], ['cursor' => 'kaputt'],
] as $query) {
    try { hogcare_audit_filters($query); assertTrue(false, 'filter ungueltig ' . json_encode($query)); }
    catch (HogcareAuditException $e) { assertTrue($e->status === 422, 'filter 422'); }
}

// actorName nur mit Mitgliedschaft im Verein; Offboard-Label bleibt.
$db->exec("INSERT INTO users VALUES (8,'Demo Ehemalig','ehemalig@example.invalid',1)");
$db->exec("INSERT INTO tenant_memberships VALUES (8,1,8,0,'2026-01-05 10:00:00','Ehemaliges Mitglied')");
$insert->execute([7, 1, 7, 'case.created', 'case.created', 'case', '77', null, '2026-03-01 09:00:00']);
$insert->execute([8, 1, 8, 'case.updated', 'case.updated', 'case', '10', null, '2026-03-01 10:00:00']);
$foreignActor = hogcare_audit_list($db, $leitung, hogcare_audit_filters(['actorUserId' => '7']));
assertTrue($foreignActor['events'][0]['actorUserId'] === 7
    && $foreignActor['events'][0]['actorName'] === null, 'ohne mitgliedschaft kein klarname');
$offboarded = hogcare_audit_list($db, $leitung, hogcare_audit_filters(['actorUserId' => '8']));
assertTrue($offboarded['events'][0]['actorName'] === 'Ehemaliges Mitglied', 'offboard-label statt name');
assertTrue(!str_contains(json_encode($offboarded), 'Demo Ehemalig'), 'kein klarname nach offboarding');

// DTO-Haertung: Code-Felder mit Freitext/PII werden leer/null.
$insert->execute([9, 1, 2, 'Freitext mit Finder Name', 'x', 'Finder Name', 'a b c',
    null, '2026-03-02 09:00:00']);
$dirtyDto = hogcare_audit_list($db, $leitung,
    hogcare_audit_filters(['from' => '2026-03-02', 'to' => '2026-03-02']));
assertTrue($dirtyDto['events'][0]['action'] === ''
    && $dirtyDto['events'][0]['entityType'] === ''
    && $dirtyDto['events'][0]['entityId'] === null, 'dto code-muster geprueft');
assertTrue(!str_contains(json_encode($dirtyDto), 'Finder Name'), 'kein freitext im dto');

echo "audit read tests ok\n";
