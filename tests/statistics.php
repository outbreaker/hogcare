<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/statistics-lib.php';
function assertTrue(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { echo "statistics tests ok (sqlite skipped)\n"; exit(0); }
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, is_active INTEGER)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT)');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)');
$db->exec('CREATE TABLE stations (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, code TEXT)');
$db->exec('CREATE TABLE cases (id INTEGER PRIMARY KEY, tenant_id INTEGER, station_id INTEGER, intake_at TEXT, status TEXT, closure_type TEXT, closed_at TEXT)');
$db->exec('CREATE TABLE case_clinical_entries (id INTEGER PRIMARY KEY, tenant_id INTEGER, case_id INTEGER, entry_type TEXT, entry_kind TEXT, occurred_at TEXT, list_label_snapshot TEXT, free_text TEXT, corrects_entry_id INTEGER)');
$db->exec('CREATE TABLE case_medication_records (id INTEGER PRIMARY KEY, tenant_id INTEGER, case_id INTEGER, action TEXT, order_id INTEGER, target_id INTEGER, payload TEXT, recorded_at TEXT)');
// Bewusst keine case_finder_details-Tabelle: Statistik darf Finder-PII
// strukturell nicht lesen (Labor-/PII-Grenze, Issue #39).

$db->exec("INSERT INTO users VALUES (1,1),(2,1),(3,1),(4,1)");
$db->exec("INSERT INTO tenant_memberships VALUES (1,1,1,1,NULL,NULL),(2,1,2,1,NULL,NULL),(3,1,3,1,NULL,NULL),(4,1,4,1,NULL,NULL)");
$db->exec("INSERT INTO membership_roles VALUES (1,'stationsleitung'),(2,'labor'),(3,'innenpaeppler'),(4,'stationspersonal')");
$db->exec("INSERT INTO stations VALUES (1,1,'Demo-Station','DEMO'),(2,1,'Demo-Nebenstation','DEMO2'),(3,2,'Fremde Station','FREMD')");
// Zeitraum Januar 2026 (Europe/Berlin, beide Grenzen inklusiv).
$db->exec("INSERT INTO cases VALUES
  (1,1,1,'2026-01-01 00:00:00','abgeschlossen','auswilderung','2026-01-11 00:00:00'),
  (2,1,1,'2026-01-31 23:59:00','abgeschlossen','tod','2026-02-10 00:00:00'),
  (3,1,2,'2025-12-31 23:59:00','abgeschlossen','euthanasie','2026-01-05 00:00:00'),
  (4,1,1,'2026-02-01 00:00:00','aktiv',NULL,NULL),
  (5,2,3,'2026-01-10 10:00:00','abgeschlossen','auswilderung','2026-01-12 10:00:00')");
// Diagnosen: Korrektur ersetzt Original, Freitext wird nie ausgegeben.
$db->exec("INSERT INTO case_clinical_entries VALUES
  (1,1,1,'diagnosis','normal','2026-01-02 10:00:00','Parasiten',NULL,NULL),
  (2,1,1,'diagnosis','correction','2026-01-03 10:00:00','Lungenwürmer',NULL,1),
  (3,1,2,'diagnosis','normal','2026-01-20 10:00:00',NULL,'geheimer Freitext',NULL),
  (4,1,3,'diagnosis','normal','2026-01-04 10:00:00','Parasiten',NULL,NULL),
  (5,1,4,'diagnosis','normal','2026-02-02 10:00:00','Parasiten',NULL,NULL),
  (6,2,5,'diagnosis','normal','2026-01-10 10:00:00','Parasiten',NULL,NULL),
  (7,1,3,'diagnosis','normal','2026-01-15 10:00:00','Parasiten',NULL,NULL)");
// Medikamente: Gabe am 31.1. 23:30 UTC ist in Berlin schon Februar.
$order = json_encode(['name' => 'Demo-Medikament']);
$event = static fn(string $at, string $status): string => json_encode(['administeredAt' => $at, 'status' => $status]);
$stmt = $db->prepare('INSERT INTO case_medication_records VALUES (?,?,?,?,?,?,?,?)');
$stmt->execute([100, 1, 1, 'order', null, null, $order, '2026-01-02T09:00:00Z']);
$stmt->execute([101, 1, 1, 'event', 100, 100, $event('2026-01-15T10:00:00+01:00', 'gegeben'), '2026-01-15T09:00:00Z']);
$stmt->execute([102, 1, 1, 'event', 100, 100, $event('2026-01-31T23:30:00Z', 'gegeben'), '2026-01-31T23:30:00Z']);
$stmt->execute([103, 1, 1, 'event', 100, 100, $event('2026-01-16T10:00:00+01:00', 'vergessen'), '2026-01-16T09:00:00Z']);
$stmt->execute([104, 1, 1, 'correct', 100, 103, json_encode(['kind' => 'void']), '2026-01-17T09:00:00Z']);
$stmt->execute([105, 1, 1, 'event', 100, 100, $event('2026-01-18T10:00:00+01:00', 'verspaetet'), '2026-01-18T09:00:00Z']);
// Unbekannt-Semantik: Status unbekannt im Zeitraum zaehlt in total,
// fehlender Zeitpunkt ist zeitraumunabhaengig und nicht in total.
$stmt->execute([106, 1, 1, 'event', 100, 100, $event('2026-01-19T10:00:00+01:00', 'unbekannt'), '2026-01-19T09:00:00Z']);
$stmt->execute([107, 1, 1, 'event', 100, 100, json_encode(['status' => 'gegeben']), '2026-01-19T09:00:00Z']);

$actor = hogcare_statistics_actor($db, 1, 1);
$period = hogcare_statistics_period('2026-01-01', '2026-01-31');
$stats = hogcare_statistics($db, $actor, $period);
assertTrue($stats['admissions']['total'] === 2, 'aufnahmen januar grenzen inklusiv');
assertTrue($stats['admissions']['byMonth'] === [['month' => '2026-01', 'count' => 2]], 'aufnahmen monat');
assertTrue($stats['closures']['total'] === 2, 'abschluesse januar');
assertTrue($stats['closures']['byType']['auswilderung'] === 1 && $stats['closures']['byType']['euthanasie'] === 1, 'abschlussarten');
assertTrue($stats['closures']['releaseRate'] === ['numerator' => 1, 'denominator' => 2, 'value' => 0.5], 'auswilderungsquote');
assertTrue($stats['lengthOfStayDays']['calculable'] === 2, 'verweildauer kohorte');
assertTrue($stats['lengthOfStayDays']['median'] === 7.0, 'verweildauer median');
assertTrue($stats['diagnoses']['casesWithDiagnosis'] === 3, 'diagnose faelle');
assertTrue($stats['diagnoses']['byDiagnosis'][0]['label'] === 'Lungenwürmer', 'korrektur ist wirksam');
assertTrue($stats['diagnoses']['freeTextOnlyEntries'] === 1, 'freitext nur gezaehlt');
// Haeufigkeit ueber Zeit: unterschiedliche Faelle je Monat/Diagnose,
// doppelter Eintrag desselben Falls im selben Monat zaehlt einmal.
assertTrue($stats['diagnoses']['byMonthCounting'] === 'distinct_cases_per_month_and_diagnosis', 'zaehlweise benannt');
assertTrue($stats['diagnoses']['byMonth'] === [['month' => '2026-01', 'byDiagnosis' => [
  ['label' => 'Lungenwürmer', 'caseCount' => 1],
  ['label' => 'Parasiten', 'caseCount' => 1],
]]], 'diagnosen je monat unterschiedliche faelle');
$twoMonths = hogcare_statistics($db, $actor, hogcare_statistics_period('2026-01-01', '2026-02-28'));
assertTrue(array_column($twoMonths['diagnoses']['byMonth'], 'month') === ['2026-01', '2026-02'], 'diagnosen zwei monate');
assertTrue($twoMonths['diagnoses']['byMonth'][1]['byDiagnosis'] === [['label' => 'Parasiten', 'caseCount' => 1]], 'diagnosen februar');
$stationDiag = hogcare_statistics($db, $actor, $period, 2);
assertTrue($stationDiag['diagnoses']['byMonth'] === [['month' => '2026-01', 'byDiagnosis' => [
  ['label' => 'Parasiten', 'caseCount' => 1],
]]], 'diagnosen stationsfilter');
assertTrue(!str_contains(json_encode($stats), 'geheimer Freitext'), 'kein freitext in statistik');
assertTrue($stats['medications']['administrations']['total'] === 3, 'gaben januar berlin');
assertTrue($stats['medications']['administrations']['unknownStatus'] === 1, 'unbekannter status in total');
assertTrue($stats['medications']['administrations']['unknownAdministeredAt'] === 1, 'ohne zeitpunkt getrennt');
assertTrue($stats['medications']['administrations']['unknownMedication'] === 0, 'name aufloesbar');
assertTrue($stats['medications']['administrations']['byStatus']['gegeben'] === 1, 'gegeben');
assertTrue($stats['medications']['administrations']['byStatus']['verspaetet'] === 1, 'verspaetet');
assertTrue($stats['medications']['administrations']['byStatus']['vergessen'] === 0, 'void zaehlt nicht');
assertTrue($stats['medications']['administrations']['byMedication'][0]['name'] === 'Demo-Medikament', 'medikament name');
assertTrue($stats['costs']['status'] === 'not_captured' && $stats['costs']['value'] === null, 'kosten null statt 0');

// Stationsfilter und fremde Station.
$stationStats = hogcare_statistics($db, $actor, $period, 2);
assertTrue($stationStats['admissions']['total'] === 0 && $stationStats['closures']['total'] === 1, 'stationsfilter');
try { hogcare_statistics($db, $actor, $period, 3); assertTrue(false, 'fremde station'); }
catch (HogcareStatisticsException $e) { assertTrue($e->status === 404, 'fremde station 404'); }

// Leer: echte 0 bei Zaehlungen, null bei nicht berechenbaren Werten.
$empty = hogcare_statistics($db, $actor, hogcare_statistics_period('2027-01-01', '2027-01-31'));
assertTrue($empty['admissions']['total'] === 0, 'leer aufnahmen 0');
assertTrue($empty['lengthOfStayDays']['median'] === null, 'leer median null');
assertTrue($empty['closures']['releaseRate']['value'] === null, 'leer quote null');
assertTrue($empty['costs']['value'] === null, 'leer kosten null');
assertTrue($empty['diagnoses']['byMonth'] === [], 'leer diagnosen je monat keine erfundene 0');

// recorded_at ist TIMESTAMP = naive UTC (MySQL-Session +00:00):
// 2026-07-01 22:30 UTC ist in Berlin schon 2026-07-02 00:30 CEST,
// die Anordnung zaehlt daher nicht zum 1., sondern zum 2. Juli.
$stmt->execute([108, 1, 1, 'order', null, null, $order, '2026-07-01 22:30:00']);
$july1 = hogcare_statistics($db, $actor, hogcare_statistics_period('2026-07-01', '2026-07-01'));
assertTrue($july1['medications']['ordersCreatedInPeriod'] === 0, 'anordnung 22:30 UTC nicht am 1. juli berlin');
$july2 = hogcare_statistics($db, $actor, hogcare_statistics_period('2026-07-02', '2026-07-02'));
assertTrue($july2['medications']['ordersCreatedInPeriod'] === 1, 'anordnung 22:30 UTC am 2. juli berlin');

// Rechte (#160): Default nur Admin/Stationsleitung; Labor, Päppler
// und Stationspersonal 403, Cross-Tenant 404, Zeitraum 422.
try { hogcare_statistics_actor($db, 2, 1); assertTrue(false, 'labor verboten'); }
catch (HogcareStatisticsException $e) { assertTrue($e->status === 403, 'labor 403'); }
try { hogcare_statistics_actor($db, 3, 1); assertTrue(false, 'paeppler verboten'); }
catch (HogcareStatisticsException $e) { assertTrue($e->status === 403, 'paeppler 403'); }
try { hogcare_statistics_actor($db, 4, 1); assertTrue(false, 'personal default verboten'); }
catch (HogcareStatisticsException $e) { assertTrue($e->status === 403, 'stationspersonal default 403'); }
try { hogcare_statistics_actor($db, 1, 2); assertTrue(false, 'cross tenant'); }
catch (HogcareStatisticsException $e) { assertTrue($e->status === 404, 'cross tenant 404'); }
try { hogcare_statistics_period('2026-02-01', '2026-01-01'); assertTrue(false, 'zeitraum verdreht'); }
catch (HogcareStatisticsException $e) { assertTrue($e->status === 422, 'zeitraum 422'); }
hogcare_statistics_period('2020-01-01', '2024-12-31');
try { hogcare_statistics_period('2020-01-01', '2025-01-04'); assertTrue(false, 'ueber 5 kalenderjahre'); }
catch (HogcareStatisticsException $e) { assertTrue($e->status === 422, '5 kalenderjahre 422'); }
try { hogcare_statistics_period('2026-02-30', '2026-03-01'); assertTrue(false, 'datum ungueltig'); }
catch (HogcareStatisticsException $e) { assertTrue($e->status === 422, 'datum 422'); }

echo "statistics tests ok\n";
