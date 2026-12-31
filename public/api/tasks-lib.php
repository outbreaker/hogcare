<?php
declare(strict_types=1);

function hogcare_tasks_today_window(?DateTimeImmutable $now = null): array {
    return hogcare_tasks_day_window(null, $now);
}

/** Tagesfenster fuer ein gewaehltes Datum (Wochenleiste #163). */
function hogcare_tasks_day_window(?string $date = null, ?DateTimeImmutable $now = null): array {
    $berlin = new DateTimeZone('Europe/Berlin');
    $utc = new DateTimeZone('UTC');
    $start = $date === null
        ? ($now ?? new DateTimeImmutable('now', $berlin))->setTimezone($berlin)->setTime(0, 0)
        : new DateTimeImmutable($date . ' 00:00:00', $berlin);
    $until = $start->modify('+1 day');
    return [
        'date' => $start->format('Y-m-d'),
        'from' => $start->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'),
        'until' => $until->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'),
    ];
}

function hogcare_tasks_case_is_active(?array $access): bool {
    return $access !== null && ($access['case']['status'] ?? null) === 'aktiv';
}

function hogcare_tasks_assignment_needs_handover(
    PDO $db, int $tenantId, int $caseId, ?int $assignmentId
): bool {
    if ($assignmentId === null) return false;
    $stmt = $db->prepare(
        'SELECT m.is_active, m.offboarded_at
         FROM case_assignments a
         JOIN tenant_memberships m ON m.tenant_id = a.tenant_id AND m.id = a.membership_id
         WHERE a.tenant_id = ? AND a.case_id = ? AND a.id = ? AND a.ended_at IS NULL'
    );
    $stmt->execute([$tenantId, $caseId, $assignmentId]);
    $membership = $stmt->fetch(PDO::FETCH_ASSOC);
    return $membership !== false
        && ((int)$membership['is_active'] !== 1 || $membership['offboarded_at'] !== null);
}

function hogcare_tasks_route_due(?array $task, bool $handoverToStationLead, array $roles): ?array {
    if ($task === null) return null;
    $task['handoverToStationLead'] = false;
    if (!$handoverToStationLead || $task['event'] !== null) return $task;
    if (!in_array('stationsleitung', $roles, true)) return null;
    $task['handoverToStationLead'] = true;
    return $task;
}

function hogcare_tasks_due_dto(array $case, array $due, array $state): ?array {
    $order = null;
    foreach ($state['orders'] as $candidate) {
        if ($candidate['id'] === $due['orderId']) {
            $order = $candidate;
            break;
        }
    }
    if ($order === null) { return null; }

    $version = null;
    foreach ($order['history'] as $candidate) {
        if ($candidate['id'] === $due['versionId']) {
            $version = $candidate;
            break;
        }
    }
    if ($version === null) { return null; }

    $event = null;
    foreach ($state['events'] as $candidate) {
        if ($candidate['id'] === $due['eventId']) {
            $event = $candidate;
            break;
        }
    }

    return [
        'type' => 'medication',
        'caseId' => (int)$case['id'],
        'caseNumber' => (string)$case['caseNumber'],
        'stationName' => (string)$case['stationName'],
        'animalName' => $case['animalName'] ?? null,
        'placeName' => $case['placeName'] ?? null,
        'phaseLabel' => (string)($case['phaseLabel'] ?? 'Station'),
        'orderId' => (int)$due['orderId'],
        'versionId' => (int)$due['versionId'],
        'dueAt' => (string)$due['dueAt'],
        'medication' => [
            'name' => (string)$version['data']['name'],
            'dosage' => (string)$version['data']['dosage'],
            'unit' => (string)$version['data']['unit'],
            'application' => (string)$version['data']['application'],
        ],
        'event' => $event === null ? null : [
            'status' => (string)$event['current']['data']['status'],
            'administeredAt' => (string)$event['current']['data']['administeredAt'],
        ],
        // Wird in hogcare_tasks_load() aus Rolle/Zuweisung/Freigabe
        // gesetzt; ohne diese Prüfung keine Abhak-Aktion anbieten.
        'canComplete' => false,
        'handoverToStationLead' => false,
    ];
}

const HOGCARE_TASKS_SCOPES = ['alle', 'station', 'innen', 'aussen', 'eigene'];

function hogcare_tasks_phase_label(?string $phase): string {
    return match ($phase) {
        'innen', 'innenpflege' => 'Innenpflege',
        'aussen', 'aussenpflege' => 'Außenpflege',
        'winterschlaf' => 'Winterschlaf',
        'tierarzt' => 'Tierarzt',
        default => 'Station',
    };
}

/** Sichtbare aktive Fälle inkl. Übergabe-Status in einer Abfrage. */
function hogcare_tasks_visible_cases(PDO $db, int $tenantId, array $membership, string $scope = 'alle'): array {
    $roles = $membership['roles'];
    $canViewAll = hogcare_cases_roles_can($roles, 'cases.view_all');
    $canViewAssigned = hogcare_cases_roles_can($roles, 'cases.view_assigned');
    $medicationRoles = ['admin','stationsleitung','stationspersonal','tierarzt','innenpaeppler','aussenpaeppler'];
    if (array_intersect($roles, $medicationRoles) === [] || (!$canViewAll && !$canViewAssigned)) {
        throw new HogcareCaseAssignmentException('Fälle sind für Ihre Rolle nicht verfügbar.', 403, 'cases_forbidden');
    }
    $where = ["c.tenant_id = ?", "c.status = 'aktiv'"];
    $params = [$tenantId];
    if (!$canViewAll) { $where[] = 'a.membership_id = ?'; $params[] = (int)$membership['id']; }
    // Filter serverseitig (#163): Phase aus dem Zieltyp der aktiven
    // Zuweisung (#204), ohne Zuweisung gilt der Fall als auf Station.
    // Vor Migration 041 bzw. bei Altbestand ohne gueltigen Zieltyp
    // zaehlt die gespeicherte Phase, Winterschlaf als Aussenpflege.
    // „eigene“ ist die aktuell verantwortliche Person, auch für
    // Station-Rollen.
    $hasTargets = hogcare_case_assignment_has_target_columns($db);
    $phaseExpr = $hasTargets
        ? "CASE WHEN a.target_type IN ('station','innen','aussen','tierarzt')"
          . " THEN a.target_type WHEN a.phase = 'winterschlaf' THEN 'aussen'"
          . ' ELSE a.phase END'
        : "CASE WHEN a.phase = 'winterschlaf' THEN 'aussen' ELSE a.phase END";
    if ($scope === 'eigene') { $where[] = 'a.membership_id = ?'; $params[] = (int)$membership['id']; }
    elseif ($scope === 'station') { $where[] = "(a.id IS NULL OR ($phaseExpr) = 'station')"; }
    elseif ($scope === 'innen') { $where[] = "($phaseExpr) IN ('innen', 'innenpflege')"; }
    elseif ($scope === 'aussen') { $where[] = "($phaseExpr) IN ('aussen', 'aussenpflege')"; }
    $targetSelect = $hasTargets ? 'a.target_type' : 'NULL';
    // Box-/Platzbezeichnung der aktiven Zuweisung fuer die
    // Eintraege unter der Fallkarte (#163); Altbestand ohne
    // places-Tabelle/place_id-Spalte liefert null statt Fehler.
    $hasPlaces = hogcare_tasks_has_places($db);
    $placeSelect = $hasPlaces ? 'p.name' : 'NULL';
    $placeJoin = $hasPlaces
        ? ' LEFT JOIN places p ON p.id = a.place_id AND p.tenant_id = c.tenant_id'
        : '';
    $stmt = $db->prepare(
        'SELECT c.id, c.case_number, c.animal_name, s.name AS station_name, a.id AS assignment_id,
                a.phase AS phase, ' . $targetSelect . ' AS target_type,
                a.membership_id AS assignee_id, ' . $placeSelect . ' AS place_name,
                m.is_active AS assignee_active, m.offboarded_at AS assignee_offboarded_at
         FROM cases c
         JOIN stations s ON s.id = c.station_id AND s.tenant_id = c.tenant_id
         LEFT JOIN case_assignments a ON a.case_id = c.id AND a.tenant_id = c.tenant_id AND a.ended_at IS NULL
         LEFT JOIN tenant_memberships m ON m.id = a.membership_id AND m.tenant_id = c.tenant_id' . $placeJoin . '
         WHERE ' . implode(' AND ', $where) . ' ORDER BY c.id'
    );
    $stmt->execute($params);
    $cases = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $phase = $row['assignment_id'] === null ? 'station'
            : hogcare_case_assignment_target_type(
                ($row['target_type'] ?? null) === null ? null : (string)$row['target_type'],
                (string)$row['phase']);
        $cases[(int)$row['id']] = [
            'id' => (int)$row['id'],
            'caseNumber' => (string)$row['case_number'],
            'animalName' => ($row['animal_name'] ?? null) !== null && trim((string)$row['animal_name']) !== '' ? (string)$row['animal_name'] : null,
            'stationName' => (string)$row['station_name'],
            'placeName' => ($row['place_name'] ?? null) !== null && trim((string)$row['place_name']) !== '' ? (string)$row['place_name'] : null,
            'phase' => $phase,
            'targetType' => $row['assignment_id'] === null ? null : $phase,
            'phaseLabel' => hogcare_tasks_phase_label($phase),
            'assigneeId' => $row['assignee_id'] !== null ? (int)$row['assignee_id'] : null,
            'assignmentId' => $row['assignment_id'] !== null ? (int)$row['assignment_id'] : null,
            // Station ohne Einzelperson (#204) ist kein Uebergabefall.
            'handoverToStationLead' => $row['assignment_id'] !== null && $row['assignee_id'] !== null
                && ((int)$row['assignee_active'] !== 1 || $row['assignee_offboarded_at'] !== null),
        ];
    }
    return $cases;
}

/** Verlauf-Schreibrecht für Fütterung/Wiegen wie hogcare_history_create(). */
function hogcare_tasks_can_complete_care(array $roles): bool {
    $historyRoles = array_values(array_intersect($roles, [
        'admin', 'stationsleitung', 'stationspersonal',
        'innenpaeppler', 'aussenpaeppler', 'tierarzt',
    ]));
    // Tierarzt allein (auch mit Labor) dokumentiert nur Beobachtungen;
    // mit Zusatzrolle Station/Päppler gilt die Rollen-Union.
    return $historyRoles !== ['tierarzt'];
}

/** Medikations-Gabe wie hogcare_medication_write(): Station oder freigegebene zugewiesene Pflegeperson. */
function hogcare_tasks_can_document_medication(
    array $roles, array $case, int $membershipId, array $grants
): bool {
    if (array_intersect($roles, ['admin', 'stationsleitung', 'stationspersonal']) !== []) {
        return true;
    }
    if (array_intersect($roles, ['innenpaeppler', 'aussenpaeppler']) === []
        || ($case['assigneeId'] ?? null) !== $membershipId
        || ($case['assignmentId'] ?? null) === null) {
        return false;
    }
    foreach ($grants as $grant) {
        if (($grant['personId'] ?? null) === $membershipId
            && !empty($grant['active'])
            && ($grant['assignmentId'] ?? null) === $case['assignmentId']) {
            return true;
        }
    }
    return false;
}

/**
 * Fütterungs- und Wiege-Aufgaben für heute (#163), gebündelt:
 * Fütterung nur mit wirksamem Plan, erledigt durch wirksamen
 * Fütterungs-Verlaufseintrag heute (Berliner Wandzeit); Wiegen für
 * jeden sichtbaren aktiven Fall, erledigt durch wirksamen
 * Gewichtseintrag heute. Keine Warnschwellen, keine Empfehlung.
 */
function hogcare_tasks_care_tasks(PDO $db, int $tenantId, array $cases, array $window, string $todayBerlin = ''): array {
    if ($cases === []) return [];
    $ids = array_keys($cases);
    $plans = [];
    $today = [];
    $latestWeight = [];
    foreach (array_chunk($ids, 500) as $chunk) {
        $marks = implode(',', array_fill(0, count($chunk), '?'));
        $stmt = $db->prepare(
            "SELECT e.case_id, e.food_text, e.amount_value, e.amount_unit, e.schedule_text
             FROM case_feeding_plans e
             WHERE e.tenant_id = ? AND e.case_id IN ($marks) AND e.entry_kind <> 'void'
               AND NOT EXISTS (SELECT 1 FROM case_feeding_plans x
                               WHERE x.tenant_id = e.tenant_id AND x.corrects_entry_id = e.id)
             ORDER BY e.id DESC"
        );
        $stmt->execute([$tenantId, ...$chunk]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $plans[(int)$row['case_id']] ??= $row;
        }
        $stmt = $db->prepare(
            "SELECT e.case_id, e.entry_type, e.occurred_at, e.weight_grams
             FROM case_history_entries e
             WHERE e.tenant_id = ? AND e.case_id IN ($marks)
               AND e.entry_type IN ('feeding', 'weight', 'cleaning') AND e.entry_kind <> 'void'
               AND NOT EXISTS (SELECT 1 FROM case_history_entries x
                               WHERE x.tenant_id = e.tenant_id AND x.corrects_entry_id = e.id)
             ORDER BY e.occurred_at DESC, e.id DESC"
        );
        $stmt->execute([$tenantId, ...$chunk]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $caseId = (int)$row['case_id'];
            if (substr((string)$row['occurred_at'], 0, 10) === $window['date']) {
                $today[$caseId][(string)$row['entry_type']] ??= $row;
            }
            if ($row['entry_type'] === 'weight') {
                $latestWeight[$caseId] ??= $row;
            }
        }
    }
    $tasks = [];
    foreach ($cases as $case) {
        $base = [
            'caseId' => $case['id'],
            'caseNumber' => $case['caseNumber'], 'animalName' => $case['animalName'] ?? null,
            'placeName' => $case['placeName'] ?? null,
            'stationName' => $case['stationName'],
            'phaseLabel' => $case['phaseLabel'],
            'dueAt' => $window['from'],
            'overdue' => false,
            // Übergabe-Status der sichtbaren Fallzeile übernehmen;
            // hogcare_tasks_route_due() routet offene Aufgaben dann
            // wie Medikation nur an die Stationsleitung.
            'canComplete' => true,
            'handoverToStationLead' => (bool)($case['handoverToStationLead'] ?? false),
        ];
        if (isset($plans[$case['id']])) {
            $plan = $plans[$case['id']];
            $done = $today[$case['id']]['feeding'] ?? null;
            $tasks[] = $base + [
                'type' => 'feeding',
                'feeding' => [
                    'foodText' => (string)$plan['food_text'],
                    'amountValue' => $plan['amount_value'] !== null
                        ? number_format((float)$plan['amount_value'], 3, '.', '') : null,
                    'amountUnit' => $plan['amount_unit'] !== null ? (string)$plan['amount_unit'] : null,
                    'scheduleText' => $plan['schedule_text'] !== null ? (string)$plan['schedule_text'] : null,
                ],
                'event' => $done === null ? null : [
                    'status' => 'erledigt',
                    'administeredAt' => str_replace(' ', 'T', (string)$done['occurred_at']),
                ],
            ];
        }
        $doneCleaning = $today[$case['id']]['cleaning'] ?? null;
        $tasks[] = $base + [
            'type' => 'cleaning',
            'event' => $doneCleaning === null ? null : [
                'status' => 'erledigt',
                'administeredAt' => str_replace(' ', 'T', (string)$doneCleaning['occurred_at']),
            ],
        ];
        $doneWeight = $today[$case['id']]['weight'] ?? null;
        $latest = $latestWeight[$case['id']] ?? null;
        $tasks[] = $base + [
            'type' => 'weighing',
            'weighing' => [
                'latestWeightGrams' => $latest !== null ? (int)$latest['weight_grams'] : null,
                'latestWeightAt' => $latest !== null
                    ? str_replace(' ', 'T', (string)$latest['occurred_at']) : null,
            ],
            'event' => $doneWeight === null ? null : [
                'status' => 'erledigt',
                'administeredAt' => str_replace(' ', 'T', (string)$doneWeight['occurred_at']),
            ],
        ];
    }
    // Ueberfaellig = Frist verstrichen (eine Definition fuer alle
    // Arten, siehe hogcare_tasks_load): Tagesaufgaben sind erst
    // nach Ablauf ihres Tages ueberfaellig, nicht schon morgens.
    if ($todayBerlin !== '' && $window['date'] < $todayBerlin) {
        foreach ($tasks as &$task) {
            if ($task['event'] === null) $task['overdue'] = true;
        }
        unset($task);
    }
    return $tasks;
}


/**
 * places-Tabelle + place_id-Spalte in einer Abfrage, je Verbindung
 * gecacht: visible_cases laeuft zweimal pro Request (Revalidierung)
 * und darf die konstante Abfragezahl nicht aufblaehen.
 */
function hogcare_tasks_has_places(PDO $db): bool {
    static $cache = null;
    $cache ??= new WeakMap();
    if (isset($cache[$db])) return $cache[$db];
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $found = (int)$db->query(
            "SELECT (SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'places')"
            . " + (SELECT COUNT(*) FROM pragma_table_info('case_assignments') WHERE name = 'place_id')"
        )->fetchColumn();
    } else {
        $stmt = $db->prepare(
            'SELECT (SELECT COUNT(*) FROM information_schema.TABLES'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?)'
            . ' + (SELECT COUNT(*) FROM information_schema.COLUMNS'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?)');
        $stmt->execute(['places', 'case_assignments', 'place_id']);
        $found = (int)$stmt->fetchColumn();
    }
    return $cache[$db] = $found === 2;
}

function hogcare_tasks_table_exists(PDO $db, string $table): bool {
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $stmt = $db->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
        $stmt->execute([$table]);
        return (int)$stmt->fetchColumn() > 0;
    }
    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $stmt->execute([$table]);
    return (int)$stmt->fetchColumn() > 0;
}

/**
 * Rest der Heute-Ansicht (#163) aus bestehenden Vorgaengen, ohne
 * erfundene Schwellen und ohne Freitexte: offene Proben
 * (erstellt/angenommen), offene entscheidungsbeduerftige Meldungen
 * als Warnungen und heutige Schichten als Termine. Ueberfaellig
 * heisst nur: Probe/Meldung seit vor heute offen bzw. Termin
 * bereits beendet. Nur sichtbare Faelle, keine Finder-Daten.
 */
function hogcare_tasks_extra_tasks(
    PDO $db, int $tenantId, array $membership, array $cases, array $window, string $scope, string $nowUtc, string $todayBerlin = ''
): array {
    // Probe/Warnung haben keine Uhrzeit-Frist: ueberfaellig, wenn
    // sie vor dem betrachteten Tag und zugleich vor heute offen
    // waren. Ein Blick auf morgen macht eine heute erstellte
    // Probe nicht rueckwirkend ueberfaellig.
    $overdueBefore = $todayBerlin === '' ? $window['date']
        : min($window['date'], $todayBerlin);
    $tasks = [];
    $base = static fn(array $case): array => [
        'caseId' => $case['id'], 'caseNumber' => $case['caseNumber'], 'animalName' => $case['animalName'] ?? null,
        'placeName' => $case['placeName'] ?? null,
        'stationName' => $case['stationName'], 'phaseLabel' => $case['phaseLabel'],
        'event' => null, 'canComplete' => false,
        'handoverToStationLead' => false,
    ];
    if ($cases !== [] && hogcare_tasks_table_exists($db, 'case_samples')) {
        $types = ['urin'=>'Urin','kot'=>'Kot','haut'=>'Haut','blut'=>'Blut','parasiten'=>'Parasiten','sonstige'=>'Sonstige'];
        $statuses = ['erstellt'=>'Erstellt','angenommen'=>'Angenommen'];
        foreach (array_chunk(array_keys($cases), 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $db->prepare(
                "SELECT id, case_id, sample_type, status, created_at, submitted_by_membership_id FROM case_samples
                 WHERE tenant_id = ? AND case_id IN ($marks) AND status IN ('erstellt','angenommen')
                 ORDER BY created_at, id");
            $stmt->execute([$tenantId, ...$chunk]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $staff = array_intersect($membership['roles'], ['admin','stationsleitung','stationspersonal']) !== [];
                $own = (int)$row['submitted_by_membership_id'] === (int)$membership['id']
                    && ($cases[(int)$row['case_id']]['assigneeId'] ?? null) === (int)$membership['id'];
                if (!$staff && !$own) continue;
                if ((new DateTimeImmutable((string)$row['created_at'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d') > $window['date']) continue;
                $created = str_replace(' ', 'T', (string)$row['created_at']) . 'Z';
                $tasks[] = $base($cases[(int)$row['case_id']]) + [
                    'type' => 'sample', 'sampleId' => (int)$row['id'],
                    // Intern fuer die Revalidierung nach Membership-
                    // Refresh, wird vor der Ausgabe entfernt.
                    '_submittedByMembershipId' => (int)$row['submitted_by_membership_id'],
                    'dueAt' => $created,
                    'overdue' => (new DateTimeImmutable((string)$row['created_at'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d') < $overdueBefore,
                    'sample' => [
                        'label' => ($types[(string)$row['sample_type']] ?? 'Sonstige') . '-Probe',
                        'statusLabel' => $statuses[(string)$row['status']] ?? 'Offen',
                    ],
                ];
            }
        }
    }
    if ($cases !== [] && hogcare_tasks_table_exists($db, 'case_alerts')) {
        $categories = ['verschlechterung'=>'Verschlechterung','futterverweigerung'=>'Futterverweigerung',
            'verletzt'=>'Verletzt','rueckkehrbedarf'=>'Rückkehrbedarf','sonstige'=>'Sonstige Auffälligkeit'];
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $cols = array_column($db->query('PRAGMA table_info(case_alerts)')->fetchAll(PDO::FETCH_ASSOC), 'name');
            $hasDecision = in_array('decision_requested', $cols, true);
        } else {
            $colStmt = $db->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
            $colStmt->execute(['case_alerts', 'decision_requested']);
            $hasDecision = (int)$colStmt->fetchColumn() > 0;
        }
        $decision = $hasDecision ? " AND (decision_requested = 1 OR category = 'verschlechterung')" : '';
        foreach (array_chunk(array_keys($cases), 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $db->prepare(
                "SELECT id, case_id, category, created_at, reporter_membership_id FROM case_alerts
                 WHERE tenant_id = ? AND case_id IN ($marks) AND status = 'offen'$decision
                 ORDER BY created_at, id");
            $stmt->execute([$tenantId, ...$chunk]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $staff = array_intersect($membership['roles'], ['admin','stationsleitung','stationspersonal']) !== [];
                if (!$staff && (int)$row['reporter_membership_id'] !== (int)$membership['id']) continue;
                if ((new DateTimeImmutable((string)$row['created_at'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d') > $window['date']) continue;
                $tasks[] = $base($cases[(int)$row['case_id']]) + [
                    'type' => 'warning', 'alertId' => (int)$row['id'],
                    // Intern fuer die Revalidierung nach Membership-
                    // Refresh, wird vor der Ausgabe entfernt.
                    '_reporterMembershipId' => (int)$row['reporter_membership_id'],
                    'dueAt' => str_replace(' ', 'T', (string)$row['created_at']) . 'Z',
                    'overdue' => (new DateTimeImmutable((string)$row['created_at'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d') < $overdueBefore,
                    'warning' => ['label' => $categories[(string)$row['category']] ?? 'Auffälligkeit'],
                ];
            }
        }
    }
    // Termine: heutige aktive Schichten. Eigene Teilnahme immer,
    // Stationsrollen/Admin sehen die Stationstermine des Tages;
    // Innen-/Aussen-Filter sind Fallphasen und zeigen keine Termine.
    if (in_array($scope, ['alle', 'eigene', 'station'], true)
        && hogcare_tasks_table_exists($db, 'shift_slots')
        && hogcare_tasks_table_exists($db, 'shift_participations')) {
        $staff = array_intersect($membership['roles'], ['admin','stationsleitung','stationspersonal']) !== [];
        $stmt = $db->prepare(
            'SELECT s.id, s.shift_date, s.label, s.starts_at, s.ends_at, st.name AS station_name,
                    COUNT(p.id) AS occupied,
                    SUM(CASE WHEN p.membership_id = ? THEN 1 ELSE 0 END) AS mine
             FROM shift_slots s
             JOIN stations st ON st.id = s.station_id AND st.tenant_id = s.tenant_id
             LEFT JOIN shift_participations p ON p.tenant_id = s.tenant_id
               AND p.slot_id = s.id AND p.ended_at IS NULL
             WHERE s.tenant_id = ? AND s.shift_date IN (?, ?) AND s.is_active = 1
             GROUP BY s.id, s.shift_date, s.label, s.starts_at, s.ends_at, st.name
             ORDER BY s.starts_at, s.id');
        $stmt->execute([(int)$membership['id'], $tenantId, $window['date'],
            (new DateTimeImmutable($window['date']))->modify('-1 day')->format('Y-m-d')]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $mine = (int)($row['mine'] ?? 0) > 0;
            if ($scope === 'eigene' ? !$mine : (!$staff && !$mine)) continue;
            $start = (string)$row['shift_date'] . 'T' . substr((string)$row['starts_at'], 0, 5);
            $endDay = substr((string)$row['ends_at'], 0, 5) <= substr((string)$row['starts_at'], 0, 5)
                ? (new DateTimeImmutable((string)$row['shift_date']))->modify('+1 day')->format('Y-m-d')
                : (string)$row['shift_date'];
            $end = $endDay . 'T' . substr((string)$row['ends_at'], 0, 5);
            if ((string)$row['shift_date'] !== $window['date'] && $endDay !== $window['date']) continue;
            // Ueberfaellig, sobald das Schichtende erreicht ist - auch
            // bei Uebernacht-Schichten am Folgetag. Das Ende ist eine
            // Berliner Wandzeit (Zeitumstellung nur hier relevant),
            // verglichen wird der echte Zeitpunkt mit jetzt.
            $endInstant = new DateTimeImmutable(
                $endDay . ' ' . substr((string)$row['ends_at'], 0, 5),
                new DateTimeZone('Europe/Berlin'));
            $tasks[] = [
                'type' => 'appointment', 'slotId' => (int)$row['id'], 'caseId' => 0, 'caseNumber' => '',
                'stationName' => (string)$row['station_name'], 'phaseLabel' => 'Station',
                'dueAt' => $start,
                'overdue' => $endInstant->getTimestamp() <= (new DateTimeImmutable($nowUtc))->getTimestamp(),
                'event' => null, 'canComplete' => false, 'handoverToStationLead' => false,
                'appointment' => [
                    'label' => (string)$row['label'], 'endsAt' => $end,
                    'occupied' => (int)$row['occupied'], 'mine' => $mine,
                ],
            ];
        }
    }
    return $tasks;
}

/**
 * Tagesliste gebündelt laden: eine Fall-/Berechtigungsabfrage, eine
 * Medikationsabfrage für alle sichtbaren Fälle und eine gebündelte
 * Revalidierung — kein N+1 pro Fall.
 */
function hogcare_tasks_load(PDO $db, int $tenantId, array $membership, array $window, ?callable $membershipRefresh = null, string $scope = 'alle', ?DateTimeImmutable $now = null, ?int $onlyCaseId = null): array {
    $cases = hogcare_tasks_visible_cases($db, $tenantId, $membership, $scope);
    if ($onlyCaseId !== null) {
        // Aufgaben-Tab der Fallakte: nur diese eine, serverseitig
        // sichtbare aktive Akte; fremd/abgeschlossen einheitlich 404.
        if (!isset($cases[$onlyCaseId])) {
            throw new HogcareCaseAssignmentException('Fall nicht gefunden.', 404, 'case_not_found');
        }
        $cases = [$onlyCaseId => $cases[$onlyCaseId]];
    }
    $rowsByCase = [];
    foreach (array_chunk(array_keys($cases), 500) as $chunk) {
        $marks = implode(',', array_fill(0, count($chunk), '?'));
        $stmt = $db->prepare(
            "SELECT id, case_id, action, order_id, target_id, payload, recorded_at
             FROM case_medication_records
             WHERE tenant_id = ? AND case_id IN ($marks)
               AND action IN ('order','revise','stop','event','correct')
             ORDER BY case_id, id"
        );
        $stmt->execute([$tenantId, ...$chunk]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rowsByCase[(int)$row['case_id']][] = [
                'id' => (int)$row['id'],
                'action' => (string)$row['action'],
                'orderId' => $row['order_id'] === null ? null : (int)$row['order_id'],
                'targetId' => $row['target_id'] === null ? null : (int)$row['target_id'],
                'data' => json_decode((string)$row['payload'], true, 512, JSON_THROW_ON_ERROR),
                'recordedAt' => (string)$row['recorded_at'],
            ];
        }
    }
    $tasks = [];
    $grantsByCase = [];
    foreach ($rowsByCase as $caseId => $rows) {
        $cursor = null;
        for ($page = 0; $page < 100; $page++) {
            $state = hogcare_medication_state($rows, null, $window['from'], $window['until'], $cursor);
            $grantsByCase[$caseId] = $state['grants'];
            foreach ($state['due'] as $due) {
                $task = hogcare_tasks_due_dto($cases[$caseId], $due, $state);
                if ($task !== null) {
                    $task['canComplete'] = hogcare_tasks_can_document_medication(
                        $membership['roles'], $cases[$caseId], (int)$membership['id'], $state['grants']);
                    $tasks[] = $task;
                }
            }
            $cursor = $state['dueWindow']['nextCursor'];
            if (!$state['dueWindow']['truncated'] || $cursor === null) break;
            if ($page === 99) {
                throw new HogcareCaseAssignmentException(
                    'Die Tagesliste enthält zu viele Fälligkeiten. Bitte öffnen Sie die Fallakte.', 422, 'tasks_too_many'
                );
            }
        }
    }
    $nowInstant = $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $nowUtc = $nowInstant->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    $todayBerlin = $nowInstant->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d');
    // Eine Ueberfaellig-Definition fuer alle Arten: offen und die
    // Frist ist verstrichen. Medikation: Faelligkeitszeitpunkt,
    // Termin: Schichtende, Fuetterung/Wiegen/Saeubern: Ablauf des
    // Aufgabentags, Probe/Warnung: seit vor heute (bzw. vor dem
    // betrachteten vergangenen Tag) offen. Keine Warnschwellen.
    foreach ($tasks as &$task) {
        $task['overdue'] = $task['event'] === null && $task['dueAt'] < $nowUtc;
    }
    unset($task);
    // Reiner Tierarzt sieht Medikationen lesend, aber keine nicht
    // ausführbaren Fütterungs-/Wiege-Aufgaben (Verlauf 403).
    if (hogcare_tasks_can_complete_care($membership['roles'])) {
        $tasks = [...$tasks, ...hogcare_tasks_care_tasks($db, $tenantId, $cases, $window, $todayBerlin)];
    }
    $tasks = [...$tasks, ...hogcare_tasks_extra_tasks(
        $db, $tenantId, $membership, $cases, $window, $onlyCaseId === null ? $scope : 'innen', $nowUtc, $todayBerlin)];
    // Gebündelte Revalidierung: Zuweisungswechsel/Abschluss während des
    // Ladens darf keine Fälligkeit an die falsche Person ausgeben.
    if ($membershipRefresh !== null) {
        $membership = $membershipRefresh();
        if ($membership === null) {
            throw new HogcareCaseAssignmentException('Verein nicht gefunden.', 404, 'tenant_not_found');
        }
    }
    $current = hogcare_tasks_visible_cases($db, $tenantId, $membership, $scope);
    if ($onlyCaseId !== null) {
        $current = isset($current[$onlyCaseId]) ? [$onlyCaseId => $current[$onlyCaseId]] : [];
    }
    // Termin-Eigentum ("mine") mit der aufgefrischten Membership neu
    // bestimmen: Der Wert aus hogcare_tasks_extra_tasks() stammt von
    // vor dem Refresh. Wechselt der Akteur waehrend des Requests von
    // Mitglied A zu B und ist B keine Staff-Rolle, darf ein nur fuer A
    // eigener Termin nicht als B's Termin durchgehen (fail closed bei
    // Offboarding/Rollenwechsel). Eine gebuendelte Abfrage fuer alle
    // Termin-Slots, kein N+1.
    $appointmentMine = [];
    $slotIds = [];
    foreach ($tasks as $task) {
        if ($task['type'] === 'appointment') $slotIds[(int)$task['slotId']] = true;
    }
    foreach (array_chunk(array_keys($slotIds), 500) as $chunk) {
        $marks = implode(',', array_fill(0, count($chunk), '?'));
        $stmt = $db->prepare(
            "SELECT slot_id FROM shift_participations
             WHERE tenant_id = ? AND membership_id = ? AND ended_at IS NULL
               AND slot_id IN ($marks)");
        $stmt->execute([$tenantId, (int)$membership['id'], ...$chunk]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $appointmentMine[(int)$row['slot_id']] = true;
        }
    }
    $visible = [];
    foreach ($tasks as $task) {
        if ($task['type'] === 'appointment') {
            $staffNow = array_intersect($membership['roles'], ['admin','stationsleitung','stationspersonal']) !== [];
            $mineNow = !empty($appointmentMine[(int)$task['slotId']]);
            $task['appointment']['mine'] = $mineNow;
            if ($scope === 'eigene' ? $mineNow : ($staffNow || $mineNow)) $visible[] = $task;
            continue;
        }
        $case = $current[$task['caseId']] ?? null;
        if ($case === null) continue;
        // Probe/Warnung: task-spezifisches Sichtbarkeitsprädikat mit
        // der aufgefrischten Membership erneut anwenden. Die Aufgaben
        // entstanden mit der Membership vor dem Refresh; ein
        // Rollenwechsel waehrend des Requests darf keine fremde
        // Probe/Warnung sichtbar lassen, nur weil der Fall selbst
        // weiter sichtbar ist.
        $staffNow = array_intersect($membership['roles'], ['admin','stationsleitung','stationspersonal']) !== [];
        if ($task['type'] === 'sample') {
            $ownNow = ($task['_submittedByMembershipId'] ?? null) === (int)$membership['id']
                && ($case['assigneeId'] ?? null) === (int)$membership['id'];
            unset($task['_submittedByMembershipId']);
            if (!$staffNow && !$ownNow) continue;
        }
        if ($task['type'] === 'warning') {
            $ownNow = ($task['_reporterMembershipId'] ?? null) === (int)$membership['id'];
            unset($task['_reporterMembershipId']);
            if (!$staffNow && !$ownNow) continue;
        }
        if (in_array($task['type'], ['feeding', 'weighing', 'cleaning'], true)
            && !hogcare_tasks_can_complete_care($membership['roles'])) continue;
        if ($task['type'] === 'medication') {
            $task['canComplete'] = hogcare_tasks_can_document_medication(
                $membership['roles'], $case, (int)$membership['id'],
                $grantsByCase[$task['caseId']] ?? []);
        }
        $task['phaseLabel'] = $case['phaseLabel'];
        $task['animalName'] = $case['animalName'] ?? null;
        $task['placeName'] = $case['placeName'] ?? null;
        if (in_array($task['type'], ['sample', 'warning'], true)) {
            // Probe-/Warnungskarten sind keine abhakbaren Aufgaben,
            // sondern Hinweise mit eigenem Sichtbarkeitspraedikat
            // (Staff bzw. eigene Meldung, oben revalidiert). Die
            // Uebergabe-Routung offener Aufgaben an die
            // Stationsleitung darf sie Admin/Stationspersonal nicht
            // wegnehmen, wenn der zustaendige Paeppler offboardet
            // ist; der Uebergabe-Hinweis bleibt sichtbar.
            $task['handoverToStationLead'] = (bool)$case['handoverToStationLead'];
            $visible[] = $task;
            continue;
        }
        $routed = hogcare_tasks_route_due($task, $case['handoverToStationLead'], $membership['roles']);
        if ($routed !== null) $visible[] = $routed;
    }
    // Offen vor erledigt, Überfällige zuerst, dann Fälligkeit/Fall/Art.
    $rank = ['warning' => 0, 'medication' => 1, 'sample' => 2, 'appointment' => 3, 'feeding' => 4, 'cleaning' => 5, 'weighing' => 6];
    $stamp = static fn(array $t): int => (new DateTimeImmutable(
        str_ends_with($t['dueAt'], 'Z') ? $t['dueAt'] : $t['dueAt'] . ':00',
        str_ends_with($t['dueAt'], 'Z') ? new DateTimeZone('UTC') : new DateTimeZone('Europe/Berlin')
    ))->getTimestamp();
    usort($visible, static fn(array $a, array $b): int =>
        [$a['event'] !== null, !($a['overdue'] ?? false), $rank[$a['type']] ?? 9, $stamp($a), $a['caseId'], $a['orderId'] ?? 0]
        <=> [$b['event'] !== null, !($b['overdue'] ?? false), $rank[$b['type']] ?? 9, $stamp($b), $b['caseId'], $b['orderId'] ?? 0]);
    return $visible;
}
