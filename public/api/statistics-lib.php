<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';

/**
 * Backend-Statistik (Issue #39, nur API, keine UI).
 *
 * Vertrag:
 * - Zeitraum [from, to] als Europe/Berlin-Daten, beide inklusiv.
 *   intake_at/occurred_at sind lokale Wandzeit Europe/Berlin und werden
 *   als Zeichenkette gegen [from 00:00, to+1 Tag 00:00) verglichen;
 *   Medikations-Gaben tragen ISO-Zeitpunkte mit Offset und werden fuer
 *   die Zeitraumzuordnung nach Europe/Berlin umgerechnet.
 * - Kohorten stehen je Kennzahl im Feld "cohort". Echte 0 (gezaehlt,
 *   nichts gefunden) ist von fehlender Datenbasis getrennt: nicht
 *   erfasste Kennzahlen (Kosten) liefern value=null und
 *   status='not_captured', nie 0. Nicht berechenbare Werte (z. B.
 *   Median ohne abgeschlossene Faelle, Quote mit Nenner 0) sind null.
 * - Keine Finder-/Kontakt-PII: es gibt bewusst keinen Join auf
 *   case_finder_details oder case_contact_details. Diagnosen werden nur
 *   ueber das Katalog-Label gruppiert, Freitext wird nie ausgegeben.
 * - Rechte (#160): keine aktive Mitgliedschaft im Verein = 404
 *   (Cross-Tenant), Mitgliedschaft ohne konfigurierte Statistik-
 *   Rolle = 403. Default Admin + Stationsleitung, Admin immer;
 *   je Verein in der Berechtigungsmatrix einstellbar (nur Admin vergibt neu).
 *   Auch freigeschaltetes Labor erhaelt nie Finder-/Kontakt-PII
 *   (kein Join, siehe oben), Export-Rechte aendern sich nicht.
 */
final class HogcareStatisticsException extends RuntimeException {
    public function __construct(string $message, public readonly int $status) { parent::__construct($message); }
}

function hogcare_statistics_actor(PDO $db, int $userId, int $tenantId): array {
    $stmt = $db->prepare('SELECT m.id FROM tenant_memberships m
        JOIN users u ON u.id = m.user_id
        WHERE m.tenant_id = ? AND m.user_id = ?
          AND m.is_active = 1 AND m.offboarded_at IS NULL AND m.offboard_label IS NULL
          AND u.is_active = 1');
    $stmt->execute([$tenantId, $userId]);
    $id = $stmt->fetchColumn();
    if ($id === false) { throw new HogcareStatisticsException('Verein nicht gefunden.', 404); }
    $roles = hogcare_membership_roles($db, (int)$id);
    if (!hogcare_statistics_can_view($db, $roles, $tenantId)) {
        throw new HogcareStatisticsException('Dafür fehlt die Berechtigung.', 403);
    }
    return ['userId' => $userId, 'tenantId' => $tenantId, 'membershipId' => (int)$id, 'roles' => $roles];
}

/** Zeitraum validieren; Default laufendes Kalenderjahr (Europe/Berlin). */
function hogcare_statistics_period(?string $from, ?string $to, ?DateTimeImmutable $nowBerlin = null): array {
    $nowBerlin ??= new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin'));
    $from ??= $nowBerlin->format('Y') . '-01-01';
    $to ??= $nowBerlin->format('Y-m-d');
    foreach (['from' => $from, 'to' => $to] as $value) {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('Europe/Berlin'));
        if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
            throw new HogcareStatisticsException('Zeitraum ist ungültig (Datum als JJJJ-MM-TT).', 422);
        }
    }
    if ($from > $to) {
        throw new HogcareStatisticsException('Zeitraum ist ungültig (Beginn nach Ende).', 422);
    }
    // Hoechstens fuenf Kalenderjahre: [from, from + 5 Jahre).
    $maxTo = (new DateTimeImmutable($from, new DateTimeZone('Europe/Berlin')))
        ->modify('+5 years')->modify('-1 day')->format('Y-m-d');
    if ($to > $maxTo) {
        throw new HogcareStatisticsException('Zeitraum ist zu lang (höchstens 5 Jahre).', 422);
    }
    $until = (new DateTimeImmutable($to, new DateTimeZone('Europe/Berlin')))->modify('+1 day')->format('Y-m-d');
    return [
        'from' => $from,
        'to' => $to,
        'timezone' => 'Europe/Berlin',
        // Lokale Wandzeit-Grenzen [start, end) fuer intake_at/occurred_at.
        'start' => $from . ' 00:00:00',
        'end' => $until . ' 00:00:00',
    ];
}

function hogcare_statistics_station(PDO $db, int $tenantId, ?int $stationId): ?array {
    if ($stationId === null) { return null; }
    $stmt = $db->prepare('SELECT id, name, code FROM stations WHERE tenant_id = ? AND id = ?');
    $stmt->execute([$tenantId, $stationId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) { throw new HogcareStatisticsException('Station nicht gefunden.', 404); }
    return ['id' => (int)$row['id'], 'name' => (string)$row['name'], 'code' => (string)$row['code']];
}

function hogcare_statistics_median(array $values): ?float {
    if ($values === []) { return null; }
    sort($values);
    $mid = intdiv(count($values), 2);
    return count($values) % 2 === 1
        ? (float)$values[$mid]
        : ((float)$values[$mid - 1] + (float)$values[$mid]) / 2;
}

function hogcare_statistics(PDO $db, array $actor, array $period, ?int $stationId = null): array {
    $tenantId = (int)$actor['tenantId'];
    $station = hogcare_statistics_station($db, $tenantId, $stationId);
    $stationSql = $stationId === null ? '' : ' AND c.station_id = ?';
    $stationParam = $stationId === null ? [] : [$stationId];

    // Aufnahmen: Kohorte intake_at im Zeitraum.
    $stmt = $db->prepare(
        "SELECT substr(c.intake_at, 1, 7) AS month, c.station_id, s.name AS station_name, s.code AS station_code,
                COUNT(*) AS n
         FROM cases c JOIN stations s ON s.tenant_id = c.tenant_id AND s.id = c.station_id
         WHERE c.tenant_id = ? AND c.intake_at >= ? AND c.intake_at < ?$stationSql
         GROUP BY month, c.station_id, s.name, s.code ORDER BY month, c.station_id"
    );
    $stmt->execute(array_merge([$tenantId, $period['start'], $period['end']], $stationParam));
    $byMonth = []; $byStation = []; $admissionsTotal = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $n = (int)$row['n'];
        $admissionsTotal += $n;
        $byMonth[(string)$row['month']] = ($byMonth[(string)$row['month']] ?? 0) + $n;
        $sid = (int)$row['station_id'];
        $byStation[$sid] ??= ['stationId' => $sid, 'stationName' => (string)$row['station_name'],
            'stationCode' => (string)$row['station_code'], 'count' => 0];
        $byStation[$sid]['count'] += $n;
    }
    ksort($byMonth);

    // Abschluesse und Verweildauer: Kohorte closed_at im Zeitraum.
    $stmt = $db->prepare(
        "SELECT c.intake_at, c.closed_at, c.closure_type FROM cases c
         WHERE c.tenant_id = ? AND c.status = 'abgeschlossen'
           AND c.closed_at >= ? AND c.closed_at < ?$stationSql"
    );
    $stmt->execute(array_merge([$tenantId, $period['start'], $period['end']], $stationParam));
    $closureTypes = ['auswilderung', 'euthanasie', 'rueckgabe_finder', 'tod', 'tierarzt', 'verlegung'];
    $byClosure = array_fill_keys($closureTypes, 0);
    $unknownClosure = 0; $durations = []; $notCalculable = 0; $closedTotal = 0;
    $berlin = new DateTimeZone('Europe/Berlin');
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $closedTotal++;
        $type = (string)($row['closure_type'] ?? '');
        if (isset($byClosure[$type])) { $byClosure[$type]++; } else { $unknownClosure++; }
        $intake = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string)$row['intake_at'], $berlin);
        $closed = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string)$row['closed_at'], $berlin);
        if ($intake === false || $closed === false || $closed < $intake) { $notCalculable++; continue; }
        $durations[] = ($closed->getTimestamp() - $intake->getTimestamp()) / 86400;
    }
    $knownClosure = $closedTotal - $unknownClosure;

    // Diagnosen: wirksame Eintraege (Kettenkopf, kein Void) mit
    // occurred_at im Zeitraum, gruppiert nur ueber Katalog-Label.
    $stmt = $db->prepare(
        "SELECT e.case_id, e.occurred_at, e.list_label_snapshot, e.free_text
         FROM case_clinical_entries e JOIN cases c ON c.tenant_id = e.tenant_id AND c.id = e.case_id
         WHERE e.tenant_id = ? AND e.entry_type = 'diagnosis' AND e.entry_kind <> 'void'
           AND e.occurred_at >= ? AND e.occurred_at < ?
           AND NOT EXISTS (SELECT 1 FROM case_clinical_entries x
                           WHERE x.tenant_id = e.tenant_id AND x.corrects_entry_id = e.id)"
        . ($stationId === null ? '' : ' AND c.station_id = ?')
    );
    $stmt->execute(array_merge([$tenantId, $period['start'], $period['end']], $stationParam));
    $diagnoses = []; $diagnosisCases = []; $freeTextOnly = 0; $unknownDiagnosis = 0;
    $diagnosesByMonth = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $label = trim((string)($row['list_label_snapshot'] ?? ''));
        if ($label === '') {
            if (trim((string)($row['free_text'] ?? '')) !== '') { $freeTextOnly++; } else { $unknownDiagnosis++; }
            $diagnosisCases[(int)$row['case_id']] = true;
            continue;
        }
        $diagnoses[$label] ??= ['label' => $label, 'entryCount' => 0, 'cases' => []];
        $diagnoses[$label]['entryCount']++;
        $diagnoses[$label]['cases'][(int)$row['case_id']] = true;
        $diagnosisCases[(int)$row['case_id']] = true;
        // Haeufigkeit ueber Zeit: unterschiedliche Faelle je Monat und
        // Diagnose (occurred_at, Europe/Berlin-Wandzeit). Derselbe Fall
        // zaehlt je Monat/Diagnose nur einmal, kann aber in mehreren
        // Monaten/Diagnosen vorkommen. Monate ohne Katalog-Diagnose
        // fehlen (keine erfundene 0).
        $month = substr((string)$row['occurred_at'], 0, 7);
        $diagnosesByMonth[$month][$label][(int)$row['case_id']] = true;
    }
    $byDiagnosis = [];
    foreach ($diagnoses as $entry) {
        $byDiagnosis[] = ['label' => $entry['label'], 'caseCount' => count($entry['cases']),
            'entryCount' => $entry['entryCount']];
    }
    usort($byDiagnosis, static fn($a, $b) => $b['caseCount'] <=> $a['caseCount'] ?: strcmp($a['label'], $b['label']));
    ksort($diagnosesByMonth);
    $diagnosisMonths = [];
    foreach ($diagnosesByMonth as $month => $labels) {
        $rows = [];
        foreach ($labels as $label => $cases) {
            $rows[] = ['label' => $label, 'caseCount' => count($cases)];
        }
        usort($rows, static fn($a, $b) => $b['caseCount'] <=> $a['caseCount'] ?: strcmp($a['label'], $b['label']));
        $diagnosisMonths[] = ['month' => $month, 'byDiagnosis' => $rows];
    }

    // Medikamente: wirksame Gabe-Ereignisse (Korrekturkette angewendet,
    // Void ausgenommen), administeredAt im Zeitraum (Europe/Berlin).
    $stmt = $db->prepare(
        'SELECT r.id, r.case_id, r.action, r.order_id, r.target_id, r.payload, r.recorded_at
         FROM case_medication_records r JOIN cases c ON c.tenant_id = r.tenant_id AND c.id = r.case_id
         WHERE r.tenant_id = ?' . ($stationId === null ? '' : ' AND c.station_id = ?') . ' ORDER BY r.id'
    );
    $stmt->execute(array_merge([$tenantId], $stationParam));
    $versionNames = []; $events = []; $ordersInPeriod = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $data = json_decode((string)$row['payload'], true);
        $data = is_array($data) ? $data : [];
        $id = (int)$row['id'];
        if ($row['action'] === 'order' || $row['action'] === 'revise') {
            $versionNames[$id] = isset($data['name']) && is_string($data['name']) ? trim($data['name']) : '';
            if ($row['action'] === 'order') {
                $recorded = hogcare_utc_timestamp_epoch((string)$row['recorded_at']);
                if ($recorded !== null) {
                    $day = (new DateTimeImmutable('@' . $recorded))->setTimezone($berlin)->format('Y-m-d');
                    if ($day >= $period['from'] && $day <= $period['to']) { $ordersInPeriod++; }
                }
            }
        } elseif ($row['action'] === 'event') {
            $events[$id] = ['versionId' => $row['target_id'] === null ? null : (int)$row['target_id'],
                'data' => $data, 'void' => false];
        } elseif ($row['action'] === 'correct' && $row['target_id'] !== null && isset($events[(int)$row['target_id']])) {
            $eventId = (int)$row['target_id'];
            $events[$eventId]['void'] = ($data['kind'] ?? null) === 'void';
            if (!$events[$eventId]['void']) { $events[$eventId]['data'] = $data; }
        }
    }
    // Zaehlersemantik: total = wirksame Gaben mit gueltigem Zeitpunkt im
    // Zeitraum = Summe(byStatus) + unknownStatus. unknownMedication ist
    // eine Teilmenge von total (Name nicht aufloesbar).
    // unknownAdministeredAt ist zeitraumunabhaengig (ohne gueltigen
    // Zeitpunkt keine Zuordnung moeglich) und nicht Teil von total.
    $byStatus = ['gegeben' => 0, 'verspaetet' => 0, 'vergessen' => 0, 'abgelehnt' => 0];
    $byMedication = []; $medicationTotal = 0;
    $unknownStatus = 0; $unknownMedication = 0; $unknownAdministeredAt = 0;
    foreach ($events as $event) {
        if ($event['void']) { continue; }
        $administeredAt = $event['data']['administeredAt'] ?? null;
        $timestamp = is_string($administeredAt) ? strtotime($administeredAt) : false;
        if ($timestamp === false) { $unknownAdministeredAt++; continue; }
        $day = (new DateTimeImmutable('@' . $timestamp))->setTimezone($berlin)->format('Y-m-d');
        if ($day < $period['from'] || $day > $period['to']) { continue; }
        $medicationTotal++;
        $status = (string)($event['data']['status'] ?? '');
        if (isset($byStatus[$status])) { $byStatus[$status]++; } else { $unknownStatus++; }
        $name = $event['versionId'] !== null ? ($versionNames[$event['versionId']] ?? '') : '';
        if ($name === '') { $unknownMedication++; continue; }
        $byMedication[$name] ??= ['name' => $name, 'eventCount' => 0, 'givenCount' => 0];
        $byMedication[$name]['eventCount']++;
        if ($status === 'gegeben' || $status === 'verspaetet') { $byMedication[$name]['givenCount']++; }
    }
    $byMedication = array_values($byMedication);
    usort($byMedication, static fn($a, $b) => $b['eventCount'] <=> $a['eventCount'] ?: strcmp($a['name'], $b['name']));

    $round = static fn(?float $v): ?float => $v === null ? null : round($v, 2);

    return [
        'tenantId' => $tenantId,
        'stationId' => $stationId,
        'station' => $station,
        'period' => ['from' => $period['from'], 'to' => $period['to'], 'timezone' => $period['timezone']],
        'admissions' => [
            'cohort' => 'intake_at_in_period',
            'total' => $admissionsTotal,
            'byMonth' => array_map(
                static fn($month, $count) => ['month' => $month, 'count' => $count],
                array_keys($byMonth), array_values($byMonth)
            ),
            'byStation' => array_values($byStation),
        ],
        'closures' => [
            'cohort' => 'closed_at_in_period',
            'total' => $closedTotal,
            'byType' => $byClosure,
            'unknown' => $unknownClosure,
            'releaseRate' => [
                'numerator' => $byClosure['auswilderung'],
                'denominator' => $knownClosure,
                'value' => $knownClosure === 0 ? null : round($byClosure['auswilderung'] / $knownClosure, 4),
            ],
        ],
        'lengthOfStayDays' => [
            'cohort' => 'closed_at_in_period',
            'closedCases' => $closedTotal,
            'calculable' => count($durations),
            'notCalculable' => $notCalculable,
            'mean' => $round($durations === [] ? null : array_sum($durations) / count($durations)),
            'median' => $round(hogcare_statistics_median($durations)),
            'min' => $round($durations === [] ? null : min($durations)),
            'max' => $round($durations === [] ? null : max($durations)),
        ],
        'diagnoses' => [
            'cohort' => 'effective_diagnosis_occurred_at_in_period',
            'status' => 'available',
            'casesWithDiagnosis' => count($diagnosisCases),
            'byDiagnosis' => $byDiagnosis,
            'byMonthCounting' => 'distinct_cases_per_month_and_diagnosis',
            'byMonthNote' => 'Unterschiedliche Fälle je Monat und Diagnose '
                . '(wirksame Diagnose, occurred_at Europe/Berlin); derselbe Fall '
                . 'zählt je Monat und Diagnose nur einmal und kann in mehreren '
                . 'Monaten/Diagnosen vorkommen. Monate ohne Katalog-Diagnose fehlen.',
            'byMonth' => $diagnosisMonths,
            'freeTextOnlyEntries' => $freeTextOnly,
            'unknownEntries' => $unknownDiagnosis,
        ],
        'medications' => [
            'cohort' => 'effective_administration_administered_at_in_period',
            'status' => 'available',
            'ordersCreatedInPeriod' => $ordersInPeriod,
            'administrations' => [
                'total' => $medicationTotal,
                'byStatus' => $byStatus,
                'byMedication' => $byMedication,
                'unknownStatus' => $unknownStatus,
                'unknownMedication' => $unknownMedication,
                'unknownAdministeredAt' => $unknownAdministeredAt,
            ],
        ],
        'costs' => [
            'status' => 'not_captured',
            'value' => null,
            'currency' => null,
            'note' => 'Kosten werden noch nicht erfasst.',
        ],
    ];
}
