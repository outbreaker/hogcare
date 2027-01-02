<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/case-contacts-lib.php';

/**
 * CSV-Export der Fälle eines Vereins (Issue #40, nur CSV-Slice).
 *
 * Rechte: Export nur mit `export.run` (Stationsleitung, Admin via `*`),
 * serverseitig geprüft. Labor und alle anderen Rollen ohne dieses Recht
 * erhalten 403, eine fehlende Mitgliedschaft im Verein antwortet mit 404
 * (Cross-Tenant verrät keine Existenz). Finder-Spalten gibt es nur auf
 * ausdrücklichen Wunsch (`includeFinder`) und nur mit `finder.view`;
 * ohne diese Bedingung wird `case_finder_details` gar nicht erst
 * gejoint, der Standard-Export enthält keine Finder-PII.
 *
 * Jeder erfolgreiche Export schreibt einen Audit-Eintrag (nur
 * Allowlist-Metadaten, keine PII). Schlägt der Audit-Eintrag fehl,
 * wird nichts ausgeliefert (fail closed).
 */

final class HogcareExportException extends RuntimeException {
    public function __construct(string $message, public readonly int $status) { parent::__construct($message); }
}

/** Obergrenze je Export; darüber bricht der Export mit 422 ab (Aufrufer grenzt den Zeitraum ein), statt still zu kürzen. */
const HOGCARE_EXPORT_MAX_ROWS = 10000;

function hogcare_export_actor(PDO $db, int $userId, int $tenantId, bool $includeFinder = false): array {
    $stmt = $db->prepare('SELECT m.id FROM tenant_memberships m
        JOIN users u ON u.id = m.user_id
        WHERE m.tenant_id = ? AND m.user_id = ?
        AND m.is_active = 1 AND m.offboarded_at IS NULL AND m.offboard_label IS NULL
        AND u.is_active = 1');
    $stmt->execute([$tenantId, $userId]);
    $id = $stmt->fetchColumn();
    if ($id === false) { throw new HogcareExportException('Verein nicht gefunden.', 404); }
    $roles = hogcare_membership_roles($db, (int)$id);
    $canExport = false;
    $canFinder = false;
    foreach ($roles as $role) {
        $canExport = $canExport || hogcare_role_can($role, 'export.run');
    }
    $canFinder = hogcare_membership_roles_can($roles, 'finder.view');
    if (!$canExport) { throw new HogcareExportException('Dafür fehlt die Berechtigung.', 403); }
    if ($includeFinder && !$canFinder) { throw new HogcareExportException('Dafür fehlt die Berechtigung.', 403); }
    return [
        'userId' => $userId, 'tenantId' => $tenantId, 'membershipId' => (int)$id,
        'roles' => $roles, 'canExport' => $canExport, 'canFinder' => $canFinder,
    ];
}

/** Europe/Berlin-Datum (YYYY-MM-DD) strikt prüfen; leer bedeutet kein Filter. */
function hogcare_export_date(mixed $value): ?string {
    if ($value === null || $value === '') { return null; }
    if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)
        || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        throw new HogcareExportException('Zeitraum ist ungültig.', 422);
    }
    return $value;
}

/**
 * CSV-Injection neutralisieren: Textzellen, die nach optionalen
 * führenden Leerzeichen/Tabs mit einem Formel-Präfix (= + - @ | %)
 * oder mit Tab/CR beginnen, bekommen ein führendes Apostroph, damit
 * Tabellenkalkulationen sie nicht als Formel ausführen. Echte Zahlen
 * (int/float) bleiben unverändert.
 */
function hogcare_export_cell(mixed $value): string {
    if ($value === null) { return ''; }
    if (is_int($value) || is_float($value)) { return (string)$value; }
    $text = (string)$value;
    if (preg_match('/^[\s\x{00A0}\x{FEFF}]*[=+\-@|%]/u', $text) || preg_match('/^[\t\r\n]/', $text)) {
        $text = "'" . $text;
    }
    return '"' . str_replace('"', '""', $text) . '"';
}

function hogcare_export_datetime(mixed $value): string {
    if ($value === null || $value === '') { return ''; }
    $text = (string)$value;
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/', $text, $m)) {
        return sprintf('%s.%s.%s %s:%s', $m[3], $m[2], $m[1], $m[4], $m[5]);
    }
    return $text;
}

/**
 * Baut den CSV-Export und auditiert ihn. Optionen: stationId (?int),
 * from/to (?string, Europe/Berlin-Daten, beide inklusiv, Filter auf die
 * lokale Aufnahme-Wandzeit `cases.intake_at`), includeFinder (bool).
 */
function hogcare_export_assert_fresh(PDO $db, array $actor, bool $includeFinder): void {
    $fresh = hogcare_write_actor($db, (int)$actor['tenantId'], (int)$actor['membershipId'], (int)$actor['userId']);
    $canExport = false;
    $canFinder = false;
    foreach (($fresh['roles'] ?? []) as $role) {
        $canExport = $canExport || hogcare_role_can($role, 'export.run');
    }
    $canFinder = hogcare_membership_roles_can($fresh['roles'] ?? [], 'finder.view');
    if ($fresh === null || !$canExport || ($includeFinder && !$canFinder)) {
        throw new HogcareExportException('Dafür fehlt die Berechtigung.', 403);
    }
}

function hogcare_export_cases_csv(PDO $db, array $actor, array $options = [], ?callable $deliver = null): array {
    $tenantId = (int)($actor['tenantId'] ?? 0);
    $includeFinder = (bool)($options['includeFinder'] ?? false);
    if (empty($actor['canExport'])) { throw new HogcareExportException('Dafür fehlt die Berechtigung.', 403); }
    if ($includeFinder && empty($actor['canFinder'])) {
        throw new HogcareExportException('Dafür fehlt die Berechtigung.', 403);
    }
    $from = hogcare_export_date($options['from'] ?? null);
    $to = hogcare_export_date($options['to'] ?? null);
    if ($from !== null && $to !== null && $from > $to) {
        throw new HogcareExportException('Zeitraum ist ungültig.', 422);
    }
    $stationId = $options['stationId'] ?? null;
    if ($stationId !== null) {
        if (!is_int($stationId) || $stationId < 1) {
            throw new HogcareExportException('Station ist ungültig.', 422);
        }
        $stmt = $db->prepare('SELECT id FROM stations WHERE tenant_id = ? AND id = ?');
        $stmt->execute([$tenantId, $stationId]);
        if ($stmt->fetchColumn() === false) {
            throw new HogcareExportException('Station nicht gefunden.', 404);
        }
    }

    // Strukturierte Kontakt-/Ueberbringer-Angaben (#159) nur im
    // Finder-Export (includeFinder + finder.view, oben geprueft)
    // und nur, wenn Migration 033 schon gelaufen ist; der
    // Standard-Export joint weder Finder- noch Personen-Tabelle.
    $personJoin = $includeFinder && hogcare_case_person_table_exists($db);
    $personColumns = '';
    $personJoins = '';
    if ($personJoin) {
        foreach (['fc' => 'finder_contact', 'dbp' => 'delivered_by'] as $alias => $role) {
            foreach (['name','street','postal_code','city','phone','mobile','email','relationship','note'] as $column) {
                $personColumns .= ', ' . $alias . '.' . $column . ' AS ' . $alias . '_' . $column;
            }
            $personJoins .= ' LEFT JOIN case_person_details ' . $alias
                . ' ON ' . $alias . '.tenant_id = c.tenant_id AND ' . $alias . '.case_id = c.id'
                . " AND " . $alias . ".person_role = '" . $role . "'";
        }
    }
    $finderColumns = $includeFinder
        ? ', f.finder_name, f.find_location, f.finder_contact, f.delivered_by' . $personColumns : '';
    $finderJoin = $includeFinder
        ? ' LEFT JOIN case_finder_details f ON f.tenant_id = c.tenant_id AND f.case_id = c.id' . $personJoins : '';
    $where = ['c.tenant_id = ?'];
    $params = [$tenantId];
    if ($stationId !== null) { $where[] = 'c.station_id = ?'; $params[] = $stationId; }
    if ($from !== null) { $where[] = 'c.intake_at >= ?'; $params[] = $from . ' 00:00:00'; }
    if ($to !== null) {
        // `to` ist inklusiv: bis exklusiv Folgetag 00:00 lokale Wandzeit.
        $next = (new DateTimeImmutable($to, new DateTimeZone('Europe/Berlin')))->modify('+1 day');
        $where[] = 'c.intake_at < ?';
        $params[] = $next->format('Y-m-d') . ' 00:00:00';
    }
    $sql = 'SELECT c.case_number, s.name AS station_name, c.intake_at, c.status,
                   c.closure_type, c.closed_at, c.intake_reason, c.weight_grams,
                   c.sex, c.age_class' . $finderColumns . '
            FROM cases c
            JOIN stations s ON s.tenant_id = c.tenant_id AND s.id = c.station_id'
        . $finderJoin
        . ' WHERE ' . implode(' AND ', $where)
        . ' ORDER BY c.intake_at, c.id LIMIT ' . (HOGCARE_EXPORT_MAX_ROWS + 1);
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) > HOGCARE_EXPORT_MAX_ROWS) {
        throw new HogcareExportException(
            'Export zu groß. Bitte den Zeitraum eingrenzen (höchstens '
            . HOGCARE_EXPORT_MAX_ROWS . ' Fälle je Export).', 422);
    }

    $closureLabels = [
        'auswilderung' => 'Auswilderung', 'euthanasie' => 'Euthanasie',
        'rueckgabe_finder' => 'Rückgabe an Finder', 'tod' => 'Tod',
        'tierarzt' => 'Übergabe an Tierarzt', 'verlegung' => 'Verlegung',
    ];
    $header = ['Fallnummer', 'Station', 'Aufnahme', 'Status', 'Abschlussart', 'Abschluss',
        'Aufnahmegrund', 'Gewicht (g)', 'Geschlecht', 'Altersklasse'];
    if ($includeFinder) { array_push($header, 'Finder', 'Fundort', 'Kontakt', 'Überbringer'); }
    // UTF-8-BOM für Excel, Semikolon als Trenner (deutsches Excel), CRLF.
    $csv = "\xEF\xBB\xBF" . implode(';', array_map('hogcare_export_cell', $header)) . "\r\n";
    foreach ($rows as $row) {
        $status = ($row['status'] ?? '') === 'abgeschlossen' ? 'Abgeschlossen' : 'Aktiv';
        $cells = [
            hogcare_export_cell($row['case_number'] ?? null),
            hogcare_export_cell($row['station_name'] ?? null),
            hogcare_export_cell(hogcare_export_datetime($row['intake_at'] ?? null)),
            hogcare_export_cell($status),
            hogcare_export_cell($closureLabels[$row['closure_type'] ?? ''] ?? ($row['closure_type'] ?? null)),
            hogcare_export_cell(hogcare_export_datetime($row['closed_at'] ?? null)),
            hogcare_export_cell($row['intake_reason'] ?? null),
            hogcare_export_cell($row['weight_grams'] === null ? null : (int)$row['weight_grams']),
            hogcare_export_cell($row['sex'] ?? null),
            hogcare_export_cell($row['age_class'] ?? null),
        ];
        if ($includeFinder) {
            $cells[] = hogcare_export_cell($row['finder_name'] ?? null);
            $cells[] = hogcare_export_cell($row['find_location'] ?? null);
            // Legacy-Freitext und strukturierte Zusammenfassung:
            // Die Aufnahme-Validierung verhindert beides gleichzeitig,
            // Bestands-/Migrationsdaten koennen aber beides tragen -
            // dann nichts still verwerfen, beide Werte exportieren.
            $personFromRow = static function (string $alias) use ($row): ?array {
                if (!array_key_exists($alias . '_name', $row)) { return null; }
                return [
                    'name' => $row[$alias . '_name'], 'street' => $row[$alias . '_street'],
                    'postalCode' => $row[$alias . '_postal_code'], 'city' => $row[$alias . '_city'],
                    'phone' => $row[$alias . '_phone'], 'mobile' => $row[$alias . '_mobile'],
                    'email' => $row[$alias . '_email'], 'relationship' => $row[$alias . '_relationship'],
                    'note' => $row[$alias . '_note'],
                ];
            };
            $combinePerson = static function (?string $legacy, ?string $summary): ?string {
                $legacy = trim((string)$legacy);
                if ($legacy === '') { return $summary; }
                if ($summary === null || $summary === '' || $summary === $legacy) { return $legacy; }
                return $legacy . ' | ' . $summary;
            };
            $cells[] = hogcare_export_cell($combinePerson($row['finder_contact'] ?? null,
                hogcare_case_person_summary($personFromRow('fc'))));
            $cells[] = hogcare_export_cell($combinePerson($row['delivered_by'] ?? null,
                hogcare_case_person_summary($personFromRow('dbp'))));
        }
        $csv .= implode(';', $cells) . "\r\n";
    }

    // Berechtigung unter Sperren frisch prüfen und den Export auditieren,
    // bevor irgendetwas ausgeliefert wird. Schlägt der Audit-Eintrag
    // fehl, fliegt die Ausnahme und es gibt keinen Export.
    $db->beginTransaction();
    try {
        hogcare_export_assert_fresh($db, $actor, $includeFinder);
        $auditMetadata = [
            'row_count' => count($rows),
            'status' => $includeFinder ? 'with_finder' : 'standard',
        ];
        if ($stationId !== null) { $auditMetadata['station_id'] = $stationId; }
        hogcare_audit_log($db, $tenantId, (int)$actor['userId'], 'export.cases_csv', 'tenant', $tenantId, $auditMetadata);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }

    // Auslieferung unter erneuten Sperren: Rollenentzug/Offboarding
    // serialisiert gegen dieselben Zeilen (write_actor-Sperren), kann
    // also nicht zwischen Fresh-Check und Ausgabe durchrutschen.
    // Audit ist bereits committet (fail closed vor Auslieferung).
    if ($deliver !== null) {
        $db->beginTransaction();
        try {
            hogcare_export_assert_fresh($db, $actor, $includeFinder);
            $deliver($csv);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) { $db->rollBack(); }
            throw $e;
        }
    }

    return ['csv' => $csv, 'rowCount' => count($rows), 'filename' => 'hogcare-faelle.csv'];
}
