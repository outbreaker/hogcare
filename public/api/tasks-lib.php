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
        'caseId' => (int)$case['id'],
        'caseNumber' => (string)$case['caseNumber'],
        'stationName' => (string)$case['stationName'],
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
        'handoverToStationLead' => false,
    ];
}

/** Sichtbare aktive Fälle inkl. Übergabe-Status in einer Abfrage. */
function hogcare_tasks_visible_cases(PDO $db, int $tenantId, array $membership): array {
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
    $stmt = $db->prepare(
        'SELECT c.id, c.case_number, s.name AS station_name, a.id AS assignment_id,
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
        $cases[(int)$row['id']] = [
            'id' => (int)$row['id'],
            'caseNumber' => (string)$row['case_number'],
            'stationName' => (string)$row['station_name'],
            'handoverToStationLead' => $row['assignment_id'] !== null
                && ((int)$row['assignee_active'] !== 1 || $row['assignee_offboarded_at'] !== null),
        ];
    }
    return $cases;
}

/**
 * Tagesliste gebündelt laden: eine Fall-/Berechtigungsabfrage, eine
 * Medikationsabfrage für alle sichtbaren Fälle und eine gebündelte
 * Revalidierung — kein N+1 pro Fall.
 */
function hogcare_tasks_load(PDO $db, int $tenantId, array $membership, array $window, ?callable $membershipRefresh = null): array {
    $cases = hogcare_tasks_visible_cases($db, $tenantId, $membership);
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
    foreach ($rowsByCase as $caseId => $rows) {
        $cursor = null;
        for ($page = 0; $page < 100; $page++) {
            $state = hogcare_medication_state($rows, null, $window['from'], $window['until'], $cursor);
            foreach ($state['due'] as $due) {
                $task = hogcare_tasks_due_dto($cases[$caseId], $due, $state);
                if ($task !== null) $tasks[] = $task;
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
    if ($tasks === []) return [];
    // Gebündelte Revalidierung: Zuweisungswechsel/Abschluss während des
    // Ladens darf keine Fälligkeit an die falsche Person ausgeben.
    if ($membershipRefresh !== null) {
        $membership = $membershipRefresh();
        if ($membership === null) {
            throw new HogcareCaseAssignmentException('Verein nicht gefunden.', 404, 'tenant_not_found');
        }
    }
    $current = hogcare_tasks_visible_cases($db, $tenantId, $membership);
    $visible = [];
    foreach ($tasks as $task) {
        $case = $current[$task['caseId']] ?? null;
        if ($case === null) continue;
        $routed = hogcare_tasks_route_due($task, $case['handoverToStationLead'], $membership['roles']);
        if ($routed !== null) $visible[] = $routed;
    }
    usort($visible, static fn(array $a, array $b): int =>
        [$a['dueAt'], $a['caseId'], $a['orderId'], $a['versionId']]
        <=> [$b['dueAt'], $b['caseId'], $b['orderId'], $b['versionId']]);
    return $visible;
}
