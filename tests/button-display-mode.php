<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/auth-lib.php';
function assertTrue(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }

// Decode: Default Icon, unbekannt/korrupt sicher auf Default.
assertTrue(hogcare_button_display_mode_decode(null) === 'icon', 'null = icon default');
assertTrue(hogcare_button_display_mode_decode('') === 'icon', 'leer = icon');
assertTrue(hogcare_button_display_mode_decode('icon') === 'icon', 'icon');
assertTrue(hogcare_button_display_mode_decode('icon-text') === 'icon-text', 'icon-text');
assertTrue(hogcare_button_display_mode_decode('text') === 'text', 'text');
assertTrue(hogcare_button_display_mode_decode('emoji') === 'icon', 'unbekannt = icon');
assertTrue(hogcare_button_display_mode_decode(42) === 'icon', 'zahl = icon');

// Validate: nur drei Modi.
foreach (['icon', 'icon-text', 'text'] as $mode) {
    assertTrue(hogcare_button_display_mode_validate($mode) === $mode, "gueltig $mode");
}
foreach ([null, '', 'ICON', 'icon_text', 42, ['icon']] as $bad) {
    $threw = false;
    try { hogcare_button_display_mode_validate($bad); } catch (InvalidArgumentException) { $threw = true; }
    assertTrue($threw, 'ungueltig abgelehnt: ' . json_encode($bad));
}

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { echo "button display mode tests ok (sqlite skipped)\n"; exit(0); }
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT, name TEXT)');
$db->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, password_hash TEXT, display_name TEXT, is_active INTEGER, button_display_mode TEXT NOT NULL DEFAULT 'icon')");
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, role_key TEXT, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT, mobile_nav_order TEXT)');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)');
$db->exec('CREATE TABLE stations (id INTEGER PRIMARY KEY, tenant_id INTEGER, slug TEXT, name TEXT, code TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE teams (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE team_members (team_id INTEGER, membership_id INTEGER, team_role TEXT)');
$db->exec("INSERT INTO tenants VALUES (1,'demo-ev','Demo e.V.')");
$db->exec("INSERT INTO users (id,email,display_name,is_active) VALUES (1,'a@example.invalid','A',1),(2,'b@example.invalid','B',1),(3,'c@example.invalid','C',0)");
$db->exec("INSERT INTO tenant_memberships VALUES (1,1,1,'member',1,NULL,NULL,NULL),(2,1,2,'member',1,NULL,NULL,NULL)");
$db->exec("INSERT INTO membership_roles VALUES (1,'labor'),(2,'innenpaeppler')");

// Default, Speichern nur eigener Nutzer, anderer unveraendert.
assertTrue(hogcare_button_display_mode($db, 1) === 'icon', 'default icon');
assertTrue(hogcare_save_button_display_mode($db, 1, 'text'), 'speichern eigener nutzer');
assertTrue(hogcare_button_display_mode($db, 1) === 'text', 'gespeichert text');
assertTrue(hogcare_button_display_mode($db, 2) === 'icon', 'anderer nutzer unveraendert');
$payload = hogcare_user_payload($db, ['id' => 1, 'email' => 'a@example.invalid', 'display_name' => 'A']);
assertTrue($payload['buttonDisplayMode'] === 'text', 'payload modus');
$payload2 = hogcare_user_payload($db, ['id' => 2, 'email' => 'b@example.invalid', 'display_name' => 'B']);
assertTrue($payload2['buttonDisplayMode'] === 'icon', 'payload anderer default');
// Deaktiviert/unbekannt: false, keine Aenderung.
assertTrue(!hogcare_save_button_display_mode($db, 3, 'text'), 'deaktiviert false');
assertTrue(!hogcare_save_button_display_mode($db, 99, 'text'), 'unbekannt false');
// Korrupter gespeicherter Wert faellt auf Default zurueck.
$db->exec("UPDATE users SET button_display_mode = 'kaputt' WHERE id = 1");
assertTrue(hogcare_button_display_mode($db, 1) === 'icon', 'korrupt = icon');

// Fehlende Spalte vor Migration 035: Lesen = Default, kein Fehler.
$legacy = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$legacy->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, is_active INTEGER)');
$legacy->exec('INSERT INTO users VALUES (1, 1)');
assertTrue(hogcare_button_display_mode($legacy, 1) === 'icon', 'legacy ohne spalte = icon');

echo "button display mode tests ok\n";
