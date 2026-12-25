<?php
declare(strict_types=1);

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
function hogcare_case_contact_validate(mixed $data): array {
    if (!is_array($data)) {
        return [['contact' => 'Kontaktangaben sind ungültig.'], []];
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
            $errors['contact.' . $key] = $label . ' ist ungültig.';
            $values[$key] = null;
            continue;
        }
        $value = trim($raw);
        if (mb_strlen($value) > $max) {
            $errors['contact.' . $key] = $label . ' darf höchstens ' . $max . ' Zeichen lang sein.';
            $values[$key] = null;
            continue;
        }
        if ($key === 'email' && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            $errors['contact.email'] = 'Bitte geben Sie eine gültige E-Mail-Adresse ein.';
            $values[$key] = null;
            continue;
        }
        $values[$key] = $value;
    }
    return [$errors, $values];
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
        'SELECT name, street, postal_code, city, phone, mobile, email, relationship, note
         FROM case_contact_details WHERE tenant_id = ? AND case_id = ? LIMIT 1'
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
    return hogcare_case_contact_is_empty($contact) ? null : $contact;
}

/**
 * Speichert genau eine Kontaktperson direkt am Fall. Nicht sichtbare
 * Fälle und fremde Vereine ergeben dieselbe 404-Antwort wie der Fallzugriff.
 */
function hogcare_case_contact_save(
    PDO $db, int $tenantId, int $membershipId, array $roles, int $userId, int $caseId,
    array $values, ?callable $access = null, ?callable $audit = null, bool $remove = false
): ?array {
    $db->beginTransaction();
    try {
        $lock = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $stmt = $db->prepare('SELECT id FROM cases WHERE tenant_id = ? AND id = ? LIMIT 1' . $lock);
        $stmt->execute([$tenantId, $caseId]);
        if (!$stmt->fetch()) { throw new DomainException('case_not_found'); }
        $membershipLock = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $member = $db->prepare(
            'SELECT m.id FROM tenant_memberships m
             JOIN users u ON u.id = m.user_id
             WHERE m.id = ? AND m.tenant_id = ? AND m.user_id = ?
               AND m.is_active = 1 AND u.is_active = 1 LIMIT 1' . $membershipLock
        );
        $member->execute([$membershipId, $tenantId, $userId]);
        if (!$member->fetch()) { throw new DomainException('case_not_found'); }
        $roles = hogcare_membership_roles($db, $membershipId, true);
        $context = ($access ?? 'hogcare_case_access')($db, $tenantId, $membershipId, $roles, $caseId);
        if ($context === null) { throw new DomainException('case_not_found'); }
        if (!$context['canFinder']) { throw new RuntimeException('contact_forbidden'); }

        if (!$remove && hogcare_case_contact_is_empty($values)) {
            throw new InvalidArgumentException('contact_empty');
        }
        $exists = $db->prepare('SELECT 1 FROM case_contact_details WHERE tenant_id = ? AND case_id = ? LIMIT 1');
        $exists->execute([$tenantId, $caseId]);
        $wasPresent = (bool)$exists->fetchColumn();
        $current = $wasPresent ? hogcare_case_contact_get($db, $tenantId, $caseId) : null;
        $changed = $wasPresent
            && hogcare_case_contact_fingerprint($current) !== hogcare_case_contact_fingerprint($values);
        $columns = array_map(static fn(array $field): string => $field[0], HOGCARE_CASE_CONTACT_FIELDS);
        $params = [];
        foreach (array_keys(HOGCARE_CASE_CONTACT_FIELDS) as $key) { $params[] = $values[$key] ?? null; }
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
