<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/export-lib.php';
function assertTrue(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }
function expectExportStatus(callable $fn, int $status, string $m): void {
    try { $fn(); assertTrue(false, $m); }
    catch (HogcareExportException $e) { assertTrue($e->status === $status, "$m (Status {$e->status})"); }
}

// CSV-Injection: alle Formel-Präfixe, auch nach Leerzeichen/Tabs.
foreach (['=SUMME(A1)', '+2+2', '-2+2', '@SUMME(A1)', '|calc', '%0A=1', '  =1+1', "\t=1+1", "\tText", "\rText", "\n=1+1", "\u{00A0}=1+1", "\u{FEFF}=1+1"] as $evil) {
    $cell = hogcare_export_cell($evil);
    assertTrue(str_starts_with($cell, "\"'"), 'injection neutralisiert: ' . json_encode($evil));
}
assertTrue(hogcare_export_cell('Normaler Text') === '"Normaler Text"', 'normaler text unveraendert');
assertTrue(hogcare_export_cell(-5) === '-5', 'echte zahl nicht verfaelscht');
assertTrue(hogcare_export_cell(1200) === '1200', 'gewicht numerisch');
assertTrue(hogcare_export_cell(null) === '', 'null leer');
assertTrue(hogcare_export_cell('a;b"c') === '"a;b""c"', 'quoting semikolon/anfuehrung');

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { echo "export tests ok (sqlite skipped)\n"; exit(0); }
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE tenants (id INTEGER PRIMARY KEY, name TEXT)");
$db->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, is_active INTEGER)");
$db->exec("CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT)");
$db->exec("CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)");
$db->exec("CREATE TABLE stations (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, code TEXT)");
$db->exec("CREATE TABLE cases (id INTEGER PRIMARY KEY, tenant_id INTEGER, station_id INTEGER, intake_at TEXT,
  case_number TEXT, intake_reason TEXT, weight_grams INTEGER, sex TEXT, age_class TEXT,
  status TEXT, closure_type TEXT, closed_at TEXT)");
$db->exec("CREATE TABLE case_finder_details (tenant_id INTEGER, case_id INTEGER, finder_name TEXT, find_location TEXT, finder_contact TEXT, delivered_by TEXT)");
$db->exec("CREATE TABLE audit_events (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER, actor_user_id INTEGER,
  action TEXT, event_type TEXT, entity_type TEXT, entity_id TEXT, metadata TEXT)");

// Demo e.V. (1) mit Demo-Station (10), fremder Verein (2) mit Station (20).
$db->exec("INSERT INTO tenants VALUES (1,'Demo e.V.'),(2,'Demo Fremd e.V.')");
$db->exec("INSERT INTO stations VALUES (10,1,'Demo-Station','DEMO'),(11,1,'Demo-Nebenstation','DEMO2'),(20,2,'Fremde Station','FREMD')");
// 1=Stationsleitung, 2=Labor, 3=Stationspersonal (finder.view, kein export.run), 4=Admin.
$db->exec("INSERT INTO users VALUES (1,1),(2,1),(3,1),(4,1)");
$db->exec("INSERT INTO tenant_memberships VALUES (1,1,1,1,NULL,NULL),(2,1,2,1,NULL,NULL),(3,1,3,1,NULL,NULL),(4,1,4,1,NULL,NULL)");
$db->exec("INSERT INTO membership_roles VALUES (1,'stationsleitung'),(2,'labor'),(3,'stationspersonal'),(4,'admin')");

// Zeitraumgrenzen: from/to inklusiv, Folgetag exklusiv.
$db->exec("INSERT INTO cases VALUES
  (1,1,10,'2025-12-31 23:59:00','2025-DEMO-1','Vor Zeitraum',300,'weiblich','adult','aktiv',NULL,NULL),
  (2,1,10,'2026-01-01 00:00:00','2026-DEMO-1','=HYPERLINK(\"x\")',450,'männlich','juvenil','abgeschlossen','auswilderung','2026-02-01 10:00:00'),
  (3,1,10,'2026-01-31 23:59:59','2026-DEMO-2','Grund; mit \"Zitat\"',NULL,NULL,NULL,'aktiv',NULL,NULL),
  (4,1,10,'2026-02-01 00:00:00','2026-DEMO-3','Nach Zeitraum',500,NULL,NULL,'aktiv',NULL,NULL),
  (5,2,20,'2026-01-15 12:00:00','2026-FREMD-1','Fremder Fall',600,NULL,NULL,'aktiv',NULL,NULL),
  (6,1,10,'2026-01-20 12:00:00','2026-DEMO-4','Demo',400,NULL,NULL,'abgeschlossen','tierarzt','2026-01-21 10:00:00')");
$db->exec("INSERT INTO case_finder_details VALUES (1,2,'Demo Finder','Demo-Ort','demo@example.invalid','Demo Ueberbringer')");

$leitung = hogcare_export_actor($db, 1, 1);

// Leerer Export: nur BOM + Kopfzeile, trotzdem auditiert.
$empty = hogcare_export_cases_csv($db, $leitung, ['stationId' => 11]);
assertTrue($empty['rowCount'] === 0, 'leer rowcount');
assertTrue(str_starts_with($empty['csv'], "\xEF\xBB\xBF"), 'BOM');
assertTrue(substr_count($empty['csv'], "\r\n") === 1, 'leer nur kopfzeile');
assertTrue(str_contains($empty['csv'], '"Fallnummer";"Station";"Aufnahme"'), 'kopfzeile');
assertTrue(!str_contains($empty['csv'], 'Finder'), 'standard ohne finder-spalte');

// Zeitraumfilter inklusiv/exklusiv + Injection + Quoting im echten Export.
$jan = hogcare_export_cases_csv($db, $leitung, ['from' => '2026-01-01', 'to' => '2026-01-31']);
assertTrue($jan['rowCount'] === 3, 'januar drei faelle');
assertTrue(str_contains($jan['csv'], '2026-DEMO-1') && str_contains($jan['csv'], '2026-DEMO-2'), 'grenzfaelle enthalten');
assertTrue(!str_contains($jan['csv'], '2025-DEMO-1') && !str_contains($jan['csv'], '2026-DEMO-3'), 'ausserhalb ausgeschlossen');
assertTrue(!str_contains($jan['csv'], '2026-FREMD-1'), 'fremder verein nicht enthalten');
assertTrue(str_contains($jan['csv'], "\"'=HYPERLINK"), 'injection im export neutralisiert');
assertTrue(str_contains($jan['csv'], '"Grund; mit ""Zitat"""'), 'quoting im export');
assertTrue(str_contains($jan['csv'], ';450;'), 'gewicht numerisch im export');
assertTrue(str_contains($jan['csv'], '"01.01.2026 00:00"'), 'deutsches datum');
assertTrue(str_contains($jan['csv'], '"Auswilderung"'), 'abschlussart deutsch');
assertTrue(str_contains($jan['csv'], '"Übergabe an Tierarzt"'), 'tierarzt zentrale beschriftung');
assertTrue(!str_contains($jan['csv'], 'Demo Finder'), 'standard ohne finder-pii');

// Ungültiger Zeitraum / fremde Station.
expectExportStatus(fn() => hogcare_export_cases_csv($db, $leitung, ['from' => '2026-02-30']), 422, 'ungueltiges datum');
expectExportStatus(fn() => hogcare_export_cases_csv($db, $leitung, ['from' => '2026-02-01', 'to' => '2026-01-01']), 422, 'from nach to');
expectExportStatus(fn() => hogcare_export_cases_csv($db, $leitung, ['stationId' => 20]), 404, 'fremde station 404');
expectExportStatus(fn() => hogcare_export_cases_csv($db, $leitung, ['stationId' => 999]), 404, 'unbekannte station 404');

// Rechte: Cross-Tenant 404, Labor 403, Stationspersonal ohne export.run 403.
expectExportStatus(fn() => hogcare_export_actor($db, 1, 2), 404, 'cross-tenant 404');
expectExportStatus(fn() => hogcare_export_actor($db, 2, 1), 403, 'labor 403');
expectExportStatus(fn() => hogcare_export_actor($db, 2, 1, true), 403, 'labor finder 403');
expectExportStatus(fn() => hogcare_export_actor($db, 3, 1), 403, 'personal ohne export.run 403');

// Finder-Spalten nur mit Recht + Audit, Metadaten ohne PII.
$withFinder = hogcare_export_cases_csv($db, $leitung, ['from' => '2026-01-01', 'to' => '2026-01-31', 'includeFinder' => true]);
assertTrue(str_contains($withFinder['csv'], '"Finder";"Fundort";"Kontakt";"Überbringer"'), 'finder-kopfzeile');
assertTrue(str_contains($withFinder['csv'], 'Demo Finder'), 'finder enthalten');
$audit = $db->query("SELECT action, entity_type, entity_id, metadata FROM audit_events ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
assertTrue(count($audit) === 3, 'drei audit-eintraege');
assertTrue($audit[2]['action'] === 'export.cases_csv' && $audit[2]['entity_type'] === 'tenant', 'audit aktion');
$meta = json_decode($audit[2]['metadata'], true);
assertTrue($meta === ['row_count' => 3, 'status' => 'with_finder'], 'audit metadaten allowlist');
assertTrue(!str_contains($audit[2]['metadata'], 'Demo'), 'audit ohne pii');
assertTrue(json_decode($audit[0]['metadata'], true)['status'] === 'standard', 'audit standard');

// includeFinder ohne finder.view: 403 (Verteidigung in der Tiefe; in der
// aktuellen Matrix hat jede export.run-Rolle auch finder.view/Admin-*).
$noFinderRight = $leitung;
$noFinderRight['canFinder'] = false;
expectExportStatus(fn() => hogcare_export_cases_csv($db, $noFinderRight, ['includeFinder' => true]), 403, 'finder ohne recht 403');
assertTrue((int)$db->query("SELECT COUNT(*) FROM audit_events")->fetchColumn() === 3, 'kein audit bei 403');

// Zeilenlimit: Fehler statt stiller Kürzung, kein Audit-Eintrag.
$db->beginTransaction();
$bulk = $db->prepare("INSERT INTO cases VALUES (?,1,11,'2026-03-01 10:00:00',?,'Demo',NULL,NULL,NULL,'aktiv',NULL,NULL)");
for ($i = 0; $i <= HOGCARE_EXPORT_MAX_ROWS; $i++) { $bulk->execute([1000 + $i, '2026-DEMO2-' . $i]); }
$db->commit();
expectExportStatus(fn() => hogcare_export_cases_csv($db, $leitung, ['stationId' => 11]), 422, 'limit 422');
assertTrue((int)$db->query("SELECT COUNT(*) FROM audit_events")->fetchColumn() === 3, 'kein audit bei limit');

// Admin darf exportieren inkl. Finder.
$admin = hogcare_export_actor($db, 4, 1, true);
assertTrue($admin['canExport'] && $admin['canFinder'], 'admin rechte');

// Auslieferung läuft unter Sperren (offene Transaktion im Callback).
$delivered = null; $inTx = false;
hogcare_export_cases_csv($db, $leitung, ['stationId' => 10, 'includeFinder' => true], static function (string $csv) use ($db, &$delivered, &$inTx): void {
    $delivered = $csv; $inTx = $db->inTransaction();
});
assertTrue($inTx && is_string($delivered) && str_contains($delivered, 'Demo Finder'), 'auslieferung unter sperren');
assertTrue(!$db->inTransaction(), 'transaktion nach auslieferung geschlossen');

// Audit schlägt fehl -> kein Export (fail closed).
$db->exec("DROP TABLE audit_events");
try {
    hogcare_export_cases_csv($db, $leitung, ['stationId' => 10]);
    assertTrue(false, 'audit-fehler muss export verhindern');
} catch (PDOException) {
    assertTrue(true, 'audit fail closed');
}

echo "export tests ok\n";
