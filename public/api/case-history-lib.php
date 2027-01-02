<?php
declare(strict_types=1);
require_once __DIR__ . '/permissions-lib.php';

/**
 * Verlauf eines Falls (Issue #25, Korrektur-Ausschnitt aus #20):
 * Gewicht, Fuetterung, Beobachtung, Urin, Kot als append-only Kette.
 * Korrektur/Ungueltig ist ein neuer Eintrag auf dem Kettenkopf, das
 * Original wird nie geaendert. Vertrag: docs/verlauf-vertrag.md.
 *
 * Fallzugriff kommt AUSSCHLIESSLICH ueber das A-Praedikat
 * hogcare_case_access() aus case-assignments-lib.php (#97); der
 * Adapter unten bildet es auf phase/canRead/canWrite/canCorrectOwn/
 * canCorrectAny ab. null = Fall nicht gefunden / kein Zugriff (404,
 * keine Existenzinfo). Fehlt das Praedikat, ist alles fail-closed
 * 404. Labor allein bekommt nie Verlauf, auch wenn ein Praedikat
 * fehlerhaft Zugriff gaebe (Verteidigung in der Tiefe).
 * Keine Finder-Daten: diese Datei liest case_finder_details nie.
 */

const HOGCARE_HISTORY_TYPES = ['weight', 'feeding', 'observation', 'urine', 'feces', 'cleaning'];
const HOGCARE_HISTORY_KINDS = ['normal', 'correction', 'void'];
const HOGCARE_HISTORY_UNITS = ['g', 'ml', 'stueck'];
const HOGCARE_HISTORY_EXCRETION = ['normal', 'auffaellig', 'keine'];
// Rollen, die ueberhaupt Verlauf sehen duerfen. Labor fehlt bewusst;
// Labor+Stationspersonal wirkt ueber die Zusatzrolle (Rollen-Union).
const HOGCARE_HISTORY_ROLES = [
    'admin', 'stationsleitung', 'stationspersonal',
    'innenpaeppler', 'aussenpaeppler', 'tierarzt',
];

/** @return array{0: array<string,string>, 1: array<string,mixed>} */
function hogcare_history_validate(array $data, ?DateTimeImmutable $nowBerlin = null): array {
    $errors = [];
    $values = [];
    $allowed = ['tenantId', 'caseId', 'entryType', 'entryKind', 'occurredAt',
        'weightGrams', 'foodText', 'amountValue', 'amountUnit',
        'excretionStatus', 'note', 'correctsEntryId', 'correctionReason',
        'idempotencyKey'];
    foreach (array_keys($data) as $key) {
        if (!in_array($key, $allowed, true)) {
            $errors[(string)$key] = 'Unbekanntes Feld.';
        }
    }
    $type = $data['entryType'] ?? null;
    if (!is_string($type) || !in_array($type, HOGCARE_HISTORY_TYPES, true)) {
        $errors['entryType'] = 'Bitte eine gültige Eintragsart wählen.';
        $type = null;
    }
    $values['entryType'] = $type;
    $kind = $data['entryKind'] ?? 'normal';
    if (!is_string($kind) || !in_array($kind, HOGCARE_HISTORY_KINDS, true)) {
        $errors['entryKind'] = 'Bitte eine gültige Eintragsart wählen.';
        $kind = 'normal';
    }
    $values['entryKind'] = $kind;

    // occurredAt: lokale Wandzeit Europe/Berlin (wie intake_at in #22),
    // Rueckdatierung erlaubt, Zukunft nur mit 15 Minuten Toleranz.
    $nowBerlin ??= new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin'));
    $occurred = $data['occurredAt'] ?? null;
    $values['occurredAt'] = null;
    if ($occurred === null || $occurred === '') {
        if ($kind !== 'void') {
            $errors['occurredAt'] = 'Datum/Uhrzeit ist ein Pflichtfeld.';
        }
    } elseif (!is_string($occurred)
        || !preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?$/', trim($occurred), $m)
        || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])
        || (int)$m[4] > 23 || (int)$m[5] > 59 || (int)($m[6] ?? 0) > 59
        || (int)$m[1] < 2000 || (int)$m[1] > 2100) {
        $errors['occurredAt'] = 'Datum/Uhrzeit ist ungültig.';
    } else {
        $normalized = sprintf('%s-%s-%s %s:%s:%02d', $m[1], $m[2], $m[3], $m[4], $m[5], (int)($m[6] ?? 0));
        $when = new DateTimeImmutable($normalized, new DateTimeZone('Europe/Berlin'));
        if ($when > $nowBerlin->modify('+15 minutes')) {
            $errors['occurredAt'] = 'Datum/Uhrzeit darf nicht in der Zukunft liegen.';
        } else {
            $values['occurredAt'] = $normalized;
        }
    }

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
    $text('foodText', 255, 'Futter');
    $text('note', 2000, 'Notiz');
    $text('correctionReason', 500, 'Korrekturgrund');

    $weight = $data['weightGrams'] ?? null;
    $values['weightGrams'] = null;
    if ($weight !== null && $weight !== '') {
        if ((is_int($weight) || (is_string($weight) && preg_match('/^\d+$/', trim($weight))))
            && (int)$weight >= 1 && (int)$weight <= 100000) {
            $values['weightGrams'] = (int)$weight;
        } else {
            $errors['weightGrams'] = 'Gewicht muss eine ganze Zahl in Gramm sein.';
        }
    }

    // Menge mit Dezimalkomma: "1,5" ist 1.5, nie 15 (AGENTS.md).
    $amount = $data['amountValue'] ?? null;
    $values['amountValue'] = null;
    if ($amount !== null && $amount !== '') {
        $amountText = is_int($amount) || is_float($amount)
            ? rtrim(rtrim(number_format((float)$amount, 3, '.', ''), '0'), '.')
            : (is_string($amount) ? trim($amount) : '');
        if (preg_match('/^\d{1,7}([.,]\d{1,3})?$/', $amountText)) {
            $normalizedAmount = str_replace(',', '.', $amountText);
            if ((float)$normalizedAmount > 0 && (float)$normalizedAmount <= 100000) {
                $values['amountValue'] = number_format((float)$normalizedAmount, 3, '.', '');
            } else {
                $errors['amountValue'] = 'Menge ist ungültig.';
            }
        } else {
            $errors['amountValue'] = 'Menge ist ungültig (z. B. 12,5).';
        }
    }
    $unit = $data['amountUnit'] ?? null;
    $values['amountUnit'] = null;
    if ($unit !== null && $unit !== '') {
        if (is_string($unit) && in_array($unit, HOGCARE_HISTORY_UNITS, true)) {
            $values['amountUnit'] = $unit;
        } else {
            $errors['amountUnit'] = 'Einheit ist ungültig.';
        }
    }
    $excretion = $data['excretionStatus'] ?? null;
    $values['excretionStatus'] = null;
    if ($excretion !== null && $excretion !== '') {
        if (is_string($excretion) && in_array($excretion, HOGCARE_HISTORY_EXCRETION, true)) {
            $values['excretionStatus'] = $excretion;
        } else {
            $errors['excretionStatus'] = 'Angabe ist ungültig.';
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
        if ($values['correctsEntryId'] === null) {
            $errors['correctsEntryId'] = 'Bitte den zu korrigierenden Eintrag wählen.';
        }
        if ($values['correctionReason'] === null && !isset($errors['correctionReason'])) {
            $errors['correctionReason'] = 'Bitte einen Grund für die Korrektur angeben.';
        }
    }

    // Strikte Payload je Typ: Fremdfelder sind ein Fehler, kein
    // stilles Ignorieren (sonst landen z. B. Gewichte in Notizen).
    if ($type !== null && $kind !== 'void') {
        $payload = [
            'weightGrams' => $values['weightGrams'],
            'foodText' => $values['foodText'],
            'amountValue' => $values['amountValue'],
            'amountUnit' => $values['amountUnit'],
            'excretionStatus' => $values['excretionStatus'],
            'note' => $values['note'],
        ];
        $allowedPayload = match ($type) {
            'weight' => ['weightGrams', 'note'],
            'feeding' => ['foodText', 'amountValue', 'amountUnit', 'note'],
            'observation', 'cleaning' => ['note'],
            default => ['excretionStatus', 'note'],
        };
        foreach ($payload as $field => $value) {
            if ($value !== null && !in_array($field, $allowedPayload, true)) {
                $errors[$field] = 'Dieses Feld gehört nicht zu dieser Eintragsart.';
            }
        }
        if ($type === 'weight' && $values['weightGrams'] === null && !isset($errors['weightGrams'])) {
            $errors['weightGrams'] = 'Gewicht ist ein Pflichtfeld.';
        }
        if ($type === 'feeding') {
            if ($values['foodText'] === null && !isset($errors['foodText'])) {
                $errors['foodText'] = 'Bitte angeben, was gefüttert wurde.';
            }
            if (($values['amountValue'] === null) !== ($values['amountUnit'] === null)
                && !isset($errors['amountValue']) && !isset($errors['amountUnit'])) {
                $errors['amountValue'] = 'Menge und Einheit bitte gemeinsam angeben.';
            }
        }
        if ($type === 'observation' && $values['note'] === null && !isset($errors['note'])) {
            $errors['note'] = 'Beobachtung ist ein Pflichtfeld.';
        }
        if (($type === 'urine' || $type === 'feces')
            && $values['excretionStatus'] === null && !isset($errors['excretionStatus'])) {
            $errors['excretionStatus'] = 'Bitte eine Angabe wählen.';
        }
    }
    if ($kind === 'void') {
        foreach (['weightGrams', 'foodText', 'amountValue', 'amountUnit', 'excretionStatus', 'note'] as $field) {
            if ($values[$field] !== null) {
                $errors[$field] = 'Ein Ungültig-Eintrag darf keine Werte enthalten.';
            }
        }
    }
    return [$errors, $values];
}

/**
 * Adapter auf das A-Praedikat hogcare_case_access (#97). Fehlt die
 * Funktion, bleibt der Verlauf fail-closed. Schreiben nur bei
 * aktivem Fall und Zuweisung oder Stations-/Tierarzt-Rolle,
 * Fremdkorrektur nur Station.
 */
function hogcare_history_case_predicate(
    PDO $db, int $tenantId, array $membership, int $caseId, string $action
): ?array {
    if (!function_exists('hogcare_case_access')) {
        return null;
    }
    $roles = array_values(array_filter((array)($membership['roles'] ?? []), 'is_string'));
    $access = hogcare_case_access($db, $tenantId, (int)($membership['id'] ?? 0), $roles, $caseId);
    if (!is_array($access)) {
        return null;
    }
    $station = array_intersect($roles, ['admin', 'stationsleitung', 'stationspersonal']) !== [];
    $active = (($access['case']['status'] ?? 'aktiv') === 'aktiv');
    // Fachrolle/Zuweisung und Matrix-Recht muessen zusammenkommen
    // (#259): Station/Zugewiesene brauchen care.document (Standard
    // fuer Stationsrollen und Paeppler), Tierarzt vet.document.
    $canDocument = false;
    $canVetDocument = false;
    foreach ($roles as $role) {
        $canDocument = $canDocument || hogcare_role_can($role, 'care.document');
        $canVetDocument = $canVetDocument || hogcare_role_can($role, 'vet.document');
    }
    $canWrite = $active && (
        ($station && $canDocument)
        || (in_array('tierarzt', $roles, true) && $canVetDocument)
        || (!empty($access['isAssigned']) && $canDocument)
    );
    return [
        'phase' => $access['assignment']['phase'] ?? ($station ? 'station' : null),
        'canRead' => true,
        'canWrite' => $canWrite,
        'canCorrectOwn' => $canWrite,
        'canCorrectAny' => $active && $station && $canDocument,
    ];
}

/**
 * Zugriffskontext ueber das A-Praedikat, normalisiert und fail-closed.
 * $membership: array{id:int, userId:int, roles:list<string>}
 */
function hogcare_history_access(
    PDO $db, int $tenantId, array $membership, int $caseId, string $action,
    ?callable $predicate = null
): ?array {
    $roles = array_values(array_filter((array)($membership['roles'] ?? []), 'is_string'));
    if (array_intersect($roles, HOGCARE_HISTORY_ROLES) === []) {
        return null; // Labor allein / keine bekannte Rolle: nie Verlauf.
    }
    $predicate ??= function_exists('hogcare_case_access_context')
        ? 'hogcare_case_access_context'
        : (function_exists('hogcare_case_access') ? 'hogcare_history_case_predicate' : null);
    if ($predicate === null) {
        return null; // Strang A noch nicht da: fail-closed statt Eigenlogik.
    }
    $context = $predicate($db, $tenantId, $membership, $caseId, $action);
    if (!is_array($context) || empty($context['canRead'])) {
        return null;
    }
    $phase = $context['phase'] ?? null;
    return [
        'phase' => is_string($phase) && preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $phase) ? $phase : null,
        'canRead' => true,
        'canWrite' => !empty($context['canWrite']),
        'canCorrectOwn' => !empty($context['canCorrectOwn']),
        'canCorrectAny' => !empty($context['canCorrectAny']),
    ];
}

function hogcare_history_dto(array $row): array {
    $supersededBy = isset($row['superseded_by_id']) && $row['superseded_by_id'] !== null
        ? (int)$row['superseded_by_id'] : null;
    return [
        'id' => (int)$row['id'],
        'caseId' => (int)$row['case_id'],
        'entryType' => (string)$row['entry_type'],
        'entryKind' => (string)$row['entry_kind'],
        'occurredAt' => str_replace(' ', 'T', (string)$row['occurred_at']),
        'recordedAt' => str_replace(' ', 'T', (string)$row['recorded_at']),
        'authorMembershipId' => (int)$row['author_membership_id'],
        'authorDisplayName' => isset($row['author_display_name']) ? (string)$row['author_display_name'] : null,
        'phase' => $row['phase_snapshot'] !== null ? (string)$row['phase_snapshot'] : null,
        'weightGrams' => $row['weight_grams'] !== null ? (int)$row['weight_grams'] : null,
        'foodText' => $row['food_text'] !== null ? (string)$row['food_text'] : null,
        'amountValue' => $row['amount_value'] !== null
            ? number_format((float)$row['amount_value'], 3, '.', '') : null,
        'amountUnit' => $row['amount_unit'] !== null ? (string)$row['amount_unit'] : null,
        'excretionStatus' => $row['excretion_status'] !== null ? (string)$row['excretion_status'] : null,
        'note' => $row['note'] !== null ? (string)$row['note'] : null,
        'correctsEntryId' => $row['corrects_entry_id'] !== null ? (int)$row['corrects_entry_id'] : null,
        'correctionReason' => $row['correction_reason'] !== null ? (string)$row['correction_reason'] : null,
        // Kettenkopf = kein Nachfolger. Effektiv = Kopf und nicht void;
        // nur effektive Eintraege zaehlen fuer Kurve/Tageswerte (#26).
        'supersededById' => $supersededBy,
        'supersededByKind' => $row['superseded_by_kind'] ?? null,
        'supersededByAuthor' => $row['superseded_by_author'] ?? null,
        'supersededByRecordedAt' => isset($row['superseded_by_recorded_at'])
            ? str_replace(' ', 'T', (string)$row['superseded_by_recorded_at']) : null,
        'supersededByReason' => $row['superseded_by_reason'] ?? null,
        'isHead' => $supersededBy === null,
        'isEffective' => $supersededBy === null && (string)$row['entry_kind'] !== 'void',
        // Liste setzt das je Betrachter (Autor + Schreibrecht);
        // Einzel-DTO ohne Betrachter bleibt fail-closed.
        'canAttachImages' => false,
    ];
}

function hogcare_history_fetch(PDO $db, int $tenantId, int $entryId): ?array {
    $stmt = $db->prepare(
        'SELECT e.*, COALESCE(m.offboard_label, u.display_name) AS author_display_name,
                x.id AS superseded_by_id, x.entry_kind AS superseded_by_kind,
                COALESCE(xm.offboard_label, xu.display_name) AS superseded_by_author,
                x.recorded_at AS superseded_by_recorded_at,
                x.correction_reason AS superseded_by_reason
         FROM case_history_entries e
         JOIN tenant_memberships m ON m.tenant_id = e.tenant_id AND m.id = e.author_membership_id
         JOIN users u ON u.id = m.user_id
         LEFT JOIN case_history_entries x
           ON x.tenant_id = e.tenant_id AND x.corrects_entry_id = e.id
         LEFT JOIN tenant_memberships xm
           ON xm.tenant_id = x.tenant_id AND xm.id = x.author_membership_id
         LEFT JOIN users xu ON xu.id = xm.user_id
         WHERE e.tenant_id = ? AND e.id = ? LIMIT 1'
    );
    $stmt->execute([$tenantId, $entryId]);
    $row = $stmt->fetch();
    return $row ? hogcare_history_dto($row) : null;
}

/** Replay nur bei identischer Anfrage inkl. Autor/Fall, sonst Konflikt. */
function hogcare_history_replay_matches(array $existing, int $caseId, int $membershipId, array $values): bool {
    $text = static fn($v): ?string => $v === null ? null : (string)$v;
    $amount = $existing['amount_value'] === null ? null
        : number_format((float)$existing['amount_value'], 3, '.', '');
    return (int)$existing['case_id'] === $caseId
        && (int)$existing['author_membership_id'] === $membershipId
        && (string)$existing['entry_type'] === $values['entryType']
        && (string)$existing['entry_kind'] === $values['entryKind']
        && ($values['occurredAt'] === null
            || (string)$existing['occurred_at'] === $values['occurredAt'])
        && ($existing['weight_grams'] === null ? null : (int)$existing['weight_grams']) === $values['weightGrams']
        && $text($existing['food_text']) === $text($values['foodText'])
        && $amount === $values['amountValue']
        && $text($existing['amount_unit']) === $text($values['amountUnit'])
        && $text($existing['excretion_status']) === $text($values['excretionStatus'])
        && $text($existing['note']) === $text($values['note'])
        && ($existing['corrects_entry_id'] === null ? null : (int)$existing['corrects_entry_id']) === $values['correctsEntryId']
        && $text($existing['correction_reason']) === $text($values['correctionReason']);
}

/**
 * Eintrag anlegen (normal/Korrektur/void) in einer Transaktion mit Audit.
 * @return array{entry: array, replayed: bool}
 * @throws DomainException 'case_not_found' | 'history_not_found' (404)
 * @throws RuntimeException 'history_forbidden' (403) |
 *         'history_conflict' | 'idempotency_conflict' (409)
 */
function hogcare_history_create(
    PDO $db, int $tenantId, array $membership, int $caseId, array $values,
    ?callable $predicate = null, ?callable $audit = null
): array {
    $action = $values['entryKind'] === 'normal' ? 'history.write' : 'history.correct';
    // Tierarzt allein dokumentiert Beobachtungen (vet.document);
    // mit Zusatzrolle Station/Päppler gilt die Union des Praedikats.
    // Labor ist fuer Verlauf irrelevant und darf die Tierarzt-Sperre
    // nicht durch eine Zusatzrolle aushebeln.
    $membershipId = (int)$membership['id'];
    $db->beginTransaction();
    try {
        $membership = hogcare_write_actor($db, $tenantId, $membershipId, $membership['userId'] ?? null);
        if ($membership === null) { throw new RuntimeException('history_forbidden'); }
        if (array_values(array_intersect($membership['roles'], HOGCARE_HISTORY_ROLES)) === ['tierarzt']
            && $values['entryType'] !== 'observation') {
            throw new RuntimeException('history_forbidden');
        }
        // Nach dem Akteur die Fallzeile sperren (gleiche Reihenfolge wie
        // Zuweisung/Abschluss in #97) und Zugriff erst danach
        // pruefen: So kann eine parallele Uebergabe oder ein
        // Abschluss zwischen Praedikat und Insert keinen Eintrag
        // mehr mit veralteter Berechtigung/Phase durchlassen.
        $lock = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $stmt = $db->prepare('SELECT id FROM cases WHERE tenant_id = ? AND id = ? LIMIT 1' . $lock);
        $stmt->execute([$tenantId, $caseId]);
        if (!$stmt->fetch()) {
            throw new DomainException('case_not_found');
        }
        $context = hogcare_history_access($db, $tenantId, $membership, $caseId, $action, $predicate);
        if ($context === null) {
            throw new DomainException('case_not_found');
        }
        // Idempotenz vor Kopf-/Rechtepruefung der Korrektur: Ein Replay
        // der eigenen Korrektur zeigt selbst auf das Ziel, der Kopf ist
        // dann der Replay-Eintrag. Fremde/abweichende Payload = 409.
        $stmt = $db->prepare(
            'SELECT * FROM case_history_entries WHERE tenant_id = ? AND idempotency_key = ? LIMIT 1'
        );
        $stmt->execute([$tenantId, $values['idempotencyKey']]);
        $existing = $stmt->fetch();
        if ($existing) {
            if (!hogcare_history_replay_matches($existing, $caseId, $membershipId, $values)) {
                throw new RuntimeException('idempotency_conflict');
            }
            $db->commit();
            return ['entry' => hogcare_history_fetch($db, $tenantId, (int)$existing['id']), 'replayed' => true];
        }

        if ($values['entryKind'] === 'normal') {
            if (!$context['canWrite']) {
                throw new RuntimeException('history_forbidden');
            }
        } else {
            $lock = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
            $stmt = $db->prepare(
                'SELECT * FROM case_history_entries
                 WHERE tenant_id = ? AND case_id = ? AND id = ? LIMIT 1' . $lock
            );
            $stmt->execute([$tenantId, $caseId, $values['correctsEntryId']]);
            $target = $stmt->fetch();
            if (!$target || (string)$target['entry_type'] !== $values['entryType']) {
                throw new DomainException('history_not_found');
            }
            $isAuthor = (int)$target['author_membership_id'] === $membershipId;
            if (!$context['canCorrectAny'] && !($context['canCorrectOwn'] && $isAuthor)) {
                throw new RuntimeException('history_forbidden');
            }
            if ($values['entryKind'] === 'void' && (string)$target['entry_kind'] === 'void') {
                throw new RuntimeException('history_conflict');
            }
            $stmt = $db->prepare(
                'SELECT id FROM case_history_entries
                 WHERE tenant_id = ? AND corrects_entry_id = ? LIMIT 1'
            );
            $stmt->execute([$tenantId, $values['correctsEntryId']]);
            if ($stmt->fetch()) {
                // Kein Kettenkopf mehr: parallele Korrektur war schneller
                // oder es wurde schon korrigiert -> Kopf neu laden (409).
                throw new RuntimeException('history_conflict');
            }
            $values['occurredAt'] ??= (string)$target['occurred_at'];
        }

        $db->prepare(
            'INSERT INTO case_history_entries
                (tenant_id, case_id, entry_type, entry_kind, occurred_at,
                 author_membership_id, phase_snapshot, weight_grams, food_text,
                 amount_value, amount_unit, excretion_status, note,
                 corrects_entry_id, correction_reason, idempotency_key)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $tenantId, $caseId, $values['entryType'], $values['entryKind'],
            $values['occurredAt'], $membershipId, $context['phase'],
            $values['weightGrams'], $values['foodText'], $values['amountValue'],
            $values['amountUnit'], $values['excretionStatus'], $values['note'],
            $values['correctsEntryId'], $values['correctionReason'],
            $values['idempotencyKey'],
        ]);
        $entryId = (int)$db->lastInsertId();
        // Audit in derselben Transaktion, nur Codes/IDs, keine Freitexte.
        $audit ??= function_exists('hogcare_audit_log') ? 'hogcare_audit_log' : null;
        if ($audit !== null) {
            $audit($db, $tenantId, isset($membership['userId']) ? (int)$membership['userId'] : null,
                'case_history.' . $values['entryKind'], 'case_history_entry', $entryId,
                ['type' => $values['entryType'], 'case_id' => $caseId,
                 'corrects_id' => $values['correctsEntryId']]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        // Paralleler Doppel-Submit/Korrektur-Race: Unique-Keys greifen.
        $isUnique = $e instanceof PDOException
            && ((string)$e->getCode() === '23000' || (int)($e->errorInfo[1] ?? 0) === 1062);
        if ($isUnique) {
            $db->beginTransaction();
            try {
            $membership = hogcare_write_actor($db, $tenantId, $membershipId);
            if ($membership === null) { throw new RuntimeException('history_forbidden'); }
            $lock = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
            $stmt = $db->prepare('SELECT id FROM cases WHERE tenant_id = ? AND id = ?' . $lock);
            $stmt->execute([$tenantId, $caseId]);
            if ($stmt->fetchColumn() === false) { throw new DomainException('case_not_found'); }
            $context = hogcare_history_access($db, $tenantId, $membership, $caseId, $action, $predicate);
            if ($context === null) { throw new DomainException('case_not_found'); }
            $stmt = $db->prepare(
                'SELECT * FROM case_history_entries WHERE tenant_id = ? AND idempotency_key = ? LIMIT 1'
            );
            $stmt->execute([$tenantId, $values['idempotencyKey']]);
            $existing = $stmt->fetch();
            if ($existing && hogcare_history_replay_matches($existing, $caseId, $membershipId, $values)) {
                $entry = hogcare_history_fetch($db, $tenantId, (int)$existing['id']);
                $db->commit();
                return ['entry' => $entry, 'replayed' => true];
            }
            throw new RuntimeException(
                $existing ? 'idempotency_conflict' : 'history_conflict', 0, $e);
            } catch (Throwable $replayError) {
                if ($db->inTransaction()) { $db->rollBack(); }
                throw $replayError;
            }
        }
        throw $e;
    }
    return ['entry' => hogcare_history_fetch($db, $tenantId, $entryId), 'replayed' => false];
}

/**
 * Verlauf lesen. Optionen: type, effectiveOnly, sort (desc|asc),
 * limit (1..100, intern 101 fuer die nextCursor-Probe des Endpunkts),
 * cursorOccurredAt + cursorId (Tupel-Cursor).
 * @throws DomainException 'case_not_found'
 */
function hogcare_history_list(
    PDO $db, int $tenantId, array $membership, int $caseId, array $options = [],
    ?callable $predicate = null
): array {
    $context = hogcare_history_access($db, $tenantId, $membership, $caseId, 'history.read', $predicate);
    if ($context === null) {
        throw new DomainException('case_not_found');
    }
    $limit = max(1, min(101, (int)($options['limit'] ?? 50)));
    $sort = ($options['sort'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
    $where = ['e.tenant_id = ?', 'e.case_id = ?'];
    $params = [$tenantId, $caseId];
    if (!empty($options['type'])) {
        $where[] = 'e.entry_type = ?';
        $params[] = (string)$options['type'];
    }
    if (!empty($options['effectiveOnly'])) {
        // Effektiv = Kettenkopf und nicht void. Index auf
        // (tenant_id, corrects_entry_id) macht das NOT EXISTS billig;
        // keine materialisierte Spalte (Append-only, Gemini-Fund verworfen).
        $where[] = "e.entry_kind <> 'void'";
        $where[] = 'NOT EXISTS (SELECT 1 FROM case_history_entries x
                      WHERE x.tenant_id = e.tenant_id AND x.corrects_entry_id = e.id)';
    }
    if (!empty($options['cursorOccurredAt']) && !empty($options['cursorId'])) {
        // Tupel-Vergleich: gleiche occurred_at verlieren keine Zeilen.
        $operator = $sort === 'ASC' ? '>' : '<';
        $where[] = "(e.occurred_at, e.id) $operator (?, ?)";
        $params[] = (string)$options['cursorOccurredAt'];
        $params[] = (int)$options['cursorId'];
    }
    $stmt = $db->prepare(
        'SELECT e.*, COALESCE(m.offboard_label, u.display_name) AS author_display_name,
                x.id AS superseded_by_id, x.entry_kind AS superseded_by_kind,
                COALESCE(xm.offboard_label, xu.display_name) AS superseded_by_author,
                x.recorded_at AS superseded_by_recorded_at,
                x.correction_reason AS superseded_by_reason
         FROM case_history_entries e
         JOIN tenant_memberships m ON m.tenant_id = e.tenant_id AND m.id = e.author_membership_id
         JOIN users u ON u.id = m.user_id
         LEFT JOIN case_history_entries x
           ON x.tenant_id = e.tenant_id AND x.corrects_entry_id = e.id
         LEFT JOIN tenant_memberships xm
           ON xm.tenant_id = x.tenant_id AND xm.id = x.author_membership_id
         LEFT JOIN users xu ON xu.id = xm.user_id
         WHERE ' . implode(' AND ', $where) . "
         ORDER BY e.occurred_at $sort, e.id $sort LIMIT $limit"
    );
    $stmt->execute($params);
    // Bilder nur an eigene, aktuelle Beobachtungen (Migration
    // 049); Server prueft beim Upload erneut (Autor/Art/Kopf).
    return array_map(
        static function (array $row) use ($context, $membership): array {
            $dto = hogcare_history_dto($row);
            $dto['canAttachImages'] = !empty($context['canWrite'])
                && (string)$row['entry_type'] === 'observation'
                && (string)$row['entry_kind'] !== 'void'
                && $dto['isHead']
                && (int)$row['author_membership_id'] === (int)$membership['id'];
            return $dto;
        },
        $stmt->fetchAll());
}
