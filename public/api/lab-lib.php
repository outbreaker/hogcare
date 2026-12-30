<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/permissions-lib.php';
require_once __DIR__ . '/case-assignments-lib.php';

/**
 * Labor/Proben (Issues #19, #30), Strang C.
 *
 * Defaults (2026-12-24): Finder-Daten fuer Labor nie; Rollen-Union,
 * aber Fallzugriff an Zuweisung gebunden; Labor nur ausstehende
 * Proben; nach Befund/Ablehnung 14 Tage lesend, danach kein
 * Laborzugriff. Keine Medikamenten-/Dosierungsangaben.
 *
 * Struktureller Datenschutz: Diese Datei liest case_finder_details
 * nie und joint keine Personennamen. Das DTO ist fuer alle Rollen
 * identisch finderfrei; Zusatzrollen erweitern nur, welche Proben
 * sichtbar sind, nie die Felder. Die Fallakte zur gewaehlten Probe
 * (#167) ist eine eigene Whitelist (Fallbasis, Pflegeaktivitaeten,
 * Diagnose/Befund) ohne Finder-/Kontakt-/Personen-/Platz- und ohne
 * Medikamentendaten und nur ueber eine sichtbare Probe erreichbar.
 *
 * Rechte aus der Matrix (permissions-lib.php):
 * - samples.manage (Stationsleitung/-personal, Admin ueber '*'):
 *   alle Proben des Vereins, anlegen (Ziel Station oder Labor),
 *   Annahme/Befund auch fuer Ziel Station, Storno.
 * - samples.view_pending + samples.result (Labor): nur Ziel Labor,
 *   erstellt/angenommen schreibend (Annahme/Befund/Ablehnung),
 *   befundet/abgelehnt bis lab_visible_until nur lesend.
 * - samples.submit (Innen-/Aussenpaeppler): nur selbst eingereichte
 *   Proben eines aktuell zugewiesenen aktiven Falls lesend (nach
 *   Uebergabe/Ablehnung/Entzug/Abschluss kein Lesezugriff mehr,
 *   auch nicht per Idempotency-Replay) und nur fuer einen aktuell
 *   zugewiesenen aktiven Fall eine Probe mit Ziel Station anlegen.
 *   Die Zuweisungsgrenze
 *   prueft das A-Praedikat hogcare_case_access() (#97) unter der
 *   Fallzeilen-Sperre; fremd/nicht zugewiesen ist 404.
 * Fremder Verein/Fall/Probe und fuer die Rolle unsichtbare Probe:
 * 404 (Existenz nicht verraten). Sichtbar, aber Aktion verboten: 403.
 */

const HOGCARE_LAB_TARGETS = ['station' => 'Station', 'labor' => 'Labor'];
const HOGCARE_LAB_TYPES = [
    'urin' => 'Urin', 'kot' => 'Kot', 'haut' => 'Haut',
    'blut' => 'Blut', 'parasiten' => 'Parasiten', 'sonstige' => 'Sonstige',
];
const HOGCARE_LAB_STATUS = [
    'erstellt' => 'Erstellt', 'angenommen' => 'Angenommen',
    'befundet' => 'Befundet', 'abgelehnt' => 'Abgelehnt',
    'storniert' => 'Storniert',
];
const HOGCARE_LAB_READ_DAYS = 14;

final class HogcareLabException extends RuntimeException {
    public function __construct(string $message, public int $status, public string $errorCode) {
        parent::__construct($message);
    }
}

function hogcare_lab_now(?string $now = null): string {
    if ($now !== null) { return $now; }
    return (new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin')))
        ->format('Y-m-d H:i:s');
}

/** Lesefenster-Ende: gleiche Uhr/Zeitzone wie finding_at (Wandzeit). */
function hogcare_lab_visible_until(string $terminalAt): string {
    return (new DateTimeImmutable($terminalAt, new DateTimeZone('Europe/Berlin')))
        ->modify('+' . HOGCARE_LAB_READ_DAYS . ' days')
        ->format('Y-m-d H:i:s');
}

/** @return array{manage:bool,labor:bool,submit:bool} */
function hogcare_lab_capabilities(array $roles): array {
    $permissions = hogcare_permissions_for_roles($roles);
    $has = static fn(string $p): bool =>
        in_array('*', $permissions, true) || in_array($p, $permissions, true);
    return [
        'manage' => $has('samples.manage'),
        'labor' => $has('samples.view_pending') && $has('samples.result'),
        'submit' => $has('samples.submit'),
    ];
}

function hogcare_lab_any_capability(array $caps): bool {
    return $caps['manage'] || $caps['labor'] || $caps['submit'];
}

/** Labor-Sicht auf eine Zeile: ausstehend oder im 14-Tage-Fenster. */
function hogcare_lab_row_visible_to_lab(array $row, string $now): bool {
    if (($row['target_kind'] ?? null) !== 'labor') { return false; }
    $status = (string)($row['status'] ?? '');
    if ($status === 'erstellt' || $status === 'angenommen') { return true; }
    if (($status === 'befundet' || $status === 'abgelehnt')
        && !empty($row['lab_visible_until'])) {
        return (string)$row['lab_visible_until'] > $now;
    }
    return false;
}

function hogcare_lab_row_visible(array $row, array $caps, int $membershipId, string $now): bool {
    if ($caps['manage']) { return true; }
    // Rollen-Union: Die Labor-Rolle selbst berechtigt zur Labor-Queue
    // (Ziel Labor, ausstehend/14-Tage-Fenster); eine zusaetzliche
    // Paeppler-Rolle entzieht diese Berechtigung nicht. Die
    // Zuweisungsgrenze gilt fuer den Fallzugriff und fuer die
    // submit-Sicht unten, nicht fuer die Labor-Queue.
    if ($caps['labor'] && hogcare_lab_row_visible_to_lab($row, $now)) { return true; }
    // Submit-Sicht nur solange aktuell zugewiesen und Fall aktiv:
    // Einreicherschaft allein gibt nach Uebergabe/Ablehnung/Entzug
    // oder Abschluss keinen Lesezugriff auf Befund/Empfehlung mehr.
    if ($caps['submit']
        && (int)($row['submitted_by_membership_id'] ?? 0) === $membershipId
        && ($row['case_status'] ?? null) === 'aktiv'
        && (int)($row['active_assignment_membership_id'] ?? 0) === $membershipId) {
        return true;
    }
    return false;
}

/** Darf der Akteur Annahme/Befund/Ablehnung fuer diese Probe ausfuehren? */
function hogcare_lab_can_process(array $row, array $caps): bool {
    if ($caps['manage']) { return true; }
    return $caps['labor'] && ($row['target_kind'] ?? null) === 'labor';
}

/**
 * Finderfreies DTO. Bewusst keine Namen/IDs von Personen und keine
 * Finder-/Fundort-Felder, fuer keine Rolle.
 */
function hogcare_lab_dto(array $row, array $caps, int $membershipId, string $now): array {
    $status = (string)$row['status'];
    $process = hogcare_lab_can_process($row, $caps);
    // Sichtbarkeits-Gruende (nur Codes, keine Personendaten): Die UI
    // erklaert damit Zusatzrollen-Kontext, ohne neue Rechte zu geben.
    $visibilityReasons = [];
    if ($caps['manage']) { $visibilityReasons[] = 'station'; }
    if ($caps['labor'] && hogcare_lab_row_visible_to_lab($row, $now)) { $visibilityReasons[] = 'labor'; }
    if ($caps['submit']
        && (int)($row['submitted_by_membership_id'] ?? 0) === $membershipId
        && ($row['case_status'] ?? null) === 'aktiv'
        && (int)($row['active_assignment_membership_id'] ?? 0) === $membershipId) {
        $visibilityReasons[] = 'eigene_einreichung';
    }
    $iso = static fn($v): ?string => $v === null ? null : str_replace(' ', 'T', (string)$v);
    return [
        'id' => (int)$row['id'],
        'labelCode' => (string)$row['label_code'],
        'caseId' => (int)$row['case_id'],
        'caseNumber' => (string)$row['case_number'],
        'stationId' => (int)$row['station_id'],
        'sex' => $row['sex'] !== null ? (string)$row['sex'] : null,
        'ageClass' => $row['age_class'] !== null ? (string)$row['age_class'] : null,
        'targetKind' => (string)$row['target_kind'],
        'targetLabel' => HOGCARE_LAB_TARGETS[(string)$row['target_kind']] ?? (string)$row['target_kind'],
        'sampleType' => (string)$row['sample_type'],
        'sampleTypeLabel' => HOGCARE_LAB_TYPES[(string)$row['sample_type']] ?? (string)$row['sample_type'],
        'status' => $status,
        'statusLabel' => HOGCARE_LAB_STATUS[$status] ?? $status,
        'collectedAt' => $iso($row['collected_at']),
        'createdAt' => $iso($row['created_at']),
        'receivedAt' => $iso($row['received_at']),
        'findingAt' => $iso($row['finding_at']),
        'finding' => $row['finding_text'] !== null ? (string)$row['finding_text'] : null,
        'recommendation' => $row['recommendation_text'] !== null ? (string)$row['recommendation_text'] : null,
        'rejectedAt' => $iso($row['rejected_at']),
        'rejectionReason' => $row['rejection_reason'] !== null ? (string)$row['rejection_reason'] : null,
        'labVisibleUntil' => $iso($row['lab_visible_until']),
        'canReceive' => $process && $status === 'erstellt',
        'canFinding' => $process && $status === 'angenommen',
        'canReject' => $process && $status === 'angenommen',
        'canCancel' => $caps['manage'] && in_array($status, ['erstellt', 'angenommen'], true),
        'visibilityReasons' => $visibilityReasons,
    ];
}

// Aktive Zuweisung (hoechstens eine je Fall, Unique-Key in 014) und
// Fallstatus fuer die submit-Sichtbarkeit; keine Finder-/Personendaten.
const HOGCARE_LAB_SELECT =
    'SELECT s.*, c.case_number, c.station_id, c.sex, c.age_class,
            st.name AS station_name, t.name AS tenant_name,
            c.status AS case_status,
            ca.membership_id AS active_assignment_membership_id
     FROM case_samples s
     JOIN cases c ON c.tenant_id = s.tenant_id AND c.id = s.case_id
     JOIN stations st ON st.tenant_id = c.tenant_id AND st.id = c.station_id
     JOIN tenants t ON t.id = c.tenant_id
     LEFT JOIN case_assignments ca
       ON ca.tenant_id = s.tenant_id AND ca.case_id = s.case_id
      AND ca.ended_at IS NULL';

// Sortierblock: offene Proben (Queue) immer vor abgeschlossenen.
const HOGCARE_LAB_BLOCK =
    "CASE WHEN s.status IN ('erstellt', 'angenommen') THEN 0 ELSE 1 END";

/**
 * Stabiler Keyset-Cursor ueber die Sortierschluessel (Block,
 * created_at, id) statt OFFSET: Wechselt eine bereits geladene Probe
 * waehrend des Nachladens in den abgeschlossenen Block, verschiebt
 * sich kein Offset und keine noch nicht geladene Probe wird
 * uebersprungen (sie kann hoechstens erneut auftauchen und wird im
 * Frontend per ID ersetzt). Opak fuer Clients, hier validiert.
 * @return array{b:int,c:string,i:int}
 */
function hogcare_lab_cursor_decode(?string $cursor): ?array {
    if ($cursor === null) {
        return null;
    }
    $json = base64_decode(strtr($cursor, '-_', '+/'), true);
    $data = $json === false ? null : json_decode($json, true);
    if (!is_array($data)
        || !in_array($data['b'] ?? null, [0, 1], true)
        || !is_string($data['c'] ?? null)
        || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $data['c'])
        || !is_int($data['i'] ?? null) || $data['i'] < 1) {
        throw new HogcareLabException(
            'Die Anfrage ist ungültig. Bitte laden Sie die Seite neu.', 422, 'pagination_invalid');
    }
    return ['b' => $data['b'], 'c' => $data['c'], 'i' => $data['i']];
}

function hogcare_lab_cursor_encode(array $row): string {
    $block = in_array($row['status'], ['erstellt', 'angenommen'], true) ? 0 : 1;
    $json = json_encode(['b' => $block, 'c' => (string)$row['created_at'], 'i' => (int)$row['id']]);
    return rtrim(strtr(base64_encode((string)$json), '+/', '-_'), '=');
}

/**
 * Eine Seite der sichtbaren Proben (offene zuerst, dann neueste).
 * hasMore/nextCursor statt stillem Abschneiden: Aeltere Proben
 * bleiben per Cursor erreichbar, auch bei Statuswechseln zwischen
 * zwei Requests.
 * @return array{samples:array,hasMore:bool,limit:int,nextCursor:?string}
 */
function hogcare_lab_page(PDO $db, int $tenantId, array $actor, ?string $now = null, int $limit = 100, ?string $cursor = null): array {
    $limit = max(1, min(200, $limit));
    $after = hogcare_lab_cursor_decode($cursor);
    $now = hogcare_lab_now($now);
    $caps = hogcare_lab_capabilities($actor['roles']);
    if (!hogcare_lab_any_capability($caps)) {
        throw new HogcareLabException('Proben sind für Ihre Rolle nicht verfügbar.', 403, 'samples_forbidden');
    }
    $where = ['s.tenant_id = ?'];
    $params = [$tenantId];
    if (!$caps['manage']) {
        $visible = [];
        if ($caps['labor']) {
            $visible[] = "(s.target_kind = 'labor' AND (s.status IN ('erstellt', 'angenommen')"
                . " OR (s.status IN ('befundet', 'abgelehnt') AND s.lab_visible_until > ?)))";
            $params[] = $now;
        }
        if ($caps['submit']) {
            $visible[] = "(s.submitted_by_membership_id = ? AND c.status = 'aktiv'"
                . ' AND ca.membership_id = ?)';
            $params[] = (int)$actor['membershipId'];
            $params[] = (int)$actor['membershipId'];
        }
        $where[] = '(' . implode(' OR ', $visible) . ')';
    }
    if ($after !== null) {
        // Strikt hinter dem Cursor in der Sortierung (Block ASC,
        // created_at DESC, id DESC); Blockwechsel einer geladenen
        // Probe kann dadurch keine ungeladene Probe verdecken.
        $where[] = '(' . HOGCARE_LAB_BLOCK . ' > ? OR (' . HOGCARE_LAB_BLOCK . ' = ?'
            . ' AND (s.created_at < ? OR (s.created_at = ? AND s.id < ?))))';
        array_push($params, $after['b'], $after['b'], $after['c'], $after['c'], $after['i']);
    }
    // limit+1 als hasMore-Probe; offene Proben (Queue) immer zuerst,
    // damit sie nie hinter abgeschlossenen Eintraegen verschwinden.
    $stmt = $db->prepare(HOGCARE_LAB_SELECT . ' WHERE ' . implode(' AND ', $where)
        . ' ORDER BY ' . HOGCARE_LAB_BLOCK . ', s.created_at DESC, s.id DESC'
        . ' LIMIT ' . ($limit + 1));
    // Typisiert binden: Der Cursor-Blockvergleich (CASE > ?) hat keine
    // Spalten-Affinitaet, ein String-Parameter wuerde in SQLite nie
    // als Zahl vergleichen und die Folgeseite leer liefern.
    foreach ($params as $index => $value) {
        $stmt->bindValue($index + 1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $hasMore = count($rows) > $limit;
    $pageRows = array_slice($rows, 0, $limit);
    return [
        'samples' => array_map(
            static fn(array $row): array => hogcare_lab_dto($row, $caps, (int)$actor['membershipId'], $now),
            $pageRows
        ),
        'hasMore' => $hasMore,
        'limit' => $limit,
        'nextCursor' => $hasMore && $pageRows !== []
            ? hogcare_lab_cursor_encode($pageRows[array_key_last($pageRows)]) : null,
    ];
}

function hogcare_lab_list(PDO $db, int $tenantId, array $actor, ?string $now = null, int $limit = 100, ?string $cursor = null): array {
    return hogcare_lab_page($db, $tenantId, $actor, $now, $limit, $cursor)['samples'];
}

function hogcare_lab_fetch(PDO $db, int $tenantId, int $sampleId, bool $forUpdate = false): ?array {
    // FOR UPDATE OF s nur auf der Probe (wie places-lib.php): c.* ist
    // Kontext und wird nicht mitgesperrt. SQLite kennt kein FOR UPDATE.
    $lock = $forUpdate && $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
        ? ' FOR UPDATE OF s' : '';
    $sql = HOGCARE_LAB_SELECT . ' WHERE s.tenant_id = ? AND s.id = ? LIMIT 1' . $lock;
    $stmt = $db->prepare($sql);
    $stmt->execute([$tenantId, $sampleId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** Sichtbare Probe oder 404; Rechte fuer die Aktion prueft der Aufrufer. */
function hogcare_lab_visible_or_404(PDO $db, int $tenantId, int $sampleId, array $actor, string $now, bool $forUpdate = false): array {
    $row = hogcare_lab_fetch($db, $tenantId, $sampleId, $forUpdate);
    $caps = hogcare_lab_capabilities($actor['roles']);
    if ($row === null || !hogcare_lab_row_visible($row, $caps, (int)$actor['membershipId'], $now)) {
        throw new HogcareLabException('Probe nicht gefunden.', 404, 'sample_not_found');
    }
    return $row;
}

/** Minimal print DTO: no finding, recommendation, rejection, or person data. */
function hogcare_lab_label_detail(PDO $db, int $tenantId, int $sampleId, array $actor, ?string $now = null): array {
    $row = hogcare_lab_visible_or_404($db, $tenantId, $sampleId, $actor, hogcare_lab_now($now));
    if (in_array((string)$row['status'], ['abgelehnt', 'storniert'], true)) {
        throw new HogcareLabException('Für diese Probe kann kein Etikett erstellt werden.', 409, 'sample_label_unavailable');
    }
    $iso = static fn($value): ?string => $value === null ? null : str_replace(' ', 'T', (string)$value);
    return [
        'id' => (int)$row['id'],
        'labelCode' => (string)$row['label_code'],
        'caseNumber' => (string)$row['case_number'],
        'sampleTypeLabel' => HOGCARE_LAB_TYPES[(string)$row['sample_type']] ?? (string)$row['sample_type'],
        'collectedAt' => $iso($row['collected_at']),
        'receivedAt' => $iso($row['received_at']),
        'stationName' => (string)$row['station_name'],
        'tenantName' => (string)$row['tenant_name'],
    ];
}

const HOGCARE_LAB_ACTIVITY_LABELS = [
    'weight' => 'Gewicht', 'feeding' => 'Fütterung',
    'observation' => 'Beobachtung', 'urine' => 'Urin', 'feces' => 'Kot',
];
const HOGCARE_LAB_CLINICAL_LABELS = [
    'diagnosis' => 'Diagnose', 'finding' => 'Befund',
];
const HOGCARE_LAB_PHASE_LABELS = [
    'innen' => 'Innenpflege', 'aussen' => 'Außenpflege',
    'station' => 'Station', 'tierarzt' => 'Tierarzt',
    // Altbestand vor #204: Winterschlaf gehoert zu Aussenpaeppler.
    'winterschlaf' => 'Außenpflege',
];
const HOGCARE_LAB_EXCRETION_LABELS = [
    'normal' => 'normal', 'auffaellig' => 'auffällig', 'keine' => 'keine',
];

/**
 * Fallakte zur gewaehlten Probe (#167): dieselbe Sichtbarkeit wie die
 * Probe selbst (Labor nur ausstehend/14-Tage-Fenster, Submit nur eigene
 * Probe bei aktiver Zuweisung, Manage alle) und ein finderfreies
 * Whitelist-DTO. Bewusst ohne Finder-/Kontakt-/Ueberbringer-Daten,
 * ohne Personen-/Platzangaben, ohne Fall-Notizen (Freitext kann
 * Personendaten enthalten) und ohne Medikation/Behandlung. Nur
 * wirksame (nicht korrigierte/ungueltige) Pflegeaktivitaeten und
 * Diagnose-/Befundeintraege, neueste zuerst, gedeckelt.
 */
function hogcare_lab_case_file(PDO $db, int $tenantId, int $sampleId, array $actor, ?string $now = null): array {
    $row = hogcare_lab_visible_or_404($db, $tenantId, $sampleId, $actor, hogcare_lab_now($now));
    $caseId = (int)$row['case_id'];
    $iso = static fn($v): ?string => $v === null ? null : str_replace(' ', 'T', (string)$v);
    $stmt = $db->prepare(
        'SELECT c.case_number, c.animal_name, c.intake_at, c.intake_reason,
                c.weight_grams, c.sex, c.age_class, c.status, ca.phase AS phase
         FROM cases c
         LEFT JOIN case_assignments ca
           ON ca.tenant_id = c.tenant_id AND ca.case_id = c.id AND ca.ended_at IS NULL
         WHERE c.tenant_id = ? AND c.id = ? LIMIT 1'
    );
    $stmt->execute([$tenantId, $caseId]);
    $case = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$case) {
        throw new HogcareLabException('Probe nicht gefunden.', 404, 'sample_not_found');
    }
    $limit = 50;
    $stmt = $db->prepare(
        'SELECT e.id, e.entry_type, e.occurred_at, e.phase_snapshot,
                e.weight_grams, e.food_text, e.amount_value, e.amount_unit,
                e.excretion_status, e.note
         FROM case_history_entries e
         WHERE e.tenant_id = ? AND e.case_id = ? AND e.entry_kind <> \'void\'
           AND NOT EXISTS (SELECT 1 FROM case_history_entries x
             WHERE x.tenant_id = e.tenant_id AND x.corrects_entry_id = e.id)
         ORDER BY e.occurred_at DESC, e.id DESC LIMIT ' . ($limit + 1)
    );
    $stmt->execute([$tenantId, $caseId]);
    $activityRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $activities = [];
    foreach (array_slice($activityRows, 0, $limit) as $entry) {
        $type = (string)$entry['entry_type'];
        $activities[] = [
            'id' => (int)$entry['id'],
            'type' => $type,
            'typeLabel' => HOGCARE_LAB_ACTIVITY_LABELS[$type] ?? 'Pflegeeintrag',
            'occurredAt' => $iso($entry['occurred_at']),
            'phaseLabel' => HOGCARE_LAB_PHASE_LABELS[(string)($entry['phase_snapshot'] ?? '')] ?? null,
            'weightGrams' => $entry['weight_grams'] !== null ? (int)$entry['weight_grams'] : null,
            'foodText' => $entry['food_text'] !== null ? (string)$entry['food_text'] : null,
            'amountValue' => $entry['amount_value'] !== null
                ? rtrim(rtrim(number_format((float)$entry['amount_value'], 3, '.', ''), '0'), '.') : null,
            'amountUnitLabel' => $entry['amount_unit'] === 'stueck' ? 'Stück'
                : ($entry['amount_unit'] !== null ? (string)$entry['amount_unit'] : null),
            'excretionLabel' => HOGCARE_LAB_EXCRETION_LABELS[(string)($entry['excretion_status'] ?? '')] ?? null,
            'note' => $entry['note'] !== null ? (string)$entry['note'] : null,
        ];
    }
    $stmt = $db->prepare(
        'SELECT e.id, e.entry_type, e.occurred_at, e.list_label_snapshot, e.free_text
         FROM case_clinical_entries e
         WHERE e.tenant_id = ? AND e.case_id = ?
           AND e.entry_type IN (\'diagnosis\', \'finding\') AND e.entry_kind <> \'void\'
           AND NOT EXISTS (SELECT 1 FROM case_clinical_entries x
             WHERE x.tenant_id = e.tenant_id AND x.corrects_entry_id = e.id)
         ORDER BY e.occurred_at DESC, e.id DESC LIMIT ' . ($limit + 1)
    );
    $stmt->execute([$tenantId, $caseId]);
    $clinicalRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $clinical = [];
    foreach (array_slice($clinicalRows, 0, $limit) as $entry) {
        $type = (string)$entry['entry_type'];
        $clinical[] = [
            'id' => (int)$entry['id'],
            'type' => $type,
            'typeLabel' => HOGCARE_LAB_CLINICAL_LABELS[$type] ?? 'Klinikeintrag',
            'occurredAt' => $iso($entry['occurred_at']),
            'label' => $entry['list_label_snapshot'] !== null ? (string)$entry['list_label_snapshot'] : null,
            'text' => $entry['free_text'] !== null ? (string)$entry['free_text'] : null,
        ];
    }
    return [
        'caseNumber' => (string)$case['case_number'],
        'animalName' => $case['animal_name'] !== null ? (string)$case['animal_name'] : null,
        'stationName' => (string)$row['station_name'],
        'statusLabel' => ($case['status'] ?? null) === 'abgeschlossen' ? 'Abgeschlossen' : 'Aktiv',
        'phaseLabel' => HOGCARE_LAB_PHASE_LABELS[(string)($case['phase'] ?? '')] ?? null,
        'intakeAt' => $iso($case['intake_at']),
        'intakeReason' => $case['intake_reason'] !== null ? (string)$case['intake_reason'] : null,
        'intakeWeightGrams' => $case['weight_grams'] !== null ? (int)$case['weight_grams'] : null,
        'sex' => $case['sex'] !== null ? (string)$case['sex'] : null,
        'ageClass' => $case['age_class'] !== null ? (string)$case['age_class'] : null,
        'activities' => $activities,
        'hasMoreActivities' => count($activityRows) > $limit,
        'clinical' => $clinical,
        'hasMoreClinical' => count($clinicalRows) > $limit,
    ];
}

function hogcare_lab_validate_create(array $data, string $now): array {
    $caseId = $data['caseId'] ?? null;
    if (!is_int($caseId) || $caseId < 1) {
        throw new HogcareLabException('Bitte einen Fall auswählen.', 422, 'case_invalid');
    }
    $target = $data['targetKind'] ?? null;
    if (!is_string($target) || !isset(HOGCARE_LAB_TARGETS[$target])) {
        throw new HogcareLabException('Bitte ein Ziel auswählen: Station oder Labor.', 422, 'target_invalid');
    }
    $type = $data['sampleType'] ?? null;
    if (!is_string($type) || !isset(HOGCARE_LAB_TYPES[$type])) {
        throw new HogcareLabException('Bitte eine Probenart auswählen.', 422, 'sample_type_invalid');
    }
    $collected = $data['collectedAt'] ?? null;
    if ($collected === null || $collected === '') {
        $collected = null;
    } elseif (!is_string($collected)
        || !preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?$/', trim($collected), $m)
        || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])
        || (int)$m[4] > 23 || (int)$m[5] > 59 || (int)($m[6] ?? 0) > 59) {
        throw new HogcareLabException('Entnahmezeit ist ungültig.', 422, 'collected_invalid');
    } else {
        $collected = sprintf('%s-%s-%s %s:%s:%02d', $m[1], $m[2], $m[3], $m[4], $m[5], (int)($m[6] ?? 0));
        if ($collected > $now) {
            throw new HogcareLabException('Entnahmezeit darf nicht in der Zukunft liegen.', 422, 'collected_invalid');
        }
    }
    $key = $data['idempotencyKey'] ?? null;
    if (!is_string($key) || !preg_match('/^[A-Za-z0-9_-]{8,128}$/', $key)) {
        throw new HogcareLabException('Die Anfrage ist ungültig. Bitte laden Sie die Seite neu.', 422, 'idempotency_invalid');
    }
    return ['caseId' => $caseId, 'targetKind' => $target, 'sampleType' => $type,
        'collectedAt' => $collected, 'idempotencyKey' => $key];
}

function hogcare_lab_replay_matches(array $row, array $values): bool {
    $collected = $row['collected_at'] === null ? null : (string)$row['collected_at'];
    return (int)$row['case_id'] === $values['caseId']
        && (string)$row['target_kind'] === $values['targetKind']
        && (string)$row['sample_type'] === $values['sampleType']
        && $collected === $values['collectedAt'];
}

function hogcare_lab_audit(PDO $db, int $tenantId, array $actor, string $action, array $row): void {
    // Nur Codes/IDs, kein Freitext, keine Personendaten.
    hogcare_audit_log($db, $tenantId, (int)$actor['userId'], $action, 'case_sample', (int)$row['id'], [
        'type' => (string)$row['sample_type'],
        'kind' => (string)$row['target_kind'],
        'status' => (string)$row['status'],
        'case_id' => (int)$row['case_id'],
    ]);
}

/**
 * Probe anlegen. samples.manage darf Ziel Station/Labor waehlen;
 * samples.submit nur Ziel Station und nur fuer den aktuell
 * zugewiesenen aktiven Fall (A-Praedikat). Labor legt nie an.
 * Idempotency-Replay ist an die einreichende Mitgliedschaft
 * gebunden, damit ein bekannter Key keine fremde Probe offenlegt.
 * @return array{sample: array, replayed: bool}
 */
function hogcare_lab_write_actor(PDO $db, int $tenantId, array $actor): array {
    $fresh = hogcare_write_actor($db, $tenantId, (int)$actor['membershipId'], $actor['userId'] ?? null);
    if ($fresh === null) { throw new HogcareLabException('Proben sind für Ihre Rolle nicht verfügbar.', 403, 'samples_forbidden'); }
    return $fresh;
}

function hogcare_lab_create(PDO $db, int $tenantId, array $actor, array $data, ?string $now = null): array {
    $now = hogcare_lab_now($now);
    $caps = hogcare_lab_capabilities($actor['roles']);
    if (!$caps['manage'] && !$caps['submit']) {
        throw new HogcareLabException('Sie dürfen keine Proben anlegen.', 403, 'samples_forbidden');
    }
    $values = hogcare_lab_validate_create($data, $now);
    if (!$caps['manage'] && $values['targetKind'] !== 'station') {
        throw new HogcareLabException(
            'Päppler geben Proben an die Station; die Station leitet sie bei Bedarf an das Labor weiter.',
            403, 'samples_forbidden'
        );
    }
    $findReplay = static function () use ($db, $tenantId, $values): ?array {
        $stmt = $db->prepare(HOGCARE_LAB_SELECT
            . ' WHERE s.tenant_id = ? AND s.idempotency_key = ? LIMIT 1');
        $stmt->execute([$tenantId, $values['idempotencyKey']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    };
    $replayOrConflict = static function (array $existing) use (&$caps, &$actor, $values, $now): array {
        // Replay gibt das DTO nur heraus, wenn die Probe fuer den
        // Akteur noch sichtbar ist (submit: aktuell zugewiesen +
        // aktiver Fall); sonst generischer 409 ohne Daten.
        if ((int)$existing['submitted_by_membership_id'] !== (int)$actor['membershipId']
            || !hogcare_lab_replay_matches($existing, $values)
            || !hogcare_lab_row_visible($existing, $caps, (int)$actor['membershipId'], $now)) {
            throw new HogcareLabException('Diese Probe wurde bereits mit anderen Angaben gespeichert. Bitte laden Sie die Seite neu.', 409, 'idempotency_conflict');
        }
        return ['sample' => hogcare_lab_dto($existing, $caps, (int)$actor['membershipId'], $now), 'replayed' => true];
    };
    $db->beginTransaction();
    try {
        $actor = hogcare_lab_write_actor($db, $tenantId, $actor);
        $caps = hogcare_lab_capabilities($actor['roles']);
        if ((!$caps['manage'] && !$caps['submit']) || (!$caps['manage'] && $values['targetKind'] !== 'station')) {
            throw new HogcareLabException('Sie dürfen keine Proben anlegen.', 403, 'samples_forbidden');
        }
        // Sperrreihenfolge wie Zuweisung/Abschluss (#97): erst die
        // Fallzeile sperren, dann Replay-Sichtbarkeit und
        // A-Praedikat auswerten. So kann eine parallele Uebergabe
        // oder ein Abschluss keine veraltete Berechtigung
        // durchlassen — auch nicht ueber einen Idempotency-Replay,
        // dessen Zeile erst unter der Fallsperre gelesen wird.
        $lock = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $stmt = $db->prepare('SELECT id, case_number, status FROM cases WHERE tenant_id = ? AND id = ? LIMIT 1' . $lock);
        $stmt->execute([$tenantId, $values['caseId']]);
        $case = $stmt->fetch(PDO::FETCH_ASSOC);
        $existing = $findReplay();
        if ($existing !== null) {
            // Replay-Zeile gehoert zu einem anderen Fall: Payload
            // weicht ab, generischer 409 ohne DTO (keine
            // Sichtbarkeitsauswertung noetig). Gleicher Fall:
            // Sichtbarkeit wurde unter der Fallsperre frisch
            // gelesen und kann nicht mehr durch eine parallele
            // Uebergabe veralten.
            $result = $replayOrConflict($existing);
            $db->commit();
            return $result;
        }
        if (!$case) {
            throw new HogcareLabException('Fall nicht gefunden.', 404, 'case_not_found');
        }
        $access = hogcare_case_access(
            $db, $tenantId, (int)$actor['membershipId'], $actor['roles'], $values['caseId']
        );
        if ($access === null || (!$caps['manage'] && !$access['isAssigned'])) {
            throw new HogcareLabException('Fall nicht gefunden.', 404, 'case_not_found');
        }
        if ((string)($case['status'] ?? 'aktiv') !== 'aktiv') {
            throw new HogcareLabException('Für einen abgeschlossenen Fall können keine Proben angelegt werden.', 409, 'case_closed');
        }
        // Label-Seq je Fall unter der Case-Sperre: kein Doppel-Label
        // bei paralleler Anlage (Unique-Key ist das Sicherheitsnetz).
        $count = $db->prepare('SELECT COUNT(*) FROM case_samples WHERE tenant_id = ? AND case_id = ?');
        $count->execute([$tenantId, $values['caseId']]);
        $label = sprintf('%s-%s-%02d', (string)$case['case_number'],
            strtoupper($values['sampleType']), (int)$count->fetchColumn() + 1);
        $db->prepare(
            'INSERT INTO case_samples (tenant_id, case_id, target_kind, sample_type, status,
                label_code, collected_at, submitted_by_membership_id, idempotency_key)
             VALUES (?, ?, ?, ?, \'erstellt\', ?, ?, ?, ?)'
        )->execute([$tenantId, $values['caseId'], $values['targetKind'], $values['sampleType'],
            $label, $values['collectedAt'], (int)$actor['membershipId'], $values['idempotencyKey']]);
        $sampleId = (int)$db->lastInsertId();
        $row = hogcare_lab_fetch($db, $tenantId, $sampleId);
        hogcare_lab_audit($db, $tenantId, $actor, 'sample.created', $row);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        // Paralleler Doppel-Submit: Unique-Key greift, Gewinner ist
        // die Replay-Antwort (nur eigene Mitgliedschaft + identische
        // Payload, sonst 409 ohne fremde Daten).
        $isUnique = $e instanceof PDOException
            && ((string)$e->getCode() === '23000' || (int)($e->errorInfo[1] ?? 0) === 1062);
        if ($isUnique) {
            // Auch der Gewinner-Replay wird erst unter der
            // Fallsperre gelesen und in Sichtbarkeit bewertet.
            $db->beginTransaction();
            try {
                $actor = hogcare_lab_write_actor($db, $tenantId, $actor);
                $caps = hogcare_lab_capabilities($actor['roles']);
                if ((!$caps['manage'] && !$caps['submit']) || (!$caps['manage'] && $values['targetKind'] !== 'station')) {
                    throw new HogcareLabException('Sie dürfen keine Proben anlegen.', 403, 'samples_forbidden');
                }
                $lock = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
                $stmt = $db->prepare('SELECT id FROM cases WHERE tenant_id = ? AND id = ? LIMIT 1' . $lock);
                $stmt->execute([$tenantId, $values['caseId']]);
                $stmt->fetch(PDO::FETCH_ASSOC);
                $existing = $findReplay();
                if ($existing !== null) {
                    $result = $replayOrConflict($existing);
                    $db->commit();
                    return $result;
                }
                $db->rollBack();
            } catch (Throwable $replayError) {
                if ($db->inTransaction()) { $db->rollBack(); }
                throw $replayError;
            }
            throw new HogcareLabException('Die Probe konnte nicht angelegt werden. Bitte erneut versuchen.', 409, 'sample_conflict');
        }
        throw $e;
    }
    return ['sample' => hogcare_lab_dto($row, $caps, (int)$actor['membershipId'], $now), 'replayed' => false];
}

/**
 * Zustandswechsel in einer Transaktion mit Zeilensperre + Audit.
 * $apply bekommt die gesperrte Zeile und liefert [SQL-SET, Params,
 * Audit-Aktion]; Statuspruefung dort wirft 409 bei falschem Status.
 */
function hogcare_lab_transition(PDO $db, int $tenantId, array $actor, int $sampleId, ?string $now, callable $apply): array {
    $now = hogcare_lab_now($now);
    $caps = hogcare_lab_capabilities($actor['roles']);
    if (!hogcare_lab_any_capability($caps)) {
        throw new HogcareLabException('Proben sind für Ihre Rolle nicht verfügbar.', 403, 'samples_forbidden');
    }
    $db->beginTransaction();
    try {
        $actor = hogcare_lab_write_actor($db, $tenantId, $actor);
        $caps = hogcare_lab_capabilities($actor['roles']);
        if (!hogcare_lab_any_capability($caps)) {
            throw new HogcareLabException('Proben sind für Ihre Rolle nicht verfügbar.', 403, 'samples_forbidden');
        }
        // Serialisierung mit Zuweisung/Abschluss: Erst die Fallzeile
        // sperren (gleiche Reihenfolge wie case-assignments-lib.php),
        // dann die Probe; Sichtbarkeit (aktive Zuweisung/Fallstatus)
        // wird unter der Fallsperre neu bewertet, damit eine
        // parallele Uebergabe/Ablehnung/ein Abschluss nicht nach der
        // Sichtpruefung committet und die ehemalige Paeppler-Person
        // noch Annahme/Befund ausloest.
        $caseStmt = $db->prepare(
            'SELECT case_id FROM case_samples WHERE tenant_id = ? AND id = ? LIMIT 1'
        );
        $caseStmt->execute([$tenantId, $sampleId]);
        $caseId = $caseStmt->fetchColumn();
        if ($caseId !== false) {
            hogcare_case_find($db, $tenantId, (int)$caseId, true);
        }
        $row = hogcare_lab_visible_or_404($db, $tenantId, $sampleId, $actor, $now, true);
        [$set, $params, $action] = $apply($row, $caps, $now);
        $stmt = $db->prepare("UPDATE case_samples SET $set WHERE tenant_id = ? AND id = ?");
        $stmt->execute([...$params, $tenantId, $sampleId]);
        if ($stmt->rowCount() !== 1) {
            throw new HogcareLabException('Die Probe wurde zwischenzeitlich geändert. Bitte laden Sie die Seite neu.', 409, 'sample_conflict');
        }
        $fresh = hogcare_lab_fetch($db, $tenantId, $sampleId);
        hogcare_lab_audit($db, $tenantId, $actor, $action, $fresh);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
    return hogcare_lab_dto($fresh, $caps, (int)$actor['membershipId'], $now);
}

function hogcare_lab_require_process(array $row, array $caps): void {
    if (!hogcare_lab_can_process($row, $caps)) {
        throw new HogcareLabException('Sie dürfen diese Probe nicht bearbeiten.', 403, 'samples_forbidden');
    }
}

function hogcare_lab_require_status(array $row, string $status, string $message): void {
    if ((string)$row['status'] !== $status) {
        throw new HogcareLabException($message, 409, 'sample_status_conflict');
    }
}

/** Probenannahme durch das Ziel (Labor bzw. Station). */
function hogcare_lab_receive(PDO $db, int $tenantId, array $actor, int $sampleId, ?string $now = null): array {
    return hogcare_lab_transition($db, $tenantId, $actor, $sampleId, $now,
        static function (array $row, array $caps, string $now) use ($actor): array {
            hogcare_lab_require_process($row, $caps);
            hogcare_lab_require_status($row, 'erstellt', 'Diese Probe wurde bereits angenommen oder abgeschlossen.');
            return ['status = \'angenommen\', received_at = ?, received_by_membership_id = ?',
                [$now, (int)$actor['membershipId']], 'sample.received'];
        });
}

/** Befund + optionale Empfehlung (keine Medikamenten-/Dosierungsangaben). */
function hogcare_lab_finding(PDO $db, int $tenantId, array $actor, int $sampleId, array $data, ?string $now = null): array {
    $finding = $data['finding'] ?? null;
    if (!is_string($finding) || trim($finding) === '' || mb_strlen(trim($finding)) > 4000) {
        throw new HogcareLabException('Bitte einen Befund eintragen (höchstens 4000 Zeichen).', 422, 'finding_invalid');
    }
    $recommendation = $data['recommendation'] ?? null;
    if ($recommendation !== null && (!is_string($recommendation) || mb_strlen(trim($recommendation)) > 2000)) {
        throw new HogcareLabException('Empfehlung darf höchstens 2000 Zeichen lang sein.', 422, 'recommendation_invalid');
    }
    $recommendation = is_string($recommendation) && trim($recommendation) !== '' ? trim($recommendation) : null;
    return hogcare_lab_transition($db, $tenantId, $actor, $sampleId, $now,
        static function (array $row, array $caps, string $now) use ($actor, $finding, $recommendation): array {
            hogcare_lab_require_process($row, $caps);
            hogcare_lab_require_status($row, 'angenommen', 'Ein Befund ist erst nach der Probenannahme möglich und kann nicht überschrieben werden.');
            $visibleUntil = $row['target_kind'] === 'labor' ? hogcare_lab_visible_until($now) : null;
            return ['status = \'befundet\', finding_at = ?, finding_by_membership_id = ?,'
                . ' finding_text = ?, recommendation_text = ?, lab_visible_until = ?',
                [$now, (int)$actor['membershipId'], trim($finding), $recommendation, $visibleUntil],
                'sample.finding'];
        });
}

/** Ungenügende Probe ablehnen (Grund Pflicht), danach 14 Tage lesend für Labor. */
function hogcare_lab_reject(PDO $db, int $tenantId, array $actor, int $sampleId, array $data, ?string $now = null): array {
    $reason = $data['reason'] ?? null;
    if (!is_string($reason) || trim($reason) === '' || mb_strlen(trim($reason)) > 1000) {
        throw new HogcareLabException('Bitte einen Ablehnungsgrund eintragen (höchstens 1000 Zeichen).', 422, 'reason_invalid');
    }
    return hogcare_lab_transition($db, $tenantId, $actor, $sampleId, $now,
        static function (array $row, array $caps, string $now) use ($actor, $reason): array {
            hogcare_lab_require_process($row, $caps);
            hogcare_lab_require_status($row, 'angenommen', 'Ablehnen ist erst nach der Probenannahme möglich.');
            $visibleUntil = $row['target_kind'] === 'labor' ? hogcare_lab_visible_until($now) : null;
            return ['status = \'abgelehnt\', rejected_at = ?, rejected_by_membership_id = ?,'
                . ' rejection_reason = ?, lab_visible_until = ?',
                [$now, (int)$actor['membershipId'], trim($reason), $visibleUntil],
                'sample.rejected'];
        });
}

/** Storno nur durch samples.manage (Stationsleitung/-personal/Admin), nie durch Labor. */
function hogcare_lab_cancel(PDO $db, int $tenantId, array $actor, int $sampleId, ?string $now = null): array {
    return hogcare_lab_transition($db, $tenantId, $actor, $sampleId, $now,
        static function (array $row, array $caps, string $now): array {
            if (!$caps['manage']) {
                throw new HogcareLabException('Stornieren darf nur die Station.', 403, 'samples_forbidden');
            }
            if (!in_array((string)$row['status'], ['erstellt', 'angenommen'], true)) {
                throw new HogcareLabException('Abgeschlossene Proben können nicht storniert werden.', 409, 'sample_status_conflict');
            }
            return ['status = \'storniert\'', [], 'sample.cancelled'];
        });
}
