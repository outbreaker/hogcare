<?php
declare(strict_types=1);
require_once __DIR__ . '/permissions-lib.php';

/**
 * Fütterungsplan eines Falls (Issue #26): append-only Kette wie der
 * Verlauf (#25), eigene Tabelle case_feeding_plans (Migration 025).
 * Der Plan ist die Vorgabe durch Stationspersonal (Standard/
 * individuell, Futterart/Menge/Wasser/Zeiten); die tatsächliche
 * Fütterung dokumentiert der Verlauf. Keine Therapie-/Fütterungs-
 * empfehlung, keine Warnschwellen, keine Berechnungen.
 *
 * Fallzugriff ausschliesslich ueber hogcare_case_access()
 * (case-assignments-lib.php): Paeppler nur zugeordnete Faelle, sonst
 * 404 ohne Existenzinfo. Labor allein bekommt nie einen Plan, auch
 * nicht mit fehlerhaftem Praedikat; Labor+Stationspersonal wirkt
 * ueber die Zusatzrolle. Schreiben/Korrigieren nur Admin/
 * Stationsleitung/Stationspersonal, Paeppler/Tierarzt nur lesen
 * (Schreibversuch mit Fallzugriff = 403, ohne = 404).
 * Keine Finder-Daten: diese Datei liest case_finder_details nie.
 */

const HOGCARE_FEEDING_PLAN_KINDS = ['normal', 'correction', 'void'];
const HOGCARE_FEEDING_PLAN_TYPES = ['standard', 'individual'];
const HOGCARE_FEEDING_PLAN_UNITS = ['g', 'ml', 'stueck'];
const HOGCARE_FEEDING_PLAN_READ_ROLES = [
    'admin', 'stationsleitung', 'stationspersonal',
    'innenpaeppler', 'aussenpaeppler', 'tierarzt',
];
const HOGCARE_FEEDING_PLAN_WRITE_ROLES = ['admin', 'stationsleitung', 'stationspersonal'];

/** @return array{0: array<string,string>, 1: array<string,mixed>} */
function hogcare_feeding_plan_validate(array $data): array {
    $errors = [];
    $values = [];
    $allowed = ['tenantId', 'caseId', 'entryKind', 'planKind', 'foodText',
        'amountValue', 'amountUnit', 'waterText', 'scheduleText', 'note',
        'correctsEntryId', 'correctionReason', 'idempotencyKey'];
    foreach (array_keys($data) as $key) {
        if (!in_array($key, $allowed, true)) {
            $errors[(string)$key] = 'Unbekanntes Feld.';
        }
    }
    $kind = $data['entryKind'] ?? 'normal';
    if (!is_string($kind) || !in_array($kind, HOGCARE_FEEDING_PLAN_KINDS, true)) {
        $errors['entryKind'] = 'Bitte eine gültige Eintragsart wählen.';
        $kind = 'normal';
    }
    $values['entryKind'] = $kind;

    $text = static function (string $key, int $max, string $label) use ($data, &$errors, &$values): void {
        $raw = $data[$key] ?? null;
        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            $values[$key] = null;
            return;
        }
        if (!is_string($raw) || mb_strlen(trim($raw)) > $max) {
            $errors[$key] = $label . ' ist ungültig (höchstens ' . $max . ' Zeichen).';
            $values[$key] = null;
            return;
        }
        $values[$key] = trim($raw);
    };
    $text('foodText', 255, 'Futterart');
    $text('waterText', 255, 'Wasser');
    $text('scheduleText', 255, 'Zeiten/Häufigkeit');
    $text('note', 2000, 'Notiz');
    $text('correctionReason', 500, 'Korrekturgrund');

    $planKind = $data['planKind'] ?? null;
    $values['planKind'] = null;
    if ($planKind !== null && $planKind !== '') {
        if (is_string($planKind) && in_array($planKind, HOGCARE_FEEDING_PLAN_TYPES, true)) {
            $values['planKind'] = $planKind;
        } else {
            $errors['planKind'] = 'Bitte Standard oder Individuell wählen.';
        }
    }

    // Menge mit Dezimalkomma: "1,5" ist 1.5, nie 15 (AGENTS.md).
    $amount = $data['amountValue'] ?? null;
    $values['amountValue'] = null;
    if ($amount !== null && $amount !== '') {
        $amountText = is_int($amount) || is_float($amount)
            ? rtrim(rtrim(number_format((float)$amount, 3, '.', ''), '0'), '.')
            : (is_string($amount) ? trim($amount) : '');
        if (preg_match('/^\d{1,7}([.,]\d{1,3})?$/', $amountText)
            && (float)str_replace(',', '.', $amountText) > 0
            && (float)str_replace(',', '.', $amountText) <= 100000) {
            $values['amountValue'] = number_format(
                (float)str_replace(',', '.', $amountText), 3, '.', '');
        } else {
            $errors['amountValue'] = 'Menge ist ungültig (z. B. 12,5).';
        }
    }
    $unit = $data['amountUnit'] ?? null;
    $values['amountUnit'] = null;
    if ($unit !== null && $unit !== '') {
        if (is_string($unit) && in_array($unit, HOGCARE_FEEDING_PLAN_UNITS, true)) {
            $values['amountUnit'] = $unit;
        } else {
            $errors['amountUnit'] = 'Einheit ist ungültig.';
        }
    }

    $corrects = $data['correctsEntryId'] ?? null;
    $values['correctsEntryId'] = null;
    if ($corrects !== null && $corrects !== '') {
        if ((is_int($corrects) && $corrects > 0)
            || (is_string($corrects) && preg_match('/^\d+$/', $corrects) && (int)$corrects > 0)) {
            $values['correctsEntryId'] = (int)$corrects;
        } else {
            $errors['correctsEntryId'] = 'Zu korrigierender Eintrag ist ungültig.';
        }
    }
    $key = $data['idempotencyKey'] ?? null;
    $values['idempotencyKey'] = null;
    if (is_string($key) && preg_match('/^[A-Za-z0-9_-]{8,128}$/', $key)) {
        $values['idempotencyKey'] = $key;
    } else {
        $errors['idempotencyKey'] = 'Die Anfrage ist ungültig. Bitte laden Sie die Seite neu.';
    }

    if ($kind === 'normal') {
        if ($values['correctsEntryId'] !== null || $values['correctionReason'] !== null) {
            $errors['entryKind'] = 'Ein normaler Eintrag darf keine Korrekturangaben enthalten.';
        }
    } else {
        if ($values['correctsEntryId'] === null && !isset($errors['correctsEntryId'])) {
            $errors['correctsEntryId'] = 'Bitte den zu korrigierenden Eintrag wählen.';
        }
        if ($values['correctionReason'] === null && !isset($errors['correctionReason'])) {
            $errors['correctionReason'] = 'Bitte einen Grund für die Korrektur angeben.';
        }
    }
    if ($kind === 'void') {
        foreach (['planKind', 'foodText', 'amountValue', 'amountUnit',
                  'waterText', 'scheduleText', 'note'] as $field) {
            if ($values[$field] !== null) {
                $errors[$field] = 'Ein Ungültig-Eintrag darf keine Werte enthalten.';
            }
        }
    } else {
        if ($values['planKind'] === null && !isset($errors['planKind'])) {
            $errors['planKind'] = 'Bitte Standard oder Individuell wählen.';
        }
        if ($values['foodText'] === null && !isset($errors['foodText'])) {
            $errors['foodText'] = 'Bitte die Futterart angeben.';
        }
        if (($values['amountValue'] === null) !== ($values['amountUnit'] === null)
            && !isset($errors['amountValue']) && !isset($errors['amountUnit'])) {
            $errors['amountValue'] = 'Menge und Einheit bitte gemeinsam angeben.';
        }
    }
    return [$errors, $values];
}

/**
 * Zugriffskontext ueber das A-Praedikat, fail-closed.
 * @return ?array{access:array, canWrite:bool, active:bool}
 */
function hogcare_feeding_plan_access(
    PDO $db, int $tenantId, array $membership, int $caseId
): ?array {
    $roles = array_values(array_filter((array)($membership['roles'] ?? []), 'is_string'));
    if (array_intersect($roles, HOGCARE_FEEDING_PLAN_READ_ROLES) === []) {
        return null; // Labor allein / keine bekannte Rolle: nie Plan.
    }
    if (!function_exists('hogcare_case_access')) {
        return null;
    }
    $access = hogcare_case_access($db, $tenantId, (int)($membership['id'] ?? 0), $roles, $caseId);
    if (!is_array($access)) {
        return null;
    }
    return [
        'access' => $access,
        'canWrite' => array_intersect($roles, HOGCARE_FEEDING_PLAN_WRITE_ROLES) !== [],
        'active' => (($access['case']['status'] ?? 'aktiv') === 'aktiv'),
    ];
}

function hogcare_feeding_plan_dto(array $row): array {
    $supersededBy = isset($row['superseded_by_id']) && $row['superseded_by_id'] !== null
        ? (int)$row['superseded_by_id'] : null;
    return [
        'id' => (int)$row['id'],
        'caseId' => (int)$row['case_id'],
        'entryKind' => (string)$row['entry_kind'],
        'planKind' => $row['plan_kind'] !== null ? (string)$row['plan_kind'] : null,
        'foodText' => $row['food_text'] !== null ? (string)$row['food_text'] : null,
        'amountValue' => $row['amount_value'] !== null
            ? number_format((float)$row['amount_value'], 3, '.', '') : null,
        'amountUnit' => $row['amount_unit'] !== null ? (string)$row['amount_unit'] : null,
        'waterText' => $row['water_text'] !== null ? (string)$row['water_text'] : null,
        'scheduleText' => $row['schedule_text'] !== null ? (string)$row['schedule_text'] : null,
        'note' => $row['note'] !== null ? (string)$row['note'] : null,
        'correctsEntryId' => $row['corrects_entry_id'] !== null ? (int)$row['corrects_entry_id'] : null,
        'correctionReason' => $row['correction_reason'] !== null ? (string)$row['correction_reason'] : null,
        'authorMembershipId' => (int)$row['author_membership_id'],
        'authorDisplayName' => isset($row['author_display_name']) ? (string)$row['author_display_name'] : null,
        'recordedAt' => str_replace(' ', 'T', (string)$row['recorded_at']),
        'supersededById' => $supersededBy,
        'isHead' => $supersededBy === null,
        'isEffective' => $supersededBy === null && (string)$row['entry_kind'] !== 'void',
    ];
}

function hogcare_feeding_plan_fetch(PDO $db, int $tenantId, int $entryId): ?array {
    $stmt = $db->prepare(
        'SELECT e.*, COALESCE(m.offboard_label, u.display_name) AS author_display_name,
                (SELECT x.id FROM case_feeding_plans x
                  WHERE x.tenant_id = e.tenant_id AND x.corrects_entry_id = e.id
                  LIMIT 1) AS superseded_by_id
         FROM case_feeding_plans e
         JOIN tenant_memberships m ON m.tenant_id = e.tenant_id AND m.id = e.author_membership_id
         JOIN users u ON u.id = m.user_id
         WHERE e.tenant_id = ? AND e.id = ? LIMIT 1'
    );
    $stmt->execute([$tenantId, $entryId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? hogcare_feeding_plan_dto($row) : null;
}

/** Wirksamer Plan eines Falls (Kettenkopf, nicht void) oder null. */
function hogcare_feeding_plan_effective(PDO $db, int $tenantId, int $caseId): ?array {
    $stmt = $db->prepare(
        'SELECT e.id FROM case_feeding_plans e
         WHERE e.tenant_id = ? AND e.case_id = ? AND e.entry_kind <> \'void\'
           AND NOT EXISTS (SELECT 1 FROM case_feeding_plans x
                           WHERE x.tenant_id = e.tenant_id AND x.corrects_entry_id = e.id)
         ORDER BY e.id DESC LIMIT 1'
    );
    $stmt->execute([$tenantId, $caseId]);
    $id = $stmt->fetchColumn();
    return $id === false ? null : hogcare_feeding_plan_fetch($db, $tenantId, (int)$id);
}

/**
 * Plan eines Falls lesen: Kette plus wirksamer Plan.
 * @throws DomainException 'case_not_found' (404)
 */
function hogcare_feeding_plan_list(PDO $db, int $tenantId, array $membership, int $caseId): array {
    $context = hogcare_feeding_plan_access($db, $tenantId, $membership, $caseId);
    if ($context === null) {
        throw new DomainException('case_not_found');
    }
    $stmt = $db->prepare(
        'SELECT e.*, COALESCE(m.offboard_label, u.display_name) AS author_display_name,
                (SELECT x.id FROM case_feeding_plans x
                  WHERE x.tenant_id = e.tenant_id AND x.corrects_entry_id = e.id
                  LIMIT 1) AS superseded_by_id
         FROM case_feeding_plans e
         JOIN tenant_memberships m ON m.tenant_id = e.tenant_id AND m.id = e.author_membership_id
         JOIN users u ON u.id = m.user_id
         WHERE e.tenant_id = ? AND e.case_id = ?
         ORDER BY e.id DESC LIMIT 200'
    );
    $stmt->execute([$tenantId, $caseId]);
    $entries = array_map('hogcare_feeding_plan_dto', $stmt->fetchAll(PDO::FETCH_ASSOC));
    $effective = null;
    foreach ($entries as $entry) {
        if ($entry['isEffective']) { $effective = $entry; break; }
    }
    return [
        'entries' => $entries,
        'effectivePlan' => $effective,
        'canWrite' => $context['canWrite'] && $context['active'],
        'closed' => !$context['active'],
    ];
}

/**
 * Uebersicht fuer die Tagesliste: wirksamer Plan und letztes
 * wirksames Gewicht je zugaenglichem aktivem Fall. Nur Faelle mit
 * Zugriff (Station alle, Paeppler zugeordnete), keine Finder-Daten.
 */
function hogcare_feeding_plan_overview(PDO $db, int $tenantId, array $membership): array {
    $roles = array_values(array_filter((array)($membership['roles'] ?? []), 'is_string'));
    if (array_intersect($roles, HOGCARE_FEEDING_PLAN_READ_ROLES) === []) {
        return [];
    }
    $canViewAll = hogcare_cases_roles_can($roles, 'cases.view_all');
    $canViewAssigned = hogcare_cases_roles_can($roles, 'cases.view_assigned');
    if (!$canViewAll && !$canViewAssigned) {
        return [];
    }
    $sql = 'SELECT c.id, c.case_number, s.name AS station_name
            FROM cases c
            JOIN stations s ON s.tenant_id = c.tenant_id AND s.id = c.station_id
            WHERE c.tenant_id = ? AND c.status = \'aktiv\'';
    $params = [$tenantId];
    if (!$canViewAll) {
        $sql .= ' AND EXISTS (SELECT 1 FROM case_assignments a
                    WHERE a.tenant_id = c.tenant_id AND a.case_id = c.id
                      AND a.membership_id = ? AND a.ended_at IS NULL)';
        $params[] = (int)($membership['id'] ?? 0);
    }
    $sql .= ' ORDER BY c.case_number LIMIT 200';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $cases = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if ($cases === []) {
        return [];
    }
    $caseIds = array_map(static fn($row) => (int)$row['id'], $cases);
    $in = implode(',', array_fill(0, count($caseIds), '?'));

    // Wirksame Plaene aller sichtbaren Faelle in einer Abfrage.
    $stmt = $db->prepare(
        "SELECT e.*, COALESCE(m.offboard_label, u.display_name) AS author_display_name,
                NULL AS superseded_by_id
         FROM case_feeding_plans e
         JOIN tenant_memberships m ON m.tenant_id = e.tenant_id AND m.id = e.author_membership_id
         JOIN users u ON u.id = m.user_id
         WHERE e.tenant_id = ? AND e.case_id IN ($in) AND e.entry_kind <> 'void'
           AND NOT EXISTS (SELECT 1 FROM case_feeding_plans x
                           WHERE x.tenant_id = e.tenant_id AND x.corrects_entry_id = e.id)
         ORDER BY e.id DESC"
    );
    $stmt->execute(array_merge([$tenantId], $caseIds));
    $plans = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $plans[(int)$row['case_id']] ??= hogcare_feeding_plan_dto($row);
    }

    // Letztes wirksames Gewicht je Fall (Kettenkopf, nicht void).
    $stmt = $db->prepare(
        "SELECT e.case_id, e.weight_grams, e.occurred_at
         FROM case_history_entries e
         WHERE e.tenant_id = ? AND e.case_id IN ($in)
           AND e.entry_type = 'weight' AND e.entry_kind <> 'void'
           AND NOT EXISTS (SELECT 1 FROM case_history_entries x
                           WHERE x.tenant_id = e.tenant_id AND x.corrects_entry_id = e.id)
         ORDER BY e.occurred_at DESC, e.id DESC"
    );
    $stmt->execute(array_merge([$tenantId], $caseIds));
    $weights = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $weights[(int)$row['case_id']] ??= [
            'weightGrams' => (int)$row['weight_grams'],
            'occurredAt' => str_replace(' ', 'T', (string)$row['occurred_at']),
        ];
    }

    return array_map(static fn($row) => [
        'caseId' => (int)$row['id'],
        'caseNumber' => (string)$row['case_number'],
        'stationName' => (string)$row['station_name'],
        'effectivePlan' => $plans[(int)$row['id']] ?? null,
        'latestWeight' => $weights[(int)$row['id']] ?? null,
    ], $cases);
}

function hogcare_feeding_plan_replay_matches(array $existing, int $caseId, int $membershipId, array $values): bool {
    $text = static fn($v): ?string => $v === null ? null : (string)$v;
    $amount = $existing['amount_value'] === null ? null
        : number_format((float)$existing['amount_value'], 3, '.', '');
    return (int)$existing['case_id'] === $caseId
        && (int)$existing['author_membership_id'] === $membershipId
        && (string)$existing['entry_kind'] === $values['entryKind']
        && $text($existing['plan_kind']) === $text($values['planKind'])
        && $text($existing['food_text']) === $text($values['foodText'])
        && $amount === $values['amountValue']
        && $text($existing['amount_unit']) === $text($values['amountUnit'])
        && $text($existing['water_text']) === $text($values['waterText'])
        && $text($existing['schedule_text']) === $text($values['scheduleText'])
        && $text($existing['note']) === $text($values['note'])
        && ($existing['corrects_entry_id'] === null ? null : (int)$existing['corrects_entry_id']) === $values['correctsEntryId']
        && $text($existing['correction_reason']) === $text($values['correctionReason']);
}

/**
 * Planeintrag anlegen (normal/Korrektur/void), Transaktion mit Audit.
 * @return array{entry: array, replayed: bool}
 * @throws DomainException 'case_not_found'|'feeding_plan_not_found' (404)
 * @throws RuntimeException 'feeding_plan_forbidden' (403) |
 *         'case_closed'|'feeding_plan_conflict'|'idempotency_conflict' (409)
 */
function hogcare_feeding_plan_create(
    PDO $db, int $tenantId, array $membership, int $caseId, array $values,
    ?callable $audit = null
): array {
    $membershipId = (int)$membership['id'];
    $db->beginTransaction();
    try {
        $actor = hogcare_write_actor($db, $tenantId, $membershipId, $membership['userId'] ?? null);
        if ($actor === null) {
            throw new RuntimeException('feeding_plan_forbidden');
        }
        // Fallzeile sperren, Zugriff erst danach pruefen (wie Verlauf):
        // parallele Uebergabe/Abschluss laesst keine veraltete
        // Berechtigung durch.
        $lock = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $stmt = $db->prepare('SELECT id FROM cases WHERE tenant_id = ? AND id = ? LIMIT 1' . $lock);
        $stmt->execute([$tenantId, $caseId]);
        if (!$stmt->fetch()) {
            throw new DomainException('case_not_found');
        }
        $context = hogcare_feeding_plan_access($db, $tenantId, $actor, $caseId);
        if ($context === null) {
            throw new DomainException('case_not_found');
        }
        // Idempotenz vor Rechte-/Kopfpruefung: Replay der eigenen
        // Korrektur zeigt selbst auf das Ziel.
        $stmt = $db->prepare(
            'SELECT * FROM case_feeding_plans WHERE tenant_id = ? AND idempotency_key = ? LIMIT 1'
        );
        $stmt->execute([$tenantId, $values['idempotencyKey']]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            if (!hogcare_feeding_plan_replay_matches($existing, $caseId, $membershipId, $values)) {
                throw new RuntimeException('idempotency_conflict');
            }
            $entry = hogcare_feeding_plan_fetch($db, $tenantId, (int)$existing['id']);
            $db->commit();
            return ['entry' => $entry, 'replayed' => true];
        }
        if (!$context['canWrite']) {
            throw new RuntimeException('feeding_plan_forbidden');
        }
        if (!$context['active']) {
            throw new RuntimeException('case_closed');
        }
        if ($values['entryKind'] === 'normal') {
            // Ein wirksamer Plan wird korrigiert, nicht ersetzt:
            // sonst gaebe es zwei konkurrierende Vorgaben.
            if (hogcare_feeding_plan_effective($db, $tenantId, $caseId) !== null) {
                throw new RuntimeException('feeding_plan_conflict');
            }
        } else {
            $stmt = $db->prepare(
                'SELECT * FROM case_feeding_plans
                 WHERE tenant_id = ? AND case_id = ? AND id = ? LIMIT 1' . $lock
            );
            $stmt->execute([$tenantId, $caseId, $values['correctsEntryId']]);
            $target = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$target) {
                throw new DomainException('feeding_plan_not_found');
            }
            if ($values['entryKind'] === 'void' && (string)$target['entry_kind'] === 'void') {
                throw new RuntimeException('feeding_plan_conflict');
            }
            $stmt = $db->prepare(
                'SELECT id FROM case_feeding_plans
                 WHERE tenant_id = ? AND corrects_entry_id = ? LIMIT 1'
            );
            $stmt->execute([$tenantId, $values['correctsEntryId']]);
            if ($stmt->fetch()) {
                throw new RuntimeException('feeding_plan_conflict');
            }
        }
        $db->prepare(
            'INSERT INTO case_feeding_plans
                (tenant_id, case_id, entry_kind, corrects_entry_id, plan_kind,
                 food_text, amount_value, amount_unit, water_text, schedule_text,
                 note, correction_reason, author_membership_id, idempotency_key)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $tenantId, $caseId, $values['entryKind'], $values['correctsEntryId'],
            $values['planKind'], $values['foodText'], $values['amountValue'],
            $values['amountUnit'], $values['waterText'], $values['scheduleText'],
            $values['note'], $values['correctionReason'], $membershipId,
            $values['idempotencyKey'],
        ]);
        $entryId = (int)$db->lastInsertId();
        // Audit in derselben Transaktion, nur Codes/IDs, keine Freitexte.
        // Fail-closed: ohne Audit-Mechanismus wird nichts gespeichert.
        $audit ??= function_exists('hogcare_audit_log') ? 'hogcare_audit_log' : null;
        if ($audit === null) {
            throw new RuntimeException('feeding_plan_audit_unavailable');
        }
        $audit($db, $tenantId, isset($actor['userId']) ? (int)$actor['userId'] : null,
            'case_feeding_plan.' . $values['entryKind'], 'case_feeding_plan', $entryId,
            ['kind' => $values['planKind'] ?? 'void', 'case_id' => $caseId,
             'corrects_id' => $values['correctsEntryId']]);
        $entry = hogcare_feeding_plan_fetch($db, $tenantId, $entryId);
        $db->commit();
        return ['entry' => $entry, 'replayed' => false];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $isUnique = $e instanceof PDOException
            && ((string)$e->getCode() === '23000' || (int)($e->errorInfo[1] ?? 0) === 1062);
        if ($isUnique) {
            // Paralleler Doppel-Submit/Korrektur-Race: Replay erkennen.
            $stmt = $db->prepare(
                'SELECT * FROM case_feeding_plans WHERE tenant_id = ? AND idempotency_key = ? LIMIT 1'
            );
            $stmt->execute([$tenantId, $values['idempotencyKey']]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($existing && hogcare_feeding_plan_replay_matches($existing, $caseId, $membershipId, $values)) {
                return ['entry' => hogcare_feeding_plan_fetch($db, $tenantId, (int)$existing['id']),
                    'replayed' => true];
            }
            throw new RuntimeException(
                $existing ? 'idempotency_conflict' : 'feeding_plan_conflict', 0, $e);
        }
        throw $e;
    }
}
