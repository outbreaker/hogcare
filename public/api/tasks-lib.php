<?php
declare(strict_types=1);

function hogcare_tasks_today_window(?DateTimeImmutable $now = null): array {
    $berlin = new DateTimeZone('Europe/Berlin');
    $utc = new DateTimeZone('UTC');
    $start = ($now ?? new DateTimeImmutable('now', $berlin))->setTimezone($berlin)->setTime(0, 0);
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
    $stmt = $db->prepare(
        'SELECT c.id, c.case_number, s.name AS station_name, a.id AS assignment_id,
                a.phase AS phase, ' . $targetSelect . ' AS target_type,
                a.membership_id AS assignee_id,
                m.is_active AS assignee_active, m.offboarded_at AS assignee_offboarded_at
         FROM cases c
         JOIN stations s ON s.id = c.station_id AND s.tenant_id = c.tenant_id
         LEFT JOIN case_assignments a ON a.case_id = c.id AND a.tenant_id = c.tenant_id AND a.ended_at IS NULL
         LEFT JOIN tenant_memberships m ON m.id = a.membership_id AND m.tenant_id = c.tenant_id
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
            'stationName' => (string)$row['station_name'],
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
function hogcare_tasks_care_tasks(PDO $db, int $tenantId, array $cases, array $window): array {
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
               AND e.entry_type IN ('feeding', 'weight') AND e.entry_kind <> 'void'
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
            'caseNumber' => $case['caseNumber'],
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
    return $tasks;
}

/**
 * Tagesliste gebündelt laden: eine Fall-/Berechtigungsabfrage, eine
 * Medikationsabfrage für alle sichtbaren Fälle und eine gebündelte
 * Revalidierung — kein N+1 pro Fall.
 */
function hogcare_tasks_load(PDO $db, int $tenantId, array $membership, array $window, ?callable $membershipRefresh = null, string $scope = 'alle', ?DateTimeImmutable $now = null): array {
    $cases = hogcare_tasks_visible_cases($db, $tenantId, $membership, $scope);
    if ($cases === []) return [];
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
    $nowUtc = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    foreach ($tasks as &$task) {
        $task['overdue'] = $task['event'] === null && $task['dueAt'] < $nowUtc;
    }
    unset($task);
    // Reiner Tierarzt sieht Medikationen lesend, aber keine nicht
    // ausführbaren Fütterungs-/Wiege-Aufgaben (Verlauf 403).
    if (hogcare_tasks_can_complete_care($membership['roles'])) {
        $tasks = [...$tasks, ...hogcare_tasks_care_tasks($db, $tenantId, $cases, $window)];
    }
    // Gebündelte Revalidierung: Zuweisungswechsel/Abschluss während des
    // Ladens darf keine Fälligkeit an die falsche Person ausgeben.
    if ($membershipRefresh !== null) {
        $membership = $membershipRefresh();
        if ($membership === null) {
            throw new HogcareCaseAssignmentException('Verein nicht gefunden.', 404, 'tenant_not_found');
        }
    }
    $current = hogcare_tasks_visible_cases($db, $tenantId, $membership, $scope);
    $visible = [];
    foreach ($tasks as $task) {
        $case = $current[$task['caseId']] ?? null;
        if ($case === null) continue;
        if ($task['type'] !== 'medication'
            && !hogcare_tasks_can_complete_care($membership['roles'])) continue;
        if ($task['type'] === 'medication') {
            $task['canComplete'] = hogcare_tasks_can_document_medication(
                $membership['roles'], $case, (int)$membership['id'],
                $grantsByCase[$task['caseId']] ?? []);
        }
        $task['phaseLabel'] = $case['phaseLabel'];
        $routed = hogcare_tasks_route_due($task, $case['handoverToStationLead'], $membership['roles']);
        if ($routed !== null) $visible[] = $routed;
    }
    // Offen vor erledigt, Überfällige zuerst, dann Fälligkeit/Fall/Art.
    $rank = ['medication' => 0, 'feeding' => 1, 'weighing' => 2];
    usort($visible, static fn(array $a, array $b): int =>
        [$a['event'] !== null, !($a['overdue'] ?? false), $a['dueAt'], $a['caseId'], $rank[$a['type']] ?? 9, $a['orderId'] ?? 0]
        <=> [$b['event'] !== null, !($b['overdue'] ?? false), $b['dueAt'], $b['caseId'], $rank[$b['type']] ?? 9, $b['orderId'] ?? 0]);
    return $visible;
}
