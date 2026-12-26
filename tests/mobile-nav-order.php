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
foreach ([[], ['faelle', 'faelle'], ['unbekannt'], [42], 'faelle', ['faelle' => 'x']] as $bad) {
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
echo "mobile nav order tests ok\n";
