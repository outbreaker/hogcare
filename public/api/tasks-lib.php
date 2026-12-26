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
