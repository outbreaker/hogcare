<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/tasks-lib.php';

function tasksAssert(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException('Tageslisten-Test fehlgeschlagen: ' . $message);
}

$spring = hogcare_tasks_today_window(new DateTimeImmutable('2026-03-29T12:00:00+02:00'));
tasksAssert($spring['from'] === '2026-03-28T23:00:00Z', 'Frühling beginnt um Mitternacht Berlin');
tasksAssert($spring['until'] === '2026-03-29T22:00:00Z', 'Frühlingstag hat 23 Stunden');

$autumn = hogcare_tasks_today_window(new DateTimeImmutable('2026-10-25T12:00:00+01:00'));
tasksAssert($autumn['from'] === '2026-10-24T22:00:00Z', 'Herbst beginnt um Mitternacht Berlin');
tasksAssert($autumn['until'] === '2026-10-25T23:00:00Z', 'Herbsttag hat 25 Stunden');
tasksAssert(hogcare_tasks_case_is_active(['case'=>['status'=>'aktiv']]), 'aktive Fälle bleiben sichtbar');
tasksAssert(!hogcare_tasks_case_is_active(['case'=>['status'=>'abgeschlossen']]), 'abgeschlossene Fälle werden ausgeblendet');
tasksAssert(!hogcare_tasks_case_is_active(null), 'nicht mehr zugängliche Fälle werden ausgeblendet');
$openTask = ['event'=>null, 'caseId'=>42];
$completedTask = ['event'=>['status'=>'gegeben'], 'caseId'=>42];
tasksAssert(hogcare_tasks_route_due($openTask, true, ['stationsleitung']) === [
    'event'=>null, 'caseId'=>42, 'handoverToStationLead'=>true,
], 'offboarded open task is routed to station leadership');
tasksAssert(hogcare_tasks_route_due($openTask, true, ['stationspersonal']) === null,
    'offboarded open task is not assigned to unrelated station roles');
tasksAssert(hogcare_tasks_route_due($completedTask, true, ['stationspersonal']) === [
    'event'=>['status'=>'gegeben'], 'caseId'=>42, 'handoverToStationLead'=>false,
],
    'completed history is not transferred as an open task');
$staleTask = $openTask + ['handoverToStationLead'=>true];
tasksAssert(hogcare_tasks_route_due($staleTask, false, ['stationspersonal']) === [
    'event'=>null, 'caseId'=>42, 'handoverToStationLead'=>false,
], 'stale handover assignment is cleared after reassignment');

$case = [
    'id' => 42,
    'caseNumber' => '2026-DEMO-1',
    'stationName' => 'Demo-Station',
    'finderName' => 'Darf nicht ausgegeben werden',
];
$state = [
    'orders' => [[
        'id' => 5,
        'history' => [[
            'id' => 7,
            'data' => ['name'=>'Testpräparat','dosage'=>'1,2','unit'=>'ml','application'=>'oral'],
        ]],
    ]],
    'events' => [[
        'id' => 9,
        'current' => ['data'=>['status'=>'gegeben','administeredAt'=>'2026-03-29T01:00:00Z']],
    ]],
];
$dto = hogcare_tasks_due_dto($case, [
    'orderId' => 5, 'versionId' => 7, 'dueAt' => '2026-03-29T01:00:00Z', 'eventId' => 9,
], $state);
tasksAssert($dto !== null, 'gültige Fälligkeit wird ausgegeben');
tasksAssert($dto['event']['status'] === 'gegeben', 'bestehendes append-only Ereignis bleibt sichtbar');
tasksAssert(!isset($dto['finderName']) && !str_contains(json_encode($dto), 'Darf nicht ausgegeben werden'), 'DTO enthält keine Finder-Daten');
tasksAssert(array_keys($dto) === ['type','caseId','caseNumber','stationName','animalName','placeName','phaseLabel','orderId','versionId','dueAt','medication','event','canComplete','handoverToStationLead'], 'DTO enthält nur freigegebene Felder');
tasksAssert($dto['canComplete'] === false, 'Medikation ohne Berechtigungsprüfung nicht abhakbar');
tasksAssert(!hogcare_tasks_can_complete_care(['tierarzt'])
    && !hogcare_tasks_can_complete_care(['tierarzt', 'labor'])
    && hogcare_tasks_can_complete_care(['tierarzt', 'stationspersonal'])
    && hogcare_tasks_can_complete_care(['innenpaeppler']),
    'Care-Aufgaben nur mit Verlauf-Schreibrecht, reiner Tierarzt ausgeschlossen');
$assignedCase = ['assigneeId'=>7, 'assignmentId'=>11];
tasksAssert(hogcare_tasks_can_document_medication(['stationspersonal'], $assignedCase, 1, []),
    'Station darf Medikation dokumentieren');
tasksAssert(!hogcare_tasks_can_document_medication(['tierarzt'], $assignedCase, 1, []),
    'Tierarzt allein darf Gabe nicht dokumentieren');
tasksAssert(!hogcare_tasks_can_document_medication(['innenpaeppler'], $assignedCase, 7, []),
    'Päppler ohne Freigabe darf Gabe nicht dokumentieren');
tasksAssert(hogcare_tasks_can_document_medication(['innenpaeppler'], $assignedCase, 7,
    [['personId'=>7, 'active'=>true, 'assignmentId'=>11]]),
    'Freigegebene zugewiesene Pflegeperson darf Gabe dokumentieren');
tasksAssert(!hogcare_tasks_can_document_medication(['innenpaeppler'], $assignedCase, 7,
    [['personId'=>7, 'active'=>true, 'assignmentId'=>12]]),
    'Freigabe einer alten Zuweisung gilt nicht');
tasksAssert($dto['type'] === 'medication' && $dto['phaseLabel'] === 'Station', 'Aufgabenart und deutsche Phase im DTO');
tasksAssert(hogcare_tasks_phase_label('innen') === 'Innenpflege'
    && hogcare_tasks_phase_label('aussen') === 'Außenpflege'
    && hogcare_tasks_phase_label(null) === 'Station', 'Phasen deutsch, keine Roh-Codes');
tasksAssert(hogcare_tasks_due_dto($case, [
    'orderId'=>5, 'versionId'=>404, 'dueAt'=>'2026-03-29T01:00:00Z', 'eventId'=>null,
], $state) === null, 'unbekannte Version wird verworfen');

echo "tasks tests ok\n";

// Gebündeltes Laden: viele Fälle, aber konstante Abfragezahl (kein N+1).
require_once __DIR__ . '/../public/api/case-assignments-lib.php';
require_once __DIR__ . '/../public/api/medication-lib.php';
final class TasksCountingPdo extends PDO {
    public int $prepares = 0;
    public function prepare(string $query, ?array $options = null): PDOStatement|false {
        $this->prepares++;
        return parent::prepare($query, $options ?? []);
    }
}
$db = new TasksCountingPdo('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE stations (id INTEGER, tenant_id INTEGER, name TEXT)');
$db->exec('CREATE TABLE cases (id INTEGER, tenant_id INTEGER, station_id INTEGER, case_number TEXT, status TEXT, animal_name TEXT)');
$db->exec('CREATE TABLE case_assignments (id INTEGER, tenant_id INTEGER, case_id INTEGER, membership_id INTEGER, phase TEXT, ended_at TEXT, place_id INTEGER)');
$db->exec('CREATE TABLE places (id INTEGER, tenant_id INTEGER, name TEXT)');
$db->exec("INSERT INTO places VALUES (1, 1, 'Demo-Box 3')");
$db->exec('CREATE TABLE case_feeding_plans (id INTEGER, tenant_id INTEGER, case_id INTEGER, entry_kind TEXT, corrects_entry_id INTEGER, food_text TEXT, amount_value REAL, amount_unit TEXT, schedule_text TEXT)');
$db->exec('CREATE TABLE case_history_entries (id INTEGER, tenant_id INTEGER, case_id INTEGER, entry_type TEXT, entry_kind TEXT, corrects_entry_id INTEGER, occurred_at TEXT, weight_grams INTEGER)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER, tenant_id INTEGER, is_active INTEGER, offboarded_at TEXT)');
$db->exec('CREATE TABLE case_medication_records (id INTEGER, tenant_id INTEGER, case_id INTEGER, action TEXT, order_id INTEGER, target_id INTEGER, payload TEXT, recorded_at TEXT)');
$db->exec("INSERT INTO stations VALUES (1, 1, 'Demo-Station')");
$payload = json_encode(['name'=>'Testpräparat','dosage'=>'1','unit'=>'ml','application'=>'oral',
    'startsAt'=>'2026-12-26T08:00:00Z','endsAt'=>'2026-12-27T08:00:00Z','intervalMinutes'=>1440]);
for ($i = 1; $i <= 30; $i++) {
    $db->exec("INSERT INTO cases VALUES ($i, 1, 1, 'DEMO-$i', 'aktiv', NULL)");
    $stmt = $db->prepare("INSERT INTO case_medication_records VALUES (?, 1, ?, 'order', NULL, NULL, ?, '2026-12-26 07:00:00')");
    $stmt->execute([$i, $i, $payload]);
}
$db->exec("INSERT INTO cases VALUES (99, 2, 1, 'FREMD-1', 'aktiv', NULL)");
$stmt = $db->prepare("INSERT INTO case_medication_records VALUES (99, 2, 99, 'order', NULL, NULL, ?, '2026-12-26 07:00:00')");
$stmt->execute([$payload]);
// Fütterungsplan + erledigte Fütterung/Wiegung heute für Fall 1,
// Innen-Zuweisung Fall 2, Außen-Zuweisung Fall 3 (eigene Person 7).
$db->exec("INSERT INTO case_feeding_plans VALUES (1, 1, 1, 'normal', NULL, 'Testfutter', 20, 'g', '2x täglich')");
$db->exec("INSERT INTO case_history_entries VALUES (1, 1, 1, 'feeding', 'normal', NULL, '2026-12-26 07:00:00', NULL)");
$db->exec("INSERT INTO case_history_entries VALUES (2, 1, 1, 'weight', 'normal', NULL, '2026-12-26 07:05:00', 650)");
$db->exec("INSERT INTO tenant_memberships VALUES (7, 1, 1, NULL)");
// Fall 3 ist einer inaktiven/offboardeten Person zugewiesen:
// offene Aufgaben gehen an die Stationsleitung (Übergabe).
$db->exec("INSERT INTO tenant_memberships VALUES (8, 1, 0, '2026-12-20 10:00:00')");
$db->exec("INSERT INTO case_feeding_plans VALUES (3, 1, 3, 'normal', NULL, 'Testfutter', 20, 'g', '2x täglich')");
$db->exec("INSERT INTO case_assignments VALUES (2, 1, 2, 7, 'innen', NULL, 1)");
$db->exec("INSERT INTO case_assignments VALUES (3, 1, 3, 8, 'aussen', NULL, NULL)");
$db->exec('CREATE TABLE case_samples (id INTEGER, tenant_id INTEGER, case_id INTEGER, sample_type TEXT, status TEXT, created_at TEXT, submitted_by_membership_id INTEGER)');
$db->exec("INSERT INTO case_samples VALUES (1, 1, 1, 'kot', 'erstellt', '2026-12-25 08:00:00', 1)");
$db->exec("INSERT INTO case_samples VALUES (2, 1, 1, 'blut', 'befundet', '2026-12-25 08:00:00', 1)");
$db->exec("INSERT INTO case_samples VALUES (3, 2, 99, 'kot', 'erstellt', '2026-12-25 08:00:00', 1)");
// Fall 2 (Person 7 zugewiesen): fremde Probe von Person 1 und eigene
// Probe von Person 7 - fuer den Rollenwechsel-Test unten.
$db->exec("INSERT INTO case_samples VALUES (4, 1, 2, 'kot', 'erstellt', '2026-12-25 08:30:00', 1)");
$db->exec("INSERT INTO case_samples VALUES (5, 1, 2, 'urin', 'erstellt', '2026-12-25 08:45:00', 7)");
// Fall 3 (offboardete Person 8): offene Probe + Warnung duerfen
// fuer Admin/Stationspersonal nicht verschwinden. Probe 7 von
// heute prueft die Ueberfaellig-Grenze beim Blick auf morgen.
$db->exec("INSERT INTO case_samples VALUES (6, 1, 3, 'kot', 'erstellt', '2026-12-25 08:50:00', 8)");
$db->exec("INSERT INTO case_samples VALUES (7, 1, 1, 'urin', 'erstellt', '2026-12-26 08:55:00', 1)");
$db->exec('CREATE TABLE case_alerts (id INTEGER, tenant_id INTEGER, case_id INTEGER, category TEXT, status TEXT, decision_requested INTEGER, created_at TEXT, note TEXT, reporter_membership_id INTEGER)');
$db->exec("INSERT INTO case_alerts VALUES (1, 1, 2, 'verschlechterung', 'offen', 1, '2026-12-25 09:00:00', 'Geheim', 1)");
$db->exec("INSERT INTO case_alerts VALUES (2, 1, 2, 'sonstige', 'dokumentiert', 0, '2026-12-26 09:00:00', 'Geheim', 1)");
// Eigene offene Meldung von Person 7 an Fall 2 (Rollenwechsel-Test).
$db->exec("INSERT INTO case_alerts VALUES (3, 1, 2, 'sonstige', 'offen', 1, '2026-12-25 09:30:00', 'Geheim', 7)");
$db->exec("INSERT INTO case_alerts VALUES (4, 1, 3, 'verschlechterung', 'offen', 1, '2026-12-25 09:40:00', 'Geheim', 8)");
$db->exec('CREATE TABLE shift_slots (id INTEGER, tenant_id INTEGER, station_id INTEGER, shift_date TEXT, label TEXT, starts_at TEXT, ends_at TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE shift_participations (id INTEGER, tenant_id INTEGER, slot_id INTEGER, membership_id INTEGER, ended_at TEXT)');
$db->exec("INSERT INTO shift_slots VALUES (1, 1, 1, '2026-12-26', 'Frühschicht', '06:00:00', '08:00:00', 1)");
$db->exec("INSERT INTO shift_slots VALUES (2, 1, 1, '2026-12-26', 'Spätschicht', '16:00:00', '18:00:00', 1)");
$db->exec("INSERT INTO shift_participations VALUES (1, 1, 1, 1, NULL)");
// Uebernacht-Schicht von gestern, heute 06:00 beendet (ueberfaellig)
// und Uebernacht-Schicht heute Nacht, endet morgen (nicht ueberfaellig).
$db->exec("INSERT INTO shift_slots VALUES (3, 1, 1, '2026-12-25', 'Nachtschicht', '22:00:00', '06:00:00', 1)");
$db->exec("INSERT INTO shift_slots VALUES (4, 1, 1, '2026-12-26', 'Nachtschicht', '22:00:00', '06:00:00', 1)");
$db->exec("INSERT INTO case_history_entries VALUES (3, 1, 1, 'cleaning', 'normal', NULL, '2026-12-26 07:10:00', NULL)");
$db->prepares = 0;
$window = ['date'=>'2026-12-26','from'=>'2026-12-25T23:00:00Z','until'=>'2026-12-26T23:00:00Z'];
$loaded = hogcare_tasks_load($db, 1, ['id'=>1,'roles'=>['stationsleitung']], $window,
    null, 'alle', new DateTimeImmutable('2026-12-26T09:00:00Z'));
$byType = array_count_values(array_column($loaded, 'type'));
tasksAssert(($byType['medication'] ?? 0) === 30, 'alle sichtbaren Fälligkeiten, keine fremden');
tasksAssert(($byType['weighing'] ?? 0) === 30, 'Wiege-Aufgabe je sichtbarem aktivem Fall');
tasksAssert(($byType['feeding'] ?? 0) === 2, 'Fütterung nur mit wirksamem Plan');
tasksAssert($db->prepares <= 14, 'konstante Abfragezahl statt N+1, war ' . $db->prepares);
$case1 = array_values(array_filter($loaded, static fn($t) => $t['caseId'] === 1));
tasksAssert(array_filter($case1, static fn($t) => $t['type'] !== 'medication' && $t['event'] !== null) !== []
    && count(array_filter($case1, static fn($t) => in_array($t['type'], ['feeding','weighing','cleaning'], true) && $t['event'] === null)) === 0,
    'Fütterung und Wiegen heute erledigt über Verlauf');
tasksAssert(($byType['cleaning'] ?? 0) === 30, 'Säubern je sichtbarem aktivem Fall');
tasksAssert(($byType['sample'] ?? 0) === 5, 'nur offene Proben, keine befundete/fremde');
tasksAssert(($byType['warning'] ?? 0) === 3, 'nur offene entscheidungsbedürftige Meldungen als Warnung');
tasksAssert(($byType['appointment'] ?? 0) === 4, 'heutige Termine inkl. Uebernacht für Stationsleitung');
tasksAssert(!str_contains(json_encode($loaded), 'Geheim'), 'Warnung ohne Freitext/PII');
$sample = array_values(array_filter($loaded, static fn($t) => $t['type'] === 'sample'))[0];
tasksAssert($sample['overdue'] === true && $sample['sample']['label'] === 'Kot-Probe', 'Probe seit gestern überfällig, deutsch');
// Box-Bezeichnung aus der aktiven Zuweisung (#163): Fall 2 hat
// Demo-Box 3, Faelle ohne Platz liefern null statt Roh-ID.
$boxTasks = array_filter($loaded, static fn($t) => ($t['placeName'] ?? null) === 'Demo-Box 3');
tasksAssert($boxTasks !== [] && array_filter($boxTasks, static fn($t) => $t['caseId'] !== 2) === [],
    'placeName nur am Fall mit dieser Box');
tasksAssert(array_filter($loaded, static fn($t) => $t['caseId'] === 1
    && ($t['placeName'] ?? null) !== null) === [], 'Ohne Platz placeName null');
$appointments = [];
foreach ($loaded as $t) if ($t['type'] === 'appointment') $appointments[$t['slotId']] = $t;
tasksAssert(($appointments[3]['overdue'] ?? null) === true,
    'Uebernacht-Schicht von gestern ist nach Schichtende heute ueberfaellig');
tasksAssert(($appointments[4]['overdue'] ?? null) === false,
    'Uebernacht-Schicht heute Nacht ist vor Schichtende nicht ueberfaellig');
tasksAssert(!str_contains(json_encode($loaded), '_submittedByMembershipId')
    && !str_contains(json_encode($loaded), '_reporterMembershipId'),
    'Interne Sichtbarkeits-IDs werden nicht ausgegeben');
// Rollenwechsel waehrend des Requests: Aufgaben entstehen als
// Stationsleitung (Person 1), Refresh liefert Innenpaeppler 7.
// Fremde Probe/Meldung an Fall 2 darf nicht sichtbar bleiben, obwohl
// Fall 2 fuer Person 7 weiter sichtbar ist; eigene bleiben.
$demoted = hogcare_tasks_load($db, 1, ['id'=>1,'roles'=>['stationsleitung']], $window,
    static fn() => ['id'=>7,'roles'=>['innenpaeppler']],
    'alle', new DateTimeImmutable('2026-12-26T09:00:00Z'));
$demotedSamples = array_column(array_filter($demoted, static fn($t) => $t['type'] === 'sample'), 'sampleId');
$demotedWarnings = array_column(array_filter($demoted, static fn($t) => $t['type'] === 'warning'), 'alertId');
tasksAssert($demotedSamples === [5],
    'Nach Rollenwechsel nur eigene Probe sichtbar, fremde Probe gefiltert');
tasksAssert($demotedWarnings === [3],
    'Nach Rollenwechsel nur eigene Warnung sichtbar, fremde Warnung gefiltert');
// Person 1 nimmt an Slot 1 teil, Person 7 (keine Staff-Rolle) an
// keinem Termin: A's eigener Termin darf nach dem Mitgliedswechsel
// nicht als B's Termin ausgegeben werden.
$demotedAppointments = array_column(
    array_filter($demoted, static fn($t) => $t['type'] === 'appointment'), 'slotId');
tasksAssert($demotedAppointments === [],
    'Nach Mitgliedswechsel kein fremder eigener Termin sichtbar (fail closed)');
// Umgekehrt bleibt Staff-Sicht nach Refresh auf Stationspersonal.
$staffRefresh = hogcare_tasks_load($db, 1, ['id'=>7,'roles'=>['innenpaeppler']], $window,
    static fn() => ['id'=>1,'roles'=>['stationspersonal']],
    'alle', new DateTimeImmutable('2026-12-26T09:00:00Z'));
tasksAssert(array_column(array_filter($staffRefresh, static fn($t) => $t['type'] === 'sample'), 'sampleId') === [5]
    && array_column(array_filter($staffRefresh, static fn($t) => $t['type'] === 'warning'), 'alertId') === [3],
    'Refresh weitet die erzeugte Sicht nicht aus (fail-closed, kein Leak)');
$cleaning1 = array_values(array_filter($loaded, static fn($t) => $t['type'] === 'cleaning' && $t['caseId'] === 1))[0];
tasksAssert($cleaning1['event'] !== null, 'Säubern heute erledigt über Verlauf');
tasksAssert(($loaded[0]['overdue'] ?? false) === true, 'Überfällige zuerst markiert');
$handover = array_values(array_filter($loaded, static fn($t) => $t['caseId'] === 3));
tasksAssert(array_column($handover, 'type') !== []
    && array_diff(['medication', 'feeding', 'weighing', 'cleaning'], array_column($handover, 'type')) === []
    && array_filter($handover, static fn($t) => $t['event'] === null
        && $t['handoverToStationLead'] !== true) === [],
    'Offene Fütterung/Wiegen/Medikation bei Übergabe an Stationsleitung markiert');
$staff = hogcare_tasks_load($db, 1, ['id'=>1,'roles'=>['stationspersonal']], $window,
    null, 'alle', new DateTimeImmutable('2026-12-26T09:00:00Z'));
$staffCase3 = array_values(array_filter($staff, static fn($t) => $t['caseId'] === 3));
tasksAssert(array_filter($staffCase3, static fn($t) => in_array($t['type'],
        ['medication', 'feeding', 'weighing', 'cleaning'], true)) === [],
    'Stationspersonal sieht keine offenen Übergabe-Aufgaben (Fütterung/Wiegen/Medikation)');
tasksAssert(array_column($staffCase3, 'type') !== []
    && array_diff(['sample', 'warning'], array_column($staffCase3, 'type')) === []
    && array_filter($staffCase3, static fn($t) => $t['handoverToStationLead'] !== true) === [],
    'Probe/Warnung des offboardeten Falls bleiben für Stationspersonal sichtbar');
$admin = hogcare_tasks_load($db, 1, ['id'=>1,'roles'=>['admin']], $window,
    null, 'alle', new DateTimeImmutable('2026-12-26T09:00:00Z'));
tasksAssert(array_diff(['sample', 'warning'], array_column(array_filter($admin,
        static fn($t) => $t['caseId'] === 3), 'type')) === [],
    'Probe/Warnung des offboardeten Falls bleiben für Admin sichtbar');
$innen = hogcare_tasks_load($db, 1, ['id'=>1,'roles'=>['stationsleitung']], $window, null, 'innen');
tasksAssert($innen !== [] && array_unique(array_column($innen, 'caseId')) === [2],
    'Filter Innenpflege serverseitig');
$eigene = hogcare_tasks_load($db, 1, ['id'=>7,'roles'=>['stationsleitung']], $window, null, 'eigene');
tasksAssert($eigene !== [] && array_unique(array_column($eigene, 'caseId')) === [2],
    'Filter eigene Fälle serverseitig');
// Mitgliedswechsel A (Person 1, Staff, Teilnehmer Slot 1) zu B
// (Person 7, Innenpaeppler, Teilnehmer Slot 2) waehrend des
// Requests: Nur B's Termin bleibt, mit neu berechnetem "mine".
$db->exec("INSERT INTO shift_participations VALUES (2, 1, 2, 7, NULL)");
$switched = hogcare_tasks_load($db, 1, ['id'=>1,'roles'=>['stationsleitung']], $window,
    static fn() => ['id'=>7,'roles'=>['innenpaeppler']],
    'alle', new DateTimeImmutable('2026-12-26T09:00:00Z'));
$switchedAppointments = array_values(
    array_filter($switched, static fn($t) => $t['type'] === 'appointment'));
tasksAssert(array_column($switchedAppointments, 'slotId') === [2]
    && $switchedAppointments[0]['appointment']['mine'] === true,
    'Nach Mitgliedswechsel nur eigener Termin von B mit mine=true');
// Umgekehrt: B's Termin bleibt fuer Staff sichtbar, aber "mine"
// wird fuer die aufgefrischte Membership neu berechnet (false).
$staffMine = hogcare_tasks_load($db, 1, ['id'=>7,'roles'=>['innenpaeppler']], $window,
    static fn() => ['id'=>1,'roles'=>['stationspersonal']],
    'alle', new DateTimeImmutable('2026-12-26T09:00:00Z'));
$staffAppointments = array_values(
    array_filter($staffMine, static fn($t) => $t['type'] === 'appointment'));
tasksAssert(array_column($staffAppointments, 'slotId') === [2]
    && $staffAppointments[0]['appointment']['mine'] === false,
    'Staff sieht Termin nach Refresh, mine aber neu berechnet');
$vet = hogcare_tasks_load($db, 1, ['id'=>9,'roles'=>['tierarzt']], $window,
    null, 'alle', new DateTimeImmutable('2026-12-26T09:00:00Z'));
tasksAssert(array_filter($vet, static fn($t) => in_array($t['type'], ['feeding','weighing','cleaning'], true)) === [],
    'Reiner Tierarzt sieht keine Fütterungs-/Wiege-/Säubern-Aufgaben');
tasksAssert($vet !== [] && array_filter($vet, static fn($t) => $t['canComplete']) === [],
    'Reiner Tierarzt sieht Medikation nur lesend ohne Abhak-Aktion');
tasksAssert(array_filter($loaded, static fn($t) => $t['type'] === 'medication' && !$t['canComplete']) === [],
    'Stationsleitung darf fällige Medikation abhaken');
try {
    hogcare_tasks_load($db, 1, ['id'=>9,'roles'=>['labor']], $window);
    tasksAssert(false, 'Labor bekommt keine Tagesliste');
} catch (HogcareCaseAssignmentException $e) {
    tasksAssert($e->status === 403, 'Labor 403 ohne Aufgaben/Finder-Daten');
}
echo "tasks batched load tests ok\n";

// Wochenleiste: gewaehlter Tag statt nur heute, Aufgaben-Tab je Akte.
$nextDay = hogcare_tasks_day_window('2026-12-27');
tasksAssert($nextDay['date'] === '2026-12-27' && $nextDay['from'] === '2026-12-26T23:00:00Z',
    'Tagesfenster fuer gewaehltes Datum in Berlin');
$tomorrow = hogcare_tasks_load($db, 1, ['id'=>1,'roles'=>['stationsleitung']], $nextDay,
    null, 'alle', new DateTimeImmutable('2026-12-26T09:00:00Z'));
tasksAssert(array_column(array_filter($tomorrow,
        static fn($t) => $t['type'] === 'appointment'), 'slotId') === [4],
    'Folgetag zeigt nur die dort endende Uebernacht-Schicht, keine Tagestermine von heute');
tasksAssert(array_filter($tomorrow, static fn($t) => $t['type'] === 'medication'
    && ($t['overdue'] ?? false)) === [], 'Kuenftige Medikation nicht ueberfaellig');
$tomorrowSamples = [];
foreach ($tomorrow as $t) if ($t['type'] === 'sample') $tomorrowSamples[$t['sampleId']] = $t;
tasksAssert(($tomorrowSamples[7]['overdue'] ?? null) === false
    && ($tomorrowSamples[1]['overdue'] ?? null) === true,
    'Blick auf morgen macht heutige Probe nicht ueberfaellig, alte bleibt es');
tasksAssert(array_filter($loaded, static fn($t) => in_array($t['type'],
        ['feeding', 'weighing', 'cleaning'], true) && ($t['overdue'] ?? false)) === [],
    'Tagesaufgaben heute noch nicht ueberfaellig');
$pastDay = hogcare_tasks_load($db, 1, ['id'=>1,'roles'=>['stationsleitung']],
    hogcare_tasks_day_window('2026-12-24'), null, 'alle',
    new DateTimeImmutable('2026-12-26T09:00:00Z'));
tasksAssert(array_filter($pastDay, static fn($t) => in_array($t['type'], ['sample','warning'], true)) === [],
    'Probe/Warnung vor ihrer Erstellung nicht auf vergangenem Tag');
tasksAssert(array_filter($pastDay, static fn($t) => in_array($t['type'],
        ['feeding', 'weighing', 'cleaning'], true) && $t['event'] === null
        && !($t['overdue'] ?? false)) === [],
    'Offene Tagesaufgaben eines vergangenen Tags sind ueberfaellig');
$caseTasks = hogcare_tasks_load($db, 1, ['id'=>1,'roles'=>['stationsleitung']], $window,
    null, 'alle', new DateTimeImmutable('2026-12-26T09:00:00Z'), 1);
tasksAssert($caseTasks !== [] && array_unique(array_column($caseTasks, 'caseId')) === [1],
    'Aufgaben-Tab nur Aufgaben genau dieser Akte');
tasksAssert(array_filter($caseTasks, static fn($t) => $t['type'] === 'appointment') === [],
    'Aufgaben-Tab ohne Stationstermine');
try {
    hogcare_tasks_load($db, 1, ['id'=>1,'roles'=>['stationsleitung']], $window, null, 'alle', null, 99);
    tasksAssert(false, 'Fremde Akte im Aufgaben-Tab abgelehnt');
} catch (HogcareCaseAssignmentException $e) {
    tasksAssert($e->status === 404, 'Fremde Akte einheitlich 404');
}
try {
    hogcare_tasks_load($db, 1, ['id'=>9,'roles'=>['labor']], $window, null, 'alle', null, 1);
    tasksAssert(false, 'Labor bekommt keinen Aufgaben-Tab');
} catch (HogcareCaseAssignmentException $e) {
    tasksAssert($e->status === 403, 'Labor Aufgaben-Tab 403 ohne Finder-Daten');
}
$endpoint = file_get_contents(__DIR__ . '/../public/api/tasks.php');
tasksAssert(str_contains($endpoint, "'date_invalid'") && str_contains($endpoint, 'checkdate'),
    'Datum-Parameter wird serverseitig validiert');
echo "tasks day/case tests ok\n";
