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
        // Fail-closed recovery (PR #88): a migration may have dropped the
        // append-only audit triggers before failing (e.g. 010 backfill or
        // CREATE TRIGGER error). Recreate any missing trigger on this
        // connection, while a LOCK TABLES write lock from the migration is
        // still held, so audit_events is never left mutable when the lock
        // is released at process exit. Existing triggers are left alone.
        if ($driver === 'mysql') {
            $restoreAuditTriggers = static function () use ($pdo): void {
                $table = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_events'")->fetchColumn();
                if (!$table) { return; }
                foreach (['UPDATE' => 'trg_audit_events_no_update', 'DELETE' => 'trg_audit_events_no_delete'] as $event => $name) {
                    $exists = $pdo->query("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = '$name'")->fetchColumn();
                    if (!$exists) {
                        $pdo->exec("CREATE TRIGGER $name BEFORE $event ON audit_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_events is append-only'");
                    }
                }
            };
            try {
                $restoreAuditTriggers();
            } catch (Throwable) {
                // Retry once after releasing a possibly held table lock.
                try { $pdo->exec('UNLOCK TABLES'); } catch (Throwable) {}
                try { $restoreAuditTriggers(); } catch (Throwable) {}
            }
            try { $pdo->exec('UNLOCK TABLES'); } catch (Throwable) {}
        }
        try { if ($pdo->inTransaction()) { $pdo->rollBack(); } } catch (Throwable) {}
        fwrite(STDERR, "Migration $version failed: " . $e->getMessage() . "\n");
        exit(1);
    }
}
fwrite(STDOUT, "Migrations up to date\n");
