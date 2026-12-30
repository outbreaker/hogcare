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
    // Ende aus dem Intervall (Zeitumstellung: nicht existierender
    // Beginn 02:30 wird 03:30, Ende 03:30 ist dann nicht +1 Tag).
    [, $endMinutes] = hogcare_shift_interval_minutes(
        (string)$slot['shift_date'],
        substr((string)$slot['starts_at'], 0, 5),
        substr((string)$slot['ends_at'], 0, 5)
    );
    $end = (new DateTimeImmutable('@' . ($endMinutes * 60)))->setTimezone($berlin);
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
    // Echte Epoch-Minuten aus Berliner Wandzeit (wie absMinutes im
    // Frontend): Zeitumstellungstage haben 23/25 Stunden, doppelte
    // Stunde zaehlt als Winterzeit, nicht existierende wird eine
    // Stunde vorgeschoben (PHP-Verhalten von DateTimeImmutable).
    $berlin = new DateTimeZone('Europe/Berlin');
    $start = new DateTimeImmutable($date . ' ' . substr($startsAt, 0, 5), $berlin);
    $endDate = substr($endsAt, 0, 5) < substr($startsAt, 0, 5)
        ? (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d')
        : $date;
    $end = new DateTimeImmutable($endDate . ' ' . substr($endsAt, 0, 5), $berlin);
    return [intdiv($start->getTimestamp(), 60), intdiv($end->getTimestamp(), 60)];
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

/**
 * Schicht-Bedarf (#211): Wochen-Template je Station (weekday
 * 1=Mo..7=So) plus Tages-Overrides. Ein Marker-Tag ersetzt das
 * Template seines Starttags vollstaendig, auch mit 0 Fenstern
 * (neutraler Tag). Ende < Start ist ein Uebernacht-Fenster und
 * endet am Folgetag; der Spill des Vortags bleibt wirksam, weil
 * der Marker nur den Starttag ersetzt. Effektiver Bedarf darf
 * sich nie ueberschneiden (Anschlusszeiten sind erlaubt):
 * - Template-Save: paarweise echte gemeinsame Starttage als
 *   Epoch-Intervalle pruefen (Normalwoche plus, falls im
 *   Geltungszeitraum, Fruehjahrs-/Herbst-Umstellung, inkl. Spill
 *   Sa->So und So->Mo) plus effektive Fenster um
 *   jeden Override-Tag der Station mit dem Vorschlag.
 * - Override-Save/-Reset: effektive Fenster Vortag/Tag/Folgetag
 *   (Reset kann das Template wieder wirksam machen und damit
 *   gegen einen Spill stossen, deshalb prueft er ebenfalls).
 * Hoechstens 12 Fenster je Station+Wochentag (Template) bzw. pro
 * Override-Tag. Template-Fenster haben einen Geltungszeitraum
 * (starts_on/ends_on, NULL = ohne Begrenzung; Formular-Default
 * Beginn und Ende heute): wirksam nur an Tagen im Zeitraum
 * (Starttag zaehlt, Uebernacht-Spill gehoert zum Starttag).
 * Ueberlappung/Limit zaehlen nur echte gemeinsame Starttage,
 * damit ein abgelaufenes Fenster durch ein neues ersetzt werden
 * kann und ein nur im Sommer gueltiges Fenster nicht an einer
 * Umstellungs-Kollision ausserhalb seines Zeitraums scheitert;
 * der Uebernacht-Spill ueber eine Periodengrenze zaehlt mit.
 * Nie wirksame Fenster (Wochentag kommt im Zeitraum nicht vor)
 * werden abgelehnt statt still gespeichert. Schreiben nur mit shifts.demand (Stationsleitung,
 * Admin via *), immer Transaktion + hogcare_shift_write_actor,
 * Audit in derselben Transaktion.
 * Sperrreihenfolge aller vier Schreibpfade (auch Delete): zuerst
 * die Vereinszeile ueber hogcare_write_actor (serialisiert je
 * Verein, kein TOCTOU zwischen Ueberlappungspruefung und Insert),
 * danach Station, Template-Zeilen, Override-Marker/Fenster.
 * Kein Pfad sperrt eine dieser Zeilen vor der Vereinszeile, sonst
 * koennten parallele Saves/Deletes verklemmen.
 */
const HOGCARE_SHIFT_DEMAND_MAX_WINDOWS = 12;
// Nur Bedarfs-Daten (Override-Tage, Template-Geltung) in diesem
// Jahresbereich: verhindert Marker in absurden Jahren (z. B. 9999).
// Die Schichtliste selbst ist nicht begrenzt (Bestandsschichten
// ausserhalb bleiben lesbar); ihre Override-Abfragen werden auf
// den Bereich geklemmt (siehe hogcare_shift_list).
const HOGCARE_SHIFT_DEMAND_MIN_YEAR = 2000;
const HOGCARE_SHIFT_DEMAND_MAX_YEAR = 2100;

function hogcare_shift_demand_actor(
    PDO $db, int $tenantId, int $actorMembershipId, int $actorUserId
): array {
    try {
        return hogcare_shift_write_actor(
            $db, $tenantId, $actorMembershipId, $actorUserId, 'shifts.demand'
        );
    } catch (HogcareShiftException $e) {
        if ($e->status === 403) {
            throw new HogcareShiftException(
                'Nur Admin und Stationsleitung dürfen den Bedarf festlegen.',
                403, 'demand_forbidden'
            );
        }
        throw $e;
    }
}

function hogcare_shift_demand_station_id(array $data): int {
    $stationId = $data['stationId'] ?? null;
    if (!is_int($stationId) || $stationId < 1) {
        throw new HogcareShiftException('Bitte eine Station auswählen.', 422, 'station_invalid');
    }
    return $stationId;
}

/** Syntaktisch gueltiges Datum (JJJJ-MM-TT), ohne Jahresbereich? */
function hogcare_shift_date_is_valid(string $date): bool {
    return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)
        && checkdate(
            (int)substr($date, 5, 2),
            (int)substr($date, 8, 2),
            (int)substr($date, 0, 4)
        );
}

/** Gueltiges Bedarfs-Datum im erlaubten Jahresbereich? */
function hogcare_shift_demand_date_in_range(string $date): bool {
    if (!hogcare_shift_date_is_valid($date)) {
        return false;
    }
    $year = (int)substr($date, 0, 4);
    return $year >= HOGCARE_SHIFT_DEMAND_MIN_YEAR
        && $year <= HOGCARE_SHIFT_DEMAND_MAX_YEAR;
}

function hogcare_shift_demand_date(array $data): string {
    $date = $data['date'] ?? $data['demandDate'] ?? null;
    if (!is_string($date) || !hogcare_shift_demand_date_in_range($date)) {
        throw new HogcareShiftException('Bitte ein gültiges Datum angeben.', 422, 'date_invalid');
    }
    return $date;
}

/** Ein Bedarfsfenster validieren (Template-Zeile oder Override-Fenster). */
function hogcare_shift_demand_window(array $data): array {
    $startsAt = $data['startsAt'] ?? null;
    $endsAt = $data['endsAt'] ?? null;
    foreach ([$startsAt, $endsAt] as $time) {
        if (!is_string($time) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time)) {
            throw new HogcareShiftException(
                'Bitte gültige Start- und Endzeiten angeben.', 422, 'time_invalid'
            );
        }
    }
    if ($startsAt === $endsAt) {
        throw new HogcareShiftException(
            'Start- und Endzeit dürfen nicht gleich sein. Eine Endzeit vor der Startzeit gilt für den Folgetag.',
            422, 'time_invalid'
        );
    }
    $minPersons = $data['minPersons'] ?? $data['min'] ?? null;
    $maxPersons = $data['maxPersons'] ?? $data['max'] ?? null;
    foreach ([$minPersons, $maxPersons] as $persons) {
        if (!is_int($persons) || $persons < 0 || $persons > 100) {
            throw new HogcareShiftException(
                'Bitte Mindest- und Höchstzahl als ganze Zahl von 0 bis 100 angeben.',
                422, 'persons_invalid'
            );
        }
    }
    if ($minPersons > $maxPersons) {
        throw new HogcareShiftException(
            'Die Mindestzahl darf nicht größer als die Höchstzahl sein.',
            422, 'persons_invalid'
        );
    }
    $notes = $data['notes'] ?? null;
    if ($notes !== null && !is_string($notes)) {
        throw new HogcareShiftException('Die Bemerkungen sind ungültig.', 422, 'notes_invalid');
    }
    $notes = $notes === null ? null : trim($notes);
    if ($notes === '') { $notes = null; }
    if ($notes !== null && mb_strlen($notes) > 500) {
        throw new HogcareShiftException(
            'Die Bemerkungen dürfen höchstens 500 Zeichen lang sein.', 422, 'notes_invalid'
        );
    }
    return [
        'startsAt' => $startsAt, 'endsAt' => $endsAt,
        'minPersons' => $minPersons, 'maxPersons' => $maxPersons,
        'notes' => $notes,
    ];
}

function hogcare_shift_demand_template_data(array $data): array {
    $id = $data['id'] ?? $data['templateId'] ?? $data['demandTemplateId'] ?? null;
    if ($id !== null && (!is_int($id) || $id < 1)) {
        throw new HogcareShiftException('Bedarf nicht gefunden.', 404, 'demand_not_found');
    }
    // Ein Fenster darf an beliebig vielen Wochentagen gelten
    // (weekdays); der einzelne weekday bleibt als Altform gueltig.
    // Gespeichert wird je Wochentag eine eigene Template-Zeile.
    $weekdays = $data['weekdays'] ?? null;
    if ($weekdays === null) {
        $weekdays = [$data['weekday'] ?? null];
    }
    if (!is_array($weekdays) || !array_is_list($weekdays) || $weekdays === []) {
        throw new HogcareShiftException(
            'Bitte mindestens einen Wochentag auswählen (Montag bis Sonntag).',
            422, 'weekday_invalid'
        );
    }
    foreach ($weekdays as $weekday) {
        if (!is_int($weekday) || $weekday < 1 || $weekday > 7) {
            throw new HogcareShiftException(
                'Bitte mindestens einen Wochentag auswählen (Montag bis Sonntag).',
                422, 'weekday_invalid'
            );
        }
    }
    $weekdays = array_values(array_unique($weekdays));
    sort($weekdays);
    // Geltungszeitraum: leer/fehlend = ohne Begrenzung (Bestand und
    // alte Clients gelten fuer alle Wochen), sonst gueltiges Datum
    // im erlaubten Jahresbereich, Ende nicht vor Beginn.
    $dates = [];
    foreach (['startsOn' => 'Beginn-Datum', 'endsOn' => 'Enddatum'] as $key => $label) {
        $value = $data[$key] ?? null;
        if ($value === '') { $value = null; }
        if ($value !== null
            && (!is_string($value) || !hogcare_shift_demand_date_in_range($value))) {
            throw new HogcareShiftException(
                "Bitte ein gültiges $label angeben.", 422, 'date_invalid'
            );
        }
        $dates[$key] = $value;
    }
    if ($dates['startsOn'] !== null && $dates['endsOn'] !== null
        && $dates['endsOn'] < $dates['startsOn']) {
        throw new HogcareShiftException(
            'Das Enddatum darf nicht vor dem Beginn-Datum liegen.',
            422, 'date_invalid'
        );
    }
    $window = hogcare_shift_demand_window($data);
    // Nie wirksame Fenster nicht still speichern: Kommt ein
    // gewaehlter Wochentag im Geltungszeitraum nicht vor (z. B.
    // Freitag bei Beginn=Ende=Mittwoch) oder ist sein einziges
    // Vorkommen der Fruehjahrs-Umstellungssonntag mit leerer
    // Dauer, wuerde die Zeile nie Bedarf erzeugen, aber andere
    // Fenster ueber Ueberlappung/Limit blockieren.
    foreach ($weekdays as $weekday) {
        if (!hogcare_shift_demand_template_has_occurrence(
            ['weekday' => $weekday, ...$dates, ...$window]
        )) {
            throw new HogcareShiftException(
                'Das Fenster wäre am ' . hogcare_shift_demand_weekday_name($weekday)
                . ' nie wirksam: Dieser Wochentag kommt im Geltungszeitraum'
                . ' nicht vor oder hat dort keine wirksame Dauer'
                . ' (Zeitumstellung). Bitte Enddatum verlängern oder'
                . ' Wochentag abwählen.',
                422, 'date_invalid'
            );
        }
    }
    return [
        'id' => $id,
        'stationId' => hogcare_shift_demand_station_id($data),
        'weekday' => $weekdays[0],
        'weekdays' => $weekdays,
        ...$dates,
        ...$window,
    ];
}

function hogcare_shift_demand_override_data(array $data): array {
    $stationId = hogcare_shift_demand_station_id($data);
    $date = hogcare_shift_demand_date($data);
    $windows = $data['windows'] ?? null;
    if ($windows === null && isset($data['startsAt'])) {
        // Einzelnes Fenster ohne windows-Liste als Ein-Fenster-Override.
        $windows = [$data];
    }
    if (!is_array($windows) || !array_is_list($windows)) {
        throw new HogcareShiftException(
            'Bitte die Bedarfsfenster für diesen Tag angeben (auch leer ist möglich).',
            422, 'windows_invalid'
        );
    }
    if (count($windows) > HOGCARE_SHIFT_DEMAND_MAX_WINDOWS) {
        throw new HogcareShiftException(
            'Es sind höchstens ' . HOGCARE_SHIFT_DEMAND_MAX_WINDOWS . ' Bedarfsfenster pro Tag möglich.',
            422, 'windows_invalid'
        );
    }
    $normalized = [];
    foreach ($windows as $window) {
        if (!is_array($window)) {
            throw new HogcareShiftException(
                'Ein Bedarfsfenster ist ungültig.', 422, 'windows_invalid'
            );
        }
        $normalizedWindow = hogcare_shift_demand_window($window);
        // Am Fruehjahrs-Umstellungstag wird die nicht existierende
        // Stunde vorgeschoben (02:30 -> 03:30): ein Fenster wie
        // 02:30-03:00 oder 02:30-03:30 haette an diesem konkreten
        // Tag keine wirksame Dauer und wuerde still als Override
        // ohne Bedarf gespeichert. Ablehnen statt wirkungslos
        // speichern (Template-Fenster bleiben erlaubt, sie gelten
        // in den uebrigen Wochen normal).
        [$intervalStart, $intervalEnd] = hogcare_shift_interval_minutes(
            $date, $normalizedWindow['startsAt'], $normalizedWindow['endsAt']
        );
        if ($intervalEnd <= $intervalStart) {
            throw new HogcareShiftException(
                'Das Bedarfsfenster ' . $normalizedWindow['startsAt'] . '–'
                . $normalizedWindow['endsAt'] . ' Uhr hat an diesem Tag keine '
                . 'wirksame Dauer (Zeitumstellung). Bitte Zeiten außerhalb '
                . 'der nicht existierenden Stunde wählen.',
                422, 'time_invalid'
            );
        }
        $normalized[] = $normalizedWindow;
    }
    return ['stationId' => $stationId, 'date' => $date, 'windows' => $normalized];
}

/**
 * Station des eigenen Vereins laden (fremd = 404). Beim Speichern
 * muss sie aktiv sein (409), Loeschen/Reset geht auch inaktiv,
 * damit Bedarf an stillgelegten Stationen aufraeumbar bleibt.
 */
function hogcare_shift_demand_station(
    PDO $db, int $tenantId, int $stationId, bool $requireActive
): array {
    $stmt = $db->prepare(
        'SELECT id, name, is_active FROM stations WHERE tenant_id = ? AND id = ? LIMIT 1'
        . hogcare_shift_lock($db)
    );
    $stmt->execute([$tenantId, $stationId]);
    $station = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$station) {
        throw new HogcareShiftException('Station nicht gefunden.', 404, 'station_not_found');
    }
    if ($requireActive && !(bool)$station['is_active']) {
        throw new HogcareShiftException('Die Station ist deaktiviert.', 409, 'station_inactive');
    }
    return $station;
}

function hogcare_shift_demand_normalize_template(array $row): array {
    return [
        'id' => (int)$row['id'],
        'stationId' => (int)$row['station_id'],
        'weekday' => (int)$row['weekday'],
        'startsOn' => ($row['starts_on'] ?? null) === null
            ? null : (string)$row['starts_on'],
        'endsOn' => ($row['ends_on'] ?? null) === null
            ? null : (string)$row['ends_on'],
        'startsAt' => substr((string)$row['starts_at'], 0, 5),
        'endsAt' => substr((string)$row['ends_at'], 0, 5),
        'minPersons' => (int)$row['min_persons'],
        'maxPersons' => (int)$row['max_persons'],
        'notes' => ($row['notes'] ?? null) === null ? null : (string)$row['notes'],
    ];
}

/** Template-Fenster an diesem Starttag wirksam (Zeitraum)? */
function hogcare_shift_demand_template_active_on(array $template, string $date): bool {
    $from = $template['startsOn'] ?? null;
    $until = $template['endsOn'] ?? null;
    return ($from === null || $date >= $from)
        && ($until === null || $date <= $until);
}

function hogcare_shift_demand_first_weekday_on_or_after(string $date, int $weekday): string {
    $current = (int)(new DateTimeImmutable($date))->format('N');
    return (new DateTimeImmutable($date))
        ->modify('+' . (($weekday - $current + 7) % 7) . ' days')->format('Y-m-d');
}

function hogcare_shift_demand_last_weekday_on_or_before(string $date, int $weekday): string {
    $current = (int)(new DateTimeImmutable($date))->format('N');
    return (new DateTimeImmutable($date))
        ->modify('-' . (($current - $weekday + 7) % 7) . ' days')->format('Y-m-d');
}

/**
 * Erster/letzter tatsaechlicher Starttag eines Template-Fensters
 * im Geltungszeitraum (null-Grenze = unbegrenzt), oder null, wenn
 * der gewaehlte Wochentag im Zeitraum gar nicht vorkommt.
 *
 * @return array{first: ?string, last: ?string}|null
 */
function hogcare_shift_demand_template_occurrence_range(array $template): ?array {
    $weekday = (int)($template['weekday'] ?? 0);
    if ($weekday < 1 || $weekday > 7) {
        return null;
    }
    $from = $template['startsOn'] ?? null;
    $until = $template['endsOn'] ?? null;
    $first = $from === null ? null
        : hogcare_shift_demand_first_weekday_on_or_after($from, $weekday);
    $last = $until === null ? null
        : hogcare_shift_demand_last_weekday_on_or_before($until, $weekday);
    if ($first !== null && $last !== null && $first > $last) {
        return null;
    }
    return ['first' => $first, 'last' => $last];
}

/**
 * Hat das Fenster mindestens einen wirksamen Starttag? Auch das
 * einzige Vorkommen darf nicht leer sein: So 02:30-03:00 nur am
 * Fruehjahrs-Umstellungssonntag hat keine wirksame Dauer (wie
 * beim Override abgelehnt). Geprueft werden erstes/letztes
 * Vorkommen und je eine Woche daneben; unbegrenzt gibt es immer
 * eine Normalwoche.
 */
function hogcare_shift_demand_template_has_occurrence(array $template): bool {
    $range = hogcare_shift_demand_template_occurrence_range($template);
    if ($range === null) {
        return false;
    }
    $candidates = [];
    if ($range['first'] !== null) {
        $candidates[] = $range['first'];
        $candidates[] = (new DateTimeImmutable($range['first']))
            ->modify('+7 days')->format('Y-m-d');
    }
    if ($range['last'] !== null) {
        $candidates[] = $range['last'];
        $candidates[] = (new DateTimeImmutable($range['last']))
            ->modify('-7 days')->format('Y-m-d');
    }
    if ($range['first'] === null && $range['last'] === null) {
        $candidates[] = (new DateTimeImmutable('2026-01-05'))
            ->modify('+' . ((int)$template['weekday'] - 1) . ' days')->format('Y-m-d');
    }
    foreach (array_unique($candidates) as $date) {
        if (($range['first'] !== null && $date < $range['first'])
            || ($range['last'] !== null && $date > $range['last'])) {
            continue;
        }
        [$start, $end] = hogcare_shift_interval_minutes(
            $date, $template['startsAt'], $template['endsAt']
        );
        if ($end > $start) {
            return true;
        }
    }
    return false;
}

/**
 * Hoechste Zahl gleichzeitig wirksamer Fenster desselben
 * Wochentags an einem Starttag des Kandidaten (Kandidat
 * mitgezaehlt). Nur echte gemeinsame Starttage zaehlen: Zwoelf
 * nacheinander abgelaufene Fenster plus ein langer Nachfolger
 * sind an keinem Tag mehr als zwei, obwohl sich alle
 * Geltungszeitraeume mit dem Nachfolger ueberschneiden.
 */
function hogcare_shift_demand_template_max_simultaneous(array $candidate, array $templates): int {
    $candidateRange = hogcare_shift_demand_template_occurrence_range($candidate);
    if ($candidateRange === null
        || !hogcare_shift_demand_template_has_occurrence($candidate)) {
        return 0;
    }
    $events = [];
    $addRange = static function (array $range) use (&$events, $candidateRange): void {
        $first = $range['first'] === null ? $candidateRange['first']
            : ($candidateRange['first'] === null ? $range['first']
            : max($range['first'], $candidateRange['first']));
        $last = $range['last'] === null ? $candidateRange['last']
            : ($candidateRange['last'] === null ? $range['last']
            : min($range['last'], $candidateRange['last']));
        if ($first !== null && $last !== null && $first > $last) {
            return;
        }
        $events[] = [$first, 1];
        if ($last !== null) {
            $events[] = [(new DateTimeImmutable($last))
                ->modify('+1 day')->format('Y-m-d'), -1];
        }
    };
    $addRange($candidateRange);
    foreach ($templates as $entry) {
        if ((int)$entry['weekday'] !== (int)$candidate['weekday']) {
            continue;
        }
        $range = hogcare_shift_demand_template_occurrence_range($entry);
        // Nie wirksame (tote) Fenster zaehlen nicht mit.
        if ($range !== null && hogcare_shift_demand_template_has_occurrence($entry)) {
            $addRange($range);
        }
    }
    // Unbegrenzter Beginn (-unendlich) zuerst, Enden vor Beginnen
    // am selben Tag.
    usort($events, static function (array $a, array $b): int {
        if ($a[0] === null || $b[0] === null) {
            return ($a[0] === null ? -1 : 1) <=> ($b[0] === null ? -1 : 1);
        }
        return $a[0] <=> $b[0] ?: $a[1] <=> $b[1];
    });
    $current = 0;
    $maximum = 0;
    foreach ($events as [, $delta]) {
        $current += $delta;
        $maximum = max($maximum, $current);
    }
    return $maximum;
}

function hogcare_shift_demand_normalize_override(array $row): array {
    return [
        'id' => (int)$row['id'],
        'stationId' => (int)$row['station_id'],
        'date' => (string)$row['demand_date'],
        'startsAt' => substr((string)$row['starts_at'], 0, 5),
        'endsAt' => substr((string)$row['ends_at'], 0, 5),
        'minPersons' => (int)$row['min_persons'],
        'maxPersons' => (int)$row['max_persons'],
        'notes' => ($row['notes'] ?? null) === null ? null : (string)$row['notes'],
    ];
}

function hogcare_shift_demand_template_row(
    PDO $db, int $tenantId, int $id, bool $forUpdate = false
): ?array {
    $stmt = $db->prepare(
        'SELECT * FROM shift_demand_templates WHERE tenant_id = ? AND id = ? LIMIT 1'
        . ($forUpdate ? hogcare_shift_lock($db) : '')
    );
    $stmt->execute([$tenantId, $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? hogcare_shift_demand_normalize_template($row) : null;
}

function hogcare_shift_demand_templates_for_station(
    PDO $db, int $tenantId, int $stationId, bool $forUpdate = false
): array {
    $stmt = $db->prepare(
        'SELECT * FROM shift_demand_templates
         WHERE tenant_id = ? AND station_id = ? ORDER BY weekday, starts_at, id'
        . ($forUpdate ? hogcare_shift_lock($db) : '')
    );
    $stmt->execute([$tenantId, $stationId]);
    return array_map(
        'hogcare_shift_demand_normalize_template',
        $stmt->fetchAll(PDO::FETCH_ASSOC)
    );
}

/**
 * Override-Zustand einer Station: Marker-Tage plus Fenster je Tag.
 * Ohne Datumsgrenzen alle Tage (Template-Save prueft gegen alle),
 * mit Grenzen nur das Fenster. Fenster ohne Marker (Altbestand/
 * Fremdschreiben) sind nicht wirksam und werden ignoriert.
 *
 * @return array{days: array<string, true>, windowsByDate: array<string, array>}
 */
function hogcare_shift_demand_override_state(
    PDO $db, int $tenantId, int $stationId,
    ?string $fromDate = null, ?string $toDate = null, bool $forUpdate = false
): array {
    $lock = $forUpdate ? hogcare_shift_lock($db) : '';
    $range = '';
    $params = [$tenantId, $stationId];
    if ($fromDate !== null && $toDate !== null) {
        $range = ' AND demand_date BETWEEN ? AND ?';
        $params[] = $fromDate;
        $params[] = $toDate;
    }
    $stmt = $db->prepare(
        'SELECT demand_date FROM shift_demand_override_days
         WHERE tenant_id = ? AND station_id = ?' . $range
        . ' ORDER BY demand_date' . $lock
    );
    $stmt->execute($params);
    $days = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $date) {
        $days[(string)$date] = true;
    }
    $stmt = $db->prepare(
        'SELECT * FROM shift_demand_overrides
         WHERE tenant_id = ? AND station_id = ?' . $range
        . ' ORDER BY demand_date, starts_at, id' . $lock
    );
    $stmt->execute($params);
    $windowsByDate = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $window = hogcare_shift_demand_normalize_override($row);
        if (isset($days[$window['date']])) {
            $windowsByDate[$window['date']][] = $window;
        }
    }
    return ['days' => $days, 'windowsByDate' => $windowsByDate];
}

/** Minuten ab Mitternacht aus HH:MM. */
function hogcare_shift_demand_minute(string $time): int {
    return (int)substr($time, 0, 2) * 60 + (int)substr($time, 3, 2);
}

function hogcare_shift_demand_weekday_name(int $weekday): string {
    return [1 => 'Montag', 2 => 'Dienstag', 3 => 'Mittwoch', 4 => 'Donnerstag',
        5 => 'Freitag', 6 => 'Samstag', 7 => 'Sonntag'][$weekday] ?? 'Wochentag';
}

/** Ortsangabe eines Fensters fuer die Ueberlappungsmeldung. */
function hogcare_shift_demand_window_label(string $source, array $window): string {
    return $source . ' ' . $window['startsAt'] . '–' . $window['endsAt'] . ' Uhr';
}

function hogcare_shift_demand_overlap(
    ?string $windowLabel = null, ?string $collidingLabel = null, ?string $stationName = null
): HogcareShiftException {
    $detail = '';
    if ($windowLabel !== null && $collidingLabel !== null) {
        $detail = ': ' . $windowLabel . ' kollidiert mit ' . $collidingLabel;
        if ($stationName !== null && trim($stationName) !== '') {
            $detail .= ' (Station: ' . trim($stationName) . ')';
        }
    }
    return new HogcareShiftException(
        'Bedarfsfenster überschneiden sich' . $detail
        . '. Bitte Zeiten so wählen, dass sie sich nicht überlappen (Anschlusszeiten sind möglich).',
        422, 'demand_overlap'
    );
}

/**
 * Intervalle [Start, Ende, Label] in Minuten: Ueberschneidung
 * ablehnen und beide kollidierenden Fenster mit Quelle/Zeit
 * (und Station, falls bekannt) benennen.
 */
function hogcare_shift_demand_assert_intervals_free(array $intervals, ?string $stationName = null): void {
    // Fenster, die an einem Fruehjahrs-Umstellungstag durch die
    // vorgeschobene nicht existierende Stunde leer/negativ werden
    // (z. B. So 02:30-03:00), haben an diesem Tag keine wirksame
    // Zeit und koennen nichts ueberschneiden.
    $intervals = array_values(array_filter(
        $intervals,
        static fn(array $interval): bool => $interval[1] > $interval[0]
    ));
    usort($intervals, static fn(array $a, array $b): int => $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);
    $blocking = null;
    foreach ($intervals as $interval) {
        [$start, $end] = $interval;
        if ($blocking !== null && $start < $blocking[1]) {
            throw hogcare_shift_demand_overlap(
                $interval[2] ?? 'Bedarfsfenster',
                $blocking[2] ?? 'Bedarfsfenster',
                $stationName
            );
        }
        if ($blocking === null || $end > $blocking[1]) {
            $blocking = $interval;
        }
    }
}

/** Letzter Sonntag im Maerz/Oktober (Europe/Berlin-Umstellung). */
function hogcare_shift_demand_transition_sunday(int $year, int $month): string {
    $lastDay = $month === 3 ? "$year-03-31" : "$year-10-31";
    return hogcare_shift_demand_last_weekday_on_or_before($lastDay, 7);
}

/**
 * Repraesentative gemeinsame Starttage zweier Template-Fenster:
 * Starttage des Kandidaten, an denen auch das andere Fenster
 * (gleicher oder Nachbar-Wochentag, Uebernacht-Spill auch ueber
 * die Periodengrenze) wirksam ist. Geprueft werden die ersten/
 * letzten gemeinsamen Starttage (enthalten eine Normalwoche,
 * sobald es eine gibt) plus je ein Fruehjahrs-/Herbst-
 * Umstellungs-Starttag, falls ein solcher im gemeinsamen
 * Geltungsbereich liegt. So kollidiert ein nur im Sommer
 * gueltiges Fenster nicht mit einer Umstellungs-Kollision im
 * Maerz/Oktober, und Zeitraeume, die sich nur an einem anderen
 * Wochentag ueberschneiden, erzeugen keine Kollision.
 *
 * @return array<int, array{0: string, 1: string}> [Kandidat-Tag, anderer Tag]
 */
function hogcare_shift_demand_template_pair_sample_dates(array $candidate, array $entry): array {
    $weekday = (int)$candidate['weekday'];
    $otherWeekday = (int)$entry['weekday'];
    // Abstand Kandidat-Starttag -> anderer Starttag (-1/0/+1, sonst
    // koennen sich Fenster unter 24 Stunden nie erreichen).
    $delta = ($otherWeekday - $weekday + 7) % 7;
    if ($delta > 3) {
        $delta -= 7;
    }
    if (abs($delta) > 1) {
        return [];
    }
    $shift = static fn(?string $date, int $days): ?string => $date === null ? null
        : (new DateTimeImmutable($date))
            ->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
    $loCandidates = array_filter([
        $candidate['startsOn'] ?? null,
        $shift($entry['startsOn'] ?? null, -$delta),
    ]);
    $hiCandidates = array_filter([
        $candidate['endsOn'] ?? null,
        $shift($entry['endsOn'] ?? null, -$delta),
    ]);
    $lo = $loCandidates === [] ? null : max($loCandidates);
    $hi = $hiCandidates === [] ? null : min($hiCandidates);
    if ($lo !== null && $hi !== null && $lo > $hi) {
        return [];
    }
    $samples = [];
    $addSample = static function (?string $date) use (&$samples, $weekday, $lo, $hi): void {
        if ($date !== null
            && (int)(new DateTimeImmutable($date))->format('N') === $weekday
            && ($lo === null || $date >= $lo)
            && ($hi === null || $date <= $hi)) {
            $samples[$date] = true;
        }
    };
    if ($lo !== null) {
        $first = hogcare_shift_demand_first_weekday_on_or_after($lo, $weekday);
        $addSample($first);
        $addSample($shift($first, 7));
    }
    if ($hi !== null) {
        $last = hogcare_shift_demand_last_weekday_on_or_before($hi, $weekday);
        $addSample($last);
        $addSample($shift($last, -7));
    }
    if ($lo === null && $hi === null) {
        $addSample($shift('2026-01-05', $weekday - 1));
    }
    // Umstellungs-Starttage: Kandidat-Starttag am Umstellungs-
    // wochenende (Sa/So/Mo danach). Bei langem/unbegrenztem
    // Zeitraum genuegt ein Jahr (Geometrie jedes Jahr gleich),
    // bei kurzem werden alle Jahre des Zeitraums geprueft.
    $spanDays = $lo !== null && $hi !== null
        ? (int)(new DateTimeImmutable($lo))->diff(new DateTimeImmutable($hi))->days
        : null;
    if ($spanDays !== null && $spanDays <= 800) {
        $years = range((int)substr($lo, 0, 4) - 1, (int)substr($hi, 0, 4) + 1);
    } elseif ($lo !== null) {
        $years = [(int)substr($lo, 0, 4), (int)substr($lo, 0, 4) + 1];
    } elseif ($hi !== null) {
        $years = [(int)substr($hi, 0, 4) - 1, (int)substr($hi, 0, 4)];
    } else {
        $years = [2026];
    }
    // Abstand Umstellungs-Sonntag -> Kandidat-Wochentag (Mo danach).
    $sundayDelta = $weekday === 7 ? 0 : ($weekday === 1 ? 1 : $weekday - 7);
    foreach ($years as $year) {
        foreach ([3, 10] as $month) {
            $addSample($shift(
                hogcare_shift_demand_transition_sunday($year, $month), $sundayDelta
            ));
        }
    }
    $dates = array_keys($samples);
    sort($dates);
    return array_map(
        static fn(string $date): array => [$date, $shift($date, $delta)],
        $dates
    );
}

/**
 * Template-Fenster paarweise als echte Zeitpunkte an tatsaechlich
 * gemeinsamen Starttagen pruefen. Eine reine Wandzeit-Woche
 * uebersieht Kollisionen an den Umstellungssonntagen: Sa 23:00-
 * So 02:30 endet im Fruehjahr wirksam 03:30 und stoesst damit
 * gegen So 03:00-04:00, obwohl die Wandzeiten frei aussehen.
 * Eine reine Zeitraum-Pruefung wuerde umgekehrt Fenster ablehnen,
 * die nie am selben Tag wirksam sind (nur Sommer, Ueberschneidung
 * nur an einem anderen Wochentag) und den Uebernacht-Spill ueber
 * eine Periodengrenze uebersehen (Sa-Fenster nur Samstag, So-
 * Fenster nur Sonntag).
 */
function hogcare_shift_demand_assert_template_week_free(array $templates, ?string $stationName = null): void {
    $templates = array_values($templates);
    foreach ($templates as $index => $template) {
        foreach (array_slice($templates, $index + 1) as $other) {
            $samples = hogcare_shift_demand_template_pair_sample_dates($template, $other);
            foreach ($samples as [$date, $otherDate]) {
                hogcare_shift_demand_assert_intervals_free([
                    [
                        ...hogcare_shift_interval_minutes(
                            $date, $template['startsAt'], $template['endsAt']
                        ),
                        hogcare_shift_demand_window_label(
                            'Template ' . hogcare_shift_demand_weekday_name((int)$template['weekday']),
                            $template
                        ),
                    ],
                    [
                        ...hogcare_shift_interval_minutes(
                            $otherDate, $other['startsAt'], $other['endsAt']
                        ),
                        hogcare_shift_demand_window_label(
                            'Template ' . hogcare_shift_demand_weekday_name((int)$other['weekday']),
                            $other
                        ),
                    ],
                ], $stationName);
            }
        }
    }
}

/**
 * Effektive Fenster fuer die gegebenen Starttage materialisieren:
 * Marker-Tag = Override-Fenster (ggf. keine), sonst Template des
 * Wochentags. Rueckgabe absolute Minuten-Intervalle mit Label
 * (Override mit Datum, Template mit Wochentag).
 */
function hogcare_shift_demand_effective_intervals(
    array $templates, array $days, array $windowsByDate, array $startDates
): array {
    $intervals = [];
    foreach ($startDates as $date) {
        $weekday = (int)(new DateTimeImmutable($date))->format('N');
        if (isset($days[$date])) {
            $windows = $windowsByDate[$date] ?? [];
            $source = 'Override ' . (new DateTimeImmutable($date))->format('d.m.Y');
        } else {
            $windows = array_values(array_filter(
                $templates,
                static fn(array $template): bool => (int)$template['weekday'] === $weekday
                    && hogcare_shift_demand_template_active_on($template, $date)
            ));
            $source = 'Template ' . hogcare_shift_demand_weekday_name($weekday);
        }
        foreach ($windows as $window) {
            $intervals[] = [
                ...hogcare_shift_interval_minutes(
                    $date, $window['startsAt'], $window['endsAt']
                ),
                hogcare_shift_demand_window_label($source, $window),
            ];
        }
    }
    return $intervals;
}

/**
 * Effektiven Bedarf um jeden Mittelpunkt-Tag pruefen: Fenster mit
 * Start Vortag/Tag/Folgetag decken jeden Spill ab (Fenster sind
 * kuerzer als 24 Stunden, weiter entfernte Starttage koennen sich
 * nicht mehr erreichen).
 */
function hogcare_shift_demand_assert_effective_free(
    array $templates, array $days, array $windowsByDate, array $centerDates,
    ?string $stationName = null
): void {
    foreach (array_unique($centerDates) as $center) {
        $day = new DateTimeImmutable($center);
        $startDates = [
            $day->modify('-1 day')->format('Y-m-d'),
            $center,
            $day->modify('+1 day')->format('Y-m-d'),
        ];
        hogcare_shift_demand_assert_intervals_free(
            hogcare_shift_demand_effective_intervals(
                $templates, $days, $windowsByDate, $startDates
            ),
            $stationName
        );
    }
}

/**
 * Effektive Fenster, die an einem Tag starten: Override-Fenster
 * bei Marker, sonst Template-Fenster des Wochentags. Fuer das
 * Audit von Override-Save/-Reset, damit der ersetzte bzw. wieder
 * wirksame Template-Stand sichtbar ist (der Spill des Vortags
 * bleibt unveraendert und gehoert nicht dazu).
 */
function hogcare_shift_demand_effective_windows(
    array $templates, array $days, array $windowsByDate, string $date
): array {
    if (isset($days[$date])) {
        return array_values($windowsByDate[$date] ?? []);
    }
    $weekday = (int)(new DateTimeImmutable($date))->format('N');
    return array_values(array_filter(
        $templates,
        static fn(array $template): bool => (int)$template['weekday'] === $weekday
            && hogcare_shift_demand_template_active_on($template, $date)
    ));
}

/**
 * Audit-Metadaten, Alt/Neu rekonstruierbar, ohne notes/PII:
 * Summen/Zahlen wie bisher, dazu beim Template Station/Wochentag/
 * Zeiten (Minuten ab Mitternacht) alt und neu (null = kein Fenster,
 * also Anlegen ohne Altstand bzw. Loeschen ohne Neustand) und beim
 * Override die Fenster als Code-Liste wHHMM-HHMM-min-max
 * (Uebernacht: Ende kleiner als Start), zusaetzlich die effektiven
 * Fenster alt/neu (previous_effective_windows/effective_windows),
 * damit ein ersetztes bzw. wieder wirksames Template im Audit
 * steht. Der Sanitizer in bootstrap.php laesst genau diese
 * Schluessel/Codes durch.
 */
function hogcare_shift_demand_audit_metadata(
    ?int $stationId, string $scope, array $windows, array $previousWindows,
    array $extra = []
): array {
    $sum = static fn(array $list, string $key): int => array_sum(array_map(
        static fn(array $window): int => (int)$window[$key], $list
    ));
    return [
        'station_id' => $stationId,
        'scope' => $scope,
        'min_count' => $sum($windows, 'minPersons'),
        'max_count' => $sum($windows, 'maxPersons'),
        'previous_min_count' => $sum($previousWindows, 'minPersons'),
        'previous_max_count' => $sum($previousWindows, 'maxPersons'),
        'window_count' => count($windows),
        'previous_window_count' => count($previousWindows),
        ...$extra,
    ];
}

function hogcare_shift_demand_template_audit_metadata(?array $window, ?array $previous): array {
    return hogcare_shift_demand_audit_metadata(
        $window['stationId'] ?? null, 'template',
        $window === null ? [] : [$window],
        $previous === null ? [] : [$previous],
        [
            'previous_station_id' => $previous['stationId'] ?? null,
            'weekday' => $window['weekday'] ?? null,
            'previous_weekday' => $previous['weekday'] ?? null,
            'start_minute' => $window === null ? null
                : hogcare_shift_demand_minute($window['startsAt']),
            'end_minute' => $window === null ? null
                : hogcare_shift_demand_minute($window['endsAt']),
            'previous_start_minute' => $previous === null ? null
                : hogcare_shift_demand_minute($previous['startsAt']),
            'previous_end_minute' => $previous === null ? null
                : hogcare_shift_demand_minute($previous['endsAt']),
            // Geltungszeitraum als JJJJMMTT-Zahl (null = unbegrenzt).
            'starts_on' => ($window['startsOn'] ?? null) === null ? null
                : (int)str_replace('-', '', $window['startsOn']),
            'ends_on' => ($window['endsOn'] ?? null) === null ? null
                : (int)str_replace('-', '', $window['endsOn']),
            'previous_starts_on' => ($previous['startsOn'] ?? null) === null ? null
                : (int)str_replace('-', '', $previous['startsOn']),
            'previous_ends_on' => ($previous['endsOn'] ?? null) === null ? null
                : (int)str_replace('-', '', $previous['endsOn']),
        ]
    );
}

function hogcare_shift_demand_override_audit_metadata(
    int $stationId, array $windows, array $previousWindows,
    array $effectiveWindows, array $previousEffectiveWindows
): array {
    $codes = static fn(array $list): array => array_map(
        static fn(array $window): string => 'w'
            . str_replace(':', '', $window['startsAt']) . '-'
            . str_replace(':', '', $window['endsAt']) . '-'
            . (int)$window['minPersons'] . '-' . (int)$window['maxPersons'],
        $list
    );
    return hogcare_shift_demand_audit_metadata(
        $stationId, 'override', $windows, $previousWindows,
        [
            'windows' => $codes($windows),
            'previous_windows' => $codes($previousWindows),
            'effective_windows' => $codes($effectiveWindows),
            'previous_effective_windows' => $codes($previousEffectiveWindows),
        ]
    );
}

/**
 * Demand-Schreibtransaktion begrenzt wiederholen, wenn MySQL sie
 * als Deadlock-Opfer zurueckrollt (1213) oder eine Sperre zu lange
 * wartet (1205). Innerhalb eines Vereins serialisiert die
 * Vereinszeile alles; Deadlocks bleiben vereinsuebergreifend
 * moeglich (Gap-Locks leerer Scan-Bereiche zweier Vereine,
 * globale User-Zeile gegen Mitglieder-Pfade eines anderen
 * Vereins). Alle vier Operationen sind Vollzustands-Saves bzw.
 * Deletes, nach dem Rollback ist ein erneuter Lauf gefahrlos.
 * Andere Fehler (Validierung, Rechte) werden nicht wiederholt.
 */
function hogcare_shift_demand_retry(PDO $db, callable $operation): array {
    $attempt = 0;
    while (true) {
        try {
            return $operation();
        } catch (PDOException $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $driverCode = (int)($e->errorInfo[1] ?? 0);
            $retryable = $driverCode === 1213 || $driverCode === 1205
                || (string)$e->getCode() === '40001';
            if (!$retryable || ++$attempt >= 3) {
                throw $e;
            }
            usleep(50000 * $attempt);
        }
    }
}

function hogcare_shift_demand_template_save(
    PDO $db, int $tenantId, int $actorMembershipId, int $actorUserId, array $data
): array {
    return hogcare_shift_demand_retry($db, static fn(): array =>
        hogcare_shift_demand_template_save_once(
            $db, $tenantId, $actorMembershipId, $actorUserId, $data
        ));
}

function hogcare_shift_demand_template_delete(
    PDO $db, int $tenantId, int $actorMembershipId, int $actorUserId, array $data
): array {
    return hogcare_shift_demand_retry($db, static fn(): array =>
        hogcare_shift_demand_template_delete_once(
            $db, $tenantId, $actorMembershipId, $actorUserId, $data
        ));
}

function hogcare_shift_demand_override_save(
    PDO $db, int $tenantId, int $actorMembershipId, int $actorUserId, array $data
): array {
    return hogcare_shift_demand_retry($db, static fn(): array =>
        hogcare_shift_demand_override_save_once(
            $db, $tenantId, $actorMembershipId, $actorUserId, $data
        ));
}

function hogcare_shift_demand_override_reset(
    PDO $db, int $tenantId, int $actorMembershipId, int $actorUserId, array $data
): array {
    return hogcare_shift_demand_retry($db, static fn(): array =>
        hogcare_shift_demand_override_reset_once(
            $db, $tenantId, $actorMembershipId, $actorUserId, $data
        ));
}

function hogcare_shift_demand_template_save_once(
    PDO $db, int $tenantId, int $actorMembershipId, int $actorUserId, array $data
): array {
    $demand = hogcare_shift_demand_template_data($data);
    $db->beginTransaction();
    try {
        hogcare_shift_demand_actor($db, $tenantId, $actorMembershipId, $actorUserId);
        $station = hogcare_shift_demand_station($db, $tenantId, $demand['stationId'], true);
        $existing = null;
        if ($demand['id'] !== null) {
            $existing = hogcare_shift_demand_template_row($db, $tenantId, $demand['id'], true);
            if ($existing === null) {
                throw new HogcareShiftException('Bedarf nicht gefunden.', 404, 'demand_not_found');
            }
        }
        // Vorschlag = Templates der Zielstation ohne die eigene Zeile
        // (beim Stationswechsel faellt sie an der alten Station weg,
        // das kann keine Ueberschneidung erzeugen) plus je eine Zeile
        // pro gewaehltem Wochentag: alle Tage werden atomar in dieser
        // Transaktion angelegt/aktualisiert oder gar keiner.
        $existingTemplates = array_values(array_filter(
            hogcare_shift_demand_templates_for_station($db, $tenantId, $demand['stationId'], true),
            static fn(array $template): bool => $template['id'] !== $demand['id']
        ));
        $proposed = $existingTemplates;
        $proposedRows = [];
        foreach ($demand['weekdays'] as $weekday) {
            $row = $demand;
            unset($row['weekdays']);
            $row['weekday'] = $weekday;
            $proposedRows[] = $row;
            $proposed[] = $row;
        }
        // Limit je Station+Wochentag wie beim Override pro Tag:
        // der Vorschlag (eigene Zeile schon herausgefiltert) darf in
        // keiner gewaehlten Gruppe ueber 12 Fenster kommen; ein
        // Update in derselben vollen Gruppe bleibt damit erlaubt.
        foreach ($demand['weekdays'] as $weekday) {
            // Nur gleichzeitig wirksame Fenster zaehlen (echte
            // gemeinsame Starttage): nacheinander abgelaufene
            // Fenster blockieren keinen langen Nachfolger.
            $candidate = $demand;
            unset($candidate['weekdays']);
            $candidate['weekday'] = $weekday;
            $groupCount = hogcare_shift_demand_template_max_simultaneous(
                $candidate, $existingTemplates
            );
            if ($groupCount > HOGCARE_SHIFT_DEMAND_MAX_WINDOWS) {
                throw new HogcareShiftException(
                    'Es sind höchstens ' . HOGCARE_SHIFT_DEMAND_MAX_WINDOWS
                    . ' Bedarfsfenster pro Station und Wochentag möglich ('
                    . hogcare_shift_demand_weekday_name($weekday) . ').',
                    422, 'windows_invalid'
                );
            }
        }
        hogcare_shift_demand_assert_template_week_free($proposed, (string)$station['name']);
        // Zusaetzlich gegen alle Override-Tage der Station: ein
        // Template-Fenster darf weder in einen Override-Tag spillen
        // noch mit einem Override-Spill in den Folgetag stossen.
        $state = hogcare_shift_demand_override_state(
            $db, $tenantId, $demand['stationId'], null, null, true
        );
        hogcare_shift_demand_assert_effective_free(
            $proposed, $state['days'], $state['windowsByDate'],
            array_keys($state['days']), (string)$station['name']
        );
        // Erste Zeile: vorhandenes Fenster aktualisieren (es wandert
        // auf den ersten gewaehlten Wochentag), weitere gewaehlte
        // Wochentage bekommen neue Zeilen mit denselben Werten.
        $saved = [];
        foreach ($proposedRows as $index => $row) {
            if ($existing !== null && $index === 0) {
                $id = $existing['id'];
                $db->prepare(
                    'UPDATE shift_demand_templates
                     SET station_id = ?, weekday = ?, starts_on = ?, ends_on = ?,
                         starts_at = ?, ends_at = ?,
                         min_persons = ?, max_persons = ?, notes = ?,
                         updated_by_membership_id = ?
                     WHERE tenant_id = ? AND id = ?'
                )->execute([
                    $row['stationId'], $row['weekday'],
                    $row['startsOn'], $row['endsOn'],
                    $row['startsAt'], $row['endsAt'],
                    $row['minPersons'], $row['maxPersons'], $row['notes'],
                    $actorMembershipId, $tenantId, $id,
                ]);
                $previous = $existing;
            } else {
                $db->prepare(
                    'INSERT INTO shift_demand_templates
                        (tenant_id, station_id, weekday, starts_on, ends_on,
                         starts_at, ends_at, min_persons, max_persons, notes,
                         created_by_membership_id, updated_by_membership_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([
                    $tenantId, $row['stationId'], $row['weekday'],
                    $row['startsOn'], $row['endsOn'],
                    $row['startsAt'], $row['endsAt'],
                    $row['minPersons'], $row['maxPersons'], $row['notes'],
                    $actorMembershipId, $actorMembershipId,
                ]);
                $id = (int)$db->lastInsertId();
                $previous = null;
            }
            hogcare_audit_log(
                $db, $tenantId, $actorUserId, 'shift_demand.template_saved',
                'shift_demand_template', $id,
                hogcare_shift_demand_template_audit_metadata($row, $previous)
            );
            $saved[] = [
                'id' => $id, 'templateId' => $id,
                'stationId' => $row['stationId'], 'weekday' => $row['weekday'],
                'startsOn' => $row['startsOn'], 'endsOn' => $row['endsOn'],
                'startsAt' => $row['startsAt'], 'endsAt' => $row['endsAt'],
                'minPersons' => $row['minPersons'], 'maxPersons' => $row['maxPersons'],
                'notes' => $row['notes'],
            ];
        }
        $db->commit();
        return [
            ...$saved[0],
            'ids' => array_column($saved, 'id'),
            'weekdays' => $demand['weekdays'],
            'templates' => $saved,
        ];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function hogcare_shift_demand_template_delete_once(
    PDO $db, int $tenantId, int $actorMembershipId, int $actorUserId, array $data
): array {
    $id = $data['id'] ?? $data['templateId'] ?? $data['demandTemplateId'] ?? null;
    if (!is_int($id) || $id < 1) {
        throw new HogcareShiftException('Bedarf nicht gefunden.', 404, 'demand_not_found');
    }
    $db->beginTransaction();
    try {
        hogcare_shift_demand_actor($db, $tenantId, $actorMembershipId, $actorUserId);
        // Auch an inaktiver Station erlaubt (Aufraeumen); Entfernen
        // kann keine Ueberschneidung erzeugen.
        $existing = hogcare_shift_demand_template_row($db, $tenantId, $id, true);
        if ($existing === null) {
            throw new HogcareShiftException('Bedarf nicht gefunden.', 404, 'demand_not_found');
        }
        $db->prepare(
            'DELETE FROM shift_demand_templates WHERE tenant_id = ? AND id = ?'
        )->execute([$tenantId, $id]);
        hogcare_audit_log(
            $db, $tenantId, $actorUserId, 'shift_demand.template_deleted',
            'shift_demand_template', $id,
            hogcare_shift_demand_template_audit_metadata(null, $existing)
        );
        $db->commit();
        return [
            'id' => $id, 'templateId' => $id,
            'stationId' => $existing['stationId'], 'deleted' => true,
        ];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function hogcare_shift_demand_override_save_once(
    PDO $db, int $tenantId, int $actorMembershipId, int $actorUserId, array $data
): array {
    $demand = hogcare_shift_demand_override_data($data);
    $db->beginTransaction();
    try {
        hogcare_shift_demand_actor($db, $tenantId, $actorMembershipId, $actorUserId);
        $station = hogcare_shift_demand_station($db, $tenantId, $demand['stationId'], true);
        $templates = hogcare_shift_demand_templates_for_station(
            $db, $tenantId, $demand['stationId'], true
        );
        // Nur Vortag/Tag/Folgetag laden: mehr kann der Vorschlag
        // effektiv nicht erreichen (Fenster < 24 Stunden).
        $demandDay = new DateTimeImmutable($demand['date']);
        $state = hogcare_shift_demand_override_state(
            $db, $tenantId, $demand['stationId'],
            $demandDay->modify('-1 day')->format('Y-m-d'),
            $demandDay->modify('+1 day')->format('Y-m-d'), true
        );
        $previousWindows = $state['windowsByDate'][$demand['date']] ?? [];
        // Vorschlag ersetzt Marker + Fenster des Tages vollstaendig
        // (auch leer = neutraler Tag); effektive Fenster um den Tag
        // pruefen Fenster untereinander, Spill des Vortags und
        // Template/Override des Folgetags in einem.
        $days = $state['days'];
        $windowsByDate = $state['windowsByDate'];
        $days[$demand['date']] = true;
        $windowsByDate[$demand['date']] = $demand['windows'];
        hogcare_shift_demand_assert_effective_free(
            $templates, $days, $windowsByDate, [$demand['date']],
            (string)$station['name']
        );
        // Effektiver Altstand fuer das Audit: ohne bisherigen Marker
        // ist das das ersetzte Template des Tages.
        $previousEffectiveWindows = hogcare_shift_demand_effective_windows(
            $templates, $state['days'], $state['windowsByDate'], $demand['date']
        );
        $effectiveWindows = hogcare_shift_demand_effective_windows(
            $templates, $days, $windowsByDate, $demand['date']
        );
        if (isset($state['days'][$demand['date']])) {
            $db->prepare(
                'UPDATE shift_demand_override_days SET updated_at = CURRENT_TIMESTAMP
                 WHERE tenant_id = ? AND station_id = ? AND demand_date = ?'
            )->execute([$tenantId, $demand['stationId'], $demand['date']]);
        } else {
            $db->prepare(
                'INSERT INTO shift_demand_override_days
                    (tenant_id, station_id, demand_date, created_by_membership_id)
                 VALUES (?, ?, ?, ?)'
            )->execute([
                $tenantId, $demand['stationId'], $demand['date'], $actorMembershipId,
            ]);
        }
        $db->prepare(
            'DELETE FROM shift_demand_overrides
             WHERE tenant_id = ? AND station_id = ? AND demand_date = ?'
        )->execute([$tenantId, $demand['stationId'], $demand['date']]);
        $windows = [];
        foreach ($demand['windows'] as $window) {
            $db->prepare(
                'INSERT INTO shift_demand_overrides
                    (tenant_id, station_id, demand_date, starts_at, ends_at,
                     min_persons, max_persons, notes,
                     created_by_membership_id, updated_by_membership_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $tenantId, $demand['stationId'], $demand['date'],
                $window['startsAt'], $window['endsAt'],
                $window['minPersons'], $window['maxPersons'], $window['notes'],
                $actorMembershipId, $actorMembershipId,
            ]);
            $windows[] = [
                'id' => (int)$db->lastInsertId(),
                'stationId' => $demand['stationId'], 'date' => $demand['date'],
                ...$window,
            ];
        }
        hogcare_audit_log(
            $db, $tenantId, $actorUserId, 'shift_demand.override_saved',
            'shift_demand_override', $demand['stationId'] . ':' . $demand['date'],
            hogcare_shift_demand_override_audit_metadata(
                $demand['stationId'], $demand['windows'], $previousWindows,
                $effectiveWindows, $previousEffectiveWindows
            )
        );
        $db->commit();
        return [
            'stationId' => $demand['stationId'], 'date' => $demand['date'],
            'windowCount' => count($windows), 'windows' => $windows,
        ];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function hogcare_shift_demand_override_reset_once(
    PDO $db, int $tenantId, int $actorMembershipId, int $actorUserId, array $data
): array {
    $stationId = hogcare_shift_demand_station_id($data);
    $date = hogcare_shift_demand_date($data);
    $db->beginTransaction();
    try {
        hogcare_shift_demand_actor($db, $tenantId, $actorMembershipId, $actorUserId);
        // Auch an inaktiver Station erlaubt (Aufraeumen).
        $station = hogcare_shift_demand_station($db, $tenantId, $stationId, false);
        $templates = hogcare_shift_demand_templates_for_station(
            $db, $tenantId, $stationId, true
        );
        $demandDay = new DateTimeImmutable($date);
        $state = hogcare_shift_demand_override_state(
            $db, $tenantId, $stationId,
            $demandDay->modify('-1 day')->format('Y-m-d'),
            $demandDay->modify('+1 day')->format('Y-m-d'), true
        );
        $existed = isset($state['days'][$date]);
        $previousWindows = $state['windowsByDate'][$date] ?? [];
        if ($existed) {
            // Reset macht das Template des Tages wieder wirksam;
            // das darf nicht mit Spill/Folgetag kollidieren.
            $days = $state['days'];
            $windowsByDate = $state['windowsByDate'];
            unset($days[$date], $windowsByDate[$date]);
            hogcare_shift_demand_assert_effective_free(
                $templates, $days, $windowsByDate, [$date],
                (string)$station['name']
            );
            // Effektiver Neustand fuer das Audit: das wieder
            // wirksame Template des Tages.
            $previousEffectiveWindows = hogcare_shift_demand_effective_windows(
                $templates, $state['days'], $state['windowsByDate'], $date
            );
            $effectiveWindows = hogcare_shift_demand_effective_windows(
                $templates, $days, $windowsByDate, $date
            );
            $db->prepare(
                'DELETE FROM shift_demand_overrides
                 WHERE tenant_id = ? AND station_id = ? AND demand_date = ?'
            )->execute([$tenantId, $stationId, $date]);
            $db->prepare(
                'DELETE FROM shift_demand_override_days
                 WHERE tenant_id = ? AND station_id = ? AND demand_date = ?'
            )->execute([$tenantId, $stationId, $date]);
            hogcare_audit_log(
                $db, $tenantId, $actorUserId, 'shift_demand.override_reset',
                'shift_demand_override', $stationId . ':' . $date,
                hogcare_shift_demand_override_audit_metadata(
                    $stationId, [], $previousWindows,
                    $effectiveWindows, $previousEffectiveWindows
                )
            );
        }
        $db->commit();
        return [
            'stationId' => $stationId, 'date' => $date,
            'reset' => true, 'existed' => $existed,
            'windowCount' => 0, 'previousWindowCount' => count($previousWindows),
        ];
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
    // Listen-Grenzen nur syntaktisch pruefen (wie im Endpunkt): der
    // Jahresbereich 2000-2100 gilt nur fuer Bedarfs-Daten, nicht
    // fuer den Schichtkalender. Eine Woche am Jahresrand (z. B.
    // from=1999-12-27 fuer die Woche ab 03.01.2000) und
    // Bestandsschichten ausserhalb muessen lesbar bleiben; nur die
    // Override-Abfragen unten werden auf den Bereich geklemmt.
    foreach ([$fromDate, $toDate] as $bound) {
        if ($bound !== null && !hogcare_shift_date_is_valid($bound)) {
            throw new HogcareShiftException('Ungültiger Zeitraum.', 422, 'date_invalid');
        }
    }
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
        'SELECT p.slot_id, p.membership_id, COALESCE(m.offboard_label, u.display_name) AS display_name,
                m.is_active AS membership_is_active, m.offboarded_at, m.offboard_label,
                u.is_active AS user_is_active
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
            // Bedarf (#211) zaehlt nur aktive Personen: Mitgliedschaft
            // aktiv, nicht offboarded/pseudonymisiert, User aktiv.
            'isActive' => (int)$person['membership_is_active'] === 1
                && ($person['offboarded_at'] ?? null) === null
                && ($person['offboard_label'] ?? null) === null
                && (int)$person['user_is_active'] === 1,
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
            // Kandidatenliste enthaelt per Query nur Aktive.
            'isActive' => true,
        ], $members->fetchAll(PDO::FETCH_ASSOC));
    } else {
        $result['members'] = [];
    }
    // Bedarf (#211): Template immer vollstaendig (Wochenmuster),
    // Overrides/Marker im sichtbaren Fenster plus Vortag (Spill
    // in den ersten sichtbaren Tag); ohne to ist das Fenster
    // from..from+62 begrenzt statt unbegrenzt in die Zukunft.
    $stationFilter = $stationId !== null ? ' AND d.station_id = ?' : '';
    $stationParams = $stationId !== null ? [$stationId] : [];
    $templates = $db->prepare(
        'SELECT d.*, st.name AS station_name, st.is_active AS station_is_active
         FROM shift_demand_templates d
         JOIN stations st ON st.tenant_id = d.tenant_id AND st.id = d.station_id
         WHERE d.tenant_id = ?' . $stationFilter
        . ' ORDER BY st.name, d.weekday, d.starts_at, d.id'
    );
    $templates->execute([$tenantId, ...$stationParams]);
    $result['demandTemplates'] = array_map(static fn(array $row): array => [
        'id' => (int)$row['id'],
        'stationId' => (int)$row['station_id'],
        'stationName' => (string)$row['station_name'],
        'stationActive' => (bool)$row['station_is_active'],
        'weekday' => (int)$row['weekday'],
        'startsOn' => ($row['starts_on'] ?? null) === null
            ? null : (string)$row['starts_on'],
        'endsOn' => ($row['ends_on'] ?? null) === null
            ? null : (string)$row['ends_on'],
        'startsAt' => substr((string)$row['starts_at'], 0, 5),
        'endsAt' => substr((string)$row['ends_at'], 0, 5),
        'minPersons' => (int)$row['min_persons'],
        'maxPersons' => (int)$row['max_persons'],
        'notes' => ($row['notes'] ?? null) === null ? null : (string)$row['notes'],
    ], $templates->fetchAll(PDO::FETCH_ASSOC));
    $demandFromDate = (new DateTimeImmutable($fromDate))->modify('-1 day');
    $demandToDate = $toDate !== null
        ? new DateTimeImmutable($toDate)
        : (new DateTimeImmutable($fromDate))->modify('+62 days');
    // Nur die Override-Abfragen an den Bedarfs-Jahresbereich
    // klemmen (abgeleiteter Vortag bzw. from+62 inklusive), statt
    // z. B. 1999/2101 abzufragen. Liegt das ganze Fenster
    // ausserhalb, bleibt die Abfrage leer (From > To), statt auf
    // einen Randtag zu klemmen und fremde Marker zu liefern.
    $demandMinDate = new DateTimeImmutable(
        sprintf('%04d-01-01', HOGCARE_SHIFT_DEMAND_MIN_YEAR)
    );
    $demandMaxDate = new DateTimeImmutable(
        sprintf('%04d-12-31', HOGCARE_SHIFT_DEMAND_MAX_YEAR)
    );
    if ($demandToDate < $demandMinDate || $demandFromDate > $demandMaxDate) {
        $demandFrom = $demandMinDate->format('Y-m-d');
        $demandTo = $demandMinDate->modify('-1 day')->format('Y-m-d');
    } else {
        $demandFrom = ($demandFromDate < $demandMinDate
            ? $demandMinDate : $demandFromDate)->format('Y-m-d');
        $demandTo = ($demandToDate > $demandMaxDate
            ? $demandMaxDate : $demandToDate)->format('Y-m-d');
    }
    $overrides = $db->prepare(
        'SELECT d.*, st.name AS station_name, st.is_active AS station_is_active
         FROM shift_demand_overrides d
         JOIN stations st ON st.tenant_id = d.tenant_id AND st.id = d.station_id
         JOIN shift_demand_override_days od
           ON od.tenant_id = d.tenant_id AND od.station_id = d.station_id
          AND od.demand_date = d.demand_date
         WHERE d.tenant_id = ? AND d.demand_date BETWEEN ? AND ?' . $stationFilter
        . ' ORDER BY d.demand_date, st.name, d.starts_at, d.id'
    );
    $overrides->execute([$tenantId, $demandFrom, $demandTo, ...$stationParams]);
    $result['demandOverrides'] = array_map(static fn(array $row): array => [
        'id' => (int)$row['id'],
        'stationId' => (int)$row['station_id'],
        'stationName' => (string)$row['station_name'],
        'stationActive' => (bool)$row['station_is_active'],
        'date' => (string)$row['demand_date'],
        'weekday' => (int)(new DateTimeImmutable((string)$row['demand_date']))->format('N'),
        'startsAt' => substr((string)$row['starts_at'], 0, 5),
        'endsAt' => substr((string)$row['ends_at'], 0, 5),
        'minPersons' => (int)$row['min_persons'],
        'maxPersons' => (int)$row['max_persons'],
        'notes' => ($row['notes'] ?? null) === null ? null : (string)$row['notes'],
    ], $overrides->fetchAll(PDO::FETCH_ASSOC));
    $overrideDays = $db->prepare(
        'SELECT d.station_id, d.demand_date,
                st.name AS station_name, st.is_active AS station_is_active
         FROM shift_demand_override_days d
         JOIN stations st ON st.tenant_id = d.tenant_id AND st.id = d.station_id
         WHERE d.tenant_id = ? AND d.demand_date BETWEEN ? AND ?' . $stationFilter
        . ' ORDER BY d.demand_date, st.name, d.station_id'
    );
    $overrideDays->execute([$tenantId, $demandFrom, $demandTo, ...$stationParams]);
    $result['demandOverrideDays'] = array_map(static fn(array $row): array => [
        'stationId' => (int)$row['station_id'],
        'stationName' => (string)$row['station_name'],
        'stationActive' => (bool)$row['station_is_active'],
        'date' => (string)$row['demand_date'],
        'weekday' => (int)(new DateTimeImmutable((string)$row['demand_date']))->format('N'),
    ], $overrideDays->fetchAll(PDO::FETCH_ASSOC));
    $result['canManage'] = hogcare_shift_roles_can($roles, 'shifts.manage');
    $result['canAssign'] = hogcare_shift_roles_can($roles, 'shifts.assign');
    $result['canDemand'] = hogcare_shift_roles_can($roles, 'shifts.demand');
    return $result;
}
