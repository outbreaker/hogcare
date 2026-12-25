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
/** Identitaetsschluessel ohne Ausgabe: nur intern zum Gruppieren. */
function hogcare_retention_keys(array $row): array {
    $keys = [];
    foreach (['finder_contact', 'email'] as $f) {
        $v = hogcare_retention_norm($row[$f] ?? null);
        if (str_contains($v, '@')) { $keys[] = 'mail:' . $v; }
        elseif (strlen(hogcare_retention_phone($v)) >= 6) { $keys[] = 'tel:' . hogcare_retention_phone($v); }
    }
    foreach (['phone', 'mobile'] as $f) {
        $v = hogcare_retention_phone($row[$f] ?? null);
        if (strlen($v) >= 6) { $keys[] = 'tel:' . $v; }
    }
    // Namen sind kein starkes Identitaetsmerkmal: gleiche Namen duerfen
    // keine Loeschgruppe bilden (Copilot #120). Nur Mail/Telefon unionieren.
    return array_values(array_unique($keys));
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
                f.finder_name, f.finder_contact,
                k.name, k.phone, k.mobile, k.email
         FROM cases c
         LEFT JOIN case_finder_details f ON f.tenant_id = c.tenant_id AND f.case_id = c.id
         LEFT JOIN case_contact_details k ON k.tenant_id = c.tenant_id AND k.case_id = c.id
         WHERE c.tenant_id = ? AND (f.case_id IS NOT NULL OR k.case_id IS NOT NULL)
         ORDER BY c.id');
    $stmt->execute([$tenantId]);
    $cases = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $parent = [];
    $find = function (int $x) use (&$parent, &$find): int {
        return $parent[$x] === $x ? $x : ($parent[$x] = $find($parent[$x]));
    };
    foreach ($cases as $i => $_) { $parent[$i] = $i; }
    $seen = [];
    foreach ($cases as $i => $case) {
        foreach (hogcare_retention_keys($case) as $key) {
            if (isset($seen[$key])) {
                $parent[$find($i)] = $find($seen[$key]);
            } else { $seen[$key] = $i; }
        }
    }
    $groups = [];
    foreach ($cases as $i => $case) { $groups[$find($i)][] = $case; }
    $eligible = []; $blockedOpen = 0; $blockedFrist = 0; $ambiguousName = 0; $blockedAmbiguous = 0;
    foreach ($groups as $group) {
        $ambiguous = false;
        foreach ($group as $case) {
            if (hogcare_retention_keys($case) === []
                && (hogcare_retention_norm($case['finder_name'] ?? null) !== '' || hogcare_retention_norm($case['name'] ?? null) !== '')) { $ambiguous = true; $ambiguousName++; break; }
        }
        $open = false; $expired = true;
        foreach ($group as $case) {
            if (($case['status'] ?? '') !== 'abgeschlossen') { $open = true; }
            if (!hogcare_retention_case_expired($case, $years, $today)) { $expired = false; }
        }
        // Name-only bleibt manuell/mehrdeutig und ist nie loeschfaehig,
        // auch nicht als Singleton (Copilot Re-Review #120).
        if (!$open && $expired && !$ambiguous) {
            $eligible[] = ['caseNumbers' => array_map(static fn($c) => (string)$c['case_number'], $group),
                'caseCount' => count($group)];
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
