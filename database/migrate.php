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
        $auditRecoveryFailed = false;
        if ($driver === 'mysql') {
            // Returns true only when both append-only triggers are
            // verified present on audit_events afterwards (or the
            // table does not exist yet). A same-named trigger on a
            // different table does not count.
            $restoreAuditTriggers = static function () use ($pdo): bool {
                $table = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_events'")->fetchColumn();
                if (!$table) { return true; }
                foreach (['UPDATE' => 'trg_audit_events_no_update', 'DELETE' => 'trg_audit_events_no_delete'] as $event => $name) {
                    $exists = $pdo->query("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = '$name' AND EVENT_OBJECT_TABLE = 'audit_events' AND EVENT_MANIPULATION = '$event'")->fetchColumn();
                    if (!$exists) {
                        $pdo->exec("CREATE TRIGGER $name BEFORE $event ON audit_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_events is append-only'");
                    }
                }
                $count = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = 'audit_events' AND TRIGGER_NAME IN ('trg_audit_events_no_update', 'trg_audit_events_no_delete')")->fetchColumn();
                return $count === 2;
            };
            $recoveryError = null;
            $recovered = false;
            $delayMs = max(0, (int)(getenv('HOGCARE_AUDIT_RECOVERY_DELAY_MS') ?: 2000));
            for ($attempt = 1; $attempt <= 3 && !$recovered; $attempt++) {
                try {
                    $recovered = $restoreAuditTriggers();
                    if (!$recovered) { $recoveryError = 'append-only triggers still missing after restore attempt'; }
                } catch (Throwable $recoveryThrowable) {
                    $recoveryError = $recoveryThrowable->getMessage();
                    // A held LOCK TABLES may block the restore; release
                    // it before the next attempt. This is not silent:
                    // if every attempt fails, the CRITICAL path below
                    // blocks the deployment with a remediation note.
                    try { $pdo->exec('UNLOCK TABLES'); } catch (Throwable) {}
                }
                if (!$recovered && $attempt < 3 && $delayMs > 0) { usleep($delayMs * 1000); }
            }
            if ($recovered) {
                try { $pdo->exec('UNLOCK TABLES'); } catch (Throwable) {}
            } else {
                // Never silently unlock/exit as if fail-closed held:
                // audit_events may be mutable, so surface it loudly
                // and block the deployment (distinct exit code 2).
                // The table lock is released by process exit; manual
                // remediation must restore the triggers immediately.
                $auditRecoveryFailed = true;
                fwrite(STDERR, "CRITICAL: append-only audit triggers could not be restored after failed migration $version"
                    . ($recoveryError ? " ($recoveryError)" : '')
                    . ". audit_events may be mutable. Deployment blocked. Restore immediately with: "
                    . "CREATE TRIGGER trg_audit_events_no_update BEFORE UPDATE ON audit_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_events is append-only'; "
                    . "CREATE TRIGGER trg_audit_events_no_delete BEFORE DELETE ON audit_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_events is append-only';\n");
            }
        }
        try { if ($pdo->inTransaction()) { $pdo->rollBack(); } } catch (Throwable) {}
        fwrite(STDERR, "Migration $version failed: " . $e->getMessage() . "\n");
        exit($auditRecoveryFailed ? 2 : 1);
    }
}
fwrite(STDOUT, "Migrations up to date\n");
