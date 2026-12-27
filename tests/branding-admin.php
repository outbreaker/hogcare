<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/branding-lib.php';
function assertTrue(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }
function expectStatus(callable $fn, int $status, string $m): void {
    try { $fn(); } catch (HogcareBrandingException $e) {
        assertTrue($e->status === $status, $m . ' status ' . $e->status);
        return;
    }
    assertTrue(false, $m . ' keine Exception');
}

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT, name TEXT)");
$db->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, is_active INTEGER)");
$db->exec("CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT)");
$db->exec("CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)");
$db->exec("CREATE TABLE tenant_branding (tenant_id INTEGER PRIMARY KEY, product_name TEXT, title TEXT, tagline TEXT, logo TEXT, color_primary TEXT, color_dark TEXT, color_accent TEXT, color_border TEXT, color_background TEXT, updated_by_membership_id INTEGER)");
$db->exec("CREATE TABLE audit_events (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER, actor_user_id INTEGER, action TEXT, event_type TEXT, entity_type TEXT, entity_id TEXT, metadata TEXT)");
$db->exec("INSERT INTO tenants VALUES (1,'demo-ev','Demo e.V.'),(2,'demo-zwei','Demo Zwei')");
$db->exec("INSERT INTO users VALUES (1,1),(2,1),(3,1),(4,1),(5,1)");
$db->exec("INSERT INTO tenant_memberships VALUES (1,1,1,1,NULL,NULL),(2,1,2,1,NULL,NULL),(3,1,3,1,NULL,NULL),(4,1,4,1,NULL,NULL),(5,2,5,1,NULL,NULL)");
$db->exec("INSERT INTO membership_roles VALUES (1,'admin'),(2,'labor'),(3,'innenpaeppler'),(4,'stationsleitung'),(5,'admin')");

$valid = ['clubName' => 'Demo e.V. Neu', 'productName' => 'HogCare', 'title' => 'HogCare – Demo e.V. Neu',
    'tagline' => 'Demo Untertitel', 'logo' => 'branding/logo.svg',
    'colors' => ['primary' => '#364a36', 'dark' => '#2f3d2f', 'accent' => '#98d01a',
        'border' => '#ced6ce', 'background' => '#fff5f0']];

// Rechte: labor 403, paeppler 403, stationsleitung 403, cross tenant 404
expectStatus(fn() => hogcare_branding_actor($db, 2, 1), 403, 'labor 403');
expectStatus(fn() => hogcare_branding_actor($db, 3, 1), 403, 'paeppler 403');
expectStatus(fn() => hogcare_branding_actor($db, 4, 1), 403, 'stationsleitung 403');
expectStatus(fn() => hogcare_branding_actor($db, 1, 2), 404, 'cross tenant 404');
expectStatus(fn() => hogcare_branding_actor($db, 5, 1), 404, 'fremder admin cross tenant 404');

$actor = hogcare_branding_actor($db, 1, 1);
// Ohne Zeile null: statische branding.json bleibt wirksam, keine
// Demo-Werte darueber; Vereinsname getrennt fuer die Vorbefuellung.
$before = hogcare_branding_get($db, $actor);
assertTrue($before['branding'] === null, 'ohne zeile branding null');
assertTrue($before['clubName'] === 'Demo e.V.', 'clubname getrennt');
assertTrue(hogcare_tenant_branding($db, 1, 'Demo e.V.') === null, 'payload ohne zeile null');
assertTrue(hogcare_tenant_branding($db, 2, 'Demo Zwei') === null, 'zweiter verein ohne zeile null');

$first = hogcare_branding_update($db, $actor, $valid);
assertTrue($first['changed'] === true, 'erste zeile ist aenderung');
$saved = $first['branding'];
assertTrue($saved['clubName'] === 'Demo e.V. Neu', 'vereinsname gespeichert');
assertTrue($db->query('SELECT name FROM tenants WHERE id = 1')->fetchColumn() === 'Demo e.V. Neu', 'tenants.name');
assertTrue($db->query('SELECT name FROM tenants WHERE id = 2')->fetchColumn() === 'Demo Zwei', 'cross tenant unveraendert');
assertTrue(hogcare_tenant_branding($db, 1, 'Demo e.V. Neu')['tagline'] === 'Demo Untertitel', 'payload branding');
$audit = $db->query("SELECT metadata FROM audit_events WHERE action = 'branding.updated'")->fetchColumn();
assertTrue(is_string($audit) && str_contains($audit, 'clubname') && !str_contains($audit, 'Demo'), 'audit nur feldnamen ohne werte');

// Unveraendertes Speichern: kein Audit, changed=false.
$again = hogcare_branding_update($db, $actor, $valid);
assertTrue($again['changed'] === false, 'unveraendert changed false');
assertTrue((int)$db->query("SELECT COUNT(*) FROM audit_events WHERE action = 'branding.updated'")->fetchColumn() === 1, 'kein audit ohne aenderung');

// Leerer Untertitel ist darstellbar und bleibt leer.
$noTagline = hogcare_branding_update($db, $actor, [...$valid, 'tagline' => '  ']);
assertTrue($noTagline['changed'] === true && $noTagline['branding']['tagline'] === '', 'leere tagline gespeichert');
assertTrue(hogcare_tenant_branding($db, 1, 'Demo e.V. Neu')['tagline'] === '', 'leere tagline im payload');

// Validierung deutsch 422, keine Teiländerung
foreach ([
    [...$valid, 'clubName' => ''],
    [...$valid, 'productName' => 'IgelApp'],
    [...$valid, 'title' => 'Demo'],
    [...$valid, 'logo' => 'https://example.org/logo.svg'],
    [...$valid, 'logo' => 'branding/../secret.svg'],
    [...$valid, 'colors' => [...$valid['colors'], 'primary' => 'gruen']],
    [...$valid, 'colors' => ['primary' => '#ffffff', 'dark' => '#ffffff', 'accent' => '#ffffff',
        'border' => '#ffffff', 'background' => '#ffffff']],
] as $bad) {
    expectStatus(fn() => hogcare_branding_update($db, $actor, $bad), 422, 'validierung 422');
}
assertTrue($db->query('SELECT name FROM tenants WHERE id = 1')->fetchColumn() === 'Demo e.V. Neu', 'keine teilaenderung');
assertTrue((int)$db->query("SELECT COUNT(*) FROM audit_events WHERE action = 'branding.updated'")->fetchColumn() === 2, 'kein audit bei fehler');

// Vereinsname wie tenants.name: 160 ok, 161 abgelehnt ohne Teiländerung.
$longName = str_repeat('A', 160);
$long = hogcare_branding_update($db, $actor, [...$valid, 'tagline' => '', 'clubName' => $longName]);
assertTrue($long['branding']['clubName'] === $longName, 'clubname 160 ok');
expectStatus(fn() => hogcare_branding_update($db, $actor,
    [...$valid, 'tagline' => '', 'clubName' => str_repeat('A', 161)]), 422, 'clubname 161');
assertTrue($db->query('SELECT name FROM tenants WHERE id = 1')->fetchColumn() === $longName, 'clubname 161 keine teilaenderung');

// Legacy-Schema ohne tenant_branding (Migration 031 nicht gelaufen):
// null, damit die statische branding.json wirksam bleibt.
$legacy = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
assertTrue(hogcare_tenant_branding($legacy, 1, 'Demo e.V.') === null, 'fehlende legacy-tabelle null');

// Echte DB-Fehler duerfen nicht zu null werden: Tabelle vorhanden,
// aber Spalten fehlen -> PDOException erreicht die Fehleroberflaeche.
$broken = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$broken->exec("CREATE TABLE tenant_branding (tenant_id INTEGER PRIMARY KEY)");
try {
    hogcare_tenant_branding($broken, 1, 'Demo e.V.');
    assertTrue(false, 'kaputtes schema keine exception');
} catch (PDOException $e) {
    assertTrue(!hogcare_tenant_branding_table_missing($e), 'kaputtes schema kein legacy-fall');
}

// MySQL-Fehlercodes der fehlenden Tabelle erkennen, andere nicht.
$mysqlMissing = new PDOException("Table 'demo.tenant_branding' doesn't exist");
$mysqlMissing->errorInfo = ['42S02', 1146, "Table 'demo.tenant_branding' doesn't exist"];
assertTrue(hogcare_tenant_branding_table_missing($mysqlMissing), 'mysql 42S02/1146 legacy');
$mysqlColumn = new PDOException("Unknown column 'product_name' in 'field list'");
$mysqlColumn->errorInfo = ['42S22', 1054, "Unknown column 'product_name' in 'field list'"];
assertTrue(!hogcare_tenant_branding_table_missing($mysqlColumn), 'mysql 42S22 kein legacy');
$generic = new PDOException('Connection refused');
$generic->errorInfo = ['HY000', 2002, 'Connection refused'];
assertTrue(!hogcare_tenant_branding_table_missing($generic), 'verbindungsfehler kein legacy');

echo "branding admin tests ok\n";
