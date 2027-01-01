<?php
declare(strict_types=1);
require_once __DIR__ . '/case-assignments-lib.php';

/**
 * Auffaelligkeitsmeldungen (Issue #34): eigener Vorgang
 * (offen/dokumentiert/entschieden/zurueckgezogen), kein Fallstatus.
 * Entscheidung nur auf ausdrueckliche Anfrage oder bei
 * Verschlechterung (#215); normale Beobachtungen sind
 * 'dokumentiert' (kein offener Vorgang, kein Alarm in der
 * Fallliste). Altbestand/alter Code ohne decision_requested
 * bleibt entscheidungsbeduerftig (Spalten-Default 1). Fallstatus
 * bleibt aktiv/abgeschlossen + Abschlussart; Tierarzt ist eine Phase
 * der Zuweisung, die Ueberweisung schliesst den Fall nicht ab.
 *
 * Melden: aktuell zugewiesene Innen-/Aussenpaeppler sowie
 * Stationspersonal/-leitung/Admin. Entscheiden (Rueckkehr auf
 * Station, Tierarzt-Phase, Weiterleitung, keine Aenderung) nur
 * Stationspersonal/-leitung/Admin, atomar mit dem Zuweisungswechsel
 * ueber hogcare_case_assign_tx() in derselben Transaktion; Platz
 * voll/deaktiviert = 409, Meldung bleibt offen, kein Teilzustand.
 * Genau eine verantwortliche Person + optional ein Platz, keine
 * Ueberbuchung auch nicht im Notfall (Platz-Primitive wie Bestand).
 *
 * Bearbeiten darf der Melder die eigene offene/dokumentierte
 * Meldung bei aktivem Fall, ein Admin auch fremde
 * (Kategorie/Notiz/Entscheidungsanfrage);
 * sie wird als „Bearbeitet“ gekennzeichnet (edited_by/edited_at,
 * Migration 045), Audit traegt alte/neue Codes, nie Freitext.
 * Entschiedene/zurueckgezogene Meldungen sind nicht aenderbar.
 *
 * Gelesen-Stand (#255): Meldungen ohne Entscheidungsbedarf kann
 * jede Person, die sie sehen darf, fuer sich als gelesen
 * markieren (case_alert_reads, Migration 054); die Uebersicht
 * blendet sie dann aus, der Filter „Gelesene anzeigen“ zeigt sie
 * wieder. Gespeichert wird die gelesene Version: Bearbeiten
 * erhoeht die Version und macht die Meldung damit automatisch
 * wieder ungelesen. Persoenlicher Ansichtsstand, kein Audit.
 * Zusaetzlich kann die Stationsleitung (oder Admin) eine solche
 * Meldung fuer alle als gelesen markieren (read_all_*, Migration
 * 055); Entscheidungs-Hinweise bleiben sichtbar, weil offene
 * Entscheidungen nicht markierbar sind.
 *
 * Rechte serverseitig: nicht sichtbar/Cross-Tenant = 404 ohne Leak,
 * sichtbarer Fall ohne Entscheidungsrecht = 403. Labor allein hat
 * nie Zugriff auf Meldungen/Zuweisung/Finder-PII (offene Proben
 * laufen ueber den Labor-Pfad weiter); Zusatzrollen wirken ueber
 * die Rollen-Union. Diese Datei liest case_finder_details nie.
 * Audit nur IDs/Codes/Kategorie, keine Notiz-Freitexte.
 */

const HOGCARE_CASE_ALERT_CATEGORIES = [
    'verschlechterung' => 'Verschlechterung',
    'futterverweigerung' => 'Futterverweigerung',
    'verletzt' => 'Verletzt',
    'rueckkehrbedarf' => 'Rückkehrbedarf',
    'sonstige' => 'Sonstige Auffälligkeit',
];
const HOGCARE_CASE_ALERT_DECISIONS = [
    'rueckkehr' => 'Rückkehr auf Station',
    'tierarzt' => 'Tierarzt',
    'weiterleitung' => 'Weiterleitung',
    'keine_aenderung' => 'Keine Änderung',
];
const HOGCARE_CASE_ALERT_STAFF_ROLES = ['admin', 'stationsleitung', 'stationspersonal'];
const HOGCARE_CASE_ALERT_CARER_ROLES = ['innenpaeppler', 'aussenpaeppler'];

final class HogcareCaseAlertException extends RuntimeException {
    public function __construct(
        string $message,
        public readonly int $status,
        public readonly string $errorCode = '',
    ) {
        parent::__construct($message);
    }
}

function hogcare_case_alert_is_staff(array $roles): bool {
    return array_intersect($roles, HOGCARE_CASE_ALERT_STAFF_ROLES) !== [];
}

/** Bearbeiten/Zurueckziehen: Melder oder Admin (Christians
 * Vorgabe 01.01.2027, Buttons fehlten dem Admin bei fremden
 * Meldungen). Andere Station-Rollen entscheiden nur. */
function hogcare_case_alert_can_manage(array $membership, array $alert): bool {
    return (int)$alert['reporter_membership_id'] === (int)$membership['id']
        || in_array('admin', $membership['roles'] ?? [], true);
}

function hogcare_case_alert_audit(
    PDO $db, int $tenantId, int $actorUserId, string $action, int $caseId, array $metadata
): void {
    // Nur IDs und Codes/Kategorie, nie Notiz- oder Begruendungs-Freitext.
    $db->prepare(
        'INSERT INTO audit_events (tenant_id, actor_user_id, action, event_type, entity_type, entity_id, metadata)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $tenantId, $actorUserId, $action, $action, 'case', (string)$caseId,
        json_encode($metadata, JSON_UNESCAPED_SLASHES),
    ]);
}

function hogcare_case_alert_has_edited_columns(PDO $db): bool {
    // Vor Migration 045 (alte Preview auf gemeinsamer Test-DB) gibt
    // es die Bearbeitet-Spalten noch nicht; dann ist keine Meldung
    // als bearbeitet gekennzeichnet. WeakMap pro Verbindung.
    static $cache = null;
    $cache ??= new WeakMap();
    if (isset($cache[$db])) return $cache[$db];
    try {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $cols = $db->query('PRAGMA table_info(case_alerts)')->fetchAll(PDO::FETCH_ASSOC);
            $names = array_column($cols, 'name');
            $result = in_array('edited_at', $names, true)
                && in_array('edited_by_membership_id', $names, true);
        } else {
            $stmt = $db->prepare(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_alerts'
                   AND COLUMN_NAME IN ('edited_at', 'edited_by_membership_id')"
            );
            $stmt->execute();
            $result = (int)$stmt->fetchColumn() === 2;
        }
    } catch (Throwable) { $result = false; }
    return $cache[$db] = $result;
}

function hogcare_case_alert_has_reads_table(PDO $db): bool {
    // Vor Migration 054 (alte Preview auf gemeinsamer Test-DB)
    // gibt es die Gelesen-Tabelle noch nicht; dann ist nichts
    // gelesen. WeakMap pro Verbindung wie oben.
    static $cache = null;
    $cache ??= new WeakMap();
    if (isset($cache[$db])) return $cache[$db];
    try {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $row = $db->query(
                "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table'
                 AND name = 'case_alert_reads'"
            )->fetchColumn();
            $result = (int)$row === 1;
        } else {
            $stmt = $db->prepare(
                "SELECT COUNT(*) FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'case_alert_reads'"
            );
            $stmt->execute();
            $result = (int)$stmt->fetchColumn() === 1;
        }
    } catch (Throwable) { $result = false; }
    return $cache[$db] = $result;
}

function hogcare_case_alert_has_read_all_columns(PDO $db): bool {
    // Vor Migration 055 gibt es kein Fuer-alle-Gelesen.
    static $cache = null;
    $cache ??= new WeakMap();
    if (isset($cache[$db])) return $cache[$db];
    try {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $cols = $db->query('PRAGMA table_info(case_alerts)')->fetchAll(PDO::FETCH_ASSOC);
            $names = array_column($cols, 'name');
            $result = in_array('read_all_version', $names, true)
                && in_array('read_all_by_membership_id', $names, true)
                && in_array('read_all_at', $names, true);
        } else {
            $stmt = $db->prepare(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_alerts'
                   AND COLUMN_NAME IN ('read_all_version',
                     'read_all_by_membership_id', 'read_all_at')"
            );
            $stmt->execute();
            $result = (int)$stmt->fetchColumn() === 3;
        }
    } catch (Throwable) { $result = false; }
    return $cache[$db] = $result;
}

function hogcare_case_alert_select(PDO $db, ?int $viewerMembershipId = null): string {
    $edited = hogcare_case_alert_has_edited_columns($db);
    $reads = $viewerMembershipId !== null
        && hogcare_case_alert_has_reads_table($db);
    $readAll = hogcare_case_alert_has_read_all_columns($db);
    return 'SELECT a.*, c.case_number, c.station_id, c.status AS case_status,
            COALESCE(rm.offboard_label, ru.display_name) AS reporter_name,
            COALESCE(dm.offboard_label, du.display_name) AS decided_by_name'
        . ($edited
            ? ', COALESCE(em.offboard_label, eu.display_name) AS edited_by_name'
            : ', NULL AS edited_by_name')
        // Nur der eigene Gelesen-Stand des Betrachters (#255);
        // Membership-ID als int eingebettet, damit die
        // Parameterreihenfolge der Aufrufer unveraendert bleibt.
        . ($reads
            ? ', rd.read_version AS read_version, rd.read_at AS read_at'
            : ', NULL AS read_version, NULL AS read_at')
        . ($readAll
            ? ', COALESCE(rbm.offboard_label, rbu.display_name) AS read_all_by_name'
            : ', NULL AS read_all_by_name')
        . ' FROM case_alerts a
     JOIN cases c ON c.id = a.case_id AND c.tenant_id = a.tenant_id
     JOIN tenant_memberships rm ON rm.id = a.reporter_membership_id AND rm.tenant_id = a.tenant_id
     JOIN users ru ON ru.id = rm.user_id
     LEFT JOIN tenant_memberships dm ON dm.id = a.decided_by_membership_id AND dm.tenant_id = a.tenant_id
     LEFT JOIN users du ON du.id = dm.user_id'
        . ($edited
            ? ' LEFT JOIN tenant_memberships em ON em.id = a.edited_by_membership_id AND em.tenant_id = a.tenant_id
     LEFT JOIN users eu ON eu.id = em.user_id'
            : '')
        . ($reads
            ? ' LEFT JOIN case_alert_reads rd ON rd.tenant_id = a.tenant_id
     AND rd.alert_id = a.id AND rd.membership_id = '
                . (int)$viewerMembershipId
            : '')
        . ($readAll
            ? ' LEFT JOIN tenant_memberships rbm ON rbm.id = a.read_all_by_membership_id AND rbm.tenant_id = a.tenant_id
     LEFT JOIN users rbu ON rbu.id = rbm.user_id'
            : '');
}

function hogcare_case_alert_has_decision_column(PDO $db): bool {
    // Vor Migration 042 (alte Preview auf gemeinsamer Test-DB) gibt
    // es die Spalte noch nicht; dann zaehlt jede offene Meldung als
    // entscheidungsbeduerftig (Altverhalten). WeakMap pro Verbindung.
    static $cache = null;
    $cache ??= new WeakMap();
    if (isset($cache[$db])) return $cache[$db];
    try {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $cols = $db->query('PRAGMA table_info(case_alerts)')->fetchAll(PDO::FETCH_ASSOC);
            $result = in_array('decision_requested', array_column($cols, 'name'), true);
        } else {
            $stmt = $db->prepare(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_alerts'
                   AND COLUMN_NAME = 'decision_requested'"
            );
            $stmt->execute();
            $result = (int)$stmt->fetchColumn() === 1;
        }
    } catch (Throwable) { $result = false; }
    return $cache[$db] = $result;
}

/** Entscheidungsbedarf einer Zeile (#215), Status unabhaengig. */
function hogcare_case_alert_decision_requested(array $row): bool {
    if ((string)($row['category'] ?? '') === 'verschlechterung') return true;
    // Spalte fehlt (Altbestand vor 042): entscheidungsbeduerftig.
    if (!array_key_exists('decision_requested', $row)
        || $row['decision_requested'] === null) return true;
    return (int)$row['decision_requested'] === 1;
}

function hogcare_case_alert_decision_needed(array $row): bool {
    return (string)($row['status'] ?? '') === 'offen'
        && hogcare_case_alert_decision_requested($row);
}

function hogcare_case_alert_dto(array $row): array {
    return [
        'id' => (int)$row['id'],
        'caseId' => (int)$row['case_id'],
        'caseNumber' => (string)$row['case_number'],
        'stationId' => (int)$row['station_id'],
        'caseStatus' => (string)$row['case_status'],
        'reporterMembershipId' => (int)$row['reporter_membership_id'],
        'reporterName' => $row['reporter_name'] === null ? null : (string)$row['reporter_name'],
        'category' => (string)$row['category'],
        'categoryLabel' => HOGCARE_CASE_ALERT_CATEGORIES[(string)$row['category']]
            ?? (string)$row['category'],
        'note' => $row['note'] === null ? null : (string)$row['note'],
        'status' => (string)$row['status'],
        'decisionRequested' => hogcare_case_alert_decision_requested($row),
        'decisionNeeded' => hogcare_case_alert_decision_needed($row),
        'createdAt' => str_replace(' ', 'T', (string)$row['created_at']),
        'decision' => $row['decision'] === null ? null : (string)$row['decision'],
        'decisionLabel' => $row['decision'] === null ? null
            : (HOGCARE_CASE_ALERT_DECISIONS[(string)$row['decision']] ?? (string)$row['decision']),
        'decisionNote' => $row['decision_note'] === null ? null : (string)$row['decision_note'],
        'decidedByName' => ($row['decided_by_name'] ?? null) === null
            ? null : (string)$row['decided_by_name'],
        'decidedAt' => $row['decided_at'] === null ? null
            : str_replace(' ', 'T', (string)$row['decided_at']),
        'resultingAssignmentId' => $row['resulting_assignment_id'] === null
            ? null : (int)$row['resulting_assignment_id'],
        // „Bearbeitet“-Kennzeichnung (#215): nur nach einer echten
        // Korrektur durch den Melder gesetzt, sonst null/false.
        'edited' => ($row['edited_at'] ?? null) !== null,
        'editedAt' => ($row['edited_at'] ?? null) === null
            ? null : str_replace(' ', 'T', (string)$row['edited_at']),
        'editedByName' => ($row['edited_by_name'] ?? null) === null
            ? null : (string)$row['edited_by_name'],
        'version' => (int)$row['version'],
        // Gelesen (#255) nur fuer den Betrachter und nur solange
        // die Meldung seit dem Lesen nicht geaendert wurde
        // (Bearbeiten erhoeht die Version).
        'read' => ((($row['read_version'] ?? null) !== null
            && (int)$row['read_version'] >= (int)$row['version'])
            || (($row['read_all_version'] ?? null) !== null
            && (int)$row['read_all_version'] >= (int)$row['version'])),
        'readForAll' => ($row['read_all_version'] ?? null) !== null
            && (int)$row['read_all_version'] >= (int)$row['version'],
        'readForAllByName' => ($row['read_all_by_name'] ?? null) === null
            || ($row['read_all_version'] ?? null) === null
            || (int)$row['read_all_version'] < (int)$row['version']
            ? null : (string)$row['read_all_by_name'],
        'readForAllAt' => ($row['read_all_at'] ?? null) === null
            || ($row['read_all_version'] ?? null) === null
            || (int)$row['read_all_version'] < (int)$row['version']
            ? null : str_replace(' ', 'T', (string)$row['read_all_at']),
        'readAt' => ($row['read_at'] ?? null) === null
            || ($row['read_version'] ?? null) === null
            || (int)$row['read_version'] < (int)$row['version']
            ? null : str_replace(' ', 'T', (string)$row['read_at']),
    ];
}

function hogcare_case_alert_fetch(
    PDO $db, int $tenantId, int $alertId, ?int $viewerMembershipId = null
): ?array {
    $stmt = $db->prepare(hogcare_case_alert_select($db, $viewerMembershipId) . ' WHERE a.tenant_id = ? AND a.id = ? LIMIT 1');
    $stmt->execute([$tenantId, $alertId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Meldungen eines Falls (Fallakte): Station sieht alle, Melder die
 * eigenen. Kein Fallzugriff = 404. canReport/canDecide nur fuer die
 * UI-Sichtbarkeit, geprueft wird beim Schreiben erneut.
 */
function hogcare_case_alerts_for_case(
    PDO $db, int $tenantId, array $membership, int $caseId
): array {
    $access = hogcare_case_access($db, $tenantId, (int)$membership['id'], $membership['roles'], $caseId);
    if ($access === null) {
        throw new HogcareCaseAlertException('Fall nicht gefunden.', 404, 'case_not_found');
    }
    $staff = hogcare_case_alert_is_staff($membership['roles']);
    $sql = hogcare_case_alert_select($db, (int)$membership['id']) . ' WHERE a.tenant_id = ? AND a.case_id = ?';
    $params = [$tenantId, $caseId];
    if (!$staff) {
        $sql .= ' AND a.reporter_membership_id = ?';
        $params[] = (int)$membership['id'];
    }
    // Neueste Meldung oben (#215), bei Gleichstand spaeter erfasst
    // zuerst; Status aendert die Reihenfolge nicht.
    $stmt = $db->prepare($sql . ' ORDER BY a.created_at DESC, a.id DESC');
    $stmt->execute($params);
    $closed = ($access['case']['status'] ?? 'aktiv') !== 'aktiv';
    $isCarer = array_intersect($membership['roles'], HOGCARE_CASE_ALERT_CARER_ROLES) !== [];
    return [
        'alerts' => array_map('hogcare_case_alert_dto', $stmt->fetchAll(PDO::FETCH_ASSOC)),
        'canReport' => !$closed && ($staff || ($isCarer && $access['isAssigned'])),
        'canDecide' => !$closed && $staff,
        // Eigene offene Meldungen darf jede Rolle zurueckziehen,
        // auch Station/Admin als Melder.
        // Zurueckziehen bleibt auch an abgeschlossenem Fall fuer
        // offene Altmeldungen moeglich (sonst blockieren sie das
        // Team-Entfernen dauerhaft); dokumentierte nicht.
        'canWithdraw' => true,
        // Eigene offene/dokumentierte Meldung darf der Melder
        // bearbeiten (serverseitig erneut geprueft).
        'canEdit' => true,
        'viewerMembershipId' => (int)$membership['id'],
        'closed' => $closed,
    ];
}

/**
 * Liste ohne Fall: Station sieht offene entscheidungsbeduerftige
 * Meldungen (aelteste zuerst, Arbeitsliste; in der Fallakte gilt
 * dagegen neueste oben, #215) plus alle heute (Europe/Berlin) neu
 * angelegten Meldungen aktiver Faelle, auch dokumentierte/
 * entschiedene (#163, Copilot-Review #239) - sonst kaeme die
 * Tagesliste-Regel "offen oder heute neu" bei der Station nie an.
 * Alle anderen nur die eigenen (inkl. Entscheidung/Rueckmeldung,
 * auch nach Uebergabe, wenn der Fall nicht mehr sichtbar ist).
 * Labor allein: leere Liste, kein Zugriff auf Meldungen.
 */
function hogcare_case_alerts_overview(PDO $db, int $tenantId, array $membership): array {
    $staff = hogcare_case_alert_is_staff($membership['roles']);
    if ($staff) {
        // Heute = Berliner Kalendertag; created_at ist naive UTC
        // (MySQL-Session +00:00, SQLite CURRENT_TIMESTAMP), daher
        // die Tagesgrenzen als UTC-Zeichenketten vergleichen.
        $berlin = new DateTimeZone('Europe/Berlin');
        $todayStart = new DateTimeImmutable('today', $berlin);
        $utc = new DateTimeZone('UTC');
        $fromUtc = $todayStart->setTimezone($utc)->format('Y-m-d H:i:s');
        $toUtc = $todayStart->modify('+1 day')->setTimezone($utc)
            ->format('Y-m-d H:i:s');
        // Offen nur entscheidungsbeduerftig (#215): dokumentierte
        // Beobachtungen sind kein offener Vorgang. Ohne Spalte
        // (vor 042) ist jede offene Meldung entscheidungsbeduerftig.
        $openDecision = "a.status = 'offen'"
            . (hogcare_case_alert_has_decision_column($db)
                ? " AND (a.decision_requested = 1 OR a.category = 'verschlechterung')"
                : '');
        $stmt = $db->prepare(
            hogcare_case_alert_select($db, (int)$membership['id'])
            // Defensiv nur aktive Faelle: Beim Abschluss werden offene
            // Meldungen zurueckgezogen, Altbestand darf die Liste
            // trotzdem nicht mit unbearbeitbaren Eintraegen fuellen.
            . " WHERE a.tenant_id = ? AND c.status = 'aktiv'"
            . " AND (($openDecision)"
            . ' OR (a.created_at >= ? AND a.created_at < ?))'
            // Offene Arbeitsliste zuerst (aelteste oben), danach die
            // heute neuen; Limit darf Offene nie verdraengen.
            . " ORDER BY (a.status = 'offen') DESC, a.created_at, a.id LIMIT 200"
        );
        $stmt->execute([$tenantId, $fromUtc, $toUtc]);
    } elseif (array_intersect($membership['roles'], HOGCARE_CASE_ALERT_CARER_ROLES) !== []) {
        $stmt = $db->prepare(
            hogcare_case_alert_select($db, (int)$membership['id'])
            . ' WHERE a.tenant_id = ? AND a.reporter_membership_id = ?
                ORDER BY (a.status = \'offen\') DESC, a.created_at DESC, a.id DESC LIMIT 200'
        );
        $stmt->execute([$tenantId, (int)$membership['id']]);
    } else {
        return ['alerts' => [], 'canDecide' => false, 'canWithdraw' => false,
            'canEdit' => false, 'canMarkReadForAll' => false,
            'viewerMembershipId' => (int)$membership['id']];
    }
    return [
        'alerts' => array_map('hogcare_case_alert_dto', $stmt->fetchAll(PDO::FETCH_ASSOC)),
        'canDecide' => $staff,
        'canWithdraw' => true,
        'canEdit' => true,
        // Fuer alle gelesen (#255) nur Stationsleitung/Admin,
        // wie Entscheiden rollenbasiert ohne eigene Permission.
        'canMarkReadForAll' => array_intersect(
            $membership['roles'], ['admin', 'stationsleitung']) !== [],
        'viewerMembershipId' => (int)$membership['id'],
    ];
}

function hogcare_case_alert_text(mixed $value, int $max, string $label, bool $required): ?string {
    if ($value === null || (is_string($value) && trim($value) === '')) {
        if ($required) {
            throw new HogcareCaseAlertException($label . ' ist ein Pflichtfeld.', 422, 'field_required');
        }
        return null;
    }
    if (!is_string($value) || mb_strlen(trim($value)) > $max) {
        throw new HogcareCaseAlertException(
            $label . ' darf höchstens ' . $max . ' Zeichen lang sein.', 422, 'field_invalid'
        );
    }
    return trim($value);
}

/** Auffaelligkeit melden, idempotent ueber den Idempotency-Key. */
function hogcare_case_alert_create(
    PDO $db, int $tenantId, array $membership, int $caseId, array $data
): array {
    $category = $data['category'] ?? null;
    if (!is_string($category) || !isset(HOGCARE_CASE_ALERT_CATEGORIES[$category])) {
        throw new HogcareCaseAlertException(
            'Bitte eine gültige Kategorie wählen.', 422, 'category_invalid'
        );
    }
    $note = hogcare_case_alert_text($data['note'] ?? null, 2000, 'Notiz', false);
    // Fehlt das Feld (alter Client vor #215), bleibt die Meldung
    // wie bisher entscheidungsbeduerftig und wird nicht still zu
    // einer dokumentierten Beobachtung herabgestuft. Nur ein
    // ausdrueckliches false bedeutet „keine Entscheidung noetig“;
    // null ist dagegen eine ungueltige Angabe.
    $requestedRaw = array_key_exists('decisionRequested', $data)
        ? $data['decisionRequested'] : true;
    if (!is_bool($requestedRaw) && $requestedRaw !== 0 && $requestedRaw !== 1) {
        throw new HogcareCaseAlertException(
            'Bitte angeben, ob eine Entscheidung angefordert wird.',
            422, 'decision_requested_invalid'
        );
    }
    // Verschlechterung ist immer entscheidungsbeduerftig (#215),
    // auch ohne gesetzte Anfrage-Option.
    $decisionRequested = $category === 'verschlechterung' || (bool)$requestedRaw;
    $key = $data['idempotencyKey'] ?? null;
    if (!is_string($key) || !preg_match('/^[A-Za-z0-9_-]{8,128}$/', $key)) {
        throw new HogcareCaseAlertException(
            'Die Anfrage ist ungültig. Bitte laden Sie die Seite neu.', 422, 'idempotency_invalid'
        );
    }
    $db->beginTransaction();
    try {
        $actor = hogcare_write_actor($db, $tenantId, (int)$membership['id'], (int)$membership['userId']);
        if ($actor === null) {
            throw new HogcareCaseAlertException('Fall nicht gefunden.', 404, 'case_not_found');
        }
        $roles = $actor['roles'];
        $case = hogcare_case_find($db, $tenantId, $caseId, true);
        if ($case === null) {
            throw new HogcareCaseAlertException('Fall nicht gefunden.', 404, 'case_not_found');
        }
        $assignment = hogcare_case_active_assignment($db, $tenantId, $caseId, true);
        // Mitgliedschaft des Melders sperren (#17): serialisiert die
        // Anlage gegen Team-Entfernen/-Deaktivieren, das dieselbe
        // Zeile sperrt und danach offene Meldungen zaehlt. Ohne Sperre
        // koennte eine parallele Meldung erst nach der Blocker-
        // Pruefung sichtbar werden. Sperrreihenfolge: Fall ->
        // Zuweisung -> Mitgliedschaft (Team-Pfad: Team ->
        // Mitgliedschaften, kein Fall; kein Zyklus).
        $stmt = $db->prepare(
            'SELECT id FROM tenant_memberships WHERE tenant_id = ? AND id = ?'
            . hogcare_case_assignment_lock($db)
        );
        $stmt->execute([$tenantId, (int)$membership['id']]);
        $stmt->fetchAll();
        // Idempotenz-Lookup VOR der Sichtbarkeitspruefung, aber nur
        // fuer denselben Melder: Geht die Antwort verloren und wird
        // der Fall vor dem Retry uebergeben (oder abgeschlossen),
        // replayt der Melder seine eigene Meldung statt 404. Fremde
        // Memberships erfahren nichts: Ihr Key laeuft unten in die
        // normale Sichtbarkeitspruefung (404) bzw. beim Insert in
        // den generischen Unique-Konflikt (409 ohne Meldungsdaten).
        $stmt = $db->prepare(
            'SELECT * FROM case_alerts WHERE tenant_id = ? AND idempotency_key = ? LIMIT 1'
            . hogcare_case_assignment_lock($db)
        );
        $stmt->execute([$tenantId, $key]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($existing && (int)$existing['reporter_membership_id'] === (int)$membership['id']) {
            $same = (int)$existing['case_id'] === $caseId
                && (string)$existing['category'] === $category
                && ($existing['note'] === null ? null : (string)$existing['note']) === $note
                // Vor Migration 042 fehlt die Spalte: dann ist die
                // Anfrage nicht gespeichert und kein Konfliktgrund.
                && (!array_key_exists('decision_requested', $existing)
                    || hogcare_case_alert_decision_requested($existing)
                        === $decisionRequested);
            if (!$same) {
                throw new HogcareCaseAlertException(
                    'Diese Meldung wurde bereits mit anderen Angaben gespeichert. Bitte laden Sie die Seite neu.',
                    409, 'idempotency_conflict'
                );
            }
            $alert = hogcare_case_alert_fetch($db, $tenantId, (int)$existing['id'], (int)$membership['id']);
            $db->commit();
            return ['alert' => hogcare_case_alert_dto($alert), 'replayed' => true];
        }
        $staff = hogcare_case_alert_is_staff($roles);
        $isAssigned = $assignment !== null
            && (int)$assignment['membership_id'] === (int)$membership['id'];
        $isCarer = array_intersect($roles, HOGCARE_CASE_ALERT_CARER_ROLES) !== [];
        $canView = hogcare_cases_roles_can($roles, 'cases.view_all')
            || (hogcare_cases_roles_can($roles, 'cases.view_assigned') && $isAssigned);
        if (!$canView) {
            throw new HogcareCaseAlertException('Fall nicht gefunden.', 404, 'case_not_found');
        }
        if (!$staff && !($isCarer && $isAssigned)) {
            throw new HogcareCaseAlertException(
                'Sie dürfen für diesen Fall keine Auffälligkeit melden.', 403, 'alert_forbidden'
            );
        }
        if (($case['status'] ?? 'aktiv') !== 'aktiv') {
            throw new HogcareCaseAlertException(
                'Der Fall ist abgeschlossen. Es kann keine Auffälligkeit gemeldet werden.',
                409, 'case_closed'
            );
        }
        // Ohne Entscheidungsbedarf: 'dokumentiert' statt 'offen'
        // (#215). Vor Migration 042 kennt die DB weder Spalte noch
        // Status; dann bleibt es beim Altverhalten 'offen'.
        $hasDecisionColumn = hogcare_case_alert_has_decision_column($db);
        $alertStatus = $decisionRequested || !$hasDecisionColumn
            ? 'offen' : 'dokumentiert';
        try {
            if ($hasDecisionColumn) {
                $db->prepare(
                    'INSERT INTO case_alerts
                        (tenant_id, case_id, reporter_membership_id, assignment_id,
                         category, note, status, decision_requested, idempotency_key)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([
                    $tenantId, $caseId, (int)$membership['id'],
                    $assignment === null ? null : (int)$assignment['id'],
                    $category, $note, $alertStatus,
                    $decisionRequested ? 1 : 0, $key,
                ]);
            } else {
                $db->prepare(
                    'INSERT INTO case_alerts
                        (tenant_id, case_id, reporter_membership_id, assignment_id,
                         category, note, idempotency_key)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                )->execute([
                    $tenantId, $caseId, (int)$membership['id'],
                    $assignment === null ? null : (int)$assignment['id'],
                    $category, $note, $key,
                ]);
            }
        } catch (PDOException $e) {
            // Race zweier paralleler Meldungen mit gleichem Key: die
            // Unique-Verletzung ist ein Konflikt, kein 500.
            if ((string)$e->getCode() === '23000'
                || str_contains($e->getMessage(), 'uq_case_alert_tenant_idempotency')
                || str_contains($e->getMessage(), 'UNIQUE constraint failed')) {
                throw new HogcareCaseAlertException(
                    'Diese Meldung wurde bereits gespeichert. Bitte laden Sie die Seite neu.',
                    409, 'idempotency_conflict'
                );
            }
            throw $e;
        }
        $alertId = (int)$db->lastInsertId();
        hogcare_case_alert_audit($db, $tenantId, (int)$membership['userId'],
            'case.alert_created', $caseId, ['alert_id' => $alertId,
                'category' => $category,
                'decision_requested' => $decisionRequested]);
        $alert = hogcare_case_alert_fetch($db, $tenantId, $alertId, (int)$membership['id']);
        $db->commit();
        return ['alert' => hogcare_case_alert_dto($alert), 'replayed' => false];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

/** Eigene Meldung zurueckziehen, solange nicht entschieden (#215:
 * auch dokumentierte Beobachtungen). */
function hogcare_case_alert_withdraw(
    PDO $db, int $tenantId, array $membership, int $alertId, mixed $expectedVersion
): array {
    if (!is_int($expectedVersion) || $expectedVersion < 1) {
        throw new HogcareCaseAlertException('Ungültige Anfrage.', 422, 'alert_invalid');
    }
    $db->beginTransaction();
    try {
        $actor = hogcare_write_actor($db, $tenantId, (int)$membership['id'], (int)$membership['userId']);
        if ($actor === null) {
            throw new HogcareCaseAlertException('Meldung nicht gefunden.', 404, 'alert_not_found');
        }
        // Fall-ID erst ungesperrt lesen, dann Sperrreihenfolge
        // Fall -> Meldung wie beim Fallabschluss/Entscheiden.
        // Sonst koennte ein paralleler Abschluss zwischen
        // Statuspruefung und Update eine dokumentierte Meldung
        // in der bereits geschlossenen Akte veraendern bzw. die
        // umgekehrte Reihenfolge einen Deadlock erzeugen.
        $stmt = $db->prepare(
            'SELECT case_id FROM case_alerts WHERE tenant_id = ? AND id = ? LIMIT 1'
        );
        $stmt->execute([$tenantId, $alertId]);
        $caseId = $stmt->fetchColumn();
        if ($caseId === false) {
            throw new HogcareCaseAlertException('Meldung nicht gefunden.', 404, 'alert_not_found');
        }
        $case = hogcare_case_find($db, $tenantId, (int)$caseId, true);
        $stmt = $db->prepare(
            'SELECT * FROM case_alerts WHERE tenant_id = ? AND id = ? LIMIT 1'
            . hogcare_case_assignment_lock($db)
        );
        $stmt->execute([$tenantId, $alertId]);
        $alert = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$alert || $case === null
            || !hogcare_case_alert_can_manage($membership, $alert)) {
            throw new HogcareCaseAlertException('Meldung nicht gefunden.', 404, 'alert_not_found');
        }
        if (($case['status'] ?? 'aktiv') !== 'aktiv'
            && (string)$alert['status'] !== 'offen') {
            // Offene Altmeldung an abgeschlossenem Fall darf der
            // Melder zurueckziehen (Bereinigung, sonst blockiert sie
            // das Team-Entfernen dauerhaft); dokumentierte
            // Beobachtungen bleiben in der geschlossenen Akte.
            throw new HogcareCaseAlertException(
                'Der Fall ist abgeschlossen. Die Meldung kann nicht mehr zurückgezogen werden.',
                409, 'case_closed'
            );
        }
        if (!in_array((string)$alert['status'], ['offen', 'dokumentiert'], true)
            || (int)$alert['version'] !== $expectedVersion) {
            throw new HogcareCaseAlertException(
                'Die Meldung wurde inzwischen geändert. Bitte neu laden.', 409, 'alert_changed'
            );
        }
        $db->prepare(
            "UPDATE case_alerts SET status = 'zurueckgezogen', version = version + 1
             WHERE tenant_id = ? AND id = ? AND status IN ('offen', 'dokumentiert')
               AND version = ?"
        )->execute([$tenantId, $alertId, $expectedVersion]);
        hogcare_case_alert_audit($db, $tenantId, (int)$membership['userId'],
            'case.alert_withdrawn', (int)$alert['case_id'],
            ['alert_id' => $alertId, 'category' => (string)$alert['category']]);
        $row = hogcare_case_alert_fetch($db, $tenantId, $alertId, (int)$membership['id']);
        $db->commit();
        return ['alert' => hogcare_case_alert_dto($row)];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}


/**
 * Eigene Meldung bearbeiten (#215): nur der Melder, nur solange
 * offen/dokumentiert und der Fall aktiv ist. Kategorie, Notiz und
 * Entscheidungsanfrage sind aenderbar; der Status folgt der
 * Anfrage (dokumentiert <-> offen, Verschlechterung immer offen).
 * Eine echte Aenderung kennzeichnet die Meldung als „Bearbeitet“
 * (edited_by/edited_at) und landet im Audit (alte/neue Codes,
 * kein Freitext); ohne Aenderung bleibt alles unveraendert.
 * Fremde Meldung = 404 wie beim Zurueckziehen.
 */
function hogcare_case_alert_edit(
    PDO $db, int $tenantId, array $membership, int $alertId, array $data
): array {
    $category = $data['category'] ?? null;
    if (!is_string($category) || !isset(HOGCARE_CASE_ALERT_CATEGORIES[$category])) {
        throw new HogcareCaseAlertException(
            'Bitte eine gültige Kategorie wählen.', 422, 'category_invalid'
        );
    }
    $note = hogcare_case_alert_text($data['note'] ?? null, 2000, 'Notiz', false);
    $expectedVersion = $data['expectedVersion'] ?? null;
    if (!is_int($expectedVersion) || $expectedVersion < 1) {
        throw new HogcareCaseAlertException('Ungültige Anfrage.', 422, 'alert_invalid');
    }
    // Fehlt das Feld, bleibt die bisherige Anfrage bestehen; null
    // ist wie beim Anlegen eine ungueltige Angabe.
    $hasRequested = array_key_exists('decisionRequested', $data);
    $requestedRaw = $hasRequested ? $data['decisionRequested'] : null;
    if ($hasRequested && !is_bool($requestedRaw)
        && $requestedRaw !== 0 && $requestedRaw !== 1) {
        throw new HogcareCaseAlertException(
            'Bitte angeben, ob eine Entscheidung angefordert wird.',
            422, 'decision_requested_invalid'
        );
    }
    $db->beginTransaction();
    try {
        $actor = hogcare_write_actor($db, $tenantId, (int)$membership['id'], (int)$membership['userId']);
        if ($actor === null) {
            throw new HogcareCaseAlertException('Meldung nicht gefunden.', 404, 'alert_not_found');
        }
        // Sperrreihenfolge Fall -> Meldung wie Zurueckziehen/
        // Entscheiden/Fallabschluss.
        $stmt = $db->prepare(
            'SELECT case_id FROM case_alerts WHERE tenant_id = ? AND id = ? LIMIT 1'
        );
        $stmt->execute([$tenantId, $alertId]);
        $caseId = $stmt->fetchColumn();
        if ($caseId === false) {
            throw new HogcareCaseAlertException('Meldung nicht gefunden.', 404, 'alert_not_found');
        }
        $case = hogcare_case_find($db, $tenantId, (int)$caseId, true);
        $stmt = $db->prepare(
            'SELECT * FROM case_alerts WHERE tenant_id = ? AND id = ? LIMIT 1'
            . hogcare_case_assignment_lock($db)
        );
        $stmt->execute([$tenantId, $alertId]);
        $alert = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$alert || $case === null
            || !hogcare_case_alert_can_manage($membership, $alert)) {
            throw new HogcareCaseAlertException('Meldung nicht gefunden.', 404, 'alert_not_found');
        }
        if (($case['status'] ?? 'aktiv') !== 'aktiv') {
            throw new HogcareCaseAlertException(
                'Der Fall ist abgeschlossen. Die Meldung kann nicht mehr bearbeitet werden.',
                409, 'case_closed'
            );
        }
        if (!in_array((string)$alert['status'], ['offen', 'dokumentiert'], true)
            || (int)$alert['version'] !== $expectedVersion) {
            throw new HogcareCaseAlertException(
                'Die Meldung wurde inzwischen geändert. Bitte neu laden.', 409, 'alert_changed'
            );
        }
        $previousRequested = hogcare_case_alert_decision_requested($alert);
        $decisionRequested = $category === 'verschlechterung'
            || ($requestedRaw === null ? $previousRequested : (bool)$requestedRaw);
        $hasDecisionColumn = hogcare_case_alert_has_decision_column($db);
        $newStatus = $decisionRequested || !$hasDecisionColumn
            ? 'offen' : 'dokumentiert';
        $previousNote = $alert['note'] === null ? null : (string)$alert['note'];
        $changed = (string)$alert['category'] !== $category
            || $previousNote !== $note
            || $previousRequested !== $decisionRequested
            || (string)$alert['status'] !== $newStatus;
        if (!$changed) {
            $row = hogcare_case_alert_fetch($db, $tenantId, $alertId, (int)$membership['id']);
            $db->commit();
            return ['alert' => hogcare_case_alert_dto($row), 'changed' => false];
        }
        $sets = ['category = ?', 'note = ?', 'status = ?'];
        $params = [$category, $note, $newStatus];
        if ($hasDecisionColumn) {
            $sets[] = 'decision_requested = ?';
            $params[] = $decisionRequested ? 1 : 0;
        }
        if (hogcare_case_alert_has_edited_columns($db)) {
            $sets[] = 'edited_by_membership_id = ?';
            $params[] = (int)$membership['id'];
            $sets[] = 'edited_at = CURRENT_TIMESTAMP';
        }
        $sets[] = 'version = version + 1';
        $db->prepare(
            'UPDATE case_alerts SET ' . implode(', ', $sets)
            . " WHERE tenant_id = ? AND id = ? AND status IN ('offen', 'dokumentiert')
               AND version = ?"
        )->execute([...$params, $tenantId, $alertId, $expectedVersion]);
        hogcare_case_alert_audit($db, $tenantId, (int)$membership['userId'],
            'case.alert_edited', (int)$alert['case_id'], [
                'alert_id' => $alertId,
                'category' => $category,
                'previous_category' => (string)$alert['category'],
                'decision_requested' => $decisionRequested,
                'previous_decision_requested' => $previousRequested,
                'note_changed' => $previousNote !== $note,
            ]);
        $row = hogcare_case_alert_fetch($db, $tenantId, $alertId, (int)$membership['id']);
        $db->commit();
        return ['alert' => hogcare_case_alert_dto($row), 'changed' => true];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

/**
 * Entscheiden, nur Station. Rueckkehr/Tierarzt/Weiterleitung wechseln
 * Zuweisung/Phase/Platz atomar ueber die Zuweisungslogik; schlaegt
 * der Wechsel fehl (Platz voll/deaktiviert, Ziel ungueltig), bleibt
 * die Meldung offen und es gibt keinen Teilzustand (Rollback).
 * Genau eine parallele Entscheidung gewinnt: Fall- und
 * Meldungszeile sind gesperrt, Status/Version werden geprueft.
 */
function hogcare_case_alert_decide(
    PDO $db, int $tenantId, array $membership, int $alertId, array $data
): array {
    $decision = $data['decision'] ?? null;
    if (!is_string($decision) || !isset(HOGCARE_CASE_ALERT_DECISIONS[$decision])) {
        throw new HogcareCaseAlertException(
            'Bitte eine gültige Entscheidung wählen.', 422, 'decision_invalid'
        );
    }
    $expectedVersion = $data['expectedVersion'] ?? null;
    if (!is_int($expectedVersion) || $expectedVersion < 1) {
        throw new HogcareCaseAlertException('Ungültige Anfrage.', 422, 'alert_invalid');
    }
    $decisionNote = hogcare_case_alert_text(
        $data['decisionNote'] ?? null, 2000, 'Rückmeldung', $decision === 'keine_aenderung'
    );
    $targetId = $data['membershipId'] ?? null;
    $placeId = $data['placeId'] ?? null;
    $phase = $data['phase'] ?? null;
    if ($decision !== 'keine_aenderung') {
        if (!is_int($targetId) || $targetId < 1
            || ($placeId !== null && (!is_int($placeId) || $placeId < 1))
            || ($phase !== null && !is_string($phase))) {
            throw new HogcareCaseAlertException(
                'Bitte die verantwortliche Person auswählen.', 422, 'decision_target_invalid'
            );
        }
        if ($decision === 'tierarzt' && $placeId !== null) {
            throw new HogcareCaseAlertException(
                'Bei Tierarzt-Überweisung wird kein Platz belegt.', 422, 'decision_target_invalid'
            );
        }
    }
    $db->beginTransaction();
    try {
        $actor = hogcare_write_actor($db, $tenantId, (int)$membership['id'], (int)$membership['userId']);
        if ($actor === null) {
            throw new HogcareCaseAlertException('Meldung nicht gefunden.', 404, 'alert_not_found');
        }
        $roles = $actor['roles'];
        // Meldung erst ungesperrt lesen (Fall-ID), dann Sperrreihenfolge
        // Fall -> Zuweisung -> Meldung -> Plaetze (wie Zuweisung).
        $stmt = $db->prepare('SELECT case_id FROM case_alerts WHERE tenant_id = ? AND id = ? LIMIT 1');
        $stmt->execute([$tenantId, $alertId]);
        $caseId = $stmt->fetchColumn();
        if ($caseId === false) {
            throw new HogcareCaseAlertException('Meldung nicht gefunden.', 404, 'alert_not_found');
        }
        $caseId = (int)$caseId;
        $case = hogcare_case_find($db, $tenantId, $caseId, true);
        $assignment = hogcare_case_active_assignment($db, $tenantId, $caseId, true);
        $stmt = $db->prepare(
            'SELECT * FROM case_alerts WHERE tenant_id = ? AND id = ? LIMIT 1'
            . hogcare_case_assignment_lock($db)
        );
        $stmt->execute([$tenantId, $alertId]);
        $alert = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$alert || $case === null) {
            throw new HogcareCaseAlertException('Meldung nicht gefunden.', 404, 'alert_not_found');
        }
        if (!hogcare_case_alert_is_staff($roles)) {
            // Sichtbarer Fall (z. B. eigene Meldung) = 403, sonst 404.
            $isAssigned = $assignment !== null
                && (int)$assignment['membership_id'] === (int)$membership['id'];
            $canView = hogcare_cases_roles_can($roles, 'cases.view_all')
                || (hogcare_cases_roles_can($roles, 'cases.view_assigned') && $isAssigned)
                || (int)$alert['reporter_membership_id'] === (int)$membership['id'];
            if (!$canView) {
                throw new HogcareCaseAlertException('Meldung nicht gefunden.', 404, 'alert_not_found');
            }
            throw new HogcareCaseAlertException(
                'Nur Stationspersonal und Stationsleitung dürfen entscheiden.',
                403, 'alert_decide_forbidden'
            );
        }
        if ((string)$alert['status'] === 'dokumentiert'
            && (int)$alert['version'] === $expectedVersion) {
            // Normale Beobachtung ohne Entscheidungsbedarf (#215):
            // kein Entscheiden-Button, serverseitig ebenfalls zu.
            throw new HogcareCaseAlertException(
                'Für diese Meldung ist keine Entscheidung nötig.',
                409, 'alert_no_decision_needed'
            );
        }
        if ((string)$alert['status'] !== 'offen' || (int)$alert['version'] !== $expectedVersion) {
            throw new HogcareCaseAlertException(
                'Die Meldung wurde inzwischen entschieden oder geändert. Bitte neu laden.',
                409, 'alert_changed'
            );
        }
        if (!hogcare_case_alert_decision_needed($alert)) {
            throw new HogcareCaseAlertException(
                'Für diese Meldung ist keine Entscheidung nötig.',
                409, 'alert_no_decision_needed'
            );
        }
        if (($case['status'] ?? 'aktiv') !== 'aktiv') {
            throw new HogcareCaseAlertException(
                'Der Fall ist abgeschlossen. Die Meldung kann nicht mehr entschieden werden.',
                409, 'case_closed'
            );
        }
        $currentAssignmentId = $assignment === null ? null : (int)$assignment['id'];
        $alertAssignmentId = $alert['assignment_id'] === null ? null : (int)$alert['assignment_id'];
        // Veraltete Zuweisung: Rueckkehr/Tierarzt/Weiterleitung 409
        // (kein Wechsel auf veralteter Basis). „Keine Aenderung“
        // bleibt erlaubt (begruendet, schliesst nur die Meldung),
        // sonst waere die Meldung eine Sackgasse.
        if ($decision !== 'keine_aenderung'
            && $currentAssignmentId !== $alertAssignmentId) {
            throw new HogcareCaseAlertException(
                'Der Fall wurde inzwischen übergeben. Bitte neu laden.',
                409, 'alert_stale_assignment'
            );
        }
        // Weiterleitung bedeutet eine andere verantwortliche Person;
        // dieselbe Membership (auch als Replay) ist keine Weiterleitung.
        if ($decision === 'weiterleitung' && $assignment !== null
            && $targetId === (int)$assignment['membership_id']) {
            throw new HogcareCaseAlertException(
                'Weiterleitung geht an eine andere verantwortliche Person.',
                422, 'decision_target_invalid'
            );
        }
        $resultingAssignmentId = null;
        if ($decision !== 'keine_aenderung') {
            // Zielrollen je Entscheidung serverseitig erzwingen; die
            // Zuweisungslogik prueft Person/Platz/Phase/Belegung.
            $targetRoles = hogcare_membership_roles($db, $targetId, true);
            if ($decision === 'rueckkehr'
                && array_intersect($targetRoles, ['stationsleitung', 'stationspersonal']) === []) {
                throw new HogcareCaseAlertException(
                    'Rückkehr geht an Stationspersonal oder Stationsleitung.',
                    422, 'decision_target_invalid'
                );
            }
            if ($decision === 'tierarzt' && !in_array('tierarzt', $targetRoles, true)) {
                throw new HogcareCaseAlertException(
                    'Die ausgewählte Person hat keine Tierarzt-Rolle.',
                    422, 'decision_target_invalid'
                );
            }
            $assignPhase = match ($decision) {
                'rueckkehr' => 'station',
                'tierarzt' => 'tierarzt',
                default => $phase,
            };
            try {
                $result = hogcare_case_assign_tx(
                    $db, $tenantId, (int)$membership['id'], $roles,
                    (int)$membership['userId'],
                    [
                        'caseId' => $caseId,
                        'membershipId' => $targetId,
                        'placeId' => $placeId,
                        'phase' => $assignPhase,
                        'expectedCurrentAssignmentId' => $currentAssignmentId,
                        'handoverNote' => null,
                    ]
                );
            } catch (HogcareCaseAssignmentException $e) {
                throw new HogcareCaseAlertException($e->getMessage(), $e->status, $e->errorCode);
            }
            $resultingAssignmentId = (int)$result['assignmentId'];
        }
        $db->prepare(
            "UPDATE case_alerts
             SET status = 'entschieden', decision = ?, decision_note = ?,
                 decided_by_membership_id = ?, decided_at = CURRENT_TIMESTAMP,
                 resulting_assignment_id = ?, version = version + 1
             WHERE tenant_id = ? AND id = ? AND status = 'offen' AND version = ?"
        )->execute([
            $decision, $decisionNote, (int)$membership['id'],
            $resultingAssignmentId, $tenantId, $alertId, $expectedVersion,
        ]);
        hogcare_case_alert_audit($db, $tenantId, (int)$membership['userId'],
            'case.alert_decided', $caseId, [
                'alert_id' => $alertId,
                'category' => (string)$alert['category'],
                'decision' => $decision,
                'membership_id' => $decision === 'keine_aenderung' ? null : $targetId,
                'place_id' => $decision === 'keine_aenderung' ? null : $placeId,
            ]);
        $row = hogcare_case_alert_fetch($db, $tenantId, $alertId, (int)$membership['id']);
        $db->commit();
        return ['alert' => hogcare_case_alert_dto($row)];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

/**
 * Gelesen/Ungelesen fuer den eigenen Stand setzen (#255).
 * Nur Meldungen ohne Entscheidungsbedarf (dokumentiert) lassen
 * sich als gelesen markieren; bei offener Entscheidung gibt es
 * keinen Gelesen-Button und serverseitig ebenfalls 409.
 * Sichtbarkeit wie in der Uebersicht: Station alle, Paeppler nur
 * eigene Meldungen, Labor/Tierarzt allein nie; sonst 404 ohne
 * Leak. Die gelesene Version wird gespeichert, eine spaetere
 * Bearbeitung (Version + 1) macht die Meldung wieder ungelesen.
 * Ungelesen loescht den eigenen Eintrag (idempotent).
 */
function hogcare_case_alert_set_read(
    PDO $db, int $tenantId, array $membership, int $alertId,
    bool $read, mixed $expectedVersion
): array {
    if ($read && (!is_int($expectedVersion) || $expectedVersion < 1)) {
        throw new HogcareCaseAlertException('Ungültige Anfrage.', 422, 'alert_invalid');
    }
    if (!hogcare_case_alert_has_reads_table($db)) {
        throw new HogcareCaseAlertException(
            'Der Gelesen-Stand ist noch nicht verfügbar. Bitte später erneut versuchen.',
            409, 'alert_read_unavailable'
        );
    }
    $db->beginTransaction();
    try {
        $actor = hogcare_write_actor($db, $tenantId, (int)$membership['id'], (int)$membership['userId']);
        if ($actor === null) {
            throw new HogcareCaseAlertException('Meldung nicht gefunden.', 404, 'alert_not_found');
        }
        $stmt = $db->prepare(
            'SELECT * FROM case_alerts WHERE tenant_id = ? AND id = ? LIMIT 1'
            . hogcare_case_assignment_lock($db)
        );
        $stmt->execute([$tenantId, $alertId]);
        $alert = $stmt->fetch(PDO::FETCH_ASSOC);
        $roles = $actor['roles'];
        $visible = $alert && (hogcare_case_alert_is_staff($roles)
            || (array_intersect($roles, HOGCARE_CASE_ALERT_CARER_ROLES) !== []
                && (int)$alert['reporter_membership_id'] === (int)$membership['id']));
        if (!$visible) {
            throw new HogcareCaseAlertException('Meldung nicht gefunden.', 404, 'alert_not_found');
        }
        if ($read) {
            if (hogcare_case_alert_decision_needed($alert)) {
                throw new HogcareCaseAlertException(
                    'Für diese Meldung ist eine Entscheidung nötig. Sie kann nicht als gelesen markiert werden.',
                    409, 'alert_decision_needed'
                );
            }
            if ((string)$alert['status'] !== 'dokumentiert') {
                throw new HogcareCaseAlertException(
                    'Nur dokumentierte Meldungen ohne Entscheidung können als gelesen markiert werden.',
                    409, 'alert_not_documented'
                );
            }
            if ($expectedVersion !== (int)$alert['version']) {
                throw new HogcareCaseAlertException(
                    'Die Meldung wurde inzwischen geändert. Bitte neu laden.', 409, 'alert_changed'
                );
            }
            if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $db->prepare(
                    'INSERT INTO case_alert_reads
                        (tenant_id, alert_id, membership_id, read_version)
                     VALUES (?, ?, ?, ?)
                     ON CONFLICT(tenant_id, alert_id, membership_id)
                     DO UPDATE SET read_version = excluded.read_version,
                                   read_at = CURRENT_TIMESTAMP'
                )->execute([$tenantId, $alertId, (int)$membership['id'], $expectedVersion]);
            } else {
                $db->prepare(
                    'INSERT INTO case_alert_reads
                        (tenant_id, alert_id, membership_id, read_version)
                     VALUES (?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE read_version = VALUES(read_version),
                                             read_at = CURRENT_TIMESTAMP'
                )->execute([$tenantId, $alertId, (int)$membership['id'], $expectedVersion]);
            }
        } else {
            $db->prepare(
                'DELETE FROM case_alert_reads
                 WHERE tenant_id = ? AND alert_id = ? AND membership_id = ?'
            )->execute([$tenantId, $alertId, (int)$membership['id']]);
        }
        $row = hogcare_case_alert_fetch($db, $tenantId, $alertId, (int)$membership['id']);
        $db->commit();
        return ['alert' => hogcare_case_alert_dto($row)];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

/**
 * Fuer alle als gelesen markieren (#255): nur Stationsleitung
 * oder Admin, nur Meldungen ohne Entscheidungsbedarf. Wirkt auf
 * jeden Betrachter (read_all_version), persoenlicher Stand
 * bleibt daneben bestehen; Bearbeiten (Version + 1) macht die
 * Meldung wieder fuer alle ungelesen. Sichtbar, aber ohne
 * Leitungsrolle = 403, nicht sichtbar/Labor/Cross-Tenant = 404.
 */
function hogcare_case_alert_mark_read_for_all(
    PDO $db, int $tenantId, array $membership, int $alertId,
    mixed $expectedVersion
): array {
    if (!is_int($expectedVersion) || $expectedVersion < 1) {
        throw new HogcareCaseAlertException('Ungültige Anfrage.', 422, 'alert_invalid');
    }
    if (!hogcare_case_alert_has_read_all_columns($db)) {
        throw new HogcareCaseAlertException(
            'Der Gelesen-Stand ist noch nicht verfügbar. Bitte später erneut versuchen.',
            409, 'alert_read_unavailable'
        );
    }
    $db->beginTransaction();
    try {
        $actor = hogcare_write_actor($db, $tenantId, (int)$membership['id'], (int)$membership['userId']);
        if ($actor === null) {
            throw new HogcareCaseAlertException('Meldung nicht gefunden.', 404, 'alert_not_found');
        }
        $stmt = $db->prepare(
            'SELECT * FROM case_alerts WHERE tenant_id = ? AND id = ? LIMIT 1'
            . hogcare_case_assignment_lock($db)
        );
        $stmt->execute([$tenantId, $alertId]);
        $alert = $stmt->fetch(PDO::FETCH_ASSOC);
        $roles = $actor['roles'];
        $visible = $alert && (hogcare_case_alert_is_staff($roles)
            || (array_intersect($roles, HOGCARE_CASE_ALERT_CARER_ROLES) !== []
                && (int)$alert['reporter_membership_id'] === (int)$membership['id']));
        if (!$visible) {
            throw new HogcareCaseAlertException('Meldung nicht gefunden.', 404, 'alert_not_found');
        }
        if (array_intersect($roles, ['admin', 'stationsleitung']) === []) {
            throw new HogcareCaseAlertException(
                'Nur Admin oder Stationsleitung können Meldungen für alle als gelesen markieren.',
                403, 'alert_read_all_forbidden'
            );
        }
        if (hogcare_case_alert_decision_needed($alert)) {
            throw new HogcareCaseAlertException(
                'Für diese Meldung ist eine Entscheidung nötig. Sie kann nicht als gelesen markiert werden.',
                409, 'alert_decision_needed'
            );
        }
        if ((string)$alert['status'] !== 'dokumentiert') {
            throw new HogcareCaseAlertException(
                'Nur dokumentierte Meldungen ohne Entscheidung können als gelesen markiert werden.',
                409, 'alert_not_documented'
            );
        }
        if ($expectedVersion !== (int)$alert['version']) {
            throw new HogcareCaseAlertException(
                'Die Meldung wurde inzwischen geändert. Bitte neu laden.', 409, 'alert_changed'
            );
        }
        $db->prepare(
            'UPDATE case_alerts SET read_all_version = ?,
                 read_all_by_membership_id = ?,
                 read_all_at = CURRENT_TIMESTAMP
             WHERE tenant_id = ? AND id = ?'
        )->execute([$expectedVersion, (int)$membership['id'], $tenantId, $alertId]);
        $row = hogcare_case_alert_fetch($db, $tenantId, $alertId, (int)$membership['id']);
        $db->commit();
        return ['alert' => hogcare_case_alert_dto($row)];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}
