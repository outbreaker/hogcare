<?php
declare(strict_types=1);
require_once __DIR__ . '/case-assignments-lib.php';
require_once __DIR__ . '/clinical-lists-lib.php';

final class HogcareMedicationWarning extends RuntimeException {
    public function __construct(public readonly array $warnings) { parent::__construct('near_administration'); }
}

function hogcare_medication_conflict_message(string $code): string {
    return match ($code) {
        'case_closed' => 'Der Fall ist abgeschlossen. Medikation kann nicht geändert werden.',
        'invalid_start' => 'Der Beginn darf nicht in der Vergangenheit oder vor bzw. am Beginn der letzten Version liegen. Bitte den Beginn prüfen.',
        'invalid_due' => 'Die Fälligkeit ist für diese Anordnung nicht gültig oder liegt in der Zukunft. Bitte den Plan prüfen.',
        'invalid_administration' => 'Zeitpunkt oder Status der Gabe passt nicht zur Fälligkeit oder liegt in der Zukunft. Bitte die Angaben prüfen.',
        'stale_version' => 'Die Anordnung oder Gabe ist nicht mehr aktuell. Bitte die Medikation neu laden und prüfen.',
        default => 'Die Änderung steht im Konflikt mit dem aktuellen Medikationsstand. Bitte Angaben und Verlauf prüfen und gegebenenfalls neu laden.',
    };
}

function hogcare_medication_time(mixed $value): ?string {
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::00)?(?:Z|[+-](?:0\d|1[0-4]):[0-5]\d)$/D', $value)) return null;
    try {
        $date = new DateTimeImmutable($value);
        $errors = DateTimeImmutable::getLastErrors();
        if ($errors !== false && ($errors['warning_count'] || $errors['error_count'])) return null;
        if (substr($value, -6, 3) === '+14' || substr($value, -6, 3) === '-14') {
            if (substr($value, -2) !== '00') return null;
        }
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    } catch (Throwable) { return null; }
}

function hogcare_medication_validate(array $data): array {
    $errors = [];
    $v = [];
    $action = $data['action'] ?? null;
    if (!is_string($action) || !in_array($action, ['order','revise','stop','grant','revoke','event','correct'], true)) $errors['action'] = 'Ungültige Aktion.';
    $v['action'] = $action;
    $actionFields = match ($action) {
        'order' => ['name','dosage','unit','application','intervalMinutes','startsAt','endsAt','reason','weightGramsContext'],
        'revise' => ['orderId','versionId','name','dosage','unit','application','intervalMinutes','startsAt','endsAt','reason','weightGramsContext'],
        'stop' => ['orderId','versionId','reason'],
        'grant','revoke' => ['personId','reason'],
        'event' => ['orderId','versionId','dueAt','administeredAt','status','reason','warningEventIds'],
        'correct' => ['orderId','eventId','eventVersionId','kind','reason','administeredAt','status','warningEventIds'],
        default => [],
    };
    if (array_diff(array_keys($data), array_merge(['tenantId','caseId','action','idempotencyKey'], $actionFields)) !== []) $errors['request'] = 'Die Anfrage enthält unbekannte Angaben.';
    $key = $data['idempotencyKey'] ?? null;
    if (!is_string($key) || !preg_match('/^[A-Za-z0-9_-]{8,128}$/D', $key)) $errors['idempotencyKey'] = 'Ungültiger Anfrage-Schlüssel.';
    $v['idempotencyKey'] = $key;
    $ids = match ($action) {
        'revise','stop','event' => ['orderId','versionId'],
        'correct' => ['orderId','eventId','eventVersionId'],
        'grant','revoke' => ['personId'],
        default => [],
    };
    foreach ($ids as $field) {
        $n = $data[$field] ?? null;
        if (!is_int($n) || $n < 1) $errors[$field] = 'Ungültige Auswahl.';
        $v[$field] = $n;
    }
    if (in_array($action, ['order','revise'], true)) {
        foreach (['name'=>255,'unit'=>80,'application'=>255,'reason'=>500] as $field => $max) {
            $s = $data[$field] ?? null;
            if (!is_string($s) || trim($s) === '' || mb_strlen(trim($s)) > $max) $errors[$field] = 'Bitte einen gültigen Wert eingeben.';
            else $v[$field] = trim($s);
        }
        $dose = $data['dosage'] ?? null;
        if (!is_string($dose) || !preg_match('/^\d{1,9}(?:[.,]\d{1,6})?$/D', $dose) || !preg_match('/[1-9]/', $dose)) $errors['dosage'] = 'Bitte eine positive Dosis als Zahl eingeben.';
        else $v['dosage'] = str_replace(',', '.', $dose);
        $interval = $data['intervalMinutes'] ?? null;
        if (!is_int($interval) || $interval < 1 || $interval > 525600) $errors['intervalMinutes'] = 'Intervall muss zwischen 1 und 525600 Minuten liegen.';
        else $v['intervalMinutes'] = $interval;
        $weight = $data['weightGramsContext'] ?? null;
        if ($weight !== null && (!is_int($weight) || $weight < 1 || $weight > 100000)) $errors['weightGramsContext'] = 'Ungültiges Kontextgewicht.';
        $v['weightGramsContext'] = $weight;
        foreach (['startsAt','endsAt'] as $field) {
            $v[$field] = hogcare_medication_time($data[$field] ?? null);
            if ($v[$field] === null) $errors[$field] = 'Zeitpunkt mit Zeitzonenoffset erforderlich.';
        }
        if ($v['startsAt'] !== null && $v['endsAt'] !== null && $v['startsAt'] >= $v['endsAt']) $errors['endsAt'] = 'Ende muss nach dem Beginn liegen.';
    }
    if (in_array($action, ['stop','grant','revoke','correct'], true)) {
        $reason = $data['reason'] ?? null;
        if (!is_string($reason) || trim($reason) === '' || mb_strlen(trim($reason)) > 500) $errors['reason'] = 'Bitte einen Grund angeben.';
        else $v['reason'] = trim($reason);
    }
    if ($action === 'correct') {
        $kind = $data['kind'] ?? null;
        if (!is_string($kind) || !in_array($kind, ['correction','void'], true)) $errors['kind'] = 'Ungültige Korrektur.';
        $v['kind'] = $kind;
        if ($kind === 'void' && (array_key_exists('status', $data) || array_key_exists('administeredAt', $data) || array_key_exists('warningEventIds', $data))) $errors['request'] = 'Ein Storno darf keine Angaben zur Gabe enthalten.';
    }
    if ($action === 'event' || ($action === 'correct' && ($v['kind'] ?? null) === 'correction')) {
        $status = $data['status'] ?? null;
        if (!is_string($status) || !in_array($status, ['gegeben','vergessen','verspaetet','abgelehnt'], true)) $errors['status'] = 'Ungültiger Status.';
        $v['status'] = $status;
        $v['administeredAt'] = hogcare_medication_time($data['administeredAt'] ?? null);
        if ($v['administeredAt'] === null) $errors['administeredAt'] = 'Zeitpunkt mit Zeitzonenoffset erforderlich.';
        if ($action === 'event') {
            $v['dueAt'] = hogcare_medication_time($data['dueAt'] ?? null);
            if ($v['dueAt'] === null) $errors['dueAt'] = 'Zeitpunkt mit Zeitzonenoffset erforderlich.';
            $reason = $data['reason'] ?? null;
            if ($reason !== null && (!is_string($reason) || mb_strlen(trim($reason)) > 500)) $errors['reason'] = 'Grund ist ungültig.';
            $v['reason'] = is_string($reason) && trim($reason) !== '' ? trim($reason) : null;
        }
        if (in_array($status, ['vergessen','verspaetet','abgelehnt'], true) && !isset($v['reason'])) $errors['reason'] = 'Bitte einen Grund angeben.';
        if (array_key_exists('warningEventIds', $data)) {
            $ids = $data['warningEventIds'];
            if (!is_array($ids) || !array_is_list($ids) || count($ids) > 500 || count(array_filter($ids, static fn($id) => !is_int($id) || $id < 1)) || count(array_unique($ids)) !== count($ids)) {
                $errors['warningEventIds'] = 'Ungültige Bestätigung.';
            } else {
                sort($ids, SORT_NUMERIC);
                $v['warningEventIds'] = $ids;
            }
        }
    }
    return [$errors, $v];
}

function hogcare_medication_window(array $order, int $versionId): ?array {
    $history = $order['history'];
    foreach ($history as $i => $version) {
        if ($version['id'] !== $versionId || $version['action'] === 'stop') continue;
        $start = strtotime($version['data']['startsAt']);
        $limit = strtotime($version['data']['endsAt']);
        foreach (array_slice($history, $i + 1) as $next) {
            $boundary = $next['action'] === 'stop' ? (hogcare_utc_timestamp_epoch((string)$next['recordedAt']) ?? $limit) : strtotime($next['data']['startsAt']);
            $limit = min($limit, $boundary);
        }
        return ['start'=>$start, 'limit'=>$limit, 'version'=>$version];
    }
    return null;
}

function hogcare_medication_access(PDO $db, int $tenantId, array $actor, int $caseId): array {
    $roles = $actor['roles'];
    $access = hogcare_case_access($db, $tenantId, (int)$actor['id'], $roles, $caseId);
    if (!$access || array_intersect($roles, ['admin','stationsleitung','stationspersonal','tierarzt','innenpaeppler','aussenpaeppler']) === []) throw new DomainException('not_found');
    return $access;
}

function hogcare_medication_rows(PDO $db, int $tenantId, int $caseId): array {
    $stmt = $db->prepare('SELECT r.*, COALESCE(m.offboard_label, u.display_name) AS author_name FROM case_medication_records r JOIN tenant_memberships m ON m.tenant_id = r.tenant_id AND m.id = r.author_membership_id JOIN users u ON u.id = m.user_id WHERE r.tenant_id = ? AND r.case_id = ? ORDER BY r.id');
    $stmt->execute([$tenantId, $caseId]);
    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $row['id'] = (int)$row['id'];
        $row['authorMembershipId'] = (int)$row['author_membership_id'];
        $row['authorName'] = (string)$row['author_name'];
        $row['orderId'] = $row['order_id'] === null ? null : (int)$row['order_id'];
        $row['targetId'] = $row['target_id'] === null ? null : (int)$row['target_id'];
        $row['data'] = json_decode((string)$row['payload'], true, 512, JSON_THROW_ON_ERROR);
        $row['recordedAt'] = (string)$row['recorded_at'];
        unset($row['tenant_id'], $row['case_id'], $row['author_membership_id'], $row['author_name'], $row['order_id'], $row['target_id'], $row['payload'], $row['warnings'], $row['idempotency_key'], $row['recorded_at']);
        $rows[] = $row;
    }
    return $rows;
}

function hogcare_medication_state(array $rows, ?DateTimeImmutable $now = null, ?string $windowFrom = null, ?string $windowUntil = null, ?array $cursor = null): array {
    $orders = $grants = $events = [];
    foreach ($rows as $row) {
        $action = $row['action'];
        if ($action === 'order') $orders[$row['id']] = ['id'=>$row['id'], 'versionId'=>$row['id'], 'stopped'=>false, 'history'=>[$row], 'data'=>$row['data']];
        elseif ($action === 'revise' && isset($orders[$row['orderId']])) {
            $id = $row['orderId']; $orders[$id]['versionId'] = $row['id']; $orders[$id]['data'] = $row['data']; $orders[$id]['history'][] = $row;
        } elseif ($action === 'stop' && isset($orders[$row['orderId']])) {
            $orders[$row['orderId']]['stopped'] = true; $orders[$row['orderId']]['history'][] = $row;
        } elseif ($action === 'grant' || $action === 'revoke') {
            $personId = $row['data']['personId'];
            $history = $grants[$personId]['history'] ?? [];
            $history[] = $row;
            $grants[$personId] = ['personId'=>$personId, 'active'=>$action === 'grant', 'assignmentId'=>$row['targetId'], 'record'=>$row, 'history'=>$history];
        } elseif ($action === 'event') {
            $events[$row['id']] = ['id'=>$row['id'], 'orderId'=>$row['orderId'], 'versionId'=>$row['targetId'], 'dueAt'=>$row['data']['dueAt'], 'current'=>$row, 'history'=>[$row], 'void'=>false];
        } elseif ($action === 'correct' && isset($events[$row['targetId']])) {
            $id = $row['targetId']; $events[$id]['current'] = $row; $events[$id]['history'][] = $row; $events[$id]['void'] = $row['data']['kind'] === 'void';
        }
    }
    $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $from = $windowFrom === null ? $now->getTimestamp() - 86400 : strtotime($windowFrom);
    $until = $windowUntil === null ? $now->getTimestamp() + 6 * 86400 : strtotime($windowUntil);
    $due = []; $queue = new SplPriorityQueue();
    $eventIndex = [];
    foreach ($events as $event) if (!$event['void']) $eventIndex[$event['versionId'] . ':' . $event['dueAt']] = $event['id'];
    foreach ($orders as &$order) {
        $nextDue = null;
        if (!$order['stopped']) {
            foreach ($order['history'] as $version) {
                if ($version['action'] === 'stop') continue;
                $window = hogcare_medication_window($order, $version['id']);
                if ($window === null) continue;
                $interval = $version['data']['intervalMinutes'] * 60;
                $first = $window['start'] + max(0, (int)ceil(($now->getTimestamp() - $window['start']) / $interval)) * $interval;
                while ($first < $window['limit']) {
                    $dueAt = gmdate('Y-m-d\TH:i:s\Z', $first);
                    if (!isset($eventIndex[$version['id'] . ':' . $dueAt])) break;
                    $first += $interval;
                }
                if ($first < $window['limit'] && ($nextDue === null || $first < $nextDue)) $nextDue = $first;
            }
        }
        $order['nextDueAt'] = $nextDue === null ? null : gmdate('Y-m-d\TH:i:s\Z', $nextDue);
    }
    unset($order);
    foreach ($orders as $order) {
        $history = $order['history'];
        foreach ($history as $i => $version) {
            if ($version['action'] === 'stop') continue;
            $start = strtotime($version['data']['startsAt']); $end = strtotime($version['data']['endsAt']);
            $interval = $version['data']['intervalMinutes'] * 60;
            $effective = $from;
            if ($cursor !== null) $effective = max($effective, strtotime($cursor['dueAt']));
            $first = $start + max(0, (int)ceil(($effective - $start) / $interval)) * $interval;
            $limit = min($until, hogcare_medication_window($order, $version['id'])['limit']);
            if ($cursor !== null && $first === strtotime($cursor['dueAt']) && [$order['id'], $version['id']] <= [$cursor['orderId'], $cursor['versionId']]) $first += $interval;
            if ($first < $limit) {
                $item = ['at'=>$first,'limit'=>$limit,'interval'=>$interval,'orderId'=>$order['id'],'versionId'=>$version['id']];
                $queue->insert($item, [-$first, -$order['id'], -$version['id']]);
            }
        }
    }
    $stoppedOrders = [];
    foreach ($orders as $order) $stoppedOrders[$order['id']] = $order['stopped'];
    while (!$queue->isEmpty() && count($due) < 500) {
        $item = $queue->extract();
        $dueAt = gmdate('Y-m-d\TH:i:s\Z', $item['at']);
        $eventId = $eventIndex[$item['versionId'] . ':' . $dueAt] ?? null;
        // Abgesetzte Anordnungen erzeugen keine offenen Fälligkeiten mehr;
        // bereits dokumentierte Gaben bleiben im Verlauf sichtbar.
        if ($eventId !== null || !($stoppedOrders[$item['orderId']] ?? false)) {
            $due[] = ['orderId'=>$item['orderId'], 'versionId'=>$item['versionId'], 'dueAt'=>$dueAt, 'eventId'=>$eventId];
        }
        $item['at'] += $item['interval'];
        if ($item['at'] < $item['limit']) $queue->insert($item, [-$item['at'], -$item['orderId'], -$item['versionId']]);
    }
    $truncated = !$queue->isEmpty();
    $last = $truncated ? end($due) : false;
    $next = $last ? ['dueAt'=>$last['dueAt'], 'orderId'=>$last['orderId'], 'versionId'=>$last['versionId']] : null;
    return ['orders'=>array_values($orders), 'grants'=>array_values($grants), 'events'=>array_values($events), 'due'=>$due, 'dueWindow'=>['from'=>gmdate('Y-m-d\TH:i:s\Z', $from), 'until'=>gmdate('Y-m-d\TH:i:s\Z', $until), 'truncated'=>$truncated, 'nextCursor'=>$next]];
}

function hogcare_medication_get(PDO $db, int $tenantId, array $actor, int $caseId, ?string $from = null, ?string $until = null, ?array $cursor = null): array {
    $access = hogcare_medication_access($db, $tenantId, $actor, $caseId);
    $state = hogcare_medication_state(hogcare_medication_rows($db, $tenantId, $caseId), null, $from, $until, $cursor);
    if (($access['case']['status'] ?? '') !== 'aktiv') {
        foreach ($state['orders'] as &$order) $order['nextDueAt'] = null;
        unset($order);
        $state['due'] = [];
        $state['dueWindow']['truncated'] = false;
        $state['dueWindow']['nextCursor'] = null;
    }
    $state['eligibleAssignee'] = null;
    $staff = array_intersect($actor['roles'], ['admin','stationsleitung','stationspersonal']) !== [];
    if ($access['assignment'] !== null && ($staff || $access['isAssigned'])) {
        $stmt = $db->prepare("SELECT m.id, u.display_name FROM tenant_memberships m JOIN users u ON u.id = m.user_id JOIN membership_roles r ON r.membership_id = m.id WHERE m.tenant_id = ? AND m.id = ? AND m.is_active = 1 AND m.offboarded_at IS NULL AND m.offboard_label IS NULL AND u.is_active = 1 AND r.role_key IN ('innenpaeppler','aussenpaeppler') LIMIT 1");
        $stmt->execute([$tenantId, $access['assignment']['membership_id']]);
        $assignee = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($assignee) {
            $state['eligibleAssignee'] = ['personId'=>(int)$assignee['id'], 'assignmentId'=>(int)$access['assignment']['id']];
            if ($staff) $state['eligibleAssignee']['displayName'] = (string)$assignee['display_name'];
        }
    }
    foreach ($state['grants'] as &$grant) {
        $grant['active'] = $grant['active'] && $grant['assignmentId'] === ($state['eligibleAssignee']['assignmentId'] ?? null)
            && $grant['personId'] === ($state['eligibleAssignee']['personId'] ?? null);
    }
    unset($grant);
    return $state;
}

function hogcare_medication_write(PDO $db, int $tenantId, array $actor, int $caseId, array $values, ?DateTimeImmutable $now = null): array {
    $db->beginTransaction();
    try {
        $actor = hogcare_write_actor($db, $tenantId, (int)$actor['id'], (int)$actor['userId']);
        if (!$actor) throw new RuntimeException('forbidden');
        hogcare_case_find($db, $tenantId, $caseId, true);
        $access = hogcare_medication_access($db, $tenantId, $actor, $caseId);
        $timestamp = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->getTimestamp();
        $action = $values['action'];
        $staff = array_intersect($actor['roles'], ['admin','stationsleitung','stationspersonal']) !== [];
        $prescriber = $staff || in_array('tierarzt', $actor['roles'], true);
        $carer = array_intersect($actor['roles'], ['innenpaeppler','aussenpaeppler']) !== [] && $access['isAssigned'];
        $state = hogcare_medication_state(hogcare_medication_rows($db, $tenantId, $caseId));
        $granted = false;
        foreach ($state['grants'] as $grant) if ($grant['personId'] === (int)$actor['id']) $granted = $grant['active'] && $grant['assignmentId'] === (int)($access['assignment']['id'] ?? 0);
        // Matrix-Recht wirkt zusaetzlich zur Fachrolle (#259):
        // Entzug von medication.order stoppt Anordnen/Freigeben.
        // Der Actor aus hogcare_clinical_membership() traegt nur
        // id/userId/roles; hogcare_write_actor() oben reichert
        // permissions frisch aus der Matrix an. Fallback leitet
        // sie aus den Rollen im Vereinskontext ab, damit ein
        // Actor ohne permissions nie einen TypeError statt
        // Speichern bzw. sauberem 403 ausloest (Copilot #271).
        $permissions = $actor['permissions']
            ?? hogcare_tenant_permissions_for_roles($db, $tenantId, $actor['roles'] ?? []);
        $canOrder = in_array('*', $permissions, true)
            || in_array('medication.order', $permissions, true);
        $allowed = in_array($action, ['order','revise','stop'], true) ? ($prescriber && $canOrder)
            : (in_array($action, ['grant','revoke','correct'], true) ? ($staff && $canOrder) : ($staff || ($carer && $granted)));
        if (!$allowed) throw new RuntimeException('forbidden');
        $key = $values['idempotencyKey']; unset($values['idempotencyKey']);
        $payload = json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $replay = $db->prepare('SELECT id, case_id, author_membership_id, payload, warnings FROM case_medication_records WHERE tenant_id = ? AND idempotency_key = ?');
        $replay->execute([$tenantId, $key]);
        $existing = $replay->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            if ((int)$existing['case_id'] !== $caseId || (int)$existing['author_membership_id'] !== (int)$actor['id'] || $existing['payload'] !== $payload) throw new RuntimeException('idempotency_conflict');
            $db->commit();
            return ['result'=>['id'=>(int)$existing['id'], 'warnings'=>json_decode((string)$existing['warnings'], true, 512, JSON_THROW_ON_ERROR)], 'replayed'=>true];
        }
        if (($access['case']['status'] ?? '') !== 'aktiv') throw new RuntimeException('case_closed');
        if (in_array($action, ['order','revise'], true) && strtotime($values['startsAt']) < $timestamp - 59) throw new RuntimeException('invalid_start');
        $order = null;
        foreach ($state['orders'] as $candidate) if ($candidate['id'] === ($values['orderId'] ?? null)) $order = $candidate;
        if (in_array($action, ['revise','stop','event','correct'], true) && !$order) throw new RuntimeException('conflict');
        if (in_array($action, ['revise','stop'], true) && $order['stopped']) throw new RuntimeException('conflict');
        if (in_array($action, ['revise','stop'], true) && $order['versionId'] !== $values['versionId']) throw new RuntimeException('stale_version');
        if ($action === 'revise' && strtotime($values['startsAt']) <= strtotime($order['data']['startsAt'])) throw new RuntimeException('invalid_start');
        if ($action === 'grant' || $action === 'revoke') {
            if ($action === 'grant') {
                if ((int)($access['assignment']['membership_id'] ?? 0) !== $values['personId']) throw new RuntimeException('conflict');
                $stmt = $db->prepare("SELECT m.id FROM tenant_memberships m JOIN users u ON u.id = m.user_id JOIN membership_roles r ON r.membership_id = m.id WHERE m.tenant_id = ? AND m.id = ? AND m.is_active = 1 AND m.offboarded_at IS NULL AND m.offboard_label IS NULL AND u.is_active = 1 AND r.role_key IN ('innenpaeppler','aussenpaeppler') LIMIT 1");
                $stmt->execute([$tenantId, $values['personId']]);
                if (!$stmt->fetchColumn()) throw new RuntimeException('conflict');
            }
            $current = false;
            foreach ($state['grants'] as $grant) if ($grant['personId'] === $values['personId']) $current = $grant['active'] && ($action === 'revoke' || $grant['assignmentId'] === (int)($access['assignment']['id'] ?? 0));
            if (($action === 'grant') === $current) throw new RuntimeException('conflict');
            $values['assignmentId'] = (int)($access['assignment']['id'] ?? 0);
        }
        $warnings = [];
        $window = null;
        $event = null;
        if ($action === 'event') {
            $window = hogcare_medication_window($order, $values['versionId']);
            if ($window === null) throw new RuntimeException('stale_version');
            $dueAt = strtotime($values['dueAt']);
            $interval = $window['version']['data']['intervalMinutes'] * 60;
            if ($dueAt > $timestamp || $dueAt < $window['start'] || $dueAt >= $window['limit'] || ($dueAt - $window['start']) % $interval !== 0) throw new RuntimeException('invalid_due');
            foreach ($state['events'] as $existingEvent) {
                if (!$existingEvent['void'] && $existingEvent['orderId'] === $order['id'] && $existingEvent['dueAt'] === $values['dueAt']) throw new RuntimeException('conflict');
            }
        }
        if ($action === 'correct') {
            foreach ($state['events'] as $candidate) if ($candidate['id'] === $values['eventId'] && $candidate['orderId'] === $order['id']) $event = $candidate;
            if (!$event || $event['void'] || $event['current']['id'] !== $values['eventVersionId']) throw new RuntimeException('stale_version');
            if ($values['kind'] === 'correction') {
                $window = hogcare_medication_window($order, $event['versionId']);
                if (!$window) throw new RuntimeException('stale_version');
            }
        }
        if ($window !== null) {
            $at = strtotime($values['administeredAt']);
            $dueAt = strtotime($action === 'event' ? $values['dueAt'] : $event['dueAt']);
            if ($dueAt > $timestamp || $dueAt < $window['start'] || $dueAt >= $window['limit']) throw new RuntimeException('invalid_due');
            if ($at > $timestamp) throw new RuntimeException('invalid_administration');
            $given = in_array($values['status'], ['gegeben','verspaetet'], true);
            if ($given
                ? ($at < $window['start']
                    || ($values['status'] === 'verspaetet' && $at < $dueAt)
                    || ($values['status'] === 'gegeben' && ($at < $dueAt || $at >= $dueAt + 60)))
                : ($at < $dueAt || $dueAt >= $timestamp)) throw new RuntimeException('invalid_administration');
            if ($given) {
                $normalize = static fn(string $name): string => mb_strtolower(preg_replace('/\s+/u', ' ', trim($name)));
                $name = $normalize($window['version']['data']['name']);
                foreach ($state['events'] as $other) {
                    if ($other['void'] || $other['id'] === ($event['id'] ?? null) || !in_array($other['current']['data']['status'] ?? '', ['gegeben','verspaetet'], true)) continue;
                    foreach ($state['orders'] as $otherOrder) {
                        if ($otherOrder['id'] !== $other['orderId']) continue;
                        $otherWindow = hogcare_medication_window($otherOrder, $other['versionId']);
                        if (!$otherWindow || $normalize($otherWindow['version']['data']['name']) !== $name) continue;
                        $otherAt = strtotime($other['current']['data']['administeredAt']);
                        $interval = max($otherWindow['version']['data']['intervalMinutes'], $window['version']['data']['intervalMinutes']) * 60;
                        if (abs($otherAt - $at) < $interval) $warnings[] = [
                            'code'=>'near_administration', 'eventId'=>$other['current']['id'],
                            'medication'=>$otherWindow['version']['data']['name'], 'dueAt'=>$other['dueAt'],
                            'administeredAt'=>$other['current']['data']['administeredAt'], 'status'=>$other['current']['data']['status'],
                        ];
                    }
                }
            }
            $warningIds = array_column($warnings, 'eventId');
            sort($warningIds, SORT_NUMERIC);
            if ($warningIds !== [] && $warningIds !== ($values['warningEventIds'] ?? [])) throw new HogcareMedicationWarning($warnings);
        }
        $stmt = $db->prepare('INSERT INTO case_medication_records (tenant_id, case_id, author_membership_id, action, order_id, target_id, payload, warnings, idempotency_key, recorded_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$tenantId, $caseId, (int)$actor['id'], $action, $values['orderId'] ?? null, $values['versionId'] ?? $values['eventId'] ?? $values['assignmentId'] ?? null, $payload, json_encode($warnings, JSON_THROW_ON_ERROR), $key, gmdate('Y-m-d\TH:i:s\Z', $timestamp)]);
        $id = (int)$db->lastInsertId();
        hogcare_audit_log($db, $tenantId, (int)$actor['userId'], 'case_medication.' . $action, 'case_medication_record', $id, ['case_id'=>$caseId, 'order_id'=>$values['orderId'] ?? null]);
        $db->commit();
        return ['result'=>['id'=>$id, 'warnings'=>$warnings], 'replayed'=>false];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
