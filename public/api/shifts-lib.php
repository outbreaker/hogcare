<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/permissions-lib.php';

// Genau eine Person je Schicht-Eintrag (29.12.): weitere Personen
// bekommen einen eigenen Eintrag zur gleichen Zeit.
const HOGCARE_SHIFT_CAPACITY = 1;
const HOGCARE_SHIFT_REASONS = [
    'krankheit' => 'Krankheit',
    'termin' => 'Termin',
    'vertretung' => 'Vertretung',
    'sonstiges' => 'Sonstiges',
];

final class HogcareShiftException extends RuntimeException {
    public function __construct(
        string $message,
        public readonly int $status,
        public readonly string $errorCode = '',
    ) {
        parent::__construct($message);
    }
}

function hogcare_shift_lock(PDO $db): string {
    return $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
}

/**
 * Sperrreihenfolge Schicht-Schreibpfade (#17): Verein ->
 * Mitgliedschaften (Akteur plus Zielperson als eine
 * aufsteigend sortierte Union, siehe hogcare_write_actor) ->
 * User/Rollen des Akteurs -> Schicht-Slot -> Station/Teilnahmen.
 * Der Akteur wird nie einzeln vor einem Ziel gesperrt, sonst
 * koennten zwei parallele Zuweisungen A->B und B->A verklemmen.
 * Team-, Fall- und Meldungspfade sperren ebenfalls zuerst die
 * Vereinszeile und serialisieren damit je Verein gegen die
 * Schichtpfade; die Team-Blocker-Zaehlung laeuft erst nach der
 * Mitgliedschafts-Sperre, eine uncommittete Teilnahme kann nicht
 * an ihr vorbeirutschen. Slot-Erstellung/-Aenderung/-Deaktivierung
 * sperren keine fremde Mitgliedschaft (nur Akteur, dann
 * Slot/Station) und erzeugen daher keinen Zyklus.
 */

function hogcare_shift_roles_can(array $roles, string $permission): bool {
    foreach ($roles as $role) {
        if (hogcare_role_can((string)$role, $permission)) {
            return true;
        }
    }
    return false;
}

function hogcare_shift_participant_is_eligible(
    PDO $db, int $tenantId, int $membershipId, bool $forUpdate = false
): bool {
    $stmt = $db->prepare(
        "SELECT 1 FROM tenant_memberships m
         JOIN users u ON u.id = m.user_id
         JOIN membership_roles r ON r.membership_id = m.id
         WHERE m.tenant_id = ? AND m.id = ? AND m.is_active = 1 AND m.offboarded_at IS NULL AND m.offboard_label IS NULL AND u.is_active = 1
           AND r.role_key IN ('stationsleitung', 'stationspersonal')
         LIMIT 1" . ($forUpdate ? hogcare_shift_lock($db) : '')
    );
    $stmt->execute([$tenantId, $membershipId]);
    return (bool)$stmt->fetchColumn();
}

function hogcare_shift_validate_reason(mixed $reason): ?string {
    if ($reason === null || $reason === '') {
        return null;
    }
    if (!is_string($reason) || !isset(HOGCARE_SHIFT_REASONS[$reason])) {
        throw new HogcareShiftException('Bitte einen gültigen Grund auswählen.', 422, 'reason_invalid');
    }
    return $reason;
}

function hogcare_shift_validate_slot(array $data, ?string $existingLabel = null): array {
    $stationId = $data['stationId'] ?? null;
    if (!is_int($stationId) || $stationId < 1) {
        throw new HogcareShiftException('Bitte eine Station auswählen.', 422, 'station_invalid');
    }
    $date = $data['date'] ?? null;
    if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        throw new HogcareShiftException('Bitte ein gültiges Datum angeben.', 422, 'date_invalid');
    }
    [$year, $month, $day] = array_map('intval', explode('-', $date));
    if (!checkdate($month, $day, $year)) {
        throw new HogcareShiftException('Bitte ein gültiges Datum angeben.', 422, 'date_invalid');
    }
    // Bezeichnung ist kein Eingabefeld mehr (29.12.): neue Schichten
    // intern fest 'Schicht', stattdessen optionale Bemerkungen
    // (notes). Bestehende Schichten behalten ihre Bezeichnung beim
    // Bearbeiten, sonst wuerde z. B. 'Demo-Schicht' still zu
    // 'Schicht' umbenannt (und koennte ein Duplikat erzeugen).
    $label = $existingLabel === null || trim($existingLabel) === ''
        ? 'Schicht' : trim($existingLabel);
    $notes = $data['notes'] ?? null;
    if ($notes !== null && !is_string($notes)) {
        throw new HogcareShiftException('Die Bemerkungen sind ungültig.', 422, 'notes_invalid');
    }
    $notes = $notes === null ? null : trim($notes);
    if ($notes === '') { $notes = null; }
    if ($notes !== null && mb_strlen($notes) > 500) {
        throw new HogcareShiftException('Die Bemerkungen dürfen höchstens 500 Zeichen lang sein.', 422, 'notes_invalid');
    }
    $startsAt = $data['startsAt'] ?? null;
    $endsAt = $data['endsAt'] ?? null;
    foreach ([$startsAt, $endsAt] as $time) {
        if (!is_string($time) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time)) {
            throw new HogcareShiftException('Bitte gültige Start- und Endzeiten angeben.', 422, 'time_invalid');
        }
    }
    if ($startsAt === $endsAt) {
        throw new HogcareShiftException('Start- und Endzeit dürfen nicht gleich sein.', 422, 'time_invalid');
    }
    // Kapazitaet ist kein Eingabefeld: jeder Eintrag hat genau eine
    // Person. Ein abweichender Wert wird abgelehnt statt still
    // umgedeutet, damit alte Clients keine Mehrpersonen-Schicht
    // mehr anlegen koennen.
    $capacity = $data['capacity'] ?? HOGCARE_SHIFT_CAPACITY;
    if ($capacity !== HOGCARE_SHIFT_CAPACITY) {
        throw new HogcareShiftException(
            'Jede Schicht ist für genau eine Person. Für weitere Personen bitte einen eigenen Eintrag anlegen.',
            422,
            'capacity_invalid'
        );
    }
    return [
        'stationId' => $stationId,
        'date' => $date,
        'label' => $label,
        'notes' => $notes,
        'startsAt' => $startsAt,
        'endsAt' => $endsAt,
        'capacity' => $capacity,
        'reason' => hogcare_shift_validate_reason($data['reason'] ?? null),
    ];
}

function hogcare_shift_audit(
    PDO $db,
    int $tenantId,
    int $actorUserId,
    string $action,
    int $slotId,
    array $metadata = []
): void {
    hogcare_audit_log($db, $tenantId, $actorUserId, $action, 'shift_slot', $slotId, $metadata);
}

function hogcare_shift_slot(PDO $db, int $tenantId, int $slotId, bool $forUpdate = false): ?array {
    $stmt = $db->prepare(
        'SELECT s.*, st.is_active AS station_is_active
         FROM shift_slots s
         JOIN stations st ON st.tenant_id = s.tenant_id AND st.id = s.station_id
         WHERE s.tenant_id = ? AND s.id = ? LIMIT 1'
        . ($forUpdate ? hogcare_shift_lock($db) : '')
    );
    $stmt->execute([$tenantId, $slotId]);
    $slot = $stmt->fetch(PDO::FETCH_ASSOC);
    return $slot ?: null;
}

function hogcare_shift_is_past(array $slot, ?DateTimeImmutable $now = null): bool {
    // Vergangen ist eine Schicht erst nach ihrem Ende; laufende Schichten
    // (auch ueber Mitternacht) bleiben fuer Person-Wechsel offen.
    $berlin = new DateTimeZone('Europe/Berlin');
    $start = new DateTimeImmutable(
        (string)$slot['shift_date'] . ' ' . substr((string)$slot['starts_at'], 0, 8),
        $berlin
    );
    $end = new DateTimeImmutable(
        (string)$slot['shift_date'] . ' ' . substr((string)$slot['ends_at'], 0, 8),
        $berlin
    );
    if ($end <= $start) {
        $end = $end->modify('+1 day');
    }
    return $end <= ($now ?? new DateTimeImmutable('now', $berlin));
}

function hogcare_shift_station_exists(
    PDO $db, int $tenantId, int $stationId, bool $activeOnly = true, bool $forUpdate = false
): bool {
    $stmt = $db->prepare(
        'SELECT 1 FROM stations WHERE tenant_id = ? AND id = ?'
        . ($activeOnly ? ' AND is_active = 1' : '') . ' LIMIT 1'
        . ($forUpdate ? hogcare_shift_lock($db) : '')
    );
    $stmt->execute([$tenantId, $stationId]);
    return (bool)$stmt->fetchColumn();
}

function hogcare_shift_active_count(PDO $db, int $tenantId, int $slotId): int {
    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM shift_participations WHERE tenant_id = ? AND slot_id = ? AND ended_at IS NULL'
    );
    $stmt->execute([$tenantId, $slotId]);
    return (int)$stmt->fetchColumn();
}

function hogcare_shift_assert_not_past(array $slot): void {
    // Auch die vorgeschlagene neue Zeit pruefen, sonst liesse sich ein
    // offener Slot per API in die Vergangenheit verschieben und waere
    // danach durch shift_past faktisch irreversibel.
    if (hogcare_shift_is_past([
        'shift_date' => $slot['date'],
        'starts_at' => $slot['startsAt'],
        'ends_at' => $slot['endsAt'],
    ])) {
        throw new HogcareShiftException(
            'Eine Schicht darf nicht bereits beendet sein.', 422, 'shift_past'
        );
    }
}

/**
 * Konfliktpruefung serverseitig (#178): Doppelbelegung einer
 * Person wird nicht nur im Formular,
 * sondern in der Schreibtransaktion geprueft. Alle Schicht-
 * Schreibpfade sperren zuerst die Vereinszeile (hogcare_write_actor),
 * damit sind Pruefung und Schreiben je Verein serialisiert - ein
 * paralleler Request kann keinen Konflikt zwischen Pruefung und
 * Insert schieben (kein TOCTOU wie bei der Client-Pruefung).
 * Zeiten sind Berliner Wandzeiten; Uebernacht endet am Folgetag.
 */
function hogcare_shift_interval_minutes(string $date, string $startsAt, string $endsAt): array {
    $day = intdiv((new DateTimeImmutable($date . ' UTC'))->getTimestamp(), 86400);
    $minutes = static fn(string $time): int =>
        (int)substr($time, 0, 2) * 60 + (int)substr($time, 3, 2);
    $start = $day * 1440 + $minutes($startsAt);
    $end = $day * 1440 + $minutes($endsAt);
    if ($end < $start) {
        $end += 1440;
    }
    return [$start, $end];
}

function hogcare_shift_assert_person_free(
    PDO $db, int $tenantId, int $membershipId, string $date,
    string $startsAt, string $endsAt, int|array|null $excludeSlotId = null
): void {
    [$start, $end] = hogcare_shift_interval_minutes($date, $startsAt, $endsAt);
    $from = (new DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d');
    $to = (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
    $stmt = $db->prepare(
        'SELECT s.id, s.shift_date, s.starts_at, s.ends_at
         FROM shift_participations p
         JOIN shift_slots s ON s.tenant_id = p.tenant_id AND s.id = p.slot_id
         WHERE p.tenant_id = ? AND p.membership_id = ? AND p.ended_at IS NULL
           AND s.is_active = 1 AND s.shift_date BETWEEN ? AND ?'
        . hogcare_shift_lock($db)
    );
    $stmt->execute([$tenantId, $membershipId, $from, $to]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $excludeIds = $excludeSlotId === null ? []
            : (is_array($excludeSlotId) ? $excludeSlotId : [$excludeSlotId]);
        if (in_array((int)$row['id'], $excludeIds, true)) {
            continue;
        }
        [$otherStart, $otherEnd] = hogcare_shift_interval_minutes(
            (string)$row['shift_date'], (string)$row['starts_at'], (string)$row['ends_at']
        );
        if ($start < $otherEnd && $otherStart < $end) {
            throw new HogcareShiftException(
                'Doppelbelegung: Die Person ist zu dieser Zeit bereits in einer anderen Schicht eingetragen.',
                409,
                'shift_person_conflict'
            );
        }
    }
}

function hogcare_shift_assert_participants_free(
    PDO $db, int $tenantId, int $slotId, array $slot
): void {
    $stmt = $db->prepare(
        'SELECT membership_id FROM shift_participations
         WHERE tenant_id = ? AND slot_id = ? AND ended_at IS NULL ORDER BY membership_id'
        . hogcare_shift_lock($db)
    );
    $stmt->execute([$tenantId, $slotId]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $membershipId) {
        hogcare_shift_assert_person_free(
            $db, $tenantId, (int)$membershipId,
            $slot['date'], $slot['startsAt'], $slot['endsAt'], $slotId
        );
    }
}

function hogcare_shift_assert_open(array $slot, bool $requireActiveStation = true): void {
    if (!(bool)$slot['is_active']) {
        throw new HogcareShiftException('Diese Schicht ist deaktiviert.', 409, 'shift_inactive');
    }
    if (hogcare_shift_is_past($slot)) {
        throw new HogcareShiftException('Vergangene Schichten können nicht geändert werden.', 409, 'shift_past');
    }
    if ($requireActiveStation && !(bool)$slot['station_is_active']) {
        throw new HogcareShiftException('Die Station ist deaktiviert.', 409, 'station_inactive');
    }
}

function hogcare_shift_write_actor(PDO $db, int $tenantId, int $membershipId, int $userId, string $permission, array $targetMembershipIds = []): array {
    $actor = hogcare_write_actor($db, $tenantId, $membershipId, $userId, $targetMembershipIds);
    if ($actor === null || !hogcare_shift_roles_can($actor['roles'], $permission)) {
        throw new HogcareShiftException('Dafür fehlt die Berechtigung.', 403, 'shift_forbidden');
    }
    return $actor;
}

/**
 * Zielperson aus dem Formular: Schluessel fehlt = Person unveraendert
 * lassen, null = keine Person, Zahl = genau diese Person. Sync
 * laeuft in derselben Transaktion wie Create/Update, damit auch
 * Altbestand mit mehreren Personen im Formular auf eine Person
 * reduziert werden kann (kein Deadlock ohne Entfernen-Buttons).
 * @return array{0: bool, 1: ?int}
 */
function hogcare_shift_wanted_person(array $data): array {
    if (!array_key_exists('membershipId', $data)) {
        return [false, null];
    }
    $memberId = $data['membershipId'];
    if ($memberId !== null && (!is_int($memberId) || $memberId < 1)) {
        throw new HogcareShiftException('Bitte eine Person auswählen.', 422, 'membership_invalid');
    }
    return [true, $memberId];
}

function hogcare_shift_assert_can_assign(array $actor): void {
    if (!hogcare_shift_roles_can($actor['roles'], 'shifts.assign')) {
        throw new HogcareShiftException(
            'Nur Admin, Stationsleitung und Stationspersonal dürfen eine Person eintragen oder entfernen.',
            403, 'assign_forbidden'
        );
    }
}


/**
 * Serientermine (#212): Wiederholung taeglich oder woechentlich
 * (Wochentage ISO 1=Mo..7=So) ab Startdatum bis Enddatum
 * (einschliesslich). Termine einer Serie teilen eine series_id;
 * Bearbeiten/Loeschen kennt die Geltungsbereiche einzeln/alle/
 * ab angeklicktem Tag (scope single/all/following).
 */
const HOGCARE_SHIFT_SERIES_MAX = 366;

function hogcare_shift_series_dates(array $data, string $startDate): ?array {
    if (!array_key_exists('series', $data) || $data['series'] === null) {
        return null;
    }
    $series = $data['series'];
    if (!is_array($series)) {
        throw new HogcareShiftException('Die Wiederholung ist ungültig.', 422, 'series_invalid');
    }
    $frequency = $series['frequency'] ?? null;
    if (!in_array($frequency, ['daily', 'weekly'], true)) {
        throw new HogcareShiftException('Bitte täglich oder wöchentlich als Wiederholung auswählen.', 422, 'series_invalid');
    }
    $until = $series['until'] ?? null;
    if (!is_string($until) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $until)
        || !checkdate((int)substr($until, 5, 2), (int)substr($until, 8, 2), (int)substr($until, 0, 4))) {
        throw new HogcareShiftException('Bitte ein gültiges Enddatum für die Serie angeben.', 422, 'series_invalid');
    }
    if ($until < $startDate) {
        throw new HogcareShiftException('Das Enddatum der Serie darf nicht vor dem Startdatum liegen.', 422, 'series_invalid');
    }
    $weekdays = [];
    if ($frequency === 'weekly') {
        $raw = $series['weekdays'] ?? null;
        if (!is_array($raw) || $raw === []) {
            throw new HogcareShiftException('Bitte mindestens einen Wochentag für die Serie auswählen.', 422, 'series_invalid');
        }
        foreach ($raw as $day) {
            if (!is_int($day) || $day < 1 || $day > 7) {
                throw new HogcareShiftException('Die Wochentage der Serie sind ungültig.', 422, 'series_invalid');
            }
            $weekdays[$day] = true;
        }
    }
    $dates = [];
    $cursor = new DateTimeImmutable($startDate);
    $end = new DateTimeImmutable($until);
    // Harte Obergrenze gegen versehentliche Riesen-Serien; der
    // Zeitraum selbst ist durch die Terminzahl begrenzt.
    while ($cursor <= $end) {
        if ($frequency === 'daily' || isset($weekdays[(int)$cursor->format('N')])) {
            $dates[] = $cursor->format('Y-m-d');
            if (count($dates) > HOGCARE_SHIFT_SERIES_MAX) {
                throw new HogcareShiftException(
                    'Eine Serie darf höchstens ' . HOGCARE_SHIFT_SERIES_MAX . ' Termine haben. Bitte ein früheres Enddatum wählen.',
                    422, 'series_too_long'
                );
            }
        }
        $cursor = $cursor->modify('+1 day');
    }
    if ($dates === []) {
        throw new HogcareShiftException(
            'Die Serie enthält keinen Termin. Bitte Wochentage und Enddatum prüfen.',
            422, 'series_invalid'
        );
    }
    return $dates;
}

function hogcare_shift_scope(array $data): string {
    $scope = $data['scope'] ?? 'single';
    if (!in_array($scope, ['single', 'all', 'following'], true)) {
        throw new HogcareShiftException('Bitte auswählen, für welche Termine die Änderung gilt.', 422, 'scope_invalid');
    }
    return $scope;
}

/** Aktive, nicht vergangene Termine einer Serie im Geltungsbereich. */
function hogcare_shift_series_targets(
    PDO $db, int $tenantId, array $existing, string $scope
): array {
    $sql = 'SELECT s.*, st.is_active AS station_is_active
        FROM shift_slots s
        JOIN stations st ON st.tenant_id = s.tenant_id AND st.id = s.station_id
        WHERE s.tenant_id = ? AND s.series_id = ? AND s.is_active = 1';
    $params = [$tenantId, (int)$existing['series_id']];
    if ($scope === 'following') {
        $sql .= ' AND s.shift_date >= ?';
        $params[] = (string)$existing['shift_date'];
    }
    $sql .= ' ORDER BY s.shift_date, s.id' . hogcare_shift_lock($db);
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    // Vergangene Termine sind Historie und bleiben unveraendert,
    // auch bei "alle Termine".
    return array_values(array_filter(
        $stmt->fetchAll(PDO::FETCH_ASSOC),
        static fn(array $row): bool => !hogcare_shift_is_past($row)
    ));
}

function hogcare_shift_new_series(
    PDO $db, int $tenantId, int $actorMembershipId
): int {
    $db->prepare(
        'INSERT INTO shift_series (tenant_id, created_by_membership_id) VALUES (?, ?)'
    )->execute([$tenantId, $actorMembershipId]);
    return (int)$db->lastInsertId();
}

function hogcare_shift_create(
    PDO $db, int $tenantId, int $actorMembershipId, int $actorUserId, array $data
): array {
    $slot = hogcare_shift_validate_slot($data);
    $seriesDates = hogcare_shift_series_dates($data, $slot['date']);
    $dates = $seriesDates ?? [$slot['date']];
    // Erster Termin darf nicht bereits beendet sein; spaetere
    // Termine liegen danach und sind damit ebenfalls offen.
    hogcare_shift_assert_not_past(array_merge($slot, ['date' => $dates[0]]));
    [$personGiven, $wantedPerson] = hogcare_shift_wanted_person($data);
    $db->beginTransaction();
    try {
        $actor = hogcare_shift_write_actor(
            $db, $tenantId, $actorMembershipId, $actorUserId, 'shifts.manage',
            $wantedPerson === null ? [] : [$wantedPerson]
        );
        if ($personGiven && $wantedPerson !== null) {
            hogcare_shift_assert_can_assign($actor);
            if (!hogcare_shift_participant_is_eligible($db, $tenantId, $wantedPerson, true)) {
                throw new HogcareShiftException('Die Person ist nicht für Schichten berechtigt.', 422, 'membership_invalid');
            }
            // Atomar: Konflikt an irgendeinem Serientermin lehnt die
            // ganze Serie ab, der betroffene Tag wird genannt.
            foreach ($dates as $date) {
                try {
                    hogcare_shift_assert_person_free(
                        $db, $tenantId, $wantedPerson, $date, $slot['startsAt'], $slot['endsAt']
                    );
                } catch (HogcareShiftException $e) {
                    if ($seriesDates === null) {
                        throw $e;
                    }
                    throw new HogcareShiftException(
                        'Doppelbelegung am ' . (new DateTimeImmutable($date))->format('d.m.Y')
                        . ': Die Person ist zu dieser Zeit bereits in einer anderen Schicht eingetragen. Es wurde keine Schicht angelegt.',
                        $e->status, $e->errorCode
                    );
                }
            }
        }
        if (!hogcare_shift_station_exists($db, $tenantId, $slot['stationId'], true, true)) {
            throw new HogcareShiftException('Station nicht gefunden.', 404, 'station_not_found');
        }
        $seriesId = $seriesDates === null ? null
            : hogcare_shift_new_series($db, $tenantId, $actorMembershipId);
        $slotIds = [];
        foreach ($dates as $date) {
            $db->prepare(
                'INSERT INTO shift_slots
                    (tenant_id, station_id, series_id, shift_date, label, notes, starts_at, ends_at, capacity,
                     created_by_membership_id, updated_by_membership_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $tenantId, $slot['stationId'], $seriesId, $date, $slot['label'], $slot['notes'],
                $slot['startsAt'], $slot['endsAt'], $slot['capacity'],
                $actorMembershipId, $actorMembershipId,
            ]);
            $id = (int)$db->lastInsertId();
            $slotIds[] = $id;
            if ($personGiven && $wantedPerson !== null) {
                $db->prepare(
                    'INSERT INTO shift_participations
                        (tenant_id, slot_id, membership_id, assigned_by_membership_id)
                     VALUES (?, ?, ?, ?)'
                )->execute([$tenantId, $id, $wantedPerson, $actorMembershipId]);
                hogcare_shift_audit($db, $tenantId, $actorUserId, 'shift.assigned', $id, [
                    'membership_id' => $wantedPerson,
                    'series_id' => $seriesId,
                ]);
            }
            hogcare_shift_audit($db, $tenantId, $actorUserId, 'shift.created', $id, [
                'station_id' => $slot['stationId'],
                'capacity_count' => $slot['capacity'],
                'reason' => $slot['reason'],
                'series_id' => $seriesId,
            ]);
        }
        $db->commit();
        return ['slotId' => $slotIds[0], 'slotIds' => $slotIds,
            'seriesId' => $seriesId, 'count' => count($slotIds)];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function hogcare_shift_update(
    PDO $db, int $tenantId, int $actorMembershipId, int $actorUserId, array $data
): array {
    $id = $data['slotId'] ?? null;
    if (!is_int($id) || $id < 1) {
        throw new HogcareShiftException('Schicht nicht gefunden.', 404, 'shift_not_found');
    }
    $scope = hogcare_shift_scope($data);
    [$personGiven, $wantedPerson] = hogcare_shift_wanted_person($data);
    $db->beginTransaction();
    try {
        $actor = hogcare_shift_write_actor(
            $db, $tenantId, $actorMembershipId, $actorUserId, 'shifts.manage',
            $wantedPerson === null ? [] : [$wantedPerson]
        );
        $existing = hogcare_shift_slot($db, $tenantId, $id, true);
        if ($existing === null) {
            throw new HogcareShiftException('Schicht nicht gefunden.', 404, 'shift_not_found');
        }
        hogcare_shift_assert_open($existing);
        $slot = hogcare_shift_validate_slot($data, (string)($existing['label'] ?? ''));
        hogcare_shift_assert_not_past($slot);
        if (!hogcare_shift_station_exists($db, $tenantId, $slot['stationId'], true, true)) {
            throw new HogcareShiftException('Station nicht gefunden.', 404, 'station_not_found');
        }
        // Geltungsbereich (#212): ohne Serie ist jede Aenderung
        // einzeln. Einzelenderung eines Serientermins loest ihn aus
        // der Serie (Ausnahme), "ab diesem Tag" trennt die Serie
        // mit neuer series_id, "alle" behaelt sie. Datumswechsel
        // verschiebt alle betroffenen Termine um dieselben Tage.
        $isSeries = !empty($existing['series_id']);
        $targets = ($isSeries && $scope !== 'single')
            ? hogcare_shift_series_targets($db, $tenantId, $existing, $scope)
            : [$existing];
        $targetIds = array_map(static fn(array $row): int => (int)$row['id'], $targets);
        $dayDelta = (int)(new DateTimeImmutable((string)$existing['shift_date']))
            ->diff(new DateTimeImmutable($slot['date']))->format('%r%a');
        $newDateById = [];
        foreach ($targets as $target) {
            $newDate = (new DateTimeImmutable((string)$target['shift_date']))
                ->modify(($dayDelta >= 0 ? '+' : '') . $dayDelta . ' days')
                ->format('Y-m-d');
            $newDateById[(int)$target['id']] = $newDate;
            hogcare_shift_assert_not_past(array_merge($slot, ['date' => $newDate]));
            // Termin an deaktivierter Station, der dort bleiben
            // wuerde: wie beim Einzeltermin ablehnen (Umzug auf eine
            // aktive Station ist dagegen erlaubt).
            if (!(bool)$target['station_is_active']
                && (int)$target['station_id'] === $slot['stationId']) {
                throw new HogcareShiftException('Die Station ist deaktiviert.', 409, 'station_inactive');
            }
        }
        $currentPersonsById = [];
        foreach ($targets as $target) {
            $targetId = (int)$target['id'];
            $currentStmt = $db->prepare(
                'SELECT membership_id FROM shift_participations
                 WHERE tenant_id = ? AND slot_id = ? AND ended_at IS NULL ORDER BY membership_id'
                . hogcare_shift_lock($db)
            );
            $currentStmt->execute([$tenantId, $targetId]);
            $currentPersonsById[$targetId] = array_map(
                'intval', $currentStmt->fetchAll(PDO::FETCH_COLUMN));
            if (!$personGiven
                && count($currentPersonsById[$targetId]) > HOGCARE_SHIFT_CAPACITY) {
                throw new HogcareShiftException(
                    'Diese Schicht hat noch mehr als eine Person. Bitte im Formular eine Person auswählen.',
                    409, 'capacity_below_occupancy'
                );
            }
        }
        if ($personGiven) {
            $changesPerson = false;
            foreach ($currentPersonsById as $currentPersons) {
                if ($currentPersons !== ($wantedPerson === null ? [] : [$wantedPerson])) {
                    $changesPerson = true;
                }
            }
            if ($changesPerson) {
                hogcare_shift_assert_can_assign($actor);
            }
            if ($wantedPerson !== null) {
                $alreadyEverywhere = true;
                foreach ($currentPersonsById as $currentPersons) {
                    if (!in_array($wantedPerson, $currentPersons, true)) {
                        $alreadyEverywhere = false;
                    }
                }
                if (!$alreadyEverywhere
                    && !hogcare_shift_participant_is_eligible($db, $tenantId, $wantedPerson, true)) {
                    throw new HogcareShiftException('Die Person ist nicht für Schichten berechtigt.', 422, 'membership_invalid');
                }
                foreach ($targets as $target) {
                    $targetId = (int)$target['id'];
                    try {
                        hogcare_shift_assert_person_free(
                            $db, $tenantId, $wantedPerson,
                            $newDateById[$targetId], $slot['startsAt'], $slot['endsAt'],
                            $targetIds
                        );
                    } catch (HogcareShiftException $e) {
                        if (count($targets) === 1) {
                            throw $e;
                        }
                        throw new HogcareShiftException(
                            'Doppelbelegung am '
                            . (new DateTimeImmutable($newDateById[$targetId]))->format('d.m.Y')
                            . ': Die Person ist zu dieser Zeit bereits in einer anderen Schicht eingetragen. Es wurde nichts geändert.',
                            $e->status, $e->errorCode
                        );
                    }
                }
            }
        } else {
            foreach ($targets as $target) {
                $targetId = (int)$target['id'];
                foreach ($currentPersonsById[$targetId] as $personId) {
                    hogcare_shift_assert_person_free(
                        $db, $tenantId, $personId,
                        $newDateById[$targetId], $slot['startsAt'], $slot['endsAt'],
                        $targetIds
                    );
                }
            }
        }
        $newSeriesId = null;
        if ($isSeries && $scope === 'all') {
            $newSeriesId = (int)$existing['series_id'];
        } elseif ($isSeries && $scope === 'following') {
            $newSeriesId = hogcare_shift_new_series($db, $tenantId, $actorMembershipId);
        }
        foreach ($targets as $target) {
            $targetId = (int)$target['id'];
            $currentPersons = $currentPersonsById[$targetId];
            $label = trim((string)($target['label'] ?? '')) === ''
                ? 'Schicht' : trim((string)$target['label']);
            $db->prepare(
                'UPDATE shift_slots SET station_id = ?, series_id = ?, shift_date = ?, label = ?, notes = ?, starts_at = ?,
                    ends_at = ?, capacity = ?, updated_by_membership_id = ? WHERE tenant_id = ? AND id = ?'
            )->execute([
                $slot['stationId'], $newSeriesId, $newDateById[$targetId], $label,
                $slot['notes'], $slot['startsAt'], $slot['endsAt'],
                $slot['capacity'], $actorMembershipId, $tenantId, $targetId,
            ]);
            if ($personGiven) {
                foreach ($currentPersons as $currentPerson) {
                    if ($currentPerson !== $wantedPerson) {
                        $db->prepare(
                            "UPDATE shift_participations SET ended_at = CURRENT_TIMESTAMP,
                                ended_by_membership_id = ?, end_reason = 'removed'
                             WHERE tenant_id = ? AND slot_id = ? AND membership_id = ? AND ended_at IS NULL"
                        )->execute([$actorMembershipId, $tenantId, $targetId, $currentPerson]);
                        hogcare_shift_audit($db, $tenantId, $actorUserId, 'shift.removed', $targetId, [
                            'membership_id' => $currentPerson,
                            'series_id' => $newSeriesId,
                            'scope' => $scope,
                        ]);
                    }
                }
                if ($wantedPerson !== null && !in_array($wantedPerson, $currentPersons, true)) {
                    $db->prepare(
                        'INSERT INTO shift_participations
                            (tenant_id, slot_id, membership_id, assigned_by_membership_id)
                         VALUES (?, ?, ?, ?)'
                    )->execute([$tenantId, $targetId, $wantedPerson, $actorMembershipId]);
                    hogcare_shift_audit($db, $tenantId, $actorUserId, 'shift.assigned', $targetId, [
                        'membership_id' => $wantedPerson,
                        'series_id' => $newSeriesId,
                        'scope' => $scope,
                    ]);
                }
            }
            hogcare_shift_audit($db, $tenantId, $actorUserId, 'shift.updated', $targetId, [
                'station_id' => $slot['stationId'],
                'capacity_count' => $slot['capacity'],
                'previous_capacity_count' => (int)$target['capacity'],
                'reason' => $slot['reason'],
                'series_id' => $newSeriesId,
                'scope' => $scope,
            ]);
        }
        $db->commit();
        return ['slotId' => $id, 'slotIds' => $targetIds,
            'seriesId' => $newSeriesId, 'count' => count($targetIds)];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function hogcare_shift_deactivate(
    PDO $db, int $tenantId, int $actorMembershipId, int $actorUserId, array $data
): array {
    $id = $data['slotId'] ?? null;
    if (!is_int($id) || $id < 1) {
        throw new HogcareShiftException('Schicht nicht gefunden.', 404, 'shift_not_found');
    }
    $scope = hogcare_shift_scope($data);
    $reason = hogcare_shift_validate_reason($data['reason'] ?? null);
    $db->beginTransaction();
    try {
        hogcare_shift_write_actor($db, $tenantId, $actorMembershipId, $actorUserId, 'shifts.manage');
        $slot = hogcare_shift_slot($db, $tenantId, $id, true);
        if ($slot === null) {
            throw new HogcareShiftException('Schicht nicht gefunden.', 404, 'shift_not_found');
        }
        // Geltungsbereich wie beim Bearbeiten (#212): vergangene
        // und bereits deaktivierte Termine bleiben Historie.
        $targets = (!empty($slot['series_id']) && $scope !== 'single')
            ? hogcare_shift_series_targets($db, $tenantId, $slot, $scope)
            : [$slot];
        $targetIds = [];
        foreach ($targets as $target) {
            $targetId = (int)$target['id'];
            if ((bool)$target['is_active']) {
                $db->prepare(
                    'UPDATE shift_slots SET is_active = 0, updated_by_membership_id = ? WHERE tenant_id = ? AND id = ?'
                )->execute([$actorMembershipId, $tenantId, $targetId]);
                hogcare_shift_audit($db, $tenantId, $actorUserId, 'shift.deactivated', $targetId, [
                    'reason' => $reason,
                    'series_id' => empty($target['series_id']) ? null : (int)$target['series_id'],
                    'scope' => $scope,
                ]);
                $targetIds[] = $targetId;
            }
        }
        $db->commit();
        return ['slotId' => $id, 'slotIds' => $targetIds,
            'count' => count($targetIds), 'isActive' => false];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function hogcare_shift_reactivate(
    PDO $db, int $tenantId, int $actorMembershipId, int $actorUserId, array $data
): array {
    $id = $data['slotId'] ?? null;
    if (!is_int($id) || $id < 1) {
        throw new HogcareShiftException('Schicht nicht gefunden.', 404, 'shift_not_found');
    }
    $db->beginTransaction();
    try {
        hogcare_shift_write_actor($db, $tenantId, $actorMembershipId, $actorUserId, 'shifts.manage');
        $slot = hogcare_shift_slot($db, $tenantId, $id, true);
        if ($slot === null) {
            throw new HogcareShiftException('Schicht nicht gefunden.', 404, 'shift_not_found');
        }
        if (!(bool)$slot['is_active']) {
            if (!(bool)$slot['station_is_active']) {
                throw new HogcareShiftException('Die Station ist deaktiviert.', 409, 'station_inactive');
            }
            if (hogcare_shift_is_past($slot)) {
                throw new HogcareShiftException('Vergangene Schichten können nicht reaktiviert werden.', 409, 'shift_past');
            }
            // Eingetragene Person darf inzwischen nicht anderweitig
            // ueberschneidend eingetragen sein (Doppelbelegung).
            $persons = $db->prepare(
                'SELECT membership_id FROM shift_participations
                 WHERE tenant_id = ? AND slot_id = ? AND ended_at IS NULL'
                . hogcare_shift_lock($db)
            );
            $persons->execute([$tenantId, $id]);
            $personIds = $persons->fetchAll(PDO::FETCH_COLUMN);
            // Altbestand mit mehr als einer Person darf nicht wieder
            // als Ein-Personen-Schicht veroeffentlicht werden.
            if (count($personIds) > HOGCARE_SHIFT_CAPACITY) {
                throw new HogcareShiftException(
                    'Diese Schicht hat noch mehr als eine Person und kann nicht aktiviert werden. Bitte für jede Person einen eigenen Eintrag anlegen.',
                    409, 'capacity_below_occupancy'
                );
            }
            foreach ($personIds as $personId) {
                hogcare_shift_assert_person_free(
                    $db, $tenantId, (int)$personId,
                    (string)$slot['shift_date'], (string)$slot['starts_at'],
                    (string)$slot['ends_at'], $id
                );
            }
            $db->prepare(
                'UPDATE shift_slots SET is_active = 1, updated_by_membership_id = ? WHERE tenant_id = ? AND id = ?'
            )->execute([$actorMembershipId, $tenantId, $id]);
            hogcare_shift_audit($db, $tenantId, $actorUserId, 'shift.reactivated', $id, []);
        }
        $db->commit();
        return ['slotId' => $id, 'isActive' => true];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function hogcare_shift_join(
    PDO $db, int $tenantId, int $actorMembershipId, int $actorUserId, int $slotId
): array {
    $db->beginTransaction();
    try {
        hogcare_shift_write_actor($db, $tenantId, $actorMembershipId, $actorUserId, 'shifts.participate');
        $slot = hogcare_shift_slot($db, $tenantId, $slotId, true);
        if ($slot === null) {
            throw new HogcareShiftException('Schicht nicht gefunden.', 404, 'shift_not_found');
        }
        hogcare_shift_assert_open($slot);
        if (!hogcare_shift_participant_is_eligible($db, $tenantId, $actorMembershipId, true)) {
            throw new HogcareShiftException('Nur aktive Stationsleitung und Stationspersonal können teilnehmen.', 403, 'participate_forbidden');
        }
        $existing = $db->prepare(
            'SELECT id FROM shift_participations
             WHERE tenant_id = ? AND slot_id = ? AND membership_id = ? AND ended_at IS NULL LIMIT 1'
        );
        $existing->execute([$tenantId, $slotId, $actorMembershipId]);
        if ($existing->fetchColumn()) {
            throw new HogcareShiftException('Sie sind bereits für diese Schicht eingetragen.', 409, 'already_joined');
        }
        if (hogcare_shift_active_count($db, $tenantId, $slotId) >= HOGCARE_SHIFT_CAPACITY) {
            throw new HogcareShiftException('Diese Schicht hat bereits eine Person. Für eine weitere Person bitte einen eigenen Eintrag anlegen.', 409, 'shift_full');
        }
        hogcare_shift_assert_person_free(
            $db, $tenantId, $actorMembershipId,
            (string)$slot['shift_date'], (string)$slot['starts_at'], (string)$slot['ends_at'], $slotId
        );
        $db->prepare(
            'INSERT INTO shift_participations
                (tenant_id, slot_id, membership_id, assigned_by_membership_id)
             VALUES (?, ?, ?, ?)'
        )->execute([$tenantId, $slotId, $actorMembershipId, $actorMembershipId]);
        hogcare_shift_audit($db, $tenantId, $actorUserId, 'shift.self_joined', $slotId, [
            'membership_id' => $actorMembershipId,
        ]);
        $db->commit();
        return ['slotId' => $slotId, 'membershipId' => $actorMembershipId];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function hogcare_shift_leave(
    PDO $db, int $tenantId, int $actorMembershipId, int $actorUserId, array $data
): array {
    $slotId = $data['slotId'] ?? null;
    if (!is_int($slotId) || $slotId < 1) {
        throw new HogcareShiftException('Schicht nicht gefunden.', 404, 'shift_not_found');
    }
    $reason = hogcare_shift_validate_reason($data['reason'] ?? null);
    $db->beginTransaction();
    try {
        hogcare_shift_write_actor($db, $tenantId, $actorMembershipId, $actorUserId, 'shifts.participate');
        $slot = hogcare_shift_slot($db, $tenantId, $slotId, true);
        if ($slot === null) {
            throw new HogcareShiftException('Schicht nicht gefunden.', 404, 'shift_not_found');
        }
        hogcare_shift_assert_open($slot, false);
        if (!hogcare_shift_participant_is_eligible($db, $tenantId, $actorMembershipId, true)) {
            throw new HogcareShiftException('Nur aktive Stationsleitung und Stationspersonal können teilnehmen.', 403, 'participate_forbidden');
        }
        $stmt = $db->prepare(
            'UPDATE shift_participations SET ended_at = CURRENT_TIMESTAMP,
                ended_by_membership_id = ?, end_reason = ?
             WHERE tenant_id = ? AND slot_id = ? AND membership_id = ? AND ended_at IS NULL'
        );
        $stmt->execute([$actorMembershipId, 'self_leave', $tenantId, $slotId, $actorMembershipId]);
        if ($stmt->rowCount() !== 1) {
            throw new HogcareShiftException('Sie sind nicht für diese Schicht eingetragen.', 404, 'participation_not_found');
        }
        hogcare_shift_audit($db, $tenantId, $actorUserId, 'shift.self_left', $slotId, [
            'membership_id' => $actorMembershipId,
            'reason' => $reason,
        ]);
        $db->commit();
        return ['slotId' => $slotId, 'membershipId' => $actorMembershipId];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function hogcare_shift_assign(
    PDO $db, int $tenantId, int $actorMembershipId, int $actorUserId, array $data
): array {
    $slotId = $data['slotId'] ?? null;
    $memberId = $data['membershipId'] ?? null;
    if (!is_int($slotId) || $slotId < 1 || !is_int($memberId) || $memberId < 1) {
        throw new HogcareShiftException('Bitte eine Person auswählen.', 422, 'membership_invalid');
    }
    $db->beginTransaction();
    try {
        hogcare_shift_write_actor($db, $tenantId, $actorMembershipId, $actorUserId, 'shifts.assign', [$memberId]);
        $slot = hogcare_shift_slot($db, $tenantId, $slotId, true);
        if ($slot === null) {
            throw new HogcareShiftException('Schicht nicht gefunden.', 404, 'shift_not_found');
        }
        hogcare_shift_assert_open($slot);
        if (!hogcare_shift_participant_is_eligible($db, $tenantId, $memberId, true)) {
            throw new HogcareShiftException('Die Person ist nicht für Schichten berechtigt.', 422, 'membership_invalid');
        }
        $existing = $db->prepare(
            'SELECT id FROM shift_participations
             WHERE tenant_id = ? AND slot_id = ? AND membership_id = ? AND ended_at IS NULL LIMIT 1'
        );
        $existing->execute([$tenantId, $slotId, $memberId]);
        if ($existing->fetchColumn()) {
            throw new HogcareShiftException('Die Person ist bereits eingetragen.', 409, 'already_joined');
        }
        if (hogcare_shift_active_count($db, $tenantId, $slotId) >= HOGCARE_SHIFT_CAPACITY) {
            throw new HogcareShiftException('Diese Schicht hat bereits eine Person. Für eine weitere Person bitte einen eigenen Eintrag anlegen.', 409, 'shift_full');
        }
        hogcare_shift_assert_person_free(
            $db, $tenantId, $memberId,
            (string)$slot['shift_date'], (string)$slot['starts_at'], (string)$slot['ends_at'], $slotId
        );
        $db->prepare(
            'INSERT INTO shift_participations
                (tenant_id, slot_id, membership_id, assigned_by_membership_id)
             VALUES (?, ?, ?, ?)'
        )->execute([$tenantId, $slotId, $memberId, $actorMembershipId]);
        hogcare_shift_audit($db, $tenantId, $actorUserId, 'shift.assigned', $slotId, [
            'membership_id' => $memberId,
        ]);
        $db->commit();
        return ['slotId' => $slotId, 'membershipId' => $memberId];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function hogcare_shift_remove(
    PDO $db, int $tenantId, int $actorMembershipId, int $actorUserId, array $data
): array {
    $slotId = $data['slotId'] ?? null;
    $memberId = $data['membershipId'] ?? null;
    if (!is_int($slotId) || $slotId < 1 || !is_int($memberId) || $memberId < 1) {
        throw new HogcareShiftException('Schicht nicht gefunden.', 404, 'shift_not_found');
    }
    $reason = hogcare_shift_validate_reason($data['reason'] ?? null);
    $db->beginTransaction();
    try {
        hogcare_shift_write_actor($db, $tenantId, $actorMembershipId, $actorUserId, 'shifts.assign', [$memberId]);
        $slot = hogcare_shift_slot($db, $tenantId, $slotId, true);
        if ($slot === null) {
            throw new HogcareShiftException('Schicht nicht gefunden.', 404, 'shift_not_found');
        }
        hogcare_shift_assert_open($slot, false);
        $stmt = $db->prepare(
            "UPDATE shift_participations SET ended_at = CURRENT_TIMESTAMP,
                ended_by_membership_id = ?, end_reason = 'removed'
             WHERE tenant_id = ? AND slot_id = ? AND membership_id = ? AND ended_at IS NULL"
        );
        $stmt->execute([$actorMembershipId, $tenantId, $slotId, $memberId]);
        if ($stmt->rowCount() !== 1) {
            throw new HogcareShiftException('Eintrag nicht gefunden.', 404, 'participation_not_found');
        }
        hogcare_shift_audit($db, $tenantId, $actorUserId, 'shift.removed', $slotId, [
            'membership_id' => $memberId,
            'reason' => $reason,
        ]);
        $db->commit();
        return ['slotId' => $slotId, 'membershipId' => $memberId];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function hogcare_shift_list(PDO $db, int $tenantId, int $membershipId, array $roles, ?int $stationId = null, ?string $fromDate = null, ?string $toDate = null): array {
    // Begrenztes Fenster statt wachsender Gesamthistorie: ohne Angabe
    // 14 Tage zurueck (Berliner Datum) plus alle kuenftigen Slots.
    // Der Wochenkalender (#178) gibt sein sichtbares Fenster explizit
    // an (validiert in shifts.php), damit auch aeltere Wochen stimmen.
    $fromDate ??= (new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin')))
        ->modify('-14 days')->format('Y-m-d');
    $sql = 'SELECT s.*, st.name AS station_name, st.is_active AS station_is_active
        FROM shift_slots s JOIN stations st ON st.id = s.station_id AND st.tenant_id = s.tenant_id
        WHERE s.tenant_id = ? AND s.shift_date >= ?';
    $params = [$tenantId, $fromDate];
    if ($toDate !== null) {
        $sql .= ' AND s.shift_date <= ?';
        $params[] = $toDate;
    }
    if ($stationId !== null) {
        $sql .= ' AND s.station_id = ?';
        $params[] = $stationId;
    }
    $sql .= ' ORDER BY s.shift_date, s.starts_at, s.id';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $peopleBySlot = [];
    $participants = $db->prepare(
        'SELECT p.slot_id, p.membership_id, COALESCE(m.offboard_label, u.display_name) AS display_name
         FROM shift_participations p
         JOIN tenant_memberships m ON m.tenant_id = p.tenant_id AND m.id = p.membership_id
         JOIN users u ON u.id = m.user_id
         JOIN shift_slots s ON s.tenant_id = p.tenant_id AND s.id = p.slot_id
         WHERE p.tenant_id = ? AND p.ended_at IS NULL AND s.shift_date >= ?'
        . ($toDate !== null ? ' AND s.shift_date <= ?' : '')
        . ' ORDER BY p.slot_id, display_name, p.id'
    );
    $participants->execute($toDate !== null ? [$tenantId, $fromDate, $toDate] : [$tenantId, $fromDate]);
    foreach ($participants->fetchAll(PDO::FETCH_ASSOC) as $person) {
        $peopleBySlot[(int)$person['slot_id']][] = [
            'membershipId' => (int)$person['membership_id'],
            'displayName' => (string)$person['display_name'],
        ];
    }
    $slots = [];
    foreach ($rows as $row) {
        $id = (int)$row['id'];
        $people = $peopleBySlot[$id] ?? [];
        $memberIds = array_column($people, 'membershipId');
        // Altbestand kann noch capacity > 1 in der DB haben; nach
        // aussen gilt immer: ein Eintrag, eine Person.
        $capacity = HOGCARE_SHIFT_CAPACITY;
        $count = count($people);
        $past = hogcare_shift_is_past($row);
        $active = (bool)$row['is_active'];
        $stationActive = (bool)$row['station_is_active'];
        $slots[] = [
            'id' => $id,
            'seriesId' => empty($row['series_id']) ? null : (int)$row['series_id'],
            'stationId' => (int)$row['station_id'],
            'stationName' => (string)$row['station_name'],
            'date' => (string)$row['shift_date'],
            'label' => (string)$row['label'],
            'notes' => isset($row['notes']) && $row['notes'] !== null ? (string)$row['notes'] : null,
            'startsAt' => substr((string)$row['starts_at'], 0, 5),
            'endsAt' => substr((string)$row['ends_at'], 0, 5),
            'capacity' => $capacity,
            'occupied' => $count,
            'free' => $count === 0 ? 1 : 0,
            'isActive' => $active,
            'stationActive' => $stationActive,
            'isPast' => $past,
            'participants' => $people,
            'isJoined' => in_array($membershipId, $memberIds, true),
            // Admin allein darf verwalten/zuteilen, aber nicht teilnehmen:
            // Teilnahme braucht eine Stationsrolle (wie die Eligibility-Pruefung).
            'canJoin' => (in_array('stationsleitung', $roles, true) || in_array('stationspersonal', $roles, true))
                && $active && $stationActive && !$past && !in_array($membershipId, $memberIds, true) && $count === 0,
            'canLeave' => (in_array('stationsleitung', $roles, true) || in_array('stationspersonal', $roles, true))
                && $active && !$past && in_array($membershipId, $memberIds, true),
        ];
    }
    $result = ['slots' => $slots];
    if (hogcare_shift_roles_can($roles, 'shifts.assign')) {
        $members = $db->prepare(
            "SELECT DISTINCT m.id AS membership_id, COALESCE(m.offboard_label, u.display_name) AS display_name
             FROM tenant_memberships m
             JOIN users u ON u.id = m.user_id
             JOIN membership_roles r ON r.membership_id = m.id
             WHERE m.tenant_id = ? AND m.is_active = 1 AND m.offboarded_at IS NULL AND m.offboard_label IS NULL AND u.is_active = 1
               AND r.role_key IN ('stationsleitung', 'stationspersonal')
             ORDER BY display_name, m.id"
        );
        $members->execute([$tenantId]);
        $result['members'] = array_map(static fn(array $person): array => [
            'membershipId' => (int)$person['membership_id'],
            'displayName' => (string)$person['display_name'],
        ], $members->fetchAll(PDO::FETCH_ASSOC));
    } else {
        $result['members'] = [];
    }
    $result['canManage'] = hogcare_shift_roles_can($roles, 'shifts.manage');
    $result['canAssign'] = hogcare_shift_roles_can($roles, 'shifts.assign');
    return $result;
}
