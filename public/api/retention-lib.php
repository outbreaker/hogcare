<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/case-contacts-lib.php';

final class HogcareRetentionException extends RuntimeException {
    public function __construct(string $message, public readonly int $status) { parent::__construct($message); }
}

/** Loeschfaehig nach dem 1.1. des Jahres Abschlussjahr+Frist+1. */
function hogcare_retention_eligible_from(string $closedAt, int $years): string {
    $year = (int)substr($closedAt, 0, 4);
    return sprintf('%04d-01-02', $year + $years + 1);
}
function hogcare_retention_case_expired(array $case, int $years, string $today): bool {
    return ($case['status'] ?? '') === 'abgeschlossen' && !empty($case['closed_at'])
        && $today >= hogcare_retention_eligible_from((string)$case['closed_at'], $years);
}
function hogcare_retention_norm(?string $v): string {
    return mb_strtolower(trim((string)$v));
}
function hogcare_retention_phone(?string $v): string {
    return preg_replace('/\D+/', '', (string)$v) ?? '';
}
/** Starke Schluessel nur aus validierten, dedizierten Feldern.
 * finder_contact ist Freitext: nur eine vollstaendige E-Mail zaehlt,
 * Ziffernfolgen daraus sind kein Telefonnachweis (Copilot #120). */
function hogcare_retention_keys(array $row, string $type = 'contact'): array {
    $keys = [];
    $finder = hogcare_retention_norm($row['finder_contact'] ?? null);
    if (filter_var($finder, FILTER_VALIDATE_EMAIL)) { $keys[] = $type . ':mail:' . $finder; }
    $email = hogcare_retention_norm($row['email'] ?? null);
    if (filter_var($email, FILTER_VALIDATE_EMAIL)) { $keys[] = $type . ':mail:' . $email; }
    foreach (['phone', 'mobile'] as $f) {
        $raw = trim((string)($row[$f] ?? ''));
        $digits = hogcare_retention_phone($raw);
        if (preg_match('/^\+?[0-9][0-9 ()\/-]*$/', $raw) && strlen($digits) >= 6 && strlen($digits) <= 15) {
            $keys[] = $type . ':tel:' . $digits;
        }
    }
    return array_values(array_unique($keys));
}
/** Personen-Knoten je Datensatz: Finder und Kontaktperson sind
 * getrennte Identitaeten und duerfen nie unioniert werden.
 * Bereits anonymisierte Finder (Migration 029) sind kein Knoten mehr:
 * ihre Platzhalter sind keine Personendaten und duerfen weder als
 * mehrdeutige Gruppe zaehlen noch erneut verarbeitet werden. */
function hogcare_retention_nodes(array $case): array {
    $nodes = [];
    $finder = ['finder_name' => $case['finder_name'] ?? null, 'finder_contact' => $case['finder_contact'] ?? null,
        'find_location' => $case['find_location'] ?? null, 'delivered_by' => $case['delivered_by'] ?? null];
    if (empty($case['finder_anonymized_at'])
        && array_filter($finder, static fn($v) => hogcare_retention_norm($v) !== '')) {
        $nodes[] = ['type' => 'finder', 'case' => $case,
            'keys' => hogcare_retention_keys(['finder_contact' => $finder['finder_contact']], 'finder')];
    }
    $contact = [];
    foreach (['name','street','postal_code','city','phone','mobile','email','relationship','note'] as $f) { $contact[$f] = $case[$f] ?? null; }
    if (array_filter($contact, static fn($v) => hogcare_retention_norm($v) !== '')) {
        $nodes[] = ['type' => 'contact', 'case' => $case, 'keys' => hogcare_retention_keys($contact)];
    }
    // Strukturierte Kontakt-/Ueberbringer-Angaben (#159) sind eigene
    // Identitaeten mit eigenem Schluessel-Namespace: sie duerfen
    // weder mit Finder noch Kontaktperson unioniert werden, aber
    // auch nicht ungeloescht zurueckbleiben, wenn der Finder-Knoten
    // mehrdeutig ist. Starke Schluessel wie Kontaktperson.
    foreach (['finder_contact' => 'fc', 'delivered_by' => 'dbp'] as $type => $alias) {
        $person = [];
        foreach (['name','street','postal_code','city','phone','mobile','email','relationship','note'] as $f) {
            $person[$f] = $case[$alias . '_' . $f] ?? null;
        }
        if (array_filter($person, static fn($v) => hogcare_retention_norm($v) !== '')) {
            $nodes[] = ['type' => $type, 'case' => $case,
                'keys' => hogcare_retention_keys($person, $type)];
        }
    }
    return $nodes;
}

function hogcare_retention_actor(PDO $db, int $userId, int $tenantId): array {
    $stmt = $db->prepare('SELECT id FROM tenant_memberships WHERE tenant_id = ? AND user_id = ?
        AND is_active = 1 AND offboarded_at IS NULL AND offboard_label IS NULL');
    $stmt->execute([$tenantId, $userId]);
    $id = $stmt->fetchColumn();
    if ($id === false) { throw new HogcareRetentionException('Verein nicht gefunden.', 404); }
    $roles = hogcare_membership_roles($db, (int)$id);
    $can = false;
    foreach ($roles as $role) { $can = $can || hogcare_role_can($role, 'privacy.retention'); }
    if (!$can) { throw new HogcareRetentionException('Dafür fehlt die Berechtigung.', 403); }
    return ['userId' => $userId, 'tenantId' => $tenantId, 'membershipId' => (int)$id, 'roles' => $roles];
}

/** Echte Loeschung ist tenantbezogen explizit zu aktivieren
 * (tenant_retention_settings.deletion_enabled, Migration 029/030).
 * Fehlende Zeile/0 = aus: neue und echte Vereine sind standardmaessig
 * nicht aktiviert, nur explizit aktivierte (Demo e.V.) duerfen
 * loeschen. false blendet den Button aus und blockiert die Aktion. */
function hogcare_retention_deletion_enabled(PDO $db, int $tenantId): bool {
    $stmt = $db->prepare(
        'SELECT deletion_enabled FROM tenant_retention_settings WHERE tenant_id = ?');
    $stmt->execute([$tenantId]);
    return (int)$stmt->fetchColumn() === 1;
}

function hogcare_retention_years(PDO $db, int $tenantId): int {
    // Kein stiller Default bei Schema-/Verbindungsfehlern: nur eine
    // fehlende Zeile bedeutet Default 2 (Copilot #120). Eine Zeile,
    // die nur die tenantbezogene Aktivierung (deletion_enabled) setzt,
    // darf die Frist nicht auf 0 zuruecksetzen: NULL heisst ebenfalls
    // Default 2 (Produktion: NOT NULL DEFAULT 2, Migration 023).
    $stmt = $db->prepare('SELECT retention_years FROM tenant_retention_settings WHERE tenant_id = ?');
    $stmt->execute([$tenantId]);
    $v = $stmt->fetchColumn();
    return ($v === false || $v === null) ? 2 : max(0, min(30, (int)$v));
}

function hogcare_retention_update(PDO $db, array $actor, mixed $years): array {
    if (!is_int($years) || $years < 0 || $years > 30) {
        throw new HogcareRetentionException('Frist muss zwischen 0 und 30 Jahren liegen.', 422);
    }
    $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
    $sql = $driver === 'mysql'
        ? 'INSERT INTO tenant_retention_settings (tenant_id, retention_years, updated_by_membership_id)
           VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE retention_years = VALUES(retention_years),
           updated_by_membership_id = VALUES(updated_by_membership_id)'
        : 'INSERT INTO tenant_retention_settings (tenant_id, retention_years, updated_by_membership_id)
           VALUES (?, ?, ?) ON CONFLICT(tenant_id) DO UPDATE SET retention_years = excluded.retention_years,
           updated_by_membership_id = excluded.updated_by_membership_id';
    $db->beginTransaction();
    try {
        // Berechtigung unter Sperren frisch pruefen, nicht aus dem
        // frueheren Snapshot (Copilot #120).
        $fresh = hogcare_write_actor($db, (int)$actor['tenantId'], (int)$actor['membershipId'], (int)$actor['userId']);
        $can = false;
        foreach (($fresh['roles'] ?? []) as $role) { $can = $can || hogcare_role_can($role, 'privacy.retention'); }
        if ($fresh === null || !$can) { throw new HogcareRetentionException('Dafür fehlt die Berechtigung.', 403); }
        $previous = hogcare_retention_years($db, (int)$actor['tenantId']);
        $db->prepare($sql)->execute([$actor['tenantId'], $years, $actor['membershipId']]);
        hogcare_audit_log($db, $actor['tenantId'], $actor['userId'], 'privacy.retention.updated',
            'tenant', $actor['tenantId'], ['retention_years' => $years, 'previous_retention_years' => $previous]);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) { $db->rollBack(); } throw $e; }
    return hogcare_retention_dry_run($db, $actor);
}

/** Alle Akten des Vereins mit Finder-/Kontaktzeilen, ohne PII-Ausgabe
 * nach aussen: die Zeilen dienen nur Gruppierung und Loeschung. */
function hogcare_retention_load_cases(PDO $db, int $tenantId): array {
    // Strukturierte Personen (#159) nur joinen, wenn Migration 033
    // gelaufen ist; sonst bleibt der bisherige Bestand massgeblich.
    $personColumns = '';
    $personJoins = '';
    $personWhere = '';
    if (hogcare_case_person_table_exists($db)) {
        foreach (['fc' => 'finder_contact', 'dbp' => 'delivered_by'] as $alias => $role) {
            foreach (['name','street','postal_code','city','phone','mobile','email','relationship','note'] as $column) {
                $personColumns .= ', ' . $alias . '.' . $column . ' AS ' . $alias . '_' . $column;
            }
            $personJoins .= ' LEFT JOIN case_person_details ' . $alias
                . ' ON ' . $alias . '.tenant_id = c.tenant_id AND ' . $alias . '.case_id = c.id'
                . " AND " . $alias . ".person_role = '" . $role . "'";
            $personWhere .= ' OR ' . $alias . '.case_id IS NOT NULL';
        }
    }
    $stmt = $db->prepare(
        'SELECT c.id, c.case_number, c.status, c.closed_at,
                f.finder_name, f.finder_contact, f.find_location, f.delivered_by,
                f.anonymized_at AS finder_anonymized_at,
                k.name, k.street, k.postal_code, k.city, k.phone, k.mobile, k.email, k.relationship, k.note'
                . $personColumns . '
         FROM cases c
         LEFT JOIN case_finder_details f ON f.tenant_id = c.tenant_id AND f.case_id = c.id
         LEFT JOIN case_contact_details k ON k.tenant_id = c.tenant_id AND k.case_id = c.id'
         . $personJoins . '
         WHERE c.tenant_id = ? AND (f.case_id IS NOT NULL OR k.case_id IS NOT NULL' . $personWhere . ')
         ORDER BY c.id');
    $stmt->execute([$tenantId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Aktenuebergreifende Gruppen (PR #120): starke Schluessel unionieren
 * nur innerhalb Finder bzw. Kontakt. Loeschfaehig ist eine Gruppe nur,
 * wenn jeder Knoten einen starken Schluessel hat, alle verknuepften
 * Akten abgeschlossen sind und jede Frist ueberschritten ist.
 * Ausnahme strukturierte Kontakt-/Ueberbringer-Zeilen (#159): Eine
 * einzelne Zeile ohne starken Schluessel hat keine aktenuebergreifende
 * Identitaet, die geschuetzt werden muesste; ist ihre Akte abgelaufen,
 * ist sie unabhaengig von der Finder-Gruppe loeschfaehig (Copilot
 * #175), damit sie nicht allein wegen einer blockierten Finder-Gruppe
 * ungeloescht zurueckbleibt.
 */
function hogcare_retention_groups(array $cases, int $years, string $today): array {
    $nodes = [];
    foreach ($cases as $case) { foreach (hogcare_retention_nodes($case) as $node) { $nodes[] = $node; } }
    $parent = [];
    $find = function (int $x) use (&$parent, &$find): int {
        return $parent[$x] === $x ? $x : ($parent[$x] = $find($parent[$x]));
    };
    foreach ($nodes as $i => $_) { $parent[$i] = $i; }
    $seen = [];
    foreach ($nodes as $i => $node) {
        foreach ($node['keys'] as $key) {
            if (isset($seen[$key])) { $parent[$find($i)] = $find($seen[$key]); }
            else { $seen[$key] = $i; }
        }
    }
    $grouped = [];
    foreach ($nodes as $i => $node) { $grouped[$find($i)][] = $node; }
    $groups = [];
    foreach ($grouped as $groupNodes) {
        // Jeder Knoten ohne starken Schluessel (Name-, Adress- oder
        // Notiz-only) bleibt manuell/mehrdeutig, nie loeschfaehig.
        $ambiguous = false;
        foreach ($groupNodes as $node) { if ($node['keys'] === []) { $ambiguous = true; break; } }
        $byCase = [];
        foreach ($groupNodes as $node) { $byCase[(int)$node['case']['id']] = $node['case']; }
        $groupCases = array_values($byCase);
        $open = false; $expired = true;
        foreach ($groupCases as $case) {
            if (($case['status'] ?? '') !== 'abgeschlossen') { $open = true; }
            if (!hogcare_retention_case_expired($case, $years, $today)) { $expired = false; }
        }
        // Strukturierte Personen-Zeile ohne starken Schluessel ist
        // immer eine Einzelgruppe (ohne Schluessel keine Union) und
        // gehoert nur zu ihrer Akte: abgelaufen = loeschfaehig, auch
        // wenn die Finder-Gruppe derselben Akte blockiert ist.
        $personWithoutStrongKey = $ambiguous && count($groupNodes) === 1
            && ($groupNodes[0]['type'] === 'finder_contact'
                || $groupNodes[0]['type'] === 'delivered_by');
        $groups[] = [
            'type' => $groupNodes[0]['type'],
            'nodes' => $groupNodes,
            'cases' => $groupCases,
            'ambiguous' => $ambiguous,
            'open' => $open,
            'expired' => $expired,
            'eligible' => !$open && $expired && (!$ambiguous || $personWithoutStrongKey),
        ];
    }
    return $groups;
}

/**
 * Dry-Run ohne PII: zeigt nur Fallnummern und Zaehlwerte der Gruppen.
 * Diese Antwort loescht nichts; die echte Loeschung ist
 * hogcare_retention_delete_eligible().
 */
function hogcare_retention_dry_run(PDO $db, array $actor, ?string $today = null): array {
    $tenantId = (int)$actor['tenantId'];
    $years = hogcare_retention_years($db, $tenantId);
    $today ??= (new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin')))->format('Y-m-d');
    $cases = hogcare_retention_load_cases($db, $tenantId);
    $groups = hogcare_retention_groups($cases, $years, $today);
    $eligible = []; $blockedOpen = 0; $blockedFrist = 0; $ambiguousName = 0; $blockedAmbiguous = 0;
    foreach ($groups as $group) {
        if ($group['ambiguous']) { $ambiguousName++; }
        if ($group['eligible']) {
            $eligible[] = ['type' => $group['type'],
                'caseNumbers' => array_map(static fn($c) => (string)$c['case_number'], $group['cases']),
                'caseCount' => count($group['cases'])];
        } elseif ($group['open']) { $blockedOpen++; }
        elseif ($group['expired'] && $group['ambiguous']) { $blockedAmbiguous++; }
        else { $blockedFrist++; }
    }
    return [
        'retentionYears' => $years,
        'dryRun' => true,
        'deletionEnabled' => hogcare_retention_deletion_enabled($db, $tenantId),
        'groupCount' => count($groups),
        'caseCount' => count($cases),
        'eligibleGroupCount' => count($eligible),
        'eligibleCaseCount' => array_sum(array_column($eligible, 'caseCount')),
        'blockedOpenGroupCount' => $blockedOpen,
        'blockedRetentionGroupCount' => $blockedFrist,
        'ambiguousNameGroupCount' => $ambiguousName,
        'blockedAmbiguousGroupCount' => $blockedAmbiguous,
        'eligibleKnownContactCount' => hogcare_retention_orphan_known_count($db,$tenantId,$years,$today),
        'eligible' => $eligible,
    ];
}

/**
 * Echte Loeschung/Anonymisierung nur der loeschfaehigen Gruppen
 * (Issue #38, Rest-Slice auf PR #120). Alles in einer Transaktion:
 * Vereins-Sperre ueber hogcare_write_actor (serialisiert mit allen
 * Schreibpfaden wie Aufnahme, Abschluss und Kontaktpflege), Rechte
 * frisch geprueft, betroffene Zeilen FOR UPDATE, Gruppen danach unter
 * Sperre neu berechnet. Schlaegt ein Schritt fehl, bleibt alles
 * unveraendert (keine Teiländerung). Idempotent: ein zweiter Lauf
 * findet keine loeschfaehige Gruppe mehr und aendert nichts.
 *
 * Kontakt-Gruppen: Kontaktzeile wird echt geloescht, der Tombstone
 * (contact_payload_state -> 2, auch aus 0 bei manuell/Seed angelegten
 * Kontakten ohne Aufnahme-Payload) verhindert, dass ein
 * Aufnahme-Replay oder Demo-Seed die Daten wieder anlegt.
 * Finder-Gruppen: Die Finder-Zeile bleibt als anonymisierte Huelle
 * (Name/Fundort NOT NULL, Akte laedt Kontakt nur mit Finder-Zeile);
 * Name/Fundort werden Platzhalter, Kontakt/Ueberbringer NULL,
 * anonymized_at (Migration 029) markiert die Anonymisierung.
 * Fallakte, Verlauf und Audit-Historie bleiben bestehen; das Audit
 * dieser Aktion enthaelt nur Zaehlwerte/Codes, keine Personendaten.
 */
function hogcare_retention_orphan_known_ids(PDO $db,int $tenantId,int $years,string $today): array {
 // Vor Migration 037 gibt es weder Tabelle noch Spalte: dann ist
 // nichts verwaist. Existiert die Spalte, muss die Tabelle da sein
 // (037 legt sie zuerst an); DB-Fehler danach sind echte Fehler und
 // brechen fail-closed ab statt still 0 Kontakte zu melden.
 if(!hogcare_known_contact_column_exists($db,'case_contact_details')) return [];
 $stmt=$db->prepare('SELECT id, created_at FROM known_contacts WHERE tenant_id=?'
  .' AND NOT EXISTS (SELECT 1 FROM case_contact_details c WHERE c.tenant_id=known_contacts.tenant_id AND c.known_contact_id=known_contacts.id)'
  .(hogcare_known_contact_column_exists($db,'case_person_details')?' AND NOT EXISTS (SELECT 1 FROM case_person_details p WHERE p.tenant_id=known_contacts.tenant_id AND p.known_contact_id=known_contacts.id)':''));
 $stmt->execute([$tenantId]);
 // Dieselbe Frist wie Fallgruppen: erst nach Ablauf der
 // konfigurierten Jahre (eligible-from), nicht schon am Folgetag.
 $ids=[];
 foreach($stmt->fetchAll(PDO::FETCH_ASSOC) as $row){
  $created=substr((string)($row['created_at']??''),0,10);
  if($created!=='' && $today>=hogcare_retention_eligible_from($created,$years)) $ids[]=(int)$row['id'];
 }
 return $ids;
}
function hogcare_retention_known_contacts_table_exists(PDO $db): bool {
 if($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')
  return (int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='known_contacts'")->fetchColumn()>0;
 $st=$db->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
 $st->execute(['known_contacts']); return (int)$st->fetchColumn()>0;
}
function hogcare_retention_orphan_known_count(PDO $db,int $tenantId,int $years,string $today): int {
 return count(hogcare_retention_orphan_known_ids($db,$tenantId,$years,$today));
}
function hogcare_retention_delete_eligible(PDO $db, array $actor, ?string $today = null): array {
    $tenantId = (int)$actor['tenantId'];
    $today ??= (new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin')))->format('Y-m-d');
    $db->beginTransaction();
    try {
        $fresh = hogcare_write_actor($db, $tenantId, (int)$actor['membershipId'], (int)$actor['userId']);
        $can = false;
        foreach (($fresh['roles'] ?? []) as $role) { $can = $can || hogcare_role_can($role, 'privacy.retention'); }
        if ($fresh === null || !$can) { throw new HogcareRetentionException('Dafür fehlt die Berechtigung.', 403); }
        // Aktivierung tenantbezogen und unter Vereins-Sperre frisch
        // pruefen: nicht aktivierte Vereine loeschen nie (409).
        if (!hogcare_retention_deletion_enabled($db, $tenantId)) {
            throw new HogcareRetentionException('Löschung ist für diesen Verein nicht aktiviert.', 409);
        }
        $years = hogcare_retention_years($db, $tenantId);
        // Unvollstaendiges Deployment (Spalte da, Tabelle fehlt) vor
        // jeder Mutation fail-closed abbrechen, statt Gruppen zu
        // committen und danach in der Dry-Run-Zusammenfassung an der
        // fehlenden Tabelle mit 500 zu scheitern.
        if (hogcare_known_contact_column_exists($db, 'case_contact_details')
            && !hogcare_retention_known_contacts_table_exists($db)) {
            throw new HogcareRetentionException('Aufbewahrung konnte nicht verarbeitet werden.', 500);
        }
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            // Sperrreihenfolge wie alle Schreibpfade: Verein (oben),
            // dann Akten, Finder- und Kontaktzeilen je aufsteigend.
            foreach ([
                'SELECT c.id FROM cases c WHERE c.tenant_id = ?
                   AND (EXISTS (SELECT 1 FROM case_finder_details f
                                 WHERE f.tenant_id = c.tenant_id AND f.case_id = c.id)
                     OR EXISTS (SELECT 1 FROM case_contact_details k
                                 WHERE k.tenant_id = c.tenant_id AND k.case_id = c.id))
                   ORDER BY c.id FOR UPDATE',
                'SELECT case_id FROM case_finder_details WHERE tenant_id = ? ORDER BY case_id FOR UPDATE',
                'SELECT case_id FROM case_contact_details WHERE tenant_id = ? ORDER BY case_id FOR UPDATE',
            ] as $lockSql) {
                $lockStmt = $db->prepare($lockSql);
                $lockStmt->execute([$tenantId]);
                $lockStmt->fetchAll(PDO::FETCH_COLUMN);
            }
        }
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            && hogcare_case_person_table_exists($db)) {
            $lockStmt = $db->prepare(
                'SELECT case_id FROM case_person_details WHERE tenant_id = ? ORDER BY case_id, person_role FOR UPDATE');
            $lockStmt->execute([$tenantId]);
            $lockStmt->fetchAll(PDO::FETCH_COLUMN);
        }
        $cases = hogcare_retention_load_cases($db, $tenantId);
        $groups = hogcare_retention_groups($cases, $years, $today);
        // anonymized_at ist DATETIME = Berliner Wandzeit; CURRENT_TIMESTAMP
        // waere in der UTC-MySQL-Session 1-2 Stunden zu frueh.
        $anonymizedAt = hogcare_berlin_wall_time();
        $finderGroups = 0; $contactGroups = 0;
        $finderContactGroups = 0; $deliveredByGroups = 0;
        $finderCases = []; $contactCases = []; $personCases = [];
        $deletedPersons = [];
        // Personen-Gruppen je Akte/Rolle: Eigene loeschfaehige Gruppen
        // (inkl. abgelaufener Zeilen ohne starken Schluessel) werden
        // unten unabhaengig von der Finder-Gruppe geloescht. Die
        // Finder-Anonymisierung darf eine strukturierte Zeile nur
        // mitloeschen, wenn deren eigene Gruppe loeschfaehig ist oder
        // gar keinen starken Schluessel hat (dann keine
        // aktenuebergreifende Identitaet, die Zeile gehoert nur zu
        // dieser abgelaufenen Akte). Eine
        // Gruppe mit starkem Schluessel, die durch eine offene oder
        // noch nicht abgelaufene Zweitakte blockiert ist, bleibt
        // erhalten - wie Kontaktgruppen im selben Modell; der
        // Finder selbst wird trotzdem anonymisiert (getrennte
        // Identitaeten blockieren einander nicht).
        $personGroupState = [];
        foreach ($groups as $group) {
            if ($group['type'] !== 'finder_contact' && $group['type'] !== 'delivered_by') { continue; }
            foreach ($group['nodes'] as $node) {
                $personGroupState[(int)$node['case']['id'] . ':' . $group['type']] = [
                    'eligible' => $group['eligible'],
                    'ambiguous' => $group['ambiguous'],
                ];
            }
        }
        foreach ($groups as $group) {
            if (!$group['eligible']) { continue; }
            if ($group['type'] === 'finder') { $finderGroups++; }
            elseif ($group['type'] === 'finder_contact') { $finderContactGroups++; }
            elseif ($group['type'] === 'delivered_by') { $deliveredByGroups++; }
            else { $contactGroups++; }
            foreach ($group['cases'] as $case) {
                $caseId = (int)$case['id'];
                if ($group['type'] === 'finder') {
                    $stmt = $db->prepare(
                        "UPDATE case_finder_details
                         SET finder_name = 'Anonymisiert', find_location = 'Anonymisiert',
                             finder_contact = NULL, delivered_by = NULL,
                             anonymized_at = ?
                         WHERE tenant_id = ? AND case_id = ? AND anonymized_at IS NULL");
                    $stmt->execute([$anonymizedAt, $tenantId, $caseId]);
                    if ($stmt->rowCount() !== 1) {
                        throw new HogcareRetentionException('Aufbewahrung konnte nicht verarbeitet werden.', 500);
                    }
                    $finderCases[$caseId] = true;
                    // Strukturierte Kontakt-/Ueberbringer-Zeilen dieser
                    // Akte mitloeschen, aber nur nach deren eigener
                    // Gruppenlage (siehe $personGroupState oben):
                    // blockierte starke Gruppen bleiben erhalten.
                    if (hogcare_case_person_table_exists($db)) {
                        foreach (HOGCARE_CASE_PERSON_ROLES as $role) {
                            $personKey = $caseId . ':' . $role;
                            if (isset($deletedPersons[$personKey])) { continue; }
                            $state = $personGroupState[$personKey] ?? null;
                            if ($state !== null && !$state['eligible'] && !$state['ambiguous']) {
                                continue;
                            }
                            $del = $db->prepare(
                                'DELETE FROM case_person_details
                                 WHERE tenant_id = ? AND case_id = ? AND person_role = ?');
                            $del->execute([$tenantId, $caseId, $role]);
                            if ($del->rowCount() > 0) {
                                $deletedPersons[$personKey] = true;
                                $personCases[$caseId] = true;
                            }
                        }
                    }
                } elseif ($group['type'] === 'finder_contact' || $group['type'] === 'delivered_by') {
                    $personKey = $caseId . ':' . $group['type'];
                    if (!isset($deletedPersons[$personKey])) {
                        $stmt = $db->prepare(
                            'DELETE FROM case_person_details
                             WHERE tenant_id = ? AND case_id = ? AND person_role = ?');
                        $stmt->execute([$tenantId, $caseId, $group['type']]);
                        if ($stmt->rowCount() !== 1) {
                            throw new HogcareRetentionException('Aufbewahrung konnte nicht verarbeitet werden.', 500);
                        }
                        $deletedPersons[$personKey] = true;
                    }
                    $personCases[$caseId] = true;
                } else {
                    $stmt = $db->prepare(
                        'DELETE FROM case_contact_details WHERE tenant_id = ? AND case_id = ?');
                    $stmt->execute([$tenantId, $caseId]);
                    if ($stmt->rowCount() !== 1) {
                        throw new HogcareRetentionException('Aufbewahrung konnte nicht verarbeitet werden.', 500);
                    }
                    $db->prepare(
                        'UPDATE cases SET contact_payload_state = 2
                         WHERE tenant_id = ? AND id = ?'
                    )->execute([$tenantId, $caseId]);
                    $contactCases[$caseId] = true;
                }
            }
        }
        // Bekannte Kontakte (#177): nur loeschen, wenn kein Fall-Snapshot
        // mehr referenziert (verwaist oder alle Bezuege oben geloescht).
        // Kontakte mit aufbewahrungspflichtigen Faellen bleiben.
        $knownDeleted = 0;
        $knownExists = hogcare_retention_known_contacts_table_exists($db);
        if ($knownExists && hogcare_known_contact_column_exists($db,'case_contact_details')) {
            $personRef = hogcare_known_contact_column_exists($db,'case_person_details')
                ? ' AND NOT EXISTS (SELECT 1 FROM case_person_details p WHERE p.tenant_id=known_contacts.tenant_id AND p.known_contact_id=known_contacts.id)' : '';
            $orphanIds=hogcare_retention_orphan_known_ids($db,$tenantId,$years,$today);
            if($orphanIds!==[]){
             $marks=implode(',',array_fill(0,count($orphanIds),'?'));
             $del=$db->prepare("DELETE FROM known_contacts WHERE tenant_id=? AND id IN ($marks)"
                .' AND NOT EXISTS (SELECT 1 FROM case_contact_details c WHERE c.tenant_id=known_contacts.tenant_id AND c.known_contact_id=known_contacts.id)'
                .$personRef);
             $del->execute([$tenantId,...$orphanIds]); $knownDeleted=$del->rowCount();
            }
        }
        $groupCount = $finderGroups + $contactGroups + $finderContactGroups + $deliveredByGroups;
        $caseIds = $finderCases + $contactCases + $personCases;
        if ($groupCount > 0 || $knownDeleted > 0) {
            hogcare_audit_log($db, $tenantId, (int)$actor['userId'], 'privacy.retention.deleted',
                'tenant', $tenantId, [
                    'group_count' => $groupCount,
                    'case_count' => count($caseIds),
                    'finder_group_count' => $finderGroups,
                    'contact_group_count' => $contactGroups,
                    'finder_case_count' => count($finderCases),
                    'contact_case_count' => count($contactCases),
                    'finder_contact_group_count' => $finderContactGroups,
                    'delivered_by_group_count' => $deliveredByGroups,
                    'person_case_count' => count($personCases),
                    'known_contact_count' => $knownDeleted,
                    'retention_years' => $years,
                ]);
        }
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) { $db->rollBack(); } throw $e; }
    return [
        'deletedGroupCount' => $groupCount,
        'deletedCaseCount' => count($caseIds),
        'finderGroupCount' => $finderGroups,
        'contactGroupCount' => $contactGroups,
        'finderCaseCount' => count($finderCases),
        'contactCaseCount' => count($contactCases),
        'finderContactGroupCount' => $finderContactGroups,
        'deliveredByGroupCount' => $deliveredByGroups,
        'personCaseCount' => count($personCases),
        'knownContactDeletedCount' => $knownDeleted,
        'summary' => hogcare_retention_dry_run($db, $actor, $today),
    ];
}
