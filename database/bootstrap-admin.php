<?php
declare(strict_types=1);
/**
 * Ersten Admin eines Vereins anlegen (nur CLI, nie Web-Endpunkt).
 * Env: DB_HOST, DB_DATABASE, DB_USER, DB_PASSWORD,
 *      HOGCARE_BOOTSTRAP_ADMIN_EMAIL, HOGCARE_BOOTSTRAP_ADMIN_PASSWORD,
 *      optional HOGCARE_BOOTSTRAP_ADMIN_NAME, HOGCARE_BOOTSTRAP_TENANT_SLUG.
 * Idempotent und nicht-destruktiv: existiert bereits ein aktiver Admin
 * fuer den Verein, wird nichts geaendert (kein Passwort-Reset, keine Promotion).
 */
if (PHP_SAPI !== 'cli') { fwrite(STDERR, "Nur CLI\n"); exit(1); }
foreach (['DB_HOST','DB_DATABASE','DB_USER','DB_PASSWORD','HOGCARE_BOOTSTRAP_ADMIN_EMAIL','HOGCARE_BOOTSTRAP_ADMIN_PASSWORD'] as $name) {
    if (!getenv($name)) { fwrite(STDERR, "Missing $name\n"); exit(1); }
}
$email = strtolower(trim((string)getenv('HOGCARE_BOOTSTRAP_ADMIN_EMAIL')));
$password = (string)getenv('HOGCARE_BOOTSTRAP_ADMIN_PASSWORD');
$name = trim((string)(getenv('HOGCARE_BOOTSTRAP_ADMIN_NAME') ?: 'Admin'));
$tenantSlug = trim((string)(getenv('HOGCARE_BOOTSTRAP_TENANT_SLUG') ?: 'demo-ev'));
if (strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) { fwrite(STDERR, "Invalid email\n"); exit(1); }
if ($name === '' || strlen($name) > 160) { fwrite(STDERR, "Invalid name\n"); exit(1); }
if (strlen($password) < 12 || strlen($password) > 1024) { fwrite(STDERR, "Password must have 12-1024 characters\n"); exit(1); }
$pdo = new PDO(
    'mysql:host=' . getenv('DB_HOST') . ';dbname=' . getenv('DB_DATABASE') . ';charset=utf8mb4',
    getenv('DB_USER'),
    getenv('DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
);
$pdo->beginTransaction();
try {
    $tenant = $pdo->prepare('SELECT id FROM tenants WHERE slug = ? FOR UPDATE');
    $tenant->execute([$tenantSlug]);
    $tenantId = $tenant->fetchColumn();
    if ($tenantId === false) { throw new RuntimeException('Tenant not found: ' . $tenantSlug); }
    $admin = $pdo->prepare(
        "SELECT COUNT(*) FROM tenant_memberships m JOIN users u ON u.id = m.user_id
         WHERE m.tenant_id = ? AND m.role_key = 'admin' AND m.is_active = 1
           AND u.is_active = 1 AND u.password_hash IS NOT NULL"
    );
    $admin->execute([(int)$tenantId]);
    if ((int)$admin->fetchColumn() > 0) {
        $pdo->commit();
        fwrite(STDOUT, "Admin already exists, nothing changed\n");
        exit(0);
    }
    $user = $pdo->prepare('SELECT id FROM users WHERE email = ?');
    $user->execute([$email]);
    $userId = $user->fetchColumn();
    if ($userId === false) {
        $pdo->prepare('INSERT INTO users (email, password_hash, display_name) VALUES (?, ?, ?)')
            ->execute([$email, password_hash($password, PASSWORD_ARGON2ID), $name]);
        $userId = $pdo->lastInsertId();
    } else {
        // No usable admin yet: make the bootstrap account login-capable
        // instead of creating an active membership nobody can use.
        $pdo->prepare('UPDATE users SET password_hash = ?, display_name = ?, is_active = 1 WHERE id = ?')
            ->execute([password_hash($password, PASSWORD_ARGON2ID), $name, (int)$userId]);
    }
    $pdo->prepare(
        "INSERT INTO tenant_memberships (tenant_id, user_id, role_key, is_active) VALUES (?, ?, 'admin', 1)
         ON DUPLICATE KEY UPDATE role_key = 'admin', is_active = 1"
    )->execute([(int)$tenantId, (int)$userId]);
    $pdo->commit();
    fwrite(STDOUT, "Bootstrap admin created\n");
} catch (Throwable $e) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    fwrite(STDERR, 'Bootstrap failed: ' . $e->getMessage() . "\n");
    exit(1);
}
