<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/organisation-lib.php';
function orgAssert(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }
function expectOrgStatus(callable $fn, int $status, string $m): void {
    try { $fn(); } catch (HogcareOrganisationException $e) {
        orgAssert($e->status === $status, "$m (Status {$e->status} statt $status)");
        return;
    }
    orgAssert(false, "$m (keine Ausnahme)");
}
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { echo "organisation tests ok (sqlite skipped)\n"; exit(0); }
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT, name TEXT)');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, display_name TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, role_key TEXT, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT)');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT, PRIMARY KEY (membership_id, role_key))');
$db->exec('CREATE TABLE stations (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, code TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE teams (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE team_members (tenant_id INTEGER, team_id INTEGER, membership_id INTEGER, team_role TEXT, PRIMARY KEY (team_id, membership_id))');
$db->exec("INSERT INTO tenants VALUES (1,'demo-ev','Demo e.V.'),(2,'anderer','Anderer e.V.')");
// 1 Leitung, 2 Personal, 3 Paeppler multi (2 Teams, 2 Rollen), 4 Paeppler ohne Team,
// 5 Labor ohne Team, 6 Labor im Team, 7 inaktiv ohne Team, 8 fremder Verein,
// 9 nur in inaktivem Team, 10 offgeboardet im Team
$names = [1=>'Leitung Demo',2=>'Personal Demo',3=>'Multi Demo',4=>'Ohne Team Demo',5=>'Labor Demo',
          6=>'Labor Team Demo',7=>'Inaktiv Demo',8=>'Fremd Demo',9=>'Alt Team Demo',10=>'Ehemaliges Mitglied #10'];
foreach ($names as $i => $name) {
    $db->exec("INSERT INTO users VALUES ($i,'u$i@example.invalid','$name',1)");
}
$db->exec("INSERT INTO tenant_memberships VALUES
 (1,1,1,'member',1,NULL,NULL),(2,1,2,'member',1,NULL,NULL),(3,1,3,'member',1,NULL,NULL),
 (4,1,4,'member',1,NULL,NULL),(5,1,5,'member',1,NULL,NULL),(6,1,6,'member',1,NULL,NULL),
 (7,1,7,'member',0,NULL,NULL),(8,2,8,'member',1,NULL,NULL),(9,1,9,'member',1,NULL,NULL),
 (10,1,10,'member',0,'2026-01-01 00:00:00','Ehemaliges Mitglied #10')");
$db->exec("INSERT INTO membership_roles VALUES
 (1,'stationsleitung'),(2,'stationspersonal'),(3,'innenpaeppler'),(3,'aussenpaeppler'),
 (4,'innenpaeppler'),(5,'labor'),(6,'labor'),(7,'innenpaeppler'),(8,'admin'),(9,'aussenpaeppler')");
$db->exec("INSERT INTO stations VALUES (1,1,'Demo-Station','DEMO',1),(2,1,'Demo-Nebenstation','NEBEN',0),(3,2,'Fremde Station','FREMD',1)");
$db->exec("INSERT INTO teams VALUES (1,1,'Team Nord',1),(2,1,'Team Süd',1),(3,1,'Team Leer',1),(4,1,'Team Alt',0),(5,2,'Fremdes Team',1)");
$db->exec("INSERT INTO team_members VALUES
 (1,1,3,'leader'),(1,1,6,'member'),(1,1,10,'member'),
 (1,2,3,'deputy'),(1,4,9,'member'),(2,5,8,'leader')");

// Fremder Verein 404, Labor ohne Team 403.
expectOrgStatus(fn() => hogcare_organisation_actor($db, 1, 2), 404, 'fremder Verein 404');
expectOrgStatus(fn() => hogcare_organisation_tree($db, hogcare_organisation_actor($db, 5, 1)), 403, 'labor ohne Team 403');

// Leitung: alles inkl. inaktiver Station/Teams/Personen, keine PII.
$leitung = hogcare_organisation_tree($db, hogcare_organisation_actor($db, 1, 1));
orgAssert($leitung['tenant']['name'] === 'Demo e.V.', 'Wurzel ist der Verein');
orgAssert(count($leitung['stations']) === 2 && $leitung['stations'][1]['isActive'] === false,
    'inaktive Station sichtbar und gekennzeichnet, fremde Station fehlt');
orgAssert(count($leitung['teams']) === 4, 'Leitung sieht auch inaktives Team, fremdes fehlt');
$nord = $leitung['teams'][1];
orgAssert($nord['name'] === 'Team Nord' && $nord['members'][0]['teamRole'] === 'leader',
    'Teamleitung zuerst');
orgAssert($nord['members'][0]['roleLabels'] === ['Außenpäppler', 'Innenpäppler'],
    'Mehrfachrollen vollstaendig');
$multiInSued = $leitung['teams'][2]['members'][0];
orgAssert($multiInSued['membershipId'] === 3 && $multiInSued['teamRole'] === 'deputy',
    'Mehrfachmitgliedschaft: dieselbe Person als Stellvertretung im zweiten Team');
orgAssert($leitung['teams'][0]['name'] === 'Team Leer' && $leitung['teams'][0]['members'] === [], 'leeres Team bleibt sichtbar');
$offboarded = $nord['members'][array_search(10, array_column($nord['members'], 'membershipId'), true)];
orgAssert($offboarded['displayName'] === 'Ehemaliges Mitglied #10' && $offboarded['isActive'] === false,
    'offgeboardetes Teammitglied maskiert und inaktiv');
$personIds = array_column($leitung['persons'], 'membershipId');
orgAssert(in_array(7, $personIds, true), 'Leitung sieht inaktive Person');
orgAssert(!in_array(8, $personIds, true), 'fremde Person fehlt');
$unassigned = array_values(array_filter($leitung['persons'], static fn(array $p): bool => $p['teamCount'] === 0));
orgAssert(array_column($unassigned, 'membershipId') === [7, 5, 1, 4, 2],
    'Nicht zugeordnet: Personen ohne Team');
orgAssert(!in_array(9, array_column($unassigned, 'membershipId'), true),
    'Person nur in inaktivem Team ist nicht "nicht zugeordnet"');
$json = json_encode($leitung);
orgAssert(!str_contains($json, '@example.invalid') && !str_contains($json, 'email'),
    'keine E-Mail-/Kontakt-PII im DTO');
$leitungCounts = array_column($leitung['persons'], 'teamCount', 'membershipId');
orgAssert($leitungCounts[3] === 2 && $leitungCounts[9] === 1 && $leitungCounts[4] === 0,
    'teamCount Leitung zaehlt alle sichtbaren Teams inkl. inaktiver');

// Personal: Stationen + alle aktiven Teams/Personen, keine inaktiven
// Teams/Personen in der Personenliste.
$personal = hogcare_organisation_tree($db, hogcare_organisation_actor($db, 2, 1));
orgAssert(count($personal['stations']) === 2, 'Personal sieht Stationen');
orgAssert(count($personal['teams']) === 3, 'Personal sieht kein inaktives Team');
orgAssert(!in_array(7, array_column($personal['persons'], 'membershipId'), true),
    'Personal sieht keine inaktive Person in der Personenliste');
$personalCounts = array_column($personal['persons'], 'teamCount', 'membershipId');
orgAssert(($personalCounts[9] ?? null) === 0 && $personalCounts[3] === 2,
    'teamCount Personal zaehlt nur sichtbare Teams, inaktives Team wird nicht verraten');
orgAssert(in_array(9, array_column(array_filter($personal['persons'],
        static fn(array $p): bool => $p['teamCount'] === 0), 'membershipId'), true),
    'Person nur in inaktivem Team erscheint fuer Personal unter Nicht zugeordnet statt zu verschwinden');
$personalNord = $personal['teams'][1];
orgAssert(!in_array(10, array_column($personalNord['members'], 'membershipId'), true),
    'Personal sieht keine inaktive Person auch nicht als Teammitglied');

// Paeppler: nur eigene Teams, keine Stationen, keine Personenliste.
$paeppler = hogcare_organisation_tree($db, hogcare_organisation_actor($db, 3, 1));
orgAssert($paeppler['stations'] === [] && $paeppler['persons'] === [],
    'Paeppler ohne Stationen und ohne Personenliste');
orgAssert(array_column($paeppler['teams'], 'name') === ['Team Nord', 'Team Süd'],
    'Paeppler sieht nur eigene Teams');
orgAssert(!in_array(10, array_column($paeppler['teams'][0]['members'], 'membershipId'), true),
    'Paeppler sieht keine inaktive Person als Teammitglied');
orgAssert($paeppler['scope']['canViewAllTeams'] === false, 'Scope ehrlich: nur eigene Teams');

// Paeppler ohne Team: leerer eigener Zweig statt 403.
$ohneTeam = hogcare_organisation_tree($db, hogcare_organisation_actor($db, 4, 1));
orgAssert($ohneTeam['teams'] === [], 'Paeppler ohne Team sieht leeren Team-Zweig');

// Labor im Team: nur dieses Team, keine Stationen/Personenliste, keine PII.
$labor = hogcare_organisation_tree($db, hogcare_organisation_actor($db, 6, 1));
orgAssert(array_column($labor['teams'], 'name') === ['Team Nord']
    && $labor['stations'] === [] && $labor['persons'] === [],
    'Labor sieht nur eigenes Team');
orgAssert(!str_contains(json_encode($labor), '@example.invalid'), 'Labor nie Kontakt-PII');
orgAssert(!in_array(10, array_column($labor['teams'][0]['members'], 'membershipId'), true),
    'Labor sieht keine inaktive Person als Teammitglied');

echo "organisation tests ok\n";
