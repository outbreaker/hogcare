<?php
declare(strict_types=1);
require_once __DIR__ . '/cases-lib.php';
require_once __DIR__ . '/places-lib.php';
require_once __DIR__ . '/case-contacts-lib.php';

/**
 * Kernpfad Fallzuweisung (Issues #18/#33, Grundlage fuer #23/#24).
 *
 * Entschiedene Defaults:
 * - Genau eine aktive verantwortliche Person (Mitgliedschaft) plus
 *   optional ein Platz, Zuweisung sofort wirksam, Ablehnung mit Grund.
 * - Fallstatus aktiv/abgeschlossen plus Abschlussart; die Phase
 *   (station/innen/aussen) ist ein Snapshot der Zuweisung.
 * - Rollen-Union plus Zuweisungsgrenze: Stationsleitung/-personal,
 *   Admin und Tierarzt sehen alle Faelle (cases.view_all), Paeppler
 *   nur aktuell ihnen zugewiesene. Nach einer Uebergabe verliert die
 *   vorherige Person den Fallzugriff; ihre Eintraege bleiben in der
 *   Historie attribuiert. Labor allein bekommt hier nie Fall- oder
 *   Finder-Daten (Proben-Sicht ist ein eigener Pfad, Strang C); wer
 *   Labor+Paeppler ist und als Paeppler zugewiesen wurde, sieht den
 *   Fall ueber die Paeppler-Rolle, aber nie Finder-/Kontakt-PII.
 * - Finder-Daten nur Stationsleitung/-personal/Admin (finder.view)
 *   oder aktuell zugewiesene Paeppler ohne Labor-Rolle. Tierarzt:
 *   Akte ohne Finder.
 * - Fremder Verein und nicht sichtbarer Fall sind beide 404.
 *
 * Platzbelegung laeuft ueber die Primitive aus places-lib.php in
 * derselben Transaktion (reserve/release), Sperrreihenfolge immer
 * Fall -> Zuweisung -> Plaetze aufsteigend nach ID.
 */

const HOGCARE_CASE_PHASES = [
    'station' => 'Station',
    'innen' => 'Innenpflege',
    'aussen' => 'Außenpflege',
    // Tierarzt ist eine Phase (Ueberweisung, Issue #34), keine
    // Abschlussart: Der Fall bleibt aktiv und kehrt danach zurueck.
    'tierarzt' => 'Tierarzt',
];
// Schreibpfad: nur diese Abschlussarten sind neu waehlbar. Tierarzt
// ist ausschliesslich aktive Zuweisungsphase (Issue #34), keine
// Abschlussart; hogcare_case_close() lehnt 'tierarzt' ab.
const HOGCARE_CASE_CLOSURE_TYPES = [
    'auswilderung' => 'Auswilderung',
    'euthanasie' => 'Euthanasie',
    'rueckgabe_finder' => 'Rückgabe an Finder',
    'tod' => 'Tod',
    'verlegung' => 'Verlegung',
];
// Nur lesbar: historische Altwerte (vor #34 als Abschlussart
// gespeichert) bleiben beschriftet, sind aber nicht neu waehlbar.
const HOGCARE_CASE_CLOSURE_LABELS = HOGCARE_CASE_CLOSURE_TYPES + [
    'tierarzt' => 'Übergabe an Tierarzt',
];
const HOGCARE_CASE_ASSIGNABLE_ROLES = [
    'stationsleitung', 'stationspersonal', 'innenpaeppler', 'aussenpaeppler',
    'tierarzt',
];

final class HogcareCaseAssignmentException extends RuntimeException {
    public function __construct(
        string $message,
        public readonly int $status,
        public readonly string $errorCode = '',
        public readonly array $extra = [],
    ) {
        parent::__construct($message);
    }
}

function hogcare_case_assignment_audit(
    PDO $db, int $tenantId, int $actorUserId, string $action, int $caseId, array $metadata = [],
    string $entityType = 'case'
): void {
    // Kanonisches Audit-Schema (007/008), nur IDs und Codes, keine
    // Freitexte (Uebergabe-/Ablehnungsgruende stehen in der Historie).
    $db->prepare(
        'INSERT INTO audit_events (tenant_id, actor_user_id, action, event_type, entity_type, entity_id, metadata)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $tenantId, $actorUserId, $action, $action, $entityType, (string)$caseId,
        $metadata === [] ? null : json_encode($metadata, JSON_UNESCAPED_SLASHES),
    ]);
}

function hogcare_case_assignment_lock(PDO $db): string {
    return $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
}

/** Fall vereinsgebunden laden; fremd/nicht vorhanden = null (404). */
function hogcare_case_find(PDO $db, int $tenantId, int $caseId, bool $forUpdate = false): ?array {
    $lock = $forUpdate ? hogcare_case_assignment_lock($db) : '';
    $stmt = $db->prepare('SELECT * FROM cases WHERE tenant_id = ? AND id = ? LIMIT 1' . $lock);
    $stmt->execute([$tenantId, $caseId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function hogcare_case_active_assignment(PDO $db, int $tenantId, int $caseId, bool $forUpdate = false): ?array {
    $lock = $forUpdate ? hogcare_case_assignment_lock($db) : '';
    $stmt = $db->prepare(
        'SELECT * FROM case_assignments
         WHERE tenant_id = ? AND case_id = ? AND ended_at IS NULL LIMIT 1' . $lock
    );
    $stmt->execute([$tenantId, $caseId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Serverseitiges Zugriffspraedikat, einzige Quelle fuer Liste/Detail
 * und alle Aktionen. null = nicht sichtbar (Endpunkt antwortet 404,
 * Existenz wird nicht verraten).
 * @return ?array{case:array,assignment:?array,canViewAll:bool,isAssigned:bool,
 *                canFinder:bool,canAssign:bool,canClose:bool,canReopen:bool,canEditMasterData:bool,canViewMasterDataChanges:bool}
 */
function hogcare_case_access(
    PDO $db, int $tenantId, int $membershipId, array $roles, int $caseId
): ?array {
    $case = hogcare_case_find($db, $tenantId, $caseId);
    if ($case === null) {
        return null;
    }
    $assignment = hogcare_case_active_assignment($db, $tenantId, $caseId);
    $canViewAll = hogcare_cases_roles_can($roles, 'cases.view_all');
    $canViewAssigned = hogcare_cases_roles_can($roles, 'cases.view_assigned');
    $isAssigned = $assignment !== null && (int)$assignment['membership_id'] === $membershipId;
    // Fail-closed: eine aktive Zuweisung allein verleiht keinen Zugriff,
    // wenn die aktuellen Rollen kein cases.view_* mehr geben (z. B. nach
    // Rollenentzug bei fortbestehender Zuweisung).
    if (!$canViewAll && !($canViewAssigned && $isAssigned)) {
        return null;
    }
    $isCarer = in_array('innenpaeppler', $roles, true) || in_array('aussenpaeppler', $roles, true);
    return [
        'case' => $case,
        'assignment' => $assignment,
        'canViewAll' => $canViewAll,
        'isAssigned' => $isAssigned,
        // Finder: Station/Admin ueber finder.view, sonst nur die
        // aktuell zugewiesene Paeppler-Person. Mitgliedschaften mit
        // Labor-Rolle nie, auch nicht als zugewiesene Paeppler.
        'canFinder' => !hogcare_roles_include_labor($roles)
            && (hogcare_cases_roles_can($roles, 'finder.view') || ($isAssigned && $isCarer)),
        'canAssign' => hogcare_cases_roles_can($roles, 'cases.assign'),
        'canClose' => ($case['status'] ?? 'aktiv') === 'aktiv'
            && hogcare_cases_roles_can($roles, 'cases.close'),
        'canReopen' => ($case['status'] ?? 'aktiv') === 'abgeschlossen'
            && hogcare_cases_roles_can($roles, 'cases.reopen'),
        'canEditMasterData' => ($case['status'] ?? 'aktiv') === 'aktiv'
            && hogcare_cases_roles_can($roles, 'cases.edit_master_data'),
        // Historie bleibt fuer Station/Admin auch nach Abschluss lesbar;
        // nur das Bearbeiten-Formular haengt am aktiven Status.
        'canViewMasterDataChanges' => hogcare_cases_roles_can($roles, 'cases.edit_master_data'),
    ];
}

function hogcare_case_assignment_target_type(?string $targetType, string $phase): string {
    // Altbestand aus der Vorschau: Winterschlaf war kurz ein Zieltyp,
    // ist aber nur ein Zweck des Aussenplatzes. Nach aussen immer
    // auf die kanonische Phase normalisieren (innen bleibt innen).
    // Nur die vier Zieltypen sind gueltig; alles andere faellt auf
    // die gespeicherte Phase zurueck.
    $normalizedPhase = $phase === 'winterschlaf' ? 'aussen' : $phase;
    if ($targetType === null
        || !in_array($targetType, ['station', 'innen', 'aussen', 'tierarzt'], true)) {
        return $normalizedPhase;
    }
    return $targetType;
}

function hogcare_case_assignment_dto(array $row): array {
    // Phase aus dem Zieltyp (#204): target_type ist massgeblich,
    // die gespeicherte Phase nur Altbestand ohne Zieltyp.
    $phase = hogcare_case_assignment_target_type(
        ($row['target_type'] ?? null) === null ? null : (string)$row['target_type'],
        (string)$row['phase']);
    return [
        'id' => (int)$row['id'],
        'membershipId' => ($row['membership_id'] ?? null) === null ? null : (int)$row['membership_id'],
        'stationId' => ($row['station_id'] ?? null) === null ? null : (int)$row['station_id'],
        'stationName' => isset($row['assignment_station_name']) && $row['assignment_station_name'] !== null ? (string)$row['assignment_station_name'] : null,
        'veterinarianId' => ($row['veterinarian_id'] ?? null) === null ? null : (int)$row['veterinarian_id'],
        'veterinarianName' => isset($row['veterinarian_name']) && $row['veterinarian_name'] !== null ? (string)$row['veterinarian_name'] : null,
        'targetType' => hogcare_case_assignment_target_type(
            ($row['target_type'] ?? null) === null ? null : (string)$row['target_type'], (string)$row['phase']),
        'memberName' => isset($row['member_name']) && $row['member_name'] !== null
            ? (string)$row['member_name'] : null,
        'placeId' => $row['place_id'] === null ? null : (int)$row['place_id'],
        'placeName' => isset($row['place_name']) && $row['place_name'] !== null
            ? (string)$row['place_name'] : null,
        'phase' => $phase,
        'phaseLabel' => HOGCARE_CASE_PHASES[$phase] ?? $phase,
        'assignedByMembershipId' => (int)$row['assigned_by_membership_id'],
        'assignedByName' => isset($row['assigned_by_name']) && $row['assigned_by_name'] !== null
            ? (string)$row['assigned_by_name'] : null,
        'assignedAt' => str_replace(' ', 'T', (string)$row['assigned_at']),
        'handoverNote' => $row['handover_note'] === null ? null : (string)$row['handover_note'],
        'endedAt' => $row['ended_at'] === null ? null : str_replace(' ', 'T', (string)$row['ended_at']),
        'endReason' => $row['end_reason'] === null ? null : (string)$row['end_reason'],
        'declineReason' => $row['decline_reason'] === null ? null : (string)$row['decline_reason'],
        'isActive' => $row['ended_at'] === null,
    ];
}

function hogcare_case_assignment_has_target_columns(PDO $db): bool {
    // WeakMap pro Verbindung (wie Snapshot-Erkennung unten): ein
    // globaler Cache wuerde den Schema-Stand einer anderen DB liefern.
    // Vollstaendig nur mit allen drei Spalten UND Tierarzt-Tabelle,
    // sonst wuerden Detail/Liste im JOIN auf fehlende Tabelle laufen.
    static $cache = null;
    $cache ??= new WeakMap();
    if (isset($cache[$db])) return $cache[$db];
    try {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $cols = $db->query("PRAGMA table_info(case_assignments)")->fetchAll(PDO::FETCH_ASSOC);
            $names = array_column($cols, 'name');
            $table = $db->query(
                "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'veterinarians'"
            )->fetchColumn();
            $result = in_array('station_id', $names, true)
                && in_array('veterinarian_id', $names, true)
                && in_array('target_type', $names, true) && (int)$table === 1;
        } else {
            $stmt = $db->prepare(
                "SELECT (SELECT COUNT(*) FROM information_schema.COLUMNS
                          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_assignments'
                            AND COLUMN_NAME IN ('station_id','veterinarian_id','target_type'))
                      + (SELECT COUNT(*) FROM information_schema.TABLES
                          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'veterinarians')"
            );
            $stmt->execute(); $result = (int)$stmt->fetchColumn() === 4;
        }
    } catch (Throwable) { $result = false; }
    return $cache[$db] = $result;
}
function hogcare_case_assignment_select(PDO $db): string {
    $extra = hogcare_case_assignment_has_target_columns($db)
        ? ', st.name AS assignment_station_name, v.name AS veterinarian_name'
        : ', NULL AS assignment_station_name, NULL AS veterinarian_name, NULL AS station_id, NULL AS veterinarian_id, NULL AS target_type';
    $joins = hogcare_case_assignment_has_target_columns($db)
        ? ' LEFT JOIN stations st ON st.id = a.station_id AND st.tenant_id = a.tenant_id'
          . ' LEFT JOIN veterinarians v ON v.id = a.veterinarian_id AND v.tenant_id = a.tenant_id' : '';
    return 'SELECT a.*' . $extra . ', COALESCE(m.offboard_label, u.display_name) AS member_name, p.name AS place_name,'
        . ' COALESCE(am.offboard_label, au.display_name) AS assigned_by_name'
        . ' FROM case_assignments a'
        . ' LEFT JOIN tenant_memberships m ON m.id = a.membership_id AND m.tenant_id = a.tenant_id'
        . ' LEFT JOIN users u ON u.id = m.user_id'
        . ' LEFT JOIN places p ON p.id = a.place_id AND p.tenant_id = a.tenant_id'
        . $joins
        . ' JOIN tenant_memberships am ON am.id = a.assigned_by_membership_id AND am.tenant_id = a.tenant_id'
        . ' JOIN users au ON au.id = am.user_id';
}
const HOGCARE_CASE_ASSIGNMENT_SELECT =
    'SELECT a.*, NULL AS assignment_station_name, NULL AS veterinarian_name, COALESCE(m.offboard_label, u.display_name) AS member_name, p.name AS place_name,
            COALESCE(am.offboard_label, au.display_name) AS assigned_by_name
     FROM case_assignments a
     LEFT JOIN tenant_memberships m ON m.id = a.membership_id AND m.tenant_id = a.tenant_id
     LEFT JOIN users u ON u.id = m.user_id
     LEFT JOIN places p ON p.id = a.place_id AND p.tenant_id = a.tenant_id
     JOIN tenant_memberships am ON am.id = a.assigned_by_membership_id AND am.tenant_id = a.tenant_id
     JOIN users au ON au.id = am.user_id';

/** Minimale, ebenfalls serverseitig berechtigte Daten für ein Boxenetikett. */
function hogcare_case_label_detail(
    PDO $db, int $tenantId, int $membershipId, array $roles, int $caseId
): ?array {
    $access = hogcare_case_access($db, $tenantId, $membershipId, $roles, $caseId);
    if ($access === null) {
        return null;
    }
    return [
        'id' => (int)$access['case']['id'],
        'caseNumber' => (string)$access['case']['case_number'],
    ];
}

function hogcare_case_membership_name(PDO $db, int $tenantId, mixed $membershipId): ?string {
    if (!is_numeric($membershipId) || (int)$membershipId < 1) { return null; }
    $stmt = $db->prepare(
        'SELECT COALESCE(m.offboard_label, u.display_name) AS name
         FROM tenant_memberships m JOIN users u ON u.id = m.user_id
         WHERE m.tenant_id = ? AND m.id = ? LIMIT 1'
    );
    $stmt->execute([$tenantId, (int)$membershipId]);
    $name = $stmt->fetchColumn();
    return $name === false || $name === null ? null : (string)$name;
}

function hogcare_case_master_data_has_snapshots(PDO $db): bool {
    // Snapshot-faehig nur mit ALLEN fuenf Spalten aus Migration 032.
    // Fehlt eine (vor 032 oder Teil-Migration), bleibt das Detail
    // lesbar und Rollback ist nicht verfuegbar (409 statt Fake);
    // ein SELECT auf die fehlende Spalte darf nie laufen.
    // WeakMap statt spl_object_id: Objekt-IDs werden nach dem
    // Zerstoeren einer PDO-Verbindung wiederverwendet und koennten
    // sonst den Schema-Stand einer fremden Verbindung liefern.
    static $cache = null;
    $cache ??= new WeakMap();
    if (isset($cache[$db])) { return $cache[$db]; }
    $columns = ['change_kind', 'previous_values', 'new_values',
        'result_version', 'rolled_back_change_id'];
    $marks = implode(',', array_fill(0, count($columns), '?'));
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $stmt = $db->prepare(
            "SELECT COUNT(*) FROM pragma_table_info('case_master_data_changes') WHERE name IN ($marks)"
        );
        $stmt->execute($columns);
    } else {
        $stmt = $db->prepare(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME IN ($marks)"
        );
        $stmt->execute(['case_master_data_changes', ...$columns]);
    }
    return $cache[$db] = (int)$stmt->fetchColumn() === count($columns);
}

function hogcare_case_master_data_snapshot(mixed $json): ?array {
    // Fachlich wie updateMasterData validieren, sonst fail-closed
    // null (Detail zeigt keinen Rollback, Rollback antwortet 409):
    // genau die sieben Stammdaten-Felder (keine Zusatz-/Finder-Keys),
    // Textlimits/Trimmen wie hogcare_case_assignment_text, Gewicht
    // ganze Zahl 1..100000 oder null. Ein manipulierter oder
    // veralteter Snapshot darf keine Werte in den Fall schreiben,
    // die der normale Schreibpfad ablehnen wuerde. Ausnahme
    // Tiername (#179): Snapshots vor Migration 038 kennen ihn
    // nicht; der Schluessel fehlt dann im Ergebnis (unbekannt),
    // statt als null einen spaeter vergebenen Namen zu loeschen.
    if (!is_string($json) || $json === '') { return null; }
    $values = json_decode($json, true);
    if (!is_array($values)) { return null; }
    $limits = [
        'animalName' => 190, 'intakeReason' => 255, 'sex' => 64, 'ageClass' => 64,
        'condition' => 2000, 'notes' => 2000,
    ];
    foreach (array_keys($values) as $key) {
        if ($key !== 'weightGrams' && !array_key_exists($key, $limits)) { return null; }
    }
    $weight = $values['weightGrams'] ?? null;
    if (!array_key_exists('weightGrams', $values)
        || ($weight !== null && (!is_int($weight) || $weight < 1 || $weight > 100000))) {
        return null;
    }
    $snapshot = ['intakeReason' => null, 'weightGrams' => $weight,
        'sex' => null, 'ageClass' => null, 'condition' => null, 'notes' => null];
    if (array_key_exists('animalName', $values)) {
        // Gleiche Schluesselreihenfolge wie $current (=== Vergleiche).
        $snapshot = ['animalName' => null] + $snapshot;
    }
    foreach ($limits as $key => $max) {
        // Tiername (#179) fehlt in Snapshots vor Migration 038:
        // unbekannt, nicht null (siehe oben).
        if (!array_key_exists($key, $values)) {
            if ($key === 'animalName') { continue; }
            return null;
        }
        $value = $values[$key];
        if ($value === null) { continue; }
        if (!is_string($value) || mb_strlen(trim($value)) > $max) { return null; }
        $snapshot[$key] = trim($value) === '' ? null : trim($value);
    }
    return $snapshot;
}

function hogcare_case_master_data_changes(PDO $db, int $tenantId, int $caseId): array {
    // Vor Migration 028 (Bestandstests/alte Preview auf gemeinsamer
    // Test-DB) gibt es die Historie noch nicht; Detail bleibt lesbar.
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $exists = $db->query(
            "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'case_master_data_changes'"
        )->fetchColumn();
    } else {
        $stmt = $db->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
        );
        $stmt->execute(['case_master_data_changes']);
        $exists = $stmt->fetchColumn();
    }
    if ((int)$exists === 0) { return []; }
    $snapshots = hogcare_case_master_data_has_snapshots($db);
    $extra = $snapshots
        ? ', c.id, c.change_kind, c.previous_values, c.new_values, c.result_version, c.rolled_back_change_id'
        : '';
    $stmt = $db->prepare(
        'SELECT c.changed_fields, c.reason, c.created_at' . $extra . ',
                COALESCE(m.offboard_label, u.display_name) AS actor_name
         FROM case_master_data_changes c
         JOIN tenant_memberships m ON m.tenant_id = c.tenant_id AND m.id = c.actor_membership_id
         JOIN users u ON u.id = m.user_id
         WHERE c.tenant_id = ? AND c.case_id = ? ORDER BY c.created_at DESC, c.id DESC LIMIT 50'
    );
    $stmt->execute([$tenantId, $caseId]);
    return array_map(static function (array $row) use ($snapshots): array {
        $fields = json_decode((string)$row['changed_fields'], true);
        $previous = $snapshots ? hogcare_case_master_data_snapshot($row['previous_values'] ?? null) : null;
        return [
            'id' => $snapshots ? (int)$row['id'] : null,
            'kind' => $snapshots ? (string)($row['change_kind'] ?? 'update') : 'update',
            'changedFields' => is_array($fields) ? array_values(array_filter($fields, 'is_string')) : [],
            'reason' => (string)$row['reason'],
            'actorName' => $row['actor_name'] === null ? null : (string)$row['actor_name'],
            'createdAt' => str_replace(' ', 'T', (string)$row['created_at']),
            // Alt/Neu nur hier (Station/Admin), nie Finder-Felder;
            // Audit traegt weiter nur Feld-Codes und IDs.
            'previousValues' => $previous,
            'newValues' => $snapshots ? hogcare_case_master_data_snapshot($row['new_values'] ?? null) : null,
            'resultVersion' => $snapshots && ($row['result_version'] ?? null) !== null
                ? (int)$row['result_version'] : null,
            'rolledBackChangeId' => $snapshots && ($row['rolled_back_change_id'] ?? null) !== null
                ? (int)$row['rolled_back_change_id'] : null,
            'canRollback' => $previous !== null,
        ];
    }, $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/** Detail inkl. Historie; Finder nur wenn das Praedikat es erlaubt. */
function hogcare_case_detail(PDO $db, int $tenantId, int $membershipId, array $roles, int $caseId): ?array {
    $access = hogcare_case_access($db, $tenantId, $membershipId, $roles, $caseId);
    if ($access === null) {
        return null;
    }
    $case = $access['case'];
    $stmt = $db->prepare(
        hogcare_case_assignment_select($db)
        . ' WHERE a.tenant_id = ? AND a.case_id = ? ORDER BY a.assigned_at, a.id'
    );
    $stmt->execute([$tenantId, $caseId]);
    $history = array_map('hogcare_case_assignment_dto', $stmt->fetchAll(PDO::FETCH_ASSOC));
    $current = null;
    foreach ($history as $entry) {
        if ($entry['isActive']) {
            $current = $entry;
        }
    }
    $station = $db->prepare('SELECT id, name, code FROM stations WHERE tenant_id = ? AND id = ? LIMIT 1');
    $station->execute([$tenantId, (int)$case['station_id']]);
    $stationRow = $station->fetch(PDO::FETCH_ASSOC) ?: [];
    // Aktuelles Gewicht fuer Kartenkopf/Boxenetikett (#164): letzter
    // wirksamer Gewichtseintrag (Korrektur ersetzt, Storno zaehlt
    // nicht). Vor Migration 015 bleibt das Feld leer und die UI
    // faellt auf das Stammdaten-Gewicht zurueck.
    $latestWeight = null;
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $historyExists = $db->query(
            "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'case_history_entries'"
        )->fetchColumn();
    } else {
        $historyStmt = $db->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
        );
        $historyStmt->execute(['case_history_entries']);
        $historyExists = $historyStmt->fetchColumn();
    }
    if ((int)$historyExists > 0) {
        $weightStmt = $db->prepare(
            "SELECT e.weight_grams, e.occurred_at FROM case_history_entries e
             WHERE e.tenant_id = ? AND e.case_id = ? AND e.entry_type = 'weight'
               AND e.entry_kind <> 'void' AND e.weight_grams IS NOT NULL
               AND NOT EXISTS (SELECT 1 FROM case_history_entries x
                               WHERE x.tenant_id = e.tenant_id AND x.corrects_entry_id = e.id)
             ORDER BY e.occurred_at DESC, e.id DESC LIMIT 1"
        );
        $weightStmt->execute([$tenantId, $caseId]);
        $latestWeight = $weightStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    $detail = [
        'id' => (int)$case['id'],
        'caseNumber' => (string)$case['case_number'],
        'status' => (string)($case['status'] ?? 'aktiv'),
        'closureType' => ($case['closure_type'] ?? null) === null ? null : (string)$case['closure_type'],
        'closureLabel' => isset($case['closure_type']) && $case['closure_type'] !== null
            ? (HOGCARE_CASE_CLOSURE_LABELS[(string)$case['closure_type']] ?? (string)$case['closure_type']) : null,
        'closedAt' => ($case['closed_at'] ?? null) === null ? null
            : str_replace(' ', 'T', (string)$case['closed_at']),
        'closureNote' => ($case['closure_note'] ?? null) === null ? null : (string)$case['closure_note'],
        'closedByName' => hogcare_case_membership_name($db, $tenantId, $case['closed_by_membership_id'] ?? null),
        'releaseRequestedAt' => ($case['release_requested_at'] ?? null) === null ? null
            : str_replace(' ', 'T', (string)$case['release_requested_at']),
        'releaseRequestedByName' => hogcare_case_membership_name(
            $db, $tenantId, $case['release_requested_by_membership_id'] ?? null),
        'intakeAt' => str_replace(' ', 'T', (string)$case['intake_at']),
        'animalName' => ($case['animal_name'] ?? null) === null ? null : (string)$case['animal_name'],
        'intakeReason' => $case['intake_reason'] === null ? null : (string)$case['intake_reason'],
        'weightGrams' => $case['weight_grams'] === null ? null : (int)$case['weight_grams'],
        'latestWeightGrams' => $latestWeight === null ? null : (int)$latestWeight['weight_grams'],
        'latestWeightAt' => $latestWeight === null ? null
            : str_replace(' ', 'T', (string)$latestWeight['occurred_at']),
        'sex' => $case['sex'] === null ? null : (string)$case['sex'],
        'ageClass' => $case['age_class'] === null ? null : (string)$case['age_class'],
        'condition' => $case['condition_notes'] === null ? null : (string)$case['condition_notes'],
        'notes' => $case['notes'] === null ? null : (string)$case['notes'],
        'stationId' => (int)$case['station_id'],
        'stationName' => isset($stationRow['name']) ? (string)$stationRow['name'] : null,
        'stationCode' => isset($stationRow['code']) ? (string)$stationRow['code'] : null,
        'phase' => $current['phase'] ?? null,
        'phaseLabel' => $current['phaseLabel'] ?? null,
        'assignment' => $current,
        'history' => $history,
        'canAssign' => $access['canAssign'],
        'canClose' => $access['canClose'],
        'canReopen' => $access['canReopen'],
        'canEditMasterData' => $access['canEditMasterData'],
        'masterDataVersion' => max(1, (int)($case['master_data_version'] ?? 1)),
        'canMarkRelease' => ($case['status'] ?? 'aktiv') === 'aktiv'
            && $access['isAssigned'] && in_array('aussenpaeppler', $roles, true)
            && ($case['release_requested_at'] ?? null) === null,
        'isAssignedToMe' => $access['isAssigned'],
    ];
    if ($access['canViewMasterDataChanges']) {
        // Aenderungsgruende koennen Freitext enthalten: nur Station/Admin,
        // nicht zugewiesene Paeppler, Tierarzt oder Labor.
        $detail['masterDataChanges'] = hogcare_case_master_data_changes($db, $tenantId, $caseId);
    }
    if ($access['canFinder']) {
        // Strukturell getrennt geladen, nie per Join in Liste/Detail.
        $finderStmt = $db->prepare(
            'SELECT finder_name, find_location, finder_contact, delivered_by
             FROM case_finder_details WHERE tenant_id = ? AND case_id = ? LIMIT 1'
        );
        $finderStmt->execute([$tenantId, $caseId]);
        $finder = $finderStmt->fetch(PDO::FETCH_ASSOC);
        if ($finder) {
            $persons = hogcare_case_person_get_all($db, $tenantId, $caseId);
            $detail['finder'] = [
                'name' => (string)$finder['finder_name'],
                'findLocation' => (string)$finder['find_location'],
                'contact' => $finder['finder_contact'] === null ? null : (string)$finder['finder_contact'],
                'deliveredBy' => $finder['delivered_by'] === null ? null : (string)$finder['delivered_by'],
                // Strukturiert (#159) nur hier im canFinder-Block;
                // Labor/Tierarzt erhalten den Finder-Block nie.
                'contactDetails' => $persons['finder_contact'],
                'deliveredByDetails' => $persons['delivered_by'],
            ];
            $contact = hogcare_case_contact_get($db, $tenantId, $caseId);
            if ($contact !== null) { $detail['contactPerson'] = $contact; }
        }
    }
    return $detail;
}


/**
 * Live-Suche "Fall öffnen" (#179): Teiltreffer auf Fallnummer
 * (laufende Nummer ohne führende Nullen/Präfix tolerant), Tiername
 * und Findername (finder.view vereinsweit, Päppler nur fallgebunden
 * bei aktuell eigener Zuweisung). Sichtbarkeit serverseitig:
 * view_all alle, Päppler nur aktuell zugewiesene, Labor nur Fälle
 * mit Probe im Labor-Sichtfenster (ausstehend oder 14 Tage nach
 * Befund/Ablehnung, wie lab-lib). Finder-Join/-Suche/-Feld sind an
 * diese Rechte gebunden; Labor/Tierarzt erhalten strukturell kein
 * Finder-Feld und können nicht nach Findername suchen, Labor auch
 * keinen Platz. Keine Kontakt-PII in Vorschlägen.
 * Leere Eingabe = keine Vorschläge (UI zeigt Hinweis).
 */
function hogcare_case_search_suggestions(
    PDO $db, int $tenantId, int $membershipId, array $roles, string $query, ?string $now = null
): array {
    $query = trim($query);
    if ($query === '') { return []; }
    if (mb_strlen($query) > 100) {
        throw new HogcareCaseAssignmentException('Die Suche ist zu lang.', 422, 'search_invalid');
    }
    $canViewAll = hogcare_cases_roles_can($roles, 'cases.view_all');
    $canAssigned = hogcare_cases_roles_can($roles, 'cases.view_assigned');
    $canLabor = hogcare_cases_roles_can($roles, 'samples.view_pending')
        && hogcare_cases_roles_can($roles, 'samples.result');
    if (!$canViewAll && !$canAssigned && !$canLabor) {
        throw new HogcareCaseAssignmentException(
            'Fälle sind für Ihre Rolle nicht verfügbar.', 403, 'cases_forbidden');
    }
    $canFinder = hogcare_cases_roles_can($roles, 'finder.view');
    $isCarer = in_array('innenpaeppler', $roles, true)
        || in_array('aussenpaeppler', $roles, true);
    // Paeppler sehen Finder-Daten nur in der eigenen Akte; die Suche
    // darf deshalb nur bei aktuell eigener Zuweisung auf den
    // Findernamen matchen (auch nicht ueber ein Labor-Sichtfenster
    // auf fremde Faelle, Labor+Paeppler-Kombination).
    $canFinderAssigned = !hogcare_roles_include_labor($roles) && $isCarer && $canAssigned;
    $canFinderSearch = $canFinder || $canFinderAssigned;
    $now ??= (new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin')))
        ->format('Y-m-d H:i:s');
    $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $query) . '%';
    $match = ["LOWER(c.case_number) LIKE LOWER(?) ESCAPE '!'",
        "LOWER(c.animal_name) LIKE LOWER(?) ESCAPE '!'"];
    $params = [$like, $like];
    if (preg_match('/^\d+$/', $query)) {
        // Nur laufende Nummer, führende Nullen egal ("7" wie "0007").
        $match[] = 'c.case_number_seq = ?';
        $params[] = (int)$query;
    }
    if ($canFinder) {
        $match[] = "f.finder_name LIKE ? ESCAPE '!'";
        $params[] = $like;
    } elseif ($canFinderAssigned) {
        $match[] = "(a.membership_id = ?"
            . " AND f.finder_name LIKE ? ESCAPE '!')";
        $params[] = $membershipId;
        $params[] = $like;
    }
    $visibility = [];
    $visibilityParams = [];
    if ($canViewAll) { $visibility[] = '1 = 1'; }
    if ($canAssigned) {
        $visibility[] = 'a.membership_id = ?';
        $visibilityParams[] = $membershipId;
    }
    if ($canLabor) {
        $visibility[] = "EXISTS (SELECT 1 FROM case_samples ls
            WHERE ls.tenant_id = c.tenant_id AND ls.case_id = c.id
              AND ls.target_kind = 'labor'
              AND (ls.status IN ('erstellt', 'angenommen')
                   OR (ls.status IN ('befundet', 'abgelehnt')
                       AND ls.lab_visible_until > ?)))";
        $visibilityParams[] = $now;
    }
    // Findername nur ausgeben, wenn vereinsweit berechtigt oder die
    // aktive Zuweisung die eigene Paeppler-Zuweisung ist.
    $finderSelect = $canFinderSearch
        ? ', CASE WHEN ' . ($canFinder ? '1 = 1' : 'a.membership_id = ' . $membershipId)
            . ' THEN f.finder_name ELSE NULL END AS finder_name' : '';
    $finderJoin = $canFinderSearch
        ? ' LEFT JOIN case_finder_details f ON f.tenant_id = c.tenant_id AND f.case_id = c.id' : '';
    // Neueste sichtbare Labor-Probe fuer den Labor-Einstieg (Labor
    // allein oeffnet keine Fallakte, sondern die Laboransicht).
    $labSelect = $canLabor ? ", (SELECT ls2.id FROM case_samples ls2
            WHERE ls2.tenant_id = cand.tenant_id AND ls2.case_id = cand.id
              AND ls2.target_kind = 'labor'
              AND (ls2.status IN ('erstellt', 'angenommen')
                   OR (ls2.status IN ('befundet', 'abgelehnt')
                       AND ls2.lab_visible_until > ?))
            ORDER BY CASE WHEN ls2.status IN ('erstellt', 'angenommen') THEN 0 ELSE 1 END,
                     ls2.id DESC LIMIT 1) AS lab_sample_id" : ', NULL AS lab_sample_id';
    // Zieltyp-Spalten erst nach Migration 041; vorher keine
    // Referenz darauf (Alt-Vorschau auf gemeinsamer Test-DB).
    $hasTargets = hogcare_case_assignment_has_target_columns($db);
    $targetCandSelect = $hasTargets
        ? ', a.target_type, a.station_id AS assignment_station_id, a.veterinarian_id'
        : ', NULL AS target_type, NULL AS assignment_station_id, NULL AS veterinarian_id';
    $targetOuterSelect = $hasTargets
        ? ', ast.name AS assignment_station_name, v.name AS veterinarian_name'
        : ', NULL AS assignment_station_name, NULL AS veterinarian_name';
    $targetJoins = $hasTargets
        ? ' LEFT JOIN stations ast ON ast.id = cand.assignment_station_id AND ast.tenant_id = cand.tenant_id'
          . ' LEFT JOIN veterinarians v ON v.id = cand.veterinarian_id AND v.tenant_id = cand.tenant_id'
        : '';
    // Kandidaten zuerst (vereinsbegrenzt, max. 10): Detail-Joins und
    // Labor-Subquery laufen nur fuer die Treffer, nicht fuer jeden
    // gescannten Fall des Vereins.
    $sql = 'SELECT cand.id, cand.case_number, cand.animal_name, cand.status, cand.intake_at,
                   s.name AS station_name, cand.phase, cand.target_type,
                   cand.assignment_membership_id,
                   p.name AS place_name,
                   COALESCE(m.offboard_label, u.display_name) AS member_name'
        . $targetOuterSelect
        . ($canFinderSearch ? ', cand.finder_name' : '') . $labSelect . '
            FROM (SELECT c.id, c.tenant_id, c.station_id, c.case_number,
                         c.animal_name, c.status, c.intake_at,
                         a.phase, a.membership_id AS assignment_membership_id,
                         a.place_id' . $targetCandSelect . ',
                         CASE WHEN c.case_number_seq = ? THEN 0
                              WHEN c.case_number = ? THEN 0
                              WHEN c.animal_name LIKE ? ESCAPE \'!\' THEN 1
                              ELSE 2 END AS search_rank'
        . $finderSelect . '
                  FROM cases c'
        . $finderJoin . '
                  LEFT JOIN case_assignments a
                    ON a.case_id = c.id AND a.tenant_id = c.tenant_id AND a.ended_at IS NULL
                  WHERE c.tenant_id = ? AND (' . implode(' OR ', $match) . ')
                    AND (' . implode(' OR ', $visibility) . ')
                  ORDER BY search_rank, c.intake_at DESC, c.id DESC LIMIT 10) cand
            JOIN stations s ON s.id = cand.station_id AND s.tenant_id = cand.tenant_id
            LEFT JOIN tenant_memberships m ON m.id = cand.assignment_membership_id AND m.tenant_id = cand.tenant_id
            LEFT JOIN users u ON u.id = m.user_id
            LEFT JOIN places p ON p.id = cand.place_id AND p.tenant_id = cand.tenant_id'
        . $targetJoins . '
            ORDER BY cand.search_rank, cand.intake_at DESC, cand.id DESC';
    $stmt = $db->prepare($sql);
    $prefixLike = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $query) . '%';
    $stmt->execute([
        ...($canLabor ? [$now] : []),
        preg_match('/^\d+$/', $query) ? (int)$query : -1, $query, $prefixLike,
        $tenantId, ...$params, ...$visibilityParams,
    ]);
    return array_map(static function (array $row) use (
        $canFinder, $canViewAll, $canAssigned, $isCarer, $membershipId, $roles
    ): array {
        $isOwnAssignment = ($row['assignment_membership_id'] ?? null) !== null
            && (int)$row['assignment_membership_id'] === $membershipId;
        $canOpenCase = $canViewAll || ($canAssigned && $isOwnAssignment);
        $canSeeFinder = $canFinder || (!hogcare_roles_include_labor($roles)
            && $isCarer && $isOwnAssignment);
        // Phase aus dem Zieltyp (#204); stationName bleibt die
        // Fallstation (Aufnahme/Fallnummer), die Zielstation steht
        // als verantwortliche Stelle daneben.
        $phase = $row['phase'] === null ? null
            : hogcare_case_assignment_target_type(
                ($row['target_type'] ?? null) === null ? null : (string)$row['target_type'],
                (string)$row['phase']);
        $responsibleName = $row['member_name'] ?? $row['veterinarian_name']
            ?? $row['assignment_station_name'] ?? null;
        $suggestion = [
            'id' => (int)$row['id'],
            'caseNumber' => (string)$row['case_number'],
            'animalName' => ($row['animal_name'] ?? null) === null ? null : (string)$row['animal_name'],
            'status' => (string)$row['status'],
            'statusLabel' => $row['status'] === 'abgeschlossen' ? 'Abgeschlossen' : 'Aktiv',
            'phase' => $phase,
            'phaseLabel' => $phase === null ? 'Nicht zugewiesen'
                : (HOGCARE_CASE_PHASES[$phase] ?? $phase),
            'stationName' => (string)$row['station_name'],
            // Platz nur fuer Faelle, deren Akte geoeffnet werden darf;
            // ueber die reine Labor-Sicht keine Platzdaten.
            'placeName' => $canOpenCase && ($row['place_name'] ?? null) !== null
                ? (string)$row['place_name'] : null,
            'responsibleName' => ($canViewAll || $canFinder
                || ($canAssigned && $isOwnAssignment))
                && $responsibleName !== null ? (string)$responsibleName : null,
            'intakeAt' => str_replace(' ', 'T', (string)$row['intake_at']),
            'labSampleId' => ($row['lab_sample_id'] ?? null) === null ? null : (int)$row['lab_sample_id'],
            // Pro Vorschlag, nicht global: Labor+Paeppler sieht per
            // Labor-Fenster auch fremde Faelle, darf deren Akte aber
            // nicht oeffnen (sonst 404 statt Laboransicht).
            'canOpenCase' => $canOpenCase,
        ];
        if ($canSeeFinder) {
            $suggestion['finderName'] = ($row['finder_name'] ?? null) === null
                ? null : (string)$row['finder_name'];
        }
        return $suggestion;
    }, $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Offene entscheidungsbeduerftige Auffaelligkeiten je Fall (#215)
 * fuer die Falllisten-Hervorhebung. Nur Zaehlung, keine Meldungs-
 * inhalte; die Sichtbarkeit der Fallliste bleibt massgeblich
 * (Paeppler nur eigene Faelle, Labor bekommt die Liste gar nicht).
 * Dokumentierte Beobachtungen zaehlen nicht. Fehlt die Tabelle
 * (alte Preview), ist die Zaehlung 0 statt eines SQL-Fehlers.
 */
function hogcare_case_open_alert_counts(PDO $db, int $tenantId, array $caseIds,
    ?int $membershipId = null, array $roles = []): array {
    if ($caseIds === []) return [];
    // Rechte-Scope wie Meldungsliste: Station/Admin alle, Paeppler
    // nur eigene Meldungen, Tierarzt/Labor keine (kein Leak).
    $staff = array_intersect($roles, ['admin','stationsleitung','stationspersonal']) !== [];
    $carer = array_intersect($roles, ['innenpaeppler','aussenpaeppler']) !== [];
    if (!$staff && !$carer) return [];
    try {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $exists = $db->query(
                "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'case_alerts'"
            )->fetchColumn();
            $cols = (int)$exists === 1
                ? array_column($db->query('PRAGMA table_info(case_alerts)')
                    ->fetchAll(PDO::FETCH_ASSOC), 'name')
                : [];
            $hasDecision = in_array('decision_requested', $cols, true);
        } else {
            $stmt = $db->prepare(
                "SELECT (SELECT COUNT(*) FROM information_schema.TABLES
                          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_alerts')
                      + (SELECT COUNT(*) FROM information_schema.COLUMNS
                          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_alerts'
                            AND COLUMN_NAME = 'decision_requested')"
            );
            $stmt->execute();
            $schema = (int)$stmt->fetchColumn();
            $exists = $schema >= 1 ? 1 : 0;
            $hasDecision = $schema === 2;
        }
    } catch (Throwable) { return []; }
    if ((int)$exists === 0) return [];
    $marks = implode(',', array_fill(0, count($caseIds), '?'));
    $needed = $hasDecision
        ? " AND (decision_requested = 1 OR category = 'verschlechterung')"
        : '';
    $needed = str_replace(['decision_requested','category'],
        ['a.decision_requested','a.category'], $needed);
    $scope = $staff ? '' : ' AND a.reporter_membership_id = ?';
    $stmt = $db->prepare(
        "SELECT a.case_id, COUNT(*) AS alert_count FROM case_alerts a
         JOIN cases c ON c.tenant_id = a.tenant_id AND c.id = a.case_id
           AND c.status = 'aktiv'
         WHERE a.tenant_id = ? AND a.case_id IN ($marks) AND a.status = 'offen'"
        . $needed . $scope . ' GROUP BY a.case_id'
    );
    $stmt->execute($staff ? [$tenantId, ...$caseIds]
        : [$tenantId, ...$caseIds, $membershipId]);
    $counts = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $counts[(int)$row['case_id']] = (int)$row['alert_count'];
    }
    return $counts;
}

/**
 * Offene faellige Gaben je Fall (#262) fuer die Paeppler-Karten:
 * nur ein Kennzeichen, keine Anordnungsinhalte. True nur, wenn
 * wie in der Fallakte eine offene Gabe aktuell faellig ist
 * (geplanter Zeitpunkt erreicht, noch nicht dokumentiert,
 * Anordnung nicht abgesetzt, im Kalenderfenster der Akte) UND
 * die Person dokumentieren darf (Station oder zugewiesene
 * Pflegeperson mit aktiver Freigabe fuer diese Zuweisung).
 * Aktive Anordnung ohne faellige Gabe oder ohne Freigabe ist
 * false, damit der Button nicht in „Keine offene Gabe ist
 * aktuell faellig“ laeuft. Fallliste ist serverseitig gescopt,
 * Labor bekommt kein Kennzeichen. Fehlt die Tabelle (alte
 * Preview), ist das Kennzeichen false statt eines Fehlers.
 */
function hogcare_case_due_medication_doses(PDO $db, int $tenantId,
    array $caseIds, array $roles = [], int $membershipId = 0,
    array $assignmentIds = []): array {
    if ($caseIds === []) return [];
    $staff = array_intersect($roles, ['admin','stationsleitung',
        'stationspersonal']) !== [];
    $carer = array_intersect($roles,
        ['innenpaeppler','aussenpaeppler']) !== [];
    if (!$staff && !$carer) return [];
    try {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $exists = $db->query(
                "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'case_medication_records'"
            )->fetchColumn();
        } else {
            $stmt = $db->prepare(
                'SELECT COUNT(*) FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = \'case_medication_records\''
            );
            $stmt->execute();
            $exists = $stmt->fetchColumn();
        }
        if ((int)$exists === 0) return [];
        $marks = implode(',', array_fill(0, count($caseIds), '?'));
        $stmt = $db->prepare(
            "SELECT case_id, id, action, order_id, target_id, payload, recorded_at
             FROM case_medication_records
             WHERE tenant_id = ? AND case_id IN ($marks)
             ORDER BY id"
        );
        $stmt->execute([$tenantId, ...$caseIds]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable) { return []; }
    $orders = []; $events = []; $grants = []; $grantInvalid = [];
    foreach ($rows as $row) {
        $caseId = (int)$row['case_id'];
        if ($row['action'] === 'order') {
            $orders[$caseId . ':' . (int)$row['id']] =
                ['caseId' => $caseId, 'stopped' => false, 'history' => [$row]];
        } elseif (($row['action'] === 'revise' || $row['action'] === 'stop')
            && $row['order_id'] !== null) {
            $key = $caseId . ':' . (int)$row['order_id'];
            if (isset($orders[$key])) {
                $orders[$key]['history'][] = $row;
                if ($row['action'] === 'stop') $orders[$key]['stopped'] = true;
            }
        } elseif ($row['action'] === 'event') {
            $data = json_decode((string)$row['payload'], true);
            $dueAt = is_array($data) && isset($data['dueAt'])
                ? strtotime((string)$data['dueAt']) : false;
            $events[(int)$row['id']] = ['caseId' => $caseId,
                'versionId' => (int)$row['target_id'],
                'dueAt' => $dueAt, 'void' => false];
        } elseif ($row['action'] === 'correct'
            && isset($events[(int)$row['target_id']])) {
            $data = json_decode((string)$row['payload'], true);
            $events[(int)$row['target_id']]['void'] =
                is_array($data) && ($data['kind'] ?? null) === 'void';
        } elseif ($row['action'] === 'grant' || $row['action'] === 'revoke') {
            $data = json_decode((string)$row['payload'], true);
            $rawPersonId = is_array($data) ? ($data['personId'] ?? null) : null;
            $personId = is_int($rawPersonId) ? $rawPersonId
                : (is_string($rawPersonId) && ctype_digit($rawPersonId)
                    ? (int)$rawPersonId : 0);
            if ($personId <= 0) {
                // Kaputte Freigabe/Widerruf: Person unbekannt, daher
                // Freigabezustand des Falls fail-closed entwerten,
                // bis ein spaeterer gueltiger Eintrag ihn neu setzt.
                $grantInvalid[$caseId] = true;
                continue;
            }
            unset($grantInvalid[$caseId]);
            $grants[$caseId . ':' . $personId] = [
                'active' => $row['action'] === 'grant',
                'assignmentId' => $row['target_id'] === null
                    ? null : (int)$row['target_id']];
        }
    }
    $documented = [];
    foreach ($events as $event) {
        if (!$event['void'] && $event['dueAt'] !== false) {
            $documented[$event['versionId']][] = $event['dueAt'];
        }
    }
    $now = time();
    // Fenster der Fallakte (MedicationSection.initialWindow):
    // Berliner Mitternacht heute minus 13 Kalendertage bis morgen.
    // Exakt dieselbe Grenze (inkl. Sommer-/Winterzeit), damit das
    // Kennzeichen keine Gabe meldet, die die Akte nicht laedt.
    $windowStart = (new DateTimeImmutable('@' . $now))
        ->setTimezone(new DateTimeZone('Europe/Berlin'))
        ->setTime(0, 0)->modify('-13 days')->getTimestamp();
    $due = [];
    foreach ($orders as $order) {
        if ($order['stopped']) continue;
        $caseId = $order['caseId'];
        if (isset($due[$caseId])) continue;
        if (!$staff) {
            if (!empty($grantInvalid[$caseId])) continue;
            $grant = $grants[$caseId . ':' . $membershipId] ?? null;
            if ($grant === null || !$grant['active']
                || $grant['assignmentId'] === null
                || $grant['assignmentId'] !== ($assignmentIds[$caseId] ?? null)) {
                continue;
            }
        }
        $history = $order['history'];
        // Kaputte spaetere Revision entwertet die ganze Anordnung
        // (fail-closed), statt die vorherige Version weiter
        // Fälligkeiten erzeugen zu lassen.
        $malformedRevision = false;
        foreach (array_slice($history, 1) as $revision) {
            if ($revision['action'] !== 'revise') continue;
            $revisionData = json_decode((string)$revision['payload'], true);
            if (!is_array($revisionData)
                || !isset($revisionData['startsAt'], $revisionData['endsAt'],
                    $revisionData['intervalMinutes'])
                || strtotime((string)$revisionData['startsAt']) === false
                || strtotime((string)$revisionData['endsAt']) === false
                || (int)$revisionData['intervalMinutes'] <= 0) {
                $malformedRevision = true;
                break;
            }
        }
        if ($malformedRevision) continue;
        foreach ($history as $i => $version) {
            if ($version['action'] === 'stop') continue;
            $data = json_decode((string)$version['payload'], true);
            if (!is_array($data)) continue;
            $start = isset($data['startsAt'])
                ? strtotime((string)$data['startsAt']) : false;
            $limit = isset($data['endsAt'])
                ? strtotime((string)$data['endsAt']) : false;
            $interval = isset($data['intervalMinutes'])
                ? (int)$data['intervalMinutes'] * 60 : 0;
            if ($start === false || $limit === false || $interval <= 0) continue;
            foreach (array_slice($history, $i + 1) as $next) {
                if ($next['action'] === 'stop') {
                    $boundary = strtotime((string)$next['recorded_at']);
                } else {
                    $nextData = json_decode((string)$next['payload'], true);
                    $boundary = is_array($nextData) && isset($nextData['startsAt'])
                        ? strtotime((string)$nextData['startsAt']) : false;
                }
                if ($boundary !== false) $limit = min($limit, $boundary);
            }
            // Geplante Zeitpunkte in [max(start, Fenster), min(limit, jetzt)].
            $from = max($start, $windowStart);
            $until = min($limit - 1, $now);
            if ($from > $until) continue;
            $first = $start + (int)ceil(($from - $start) / $interval) * $interval;
            if ($first > $until) continue;
            $slots = intdiv($until - $first, $interval) + 1;
            $done = 0;
            foreach ($documented[(int)$version['id']] ?? [] as $dueAt) {
                if ($dueAt >= $first && $dueAt <= $until
                    && ($dueAt - $start) % $interval === 0) $done++;
            }
            if ($slots > $done) { $due[$caseId] = true; break; }
        }
    }
    return $due;
}

/**
 * Gefilterte Fallliste (#23-Grundlage). Kein Finder-Join, keine
 * Finder-Felder. Paeppler sehen nur eigene aktive Zuweisungen,
 * Labor/Tierarzt ohne view_all bzw. Zuweisung bekommen 403 ohne Daten
 * (Tierarzt hat view_all und sieht die Liste ohne Finder).
 * Filter: status, stationId, assignment (mine|unassigned|assigned),
 * phase (station|innen|aussen|winterschlaf|tierarzt|unassigned,
 * Issue #161; Winterschlaf = Zweck des aktuell zugewiesenen Platzes,
 * keine eigene Zuweisungsphase), search (Fallnummer/Aufnahmegrund/
 * Person/Platz/Station/Status/
 * Phase/Abschlussart), limit/offset oder cursorIntakeAt/
 * cursorCaseId fuer stabile absteigende Keyset-Seiten. summary
 * (Bestand + aktive Platzkapazitaet) nur view_all; stations sind
 * die Filteroptionen (view_all: alle Vereinsstationen, Paeppler:
 * nur Stationen eigener aktiver Zuweisungen).
 */
function hogcare_case_list(
    PDO $db, int $tenantId, int $membershipId, array $roles, array $filters = []
): array {
    $canViewAll = hogcare_cases_roles_can($roles, 'cases.view_all');
    $isCarer = in_array('innenpaeppler', $roles, true) || in_array('aussenpaeppler', $roles, true);
    if (!$canViewAll && !$isCarer) {
        throw new HogcareCaseAssignmentException(
            'Fälle sind für Ihre Rolle nicht verfügbar.', 403, 'cases_forbidden'
        );
    }
    $where = ['c.tenant_id = ?'];
    $params = [$tenantId];
    if (!$canViewAll) {
        $where[] = 'a.membership_id = ?';
        $params[] = $membershipId;
    }
    // Phase aus dem Zieltyp (#204); ohne Zieltyp-Spalten (vor
    // Migration 041) bzw. Altbestand zaehlt die gespeicherte Phase,
    // Winterschlaf normalisiert auf Aussenpflege.
    $hasTargets = hogcare_case_assignment_has_target_columns($db);
    $phaseExpr = $hasTargets
        ? "CASE WHEN a.target_type IN ('station','innen','aussen','tierarzt')"
          . " THEN a.target_type WHEN a.phase = 'winterschlaf' THEN 'aussen'"
          . ' ELSE a.phase END'
        : "CASE WHEN a.phase = 'winterschlaf' THEN 'aussen' ELSE a.phase END";
    $status = $filters['status'] ?? null;
    if ($status !== null && $status !== '') {
        if (!in_array($status, ['aktiv', 'abgeschlossen'], true)) {
            throw new HogcareCaseAssignmentException('Ungültiger Statusfilter.', 422, 'status_invalid');
        }
        $where[] = 'c.status = ?';
        $params[] = $status;
    }
    if (!empty($filters['stationId'])) {
        // Fallstation (Aufnahme/Fallnummer); eine Stationszuweisung
        // an eine andere Station aendert sie nicht (#204).
        $where[] = 'c.station_id = ?';
        $params[] = (int)$filters['stationId'];
    }
    $assignmentFilter = $filters['assignment'] ?? null;
    if ($assignmentFilter === 'mine') {
        $where[] = 'a.membership_id = ?';
        $params[] = $membershipId;
    } elseif ($assignmentFilter === 'unassigned') {
        $where[] = 'a.id IS NULL';
    } elseif ($assignmentFilter === 'assigned') {
        $where[] = 'a.id IS NOT NULL';
    } elseif ($assignmentFilter !== null && $assignmentFilter !== '') {
        throw new HogcareCaseAssignmentException('Ungültiger Zuweisungsfilter.', 422, 'assignment_invalid');
    }
    // Ort/Phase (#161): serverseitig auf der aktiven Zuweisung, die
    // Sichtbarkeitsgrenze oben bleibt massgeblich (Paeppler nur
    // eigene Faelle, Labor 403). Winterschlaf ist kein Phasen-Snapshot,
    // sondern der Zweck des aktuell zugewiesenen Platzes; ein
    // Aussenplatz mit Winterschlaf-Zweck trifft daher beide Filter.
    $phaseFilter = $filters['phase'] ?? null;
    if ($phaseFilter === 'unassigned') {
        $where[] = 'a.id IS NULL';
    } elseif ($phaseFilter === 'winterschlaf') {
        $where[] = 'EXISTS (SELECT 1 FROM place_purposes pp'
            . ' WHERE pp.tenant_id = c.tenant_id AND pp.place_id = a.place_id'
            . " AND pp.purpose = 'winterschlaf')";
    } elseif (is_string($phaseFilter) && isset(HOGCARE_CASE_PHASES[$phaseFilter])) {
        $where[] = '(' . $phaseExpr . ') = ?';
        $params[] = $phaseFilter;
    } elseif ($phaseFilter !== null && $phaseFilter !== '') {
        throw new HogcareCaseAssignmentException('Ungültiger Ort-/Phasenfilter.', 422, 'phase_invalid');
    }
    $cursorAt = $filters['cursorIntakeAt'] ?? null;
    $cursorCaseId = $filters['cursorCaseId'] ?? null;
    if (($cursorAt === null) !== ($cursorCaseId === null)) {
        throw new HogcareCaseAssignmentException('Ungültiger Seitenzeiger.', 422, 'cursor_invalid');
    }
    if ($cursorAt !== null) {
        $cursorDate = is_string($cursorAt)
            ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $cursorAt, new DateTimeZone('UTC')) : false;
        $cursorErrors = DateTimeImmutable::getLastErrors();
        if (!$cursorDate || ($cursorErrors !== false && ($cursorErrors['warning_count'] || $cursorErrors['error_count']))
            || $cursorDate->format('Y-m-d\TH:i:s') !== $cursorAt || !is_int($cursorCaseId) || $cursorCaseId < 1) {
            throw new HogcareCaseAssignmentException('Ungültiger Seitenzeiger.', 422, 'cursor_invalid');
        }
        $cursorDatabaseTime = str_replace('T', ' ', $cursorAt);
        $where[] = '(c.intake_at < ? OR (c.intake_at = ? AND c.id < ?))';
        array_push($params, $cursorDatabaseTime, $cursorDatabaseTime, $cursorCaseId);
    }
    $search = isset($filters['search']) && is_string($filters['search'])
        ? trim($filters['search']) : '';
    if ($search !== '') {
        // '!' als Escape-Zeichen: Backslash waere in MySQL-String-
        // Literalen mehrdeutig, SQLite-Tests wuerden das nicht sehen.
        $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
        // Status/Phase/Abschlussart zusaetzlich als deutsches Label
        // durchsuchbar (CASE ist MySQL- und SQLite-kompatibel), damit
        // "abgeschlossen", "Innenpflege" oder "Auswilderung" treffen.
        // s = Fallstation; Zielstation/Tierarzt der Zuweisung sind
        // zusaetzlich durchsuchbar, ohne die Fallstation zu ersetzen.
        $targetSearch = $hasTargets
            ? " OR ast.name LIKE ? ESCAPE '!' OR ast.code LIKE ? ESCAPE '!'"
              . " OR v.name LIKE ? ESCAPE '!'"
            : '';
        $where[] = "(c.case_number LIKE ? ESCAPE '!' OR c.intake_reason LIKE ? ESCAPE '!'"
            . " OR COALESCE(m.offboard_label, u.display_name) LIKE ? ESCAPE '!' OR p.name LIKE ? ESCAPE '!'"
            . " OR s.name LIKE ? ESCAPE '!' OR s.code LIKE ? ESCAPE '!'" . $targetSearch
            . " OR c.status LIKE ? ESCAPE '!' OR c.closure_type LIKE ? ESCAPE '!'"
            . ' OR CASE (' . $phaseExpr . ") WHEN 'station' THEN 'Station'"
            . " WHEN 'innen' THEN 'Innenpflege' WHEN 'aussen' THEN 'Außenpflege'"
            . " WHEN 'tierarzt' THEN 'Tierarzt' ELSE '' END LIKE ? ESCAPE '!'"
            . " OR CASE c.closure_type WHEN 'auswilderung' THEN 'Auswilderung'"
            . " WHEN 'euthanasie' THEN 'Euthanasie'"
            . " WHEN 'rueckgabe_finder' THEN 'Rückgabe an Finder'"
            . " WHEN 'tod' THEN 'Tod' WHEN 'verlegung' THEN 'Verlegung'"
            . " WHEN 'tierarzt' THEN 'Übergabe an Tierarzt' ELSE '' END LIKE ? ESCAPE '!')";
        $params = [...$params, $like, $like, $like, $like, $like, $like,
            ...($hasTargets ? [$like, $like, $like] : []),
            $like, $like, $like, $like];
    }
    $limit = max(1, min(200, (int)($filters['limit'] ?? 100)));
    $offset = max(0, (int)($filters['offset'] ?? 0));
    $vetSelect = $hasTargets
        ? ', v.name AS veterinarian_name, ast.name AS assignment_station_name, a.target_type'
        : ', NULL AS veterinarian_name, NULL AS assignment_station_name, NULL AS target_type';
    $vetJoin = $hasTargets
        ? ' LEFT JOIN veterinarians v ON v.id = a.veterinarian_id AND v.tenant_id = c.tenant_id'
          . ' LEFT JOIN stations ast ON ast.id = a.station_id AND ast.tenant_id = c.tenant_id'
        : '';
    $sql = 'SELECT c.id, c.case_number, c.animal_name, c.status, c.closure_type, c.intake_at, c.station_id,
                   s.name AS station_name, s.code AS station_code,
                   a.id AS assignment_id, a.membership_id, a.place_id, a.phase,
                   COALESCE(m.offboard_label, u.display_name) AS member_name, p.name AS place_name,
                   p.capacity AS place_capacity, p.occupied_count AS place_occupied,
                   d.decline_reason AS decline_reason, d.ended_at AS decline_ended_at,
                   COALESCE(dm.offboard_label, du.display_name) AS decline_member_name' . $vetSelect . '
            FROM cases c
            JOIN stations s ON s.id = c.station_id AND s.tenant_id = c.tenant_id
            LEFT JOIN case_assignments a
              ON a.case_id = c.id AND a.tenant_id = c.tenant_id AND a.ended_at IS NULL
            LEFT JOIN tenant_memberships m ON m.id = a.membership_id AND m.tenant_id = c.tenant_id
            LEFT JOIN users u ON u.id = m.user_id
            LEFT JOIN places p ON p.id = a.place_id AND p.tenant_id = c.tenant_id
            LEFT JOIN case_assignments d
              ON d.end_reason = \'ablehnung\'
             AND d.id = (SELECT MAX(d2.id) FROM case_assignments d2
                         WHERE d2.tenant_id = c.tenant_id AND d2.case_id = c.id
                           AND d2.ended_at IS NOT NULL)
            LEFT JOIN tenant_memberships dm ON dm.id = d.membership_id AND dm.tenant_id = c.tenant_id
            LEFT JOIN users du ON du.id = dm.user_id' . $vetJoin . '
            WHERE ' . implode(' AND ', $where)
            // Eine Zeile mehr laden, damit nextCursor nur gesetzt wird,
            // wenn es wirklich eine weitere Seite gibt.
            . ' ORDER BY c.intake_at DESC, c.id DESC LIMIT ' . ($limit + 1) . ' OFFSET ' . $offset;
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $hasNextPage = count($rows) > $limit;
    $pageCaseIds = array_map(static fn(array $row): int => (int)$row['id'],
        array_slice($rows, 0, $limit));
    $openAlertCounts = hogcare_case_open_alert_counts($db, $tenantId,
        $pageCaseIds, $membershipId, $roles);
    $assignmentIds = [];
    foreach (array_slice($rows, 0, $limit) as $row) {
        if ($row['assignment_id'] !== null && $row['status'] === 'aktiv') {
            $assignmentIds[(int)$row['id']] = (int)$row['assignment_id'];
        }
    }
    $dueMedicationDoses = hogcare_case_due_medication_doses(
        $db, $tenantId, $pageCaseIds, $roles, $membershipId, $assignmentIds);
    $cases = [];
    foreach (array_slice($rows, 0, $limit) as $row) {
        // Phase aus dem Zieltyp (#204), station* bleibt Fallstation.
        $rowPhase = $row['phase'] === null ? null
            : hogcare_case_assignment_target_type(
                ($row['target_type'] ?? null) === null ? null : (string)$row['target_type'],
                (string)$row['phase']);
        $cases[] = [
            'id' => (int)$row['id'],
            'caseNumber' => (string)$row['case_number'],
            'animalName' => ($row['animal_name'] ?? null) === null ? null : (string)$row['animal_name'],
            'status' => (string)$row['status'],
            'closureType' => $row['closure_type'] === null ? null : (string)$row['closure_type'],
            'intakeAt' => str_replace(' ', 'T', (string)$row['intake_at']),
            'stationId' => (int)$row['station_id'],
            'stationName' => (string)$row['station_name'],
            'stationCode' => (string)$row['station_code'],
            'phase' => $rowPhase,
            'phaseLabel' => $rowPhase === null ? null
                : (HOGCARE_CASE_PHASES[$rowPhase] ?? $rowPhase),
            'assignmentId' => $row['assignment_id'] === null ? null : (int)$row['assignment_id'],
            'membershipId' => $row['membership_id'] === null ? null : (int)$row['membership_id'],
            // Station ohne Person / Tierarzt-Kontakt (#204): kein
            // Platzhalter-User, Zielname direkt anzeigen. Zielstation
            // aus der Zuweisung, nicht die Fallstation; Legacy-
            // Station ohne Zielstation faellt auf sie zurueck.
            'memberName' => $row['member_name'] !== null ? (string)$row['member_name']
                : (($row['veterinarian_name'] ?? null) !== null ? (string)$row['veterinarian_name']
                : (($row['assignment_station_name'] ?? null) !== null
                    ? (string)$row['assignment_station_name']
                : ($rowPhase === 'station' && $row['assignment_id'] !== null
                    ? (string)$row['station_name'] : null))),
            'targetType' => $rowPhase,
            'placeId' => $row['place_id'] === null ? null : (int)$row['place_id'],
            'placeName' => $row['place_name'] === null ? null : (string)$row['place_name'],
            'placeCapacity' => $row['place_capacity'] === null ? null : (int)$row['place_capacity'],
            'placeOccupied' => $row['place_occupied'] === null ? null : (int)$row['place_occupied'],
            // Hervorhebung in der Fallliste (#215): nur offene
            // entscheidungsbeduerftige Meldungen, keine Inhalte.
            'openAlertCount' => $openAlertCounts[(int)$row['id']] ?? 0,
            // Gabe-Button nur bei offener faelliger Gabe und
            // Dokumentationsrecht (#262): nur Kennzeichen, keine
            // Medikationsinhalte in der Liste.
            'hasDueMedicationDose' => $row['status'] === 'aktiv'
                && ($dueMedicationDoses[(int)$row['id']] ?? false),
            // Ablehnungs-Rueckmeldung nur fuer die Station
            // (cases.assign) und nur solange unzugeordnet.
            'lastDecline' => $row['assignment_id'] === null
                && ($row['decline_ended_at'] ?? null) !== null
                && hogcare_cases_roles_can($roles, 'cases.assign') ? [
                    'memberName' => $row['decline_member_name'] === null
                        ? null : (string)$row['decline_member_name'],
                    'reason' => $row['decline_reason'] === null
                        ? null : (string)$row['decline_reason'],
                    'endedAt' => str_replace(' ', 'T', (string)$row['decline_ended_at']),
                ] : null,
        ];
    }
    // Kennzahlen nur fuer view_all (Stationsleitung/-personal/Admin/
    // Tierarzt); Paeppler bekommen keine Bestandszahlen des Vereins.
    $summary = null;
    if ($canViewAll) {
        $sum = $db->prepare(
            'SELECT COUNT(*) AS total,
                    SUM(CASE WHEN c.status = \'aktiv\' THEN 1 ELSE 0 END) AS active,
                    SUM(CASE WHEN c.status = \'aktiv\' AND a.id IS NULL THEN 1 ELSE 0 END) AS unassigned
             FROM cases c
             LEFT JOIN case_assignments a
               ON a.case_id = c.id AND a.tenant_id = c.tenant_id AND a.ended_at IS NULL
             WHERE c.tenant_id = ?'
        );
        $sum->execute([$tenantId]);
        $row = $sum->fetch(PDO::FETCH_ASSOC) ?: [];
        // Kapazitaet nur aktive Plaetze des Vereins (Stations- und
        // eigene Plaetze), rein aggregiert ohne Personenbezug.
        $cap = $db->prepare(
            'SELECT COALESCE(SUM(capacity), 0) AS capacity,
                    COALESCE(SUM(occupied_count), 0) AS occupied
             FROM places WHERE tenant_id = ? AND is_active = 1'
        );
        $cap->execute([$tenantId]);
        $capRow = $cap->fetch(PDO::FETCH_ASSOC) ?: [];
        $placeCapacity = (int)($capRow['capacity'] ?? 0);
        $placeOccupied = (int)($capRow['occupied'] ?? 0);
        $summary = [
            'total' => (int)($row['total'] ?? 0),
            'active' => (int)($row['active'] ?? 0),
            'unassignedActive' => (int)($row['unassigned'] ?? 0),
            'placeCapacity' => $placeCapacity,
            'placeOccupied' => $placeOccupied,
            'placeFree' => max(0, $placeCapacity - $placeOccupied),
        ];
    }
    // Stationen als Filteroptionen: view_all sieht alle Stationen
    // des Vereins (auch deaktivierte, fuer historische Faelle),
    // Paeppler nur Stationen ihrer aktuell zugewiesenen Faelle.
    if ($canViewAll) {
        $stationStmt = $db->prepare(
            'SELECT id, name, code, is_active FROM stations
             WHERE tenant_id = ? ORDER BY name, id'
        );
        $stationStmt->execute([$tenantId]);
    } else {
        $stationStmt = $db->prepare(
            'SELECT DISTINCT s.id, s.name, s.code, s.is_active
             FROM stations s
             JOIN cases c ON c.station_id = s.id AND c.tenant_id = s.tenant_id
             JOIN case_assignments a ON a.case_id = c.id AND a.tenant_id = c.tenant_id
              AND a.ended_at IS NULL AND a.membership_id = ?
             WHERE s.tenant_id = ? ORDER BY s.name, s.id'
        );
        $stationStmt->execute([$membershipId, $tenantId]);
    }
    $stations = array_map(static fn(array $row): array => [
        'id' => (int)$row['id'],
        'name' => (string)$row['name'],
        'code' => (string)$row['code'],
        'isActive' => (bool)(int)$row['is_active'],
    ], $stationStmt->fetchAll(PDO::FETCH_ASSOC));
    $lastCase = $cases === [] ? null : $cases[count($cases) - 1];
    $nextCursor = $hasNextPage && $lastCase !== null ? [
        'cursorIntakeAt' => $lastCase['intakeAt'],
        'cursorCaseId' => $lastCase['id'],
    ] : null;
    return ['cases' => $cases, 'nextCursor' => $nextCursor,
        'summary' => $summary, 'canViewAll' => $canViewAll,
        'stations' => $stations];
}


function hogcare_veterinarian_dto(array $row): array {
    // Nur Auswahl-Felder: Telefon/E-Mail/Adresse stehen im Verzeichnis,
    // werden in der Zuweisung aber nicht angezeigt und daher nicht
    // an jeden Zuweisungsberechtigten ausgeliefert (Datensparsamkeit).
    return ['id' => (int)$row['id'], 'name' => (string)$row['name'],
        'contactPerson' => ($row['contact_person'] ?? null) === null ? null : (string)$row['contact_person'],
        'city' => ($row['city'] ?? null) === null ? null : (string)$row['city']];
}

/** Tierarzt-Kontakt anlegen (#204): kein User, keine Einladung/Rechte.
 *  Duplikat-Schutz wie bekannte Kontakte: gleicher Name, E-Mail
 *  oder Telefon -> 409 mit Kandidaten, Anlage nur mit Bestaetigung. */
function hogcare_veterinarian_create(
    PDO $db, int $tenantId, int $actorMembershipId, array $actorRoles, int $actorUserId, array $data
): array {
    if (!hogcare_cases_roles_can($actorRoles, 'cases.assign')) {
        throw new HogcareCaseAssignmentException('Sie dürfen keine Fälle zuweisen.', 403, 'assign_forbidden');
    }
    if (!hogcare_case_assignment_has_target_columns($db)) {
        throw new HogcareCaseAssignmentException('Tierarzt-Verzeichnis ist noch nicht verfügbar.', 409, 'veterinarians_unavailable');
    }
    $fields = ['name' => ['Name/Praxis', 190, true], 'contactPerson' => ['Ansprechperson', 190, false],
        'phone' => ['Telefon', 64, false], 'email' => ['E-Mail', 190, false],
        'street' => ['Adresse', 190, false], 'postalCode' => ['PLZ', 20, false],
        'city' => ['Ort', 120, false], 'note' => ['Notiz', 2000, false]];
    $v = [];
    foreach ($fields as $key => [$label, $max, $required]) {
        $v[$key] = hogcare_case_assignment_text($data[$key] ?? null, $max, $label, $required);
    }
    if ($v['email'] !== null && filter_var($v['email'], FILTER_VALIDATE_EMAIL) === false) {
        throw new HogcareCaseAssignmentException('Bitte eine gültige E-Mail-Adresse eintragen.', 422, 'field_invalid');
    }
    $db->beginTransaction();
    try {
        $actor = hogcare_write_actor($db, $tenantId, $actorMembershipId, $actorUserId);
        if ($actor === null || !hogcare_cases_roles_can($actor['roles'] ?? [], 'cases.assign')) {
            throw new HogcareCaseAssignmentException('Sie dürfen keine Fälle zuweisen.', 403, 'assign_forbidden');
        }
        $norm = static fn($x): string => mb_strtolower(trim((string)$x));
        $digits = static fn($x): string => (string)preg_replace('/\D+/', '', (string)$x);
        // Kandidaten ueber Name, E-Mail oder Telefon (Ziffern):
        // Vergleich in PHP, weil Telefonformate variieren. Tenant-
        // Zeile ist per hogcare_write_actor gesperrt, Pruefung und
        // Insert sind damit gegen Parallelanlagen serialisiert.
        $stmt = $db->prepare('SELECT * FROM veterinarians WHERE tenant_id = ? ORDER BY id');
        $stmt->execute([$tenantId]);
        $dups = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $sameName = $norm($row['name']) === $norm($v['name']);
            $sameEmail = $v['email'] !== null && ($row['email'] ?? null) !== null
                && $norm($row['email']) === $norm($v['email']);
            $samePhone = strlen($digits($v['phone'])) >= 6
                && $digits($row['phone']) === $digits($v['phone']);
            // Gleicher Name warnt immer (auch bei anderem Ort): Die
            // Bestaetigung bleibt moeglich, keine stille Dublette.
            if ($sameName || $sameEmail || $samePhone) {
                $dups[] = hogcare_veterinarian_dto($row);
            }
        }
        if ($dups !== [] && ($data['confirmDuplicate'] ?? false) !== true) {
            throw new HogcareCaseAssignmentException(
                'Möglicher vorhandener Tierarzt gefunden.', 409, 'veterinarian_duplicate',
                ['duplicates' => $dups]);
        }
        $db->prepare(
            'INSERT INTO veterinarians (tenant_id, name, contact_person, phone, email, street, postal_code, city, note)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$tenantId, $v['name'], $v['contactPerson'], $v['phone'], $v['email'],
            $v['street'], $v['postalCode'], $v['city'], $v['note']]);
        $id = (int)$db->lastInsertId();
        hogcare_case_assignment_audit($db, $tenantId, $actorUserId, 'veterinarian.created', $id,
            ['veterinarian_id' => $id], 'veterinarian');
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    $stmt = $db->prepare('SELECT * FROM veterinarians WHERE tenant_id = ? AND id = ?');
    $stmt->execute([$tenantId, $id]);
    return ['veterinarian' => hogcare_veterinarian_dto($stmt->fetch(PDO::FETCH_ASSOC))];
}

/** Platz-DTOs aus places-Zeilen (Art/Zweck fuer die Auswahl, #184). */
function hogcare_case_assignment_place_dtos(PDO $db, int $tenantId, array $placeRows): array {
    $purposesByPlace = hogcare_place_purposes_for($db, $tenantId,
        array_map(static fn(array $row): int => (int)$row['id'], $placeRows));
    return array_map(static function (array $row) use ($purposesByPlace): array {
        $purposes = $purposesByPlace[(int)$row['id']] ?? [];
        return [
            'id' => (int)$row['id'],
            'name' => (string)$row['name'],
            'stationId' => (int)$row['station_id'],
            'ownerMembershipId' => $row['owner_membership_id'] === null
                ? null : (int)$row['owner_membership_id'],
            'locationKind' => (string)$row['location_kind'],
            'locationLabel' => HOGCARE_PLACE_LOCATIONS[(string)$row['location_kind']]
                ?? (string)$row['location_kind'],
            'purposes' => $purposes,
            'purposeLabels' => array_map(
                static fn(string $purpose): string =>
                    HOGCARE_PLACE_PURPOSES[$purpose] ?? $purpose,
                $purposes
            ),
            'capacity' => (int)$row['capacity'],
            'occupied' => (int)$row['occupied_count'],
            'free' => max(0, (int)$row['capacity'] - (int)$row['occupied_count']),
        ];
    }, $placeRows);
}

/**
 * Nur freie besitzerlose Stationsplaetze fuer die Fallaufnahme
 * (#169): dedizierte leichte Abfrage statt der vollen Kandidaten
 * (Mitglieder/Teams/Platzsummen/Stationen/Tieraerzte), von denen
 * die Aufnahme nur die Boxen braucht. Ohne cases.assign null
 * (Endpunkt: 403 ohne Daten); keine Personen-/Finder-Daten.
 */
function hogcare_case_intake_station_places(PDO $db, int $tenantId, array $roles): ?array {
    if (!hogcare_cases_roles_can($roles, 'cases.assign')) {
        return null;
    }
    $stmt = $db->prepare(
        'SELECT p.id, p.name, p.station_id, p.owner_membership_id, p.location_kind,
                p.capacity, p.occupied_count
         FROM places p WHERE p.tenant_id = ? AND p.is_active = 1
           AND p.owner_membership_id IS NULL
           AND p.occupied_count < p.capacity ORDER BY p.name, p.id'
    );
    $stmt->execute([$tenantId]);
    return hogcare_case_assignment_place_dtos($db, $tenantId, $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Zuweisungs-Kandidaten nur fuer cases.assign: aktive Personen mit
 * zuweisbarer Rolle und aktive Plaetze (minimale Felder, keine
 * Platz-Notizen). Stationspersonal braucht fremde eigene Plaetze
 * hier, obwohl places.view_own sie sonst nicht zeigt.
 */
function hogcare_case_assignment_candidates(PDO $db, int $tenantId, array $roles): ?array {
    if (!hogcare_cases_roles_can($roles, 'cases.assign')) {
        return null;
    }
    $stmt = $db->prepare(
        'SELECT m.id, COALESCE(m.offboard_label, u.display_name) AS display_name, GROUP_CONCAT(r.role_key) AS role_keys
         FROM tenant_memberships m
         JOIN users u ON u.id = m.user_id
         JOIN membership_roles r ON r.membership_id = m.id
         WHERE m.tenant_id = ? AND m.is_active = 1 AND m.offboarded_at IS NULL AND m.offboard_label IS NULL AND u.is_active = 1
         GROUP BY m.id, m.offboard_label, u.display_name ORDER BY display_name, m.id'
    );
    $stmt->execute([$tenantId]);
    $members = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $memberRoles = array_values(array_filter(
            explode(',', (string)$row['role_keys']),
            static fn(string $r): bool => in_array($r, HOGCARE_CASE_ASSIGNABLE_ROLES, true)
        ));
        if ($memberRoles === []) {
            continue;
        }
        $members[] = [
            'membershipId' => (int)$row['id'],
            'displayName' => (string)$row['display_name'],
            'roles' => $memberRoles,
            'teams' => [],
        ];
    }
    // Teams je Person + Teamliste fuer den Filter in der kompakten
    // Personenliste (#204); nur aktive Teams des Vereins.
    $teams = [];
    $teamStmt = $db->prepare(
        'SELECT t.id, t.name, tm.membership_id FROM teams t
         LEFT JOIN team_members tm ON tm.team_id = t.id AND tm.tenant_id = t.tenant_id
         WHERE t.tenant_id = ? AND t.is_active = 1 ORDER BY t.name, t.id');
    $teamStmt->execute([$tenantId]);
    $memberIndex = [];
    foreach ($members as $index => $member) {
        $memberIndex[$member['membershipId']] = $index;
    }
    foreach ($teamStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (!isset($teams[(int)$row['id']])) {
            $teams[(int)$row['id']] = ['id' => (int)$row['id'], 'name' => (string)$row['name']];
        }
        $membershipId = $row['membership_id'] === null ? null : (int)$row['membership_id'];
        if ($membershipId !== null && isset($memberIndex[$membershipId])) {
            $members[$memberIndex[$membershipId]]['teams'][] =
                ['id' => (int)$row['id'], 'name' => (string)$row['name']];
        }
    }
    $placeStmt = $db->prepare(
        'SELECT p.id, p.name, p.station_id, p.owner_membership_id, p.location_kind,
                p.capacity, p.occupied_count
         FROM places p WHERE p.tenant_id = ? AND p.is_active = 1
           AND p.occupied_count < p.capacity ORDER BY p.name, p.id'
    );
    $placeStmt->execute([$tenantId]);
    $places = hogcare_case_assignment_place_dtos($db, $tenantId,
        $placeStmt->fetchAll(PDO::FETCH_ASSOC));
    // Platzsummen inkl. voller Plaetze (#204): frei/gesamt je Person,
    // Station und Art, damit die Zieltyp-Liste Personen ohne
    // freien passenden Platz deaktiviert zeigen kann.
    $totals = [];
    $totalStmt = $db->prepare(
        'SELECT p.owner_membership_id, p.station_id, p.location_kind,
                SUM(p.capacity) AS total, SUM(p.occupied_count) AS occupied, SUM(CASE WHEN p.capacity > p.occupied_count THEN p.capacity - p.occupied_count ELSE 0 END) AS free
         FROM places p WHERE p.tenant_id = ? AND p.is_active = 1
           AND p.owner_membership_id IS NOT NULL
         GROUP BY p.owner_membership_id, p.station_id, p.location_kind'
    );
    $totalStmt->execute([$tenantId]);
    foreach ($totalStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $totals[] = ['ownerMembershipId' => (int)$row['owner_membership_id'],
            'stationId' => (int)$row['station_id'], 'locationKind' => (string)$row['location_kind'],
            'purpose' => null, 'free' => max(0, (int)$row['free']), 'total' => (int)$row['total'],
            'occupied' => (int)$row['occupied']];
    }
    $stations = [];
    $stationStmt = $db->prepare(
        'SELECT id, name, code FROM stations WHERE tenant_id = ? AND is_active = 1 ORDER BY name, id');
    $stationStmt->execute([$tenantId]);
    foreach ($stationStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $stations[] = ['id' => (int)$row['id'], 'name' => (string)$row['name'],
            'code' => (string)($row['code'] ?? '')];
    }
    $veterinarians = [];
    if (hogcare_case_assignment_has_target_columns($db)) {
        $vetStmt = $db->prepare(
            'SELECT id, name, contact_person, city FROM veterinarians
             WHERE tenant_id = ? ORDER BY name, id LIMIT 500');
        $vetStmt->execute([$tenantId]);
        foreach ($vetStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $veterinarians[] = hogcare_veterinarian_dto($row);
        }
    }
    return ['members' => $members, 'teams' => array_values($teams),
        'places' => $places, 'placeTotals' => $totals,
        'stations' => $stations, 'veterinarians' => $veterinarians];
}

function hogcare_case_assignment_text(mixed $value, int $max, string $label, bool $required): ?string {
    if ($value === null || (is_string($value) && trim($value) === '')) {
        if ($required) {
            throw new HogcareCaseAssignmentException($label . ' ist ein Pflichtfeld.', 422, 'field_required');
        }
        return null;
    }
    if (!is_string($value) || mb_strlen(trim($value)) > $max) {
        throw new HogcareCaseAssignmentException(
            $label . ' darf höchstens ' . $max . ' Zeichen lang sein.', 422, 'field_invalid'
        );
    }
    return trim($value);
}

/** Phase aus Platz bzw. Zielrollen; mehrdeutig ohne Platz = 422. */
function hogcare_case_assignment_phase(array $targetRoles, ?array $place, mixed $requested): string {
    if ($place !== null) {
        // Tierarzt ist eine Phase ohne Platz (Issue #34): Wer nur die
        // Tierarzt-Rolle hat, darf nicht ueber einen Platz als
        // station/innen/aussen gespeichert werden. Mehrfachrollen
        // (z. B. Tierarzt+Innen) folgen weiter Platz/Rolle wie Bestand.
        $hasPlacePhaseRole = in_array('stationsleitung', $targetRoles, true)
            || in_array('stationspersonal', $targetRoles, true)
            || in_array('innenpaeppler', $targetRoles, true)
            || in_array('aussenpaeppler', $targetRoles, true);
        if (!$hasPlacePhaseRole && in_array('tierarzt', $targetRoles, true)) {
            throw new HogcareCaseAssignmentException(
                'Tierarzt ist eine Phase ohne Platz. Bitte keinen Platz auswählen.',
                422, 'phase_invalid'
            );
        }
        $derived = $place['owner_membership_id'] === null
            ? 'station' : (string)$place['location_kind'];
        // Eigene Plaetze nur mit passender Innen-/Aussen-Rolle: Eine
        // reine Innenpaepplerin darf nicht ueber einen eigenen
        // Aussenplatz in die Aussen-Phase (und umgekehrt); die
        // UI-Filterung allein ist keine Berechtigungsgrenze.
        // Stationsplaetze (ohne Owner) bleiben Phase station.
        if ($place['owner_membership_id'] !== null) {
            $placeGroups = [];
            if (in_array('innenpaeppler', $targetRoles, true)) {
                $placeGroups[] = 'innen';
            }
            if (in_array('aussenpaeppler', $targetRoles, true)) {
                $placeGroups[] = 'aussen';
            }
            if (!in_array($derived, $placeGroups, true)) {
                throw new HogcareCaseAssignmentException(
                    'Der Platz passt nicht zu den Rollen der Person (Innen-/Außenplatz).',
                    422, 'phase_invalid'
                );
            }
        }
    } else {
        $groups = [];
        if (in_array('stationsleitung', $targetRoles, true)
            || in_array('stationspersonal', $targetRoles, true)) {
            $groups[] = 'station';
        }
        if (in_array('innenpaeppler', $targetRoles, true)) {
            $groups[] = 'innen';
        }
        if (in_array('aussenpaeppler', $targetRoles, true)) {
            $groups[] = 'aussen';
        }
        if (in_array('tierarzt', $targetRoles, true)) {
            $groups[] = 'tierarzt';
        }
        if ($requested === null || $requested === '') {
            if (count($groups) !== 1) {
                throw new HogcareCaseAssignmentException(
                    'Bitte die Phase auswählen (die Person hat mehrere Rollen).', 422, 'phase_required'
                );
            }
            return $groups[0];
        }
        if (!is_string($requested) || !in_array($requested, $groups, true)) {
            throw new HogcareCaseAssignmentException(
                'Die Phase passt nicht zu den Rollen der Person.', 422, 'phase_invalid'
            );
        }
        return $requested;
    }
    if ($requested !== null && $requested !== '' && $requested !== $derived) {
        throw new HogcareCaseAssignmentException(
            'Die Phase passt nicht zum ausgewählten Platz.', 422, 'phase_invalid'
        );
    }
    return $derived;
}

function hogcare_case_assignment_end(
    PDO $db, int $tenantId, array $current, int $actorMembershipId, string $reason, ?string $declineReason = null
): void {
    $db->prepare(
        'UPDATE case_assignments
         SET ended_at = CURRENT_TIMESTAMP, ended_by_membership_id = ?,
             end_reason = ?, decline_reason = ?
         WHERE id = ? AND tenant_id = ? AND ended_at IS NULL'
    )->execute([$actorMembershipId, $reason, $declineReason, (int)$current['id'], $tenantId]);
}

/**
 * Zuweisen/Uebergeben in einer Transaktion. expectedCurrentAssignmentId
 * ist Pflicht (null = bisher unzugeordnet): Zwei parallele Zuweisungen
 * ueberschreiben sich nicht still, die zweite bekommt 409 und laedt neu.
 * Identische Wiederholung (gleiche Person/Platz/Phase) ist ein Replay
 * ohne neue Historien-Zeile. Ausnahme Uebergabe-Info: Traegt die
 * Anfrage handoverNote ausdruecklich (auch null = leeren) und passt
 * expectedCurrentAssignmentId zur aktiven Zuweisung, wird die Notiz
 * an derselben Zuweisung aktualisiert statt still verworfen; Platz-
 * belegung und Historie bleiben unveraendert. expectedHandoverNote
 * (Stand beim Laden des Formulars) schuetzt vor stillem Ueberschreiben
 * einer inzwischen geaenderten Notiz (409). Ein Netzwerk-Retry des
 * urspruenglichen Zuweisungs-Payloads (altes Expected) darf eine
 * inzwischen geaenderte Notiz nicht zuruecksetzen: Abweichung = 409,
 * identischer Payload bleibt Replay.
 */
function hogcare_case_assign_tx(
    PDO $db, int $tenantId, int $actorMembershipId, array $actorRoles, int $actorUserId, array $data
): array {
    if (!$db->inTransaction()) {
        throw new LogicException('assign_tx_requires_transaction');
    }
    if (!hogcare_cases_roles_can($actorRoles, 'cases.assign')) {
        throw new HogcareCaseAssignmentException(
            'Sie dürfen keine Fälle zuweisen.', 403, 'assign_forbidden'
        );
    }
    $caseId = $data['caseId'] ?? null;
    $targetId = $data['membershipId'] ?? null;
    $placeId = $data['placeId'] ?? null;
    // Zieltyp zuerst (#204); ohne targetType gilt der Alt-Pfad (Person).
    $targetType = $data['targetType'] ?? null;
    $stationId = $data['stationId'] ?? null;
    $veterinarianId = $data['veterinarianId'] ?? null;
    if (!is_int($caseId) || $caseId < 1
        || ($targetId !== null && (!is_int($targetId) || $targetId < 1))
        || ($targetType === null && $targetId === null)
        || ($targetType !== null && !in_array($targetType, ['station','innen','aussen','tierarzt'], true))
        || ($stationId !== null && (!is_int($stationId) || $stationId < 1))
        || ($veterinarianId !== null && (!is_int($veterinarianId) || $veterinarianId < 1))
        || ($placeId !== null && (!is_int($placeId) || $placeId < 1))
        || !array_key_exists('expectedCurrentAssignmentId', $data)
        || ($data['expectedCurrentAssignmentId'] !== null
            && !is_int($data['expectedCurrentAssignmentId']))) {
        throw new HogcareCaseAssignmentException('Ungültige Anfrage.', 422, 'assign_invalid');
    }
    // Fehlender Schluessel = Notiz nicht anfassen (Replay/Alt-Clients);
    // ausdrueckliches null/leer = Notiz leeren.
    $handoverNoteProvided = array_key_exists('handoverNote', $data);
    $handoverNote = hogcare_case_assignment_text($data['handoverNote'] ?? null, 2000, 'Übergabe-Info', false);
    $expectedHandoverNoteProvided = array_key_exists('expectedHandoverNote', $data);
    $expectedHandoverNote = hogcare_case_assignment_text(
        $data['expectedHandoverNote'] ?? null, 2000, 'Übergabe-Info', false);
        $actor = hogcare_write_actor($db, $tenantId, $actorMembershipId, $actorUserId);
        $actorRoles = $actor['roles'] ?? [];
        if ($actor === null || !hogcare_cases_roles_can($actorRoles, 'cases.assign')) {
            throw new HogcareCaseAssignmentException('Sie dürfen keine Fälle zuweisen.', 403, 'assign_forbidden');
        }
        $case = hogcare_case_find($db, $tenantId, $caseId, true);
        if ($case === null) {
            throw new HogcareCaseAssignmentException('Fall nicht gefunden.', 404, 'case_not_found');
        }
        if (($case['status'] ?? 'aktiv') !== 'aktiv') {
            throw new HogcareCaseAssignmentException(
                'Abgeschlossene Fälle können nicht zugewiesen werden.', 409, 'case_closed'
            );
        }
        $current = hogcare_case_active_assignment($db, $tenantId, $caseId, true);
        $currentId = $current === null ? null : (int)$current['id'];
        $currentPlaceId = $current === null || $current['place_id'] === null
            ? null : (int)$current['place_id'];
        // Netzwerk-Retry: identische Wiederholung traegt noch das alte
        // expectedCurrentAssignmentId (z. B. null), obwohl die Zuweisung
        // schon angelegt wurde. Nur dieser Fall darf die 409-Pruefung
        // ueberspringen; ob es wirklich ein Replay ist (gleiche Phase),
        // entscheidet sich unten nach Ziel-/Platzvalidierung.
        $expectedMismatch = $currentId !== $data['expectedCurrentAssignmentId'];
        $currentMemberId = $current === null || ($current['membership_id'] ?? null) === null
            ? null : (int)$current['membership_id'];
        $currentStationId = $current === null || ($current['station_id'] ?? null) === null
            ? null : (int)$current['station_id'];
        $currentVetId = $current === null || ($current['veterinarian_id'] ?? null) === null
            ? null : (int)$current['veterinarian_id'];
        // Legacy-Station-Zuweisung mit Person: unveraendertes
        // Speichern (gleiche Station/gleicher Platz) ist ein Replay
        // und behaelt die Person, statt sie still zu entfernen.
        $legacyStationPerson = $current !== null && $targetType === 'station'
            && $targetId === null && $currentMemberId !== null
            && (string)$current['phase'] === 'station';
        $possibleReplay = $current !== null
            && ($currentMemberId === $targetId || $legacyStationPerson)
            && ($currentPlaceId === $placeId
                || ($placeId === null && in_array($targetType, ['innen', 'aussen'], true)))
            && ($targetType !== 'station'
                || ($currentStationId ?? (int)$case['station_id']) === ($stationId ?? (int)$case['station_id']))
            && ($targetType !== 'tierarzt' || $currentVetId === $veterinarianId);
        if ($expectedMismatch && !$possibleReplay) {
            throw new HogcareCaseAssignmentException(
                'Die Zuweisung wurde inzwischen geändert. Bitte neu laden.', 409, 'assignment_changed'
            );
        }
        // Ziel je Zieltyp serverseitig pruefen (#204).
        $targetRoles = [];
        $effectiveStationId = (int)$case['station_id'];
        if ($targetType === 'station') {
            if (!hogcare_case_assignment_has_target_columns($db)) {
                throw new HogcareCaseAssignmentException(
                    'Station-Zuweisung ist noch nicht verfügbar.', 409, 'station_targets_unavailable');
            }
            if ($targetId !== null || $veterinarianId !== null) {
                throw new HogcareCaseAssignmentException('Station-Zuweisung erfolgt ohne Einzelperson.', 422, 'target_invalid');
            }
            $effectiveStationId = $stationId ?? (int)$case['station_id'];
            $stmt = $db->prepare('SELECT id FROM stations WHERE tenant_id = ? AND id = ? AND is_active = 1 LIMIT 1'
                . hogcare_case_assignment_lock($db));
            $stmt->execute([$tenantId, $effectiveStationId]);
            if (!$stmt->fetch()) {
                throw new HogcareCaseAssignmentException('Station nicht gefunden.', 404, 'station_not_found');
            }
        } elseif ($targetType === 'tierarzt' && $veterinarianId !== null) {
            if ($targetId !== null || $placeId !== null || $stationId !== null) {
                throw new HogcareCaseAssignmentException('Tierarzt ist eine Phase ohne Platz.', 422, 'target_invalid');
            }
            if (!hogcare_case_assignment_has_target_columns($db)) {
                throw new HogcareCaseAssignmentException('Tierarzt-Verzeichnis ist noch nicht verfügbar.', 409, 'veterinarians_unavailable');
            }
            $stmt = $db->prepare('SELECT id FROM veterinarians WHERE tenant_id = ? AND id = ? LIMIT 1'
                . hogcare_case_assignment_lock($db));
            $stmt->execute([$tenantId, $veterinarianId]);
            if (!$stmt->fetch()) {
                throw new HogcareCaseAssignmentException('Tierarzt nicht gefunden.', 404, 'veterinarian_not_found');
            }
        } else {
            if ($targetId === null) {
                throw new HogcareCaseAssignmentException('Bitte eine Person auswählen.', 422, 'target_invalid');
            }
            if ($veterinarianId !== null || $stationId !== null) {
                throw new HogcareCaseAssignmentException('Ungültiges Zuweisungsziel.', 422, 'target_invalid');
            }
            $stmt = $db->prepare(
                'SELECT m.id FROM tenant_memberships m JOIN users u ON u.id = m.user_id
                 WHERE m.tenant_id = ? AND m.id = ? AND m.is_active = 1 AND m.offboarded_at IS NULL AND m.offboard_label IS NULL AND u.is_active = 1 LIMIT 1'
                . hogcare_case_assignment_lock($db)
            );
            $stmt->execute([$tenantId, $targetId]);
            if (!$stmt->fetch()) {
                throw new HogcareCaseAssignmentException('Person nicht gefunden.', 404, 'member_not_found');
            }
            $targetRoles = hogcare_membership_roles($db, $targetId, true);
            if (array_intersect($targetRoles, HOGCARE_CASE_ASSIGNABLE_ROLES) === []) {
                throw new HogcareCaseAssignmentException(
                    'Diese Person kann keine Fälle übernehmen (keine passende Rolle).', 422, 'member_not_assignable'
                );
            }
            $requiredRole = ['innen' => 'innenpaeppler', 'aussen' => 'aussenpaeppler',
                'tierarzt' => 'tierarzt'][$targetType] ?? null;
            if ($requiredRole !== null && !in_array($requiredRole, $targetRoles, true)) {
                throw new HogcareCaseAssignmentException(
                    'Die Person hat nicht die zum Zieltyp passende Rolle.', 422, 'target_role_mismatch');
            }
            if (in_array($targetType, ['innen', 'aussen'], true) && $placeId === null) {
                // Welcher konkrete Platz belegt wird, ist bei der
                // Zuweisung egal (#204): nur die Anzahl zaehlt. Der
                // Server belegt einen freien eigenen Platz der Art;
                // die Person kann ihn spaeter selbst umstellen.
                // Gleiches Ziel wie bisher: Platz bleibt, kein Wechsel.
                $keepPlace = false;
                if ($currentMemberId === $targetId && $currentPlaceId !== null) {
                    $stmt = $db->prepare(
                        'SELECT 1 FROM places WHERE tenant_id = ? AND id = ?
                           AND station_id = ? AND owner_membership_id = ?
                           AND location_kind = ? AND is_active = 1 LIMIT 1');
                    $stmt->execute([$tenantId, $currentPlaceId, $effectiveStationId,
                        $targetId, $targetType]);
                    $keepPlace = $stmt->fetchColumn() !== false;
                }
                if ($keepPlace) {
                    $placeId = $currentPlaceId;
                } else {
                    $stmt = $db->prepare(
                        'SELECT id FROM places WHERE tenant_id = ? AND station_id = ?
                           AND owner_membership_id = ? AND location_kind = ?
                           AND is_active = 1 AND occupied_count < capacity
                         ORDER BY id LIMIT 1');
                    $stmt->execute([$tenantId, $effectiveStationId, $targetId, $targetType]);
                    $autoPlaceId = $stmt->fetchColumn();
                    if ($autoPlaceId === false) {
                        throw new HogcareCaseAssignmentException(
                            'Kein freier Platz bei dieser Person.', 422, 'place_unavailable');
                    }
                    $placeId = (int)$autoPlaceId;
                }
            }
            if ($targetType === 'tierarzt' && $placeId !== null) {
                throw new HogcareCaseAssignmentException('Tierarzt ist eine Phase ohne Platz.', 422, 'target_invalid');
            }
        }
        // Alle beteiligten Plaetze (alt + neu) streng in ID-Reihenfolge
        // sperren, bevor einer validiert wird: Sonst sperrt ein
        // Ringtausch zweier Faelle (Platz 1->2 und 2->1) zuerst den
        // jeweiligen Zielplatz und deadlockt in der sortierten Schleife.
        $placeIds = array_values(array_unique(array_filter(
            [$currentPlaceId, $placeId], static fn($id): bool => $id !== null
        )));
        sort($placeIds);
        $lockedPlaces = [];
        foreach ($placeIds as $id) {
            try {
                $lockedPlaces[$id] = hogcare_place_find($db, $tenantId, $id, true);
            } catch (HogcarePlaceException $e) {
                throw new HogcareCaseAssignmentException($e->getMessage(), $e->status, $e->errorCode);
            }
        }
        $place = $placeId === null ? null : $lockedPlaces[$placeId];
        if ($place !== null) {
            if ((int)$place['station_id'] !== $effectiveStationId) {
                throw new HogcareCaseAssignmentException(
                    'Der Platz gehört zu einer anderen Station.', 422, 'place_station_mismatch'
                );
            }
            if ($targetType === 'station' && $place['owner_membership_id'] !== null) {
                throw new HogcareCaseAssignmentException(
                    'Für die Station bitte einen Stationsplatz auswählen.', 422, 'place_owner_mismatch');
            }
            if ($place['owner_membership_id'] !== null
                && (int)$place['owner_membership_id'] !== $targetId) {
                throw new HogcareCaseAssignmentException(
                    'Der Platz gehört einer anderen Person.', 422, 'place_owner_mismatch'
                );
            }
            if (in_array($targetType, ['innen', 'aussen'], true)
                && $place['owner_membership_id'] === null) {
                throw new HogcareCaseAssignmentException(
                    'Bitte einen eigenen Platz der ausgewählten Person auswählen.', 422, 'place_owner_mismatch');
            }
            if ($targetType === 'innen' && (string)$place['location_kind'] !== 'innen'
                || $targetType === 'aussen' && (string)$place['location_kind'] !== 'aussen') {
                throw new HogcareCaseAssignmentException(
                    'Der Platz passt nicht zum Zieltyp (Innen-/Außenplatz).', 422, 'phase_invalid');
            }
        }
        // Phase aus dem Zieltyp (#204): Rolle und Platz sind oben
        // bereits gegen den Zieltyp geprueft, ein mitgesendetes
        // phase-Feld darf sie nicht umdeuten. Nur der Alt-Pfad
        // ohne targetType leitet die Phase aus Rolle/Platz ab.
        $phase = $targetType
            ?? hogcare_case_assignment_phase($targetRoles, $place, $data['phase'] ?? null);
        // Replay erst mit dem endgueltig aufgeloesten Platz pruefen
        // (#204): Hat die Auto-Auswahl einen anderen Platz bestimmt
        // (alter Platz deaktiviert/unpassend/fehlend), ist das kein
        // Replay - der neue Platz muss reserviert und die Zuweisung
        // aktualisiert werden.
        $replayPlaceOk = !in_array($targetType, ['innen', 'aussen'], true)
            || $placeId === $currentPlaceId;
        if ($possibleReplay && $replayPlaceOk && (string)$current['phase'] === $phase) {
            // Gleiche Zuweisung: kein neuer Historien-Eintrag, keine
            // Platz-Reserve/-Freigabe (keine Ueberbuchung moeglich).
            $currentNote = $current['handover_note'] === null
                ? null : (string)$current['handover_note'];
            if (!$handoverNoteProvided || $handoverNote === $currentNote) {
                return ['assignmentId' => $currentId, 'replayed' => true, 'noteUpdated' => false];
            }
            if ($expectedMismatch
                || ($expectedHandoverNoteProvided && $expectedHandoverNote !== $currentNote)) {
                // Veralteter Retry/Formularstand: Notiz wurde inzwischen
                // geaendert, nichts still zuruecksetzen/ueberschreiben.
                throw new HogcareCaseAssignmentException(
                    'Die Zuweisung wurde inzwischen geändert. Bitte neu laden.',
                    409, 'assignment_changed'
                );
            }
            $db->prepare(
                'UPDATE case_assignments SET handover_note = ?
                 WHERE id = ? AND tenant_id = ? AND ended_at IS NULL'
            )->execute([$handoverNote, $currentId, $tenantId]);
            hogcare_case_assignment_audit(
                $db, $tenantId, $actorUserId, 'case.handover_note_updated', $caseId,
                ['assignment_id' => $currentId]
            );
            return ['assignmentId' => $currentId, 'replayed' => false, 'noteUpdated' => true];
        }
        if ($expectedMismatch) {
            throw new HogcareCaseAssignmentException(
                'Die Zuweisung wurde inzwischen geändert. Bitte neu laden.', 409, 'assignment_changed'
            );
        }
        // Belegung fortschreiben (Plaetze sind oben bereits gesperrt).
        // Gleicher Platz bleibt belegt.
        try {
            if ($placeId !== null && $placeId !== $currentPlaceId) {
                hogcare_place_reserve($db, $tenantId, $placeId);
            }
            if ($currentPlaceId !== null && $currentPlaceId !== $placeId) {
                hogcare_place_release($db, $tenantId, $currentPlaceId);
            }
        } catch (HogcarePlaceException $e) {
            throw new HogcareCaseAssignmentException($e->getMessage(), $e->status, $e->errorCode);
        }
        if ($current !== null) {
            hogcare_case_assignment_end($db, $tenantId, $current, $actorMembershipId, 'uebergabe');
        }
        if (hogcare_case_assignment_has_target_columns($db)) {
            $db->prepare(
                'INSERT INTO case_assignments
                    (tenant_id, case_id, membership_id, place_id, phase,
                     assigned_by_membership_id, handover_note, station_id, veterinarian_id, target_type)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([$tenantId, $caseId, $targetId, $placeId, $phase, $actorMembershipId, $handoverNote,
                $targetType === 'station' ? $effectiveStationId : null,
                $targetType === 'tierarzt' ? $veterinarianId : null,
                $targetType ?? $phase]);
        } else {
            $db->prepare(
                'INSERT INTO case_assignments
                    (tenant_id, case_id, membership_id, place_id, phase,
                     assigned_by_membership_id, handover_note)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([$tenantId, $caseId, $targetId, $placeId, $phase, $actorMembershipId, $handoverNote]);
        }
        // Fallstation nicht aendern (#204): cases.station_id ist die
        // Aufnahmestation und traegt das Fallnummer-Kuerzel. Die
        // Zielstation steht nur in der Zuweisung (station_id oben).
        $assignmentId = (int)$db->lastInsertId();
        hogcare_case_assignment_audit($db, $tenantId, $actorUserId, 'case.assigned', $caseId, [
            'membership_id' => $targetId,
            'previous_membership_id' => $currentMemberId,
            'station_id' => $targetType === 'station' ? $effectiveStationId : null,
            'previous_station_id' => $currentStationId,
            'veterinarian_id' => $targetType === 'tierarzt' ? $veterinarianId : null,
            'previous_veterinarian_id' => $currentVetId,
            'place_id' => $placeId,
            'type' => $phase,
            'target_type' => $targetType ?? $phase,
            'previous_target_type' => $current === null ? null
                : hogcare_case_assignment_target_type(
                    ($current['target_type'] ?? null) === null ? null : (string)$current['target_type'],
                    (string)$current['phase']),
        ]);
        return ['assignmentId' => $assignmentId, 'replayed' => false, 'noteUpdated' => false];
}

/** Oeffentlicher Einstieg: eigene Transaktion um den Kern oben. */
function hogcare_case_assign(
    PDO $db, int $tenantId, int $actorMembershipId, array $actorRoles, int $actorUserId, array $data
): array {
    $db->beginTransaction();
    try {
        $result = hogcare_case_assign_tx($db, $tenantId, $actorMembershipId, $actorRoles, $actorUserId, $data);
        $db->commit();
        return $result;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

/** Zuweisung entziehen (Station), Fall wird unzugeordnet. */
function hogcare_case_unassign(
    PDO $db, int $tenantId, int $actorMembershipId, array $actorRoles, int $actorUserId, array $data
): array {
    if (!hogcare_cases_roles_can($actorRoles, 'cases.assign')) {
        throw new HogcareCaseAssignmentException(
            'Sie dürfen keine Zuweisungen ändern.', 403, 'assign_forbidden'
        );
    }
    $caseId = $data['caseId'] ?? null;
    if (!is_int($caseId) || $caseId < 1 || !array_key_exists('expectedCurrentAssignmentId', $data)
        || ($data['expectedCurrentAssignmentId'] !== null
            && !is_int($data['expectedCurrentAssignmentId']))) {
        throw new HogcareCaseAssignmentException('Ungültige Anfrage.', 422, 'assign_invalid');
    }
    $db->beginTransaction();
    try {
        $actor = hogcare_write_actor($db, $tenantId, $actorMembershipId, $actorUserId);
        $actorRoles = $actor['roles'] ?? [];
        if ($actor === null || !hogcare_cases_roles_can($actorRoles, 'cases.assign')) {
            throw new HogcareCaseAssignmentException('Sie dürfen keine Zuweisungen ändern.', 403, 'assign_forbidden');
        }
        $case = hogcare_case_find($db, $tenantId, $caseId, true);
        if ($case === null) {
            throw new HogcareCaseAssignmentException('Fall nicht gefunden.', 404, 'case_not_found');
        }
        $current = hogcare_case_active_assignment($db, $tenantId, $caseId, true);
        if ($current === null) {
            // Zielzustand erreicht, auch beim Netzwerk-Retry mit der
            // alten Zuweisungs-ID als expectedCurrentAssignmentId.
            $db->commit();
            return ['assignmentId' => null, 'replayed' => true];
        }
        if ((int)$current['id'] !== $data['expectedCurrentAssignmentId']) {
            throw new HogcareCaseAssignmentException(
                'Die Zuweisung wurde inzwischen geändert. Bitte neu laden.', 409, 'assignment_changed'
            );
        }
        if ($current['place_id'] !== null) {
            hogcare_place_release($db, $tenantId, (int)$current['place_id']);
        }
        hogcare_case_assignment_end($db, $tenantId, $current, $actorMembershipId, 'entzug');
        hogcare_case_assignment_audit($db, $tenantId, $actorUserId, 'case.unassigned', $caseId, [
            'previous_membership_id' => ($current['membership_id'] ?? null) === null ? null : (int)$current['membership_id'],
        ]);
        $db->commit();
        return ['assignmentId' => null, 'replayed' => false];
    } catch (HogcarePlaceException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw new HogcareCaseAssignmentException($e->getMessage(), $e->status, $e->errorCode);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

/**
 * Ablehnung durch die aktuell zugewiesene Person, Grund Pflicht.
 * Der Fall geht nicht verloren: Er wird unzugeordnet und erscheint
 * bei der Station als offen, Platz wird frei, Historie bleibt.
 * Eine Benachrichtigung gibt es noch nicht (kein Mail-/Push-Pfad);
 * die Station sieht ihn in Liste/Historie.
 */
function hogcare_case_decline(
    PDO $db, int $tenantId, int $actorMembershipId, array $actorRoles, int $actorUserId, array $data
): array {
    $caseId = $data['caseId'] ?? null;
    $expectedId = $data['expectedCurrentAssignmentId'] ?? null;
    if (!is_int($caseId) || $caseId < 1 || !is_int($expectedId) || $expectedId < 1) {
        throw new HogcareCaseAssignmentException('Ungültige Anfrage.', 422, 'decline_invalid');
    }
    $reason = hogcare_case_assignment_text($data['reason'] ?? null, 1000, 'Ablehnungsgrund', true);
    $db->beginTransaction();
    try {
        $actor = hogcare_write_actor($db, $tenantId, $actorMembershipId, $actorUserId);
        if ($actor === null || (!hogcare_cases_roles_can($actor['roles'], 'cases.view_assigned')
            && !hogcare_cases_roles_can($actor['roles'], 'cases.view_all'))) {
            throw new HogcareCaseAssignmentException('Sie dürfen keine Zuweisungen ändern.', 403, 'decline_forbidden');
        }
        $actorRoles = $actor['roles'];
        $case = hogcare_case_find($db, $tenantId, $caseId, true);
        $current = $case === null ? null
            : hogcare_case_active_assignment($db, $tenantId, $caseId, true);
        if ($case === null || $current === null
            || (int)$current['id'] !== $expectedId
            || (int)$current['membership_id'] !== $actorMembershipId) {
            // Netzwerk-Retry: Diese Zuweisung wurde von mir bereits
            // abgelehnt und es gibt keine aktive Zuweisung mehr. Ist
            // dagegen eine neuere Zuweisung aktiv, ist die alte
            // Ablehnung veraltet (409 unten), kein Replay.
            if ($case !== null && $current === null) {
                $stmt = $db->prepare(
                    'SELECT id FROM case_assignments
                     WHERE tenant_id = ? AND case_id = ? AND id = ?
                       AND membership_id = ? AND ended_at IS NOT NULL
                       AND end_reason = \'ablehnung\''
                );
                $stmt->execute([$tenantId, $caseId, $expectedId, $actorMembershipId]);
                if ($stmt->fetch() !== false) {
                    $db->commit();
                    return ['assignmentId' => null, 'replayed' => true];
                }
            }
            // Veraltete Ablehnung gegen meine neuere Zuweisung: 409,
            // statt die neue Zuweisung zu beenden.
            if ($current !== null
                && (int)$current['membership_id'] === $actorMembershipId) {
                throw new HogcareCaseAssignmentException(
                    'Die Zuweisung wurde inzwischen geändert. Bitte neu laden.',
                    409, 'assignment_changed'
                );
            }
            // Sichtbar, aber nicht meine Zuweisung: 403. Sonst 404.
            $visible = $case !== null
                && hogcare_cases_roles_can($actorRoles, 'cases.view_all');
            throw new HogcareCaseAssignmentException(
                $visible ? 'Nur die zugewiesene Person kann ablehnen.' : 'Fall nicht gefunden.',
                $visible ? 403 : 404,
                $visible ? 'decline_forbidden' : 'case_not_found'
            );
        }
        if ($current['place_id'] !== null) {
            hogcare_place_release($db, $tenantId, (int)$current['place_id']);
        }
        hogcare_case_assignment_end($db, $tenantId, $current, $actorMembershipId, 'ablehnung', $reason);
        hogcare_case_assignment_audit($db, $tenantId, $actorUserId, 'case.assignment_declined', $caseId, [
            'previous_membership_id' => $actorMembershipId,
        ]);
        $db->commit();
        return ['assignmentId' => null, 'replayed' => false];
    } catch (HogcarePlaceException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw new HogcareCaseAssignmentException($e->getMessage(), $e->status, $e->errorCode);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}


function hogcare_case_master_data_current(array $case): array {
    return [
        'animalName' => ($case['animal_name'] ?? null) === null ? null : (string)$case['animal_name'],
        'intakeReason' => $case['intake_reason'] === null ? null : (string)$case['intake_reason'],
        'weightGrams' => $case['weight_grams'] === null ? null : (int)$case['weight_grams'],
        'sex' => $case['sex'] === null ? null : (string)$case['sex'],
        'ageClass' => $case['age_class'] === null ? null : (string)$case['age_class'],
        'condition' => $case['condition_notes'] === null ? null : (string)$case['condition_notes'],
        'notes' => $case['notes'] === null ? null : (string)$case['notes'],
    ];
}

/**
 * Gemeinsamer Schreibpfad fuer Stammdaten-Aenderung und Rollback
 * (#20): Fallzeile per Optimistic Locking fortschreiben, neue
 * append-only Historienzeile mit Alt/Neu/Autor/Grund und Audit nur
 * mit Feld-Codes/IDs (keine Werte, kein Grund, keine Finder-PII).
 * Aufrufer haelt Transaktion und hat Rechte/Status/Version geprueft.
 */
function hogcare_case_master_data_write(
    PDO $db, int $tenantId, int $actorMembershipId, int $actorUserId, int $caseId,
    array $current, int $version, array $values, string $reason,
    string $kind, ?int $rolledBackChangeId
): int {
    $changed = [];
    foreach ($values as $key => $value) {
        if ($current[$key] !== $value) { $changed[] = $key; }
    }
    $stmt = $db->prepare(
        'UPDATE cases SET animal_name = ?, intake_reason = ?, weight_grams = ?, sex = ?, age_class = ?,
                condition_notes = ?, notes = ?, master_data_version = master_data_version + 1
         WHERE tenant_id = ? AND id = ? AND status = \'aktiv\' AND master_data_version = ?'
    );
    $stmt->execute([
        $values['animalName'] ?? null, $values['intakeReason'], $values['weightGrams'], $values['sex'], $values['ageClass'],
        $values['condition'], $values['notes'], $tenantId, $caseId, $version,
    ]);
    if ($stmt->rowCount() !== 1) {
        throw new HogcareCaseAssignmentException(
            'Die Stammdaten wurden inzwischen geändert. Bitte laden Sie die Fallakte neu.',
            409, 'master_data_changed'
        );
    }
    if (hogcare_case_master_data_has_snapshots($db)) {
        $db->prepare(
            'INSERT INTO case_master_data_changes
                (tenant_id, case_id, actor_membership_id, reason, changed_fields,
                 change_kind, previous_values, new_values, result_version, rolled_back_change_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $tenantId, $caseId, $actorMembershipId, $reason,
            json_encode($changed, JSON_UNESCAPED_SLASHES), $kind,
            json_encode($current, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            json_encode($values, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $version + 1, $rolledBackChangeId,
        ]);
    } else {
        $db->prepare(
            'INSERT INTO case_master_data_changes
                (tenant_id, case_id, actor_membership_id, reason, changed_fields)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([
            $tenantId, $caseId, $actorMembershipId, $reason,
            json_encode($changed, JSON_UNESCAPED_SLASHES),
        ]);
    }
    $changeId = (int)$db->lastInsertId();
    $auditFields = array_map(static fn(string $field): string => match ($field) {
        'animalName' => 'animal_name', 'intakeReason' => 'intake_reason', 'weightGrams' => 'weight_grams',
        'ageClass' => 'age_class', default => $field,
    }, $changed);
    $metadata = ['changed_fields' => $auditFields, 'changed_count' => count($changed),
        'change_id' => $changeId];
    if ($rolledBackChangeId !== null) {
        $metadata['rolled_back_change_id'] = $rolledBackChangeId;
    }
    hogcare_audit_log($db, $tenantId, $actorUserId,
        $kind === 'rollback' ? 'case.master_data_rolled_back' : 'case.master_data_updated',
        'case', $caseId, $metadata);
    return $version + 1;
}

/**
 * Stammdaten bearbeiten (#24/#261): nur Station/Admin (cases.edit_master_data),
 * nur aktive Faelle, Fallnummer/Station/Aufnahmezeit/Finder bleiben
 * unveraenderlich. Optimistic Locking ueber master_data_version
 * (Migration 028); identischer Retry nach verlorener Antwort ist
 * Replay statt 409. Grund + geaenderte Feldnamen stehen append-only
 * in case_master_data_changes, Audit nur Feld-Codes/Anzahl.
 */
function hogcare_case_update_master_data(
    PDO $db, int $tenantId, int $actorMembershipId, array $actorRoles, int $actorUserId, array $data
): array {
    if (!hogcare_cases_roles_can($actorRoles, 'cases.edit_master_data')) {
        throw new HogcareCaseAssignmentException(
            'Sie dürfen keine Stammdaten bearbeiten.', 403, 'master_data_forbidden'
        );
    }
    $caseId = $data['caseId'] ?? null;
    $expectedVersion = $data['expectedVersion'] ?? null;
    $fields = $data['fields'] ?? null;
    $reason = hogcare_case_assignment_text($data['reason'] ?? null, 1000, 'Änderungsgrund', true);
    if (!is_int($caseId) || $caseId < 1 || !is_int($expectedVersion) || $expectedVersion < 1
        || !is_array($fields)) {
        throw new HogcareCaseAssignmentException('Ungültige Anfrage.', 422, 'master_data_invalid');
    }
    $limits = [
        'animalName' => 190, 'intakeReason' => 255, 'sex' => 64, 'ageClass' => 64,
        'condition' => 2000, 'notes' => 2000,
    ];
    $animalNameProvided = array_key_exists('animalName', $fields);
    $values = [];
    foreach ($limits as $key => $max) {
        if ($key === 'animalName' && !$animalNameProvided) {
            $values[$key] = null; continue;
        }
        if (!array_key_exists($key, $fields)) {
            throw new HogcareCaseAssignmentException('Ungültige Anfrage.', 422, 'master_data_invalid');
        }
        $values[$key] = hogcare_case_assignment_text($fields[$key], $max, 'Stammdaten', false);
    }
    if (!array_key_exists('weightGrams', $fields)
        || ($fields['weightGrams'] !== null
            && (!is_int($fields['weightGrams']) || $fields['weightGrams'] < 1
                || $fields['weightGrams'] > 100000))) {
        throw new HogcareCaseAssignmentException(
            'Gewicht muss eine ganze Zahl in Gramm sein.', 422, 'master_data_invalid'
        );
    }
    // Gleiche Schluesselreihenfolge wie $current unten, damit der
    // identische Retry per === als Replay erkannt wird.
    $values = [
        'animalName' => $values['animalName'],
        'intakeReason' => $values['intakeReason'],
        'weightGrams' => $fields['weightGrams'],
        'sex' => $values['sex'], 'ageClass' => $values['ageClass'],
        'condition' => $values['condition'], 'notes' => $values['notes'],
    ];
    foreach (array_keys($fields) as $key) {
        if (!array_key_exists($key, $values)) {
            throw new HogcareCaseAssignmentException('Ungültige Anfrage.', 422, 'master_data_invalid');
        }
    }
    $db->beginTransaction();
    try {
        $actor = hogcare_write_actor($db, $tenantId, $actorMembershipId, $actorUserId);
        if ($actor === null || !hogcare_cases_roles_can($actor['roles'], 'cases.edit_master_data')) {
            throw new HogcareCaseAssignmentException(
                'Sie dürfen keine Stammdaten bearbeiten.', 403, 'master_data_forbidden'
            );
        }
        $case = hogcare_case_find($db, $tenantId, $caseId, true);
        if ($case === null) {
            throw new HogcareCaseAssignmentException('Fall nicht gefunden.', 404, 'case_not_found');
        }
        $current = hogcare_case_master_data_current($case);
        // Alte Clients ohne Tiername-Feld loeschen ihn nicht still.
        if (!$animalNameProvided) { $values['animalName'] = $current['animalName']; }
        $version = max(1, (int)($case['master_data_version'] ?? 1));
        if (($case['status'] ?? 'aktiv') !== 'aktiv') {
            throw new HogcareCaseAssignmentException(
                'Abgeschlossene Fälle können nicht mehr bearbeitet werden.', 409, 'case_closed'
            );
        }
        if ($current === $values) {
            $db->commit();
            return ['caseId' => $caseId, 'masterDataVersion' => $version, 'replayed' => true];
        }
        if ($version !== $expectedVersion) {
            throw new HogcareCaseAssignmentException(
                'Die Stammdaten wurden inzwischen geändert. Bitte laden Sie die Fallakte neu.',
                409, 'master_data_changed'
            );
        }
        $newVersion = hogcare_case_master_data_write(
            $db, $tenantId, $actorMembershipId, $actorUserId, $caseId,
            $current, $version, $values, $reason, 'update', null
        );
        $db->commit();
        return ['caseId' => $caseId, 'masterDataVersion' => $newVersion, 'replayed' => false];
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}

/**
 * Rollback Fall-Stammdaten (#20): frueheren Stand (previous_values
 * einer Historienzeile) als NEUE Aktion mit Pflichtgrund
 * wiederherstellen. Historie bleibt append-only, nichts wird
 * geloescht oder umgeschrieben. Nur Station/Admin (cases.edit_master_data)
 * wie Bearbeiten, nur aktive Faelle (abgeschlossen 409),
 * Optimistic Locking ueber expectedVersion (veraltet 409),
 * fremder Fall/fremde Historienzeile 404. Zeilen vor Migration
 * 032 ohne Werte-Snapshot oder mit fachlich ungueltigem Snapshot:
 * 409 statt erfundener Werte. Snapshots vor Migration 038 ohne
 * Tiername (#179) lassen den aktuellen Tiernamen unveraendert.
 * Replay nur bei nachweisbar bereits
 * ausgefuehrtem identischem Rollback (Historienzeile mit
 * rolled_back_change_id, Ergebnisversion = aktuelle Version =
 * expectedVersion + 1, Zielwerten = aktuellem Stand und
 * identischem Pflichtgrund); steht der Zielstand nur zufaellig
 * schon im Fall oder weicht der Grund ab, ist eine abweichende
 * expectedVersion ein 409 statt eines falschen Replays.
 */
function hogcare_case_rollback_master_data(
    PDO $db, int $tenantId, int $actorMembershipId, array $actorRoles, int $actorUserId, array $data
): array {
    if (!hogcare_cases_roles_can($actorRoles, 'cases.edit_master_data')) {
        throw new HogcareCaseAssignmentException(
            'Sie dürfen keine Stammdaten wiederherstellen.', 403, 'master_data_forbidden'
        );
    }
    $caseId = $data['caseId'] ?? null;
    $changeId = $data['changeId'] ?? null;
    $expectedVersion = $data['expectedVersion'] ?? null;
    $reason = hogcare_case_assignment_text($data['reason'] ?? null, 1000, 'Wiederherstellungsgrund', true);
    if (!is_int($caseId) || $caseId < 1 || !is_int($changeId) || $changeId < 1
        || !is_int($expectedVersion) || $expectedVersion < 1) {
        throw new HogcareCaseAssignmentException('Ungültige Anfrage.', 422, 'master_data_invalid');
    }
    $db->beginTransaction();
    try {
        $actor = hogcare_write_actor($db, $tenantId, $actorMembershipId, $actorUserId);
        if ($actor === null || !hogcare_cases_roles_can($actor['roles'], 'cases.edit_master_data')) {
            throw new HogcareCaseAssignmentException(
                'Sie dürfen keine Stammdaten wiederherstellen.', 403, 'master_data_forbidden'
            );
        }
        $case = hogcare_case_find($db, $tenantId, $caseId, true);
        if ($case === null) {
            throw new HogcareCaseAssignmentException('Fall nicht gefunden.', 404, 'case_not_found');
        }
        if (($case['status'] ?? 'aktiv') !== 'aktiv') {
            throw new HogcareCaseAssignmentException(
                'Abgeschlossene Fälle können nicht mehr bearbeitet werden.', 409, 'case_closed'
            );
        }
        if (!hogcare_case_master_data_has_snapshots($db)) {
            throw new HogcareCaseAssignmentException(
                'Für diese Änderung liegt kein wiederherstellbarer Stand vor.',
                409, 'master_data_rollback_unavailable'
            );
        }
        $stmt = $db->prepare(
            'SELECT previous_values FROM case_master_data_changes
             WHERE tenant_id = ? AND case_id = ? AND id = ? LIMIT 1'
        );
        $stmt->execute([$tenantId, $caseId, $changeId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new HogcareCaseAssignmentException(
                'Änderung nicht gefunden.', 404, 'master_data_change_not_found'
            );
        }
        $target = hogcare_case_master_data_snapshot($row['previous_values'] ?? null);
        if ($target === null) {
            throw new HogcareCaseAssignmentException(
                'Für diese Änderung liegt kein wiederherstellbarer Stand vor.',
                409, 'master_data_rollback_unavailable'
            );
        }
        $current = hogcare_case_master_data_current($case);
        if (!array_key_exists('animalName', $target)) {
            // Alt-Snapshot vor Migration 038 (#179): Tiername war
            // nicht aufgezeichnet, der aktuelle Name bleibt stehen
            // statt still auf null zurueckgesetzt zu werden.
            $target = ['animalName' => $current['animalName']] + $target;
        }
        $version = max(1, (int)($case['master_data_version'] ?? 1));
        if ($version !== $expectedVersion) {
            // Replay nur, wenn genau dieser Rollback nachweisbar
            // schon lief: eigene Historienzeile auf diese Aenderung,
            // ihre Ergebnisversion ist die aktuelle Fallversion
            // (also expectedVersion + 1), ihre Zielwerte sind der
            // aktuelle Stand und ihr Pflichtgrund ist identisch
            // (beide Seiten getrimmt gespeichert bzw. geprueft).
            // Gleicher Stand allein beweist nichts (kann von einer
            // anderen Aenderung stammen), abweichender Grund ist
            // ein Konflikt statt Replay.
            if ($current === $target && $version === $expectedVersion + 1) {
                $stmt = $db->prepare(
                    "SELECT reason, new_values FROM case_master_data_changes
                     WHERE tenant_id = ? AND case_id = ? AND change_kind = 'rollback'
                       AND rolled_back_change_id = ? AND result_version = ?"
                );
                $stmt->execute([$tenantId, $caseId, $changeId, $version]);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $done) {
                    if ((string)($done['reason'] ?? '') === $reason
                        && hogcare_case_master_data_snapshot($done['new_values'] ?? null) === $target) {
                        $db->commit();
                        return ['caseId' => $caseId, 'masterDataVersion' => $version,
                            'replayed' => true];
                    }
                }
            }
            throw new HogcareCaseAssignmentException(
                'Die Stammdaten wurden inzwischen geändert. Bitte laden Sie die Fallakte neu.',
                409, 'master_data_changed'
            );
        }
        $newVersion = hogcare_case_master_data_write(
            $db, $tenantId, $actorMembershipId, $actorUserId, $caseId,
            $current, $version, $target, $reason, 'rollback', $changeId
        );
        $db->commit();
        return ['caseId' => $caseId, 'masterDataVersion' => $newVersion, 'replayed' => false];
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}

/**
 * Offene Auffaelligkeitsmeldungen (#34) beim Fallabschluss in
 * derselben Transaktion zurueckziehen, damit keine unbearbeitbare
 * Meldung in der Stations-Uebersicht haengen bleibt. Audit je
 * Meldung ohne Freitext, Akteur ist die abschliessende Person.
 * Vor Migration 026 gibt es die Tabelle noch nicht (Bestandstests,
 * alter Code-Stand auf gemeinsamer Test-DB): dann nichts zu tun.
 */
function hogcare_case_close_withdraw_open_alerts(
    PDO $db, int $tenantId, int $actorUserId, int $caseId
): void {
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $exists = $db->query(
            "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'case_alerts'"
        )->fetchColumn();
    } else {
        $stmt = $db->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
        );
        $stmt->execute(['case_alerts']);
        $exists = $stmt->fetchColumn();
    }
    if ((int)$exists === 0) {
        return;
    }
    $stmt = $db->prepare(
        "SELECT id, category, version FROM case_alerts
         WHERE tenant_id = ? AND case_id = ? AND status = 'offen'
         ORDER BY id" . hogcare_case_assignment_lock($db)
    );
    $stmt->execute([$tenantId, $caseId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $alert) {
        $db->prepare(
            "UPDATE case_alerts SET status = 'zurueckgezogen', version = version + 1
             WHERE tenant_id = ? AND id = ? AND status = 'offen' AND version = ?"
        )->execute([$tenantId, (int)$alert['id'], (int)$alert['version']]);
        hogcare_case_assignment_audit(
            $db, $tenantId, $actorUserId, 'case.alert_withdrawn', $caseId,
            ['alert_id' => (int)$alert['id'], 'category' => (string)$alert['category']]
        );
    }
}

/** Abschluss durch die Station (#24), beendet Zuweisung und Platz. */
function hogcare_case_close(
    PDO $db, int $tenantId, int $actorMembershipId, array $actorRoles, int $actorUserId, array $data
): array {
    if (!hogcare_cases_roles_can($actorRoles, 'cases.close')) {
        throw new HogcareCaseAssignmentException(
            'Sie dürfen keine Fälle abschließen.', 403, 'close_forbidden'
        );
    }
    $caseId = $data['caseId'] ?? null;
    $closureType = $data['closureType'] ?? null;
    if (!is_int($caseId) || $caseId < 1 || !is_string($closureType)
        || !isset(HOGCARE_CASE_CLOSURE_TYPES[$closureType])) {
        throw new HogcareCaseAssignmentException(
            'Bitte eine Abschlussart auswählen.', 422, 'closure_invalid'
        );
    }
    $note = hogcare_case_assignment_text($data['note'] ?? null, 2000, 'Abschlussnotiz', false);
    $db->beginTransaction();
    try {
        $actor = hogcare_write_actor($db, $tenantId, $actorMembershipId, $actorUserId);
        $actorRoles = $actor['roles'] ?? [];
        if ($actor === null || !hogcare_cases_roles_can($actorRoles, 'cases.close')) {
            throw new HogcareCaseAssignmentException('Sie dürfen keine Fälle abschließen.', 403, 'close_forbidden');
        }
        $case = hogcare_case_find($db, $tenantId, $caseId, true);
        if ($case === null) {
            throw new HogcareCaseAssignmentException('Fall nicht gefunden.', 404, 'case_not_found');
        }
        if (($case['status'] ?? 'aktiv') !== 'aktiv') {
            throw new HogcareCaseAssignmentException(
                'Der Fall ist bereits abgeschlossen.', 409, 'case_closed'
            );
        }
        $current = hogcare_case_active_assignment($db, $tenantId, $caseId, true);
        if ($current !== null) {
            if ($current['place_id'] !== null) {
                hogcare_place_release($db, $tenantId, (int)$current['place_id']);
            }
            hogcare_case_assignment_end($db, $tenantId, $current, $actorMembershipId, 'abschluss');
        }
        // closed_at ist Europe/Berlin-Wandzeit wie intake_at (Statistik
        // und Anzeige lesen sie so); CURRENT_TIMESTAMP hinge dagegen an
        // der nicht gesetzten DB-Session-Zeitzone.
        $closedAt = (new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin')))
            ->format('Y-m-d H:i:s');
        $db->prepare(
            'UPDATE cases SET status = \'abgeschlossen\', closure_type = ?,
                    closed_at = ?, closed_by_membership_id = ?,
                    closure_note = ?
             WHERE tenant_id = ? AND id = ? AND status = \'aktiv\''
        )->execute([$closureType, $closedAt, $actorMembershipId, $note, $tenantId, $caseId]);
        hogcare_case_close_withdraw_open_alerts($db, $tenantId, $actorUserId, $caseId);
        hogcare_case_assignment_audit($db, $tenantId, $actorUserId, 'case.closed', $caseId, [
            'type' => $closureType,
            'previous_membership_id' => $current === null || ($current['membership_id'] ?? null) === null ? null : (int)$current['membership_id'],
        ]);
        $db->commit();
        return ['caseId' => $caseId, 'status' => 'abgeschlossen'];
    } catch (HogcarePlaceException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw new HogcareCaseAssignmentException($e->getMessage(), $e->status, $e->errorCode);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

/** Abgeschlossenen Fall wieder oeffnen (nur cases.reopen, also
 * Admin/Stationsleitung; cases.close des Stationspersonals reicht
 * nicht): Zuweisung, Platz und zurueckgezogene Meldungen werden
 * nicht wiederhergestellt. */
function hogcare_case_reopen(
    PDO $db, int $tenantId, int $actorMembershipId, array $actorRoles, int $actorUserId, array $data
): array {
    if (!hogcare_cases_roles_can($actorRoles, 'cases.reopen')) {
        throw new HogcareCaseAssignmentException(
            'Sie dürfen keine Fälle wieder öffnen.', 403, 'reopen_forbidden'
        );
    }
    $caseId = $data['caseId'] ?? null;
    if (!is_int($caseId) || $caseId < 1) {
        throw new HogcareCaseAssignmentException(
            'Ungültige Anfrage.', 422, 'reopen_invalid'
        );
    }
    $db->beginTransaction();
    try {
        $actor = hogcare_write_actor($db, $tenantId, $actorMembershipId, $actorUserId);
        $actorRoles = $actor['roles'] ?? [];
        if ($actor === null || !hogcare_cases_roles_can($actorRoles, 'cases.reopen')) {
            throw new HogcareCaseAssignmentException(
                'Sie dürfen keine Fälle wieder öffnen.', 403, 'reopen_forbidden');
        }
        $case = hogcare_case_find($db, $tenantId, $caseId, true);
        if ($case === null) {
            throw new HogcareCaseAssignmentException('Fall nicht gefunden.', 404, 'case_not_found');
        }
        if (($case['status'] ?? 'aktiv') !== 'abgeschlossen') {
            throw new HogcareCaseAssignmentException(
                'Der Fall ist bereits aktiv.', 409, 'case_active'
            );
        }
        $db->prepare(
            'UPDATE cases SET status = \'aktiv\', closure_type = NULL,
                    closed_at = NULL, closed_by_membership_id = NULL,
                    closure_note = NULL, release_requested_at = NULL,
                    release_requested_by_membership_id = NULL
             WHERE tenant_id = ? AND id = ? AND status = \'abgeschlossen\''
        )->execute([$tenantId, $caseId]);
        hogcare_case_assignment_audit($db, $tenantId, $actorUserId, 'case.reopened', $caseId, [
            'previous_type' => ($case['closure_type'] ?? null) === null
                ? null : (string)$case['closure_type'],
            'previous_closed_at' => ($case['closed_at'] ?? null) === null
                ? null : (string)$case['closed_at'],
        ]);
        $db->commit();
        return ['caseId' => $caseId, 'status' => 'aktiv'];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

/** Auswilderung markieren: nur aktuell zugewiesene Aussenpaeppler. */
function hogcare_case_mark_release(
    PDO $db, int $tenantId, int $actorMembershipId, array $actorRoles, int $actorUserId, array $data
): array {
    $caseId = $data['caseId'] ?? null;
    if (!is_int($caseId) || $caseId < 1) {
        throw new HogcareCaseAssignmentException('Ungültige Anfrage.', 422, 'release_invalid');
    }
    $db->beginTransaction();
    try {
        $actor = hogcare_write_actor($db, $tenantId, $actorMembershipId, $actorUserId);
        if ($actor === null) {
            throw new HogcareCaseAssignmentException('Sie dürfen keine Fälle ändern.', 403, 'release_forbidden');
        }
        $actorRoles = $actor['roles'];
        $case = hogcare_case_find($db, $tenantId, $caseId, true);
        $current = $case === null ? null
            : hogcare_case_active_assignment($db, $tenantId, $caseId, true);
        $allowed = $case !== null && $current !== null
            && (int)$current['membership_id'] === $actorMembershipId
            && in_array('aussenpaeppler', $actorRoles, true)
            && ($case['status'] ?? 'aktiv') === 'aktiv';
        if (!$allowed) {
            $visible = $case !== null
                && (hogcare_cases_roles_can($actorRoles, 'cases.view_all')
                    || ($current !== null && (int)$current['membership_id'] === $actorMembershipId));
            throw new HogcareCaseAssignmentException(
                $visible
                    ? 'Nur die zugewiesene Außenpäppler-Person kann die Auswilderung markieren.'
                    : 'Fall nicht gefunden.',
                $visible ? 403 : 404,
                $visible ? 'release_forbidden' : 'case_not_found'
            );
        }
        if (($case['release_requested_at'] ?? null) === null) {
            // release_requested_at ist DATETIME = Europe/Berlin-Wandzeit
            // wie closed_at/intake_at; CURRENT_TIMESTAMP waere in der
            // UTC-MySQL-Session UTC-Text und um 1-2h verschoben.
            $releaseRequestedAt = (new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin')))
                ->format('Y-m-d H:i:s');
            $db->prepare(
                'UPDATE cases SET release_requested_at = ?,
                        release_requested_by_membership_id = ?
                 WHERE tenant_id = ? AND id = ?'
            )->execute([$releaseRequestedAt, $actorMembershipId, $tenantId, $caseId]);
            hogcare_case_assignment_audit(
                $db, $tenantId, $actorUserId, 'case.release_requested', $caseId,
                ['membership_id' => $actorMembershipId]
            );
        }
        $db->commit();
        return ['caseId' => $caseId, 'releaseRequested' => true];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}
