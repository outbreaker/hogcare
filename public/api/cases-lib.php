<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/permissions-lib.php';
require_once __DIR__ . '/case-contacts-lib.php';

/**
 * Aufnahme eines Falls (Issue #22).
 * Nur Station/Admin legt an (cases.create), Finder-Personendaten liegen
 * getrennt in case_finder_details/case_contact_details und werden nur
 * mit finder.view geladen, Labor bekommt sie strukturell nie.
 * Fallnummer Jahr-Stationskuerzel-Seq
 * wird transaktional ueber case_number_counters vergeben (kein MAX()+1).
 */

function hogcare_cases_format_number(int $year, string $stationCode, int $seq): string {
    // ANNAHME (im PR markiert): Seq vierstellig aufgefuellt, z. B. 2026-DEMO-0001.
    return sprintf('%d-%s-%04d', $year, $stationCode, $seq);
}

/** @return array{0: array<string,string>, 1: array<string,mixed>} Fehler je Feld + normalisierte Werte */
function hogcare_cases_validate(array $data): array {
    $errors = [];
    $values = [];
    $text = static function (string $key, int $max, bool $required, string $label) use ($data, &$errors, &$values): void {
        $raw = $data[$key] ?? null;
        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            if ($required) { $errors[$key] = $label . ' ist ein Pflichtfeld.'; }
            $values[$key] = null;
            return;
        }
        if (!is_string($raw)) { $errors[$key] = $label . ' ist ungültig.'; $values[$key] = null; return; }
        $value = trim($raw);
        if (mb_strlen($value) > $max) {
            $errors[$key] = $label . ' darf höchstens ' . $max . ' Zeichen lang sein.';
            $values[$key] = null;
            return;
        }
        $values[$key] = $value;
    };
    // intake_at: lokale Wandzeit Europe/Berlin aus datetime-local, das Jahr
    // der Fallnummer kommt aus dieser Wandzeit (keine UTC-Verschiebung).
    $intake = $data['intakeAt'] ?? null;
    if (!is_string($intake) || trim($intake) === '') {
        $errors['intakeAt'] = 'Datum/Uhrzeit ist ein Pflichtfeld.';
        $values['intakeAt'] = null; $values['intakeYear'] = null;
    } elseif (!preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?$/', trim($intake), $m)
        || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])
        || (int)$m[4] > 23 || (int)$m[5] > 59 || (int)($m[6] ?? 0) > 59
        || (int)$m[1] < 2000 || (int)$m[1] > 2100) {
        $errors['intakeAt'] = 'Datum/Uhrzeit ist ungültig.';
        $values['intakeAt'] = null; $values['intakeYear'] = null;
    } else {
        $values['intakeAt'] = sprintf('%s-%s-%s %s:%s:%02d', $m[1], $m[2], $m[3], $m[4], $m[5], (int)($m[6] ?? 0));
        $values['intakeYear'] = (int)$m[1];
    }
    $text('finderName', 190, true, 'Finder');
    $text('findLocation', 255, true, 'Fundort');
    $text('finderContact', 190, false, 'Kontakt');
    $text('deliveredBy', 190, false, 'Überbringer');
    // Strukturierte Kontakt-/Ueberbringer-Angaben (Issue #159):
    // gleiche Felder/Validierung wie Kontaktperson, alle freiwillig.
    // Legacy-Freitext bleibt fuer alte Clients lesbar/akzeptiert,
    // aber nie beides gleichzeitig (sonst waere unklar, welcher
    // Stand gilt, und ein Wert ginge still verloren).
    foreach ([
        'finderContactDetails' => ['finderContact', 'Kontakt'],
        'deliveredByDetails' => ['deliveredBy', 'Überbringer'],
    ] as $detailsKey => [$legacyKey, $label]) {
        $raw = $data[$detailsKey] ?? null;
        if ($raw === null) { $values[$detailsKey] = null; continue; }
        [$personErrors, $person] = hogcare_case_contact_validate($raw, $detailsKey);
        $errors = array_merge($errors, $personErrors);
        $values[$detailsKey] = hogcare_case_contact_is_empty($person) ? null : $person;
        if ($values[$detailsKey] !== null && ($values[$legacyKey] ?? null) !== null
            && !isset($errors[$legacyKey])) {
            $errors[$legacyKey] = $label . ' bitte nur strukturiert oder als Freitext angeben, nicht beides.';
        }
    }
    $text('animalName', 190, false, 'Tiername');
    $text('intakeReason', 255, false, 'Aufnahmegrund');
    // Geschlecht/Alter bewusst Freitext: Wertelisten sind noch offen.
    $text('sex', 64, false, 'Geschlecht');
    $text('ageClass', 64, false, 'Alter');
    $text('condition', 2000, false, 'Zustand');
    $text('notes', 2000, false, 'Freitext');
    $weight = $data['weightGrams'] ?? null;
    if ($weight === null || $weight === '') {
        $values['weightGrams'] = null;
    } elseif ((is_int($weight) || (is_string($weight) && preg_match('/^\d+$/', trim($weight))))
        && (int)$weight >= 1 && (int)$weight <= 100000) {
        $values['weightGrams'] = (int)$weight;
    } else {
        $errors['weightGrams'] = 'Gewicht muss eine ganze Zahl in Gramm sein.';
        $values['weightGrams'] = null;
    }
    // Pflicht (Groq-Review): ohne Key waeren Doppel-Submits nicht
    // erkennbar; der Client sendet ihn immer (ANNAHME im PR).
    $key = $data['idempotencyKey'] ?? null;
    if ($key === null || $key === '') {
        $errors['idempotencyKey'] = 'Die Anfrage ist ungültig. Bitte laden Sie die Seite neu.';
        $values['idempotencyKey'] = null;
    } elseif (is_string($key) && preg_match('/^[A-Za-z0-9_-]{8,128}$/', $key)) {
        $values['idempotencyKey'] = $key;
    } else {
        $errors['idempotencyKey'] = 'Die Anfrage ist ungültig. Bitte laden Sie die Seite neu.';
        $values['idempotencyKey'] = null;
    }
    return [$errors, $values];
}

/** Aktive Mitgliedschaft des Users im Verein oder null (Existenz nicht verraten). */
function hogcare_cases_membership(PDO $db, int $userId, int $tenantId): ?array {
    $stmt = $db->prepare(
        'SELECT m.id FROM tenant_memberships m
         JOIN users u ON u.id = m.user_id
         WHERE m.user_id = ? AND m.tenant_id = ? AND m.is_active = 1 AND m.offboarded_at IS NULL AND m.offboard_label IS NULL AND u.is_active = 1 LIMIT 1'
    );
    $stmt->execute([$userId, $tenantId]);
    $row = $stmt->fetch();
    if (!$row) { return null; }
    return [
        'id' => (int)$row['id'],
        'roles' => hogcare_membership_roles($db, (int)$row['id']),
    ];
}

function hogcare_cases_roles_can(array $roles, string $permission): bool {
    // Mitgliedschafts-Union inkl. harter Labor-Sperre (permissions-lib).
    return hogcare_membership_roles_can($roles, $permission);
}

function hogcare_cases_station(PDO $db, int $tenantId, int $stationId): ?array {
    // Nur aktive Stationen sind Aufnahmeziele: Eine deaktivierte Station
    // darf keine neuen Faelle bekommen (wie fremde Station: nicht gefunden).
    // Die Zeilensperre (MySQL, Aufruf in der Create-Transaktion) serialisiert
    // gegen eine parallele Deaktivierung, die alle Stationszeilen sperrt.
    $lock = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $stmt = $db->prepare('SELECT id, code FROM stations WHERE tenant_id = ? AND id = ? AND is_active = 1 LIMIT 1' . $lock);
    $stmt->execute([$tenantId, $stationId]);
    $row = $stmt->fetch();
    return $row ? ['id' => (int)$row['id'], 'code' => (string)$row['code']] : null;
}

function hogcare_cases_find_by_idempotency(PDO $db, int $tenantId, string $key): ?array {
    $stmt = $db->prepare('SELECT * FROM cases WHERE tenant_id = ? AND idempotency_key = ? LIMIT 1');
    $stmt->execute([$tenantId, $key]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/** Finder-Details nur laden, wenn finder.view vorliegt (Aufrufer prueft). */
function hogcare_cases_finder(PDO $db, int $tenantId, int $caseId, array $roles): ?array {
    // Defense in depth (Groq-Review): Helper prueft finder.view selbst,
    // nicht nur der aufrufende Endpunkt.
    if (!hogcare_cases_roles_can($roles, 'finder.view')) { return null; }
    $stmt = $db->prepare(
        'SELECT finder_name, find_location, finder_contact, delivered_by
         FROM case_finder_details WHERE tenant_id = ? AND case_id = ? LIMIT 1'
    );
    $stmt->execute([$tenantId, $caseId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function hogcare_cases_dto(array $case, ?array $finder, ?array $contact = null, ?array $persons = null): array {
    $dto = [
        'id' => (int)$case['id'],
        'caseNumber' => (string)$case['case_number'],
        'intakeAt' => str_replace(' ', 'T', (string)$case['intake_at']),
        'stationId' => (int)$case['station_id'],
        'animalName' => ($case['animal_name'] ?? null) === null ? null : (string)$case['animal_name'],
    ];
    if ($finder !== null) {
        $dto['finder'] = [
            'name' => (string)$finder['finder_name'],
            'findLocation' => (string)$finder['find_location'],
            'contact' => $finder['finder_contact'] !== null ? (string)$finder['finder_contact'] : null,
            'deliveredBy' => $finder['delivered_by'] !== null ? (string)$finder['delivered_by'] : null,
            // Strukturierte Angaben (#159) nur im Finder-Block, also
            // nur mit finder.view; Legacy-Freitext bleibt daneben.
            'contactDetails' => $persons['finder_contact'] ?? null,
            'deliveredByDetails' => $persons['delivered_by'] ?? null,
        ];
    }
    if ($contact !== null) { $dto['contactPerson'] = $contact; }
    return $dto;
}

/**
 * Replay nur bei identischer Anfrage: gespeicherte Werte inkl.
 * unveraenderlichem Kontakt-Fingerprint gegen die normalisierte Payload
 * vergleichen, damit spaetere Kontaktbearbeitung Retries nicht veraendert.
 * Interner Vergleich, gibt keine Finder-Daten nach aussen.
 */
function hogcare_cases_replay_matches(PDO $db, int $tenantId, array $existing, int $stationId, array $values): bool {
    $text = static fn($value): ?string => $value === null ? null : (string)$value;
    if ((int)$existing['station_id'] !== $stationId
        || (string)$existing['intake_at'] !== (string)$values['intakeAt']
        || $text($existing['animal_name'] ?? null) !== $text($values['animalName'] ?? null)
        || $text($existing['intake_reason']) !== $text($values['intakeReason'])
        || ($existing['weight_grams'] === null ? null : (int)$existing['weight_grams']) !== $values['weightGrams']
        || $text($existing['sex']) !== $text($values['sex'])
        || $text($existing['age_class']) !== $text($values['ageClass'])
        || $text($existing['condition_notes']) !== $text($values['condition'])
        || $text($existing['notes']) !== $text($values['notes'])) {
        return false;
    }
    $stmt = $db->prepare(
        'SELECT finder_name, find_location, finder_contact, delivered_by
         FROM case_finder_details WHERE tenant_id = ? AND case_id = ? LIMIT 1'
    );
    $stmt->execute([$tenantId, (int)$existing['id']]);
    $finder = $stmt->fetch();
    $matches = $finder !== false
        && (string)$finder['finder_name'] === (string)$values['finderName']
        && (string)$finder['find_location'] === (string)$values['findLocation']
        && $text($finder['finder_contact']) === $text($values['finderContact'])
        && $text($finder['delivered_by']) === $text($values['deliveredBy']);
    if (!$matches) { return false; }
    // Strukturierte Kontakt-/Ueberbringer-Angaben (#159) sind nach
    // der Aufnahme nicht editierbar; der gespeicherte Stand ist der
    // Replay-Vergleich. Nach Retention-Loeschung fehlt die Zeile
    // und ein Replay mit Angaben ist ein Konflikt statt Wiederanlage.
    $persons = hogcare_case_person_get_all($db, $tenantId, (int)$existing['id']);
    foreach ([
        'finderContactDetails' => 'finder_contact',
        'deliveredByDetails' => 'delivered_by',
    ] as $detailsKey => $role) {
        $expected = $values[$detailsKey] ?? null;
        if (hogcare_case_contact_fingerprint($expected)
            !== hogcare_case_contact_fingerprint($persons[$role])) {
            return false;
        }
    }
    $expectedContact = $values['contact'] ?? null;
    $state = (int)($existing['contact_payload_state'] ?? 0);
    if ($state === 2) { return false; }
    $expectedHash = hogcare_case_contact_fingerprint($expectedContact);
    if ($state === 0) { return $expectedHash === null; }
    $storedHash = hogcare_case_contact_intake_fingerprint($db, $tenantId, (int)$existing['id']);
    return $state === 1 && $expectedHash !== null
        && $storedHash !== null && hash_equals($storedHash, $expectedHash);
}

/** Naechste Seq atomar vergeben; muss in einer Transaktion laufen. */
function hogcare_cases_allocate_seq(PDO $db, int $tenantId, int $stationId, int $year): int {
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        // Testpfad: serialisiert ueber die Transaktion, beweist keine
        // MySQL-Sperren (ehrlich im PR/Test benannt).
        $stmt = $db->prepare(
            'INSERT INTO case_number_counters (tenant_id, station_id, year, last_seq) VALUES (?, ?, ?, 1)
             ON CONFLICT(tenant_id, station_id, year) DO UPDATE SET last_seq = last_seq + 1
             RETURNING last_seq'
        );
        $stmt->execute([$tenantId, $stationId, $year]);
        return (int)$stmt->fetchColumn();
    }
    // LAST_INSERT_ID-Ausdruck liefert die vergebene Seq ohne zweiten
    // Lesezugriff; Erstinsert startet bei 1 statt 0.
    $db->prepare(
        'INSERT INTO case_number_counters (tenant_id, station_id, year, last_seq)
         VALUES (?, ?, ?, LAST_INSERT_ID(1))
         ON DUPLICATE KEY UPDATE last_seq = LAST_INSERT_ID(last_seq + 1)'
    )->execute([$tenantId, $stationId, $year]);
    return (int)$db->query('SELECT LAST_INSERT_ID()')->fetchColumn();
}

/**
 * Fall, Finder und optionalen Kontakt in einer Transaktion anlegen.
 * Idempotency-Lookup zuerst: Replay verbraucht keine Seq.
 * @return array{case: array, replayed: bool}
 * @throws DomainException 'station_not_found'
 * @throws RuntimeException 'conflict' | 'idempotency_conflict' (gleicher
 *         Key, aber abweichende Payload/Station: kein Replay, kein Fall)
 */
function hogcare_cases_create(
    PDO $db, int $tenantId, int $membershipId, int $stationId, array $values,
    ?int $actorUserId = null, ?callable $audit = null
): array {
    $idempotencyKey = $values['idempotencyKey'] ?? null;
    $db->beginTransaction();
    try {
    $actor = hogcare_write_actor($db, $tenantId, $membershipId, $actorUserId);
    if ($actor === null || !hogcare_cases_roles_can($actor['roles'], 'cases.create')) {
        throw new RuntimeException('cases_forbidden');
    }
    if (is_string($idempotencyKey)) {
        $existing = hogcare_cases_find_by_idempotency($db, $tenantId, $idempotencyKey);
        if ($existing !== null) {
            if (!hogcare_cases_replay_matches($db, $tenantId, $existing, $stationId, $values)) {
                throw new RuntimeException('idempotency_conflict');
            }
            $db->commit();
            return ['case' => $existing, 'replayed' => true];
        }
    }
        $station = hogcare_cases_station($db, $tenantId, $stationId);
        if ($station === null) { throw new DomainException('station_not_found'); }
        $year = (int)$values['intakeYear'];
        $seq = hogcare_cases_allocate_seq($db, $tenantId, $stationId, $year);
        $number = hogcare_cases_format_number($year, $station['code'], $seq);
        $db->prepare(
            'INSERT INTO cases (tenant_id, station_id, intake_at, case_number_year, case_number_seq,
                case_number, animal_name, intake_reason, weight_grams, sex, age_class, condition_notes, notes,
                created_by_membership_id, idempotency_key)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $tenantId, $stationId, $values['intakeAt'], $year, $seq, $number,
            $values['animalName'] ?? null, $values['intakeReason'], $values['weightGrams'], $values['sex'], $values['ageClass'],
            $values['condition'], $values['notes'], $membershipId, $idempotencyKey,
        ]);
        $caseId = (int)$db->lastInsertId();
        // Fallanlage selbst auditieren (bisher nur Kontaktanlage);
        // nur IDs, keine Finder-/Falldaten. Replay schreibt nichts.
        $audit ??= function_exists('hogcare_audit_log') ? 'hogcare_audit_log' : null;
        if ($audit === null) { throw new LogicException('case_audit_unavailable'); }
        $audit($db, $tenantId, (int)$actor['userId'], 'case.created',
            'case', $caseId, ['case_id' => $caseId, 'station_id' => $stationId]);
        $db->prepare(
            'INSERT INTO case_finder_details (tenant_id, case_id, finder_name, find_location, finder_contact, delivered_by)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$tenantId, $caseId, $values['finderName'], $values['findLocation'], $values['finderContact'], $values['deliveredBy']]);
        foreach ([
            'finderContactDetails' => ['finder_contact', 'case.finder_contact.created'],
            'deliveredByDetails' => ['delivered_by', 'case.delivered_by.created'],
        ] as $detailsKey => [$role, $action]) {
            // Nicht $idempotencyKey ueberschreiben: der Catch-Pfad
            // braucht ihn fuer den Replay-Lookup nach Unique-Verletzung.
            $person = $values[$detailsKey] ?? null;
            if (is_array($person) && !hogcare_case_contact_is_empty($person)) {
                hogcare_case_person_insert($db, $tenantId, $caseId, $role, $person);
                // Audit nur IDs/Codes, keine Personendaten.
                $audit($db, $tenantId, (int)$actor['userId'], $action,
                    'case_person', $caseId, ['case_id' => $caseId, 'kind' => $role]);
            }
        }
        $contact = $values['contact'] ?? null;
        if (is_array($contact) && !hogcare_case_contact_is_empty($contact)) {
            $db->prepare(
                'INSERT INTO case_contact_details
                    (tenant_id, case_id, name, street, postal_code, city, phone, mobile, email, relationship, note,
                     intake_payload_hash' . (hogcare_known_contact_column_exists($db,'case_contact_details') ? ', known_contact_id' : '') . ')
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?' . (hogcare_known_contact_column_exists($db,'case_contact_details') ? ', ?' : '') . ')'
            )->execute([
                $tenantId, $caseId, $contact['name'], $contact['street'], $contact['postalCode'],
                $contact['city'], $contact['phone'], $contact['mobile'], $contact['email'],
                $contact['relationship'], $contact['note'], hogcare_case_contact_fingerprint($contact),
                ...(hogcare_known_contact_column_exists($db,'case_contact_details')
                    ? [hogcare_known_contact_ref($db,$tenantId,$contact)] : []),
            ]);
            $audit($db, $tenantId, (int)$actor['userId'], 'case.contact.created',
                'case_contact', $caseId, ['case_id' => $caseId]);
            $db->prepare('UPDATE cases SET contact_payload_state = 1 WHERE tenant_id = ? AND id = ?')
                ->execute([$tenantId, $caseId]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        // Paralleler Doppel-Submit mit gleichem Key: Unique-Key greift,
        // der Gewinner-Fall ist die Replay-Antwort — aber nur bei
        // identischer Payload, sonst Konflikt wie im Lookup-Pfad.
        $isUniqueViolation = $e instanceof PDOException
            && ((string)$e->getCode() === '23000' || (int)($e->errorInfo[1] ?? 0) === 1062);
        if ($isUniqueViolation && is_string($idempotencyKey)) {
            $db->beginTransaction();
            try {
            $actor = hogcare_write_actor($db, $tenantId, $membershipId, $actorUserId);
            if ($actor === null || !hogcare_cases_roles_can($actor['roles'], 'cases.create')) {
                throw new RuntimeException('cases_forbidden');
            }
            $existing = hogcare_cases_find_by_idempotency($db, $tenantId, $idempotencyKey);
            if ($existing !== null) {
                if (!hogcare_cases_replay_matches($db, $tenantId, $existing, $stationId, $values)) {
                    throw new RuntimeException('idempotency_conflict', 0, $e);
                }
                $db->commit();
                return ['case' => $existing, 'replayed' => true];
            }
            $db->rollBack();
            } catch (Throwable $replayError) {
                if ($db->inTransaction()) { $db->rollBack(); }
                throw $replayError;
            }
        }
        if ($isUniqueViolation) {
            throw new RuntimeException('conflict', 0, $e);
        }
        throw $e;
    }
    $stmt = $db->prepare('SELECT * FROM cases WHERE tenant_id = ? AND id = ? LIMIT 1');
    $stmt->execute([$tenantId, $caseId]);
    return ['case' => $stmt->fetch(), 'replayed' => false];
}
