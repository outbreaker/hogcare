<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/teams-lib.php';
function assertTrue(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }
function expectStatus(callable $fn, int $status, string $m): void {
    try { $fn(); } catch (HogcareTeamsException $e) {
        assertTrue($e->status === $status, "$m (Status {$e->status} statt $status)");
        return;
    }
    assertTrue(false, "$m (keine Ausnahme)");
}
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { echo "team tests ok (sqlite skipped)\n"; exit(0); }
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT, name TEXT)');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, display_name TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, role_key TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT, PRIMARY KEY (membership_id, role_key))');
$db->exec('CREATE TABLE teams (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER, name TEXT, is_active INTEGER DEFAULT 1, UNIQUE (tenant_id, name))');
$db->exec('CREATE TABLE team_members (tenant_id INTEGER, team_id INTEGER, membership_id INTEGER, team_role TEXT, PRIMARY KEY (team_id, membership_id))');
$db->exec('CREATE TABLE cases (id INTEGER PRIMARY KEY, tenant_id INTEGER, case_number TEXT, status TEXT)');
$db->exec('CREATE TABLE case_assignments (id INTEGER PRIMARY KEY, tenant_id INTEGER, case_id INTEGER, membership_id INTEGER, ended_at TEXT)');
$db->exec('CREATE TABLE shift_slots (id INTEGER PRIMARY KEY, tenant_id INTEGER, shift_date TEXT, starts_at TEXT, ends_at TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE shift_participations (id INTEGER PRIMARY KEY, tenant_id INTEGER, slot_id INTEGER, membership_id INTEGER, ended_at TEXT)');
$db->exec('CREATE TABLE case_alerts (id INTEGER PRIMARY KEY, tenant_id INTEGER, case_id INTEGER, reporter_membership_id INTEGER, status TEXT)');
$db->exec('CREATE TABLE audit_events (id INTEGER PRIMARY KEY, tenant_id INTEGER, actor_user_id INTEGER, action TEXT, event_type TEXT, entity_type TEXT, entity_id TEXT, metadata TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec("INSERT INTO tenants VALUES (1,'demo-ev','Demo e.V.'),(2,'anderer','Anderer e.V.')");
// 1 Leitung, 2 Paeppler (wird Leiter), 3 Paeppler (Stellvertreter), 4 Paeppler, 5 fremder Verein, 6 inaktiv
foreach ([1,2,3,4,5,6] as $i) {
    $db->exec("INSERT INTO users VALUES ($i,'u$i@example.invalid','Person $i'," . ($i === 6 ? 0 : 1) . ')');
}
$db->exec("INSERT INTO tenant_memberships VALUES (1,1,1,'member',1),(2,1,2,'member',1),(3,1,3,'member',1),(4,1,4,'member',1),(5,2,5,'member',1),(6,1,6,'member',1)");
$db->exec('ALTER TABLE tenant_memberships ADD COLUMN offboard_label TEXT');
$db->exec('ALTER TABLE tenant_memberships ADD COLUMN offboarded_at TEXT');
$db->exec("INSERT INTO membership_roles VALUES (1,'stationsleitung'),(2,'innenpaeppler'),(3,'innenpaeppler'),(4,'aussenpaeppler'),(5,'admin'),(6,'innenpaeppler')");

$leitung = hogcare_teams_actor($db, 1, 1);
$paeppler = hogcare_teams_actor($db, 4, 1);
expectStatus(fn() => hogcare_teams_actor($db, 1, 2), 404, 'fremder Verein 404');

// Anlegen nur Leitung/Admin, Name validiert, Duplikat 409.
expectStatus(fn() => hogcare_teams_create($db, $paeppler, 'Nord'), 403, 'Paeppler darf kein Team anlegen');
expectStatus(fn() => hogcare_teams_create($db, $leitung, ' x '), 422, 'zu kurzer Name');
$teamId = hogcare_teams_create($db, $leitung, 'Team Nord');
expectStatus(fn() => hogcare_teams_create($db, $leitung, 'Team Nord'), 409, 'doppelter Name');

// Mitglieder: Leitung setzt Leiter/Stellvertreter; fremd/inaktiv abgelehnt.
hogcare_teams_member_change($db, $leitung, $teamId, 2, 'add', 'leader');
hogcare_teams_member_change($db, $leitung, $teamId, 3, 'add', 'deputy');
expectStatus(fn() => hogcare_teams_member_change($db, $leitung, $teamId, 2, 'add', 'member'), 409, 'doppelt im Team');
expectStatus(fn() => hogcare_teams_member_change($db, $leitung, $teamId, 5, 'add', 'member'), 404, 'fremdes Mitglied');
expectStatus(fn() => hogcare_teams_member_change($db, $leitung, $teamId, 6, 'add', 'member'), 404, 'inaktives Mitglied');
expectStatus(fn() => hogcare_teams_member_change($db, $leitung, $teamId, 4, 'add', 'chef'), 422, 'ungueltige Teamrolle');

// Leiter pflegt eigenes Team, Nichtmitglied nicht.
$leiter = hogcare_teams_actor($db, 2, 1);
$stellvertreter = hogcare_teams_actor($db, 3, 1);
hogcare_teams_member_change($db, $leiter, $teamId, 4, 'add', 'member');
expectStatus(fn() => hogcare_teams_member_change($db, $paeppler, $teamId, 4, 'remove'), 403, 'einfaches Mitglied pflegt nicht');
// Stellvertreter: Mitglieder ja, Leiterrolle nein.
hogcare_teams_member_change($db, $stellvertreter, $teamId, 4, 'setRole', 'deputy');
expectStatus(fn() => hogcare_teams_member_change($db, $stellvertreter, $teamId, 4, 'setRole', 'leader'), 403, 'Stellvertreter vergibt keine Leitung');
expectStatus(fn() => hogcare_teams_member_change($db, $stellvertreter, $teamId, 2, 'remove'), 403, 'Stellvertreter entfernt Leiter nicht');
hogcare_teams_member_change($db, $leiter, $teamId, 4, 'setRole', 'member');

// Letzter Leiter: Entfernen/Herabstufen erst nach Uebergabe.
expectStatus(fn() => hogcare_teams_member_change($db, $leitung, $teamId, 2, 'remove'), 409, 'letzter Leiter bleibt');
expectStatus(fn() => hogcare_teams_member_change($db, $leiter, $teamId, 2, 'setRole', 'member'), 409, 'letzter Leiter keine Selbst-Herabstufung');
hogcare_teams_member_change($db, $leiter, $teamId, 3, 'setRole', 'leader');
hogcare_teams_member_change($db, $leitung, $teamId, 2, 'remove');

// Sichtbarkeit: Paeppler nur eigene Teams, keine Kandidaten fuer einfache Mitglieder.
$list = hogcare_teams_list($db, hogcare_teams_actor($db, 4, 1));
assertTrue(count($list['teams']) === 1 && $list['candidates'] === [] && $list['canCreate'] === false, 'Mitglied sieht nur eigenes Team ohne Kandidaten');
$list = hogcare_teams_list($db, $leitung);
assertTrue($list['canCreate'] === true && count($list['candidates']) === 4, 'Leitung sieht Kandidaten ohne Inaktive/Fremde');
assertTrue($list['teams'][0]['members'][0]['teamRole'] === 'leader', 'Leiter zuerst gelistet');
assertTrue($list['teams'][0]['members'][0]['isRoleActive'] === true, 'active team role marked effective');
// Platz-Zahlen (#166): Leitung sieht alle, Mitglied nur eigene, ohne Team nur Leitung.
$db->exec('CREATE TABLE places (id INTEGER PRIMARY KEY, tenant_id INTEGER, owner_membership_id INTEGER, location_kind TEXT, capacity INTEGER, occupied_count INTEGER, is_active INTEGER)');
$db->exec("INSERT INTO places VALUES (1,1,3,'innen',4,1,1),(2,1,4,'aussen',6,6,1),(3,1,4,'aussen',2,0,0),(4,2,5,'innen',9,0,1)");
$leitungList = hogcare_teams_list($db, $leitung);
assertTrue($leitungList['teams'][0]['capacity'] === [
    'innen' => ['capacity' => 4, 'occupied' => 1, 'free' => 3],
    'aussen' => ['capacity' => 6, 'occupied' => 6, 'free' => 0],
], 'team capacity sums active places only');
assertTrue($leitungList['withoutTeam'] === [['membershipId' => 1, 'displayName' => 'Person 1'],
    ['membershipId' => 2, 'displayName' => 'Person 2']], 'without team only leitung list');
$memberList = hogcare_teams_list($db, hogcare_teams_actor($db, 4, 1));
assertTrue($memberList['teams'][0]['capacity'] === null, 'member sees no team capacity');
assertTrue($memberList['withoutTeam'] === [], 'member sees no without-team list');
foreach ($memberList['teams'][0]['members'] as $member) {
    if ($member['membershipId'] === 4) {
        assertTrue($member['places']['aussen'] === ['capacity' => 6, 'occupied' => 6, 'free' => 0],
            'member sees own place counts');
    } else {
        assertTrue($member['places'] === null, 'member sees no foreign place counts');
    }
}
// Labor/Tierarzt ohne places.view_own erhalten auch eigene Zahlen nicht.
$db->exec("UPDATE membership_roles SET role_key = 'labor' WHERE membership_id = 4");
$laborList = hogcare_teams_list($db, hogcare_teams_actor($db, 4, 1));
assertTrue($laborList['teams'][0]['capacity'] === null, 'labor sees no team capacity');
foreach ($laborList['teams'][0]['members'] as $member) {
    assertTrue($member['places'] === null, 'labor sees no place counts, not even own');
}
$db->exec("UPDATE membership_roles SET role_key = 'aussenpaeppler' WHERE membership_id = 4");
$db->exec("UPDATE tenant_memberships SET is_active = 0 WHERE id = 4");
$inactiveList = hogcare_teams_list($db, $leitung);
assertTrue(end($inactiveList['teams'][0]['members'])['displayName'] === 'Person 4', 'deactivated team member retains name');
assertTrue(end($inactiveList['teams'][0]['members'])['isRoleActive'] === false, 'deactivated role marked inactive');
expectStatus(fn() => hogcare_teams_member_change($db, $leitung, $teamId, 4, 'setRole', 'deputy'), 404, 'inactive team role not assigned');
$db->exec("UPDATE tenant_memberships SET offboard_label = 'Ehemaliges Mitglied #4', is_active = 1 WHERE id = 4");
$offboardedList = hogcare_teams_list($db, $leitung);
assertTrue(end($offboardedList['teams'][0]['members'])['displayName'] === 'Ehemaliges Mitglied #4',
    'offboarded team member masked even if active');
assertTrue(end($offboardedList['teams'][0]['members'])['isRoleActive'] === false, 'offboarded role marked inactive');
expectStatus(fn() => hogcare_teams_member_change($db, $leitung, $teamId, 4, 'setRole', 'deputy'), 404, 'offboarded team role not assigned');
$db->exec("UPDATE tenant_memberships SET offboard_label = 'Ehemaliges Mitglied #2' WHERE id = 2");
expectStatus(fn() => hogcare_teams_member_change($db, $leitung, $teamId, 2, 'add', 'member'), 404, 'offboarded member not added');
$db->exec("UPDATE tenant_memberships SET offboard_label = 'Z Ehemaliges Mitglied #2' WHERE id = 2");
$db->exec("INSERT INTO team_members VALUES (1,$teamId,2,'member')");
$sameRole = array_values(array_filter(hogcare_teams_list($db, $leitung)['teams'][0]['members'],
    static fn($member) => $member['teamRole'] === 'member'));
assertTrue(array_column($sameRole, 'membershipId') === [4, 2],
    'team member ordering follows displayed pseudonyms');
$db->exec("DELETE FROM team_members WHERE team_id = $teamId AND membership_id = 2");
$db->exec('UPDATE tenant_memberships SET offboard_label = NULL WHERE id = 2');
$db->exec('UPDATE tenant_memberships SET is_active = 1, offboard_label = NULL WHERE id = 4');
// Eine ausstehende Leitungsrolle ist keine aktive Vertretung.
$db->exec("INSERT INTO team_members VALUES (1,$teamId,2,'leader')");
$db->exec("UPDATE tenant_memberships SET is_active = 0 WHERE id = 2");
expectStatus(fn() => hogcare_teams_member_change($db, $leitung, $teamId, 3, 'setRole', 'member'), 409,
    'deactivated leader cannot replace last active leader');
$db->exec("UPDATE tenant_memberships SET offboard_label = 'Ehemaliges Mitglied #2' WHERE id = 2");
expectStatus(fn() => hogcare_teams_member_change($db, $leitung, $teamId, 3, 'setRole', 'member'), 409,
    'offboarded leader cannot replace last active leader');
hogcare_teams_member_change($db, $leitung, $teamId, 2, 'remove');
assertTrue((int)$db->query("SELECT COUNT(*) FROM team_members WHERE team_id = $teamId AND membership_id = 2")->fetchColumn() === 0,
    'pending offboarded leader removable after active handover');
$db->exec('UPDATE tenant_memberships SET is_active = 1, offboard_label = NULL WHERE id = 2');
// Teamrollen verleihen keine Fachrechte.
assertTrue(!hogcare_can($db, 3, 1, 'teams.manage'), 'Teamleiter ohne Fachrolle kein teams.manage');
assertTrue(!hogcare_can($db, 3, 1, 'cases.view_all'), 'Teamwechsel aendert keine Fallrechte');


// Schutzregeln (#17): Entfernen/Deaktivieren bei aktiven Fällen,
// offenen Schichten/Aufgaben blockiert (409, keine Teiländerung).
$future = date('Y-m-d', strtotime('+7 days'));
$past = date('Y-m-d', strtotime('-7 days'));
$db->exec("INSERT INTO cases VALUES (101,1,'2026-DEMO-0101','aktiv'),(102,1,'2026-DEMO-0102','abgeschlossen')");
hogcare_teams_member_change($db, $leitung, $teamId, 2, 'add', 'member');
$db->exec('INSERT INTO case_assignments VALUES (1,1,101,2,NULL)');
try {
    hogcare_teams_member_change($db, $leitung, $teamId, 2, 'remove');
    assertTrue(false, 'aktiver Fall blockiert Entfernen');
} catch (HogcareTeamsException $e) {
    assertTrue($e->status === 409 && str_contains($e->getMessage(), '1 aktiver Fall')
        && str_contains($e->getMessage(), '2026-DEMO-0101'),
        '409 mit Anzahl und Fallnummer fuer Leitung: ' . $e->getMessage());
}
assertTrue((int)$db->query("SELECT COUNT(*) FROM team_members WHERE team_id = $teamId AND membership_id = 2")->fetchColumn() === 1,
    'Mitgliedschaft bleibt bei 409');
// Teamleiter ohne cases.view_all sieht keine Fallnummer.
try {
    hogcare_teams_member_change($db, hogcare_teams_actor($db, 3, 1), $teamId, 2, 'remove');
    assertTrue(false, 'aktiver Fall blockiert auch Leiter');
} catch (HogcareTeamsException $e) {
    assertTrue($e->status === 409 && !str_contains($e->getMessage(), '2026-DEMO-0101'),
        'keine Fallnummer ohne cases.view_all');
}
// Nach Übergabe/Abschluss (Zuweisung beendet) geht Entfernen + Audit.
$db->exec("UPDATE case_assignments SET ended_at = '2026-12-26 10:00:00' WHERE id = 1");
hogcare_teams_member_change($db, $leitung, $teamId, 2, 'remove');
assertTrue((int)$db->query("SELECT COUNT(*) FROM audit_events WHERE action = 'team.member_removed' AND entity_id = '$teamId'")->fetchColumn() >= 1,
    'Entfernen nach Übergabe auditiert');
// Abgeschlossener Fall mit offener Zuweisung blockiert nicht.
hogcare_teams_member_change($db, $leitung, $teamId, 2, 'add', 'member');
$db->exec('INSERT INTO case_assignments VALUES (2,1,102,2,NULL)');
hogcare_teams_member_change($db, $leitung, $teamId, 2, 'remove');
// Offene/zukünftige Schicht blockiert, vergangene/beendete nicht.
hogcare_teams_member_change($db, $leitung, $teamId, 2, 'add', 'member');
$db->exec("INSERT INTO shift_slots VALUES (1,1,'$future','08:00:00','16:00:00',1),(2,1,'$past','08:00:00','16:00:00',1),(3,1,'$future','08:00:00','16:00:00',0)");
$db->exec('INSERT INTO shift_participations VALUES (1,1,1,2,NULL)');
try {
    hogcare_teams_member_change($db, $leitung, $teamId, 2, 'remove');
    assertTrue(false, 'zukünftige Schicht blockiert Entfernen');
} catch (HogcareTeamsException $e) {
    assertTrue($e->status === 409
        && str_contains($e->getMessage(), 'Schichtteilnahmen beenden oder die Person im Schicht-Eintrag ändern'),
        '409 mit Schicht-Lösungshinweis: ' . $e->getMessage());
}
$db->exec("UPDATE shift_participations SET ended_at = '2026-12-26 10:00:00' WHERE id = 1");
$db->exec('INSERT INTO shift_participations VALUES (2,1,2,2,NULL),(3,1,3,2,NULL)');
hogcare_teams_member_change($db, $leitung, $teamId, 2, 'remove');
// Offene Aufgabe (Auffälligkeitsmeldung) blockiert, entschiedene nicht.
hogcare_teams_member_change($db, $leitung, $teamId, 2, 'add', 'member');
$db->exec("INSERT INTO case_alerts VALUES (1,1,101,2,'offen')");
expectStatus(fn() => hogcare_teams_member_change($db, $leitung, $teamId, 2, 'remove'), 409,
    'offene Aufgabe blockiert Entfernen');
$db->exec("UPDATE case_alerts SET status = 'entschieden' WHERE id = 1");
hogcare_teams_member_change($db, $leitung, $teamId, 2, 'remove');
// Offene Meldung blockiert unabhaengig vom Fallstatus: auch an einem
// abgeschlossenen Fall ist sie eine offene Aufgabe (Copilot PR #138).
hogcare_teams_member_change($db, $leitung, $teamId, 2, 'add', 'member');
$db->exec("INSERT INTO case_alerts VALUES (3,1,102,2,'offen')");
expectStatus(fn() => hogcare_teams_member_change($db, $leitung, $teamId, 2, 'remove'), 409,
    'offene Meldung an abgeschlossenem Fall blockiert Entfernen');
assertTrue((int)$db->query("SELECT COUNT(*) FROM team_members WHERE team_id = $teamId AND membership_id = 2")->fetchColumn() === 1,
    'Mitgliedschaft bleibt bei offener Meldung an abgeschlossenem Fall');
$db->exec("UPDATE case_alerts SET status = 'zurueckgezogen' WHERE id = 3");
hogcare_teams_member_change($db, $leitung, $teamId, 2, 'remove');
// Deaktivieren: aktive Fälle/Schichten/Aufgaben irgendeines Mitglieds blockieren.
$team2 = hogcare_teams_create($db, $leitung, 'Team Schutz');
hogcare_teams_member_change($db, $leitung, $team2, 4, 'add', 'member');
$db->exec('INSERT INTO case_assignments VALUES (3,1,101,4,NULL)');
expectStatus(fn() => hogcare_teams_set_active($db, $leitung, $team2, false), 409,
    'aktiver Fall blockiert Deaktivieren');
assertTrue((int)$db->query("SELECT is_active FROM teams WHERE id = $team2")->fetchColumn() === 1,
    'Team bleibt aktiv bei 409');
$db->exec("UPDATE case_assignments SET ended_at = '2026-12-26 10:00:00' WHERE id = 3");
$db->exec('INSERT INTO shift_participations VALUES (4,1,1,4,NULL)');
expectStatus(fn() => hogcare_teams_set_active($db, $leitung, $team2, false), 409,
    'offene Schicht blockiert Deaktivieren');
$db->exec("UPDATE shift_participations SET ended_at = '2026-12-26 10:00:00' WHERE id = 4");
$db->exec("INSERT INTO case_alerts VALUES (2,1,101,4,'offen')");
expectStatus(fn() => hogcare_teams_set_active($db, $leitung, $team2, false), 409,
    'offene Aufgabe blockiert Deaktivieren');
$db->exec("UPDATE case_alerts SET status = 'zurueckgezogen' WHERE id = 2");
hogcare_teams_set_active($db, $leitung, $team2, false);
assertTrue((int)$db->query("SELECT is_active FROM teams WHERE id = $team2")->fetchColumn() === 0,
    'Deaktivieren ohne Blocker ok');
// Schicht-Blocker nach Endzeit (Europe/Berlin, Nachtschicht):
// heute beendet blockiert nicht, heute laufend/zukünftig schon.
$berlin = new DateTimeZone('Europe/Berlin');
$nowFixed = new DateTimeImmutable('2026-06-15 12:00:00', $berlin);
$db->exec("INSERT INTO shift_slots VALUES
    (10,1,'2026-06-15','06:00:00','10:00:00',1),
    (11,1,'2026-06-15','08:00:00','16:00:00',1),
    (12,1,'2026-06-16','08:00:00','16:00:00',1),
    (13,1,'2026-06-14','22:00:00','06:00:00',1),
    (14,1,'2026-06-15','22:00:00','06:00:00',1)");
$db->exec('INSERT INTO shift_participations VALUES
    (10,1,10,4,NULL),(11,1,11,4,NULL),(12,1,12,4,NULL),(13,1,13,4,NULL),(14,1,14,4,NULL)');
$shiftBlockers = hogcare_teams_blockers($db, $leitung, [4], $nowFixed);
assertTrue($shiftBlockers['shifts'] === 3,
    'laufend + zukünftig + kommende Nachtschicht blockieren, heute beendet und Nachtschicht beendet nicht: '
    . $shiftBlockers['shifts']);
$db->exec('DELETE FROM shift_participations WHERE id IN (10,11,12,13,14)');
$db->exec('DELETE FROM shift_slots WHERE id IN (10,11,12,13,14)');
// Lösungshinweise je Kategorie in einer Meldung.
$allHints = hogcare_teams_blockers_message(
    ['cases' => 1, 'caseNumbers' => [], 'shifts' => 1, 'tasks' => 1], 'Das Entfernen');
assertTrue(str_contains($allHints, 'aktive Fälle übergeben oder abschließen')
    && str_contains($allHints, 'Schichtteilnahmen beenden oder die Person im Schicht-Eintrag ändern')
    && str_contains($allHints, 'Auffälligkeitsmeldungen entscheiden oder zurückziehen'),
    '409-Lösungshinweise je Kategorie: ' . $allHints);
// Cross-Tenant: fremdes Team entfernen/deaktivieren ist 404.
$fremd = hogcare_teams_actor($db, 5, 2);
expectStatus(fn() => hogcare_teams_set_active($db, $fremd, $teamId, false), 404,
    'fremdes Team deaktivieren 404');
expectStatus(fn() => hogcare_teams_member_change($db, $fremd, $teamId, 4, 'remove'), 404,
    'fremdes Team Mitglied entfernen 404');

// Umbenennen/Deaktivieren nur Leitung; deaktiviertes Team nimmt keine Mitglieder.
expectStatus(fn() => hogcare_teams_rename($db, $stellvertreter, $teamId, 'Neu'), 403, 'Leiter benennt nicht um');
hogcare_teams_rename($db, $leitung, $teamId, 'Team Nord-Ost');
// isActive: nur JSON-Boolean; fehlend/String/Zahl/Array sind 422 und aendern nichts.
assertTrue(hogcare_teams_valid_is_active(true) === true, 'isActive true gueltig');
assertTrue(hogcare_teams_valid_is_active(false) === false, 'isActive false gueltig');
foreach ([null, 'true', 'false', 1, 0, '', []] as $invalid) {
    expectStatus(fn() => hogcare_teams_valid_is_active($invalid), 422, 'isActive Nicht-Boolean 422: ' . var_export($invalid, true));
}
assertTrue((int)$db->query("SELECT is_active FROM teams WHERE id = $teamId")->fetchColumn() === 1, 'ungueltiges isActive deaktiviert nicht');
// Endpoint validiert vor dem Mutator (Reihenfolge im Quelltext).
$endpoint = (string)file_get_contents(__DIR__ . '/../public/api/teams.php');
$validPos = strpos($endpoint, 'hogcare_teams_valid_is_active');
$mutatorPos = strpos($endpoint, 'hogcare_teams_set_active');
assertTrue($validPos !== false && $mutatorPos !== false && $validPos < $mutatorPos, 'isActive-Validierung vor Mutator');
hogcare_teams_set_active($db, $leitung, $teamId, false);
expectStatus(fn() => hogcare_teams_member_change($db, $leitung, $teamId, 2, 'add', 'member'), 409, 'deaktiviertes Team');
$list = hogcare_teams_list($db, hogcare_teams_actor($db, 4, 1));
assertTrue($list['teams'] === [], 'inaktives Team fuer Mitglieder unsichtbar');
$list = hogcare_teams_list($db, $leitung);
$inactive = array_values(array_filter($list['teams'], static fn($t) => $t['id'] === $teamId));
assertTrue(count($inactive) === 1 && $inactive[0]['isActive'] === false, 'Leitung sieht inaktives Team');
expectStatus(fn() => hogcare_teams_load($db, hogcare_teams_actor($db, 5, 2), $teamId), 404, 'fremdes Team 404');

echo "team tests ok\n";
