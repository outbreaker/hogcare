<?php
declare(strict_types=1);
// Auffaelligkeitsmeldungen (#34): Rechte-Matrix inkl. Labor,
// Cross-Tenant 404, abgeschlossen 409, Doppelentscheidung 409,
// Platzmangel ohne Ueberbuchung/Teilzustand, keine Aenderung,
// Audit ohne Freitext, Zugriffsentzug, Idempotenz.
require_once __DIR__ . '/../public/api/case-alerts-lib.php';
function assertTrue(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }
function expectAlertError(callable $fn, int $status, string $code, string $m): void {
    try { $fn(); assertTrue(false, "$m (kein Fehler)"); }
    catch (HogcareCaseAlertException $e) {
        assertTrue($e->status === $status && $e->errorCode === $code,
            "$m (got {$e->status}/{$e->errorCode}: {$e->getMessage()})");
    }
}

// Migration 027: Phase tierarzt, Tabelle, Tenant-FKs, additiv.
$m027 = (string)file_get_contents(__DIR__ . '/../database/migrations/027_case_alerts.sql');
foreach (['CREATE TABLE IF NOT EXISTS case_alerts', "'tierarzt'",
    'FOREIGN KEY (tenant_id, case_id)', 'FOREIGN KEY (tenant_id, reporter_membership_id)',
    'FOREIGN KEY (tenant_id, resulting_assignment_id)',
    'uq_case_alert_tenant_idempotency', 'chk_case_alert_decision'] as $needle) {
    assertTrue(str_contains($m027, $needle), "027 contains $needle");
}
assertTrue(!str_contains($m027, 'DROP TABLE') && !str_contains($m027, 'DROP COLUMN'), '027 additive');
// Migration 042 (#215): decision_requested Default 1 (Altbestand und
// alter Code bleiben entscheidungsbeduerftig), Status dokumentiert.
$m042 = (string)file_get_contents(__DIR__ . '/../database/migrations/042_case_alert_decision_requested.sql');
foreach (['decision_requested TINYINT(1) NOT NULL DEFAULT 1', "'dokumentiert'",
    'chk_case_alert_status', 'chk_case_alert_decision',
    "category <> ''verschlechterung''", 'idx_case_alert_case_open'] as $needle) {
    assertTrue(str_contains($m042, $needle), "042 contains $needle");
}
assertTrue(!str_contains($m042, 'DROP TABLE') && !str_contains($m042, 'DROP COLUMN')
    && !str_contains($m042, 'DELETE'), '042 additive, nichts loeschen/schliessen');
// Migration 045 (#215): Bearbeitet-Kennzeichnung additiv/idempotent.
$m045 = (string)file_get_contents(__DIR__ . '/../database/migrations/045_case_alert_edited.sql');
foreach (['edited_by_membership_id BIGINT UNSIGNED NULL', 'edited_at TIMESTAMP NULL',
    'fk_case_alert_edited_by_tenant',
    'FOREIGN KEY (tenant_id, edited_by_membership_id)'] as $needle) {
    assertTrue(str_contains($m045, $needle), "045 contains $needle");
}
assertTrue(!str_contains($m045, 'DROP TABLE') && !str_contains($m045, 'DROP COLUMN')
    && !str_contains($m045, 'DELETE'), '045 additive');
// Migration 054 (#255): Gelesen-Stand je Benutzer, Tenant-FKs.
$m054 = (string)file_get_contents(__DIR__ . '/../database/migrations/054_case_alert_reads.sql');
foreach (['CREATE TABLE IF NOT EXISTS case_alert_reads',
    'PRIMARY KEY (tenant_id, alert_id, membership_id)', 'read_version',
    'FOREIGN KEY (tenant_id, alert_id) REFERENCES case_alerts(tenant_id, id)',
    'REFERENCES tenant_memberships(tenant_id, id)'] as $needle) {
    assertTrue(str_contains($m054, $needle), "054 contains $needle");
}
assertTrue(!str_contains($m054, 'DROP TABLE') && !str_contains($m054, 'DROP COLUMN'),
    '054 additive');
// Migration 055 (#255): Fuer-alle-Gelesen durch Stationsleitung.
$m055 = (string)file_get_contents(__DIR__ . '/../database/migrations/055_case_alert_read_all.sql');
foreach (['read_all_version', 'read_all_by_membership_id', 'read_all_at',
    'fk_case_alert_read_all_by_tenant'] as $needle) {
    assertTrue(str_contains($m055, $needle), "055 contains $needle");
}
assertTrue(!str_contains($m055, 'DROP TABLE') && !str_contains($m055, 'DROP COLUMN'),
    '055 additive');
$lib = (string)file_get_contents(__DIR__ . '/../public/api/case-alerts-lib.php');
assertTrue(!preg_match('/(FROM|JOIN)\\s+case_finder_details/i', $lib), 'kein Finder-Joinpfad');
// #17: Meldungsanlage sperrt die Mitgliedschaftszeile des Melders
// (Fall -> Zuweisung -> Mitgliedschaft), damit eine parallele
// Meldung nicht am Team-Entfernen/-Deaktivieren vorbeirutscht.
assertTrue(str_contains($lib,
    "'SELECT id FROM tenant_memberships WHERE tenant_id = ? AND id = ?'"),
    'meldung sperrt mitgliedschaftszeile');
// Zurueckziehen sperrt Fall vor Meldung (wie Abschluss/
// Entscheiden), damit Statuspruefung und Update nicht gegen
// einen parallelen Fallabschluss laufen (SQLite fuehrt den
// MySQL-Lock nicht aus, daher Reihenfolge im Quelltext pruefen).
$withdrawFn = substr($lib, (int)strpos($lib, 'function hogcare_case_alert_withdraw'));
$withdrawFn = substr($withdrawFn, 0, (int)strpos($withdrawFn, "\n/**\n * Entscheiden"));
$caseLockPos = strpos($withdrawFn, 'hogcare_case_find($db, $tenantId, (int)$caseId, true)');
$alertLockPos = strpos($withdrawFn, "hogcare_case_assignment_lock(\$db)\n        );\n        \$stmt->execute([\$tenantId, \$alertId]);");
assertTrue($caseLockPos !== false && $alertLockPos !== false
    && $caseLockPos < $alertLockPos,
    'zurueckziehen sperrt fall vor meldung');

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "case alerts tests ok (sqlite skipped)\n"; exit(0);
}
$db = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY)');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, display_name TEXT, is_active INTEGER NOT NULL DEFAULT 1)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
  is_active INTEGER NOT NULL DEFAULT 1, offboarded_at TEXT, offboard_label TEXT, UNIQUE(tenant_id, id))');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)');
$db->exec('CREATE TABLE stations (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, code TEXT, is_active INTEGER NOT NULL DEFAULT 1, UNIQUE(tenant_id, id))');
$db->exec("CREATE TABLE cases (id INTEGER PRIMARY KEY, tenant_id INTEGER, station_id INTEGER,
  case_number TEXT, status TEXT NOT NULL DEFAULT 'aktiv', intake_at TEXT, intake_reason TEXT,
  weight_grams INTEGER, sex TEXT, age_class TEXT, condition_notes TEXT, notes TEXT,
  closure_type TEXT, closed_at TEXT, closed_by_membership_id INTEGER, closure_note TEXT, release_requested_at TEXT,
  UNIQUE(tenant_id, id))");
$db->exec("CREATE TABLE places (id INTEGER PRIMARY KEY, tenant_id INTEGER, station_id INTEGER,
  owner_membership_id INTEGER, name TEXT, location_kind TEXT, notes TEXT, capacity INTEGER NOT NULL DEFAULT 1,
  occupied_count INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1,
  created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
  UNIQUE(tenant_id, id), CHECK (occupied_count <= capacity))");
$db->exec('CREATE TABLE place_purposes (tenant_id INTEGER, place_id INTEGER, purpose TEXT)');
$db->exec("CREATE TABLE case_assignments (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER,
  case_id INTEGER, membership_id INTEGER, place_id INTEGER, phase TEXT,
  assigned_by_membership_id INTEGER, assigned_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  handover_note TEXT, ended_at TEXT, ended_by_membership_id INTEGER, end_reason TEXT, decline_reason TEXT)");
$db->exec('CREATE UNIQUE INDEX uq_assignment_active_case ON case_assignments (tenant_id, case_id) WHERE ended_at IS NULL');
$db->exec("CREATE TABLE case_alerts (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL,
  case_id INTEGER NOT NULL, reporter_membership_id INTEGER NOT NULL, assignment_id INTEGER,
  category TEXT NOT NULL, note TEXT, status TEXT NOT NULL DEFAULT 'offen',
  idempotency_key TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  decided_by_membership_id INTEGER, decided_at TEXT, decision TEXT, decision_note TEXT,
  resulting_assignment_id INTEGER, version INTEGER NOT NULL DEFAULT 1,
  decision_requested INTEGER NOT NULL DEFAULT 1,
  edited_by_membership_id INTEGER, edited_at TEXT,
  read_all_version INTEGER, read_all_by_membership_id INTEGER, read_all_at TEXT,
  UNIQUE(tenant_id, idempotency_key))");
$db->exec('CREATE TABLE case_alert_reads (tenant_id INTEGER NOT NULL,
  alert_id INTEGER NOT NULL, membership_id INTEGER NOT NULL,
  read_version INTEGER NOT NULL,
  read_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id, alert_id, membership_id))');
$db->exec('CREATE TABLE audit_events (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER,
  actor_user_id INTEGER, action TEXT, event_type TEXT, entity_type TEXT, entity_id TEXT, metadata TEXT)');
// Bewusst keine case_finder_details-Tabelle.

$db->exec('INSERT INTO tenants VALUES (1),(2)');
$db->exec("INSERT INTO stations VALUES (1,1,'Demo-Station','DEMO',1),(2,2,'Fremde Station','FREMD',1)");
// 1 Leitung, 2 Personal, 3 Innen, 4 Aussen, 5 Labor, 6 Labor+Innen, 7 Tierarzt, 8 Admin, 9 fremd Personal
$people = [1=>'stationsleitung',2=>'stationspersonal',3=>'innenpaeppler',4=>'aussenpaeppler',
    5=>'labor',7=>'tierarzt',8=>'admin'];
foreach ($people as $id => $role) {
    $db->exec("INSERT INTO users VALUES ($id,'Demo $id',1)");
    $db->exec("INSERT INTO tenant_memberships (id,tenant_id,user_id) VALUES ($id,1,$id)");
    $db->exec("INSERT INTO membership_roles VALUES ($id,'$role')");
}
$db->exec("INSERT INTO users VALUES (6,'Demo 6',1),(9,'Demo 9',1)");
$db->exec('INSERT INTO tenant_memberships (id,tenant_id,user_id) VALUES (6,1,6),(9,2,9)');
$db->exec("INSERT INTO membership_roles VALUES (6,'labor'),(6,'innenpaeppler'),(9,'stationspersonal')");
$member = static fn(int $id): array => [
    'id' => $id, 'userId' => $id, 'roles' => hogcare_membership_roles($db, $id),
];
$db->exec("INSERT INTO cases (id,tenant_id,station_id,case_number,status,intake_at) VALUES
  (1,1,1,'2026-DEMO-0001','aktiv','2026-12-24 10:00:00'),
  (2,1,1,'2026-DEMO-0002','aktiv','2026-12-24 11:00:00'),
  (3,2,2,'2026-FREMD-0001','aktiv','2026-12-24 12:00:00'),
  (4,1,1,'2026-DEMO-0004','abgeschlossen','2026-12-24 13:00:00')");
// Plaetze: 1 Stationsbox frei, 2 Stationsbox voll, 3 Innen-Platz von 3, 4 inaktiv
$db->exec("INSERT INTO places (id,tenant_id,station_id,owner_membership_id,name,location_kind,capacity,occupied_count,is_active) VALUES (1,1,1,NULL,'Box 1','innen',1,0,1),
  (2,1,1,NULL,'Box voll','innen',1,1,1),(3,1,1,3,'Innen zuhause','innen',2,1,1),
  (4,1,1,NULL,'Box inaktiv','innen',1,0,0)");
// Fall 1 bei Innenpaeppler 3 auf eigenem Platz, Fall 2 unzugeordnet.
$db->exec("INSERT INTO case_assignments (id,tenant_id,case_id,membership_id,place_id,phase,assigned_by_membership_id)
  VALUES (1,1,1,3,3,'innen',2)");

$key = 0;
$mk = static function (array $data = []) use (&$key): array {
    $key++;
    return array_merge(['category' => 'verschlechterung', 'note' => 'Demo-Notiz geheim',
        'idempotencyKey' => 'alert-test-' . $key], $data);
};

// Melden: zugewiesener Paeppler ok, idempotenter Retry ohne zweite Meldung.
$created = hogcare_case_alert_create($db, 1, $member(3), 1, $mk());
$alertId = $created['alert']['id'];
assertTrue($created['replayed'] === false && $created['alert']['status'] === 'offen', 'meldung offen');
$replay = hogcare_case_alert_create($db, 1, $member(3), 1,
    ['category' => 'verschlechterung', 'note' => 'Demo-Notiz geheim', 'idempotencyKey' => 'alert-test-1']);
assertTrue($replay['replayed'] === true && $replay['alert']['id'] === $alertId, 'idempotenz replay');
assertTrue((int)$db->query('SELECT COUNT(*) FROM case_alerts')->fetchColumn() === 1, 'keine zweite meldung');
expectAlertError(fn() => hogcare_case_alert_create($db, 1, $member(3), 1,
    ['category' => 'verletzt', 'note' => null, 'idempotencyKey' => 'alert-test-1']),
    409, 'idempotency_conflict', 'idempotenz konflikt');

// Rechte Melden/Liste: Labor 404, nicht zugeordnet 404, Cross-Tenant 404,
// Tierarzt sichtbar aber melden 403, Station darf melden.
expectAlertError(fn() => hogcare_case_alert_create($db, 1, $member(5), 1, $mk()), 404, 'case_not_found', 'labor melden 404');
expectAlertError(fn() => hogcare_case_alert_create($db, 1, $member(4), 1, $mk()), 404, 'case_not_found', 'nicht zugeordnet 404');
expectAlertError(fn() => hogcare_case_alert_create($db, 1, $member(2), 3, $mk()), 404, 'case_not_found', 'cross-tenant 404');
expectAlertError(fn() => hogcare_case_alert_create($db, 1, $member(7), 1, $mk()), 403, 'alert_forbidden', 'tierarzt melden 403');
expectAlertError(fn() => hogcare_case_alerts_for_case($db, 1, $member(5), 1), 404, 'case_not_found', 'labor liste 404');
assertTrue(hogcare_case_alerts_overview($db, 1, $member(5))['alerts'] === [], 'labor overview leer');
$staffList = hogcare_case_alerts_overview($db, 1, $member(2));
assertTrue(count($staffList['alerts']) === 1 && $staffList['canDecide'] === true, 'station offene liste');
$ownList = hogcare_case_alerts_for_case($db, 1, $member(3), 1);
assertTrue(count($ownList['alerts']) === 1 && $ownList['canReport'] === true
    && $ownList['canDecide'] === false, 'melder eigene liste');
assertTrue(hogcare_case_alerts_for_case($db, 1, $member(7), 1)['alerts'] === [], 'tierarzt keine fremden meldungen');

// Entscheiden Rechte: Paeppler selbst 403, Labor 404.
expectAlertError(fn() => hogcare_case_alert_decide($db, 1, $member(3), $alertId,
    ['decision' => 'keine_aenderung', 'decisionNote' => 'Demo', 'expectedVersion' => 1]),
    403, 'alert_decide_forbidden', 'paeppler entscheidet 403');
expectAlertError(fn() => hogcare_case_alert_decide($db, 1, $member(5), $alertId,
    ['decision' => 'keine_aenderung', 'decisionNote' => 'Demo', 'expectedVersion' => 1]),
    404, 'alert_not_found', 'labor entscheidet 404');

// Platz voll: Rueckkehr in volle Box 409, Meldung bleibt offen, kein Teilzustand.
try {
    hogcare_case_alert_decide($db, 1, $member(2), $alertId,
        ['decision' => 'rueckkehr', 'membershipId' => 2, 'placeId' => 2, 'expectedVersion' => 1]);
    assertTrue(false, 'platz voll 409');
} catch (HogcareCaseAlertException $e) {
    assertTrue($e->status === 409, 'platz voll 409: ' . $e->errorCode);
}
$row = $db->query("SELECT status, version FROM case_alerts WHERE id = $alertId")->fetch();
assertTrue($row['status'] === 'offen' && (int)$row['version'] === 1, 'meldung bleibt offen');
assertTrue((int)$db->query('SELECT membership_id FROM case_assignments WHERE case_id = 1 AND ended_at IS NULL')->fetchColumn() === 3,
    'zuweisung unveraendert nach platzmangel');
assertTrue((int)$db->query('SELECT occupied_count FROM places WHERE id = 2')->fetchColumn() === 1, 'keine ueberbuchung');
// Inaktiver Platz ebenfalls 409.
try {
    hogcare_case_alert_decide($db, 1, $member(2), $alertId,
        ['decision' => 'rueckkehr', 'membershipId' => 2, 'placeId' => 4, 'expectedVersion' => 1]);
    assertTrue(false, 'platz inaktiv 409');
} catch (HogcareCaseAlertException $e) {
    assertTrue($e->status === 409, 'platz inaktiv 409: ' . $e->errorCode);
}

// Rueckkehr auf Station mit freier Box: atomar, alte Person verliert Zugriff.
$decided = hogcare_case_alert_decide($db, 1, $member(2), $alertId,
    ['decision' => 'rueckkehr', 'membershipId' => 2, 'placeId' => 1,
     'decisionNote' => 'Demo Rueckmeldung', 'expectedVersion' => 1]);
assertTrue($decided['alert']['status'] === 'entschieden'
    && $decided['alert']['decision'] === 'rueckkehr', 'rueckkehr entschieden');
$active = $db->query('SELECT membership_id, place_id, phase FROM case_assignments WHERE case_id = 1 AND ended_at IS NULL')->fetch();
assertTrue((int)$active['membership_id'] === 2 && (int)$active['place_id'] === 1
    && $active['phase'] === 'station', 'phase station, neue verantwortliche person');
assertTrue((int)$db->query('SELECT occupied_count FROM places WHERE id = 1')->fetchColumn() === 1, 'box belegt');
assertTrue((int)$db->query('SELECT occupied_count FROM places WHERE id = 3')->fetchColumn() === 0, 'alter platz frei');
expectAlertError(fn() => hogcare_case_alerts_for_case($db, 1, $member(3), 1), 404, 'case_not_found', 'ehemalige person kein fallzugriff');
// Idempotenz-Retry nach Uebergabe: Melder replayt eigene Meldung
// statt 404, obwohl er den Fall nicht mehr sehen darf.
$retry = hogcare_case_alert_create($db, 1, $member(3), 1,
    ['category' => 'verschlechterung', 'note' => 'Demo-Notiz geheim', 'idempotencyKey' => 'alert-test-1']);
assertTrue($retry['replayed'] === true && $retry['alert']['id'] === $alertId,
    'idempotenz replay nach uebergabe');
expectAlertError(fn() => hogcare_case_alert_create($db, 1, $member(3), 1,
    ['category' => 'verletzt', 'note' => null, 'idempotencyKey' => 'alert-test-1']),
    409, 'idempotency_conflict', 'eigener key andere angaben nach uebergabe konflikt');
// Fremde Membership mit gleichem Key lernt nichts: ohne Fallzugriff
// 404, mit Staff-Zugriff nur generischer Konflikt ohne Meldungsdaten.
expectAlertError(fn() => hogcare_case_alert_create($db, 1, $member(4), 1,
    ['category' => 'verschlechterung', 'note' => 'Demo-Notiz geheim', 'idempotencyKey' => 'alert-test-1']),
    404, 'case_not_found', 'fremder key ohne fallzugriff 404 kein leak');
expectAlertError(fn() => hogcare_case_alert_create($db, 1, $member(2), 1,
    ['category' => 'verschlechterung', 'note' => 'Demo-Notiz geheim', 'idempotencyKey' => 'alert-test-1']),
    409, 'idempotency_conflict', 'fremder key staff generischer konflikt kein leak');
assertTrue((int)$db->query('SELECT COUNT(*) FROM case_alerts')->fetchColumn() === 1,
    'retry/fremder key keine zweite meldung');
// Rueckmeldung bleibt fuer Melder ueber eigene Liste sichtbar.
$own = hogcare_case_alerts_overview($db, 1, $member(3))['alerts'];
assertTrue(count($own) === 1 && $own[0]['decision'] === 'rueckkehr'
    && $own[0]['decisionNote'] === 'Demo Rueckmeldung', 'rueckmeldung fuer melder');
// Doppelentscheidung / veraltete Version: 409.
expectAlertError(fn() => hogcare_case_alert_decide($db, 1, $member(1), $alertId,
    ['decision' => 'keine_aenderung', 'decisionNote' => 'Demo', 'expectedVersion' => 2]),
    409, 'alert_changed', 'doppelentscheidung 409');

// Tierarzt-Phase: Station meldet, Entscheidung Tierarzt, Fall bleibt aktiv.
$a2 = hogcare_case_alert_create($db, 1, $member(2), 1, $mk(['category' => 'verletzt', 'decisionRequested' => true]))['alert'];
$vetDecision = hogcare_case_alert_decide($db, 1, $member(1), $a2['id'],
    ['decision' => 'tierarzt', 'membershipId' => 7, 'expectedVersion' => 1]);
assertTrue($vetDecision['alert']['decision'] === 'tierarzt', 'tierarzt entschieden');
$active = $db->query('SELECT membership_id, place_id, phase FROM case_assignments WHERE case_id = 1 AND ended_at IS NULL')->fetch();
assertTrue((int)$active['membership_id'] === 7 && $active['place_id'] === null
    && $active['phase'] === 'tierarzt', 'phase tierarzt ohne platz');
assertTrue($db->query('SELECT status FROM cases WHERE id = 1')->fetchColumn() === 'aktiv', 'fall bleibt aktiv');
assertTrue((int)$db->query('SELECT occupied_count FROM places WHERE id = 1')->fetchColumn() === 0, 'box wieder frei');
// Tierarzt-Ziel ohne Rolle wird abgelehnt (Meldung bleibt offen).
$a3 = hogcare_case_alert_create($db, 1, $member(2), 1, $mk(['category' => 'sonstige', 'decisionRequested' => true]))['alert'];
expectAlertError(fn() => hogcare_case_alert_decide($db, 1, $member(2), $a3['id'],
    ['decision' => 'tierarzt', 'membershipId' => 4, 'expectedVersion' => 1]),
    422, 'decision_target_invalid', 'tierarzt ohne rolle 422');
// Weiterleitung an dieselbe Person (aktuell Tierarzt 7) ist keine
// Weiterleitung: 422, Meldung bleibt offen.
expectAlertError(fn() => hogcare_case_alert_decide($db, 1, $member(2), $a3['id'],
    ['decision' => 'weiterleitung', 'membershipId' => 7, 'expectedVersion' => 1]),
    422, 'decision_target_invalid', 'weiterleitung an dieselbe person 422');
// Weiterleitung an Aussenpaeppler mit Gehege-Platz.
$db->exec("INSERT INTO places (id,tenant_id,station_id,owner_membership_id,name,location_kind,capacity,occupied_count,is_active) VALUES (5,1,1,4,'Gehege','aussen',1,0,1)");
$fwd = hogcare_case_alert_decide($db, 1, $member(2), $a3['id'],
    ['decision' => 'weiterleitung', 'membershipId' => 4, 'placeId' => 5, 'expectedVersion' => 1]);
assertTrue($fwd['alert']['decision'] === 'weiterleitung', 'weiterleitung entschieden');
$active = $db->query('SELECT membership_id, phase FROM case_assignments WHERE case_id = 1 AND ended_at IS NULL')->fetch();
assertTrue((int)$active['membership_id'] === 4 && $active['phase'] === 'aussen', 'phase aussen');
assertTrue(hogcare_case_alerts_for_case($db, 1, $member(4), 1)['canReport'] === true, 'neue person sieht akte/melden');

// Keine Aenderung: begruendet, Fall/Zuweisung unveraendert, ohne Grund 422.
$a4 = hogcare_case_alert_create($db, 1, $member(4), 1, $mk(['category' => 'futterverweigerung', 'decisionRequested' => true]))['alert'];
expectAlertError(fn() => hogcare_case_alert_decide($db, 1, $member(2), $a4['id'],
    ['decision' => 'keine_aenderung', 'expectedVersion' => 1]),
    422, 'field_required', 'keine aenderung ohne grund 422');
$before = $db->query('SELECT id FROM case_assignments WHERE case_id = 1 AND ended_at IS NULL')->fetchColumn();
$none = hogcare_case_alert_decide($db, 1, $member(2), $a4['id'],
    ['decision' => 'keine_aenderung', 'decisionNote' => 'Demo Begruendung', 'expectedVersion' => 1]);
assertTrue($none['alert']['resultingAssignmentId'] === null, 'keine neue zuweisung');
assertTrue($db->query('SELECT id FROM case_assignments WHERE case_id = 1 AND ended_at IS NULL')->fetchColumn() === $before,
    'zuweisung unveraendert bei keine aenderung');

// Veraltete Zuweisung: Meldung, dann Uebergabe ausserhalb, Entscheidung 409.
$a5 = hogcare_case_alert_create($db, 1, $member(4), 1, $mk(['category' => 'rueckkehrbedarf', 'decisionRequested' => true]))['alert'];
hogcare_case_assign($db, 1, 2, $member(2)['roles'], 2,
    ['caseId' => 1, 'membershipId' => 3, 'placeId' => 3, 'phase' => 'innen',
     'expectedCurrentAssignmentId' => (int)$before]);
// Wechsel auf veralteter Basis bleibt 409 ...
expectAlertError(fn() => hogcare_case_alert_decide($db, 1, $member(2), $a5['id'],
    ['decision' => 'rueckkehr', 'membershipId' => 2, 'expectedVersion' => 1]),
    409, 'alert_stale_assignment', 'veraltete zuweisung rueckkehr 409');
expectAlertError(fn() => hogcare_case_alert_decide($db, 1, $member(2), $a5['id'],
    ['decision' => 'tierarzt', 'membershipId' => 7, 'expectedVersion' => 1]),
    409, 'alert_stale_assignment', 'veraltete zuweisung tierarzt 409');
expectAlertError(fn() => hogcare_case_alert_decide($db, 1, $member(2), $a5['id'],
    ['decision' => 'weiterleitung', 'membershipId' => 4, 'expectedVersion' => 1]),
    409, 'alert_stale_assignment', 'veraltete zuweisung weiterleitung 409');
// ... aber „keine Aenderung“ schliesst die Meldung (keine Sackgasse).
$staleClosed = hogcare_case_alert_decide($db, 1, $member(2), $a5['id'],
    ['decision' => 'keine_aenderung', 'decisionNote' => 'Demo veraltet', 'expectedVersion' => 1]);
assertTrue($staleClosed['alert']['status'] === 'entschieden'
    && $staleClosed['alert']['resultingAssignmentId'] === null,
    'keine aenderung bei veralteter zuweisung schliesst meldung');
assertTrue((int)$db->query('SELECT membership_id FROM case_assignments WHERE case_id = 1 AND ended_at IS NULL')->fetchColumn() === 3,
    'zuweisung unveraendert nach stale keine aenderung');
// Zurueckziehen: auch Station als Melder, fremdes Zurueckziehen 404.
$a5b = hogcare_case_alert_create($db, 1, $member(2), 1, $mk(['category' => 'sonstige']))['alert'];
$staffView = hogcare_case_alerts_for_case($db, 1, $member(2), 1);
assertTrue($staffView['canWithdraw'] === true && $staffView['viewerMembershipId'] === 2,
    'station canWithdraw/viewerMembershipId');
expectAlertError(fn() => hogcare_case_alert_withdraw($db, 1, $member(1), $a5b['id'], 1),
    404, 'alert_not_found', 'fremdes zurueckziehen 404');
$withdrawn = hogcare_case_alert_withdraw($db, 1, $member(2), $a5b['id'], 1);
assertTrue($withdrawn['alert']['status'] === 'zurueckgezogen', 'station zieht eigene meldung zurueck');
expectAlertError(fn() => hogcare_case_alert_decide($db, 1, $member(2), $a5b['id'],
    ['decision' => 'keine_aenderung', 'decisionNote' => 'Demo', 'expectedVersion' => 2]),
    409, 'alert_changed', 'entscheidung nach rueckzug 409');
// Cross-Tenant-Entscheidung 404, Rueckkehr-Ziel ohne Stationsrolle 422.
$a5c = hogcare_case_alert_create($db, 1, $member(3), 1, $mk())['alert'];
expectAlertError(fn() => hogcare_case_alert_decide($db, 2, $member(9), $a5c['id'],
    ['decision' => 'keine_aenderung', 'decisionNote' => 'Demo', 'expectedVersion' => 1]),
    404, 'alert_not_found', 'cross-tenant entscheidung 404');
expectAlertError(fn() => hogcare_case_alert_decide($db, 1, $member(2), $a5c['id'],
    ['decision' => 'rueckkehr', 'membershipId' => 3, 'expectedVersion' => 1]),
    422, 'decision_target_invalid', 'rueckkehr ziel ohne stationsrolle 422');
hogcare_case_alert_withdraw($db, 1, $member(3), $a5c['id'], 1);

// #215 Entscheidung nur auf Anfrage/Verschlechterung: normale
// Beobachtung ohne Anfrage = dokumentiert, kein Entscheiden, keine
// Stations-Arbeitsliste, kein Falllisten-Alarm; neueste oben.
$doc = hogcare_case_alert_create($db, 1, $member(3), 1,
    $mk(['category' => 'sonstige', 'note' => 'Demo Beobachtung',
        'decisionRequested' => false]))['alert'];
assertTrue($doc['status'] === 'dokumentiert' && $doc['decisionRequested'] === false
    && $doc['decisionNeeded'] === false, 'beobachtung dokumentiert ohne entscheidung');
expectAlertError(fn() => hogcare_case_alert_decide($db, 1, $member(2), $doc['id'],
    ['decision' => 'keine_aenderung', 'decisionNote' => 'Demo', 'expectedVersion' => 1]),
    409, 'alert_no_decision_needed', 'dokumentiert nicht entscheidbar');
// #163/#239: Heute neue dokumentierte/entschiedene Meldungen
// stehen in der Stations-Tagesliste, alte entschiedene nicht;
// Badge/Entscheidungsbedarf bleiben davon unberuehrt.
$db->exec("INSERT INTO case_alerts (tenant_id, case_id, reporter_membership_id, category, status, decision_requested, idempotency_key, created_at)
  VALUES (1, 1, 3, 'sonstige', 'entschieden', 0, 'alert-test-old-decided', '2000-01-01 00:00:00')");
$oldDecidedId = (int)$db->lastInsertId();
$staffToday = hogcare_case_alerts_overview($db, 1, $member(2))['alerts'];
$staffTodayIds = array_column($staffToday, 'id');
assertTrue(in_array($doc['id'], $staffTodayIds, true),
    'heute dokumentiert in stations-tagesliste');
assertTrue(!in_array($oldDecidedId, $staffTodayIds, true),
    'alte entschiedene nicht in stations-tagesliste');
assertTrue(array_filter($staffToday,
    static fn(array $a): bool => $a['id'] === $doc['id'] && $a['decisionNeeded']) === [],
    'heute dokumentiert ohne entscheidungsbedarf');
assertTrue((hogcare_case_open_alert_counts($db, 1, [1], 2, ['stationspersonal'])[1] ?? 0) === 0,
    'dokumentiert kein falllisten-badge');
// Verschlechterung ohne Anfrage-Option ist immer entscheidungsbeduerftig.
$worse = hogcare_case_alert_create($db, 1, $member(3), 1,
    $mk(['category' => 'verschlechterung', 'decisionRequested' => false]))['alert'];
assertTrue($worse['status'] === 'offen' && $worse['decisionRequested'] === true
    && $worse['decisionNeeded'] === true, 'verschlechterung immer entscheidung');
assertTrue((hogcare_case_open_alert_counts($db, 1, [1], 2, ['stationspersonal'])[1] ?? 0) === 1,
    'verschlechterung falllisten-badge');
// Mit Anfrage ebenfalls offen/entscheidungsbeduerftig.
$asked = hogcare_case_alert_create($db, 1, $member(3), 1,
    $mk(['category' => 'verletzt', 'decisionRequested' => true]))['alert'];
assertTrue($asked['status'] === 'offen' && $asked['decisionNeeded'] === true,
    'angefragte entscheidung offen');
assertTrue((hogcare_case_open_alert_counts($db, 1, [1], 2, ['stationspersonal'])[1] ?? 0) === 2,
    'badge zaehlt nur entscheidungsbeduerftige');
// Badge-Rechte: Tierarzt/Labor sehen nichts, fremder Paeppler nichts,
// Melder nur eigene.
assertTrue(hogcare_case_open_alert_counts($db, 1, [1], 7, ['tierarzt']) === [],
    'badge tierarzt leer');
assertTrue((hogcare_case_open_alert_counts($db, 1, [1], 4, ['aussenpaeppler'])[1] ?? 0) === 0,
    'badge fremder paeppler leer');
assertTrue((hogcare_case_open_alert_counts($db, 1, [1], 3, ['innenpaeppler'])[1] ?? 0) === 2,
    'badge melder eigene');
// Fallakte: neueste Meldung oben, unabhaengig vom Status.
$caseAlerts = hogcare_case_alerts_for_case($db, 1, $member(2), 1)['alerts'];
$ids = array_column($caseAlerts, 'id');
assertTrue($ids[0] === $asked['id'] && $ids[1] === $worse['id']
    && $ids[2] === $doc['id'], 'meldungen neueste oben');
// Ungueltiger Anfrage-Wert 422, Idempotenz unterscheidet Anfrage.
expectAlertError(fn() => hogcare_case_alert_create($db, 1, $member(3), 1,
    $mk(['category' => 'sonstige', 'decisionRequested' => 'ja'])),
    422, 'decision_requested_invalid', 'anfrage-typ 422');
// Entscheidung/Zurueckziehen entfernen die Hervorhebung wieder.
hogcare_case_alert_decide($db, 1, $member(2), $asked['id'],
    ['decision' => 'keine_aenderung', 'decisionNote' => 'Demo', 'expectedVersion' => 1]);
hogcare_case_alert_withdraw($db, 1, $member(3), $worse['id'], 1);
assertTrue((hogcare_case_open_alert_counts($db, 1, [1], 2, ['stationspersonal'])[1] ?? 0) === 0,
    'badge weg nach entscheidung/rueckzug');
// Dokumentierte eigene Meldung bleibt zurueckziehbar.
$docWithdrawn = hogcare_case_alert_withdraw($db, 1, $member(3), $doc['id'], 1);
assertTrue($docWithdrawn['alert']['status'] === 'zurueckgezogen',
    'dokumentiert zurueckziehbar');
// Fehlendes decisionRequested (alter Client vor #215) darf nicht
// still dokumentiert werden: wie bisher offen/entscheidungs-
// beduerftig inkl. Badge; nur ausdrueckliches false dokumentiert.
$legacy = hogcare_case_alert_create($db, 1, $member(3), 1,
    $mk(['category' => 'sonstige', 'note' => 'Demo Alt-Client']))['alert'];
assertTrue($legacy['status'] === 'offen' && $legacy['decisionRequested'] === true
    && $legacy['decisionNeeded'] === true,
    'decisionRequested fehlt = entscheidungsbeduerftig');
assertTrue((hogcare_case_open_alert_counts($db, 1, [1], 2, ['stationspersonal'])[1] ?? 0) === 1,
    'decisionRequested fehlt falllisten-badge');
hogcare_case_alert_withdraw($db, 1, $member(3), $legacy['id'], 1);
expectAlertError(fn() => hogcare_case_alert_create($db, 1, $member(3), 1,
    $mk(['category' => 'sonstige', 'decisionRequested' => null])),
    422, 'decision_requested_invalid', 'decisionRequested null 422');

// Bearbeiten (#215): nur Melder, eigene offene/dokumentierte
// Meldung, Status folgt der Anfrage, Kennzeichnung „Bearbeitet“.
$editable = hogcare_case_alert_create($db, 1, $member(3), 1,
    $mk(['category' => 'sonstige', 'note' => 'Demo Beobachtung',
        'decisionRequested' => false]))['alert'];
assertTrue($editable['edited'] === false && $editable['editedAt'] === null
    && $editable['editedByName'] === null, 'neu nicht bearbeitet');
assertTrue(hogcare_case_alerts_for_case($db, 1, $member(3), 1)['canEdit'] === true,
    'fallakte canEdit');
$edited = hogcare_case_alert_edit($db, 1, $member(3), $editable['id'],
    ['category' => 'verletzt', 'note' => 'Demo Korrektur geheim',
     'decisionRequested' => true, 'expectedVersion' => 1]);
assertTrue($edited['changed'] === true && $edited['alert']['status'] === 'offen'
    && $edited['alert']['decisionNeeded'] === true
    && $edited['alert']['edited'] === true
    && $edited['alert']['editedAt'] !== null
    && $edited['alert']['editedByName'] === 'Demo 3'
    && $edited['alert']['version'] === 2, 'bearbeitet offen gekennzeichnet');
assertTrue((hogcare_case_open_alert_counts($db, 1, [1], 2, ['stationspersonal'])[1] ?? 0) === 1,
    'bearbeitet entscheidungsbeduerftig badge');
// Anfrage zuruecknehmen: wieder dokumentiert, Kennzeichnung bleibt.
$editedBack = hogcare_case_alert_edit($db, 1, $member(3), $editable['id'],
    ['category' => 'sonstige', 'note' => 'Demo Korrektur geheim',
     'decisionRequested' => false, 'expectedVersion' => 2]);
assertTrue($editedBack['alert']['status'] === 'dokumentiert'
    && $editedBack['alert']['edited'] === true
    && $editedBack['alert']['version'] === 3, 'bearbeitet zurueck dokumentiert');
assertTrue((hogcare_case_open_alert_counts($db, 1, [1], 2, ['stationspersonal'])[1] ?? 0) === 0,
    'bearbeitet dokumentiert kein badge');
// Ohne Aenderung kein Versionswechsel/Audit, Verschlechterung
// erzwingt Entscheidung auch beim Bearbeiten.
$unchanged = hogcare_case_alert_edit($db, 1, $member(3), $editable['id'],
    ['category' => 'sonstige', 'note' => 'Demo Korrektur geheim',
     'decisionRequested' => false, 'expectedVersion' => 3]);
assertTrue($unchanged['changed'] === false
    && $unchanged['alert']['version'] === 3, 'bearbeiten ohne aenderung');
// Rechte: Station/fremd/Cross-Tenant 404, veraltete Version 409,
// ungueltige Kategorie/Anfrage 422.
expectAlertError(fn() => hogcare_case_alert_edit($db, 1, $member(2), $editable['id'],
    ['category' => 'sonstige', 'expectedVersion' => 3]),
    404, 'alert_not_found', 'fremdes bearbeiten station 404');
expectAlertError(fn() => hogcare_case_alert_edit($db, 2, $member(9), $editable['id'],
    ['category' => 'sonstige', 'expectedVersion' => 3]),
    404, 'alert_not_found', 'cross-tenant bearbeiten 404');
expectAlertError(fn() => hogcare_case_alert_edit($db, 1, $member(5), $editable['id'],
    ['category' => 'sonstige', 'expectedVersion' => 3]),
    404, 'alert_not_found', 'labor bearbeiten 404');
expectAlertError(fn() => hogcare_case_alert_edit($db, 1, $member(3), $editable['id'],
    ['category' => 'sonstige', 'expectedVersion' => 1]),
    409, 'alert_changed', 'bearbeiten veraltete version 409');
expectAlertError(fn() => hogcare_case_alert_edit($db, 1, $member(3), $editable['id'],
    ['category' => 'unbekannt', 'expectedVersion' => 3]),
    422, 'category_invalid', 'bearbeiten kategorie 422');
expectAlertError(fn() => hogcare_case_alert_edit($db, 1, $member(3), $editable['id'],
    ['category' => 'sonstige', 'decisionRequested' => null, 'expectedVersion' => 3]),
    422, 'decision_requested_invalid', 'bearbeiten anfrage null 422');
// Entschiedene/zurueckgezogene Meldung nicht mehr aenderbar.
expectAlertError(fn() => hogcare_case_alert_edit($db, 1, $member(3), $asked['id'],
    ['category' => 'sonstige', 'expectedVersion' => 2]),
    409, 'alert_changed', 'entschieden bearbeiten 409');
hogcare_case_alert_withdraw($db, 1, $member(3), $editable['id'], 3);
expectAlertError(fn() => hogcare_case_alert_edit($db, 1, $member(3), $editable['id'],
    ['category' => 'sonstige', 'expectedVersion' => 4]),
    409, 'alert_changed', 'zurueckgezogen bearbeiten 409');

// Admin darf fremde Meldung bearbeiten und zurueckziehen
// (Buttons fehlten dem Admin), Station ohne Melder-Rolle nicht.
$adminEditable = hogcare_case_alert_create($db, 1, $member(3), 1,
    $mk(['category' => 'sonstige', 'note' => 'Demo Admin',
        'decisionRequested' => false]))['alert'];
$adminEdited = hogcare_case_alert_edit($db, 1, $member(8), $adminEditable['id'],
    ['category' => 'verletzt', 'note' => 'Demo Admin Korrektur',
     'decisionRequested' => false, 'expectedVersion' => 1]);
assertTrue($adminEdited['changed'] === true
    && $adminEdited['alert']['editedByName'] === 'Demo 8',
    'admin bearbeitet fremde meldung');
expectAlertError(fn() => hogcare_case_alert_withdraw($db, 1, $member(2),
    $adminEditable['id'], 2), 404, 'alert_not_found',
    'station fremd zurueckziehen 404');
$adminWithdrawn = hogcare_case_alert_withdraw($db, 1, $member(8),
    $adminEditable['id'], 2);
assertTrue($adminWithdrawn['alert']['status'] === 'zurueckgezogen',
    'admin zieht fremde meldung zurueck');

// Abgeschlossener Fall: keine neue Meldung 409, Entscheidung 409.
expectAlertError(fn() => hogcare_case_alert_create($db, 1, $member(2), 4, $mk()),
    409, 'case_closed', 'abgeschlossen melden 409');
$a6 = hogcare_case_alert_create($db, 1, $member(3), 1, $mk())['alert'];
$db->exec("UPDATE cases SET status = 'abgeschlossen' WHERE id = 1");
expectAlertError(fn() => hogcare_case_alert_decide($db, 1, $member(2), $a6['id'],
    ['decision' => 'keine_aenderung', 'decisionNote' => 'Demo', 'expectedVersion' => 1]),
    409, 'case_closed', 'abgeschlossen entscheiden 409');
expectAlertError(fn() => hogcare_case_alert_edit($db, 1, $member(3), $a6['id'],
    ['category' => 'sonstige', 'expectedVersion' => 1]),
    409, 'case_closed', 'abgeschlossen bearbeiten 409');
$db->exec("UPDATE cases SET status = 'aktiv' WHERE id = 1");

// Fallabschluss zieht offene Meldungen in derselben Transaktion
// zurueck (Audit, Akteur = abschliessende Person), Uebersicht leer.
$withdrawnBefore = (int)$db->query(
    "SELECT COUNT(*) FROM audit_events WHERE action = 'case.alert_withdrawn'"
)->fetchColumn();
hogcare_case_close($db, 1, 1, $member(1)['roles'], 1,
    ['caseId' => 1, 'closureType' => 'auswilderung']);
$a6row = $db->query("SELECT status, version FROM case_alerts WHERE id = {$a6['id']}")->fetch();
assertTrue($a6row['status'] === 'zurueckgezogen' && (int)$a6row['version'] === 2,
    'abschluss zieht offene meldung zurueck');
assertTrue(hogcare_case_alerts_overview($db, 1, $member(2))['alerts'] === [],
    'uebersicht leer nach abschluss');
$a6audit = $db->query(
    "SELECT actor_user_id, metadata FROM audit_events
     WHERE action = 'case.alert_withdrawn' ORDER BY id DESC LIMIT 1"
)->fetch();
assertTrue((int)$a6audit['actor_user_id'] === 1
    && str_contains((string)$a6audit['metadata'], '"alert_id":' . $a6['id'])
    && !str_contains((string)$a6audit['metadata'], 'Demo-Notiz'),
    'abschluss audit alert_withdrawn ohne freitext');
// Defensiv: offene Altmeldung an abgeschlossenem Fall nicht in Uebersicht.
$db->exec("INSERT INTO case_alerts (tenant_id, case_id, reporter_membership_id, category, status, idempotency_key)
  VALUES (1, 4, 2, 'sonstige', 'offen', 'alert-test-legacy-closed')");
assertTrue(hogcare_case_alerts_overview($db, 1, $member(2))['alerts'] === [],
    'uebersicht ohne abgeschlossene faelle');
assertTrue((hogcare_case_open_alert_counts($db, 1, [4], 2, ['stationspersonal'])[4] ?? 0) === 0,
    'badge nicht an abgeschlossenem fall');
$legacyId = (int)$db->lastInsertId();
// Offene Altmeldung an abgeschlossenem Fall: Melder kann sie
// zurueckziehen (sonst blockiert sie das Team-Entfernen dauerhaft).
$legacyWithdrawn = hogcare_case_alert_withdraw($db, 1, $member(2), $legacyId, 1);
assertTrue($legacyWithdrawn['alert']['status'] === 'zurueckgezogen',
    'offene altmeldung abgeschlossen zurueckziehbar');
// Dokumentierte Beobachtung an abgeschlossenem Fall bleibt.
$db->exec("INSERT INTO case_alerts (tenant_id, case_id, reporter_membership_id, category, status, decision_requested, idempotency_key)
  VALUES (1, 4, 2, 'sonstige', 'dokumentiert', 0, 'alert-test-doc-closed')");
$docClosedId = (int)$db->lastInsertId();
expectAlertError(fn() => hogcare_case_alert_withdraw($db, 1, $member(2), $docClosedId, 1),
    409, 'case_closed', 'dokumentiert abgeschlossen 409');
// Abschluss ohne offene Meldung unveraendert, kein zusaetzliches Audit.
hogcare_case_close($db, 1, 1, $member(1)['roles'], 1,
    ['caseId' => 2, 'closureType' => 'verlegung']);
assertTrue((int)$db->query(
    "SELECT COUNT(*) FROM audit_events WHERE action = 'case.alert_withdrawn'"
)->fetchColumn() === $withdrawnBefore + 2, 'abschluss ohne meldung kein alert-audit');

// Gelesen-Stand (#255): nur dokumentiert, pro Benutzer, Bearbeiten
// macht wieder ungelesen, Labor/fremd/Cross-Tenant 404.
$db->exec("INSERT INTO cases (id,tenant_id,station_id,case_number,status,intake_at)
  VALUES (5,1,1,'2026-DEMO-0005','aktiv','2026-12-24 14:00:00')");
$readDoc = hogcare_case_alert_create($db, 1, $member(2), 5,
    $mk(['category' => 'sonstige', 'decisionRequested' => false]))['alert'];
assertTrue($readDoc['read'] === false, 'neue meldung ungelesen');
$marked = hogcare_case_alert_set_read($db, 1, $member(2), $readDoc['id'], true, $readDoc['version']);
assertTrue($marked['alert']['read'] === true && $marked['alert']['readAt'] !== null,
    'gelesen markiert');
$overview2 = hogcare_case_alerts_overview($db, 1, $member(2))['alerts'];
$found2 = array_values(array_filter($overview2, fn($a) => $a['id'] === $readDoc['id']))[0];
assertTrue($found2['read'] === true, 'uebersicht eigener gelesen-stand');
$overview1 = hogcare_case_alerts_overview($db, 1, $member(1))['alerts'];
$found1 = array_values(array_filter($overview1, fn($a) => $a['id'] === $readDoc['id']))[0];
assertTrue($found1['read'] === false, 'gelesen gilt nur pro benutzer');
// Offene Entscheidung: kein Gelesen (409), danach aufraeumen.
$readOpen = hogcare_case_alert_create($db, 1, $member(2), 5,
    $mk(['category' => 'verschlechterung']))['alert'];
expectAlertError(fn() => hogcare_case_alert_set_read($db, 1, $member(2), $readOpen['id'], true, 1),
    409, 'alert_decision_needed', 'offene entscheidung nicht lesbar-markierbar');
hogcare_case_alert_withdraw($db, 1, $member(2), $readOpen['id'], 1);
// Labor, Tierarzt, fremder Paeppler und Cross-Tenant: 404.
expectAlertError(fn() => hogcare_case_alert_set_read($db, 1, $member(5), $readDoc['id'], true, 1),
    404, 'alert_not_found', 'labor gelesen 404');
expectAlertError(fn() => hogcare_case_alert_set_read($db, 1, $member(7), $readDoc['id'], true, 1),
    404, 'alert_not_found', 'tierarzt gelesen 404');
expectAlertError(fn() => hogcare_case_alert_set_read($db, 1, $member(4), $readDoc['id'], true, 1),
    404, 'alert_not_found', 'fremder paeppler gelesen 404');
expectAlertError(fn() => hogcare_case_alert_set_read($db, 2, $member(9), $readDoc['id'], true, 1),
    404, 'alert_not_found', 'cross-tenant gelesen 404');
// Bearbeiten erhoeht die Version: wieder ungelesen. Mit alter
// Version markieren bleibt ungelesen (Race), mit neuer gelesen.
$readEdited = hogcare_case_alert_edit($db, 1, $member(2), $readDoc['id'], [
    'category' => 'sonstige', 'note' => 'Korrigierte Beobachtung',
    'decisionRequested' => false, 'expectedVersion' => $readDoc['version'],
])['alert'];
assertTrue($readEdited['read'] === false, 'bearbeitet wieder ungelesen');
expectAlertError(fn() => hogcare_case_alert_set_read($db, 1, $member(2), $readDoc['id'], true, $readDoc['version']),
    409, 'alert_changed', 'alte version 409 statt still wirkungslos');
$remarked = hogcare_case_alert_set_read($db, 1, $member(2), $readDoc['id'], true, $readEdited['version']);
assertTrue($remarked['alert']['read'] === true, 'neue version gelesen');
// Ungelesen ist idempotent und loescht nur den eigenen Eintrag.
$unmarked = hogcare_case_alert_set_read($db, 1, $member(2), $readDoc['id'], false, null);
assertTrue($unmarked['alert']['read'] === false, 'ungelesen markiert');
$unmarkedAgain = hogcare_case_alert_set_read($db, 1, $member(2), $readDoc['id'], false, null);
assertTrue($unmarkedAgain['alert']['read'] === false, 'ungelesen idempotent');
assertTrue((int)$db->query('SELECT COUNT(*) FROM case_alert_reads')->fetchColumn() === 0,
    'kein gelesen-eintrag uebrig, kein audit-noise');
// Station markiert fremde Meldung, Paeppler die eigene; Fallakte
// bleibt vollstaendig, entschiedene Meldung 409, Labor-Ungelesen 404.
$stationMark = hogcare_case_alert_set_read($db, 1, $member(1), $readDoc['id'], true, $readEdited['version']);
assertTrue($stationMark['alert']['read'] === true, 'station fremde meldung gelesen');
$caseView = hogcare_case_alerts_for_case($db, 1, $member(1), 5)['alerts'];
assertTrue(in_array($readDoc['id'], array_column($caseView, 'id'), true),
    'fallakte zeigt gelesene meldung weiter');
hogcare_case_alert_set_read($db, 1, $member(1), $readDoc['id'], false, null);
$db->exec("INSERT INTO case_assignments (tenant_id,case_id,membership_id,place_id,phase,assigned_by_membership_id)
  VALUES (1,5,4,NULL,'aussen',2)");
$carerDoc = hogcare_case_alert_create($db, 1, $member(4), 5,
    $mk(['category' => 'sonstige', 'decisionRequested' => false]))['alert'];
$carerMark = hogcare_case_alert_set_read($db, 1, $member(4), $carerDoc['id'], true, $carerDoc['version']);
assertTrue($carerMark['alert']['read'] === true, 'paeppler eigene meldung gelesen');
expectAlertError(fn() => hogcare_case_alert_set_read($db, 1, $member(5), $carerDoc['id'], false, null),
    404, 'alert_not_found', 'labor ungelesen 404');
$decidedDoc = hogcare_case_alert_create($db, 1, $member(2), 5,
    $mk(['category' => 'rueckkehrbedarf', 'decisionRequested' => true]))['alert'];
hogcare_case_alert_decide($db, 1, $member(2), $decidedDoc['id'], [
    'decision' => 'keine_aenderung', 'decisionNote' => 'Demo Rueckmeldung',
    'expectedVersion' => 1,
]);
expectAlertError(fn() => hogcare_case_alert_set_read($db, 1, $member(2), $decidedDoc['id'], true, 2),
    409, 'alert_not_documented', 'entschieden nicht gelesen-markierbar');
// Fuer alle gelesen (#255): nur Stationsleitung/Admin, wirkt auf
// zweiten Benutzer, persoenlicher Stand bleibt, Bearbeiten macht
// wieder fuer alle ungelesen, offene Entscheidung bleibt sichtbar.
expectAlertError(fn() => hogcare_case_alert_mark_read_for_all($db, 1, $member(2), $carerDoc['id'], 1),
    403, 'alert_read_all_forbidden', 'stationspersonal fuer alle 403');
expectAlertError(fn() => hogcare_case_alert_mark_read_for_all($db, 1, $member(4), $carerDoc['id'], 1),
    403, 'alert_read_all_forbidden', 'paeppler fuer alle 403');
expectAlertError(fn() => hogcare_case_alert_mark_read_for_all($db, 1, $member(5), $carerDoc['id'], 1),
    404, 'alert_not_found', 'labor fuer alle 404');
$allMarked = hogcare_case_alert_mark_read_for_all($db, 1, $member(1), $carerDoc['id'], $carerDoc['version']);
assertTrue($allMarked['alert']['readForAll'] === true
    && $allMarked['alert']['readForAllByName'] === 'Demo 1'
    && $allMarked['alert']['readForAllAt'] !== null, 'fuer alle gelesen mit wer/wann');
$overviewOther = hogcare_case_alerts_overview($db, 1, $member(2))['alerts'];
$foundOther = array_values(array_filter($overviewOther, fn($a) => $a['id'] === $carerDoc['id']))[0];
assertTrue($foundOther['read'] === true && $foundOther['readForAll'] === true,
    'fuer alle wirkt auf zweiten benutzer');
assertTrue(hogcare_case_alerts_overview($db, 1, $member(1))['canMarkReadForAll'] === true
    && hogcare_case_alerts_overview($db, 1, $member(2))['canMarkReadForAll'] === false,
    'canMarkReadForAll nur leitung/admin');
$allOpen = hogcare_case_alert_create($db, 1, $member(2), 5,
    $mk(['category' => 'verschlechterung']))['alert'];
expectAlertError(fn() => hogcare_case_alert_mark_read_for_all($db, 1, $member(1), $allOpen['id'], 1),
    409, 'alert_decision_needed', 'offene entscheidung nicht fuer alle lesbar');
hogcare_case_alert_withdraw($db, 1, $member(2), $allOpen['id'], 1);
$carerEdited = hogcare_case_alert_edit($db, 1, $member(4), $carerDoc['id'], [
    'category' => 'sonstige', 'note' => 'Nach Fuer-alle korrigiert',
    'decisionRequested' => false, 'expectedVersion' => $carerDoc['version'],
])['alert'];
assertTrue($carerEdited['readForAll'] === false && $carerEdited['read'] === false,
    'bearbeitet wieder fuer alle ungelesen');


// Audit: Aktionen vorhanden, keine Notiz-/Begruendungs-Freitexte.
$meta = implode(' ', $db->query('SELECT metadata FROM audit_events')->fetchAll(PDO::FETCH_COLUMN));
assertTrue(!str_contains($meta, 'Demo Korrektur geheim')
    && !str_contains($meta, 'Demo-Notiz geheim')
    && !str_contains($meta, 'Demo Begruendung')
    && !str_contains($meta, 'Demo Rueckmeldung'), 'audit ohne freitext');
$actions = $db->query('SELECT action FROM audit_events')->fetchAll(PDO::FETCH_COLUMN);
foreach (['case.alert_created', 'case.alert_decided', 'case.alert_withdrawn', 'case.alert_edited'] as $action) {
    assertTrue(in_array($action, $actions, true), "audit $action");
}

echo "case alerts tests ok\n";
