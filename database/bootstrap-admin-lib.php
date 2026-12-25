<?php
declare(strict_types=1);

/**
 * Ersten Admin eines Vereins anlegen, ohne bestehende Konten zu veraendern.
 *
 * Rueckgabe: 'created' oder 'exists' (aktiver Admin bereits vorhanden).
 * Existiert die E-Mail bereits als Nutzer, wird abgebrochen: kein
 * Passwort-Reset, keine Reaktivierung, keine Promotion bestehender
 * Mitgliedschaften. Fuer den Bootstrap ist eine ungenutzte E-Mail zu
 * verwenden.
 */
function hogcare_bootstrap_admin(PDO $pdo, string $tenantSlug, string $email, string $password, string $name): string
{
    $pdo->beginTransaction();
    try {
        $forUpdate = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $tenant = $pdo->prepare('SELECT id FROM tenants WHERE slug = ?' . $forUpdate);
        $tenant->execute([$tenantSlug]);
        $tenantId = $tenant->fetchColumn();
        if ($tenantId === false) {
            // Initiale Registrierung auf frischer DB: Seed laeuft nicht im
            // Deploy, daher Verein hier idempotent anlegen statt abzubrechen.
            $tenantName = $tenantSlug === 'demo-ev' ? 'Demo e.V.' : $tenantSlug;
            $ignore = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
            $pdo->prepare("$ignore INTO tenants (slug, name) VALUES (?, ?)")
                ->execute([$tenantSlug, $tenantName]);
            $tenant->execute([$tenantSlug]);
            $tenantId = $tenant->fetchColumn();
            if ($tenantId === false) {
                throw new RuntimeException('Tenant could not be created');
            }
        }
        if ($tenantSlug === 'demo-ev') {
            // Seed laeuft nicht im Deploy: Demo-Station idempotent sichern,
            // auch wenn Admin/Verein bereits existieren.
            $ignore = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
            $pdo->prepare("$ignore INTO stations (tenant_id, slug, name, code) VALUES (?, 'demo-station', 'Demo-Station', 'DEMO')")
                ->execute([(int)$tenantId]);
            $station = $pdo->prepare("SELECT COUNT(*) FROM stations WHERE tenant_id = ? AND slug = 'demo-station' AND code = 'DEMO'");
            $station->execute([(int)$tenantId]);
            if ((int)$station->fetchColumn() !== 1) {
                throw new RuntimeException('Demo station conflict');
            }
        }
        // Klinische Default-Listen (#27) auch fuer nach Migration 019
        // angelegte Vereine idempotent sichern.
        $clinicalLib = __DIR__ . '/../public/api/clinical-lists-lib.php';
        if (is_file($clinicalLib)) {
            require_once $clinicalLib;
            if (function_exists('hogcare_clinical_seed_defaults')) {
                hogcare_clinical_seed_defaults($pdo, (int)$tenantId);
            }
        }
        $admin = $pdo->prepare(
            "SELECT COUNT(*) FROM tenant_memberships m JOIN users u ON u.id = m.user_id
             LEFT JOIN membership_roles mr
               ON mr.membership_id = m.id AND mr.role_key = 'admin'
             WHERE m.tenant_id = ? AND m.is_active = 1 AND u.is_active = 1
               AND (m.role_key = 'admin' OR mr.membership_id IS NOT NULL)"
        );
        $admin->execute([(int)$tenantId]);
        if ((int)$admin->fetchColumn() > 0) {
            $pdo->commit();
            return 'exists';
        }
        $user = $pdo->prepare('SELECT id FROM users WHERE email = ?');
        $user->execute([$email]);
        if ($user->fetchColumn() !== false) {
            throw new RuntimeException('User already exists, bootstrap refused: use an unused email');
        }
        $pdo->prepare('INSERT INTO users (email, password_hash, display_name) VALUES (?, ?, ?)')
            ->execute([$email, password_hash($password, PASSWORD_ARGON2ID), $name]);
        $userId = $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO tenant_memberships (tenant_id, user_id, role_key, is_active) VALUES (?, ?, 'admin', 1)"
        )->execute([(int)$tenantId, (int)$userId]);
        $membershipId = $pdo->lastInsertId();
        $ignore = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
        $pdo->prepare("$ignore INTO membership_roles (membership_id, role_key) VALUES (?, 'admin')")
            ->execute([(int)$membershipId]);
        $pdo->commit();
        return 'created';
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
