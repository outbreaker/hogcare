<?php
declare(strict_types=1);
require_once __DIR__ . '/permissions-lib.php';

const HOGCARE_CASE_CONTACT_FIELDS = [
    'name' => ['name', 190, 'Name'],
    'street' => ['street', 190, 'Straße und Hausnummer'],
    'postalCode' => ['postal_code', 20, 'PLZ'],
    'city' => ['city', 120, 'Ort'],
    'phone' => ['phone', 64, 'Telefon'],
    'mobile' => ['mobile', 64, 'Mobiltelefon'],
    'email' => ['email', 190, 'E-Mail'],
    'relationship' => ['relationship', 100, 'Beziehung/Rolle'],
    'note' => ['note', 2000, 'Notiz'],
];

/** @return array{0: array<string,string>, 1: array<string,?string>} */
function hogcare_case_contact_validate(mixed $data, string $prefix = 'contact'): array {
    if (!is_array($data)) {
        return [[$prefix => 'Kontaktangaben sind ungültig.'], []];
    }
    $errors = [];
    $values = [];
    foreach (HOGCARE_CASE_CONTACT_FIELDS as $key => [$column, $max, $label]) {
        $raw = $data[$key] ?? null;
        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            $values[$key] = null;
            continue;
        }
        if (!is_string($raw)) {
            $errors[$prefix . '.' . $key] = $label . ' ist ungültig.';
            $values[$key] = null;
            continue;
        }
        $value = trim($raw);
        if (mb_strlen($value) > $max) {
            $errors[$prefix . '.' . $key] = $label . ' darf höchstens ' . $max . ' Zeichen lang sein.';
            $values[$key] = null;
            continue;
        }
        if ($key === 'email' && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            $errors[$prefix . '.email'] = 'Bitte geben Sie eine gültige E-Mail-Adresse ein.';
            $values[$key] = null;
            continue;
        }
        $values[$key] = $value;
    }
    $knownId = $data['knownContactId'] ?? null;
    if ($knownId !== null && (!is_int($knownId) || $knownId < 1)) {
        $errors[$prefix . '.knownContactId'] = 'Bekannter Kontakt ist ungültig.';
    } else { $values['knownContactId'] = $knownId; }
    return [$errors, $values];
}

function hogcare_known_contact_column_exists(PDO $db, string $table): bool {
    static $cache=null; $cache ??= new WeakMap();
    $key=$table; if(isset($cache[$db][$key])) return $cache[$db][$key];
    if($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){
      $stmt=$db->prepare("SELECT COUNT(*) FROM pragma_table_info(?) WHERE name='known_contact_id'");$stmt->execute([$table]);
    } else { $stmt=$db->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');$stmt->execute([$table,'known_contact_id']); }
    $exists=(int)$stmt->fetchColumn()>0; $all=$cache[$db]??[];$all[$key]=$exists;$cache[$db]=$all; return $exists;
}
function hogcare_known_contact_ref(PDO $db,int $tenantId,array $values): ?int {
    $id=$values['knownContactId']??null; if($id===null) return null;
    $stmt=$db->prepare('SELECT * FROM known_contacts WHERE tenant_id=? AND id=?');$stmt->execute([$tenantId,$id]);
    $row=$stmt->fetch(PDO::FETCH_ASSOC);
    if(!$row) throw new DomainException('known_contact_not_found');
    foreach(HOGCARE_CASE_CONTACT_FIELDS as $key=>[$col]){
      $expected=$row[$col]===null?null:(string)$row[$col];
      $actual=$values[$key]??null; $actual=$actual===null||$actual==='' ? null : (string)$actual;
      if($expected!==$actual) throw new DomainException('known_contact_not_found');
    }
    return (int)$id;
}
function hogcare_case_contact_is_empty(?array $contact): bool {
    if ($contact === null) { return true; }
    foreach (HOGCARE_CASE_CONTACT_FIELDS as $key => $_field) {
        if (($contact[$key] ?? null) !== null && (string)$contact[$key] !== '') {
            return false;
        }
    }
    return true;
}

function hogcare_case_contact_fingerprint(?array $contact): ?string {
    if (hogcare_case_contact_is_empty($contact)) { return null; }
    $canonical = [];
    foreach (array_keys(HOGCARE_CASE_CONTACT_FIELDS) as $key) {
        $canonical[$key] = $contact[$key] ?? null;
    }
    return hash('sha256', (string)json_encode(
        $canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    ));
}

function hogcare_case_contact_intake_fingerprint(PDO $db, int $tenantId, int $caseId): ?string {
    $stmt = $db->prepare(
        'SELECT intake_payload_hash FROM case_contact_details WHERE tenant_id = ? AND case_id = ? LIMIT 1'
    );
    $stmt->execute([$tenantId, $caseId]);
    $hash = $stmt->fetchColumn();
    return is_string($hash) ? $hash : null;
}

function hogcare_case_contact_get(PDO $db, int $tenantId, int $caseId): ?array {
    $stmt = $db->prepare(
        'SELECT name, street, postal_code, city, phone, mobile, email, relationship, note'
         . (hogcare_known_contact_column_exists($db,'case_contact_details') ? ', known_contact_id' : '')
         . ' FROM case_contact_details WHERE tenant_id = ? AND case_id = ? LIMIT 1'
    );
    $stmt->execute([$tenantId, $caseId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) { return null; }
    $contact = [
        'name' => $row['name'] === null ? null : (string)$row['name'],
        'street' => $row['street'] === null ? null : (string)$row['street'],
        'postalCode' => $row['postal_code'] === null ? null : (string)$row['postal_code'],
        'city' => $row['city'] === null ? null : (string)$row['city'],
        'phone' => $row['phone'] === null ? null : (string)$row['phone'],
        'mobile' => $row['mobile'] === null ? null : (string)$row['mobile'],
        'email' => $row['email'] === null ? null : (string)$row['email'],
        'relationship' => $row['relationship'] === null ? null : (string)$row['relationship'],
        'note' => $row['note'] === null ? null : (string)$row['note'],
    ];
    if (!empty($row['known_contact_id'])) $contact['knownContactId']=(int)$row['known_contact_id'];
    return hogcare_case_contact_is_empty($contact) ? null : $contact;
}

/**
 * Speichert genau eine Kontaktperson direkt am Fall (#261: nur mit
 * cases.edit_master_data, also Admin/Stationsleitung/Stationspersonal;
 * zugewiesene Paeppler lesen nur, Labor/Tierarzt aendern nichts).
 * Nicht sichtbare Faelle und fremde Vereine ergeben dieselbe
 * 404-Antwort wie der Fallzugriff, abgeschlossene Faelle 409.
 */
function hogcare_case_contact_save(
    PDO $db, int $tenantId, int $membershipId, array $roles, int $userId, int $caseId,
    array $values, ?callable $access = null, ?callable $audit = null, bool $remove = false
): ?array {
    $db->beginTransaction();
    try {
        $actor = hogcare_write_actor($db, $tenantId, $membershipId, $userId);
        if ($actor === null) { throw new DomainException('case_not_found'); }
        $roles = $actor['roles'];
        $lock = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $stmt = $db->prepare('SELECT * FROM cases WHERE tenant_id = ? AND id = ? LIMIT 1' . $lock);
        $stmt->execute([$tenantId, $caseId]);
        $case = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$case) { throw new DomainException('case_not_found'); }
        $context = ($access ?? 'hogcare_case_access')($db, $tenantId, $membershipId, $roles, $caseId);
        if ($context === null) { throw new DomainException('case_not_found'); }
        if (!$context['canFinder']
            || !array_filter($roles, static fn(string $role): bool =>
                hogcare_role_can($role, 'cases.edit_master_data'))) {
            throw new RuntimeException('contact_forbidden');
        }
        if (($case['status'] ?? 'aktiv') !== 'aktiv') {
            throw new RuntimeException('contact_closed');
        }

        if (!$remove && hogcare_case_contact_is_empty($values)) {
            throw new InvalidArgumentException('contact_empty');
        }
        $exists = $db->prepare('SELECT 1 FROM case_contact_details WHERE tenant_id = ? AND case_id = ? LIMIT 1');
        $exists->execute([$tenantId, $caseId]);
        $wasPresent = (bool)$exists->fetchColumn();
        $current = $wasPresent ? hogcare_case_contact_get($db, $tenantId, $caseId) : null;
        $knownRefEarly = hogcare_known_contact_ref($db, $tenantId, $values);
        $changed = $wasPresent
            && (hogcare_case_contact_fingerprint($current) !== hogcare_case_contact_fingerprint($values)
                || (($current['knownContactId'] ?? null) !== $knownRefEarly));
        $knownRef = $knownRefEarly;
        // Ohne finder.view (zugewiesene Paeppler) darf nur die bereits
        // an diesem Fall verknuepfte Referenz bestehen bleiben; eine
        // fremde Referenz aus der Vereinsliste zu setzen oder deren
        // Existenz zu pruefen ist nicht erlaubt (wie nicht gefunden).
        if (!array_filter($roles, static fn(string $role): bool => hogcare_role_can($role, 'finder.view'))
            && $knownRef !== null
            && $knownRef !== ($current['knownContactId'] ?? null)) {
            throw new DomainException('known_contact_not_found');
        }
        $hasRef = hogcare_known_contact_column_exists($db, 'case_contact_details');
        $columns = array_map(static fn(array $field): string => $field[0], HOGCARE_CASE_CONTACT_FIELDS);
        if ($hasRef) $columns[] = 'known_contact_id';
        $params = [];
        foreach (array_keys(HOGCARE_CASE_CONTACT_FIELDS) as $key) { $params[] = $values[$key] ?? null; }
        if ($hasRef) $params[] = $knownRef;
        if ($remove) {
            if ($wasPresent) {
                $db->prepare('DELETE FROM case_contact_details WHERE tenant_id = ? AND case_id = ?')
                    ->execute([$tenantId, $caseId]);
                $db->prepare(
                    'UPDATE cases SET contact_payload_state =
                        CASE WHEN contact_payload_state = 1 THEN 2 ELSE contact_payload_state END
                     WHERE tenant_id = ? AND id = ?'
                )->execute([$tenantId, $caseId]);
            }
            $action = $wasPresent ? 'case.contact.removed' : null;
        } else {
            if ($wasPresent) {
                if ($changed) {
                    $assignments = implode(', ', array_map(static fn(string $column): string => $column . ' = ?', $columns));
                    $db->prepare(
                        'UPDATE case_contact_details SET ' . $assignments . ' WHERE tenant_id = ? AND case_id = ?'
                    )->execute([...$params, $tenantId, $caseId]);
                    $db->prepare(
                        'UPDATE case_contact_details SET intake_payload_hash = NULL WHERE tenant_id = ? AND case_id = ?'
                    )->execute([$tenantId, $caseId]);
                    $db->prepare(
                        'UPDATE cases SET contact_payload_state =
                            CASE WHEN contact_payload_state = 1 THEN 2 ELSE contact_payload_state END
                         WHERE tenant_id = ? AND id = ?'
                    )->execute([$tenantId, $caseId]);
                }
            } else {
                $columnsSql = implode(', ', $columns);
                $placeholders = implode(', ', array_fill(0, count($columns) + 2, '?'));
                $db->prepare(
                    'INSERT INTO case_contact_details (tenant_id, case_id, ' . $columnsSql . ')
                     VALUES (' . $placeholders . ')'
                )->execute([$tenantId, $caseId, ...$params]);
            }
            $action = $wasPresent ? ($changed ? 'case.contact.updated' : null) : 'case.contact.created';
        }
        if ($action !== null) {
            $audit ??= function_exists('hogcare_audit_log') ? 'hogcare_audit_log' : null;
            if ($audit === null) { throw new LogicException('contact_audit_unavailable'); }
            $audit($db, $tenantId, $userId, $action, 'case_contact', $caseId, ['case_id' => $caseId]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
    return hogcare_case_contact_get($db, $tenantId, $caseId);
}

/**
 * Strukturierte Kontakt-/Ueberbringer-Angaben (Issue #159) in
 * case_person_details (Migration 033), gleiche Felder/Validierung
 * wie die Kontaktperson. Rollen: finder_contact (Kontakt, soweit
 * bekannt) und delivered_by (Ueberbringer). Legacy-Freitext in
 * case_finder_details bleibt daneben lesbar. Aufrufer laden diese
 * Daten nur mit Finder-Recht; Labor bekommt sie strukturell nie.
 */
const HOGCARE_CASE_PERSON_ROLES = ['finder_contact', 'delivered_by'];

function hogcare_case_person_table_exists(PDO $db): bool {
    // Vor Migration 033 (alte Preview auf gemeinsamer Test-DB,
    // Bestandstests mit Minimal-Schema) gibt es die Tabelle noch
    // nicht; Lesewege liefern dann ehrlich keine strukturierten
    // Angaben statt 500. WeakMap statt spl_object_id (ID-Wieder-
    // verwendung nach PDO-Zerstoerung, vgl. Migration 032).
    static $cache = null;
    $cache ??= new WeakMap();
    if (isset($cache[$db])) { return $cache[$db]; }
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $exists = $db->query(
            "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'case_person_details'"
        )->fetchColumn();
    } else {
        $stmt = $db->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
        );
        $stmt->execute(['case_person_details']);
        $exists = $stmt->fetchColumn();
    }
    return $cache[$db] = (int)$exists > 0;
}

/** @return array{finder_contact: ?array, delivered_by: ?array} */
function hogcare_case_person_get_all(PDO $db, int $tenantId, int $caseId): array {
    $persons = ['finder_contact' => null, 'delivered_by' => null];
    if (!hogcare_case_person_table_exists($db)) { return $persons; }
    $stmt = $db->prepare(
        'SELECT person_role, name, street, postal_code, city, phone, mobile, email, relationship, note'
         . (hogcare_known_contact_column_exists($db,'case_person_details') ? ', known_contact_id' : '')
         . ' FROM case_person_details WHERE tenant_id = ? AND case_id = ?'
    );
    $stmt->execute([$tenantId, $caseId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $role = (string)$row['person_role'];
        if (!array_key_exists($role, $persons)) { continue; }
        $person = [
            'name' => $row['name'] === null ? null : (string)$row['name'],
            'street' => $row['street'] === null ? null : (string)$row['street'],
            'postalCode' => $row['postal_code'] === null ? null : (string)$row['postal_code'],
            'city' => $row['city'] === null ? null : (string)$row['city'],
            'phone' => $row['phone'] === null ? null : (string)$row['phone'],
            'mobile' => $row['mobile'] === null ? null : (string)$row['mobile'],
            'email' => $row['email'] === null ? null : (string)$row['email'],
            'relationship' => $row['relationship'] === null ? null : (string)$row['relationship'],
            'note' => $row['note'] === null ? null : (string)$row['note'],
        ];
        if (!empty($row['known_contact_id'])) $person['knownContactId']=(int)$row['known_contact_id'];
        $persons[$role] = hogcare_case_contact_is_empty($person) ? null : $person;
    }
    return $persons;
}

function hogcare_case_person_insert(
    PDO $db, int $tenantId, int $caseId, string $role, array $values
): void {
    if (!in_array($role, HOGCARE_CASE_PERSON_ROLES, true)) {
        throw new InvalidArgumentException('case person role');
    }
    // Fehlende Tabelle (vor 033) bewusst NICHT still schlucken:
    // strukturierte Angaben duerfen nicht verloren gehen, der
    // Insert-Fehler bricht die Aufnahme-Transaktion ab.
    $columns = array_map(static fn(array $field): string => $field[0], HOGCARE_CASE_CONTACT_FIELDS);
    $params = [];
    foreach (array_keys(HOGCARE_CASE_CONTACT_FIELDS) as $key) { $params[] = $values[$key] ?? null; }
    if (hogcare_known_contact_column_exists($db,'case_person_details')) {
        $columns[]='known_contact_id'; $params[]=hogcare_known_contact_ref($db,$tenantId,$values);
    }
    $db->prepare(
        'INSERT INTO case_person_details (tenant_id, case_id, person_role, '
        . implode(', ', $columns) . ') VALUES (?, ?, ?, '
        . implode(', ', array_fill(0, count($columns), '?')) . ')'
    )->execute([$tenantId, $caseId, $role, ...$params]);
}

/** Kompakte Einzeilen-Zusammenfassung, z. B. fuer den Finder-Export. */
function hogcare_case_person_summary(?array $person): ?string {
    if (hogcare_case_contact_is_empty($person)) { return null; }
    $place = trim((string)($person['postalCode'] ?? '') . ' ' . (string)($person['city'] ?? ''));
    $parts = array_filter([
        $person['name'] ?? null, $person['relationship'] ?? null,
        $person['street'] ?? null, $place === '' ? null : $place,
        $person['phone'] ?? null, $person['mobile'] ?? null,
        $person['email'] ?? null, $person['note'] ?? null,
    ], static fn($v): bool => $v !== null && trim((string)$v) !== '');
    return $parts === [] ? null : implode(', ', array_map('strval', $parts));
}
