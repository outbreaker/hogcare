<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';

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
 * getrennte Identitaeten und duerfen nie unioniert werden. */
function hogcare_retention_nodes(array $case): array {
    $nodes = [];
    $finder = ['finder_name' => $case['finder_name'] ?? null, 'finder_contact' => $case['finder_contact'] ?? null,
        'find_location' => $case['find_location'] ?? null, 'delivered_by' => $case['delivered_by'] ?? null];
    if (array_filter($finder, static fn($v) => hogcare_retention_norm($v) !== '')) {
        $nodes[] = ['case' => $case, 'keys' => hogcare_retention_keys(['finder_contact' => $finder['finder_contact']], 'finder')];
    }
    $contact = [];
    foreach (['name','street','postal_code','city','phone','mobile','email','relationship','note'] as $f) { $contact[$f] = $case[$f] ?? null; }
    if (array_filter($contact, static fn($v) => hogcare_retention_norm($v) !== '')) {
        $nodes[] = ['case' => $case, 'keys' => hogcare_retention_keys($contact)];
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

function hogcare_retention_years(PDO $db, int $tenantId): int {
    // Kein stiller Default bei Schema-/Verbindungsfehlern: nur eine
    // fehlende Zeile bedeutet Default 2 (Copilot #120).
    $stmt = $db->prepare('SELECT retention_years FROM tenant_retention_settings WHERE tenant_id = ?');
    $stmt->execute([$tenantId]);
    $v = $stmt->fetchColumn();
    return $v === false ? 2 : max(0, min(30, (int)$v));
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

/**
 * Dry-Run ohne PII: Kontakte/Finder werden aktenuebergreifend gruppiert.
 * Eine Gruppe ist nur loeschfaehig, wenn alle verknuepften Akten
 * abgeschlossen sind und jede Frist ueberschritten ist. Keine Loeschung.
 */
function hogcare_retention_dry_run(PDO $db, array $actor, ?string $today = null): array {
    $tenantId = $actor['tenantId'];
    $years = hogcare_retention_years($db, $tenantId);
    $today ??= date('Y-m-d');
    $stmt = $db->prepare(
        'SELECT c.id, c.case_number, c.status, c.closed_at,
                f.finder_name, f.finder_contact, f.find_location, f.delivered_by,
                k.name, k.street, k.postal_code, k.city, k.phone, k.mobile, k.email, k.relationship, k.note
         FROM cases c
         LEFT JOIN case_finder_details f ON f.tenant_id = c.tenant_id AND f.case_id = c.id
         LEFT JOIN case_contact_details k ON k.tenant_id = c.tenant_id AND k.case_id = c.id
         WHERE c.tenant_id = ? AND (f.case_id IS NOT NULL OR k.case_id IS NOT NULL)
         ORDER BY c.id');
    $stmt->execute([$tenantId]);
    $cases = $stmt->fetchAll(PDO::FETCH_ASSOC);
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
    $groups = [];
    foreach ($nodes as $i => $node) { $groups[$find($i)][] = $node; }
    $eligible = []; $blockedOpen = 0; $blockedFrist = 0; $ambiguousName = 0; $blockedAmbiguous = 0;
    foreach ($groups as $group) {
        // Jeder Knoten ohne starken Schluessel (Name-, Adress- oder
        // Notiz-only) bleibt manuell/mehrdeutig, nie loeschfaehig.
        $ambiguous = false;
        foreach ($group as $node) { if ($node['keys'] === []) { $ambiguous = true; break; } }
        if ($ambiguous) { $ambiguousName++; }
        $byCase = [];
        foreach ($group as $node) { $byCase[(int)$node['case']['id']] = $node['case']; }
        $groupCases = array_values($byCase);
        $open = false; $expired = true;
        foreach ($groupCases as $case) {
            if (($case['status'] ?? '') !== 'abgeschlossen') { $open = true; }
            if (!hogcare_retention_case_expired($case, $years, $today)) { $expired = false; }
        }
        if (!$open && $expired && !$ambiguous) {
            $eligible[] = ['caseNumbers' => array_map(static fn($c) => (string)$c['case_number'], $groupCases),
                'caseCount' => count($groupCases)];
        } elseif ($open) { $blockedOpen++; } elseif ($expired && $ambiguous) { $blockedAmbiguous++; } else { $blockedFrist++; }
    }
    return [
        'retentionYears' => $years,
        'dryRun' => true,
        'deletionEnabled' => false,
        'groupCount' => count($groups),
        'caseCount' => count($cases),
        'eligibleGroupCount' => count($eligible),
        'eligibleCaseCount' => array_sum(array_column($eligible, 'caseCount')),
        'blockedOpenGroupCount' => $blockedOpen,
        'blockedRetentionGroupCount' => $blockedFrist,
        'ambiguousNameGroupCount' => $ambiguousName,
        'blockedAmbiguousGroupCount' => $blockedAmbiguous,
        'eligible' => $eligible,
    ];
}
