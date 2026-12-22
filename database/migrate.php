<?php
declare(strict_types=1);
/**
 * HogCare migration runner (like FeWoDashboard).
 * Migrations live in database/migrations/NNN_name.sql, applied in filename
 * order, recorded in schema_migrations, idempotent on re-run.
 * MySQL DDL implicitly commits, so a failed migration may be partially
 * applied; migrations must therefore be backward-compatible and re-runnable
 * (IF NOT EXISTS / additive changes). Fail-closed on missing secrets.
 * Env: DB_HOST, DB_DATABASE, DB_USER, DB_PASSWORD (MySQL).
 * Tests may set DB_DRIVER=sqlite, DB_DATABASE=<file>, HOGCARE_MIGRATIONS_DIR.
 */
$driver = getenv('DB_DRIVER') ?: 'mysql';
$dir = getenv('HOGCARE_MIGRATIONS_DIR') ?: __DIR__ . '/migrations';
if ($driver === 'sqlite') {
    $file = getenv('DB_DATABASE');
    if (!$file) { fwrite(STDERR, "Missing DB_DATABASE\n"); exit(1); }
    $pdo = new PDO('sqlite:' . $file);
} elseif ($driver === 'mysql') {
    foreach (['DB_HOST','DB_DATABASE','DB_USER','DB_PASSWORD'] as $name) {
        if (!getenv($name)) { fwrite(STDERR, "Missing $name\n"); exit(1); }
    }
    $pdo = new PDO(
        'mysql:host=' . getenv('DB_HOST') . ';dbname=' . getenv('DB_DATABASE') . ';charset=utf8mb4',
        getenv('DB_USER'), getenv('DB_PASSWORD')
    );
} else { fwrite(STDERR, "Unsupported DB_DRIVER\n"); exit(1); }
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (version VARCHAR(255) PRIMARY KEY, applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP)');
$files = glob($dir . '/*.sql') ?: [];
sort($files, SORT_STRING);
foreach ($files as $file) {
    $version = basename($file);
    if (!preg_match('/^\d{3}_[a-z0-9_]+\.sql$/', $version)) {
        fwrite(STDERR, "Invalid migration name: $version\n"); exit(1);
    }
    $check = $pdo->prepare('SELECT 1 FROM schema_migrations WHERE version = ?');
    $check->execute([$version]);
    if ($check->fetchColumn()) { continue; }
    $sql = (string)file_get_contents($file);
    // Strip line comments, then split statements. Migrations must not contain
    // semicolons inside string literals or stored procedures.
    $sql = preg_replace('/^\s*--.*$/m', '', $sql);
    try {
        if ($driver === 'sqlite') { $pdo->beginTransaction(); }
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
            $pdo->exec($stmt);
        }
        $pdo->prepare('INSERT INTO schema_migrations (version) VALUES (?)')->execute([$version]);
        if ($pdo->inTransaction()) { $pdo->commit(); }
        fwrite(STDOUT, "Applied $version\n");
    } catch (Throwable $e) {
        try { if ($pdo->inTransaction()) { $pdo->rollBack(); } } catch (Throwable) {}
        fwrite(STDERR, "Migration $version failed: " . $e->getMessage() . "\n");
        exit(1);
    }
}
fwrite(STDOUT, "Migrations up to date\n");
