<?php
declare(strict_types=1);
require_once __DIR__ . '/clinical-lists-lib.php';

const HOGCARE_CLINICAL_TYPES = ['diagnosis', 'finding', 'treatment', 'woundcare', 'control'];

function hogcare_clinical_validate(array $data, ?DateTimeImmutable $nowBerlin = null): array {
    $errors = [];
    $values = [];
    $type = $data['entryType'] ?? null;
    if (!is_string($type) || !in_array($type, HOGCARE_CLINICAL_TYPES, true)) {
        $errors['entryType'] = 'Bitte eine gültige Eintragsart wählen.';
        $type = null;
    }
    $values['entryType'] = $type;
    $kind = $data['entryKind'] ?? 'normal';
    if (!is_string($kind) || !in_array($kind, ['normal','correction','void'], true)) {
        $errors['entryKind'] = 'Bitte eine gültige Eintragsart wählen.';
    }
    $values['entryKind'] = $kind;
    $nowBerlin ??= new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin'));
    $raw = $data['occurredAt'] ?? null;
    $values['occurredAt'] = null;
    if ($kind === 'void') {
        // void übernimmt den Zeitpunkt des korrigierten Eintrags in der Datenbanklogik.
    } elseif (!is_string($raw) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?$/', trim($raw), $m)
        || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])
        || (int)$m[4] > 23 || (int)$m[5] > 59 || (int)($m[6] ?? 0) > 59) {
        $errors['occurredAt'] = 'Datum/Uhrzeit ist ungültig.';
    } else {
        $normalized = sprintf('%s-%s-%s %s:%s:%02d', $m[1], $m[2], $m[3], $m[4], $m[5], (int)($m[6] ?? 0));
        $when = new DateTimeImmutable($normalized, new DateTimeZone('Europe/Berlin'));
        if ($when > $nowBerlin->modify('+15 minutes')) $errors['occurredAt'] = 'Datum/Uhrzeit darf nicht in der Zukunft liegen.';
        else $values['occurredAt'] = $normalized;
    }
    $itemId = $data['listItemId'] ?? null;
    $values['listItemId'] = null;
    if ($itemId !== null && $itemId !== '') {
        if ((is_int($itemId) && $itemId > 0) || (is_string($itemId) && preg_match('/^\d+$/', $itemId))) $values['listItemId'] = (int)$itemId;
        else $errors['listItemId'] = 'Die Auswahl ist ungültig.';
    }
    $key = $data['listKey'] ?? null;
    $values['listKey'] = null;
    if ($key !== null && $key !== '') {
        if (is_string($key) && in_array($key, ['diagnosis','finding','treatment'], true)) $values['listKey'] = $key;
        else $errors['listKey'] = 'Die Listenart ist ungültig.';
    }
    $text = $data['freeText'] ?? null;
    $values['freeText'] = null;
    if ($text !== null && $text !== '') {
        if (is_string($text) && mb_strlen(trim($text)) <= 4000) $values['freeText'] = trim($text);
        else $errors['freeText'] = 'Freitext darf höchstens 4000 Zeichen lang sein.';
    }
    if ($values['listKey'] !== null
        && (!in_array($type, ['diagnosis', 'finding', 'treatment'], true) || $values['listKey'] !== $type)) {
        $errors['listKey'] = 'Die Listenart passt nicht zur Eintragsart.';
    }
    if ($kind === 'void'
        && ($values['listItemId'] !== null || $values['listKey'] !== null || $values['freeText'] !== null)) {
        $errors['entryKind'] = 'Ein Storno-Eintrag darf keine Auswahl oder Freitext enthalten.';
    }
    if ($kind !== 'void' && $values['listItemId'] === null && $values['freeText'] === null) {
        $errors['freeText'] = 'Bitte eine Auswahl oder einen Freitext ergänzen.';
    }
    $corrects = $data['correctsEntryId'] ?? null;
    $values['correctsEntryId'] = null;
    if ($corrects !== null && $corrects !== '') {
        if ((is_int($corrects) && $corrects > 0) || (is_string($corrects) && preg_match('/^\d+$/', $corrects))) $values['correctsEntryId'] = (int)$corrects;
        else $errors['correctsEntryId'] = 'Zu korrigierender Eintrag ist ungültig.';
    }
    $reason = $data['correctionReason'] ?? null;
    $values['correctionReason'] = null;
    if (is_string($reason) && trim($reason) !== '') {
        if (mb_strlen(trim($reason)) <= 500) $values['correctionReason'] = trim($reason);
        else $errors['correctionReason'] = 'Korrekturgrund darf höchstens 500 Zeichen lang sein.';
    }
    if ($kind !== 'normal') {
        if ($values['correctsEntryId'] === null) $errors['correctsEntryId'] = 'Bitte den zu korrigierenden Eintrag wählen.';
        if ($values['correctionReason'] === null) $errors['correctionReason'] = 'Bitte einen Grund für die Korrektur angeben.';
    } elseif ($values['correctsEntryId'] !== null || $values['correctionReason'] !== null) {
        $errors['entryKind'] = 'Ein normaler Eintrag darf keine Korrekturangaben enthalten.';
    }
    $idKey = $data['idempotencyKey'] ?? null;
    $values['idempotencyKey'] = null;
    if (is_string($idKey) && preg_match('/^[A-Za-z0-9_-]{8,128}$/', $idKey)) $values['idempotencyKey'] = $idKey;
    else $errors['idempotencyKey'] = 'Die Anfrage ist ungültig. Bitte laden Sie die Seite neu.';
    return [$errors, $values];
}

function hogcare_clinical_case_predicate(PDO $db, int $tenantId, array $membership, int $caseId): ?array {
    if (!function_exists('hogcare_case_access')) return null;
    $roles = array_values(array_filter((array)($membership['roles'] ?? []), 'is_string'));
    $access = hogcare_case_access($db, $tenantId, (int)$membership['id'], $roles, $caseId);
    if (!is_array($access)) return null;
    $active = (($access['case']['status'] ?? 'aktiv') === 'aktiv');
    $writer = array_intersect($roles, ['admin','stationsleitung','stationspersonal','tierarzt']) !== [];
    $station = array_intersect($roles, ['admin','stationsleitung','stationspersonal']) !== [];
    $labor = in_array('labor', $roles, true) && array_intersect($roles, ['admin','stationsleitung','stationspersonal','tierarzt','innenpaeppler','aussenpaeppler']) === [];
    // Fachrolle/Zuweisung und Matrix-Recht muessen zusammenkommen
    // (#259): Station/Zugewiesene brauchen care.document (Standard
    // fuer Stationsrollen und Paeppler), Tierarzt vet.document.
    // Entzug wirkt sofort, Admin behaelt vollen Zugriff.
    $canDocument = false;
    $canVetDocument = false;
    foreach ($roles as $role) {
        $canDocument = $canDocument || hogcare_role_can($role, 'care.document');
        $canVetDocument = $canVetDocument || hogcare_role_can($role, 'vet.document');
    }
    $canWrite = $active && !$labor && (
        ($station && $canDocument)
        || (in_array('tierarzt', $roles, true) && $canVetDocument)
        || (!empty($access['isAssigned']) && $canDocument)
    );
    return [
        'case' => $access['case'],
        'assignment' => $access['assignment'],
        'canRead' => !$labor,
        // Wie im Verlauf (#24): zugeteilte Paeppler dokumentieren ihren
        // Fall selbst, Station/Tierarzt schreiben immer.
        'canWrite' => $canWrite,
        // Fremde Historie korrigiert nur die Station; Paeppler und
        // Tierarzt korrigieren/stornieren nur eigene Eintraege.
        'canCorrectOwn' => $canWrite,
        'canCorrectAny' => $active && !$labor && $station && $canDocument,
        'phase' => $access['assignment']['phase'] ?? ($writer ? 'station' : null),
    ];
}

function hogcare_clinical_replay_matches(array $existing, array $values, int $caseId, int $membershipId): bool {
    $occurredMatches = $values['entryKind'] === 'void'
        || str_replace('T', ' ', (string)$existing['occurred_at']) === str_replace('T', ' ', (string)$values['occurredAt']);
    // Idempotency-Key ist je Verein eindeutig, das Replay aber an den
    // Autor gebunden: Fremde Wiederverwendung ist ein Konflikt und
    // liefert nie den Eintrag einer anderen Person zurueck.
    return (int)$existing['author_membership_id'] === $membershipId
        && (int)$existing['case_id'] === $caseId
        && (string)$existing['entry_type'] === $values['entryType']
        && (string)$existing['entry_kind'] === $values['entryKind']
        && $occurredMatches
        && ($existing['list_item_id'] === null ? null : (int)$existing['list_item_id']) === $values['listItemId']
        && ($existing['list_key'] === null ? null : (string)$existing['list_key']) === $values['listKey']
        && ($existing['free_text'] === null ? null : (string)$existing['free_text']) === $values['freeText']
        && ($existing['corrects_entry_id'] === null ? null : (int)$existing['corrects_entry_id']) === $values['correctsEntryId']
        && ($existing['correction_reason'] === null ? null : (string)$existing['correction_reason']) === $values['correctionReason'];
}

function hogcare_clinical_create(PDO $db, int $tenantId, array $membership, int $caseId, array $values): array {
    // Nach dem Akteur die Fallzeile sperren (gleiche Reihenfolge wie Zuweisung/
    // Abschluss/Verlauf/Labor), damit eine parallele Uebergabe oder
    // ein Abschluss die Sichtbarkeit nicht nach der Pruefung aendert.
    // Prädikat und Replay werden erst unter der Sperre bewertet.
    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) $db->beginTransaction();
    try {
    $membership = hogcare_write_actor($db, $tenantId, (int)$membership['id'], $membership['userId'] ?? null);
    if ($membership === null) throw new RuntimeException('clinical_forbidden');
    if (function_exists('hogcare_case_find')) {
        hogcare_case_find($db, $tenantId, $caseId, true);
    }
    $predicate = hogcare_clinical_case_predicate($db, $tenantId, $membership, $caseId);
    if (!$predicate || !$predicate['canRead']) throw new DomainException('case_not_found');
    if (!$predicate['canWrite']) throw new RuntimeException('clinical_forbidden');
    $findReplay = static function () use ($db, $tenantId, $values) {
        $replay = $db->prepare(
            'SELECT id, case_id, entry_type, entry_kind, occurred_at, author_membership_id,
                    list_item_id, list_key, free_text, corrects_entry_id, correction_reason
             FROM case_clinical_entries
             WHERE tenant_id = ? AND idempotency_key = ? LIMIT 1'
        );
        $replay->execute([$tenantId, $values['idempotencyKey']]);
        return $replay->fetch(PDO::FETCH_ASSOC);
    };
    $existing = $findReplay();
    if ($existing !== false) {
        if (!hogcare_clinical_replay_matches($existing, $values, $caseId, (int)$membership['id'])) {
            throw new RuntimeException('clinical_idempotency_conflict');
        }
        $entry = hogcare_clinical_find($db, $tenantId, (int)$existing['id']);
        if ($ownTransaction) $db->commit();
        return ['entry' => $entry, 'replayed' => true];
    }
    $targetRow = null;
    if ($values['correctsEntryId'] !== null) {
        $target = $db->prepare(
            'SELECT id, case_id, entry_type, entry_kind, list_item_id, occurred_at, author_membership_id
             FROM case_clinical_entries
             WHERE tenant_id = ? AND id = ? LIMIT 1'
        );
        $target->execute([$tenantId, $values['correctsEntryId']]);
        $targetRow = $target->fetch(PDO::FETCH_ASSOC);
        if (!$targetRow
            || (int)$targetRow['case_id'] !== $caseId
            || (string)$targetRow['entry_type'] !== $values['entryType']) throw new RuntimeException('clinical_conflict');
        if ((string)$targetRow['entry_kind'] === 'void') throw new RuntimeException('clinical_conflict');
        $isAuthor = (int)$targetRow['author_membership_id'] === (int)$membership['id'];
        if (!$predicate['canCorrectAny'] && !($predicate['canCorrectOwn'] && $isAuthor)) {
            throw new RuntimeException('clinical_forbidden');
        }
        $head = $db->prepare('SELECT id FROM case_clinical_entries WHERE tenant_id = ? AND corrects_entry_id = ? LIMIT 1');
        $head->execute([$tenantId, $values['correctsEntryId']]);
        if ($head->fetchColumn() !== false) throw new RuntimeException('clinical_conflict');
    }
    $listLabelSnapshot = null;
    if ($values['listItemId'] !== null) {
        $expectedKey = in_array($values['entryType'], ['diagnosis','finding','treatment'], true) ? $values['entryType'] : null;
        $stmt = $db->prepare('SELECT list_key, label, is_active FROM clinical_list_items WHERE tenant_id = ? AND id = ?');
        $stmt->execute([$tenantId, $values['listItemId']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        // Deaktivierte Eintraege bleiben nur fuer die Korrektur desselben
        // Ursprungseintrags waehlbar, nicht fuer neue Eintraege.
        $sameAsTarget = $targetRow !== null
            && $targetRow['list_item_id'] !== null
            && (int)$targetRow['list_item_id'] === $values['listItemId'];
        if (!$row || (string)$row['list_key'] !== $expectedKey
            || (!(bool)$row['is_active'] && !$sameAsTarget)) throw new InvalidArgumentException('list_item');
        $values['listKey'] = (string)$row['list_key'];
        // Snapshot: spaeteres Umbenennen des Listen-Eintrags darf die
        // append-only Akte nicht rueckwirkend veraendern.
        $listLabelSnapshot = (string)$row['label'];
    }
    $occurredAt = $values['occurredAt'];
    if ($values['entryKind'] === 'void') {
        if ($targetRow === null) throw new RuntimeException('clinical_conflict');
        $occurredAt = (string)$targetRow['occurred_at'];
    }
    try {
        $insert = $db->prepare(
            'INSERT INTO case_clinical_entries
             (tenant_id, case_id, entry_type, entry_kind, occurred_at, author_membership_id, phase_snapshot,
              list_item_id, list_key, list_label_snapshot, free_text, corrects_entry_id, correction_reason, idempotency_key)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $insert->execute([
            $tenantId, $caseId, $values['entryType'], $values['entryKind'], $occurredAt,
            (int)$membership['id'], $predicate['phase'], $values['listItemId'], $values['listKey'],
            $listLabelSnapshot, $values['freeText'], $values['correctsEntryId'], $values['correctionReason'],
            $values['idempotencyKey'],
        ]);
        $id = (int)$db->lastInsertId();
        // Audit in derselben Transaktion wie der Eintrag, nur
        // Codes/IDs, keine Freitexte (wie case-history-lib.php).
        if (function_exists('hogcare_audit_log')) {
            hogcare_audit_log($db, $tenantId,
                isset($membership['userId']) ? (int)$membership['userId'] : null,
                'case_clinical.' . $values['entryKind'], 'case_clinical_entry', $id,
                ['type' => $values['entryType'], 'case_id' => $caseId,
                 'corrects_id' => $values['correctsEntryId']]);
        }
        $entry = hogcare_clinical_find($db, $tenantId, $id);
        if ($ownTransaction) $db->commit();
        return ['entry' => $entry, 'replayed' => false];
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) $db->rollBack();
        if ($e instanceof PDOException && (string)$e->getCode() === '23000') {
            // Gleichzeitiger Retry/Korrektur: Unique-Key entscheidet,
            // Antwort ist Replay bzw. 409 statt 500.
            // Replay erst in neuer Transaktion unter Fallsperre lesen,
            // damit parallele Uebergabe keine DTO nach Entzug liefert.
            if ($ownTransaction) {
                $db->beginTransaction();
                try {
                    $membership = hogcare_write_actor($db, $tenantId, (int)$membership['id'], $membership['userId']);
                    if ($membership === null) throw new RuntimeException('clinical_forbidden');
                    if (function_exists('hogcare_case_find')) {
                        hogcare_case_find($db, $tenantId, $caseId, true);
                    }
                    $again = hogcare_clinical_case_predicate($db, $tenantId, $membership, $caseId);
                    if (!$again || !$again['canRead'] || !$again['canWrite']) {
                        throw new RuntimeException('clinical_idempotency_conflict');
                    }
                    $raced = $findReplay();
                    $racedEntry = $raced !== false
                        ? hogcare_clinical_find($db, $tenantId, (int)$raced['id']) : null;
                    $db->commit();
                } catch (Throwable $raceError) {
                    if ($db->inTransaction()) $db->rollBack();
                    throw $raceError;
                }
            } else {
                $raced = $findReplay();
                $racedEntry = $raced !== false
                    ? hogcare_clinical_find($db, $tenantId, (int)$raced['id']) : null;
            }
            if ($raced !== false) {
                if (!hogcare_clinical_replay_matches($raced, $values, $caseId, (int)$membership['id'])) {
                    throw new RuntimeException('clinical_idempotency_conflict');
                }
                return ['entry' => $racedEntry, 'replayed' => true];
            }
            if ($values['correctsEntryId'] !== null) throw new RuntimeException('clinical_conflict');
        }
        throw $e;
    }
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function hogcare_clinical_find(PDO $db, int $tenantId, int $id): array {
    $stmt = $db->prepare(
        'SELECT e.*, COALESCE(m.offboard_label, u.display_name) AS author_name
         FROM case_clinical_entries e
         JOIN tenant_memberships m ON m.id = e.author_membership_id AND m.tenant_id = e.tenant_id
         JOIN users u ON u.id = m.user_id
         WHERE e.tenant_id = ? AND e.id = ? LIMIT 1'
    );
    $stmt->execute([$tenantId, $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new RuntimeException('clinical_not_found');
    return [
        'id' => (int)$row['id'], 'entryType' => (string)$row['entry_type'],
        'entryKind' => (string)$row['entry_kind'], 'occurredAt' => str_replace(' ', 'T', (string)$row['occurred_at']),
        'recordedAt' => str_replace(' ', 'T', (string)$row['recorded_at']),
        'authorMembershipId' => (int)$row['author_membership_id'], 'authorName' => (string)$row['author_name'],
        'phase' => $row['phase_snapshot'] === null ? null : (string)$row['phase_snapshot'],
        'listItemId' => $row['list_item_id'] === null ? null : (int)$row['list_item_id'],
        'listKey' => $row['list_key'] === null ? null : (string)$row['list_key'],
            'listLabel' => ($row['list_label_snapshot'] ?? null) === null ? null : (string)$row['list_label_snapshot'],
        'freeText' => $row['free_text'] === null ? null : (string)$row['free_text'],
        'correctsEntryId' => $row['corrects_entry_id'] === null ? null : (int)$row['corrects_entry_id'],
        'correctionReason' => $row['correction_reason'] === null ? null : (string)$row['correction_reason'],
        'canCorrect' => false,
        'canAttachImages' => false,
    ];
}

function hogcare_clinical_list_entries(PDO $db, int $tenantId, array $membership, int $caseId): array {
    $predicate = hogcare_clinical_case_predicate($db, $tenantId, $membership, $caseId);
    if (!$predicate || !$predicate['canRead']) throw new DomainException('case_not_found');
    $stmt = $db->prepare(
        'SELECT e.*, COALESCE(m.offboard_label, u.display_name) AS author_name
         FROM case_clinical_entries e
         JOIN tenant_memberships m ON m.id = e.author_membership_id AND m.tenant_id = e.tenant_id
         JOIN users u ON u.id = m.user_id
         WHERE e.tenant_id = ? AND e.case_id = ?
         ORDER BY e.occurred_at DESC, e.id DESC'
    );
    $stmt->execute([$tenantId, $caseId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $correctedIds = [];
    foreach ($rows as $row) {
        if ($row['corrects_entry_id'] !== null) {
            $correctedIds[(int)$row['corrects_entry_id']] = true;
        }
    }
    $entries = [];
    foreach ($rows as $row) {
        $entries[] = [
            'id' => (int)$row['id'], 'entryType' => (string)$row['entry_type'],
            'entryKind' => (string)$row['entry_kind'], 'occurredAt' => str_replace(' ', 'T', (string)$row['occurred_at']),
            'recordedAt' => str_replace(' ', 'T', (string)$row['recorded_at']),
            'authorMembershipId' => (int)$row['author_membership_id'], 'authorName' => (string)$row['author_name'],
            'phase' => $row['phase_snapshot'] === null ? null : (string)$row['phase_snapshot'],
            'listItemId' => $row['list_item_id'] === null ? null : (int)$row['list_item_id'],
            'listKey' => $row['list_key'] === null ? null : (string)$row['list_key'],
            'listLabel' => ($row['list_label_snapshot'] ?? null) === null ? null : (string)$row['list_label_snapshot'],
            'freeText' => $row['free_text'] === null ? null : (string)$row['free_text'],
            'correctsEntryId' => $row['corrects_entry_id'] === null ? null : (int)$row['corrects_entry_id'],
            'correctionReason' => $row['correction_reason'] === null ? null : (string)$row['correction_reason'],
            'canCorrect' => $predicate['canCorrectAny']
                || ($predicate['canCorrectOwn']
                    && (int)$row['author_membership_id'] === (int)$membership['id']),
            // Bilder an alle Arten (Diagnose/Befund/Behandlung/
            // Wundversorgung/Kontrolle), nur durch den Autor an
            // den aktuellen, nicht stornierten Eintrag.
            'canAttachImages' => $predicate['canWrite']
                && (string)$row['entry_kind'] !== 'void'
                && !isset($correctedIds[(int)$row['id']])
                && (int)$row['author_membership_id'] === (int)$membership['id'],
        ];
    }
    return $entries;
}
