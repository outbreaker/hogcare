<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/teams-lib.php';
require_once __DIR__ . '/../public/api/case-history-lib.php';

$dsn = getenv('HOGCARE_RACE_DSN');
if (!$dsn || !extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "Set HOGCARE_RACE_DSN to a disposable MySQL instance (root, empty password).\n");
    exit(1);
}
$connect = static fn(): PDO => new PDO($dsn, 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$actor = ['id' => 1, 'membershipId' => 1, 'userId' => 1, 'tenantId' => 1,
    'roles' => ['admin'], 'permissions' => ['*']];
$mutate = static function (PDO $db, string $kind) use ($actor): void {
    if ($kind === 'teams') {
        hogcare_teams_create($db, $actor, 'Demo Race');
        return;
    }
    $predicate = static fn(): array => [
        'phase' => 'station', 'canRead' => true, 'canWrite' => true,
        'canCorrectOwn' => true, 'canCorrectAny' => true,
    ];
    hogcare_history_create($db, 1, $actor, 1, [
        'entryType' => 'weight', 'entryKind' => 'normal', 'occurredAt' => '2026-12-24 09:00:00',
        'weightGrams' => 400, 'foodText' => null, 'amountValue' => null, 'amountUnit' => null,
        'excretionStatus' => null, 'note' => null, 'correctsEntryId' => null,
        'correctionReason' => null, 'idempotencyKey' => 'demo-concurrent-history',
    ], $predicate);
};
if (($argv[1] ?? null) === '--child') {
    $db = $connect();
    $db->exec('USE `' . $argv[2] . '`');
    echo "attempting\n";
    flush();
    try {
        if ($argv[3] === 'offboard') {
            $db->beginTransaction();
            if (hogcare_write_actor($db, 1, 1, 1) === null) { throw new RuntimeException('missing actor'); }
            $db->exec('UPDATE tenant_memberships SET is_active = 0 WHERE id = 1');
            $db->exec('DELETE FROM membership_roles WHERE membership_id = 1');
            $db->exec('UPDATE users SET is_active = 0 WHERE id = 1');
            $db->commit();
            echo "offboarded\n";
        } else {
            $mutate($db, $argv[3]);
            fwrite(STDERR, "mutation incorrectly succeeded after revocation\n");
            exit(1);
        }
    } catch (Throwable $e) {
        $expected = $argv[3] === 'teams'
            ? $e instanceof HogcareTeamsException && $e->status === 404
            : $argv[3] === 'history' && $e instanceof RuntimeException && $e->getMessage() === 'history_forbidden';
        if (!$expected || $e instanceof PDOException) {
            fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
            exit(1);
        }
        echo "denied\n";
    }
    exit(0);
}
$db = $connect();
$schema = 'hogcare_write_race_' . getmypid();
$db->exec("CREATE DATABASE `$schema`");
$db->exec("USE `$schema`");
$process = null;
try {
    $db->exec('CREATE TABLE tenants (id BIGINT PRIMARY KEY) ENGINE=InnoDB');
    $db->exec('CREATE TABLE users (id BIGINT PRIMARY KEY, is_active BOOLEAN NOT NULL, display_name VARCHAR(100)) ENGINE=InnoDB');
    $db->exec('CREATE TABLE tenant_memberships (id BIGINT PRIMARY KEY, tenant_id BIGINT, user_id BIGINT,
        is_active BOOLEAN NOT NULL, offboard_label VARCHAR(100), offboarded_at DATETIME NULL) ENGINE=InnoDB');
    $db->exec('CREATE TABLE membership_roles (membership_id BIGINT, role_key VARCHAR(50),
        PRIMARY KEY (membership_id, role_key)) ENGINE=InnoDB');
    $db->exec('CREATE TABLE teams (id BIGINT PRIMARY KEY AUTO_INCREMENT, tenant_id BIGINT,
        name VARCHAR(160), is_active BOOLEAN NOT NULL) ENGINE=InnoDB');
    $db->exec('CREATE TABLE cases (id BIGINT PRIMARY KEY, tenant_id BIGINT) ENGINE=InnoDB');
    $db->exec("CREATE TABLE case_history_entries (
        id BIGINT PRIMARY KEY AUTO_INCREMENT, tenant_id BIGINT, case_id BIGINT,
        entry_type VARCHAR(50), entry_kind VARCHAR(50), occurred_at DATETIME,
        recorded_at DATETIME DEFAULT CURRENT_TIMESTAMP, author_membership_id BIGINT,
        phase_snapshot VARCHAR(50), weight_grams INT, food_text TEXT, amount_value DECIMAL(10,3),
        amount_unit VARCHAR(50), excretion_status VARCHAR(50), note TEXT, corrects_entry_id BIGINT,
        correction_reason TEXT, idempotency_key VARCHAR(100), UNIQUE (tenant_id,idempotency_key)
    ) ENGINE=InnoDB");
    $db->exec('INSERT INTO tenants VALUES (1)');
    $db->exec("INSERT INTO users VALUES (1,1,'Demo Actor')");
    $db->exec('INSERT INTO tenant_memberships VALUES (1,1,1,1,NULL,NULL)');
    $db->exec("INSERT INTO membership_roles VALUES (1,'admin')");
    $db->exec('INSERT INTO cases VALUES (1,1)');
    $start = static function (string $kind) use ($schema, &$process): array {
        $pipes = [];
        $process = proc_open([PHP_BINARY, __FILE__, '--child', $schema, $kind],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) { throw new RuntimeException('child_start_failed'); }
        fclose($pipes[0]);
        if (fgets($pipes[1]) !== "attempting\n") { throw new RuntimeException('child_not_ready'); }
        return $pipes;
    };
    $waitForLock = static function () use ($db, $schema): void {
        $monitor = new PDO(getenv('HOGCARE_RACE_DSN'), 'root', '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $deadline = microtime(true) + 5;
        do {
            $stmt = $monitor->prepare('SELECT COUNT(*) FROM performance_schema.data_lock_waits w
                JOIN performance_schema.data_locks l ON l.ENGINE_LOCK_ID = w.REQUESTING_ENGINE_LOCK_ID
                WHERE l.OBJECT_SCHEMA = ? AND l.OBJECT_NAME = ?');
            $stmt->execute([$schema, 'tenants']);
            $count = (int)$stmt->fetchColumn();
            if ($count > 0) { return; }
            usleep(50000);
        } while (microtime(true) < $deadline);
        throw new RuntimeException('did_not_observe_tenant_lock_wait');
    };
    $finish = static function (array $pipes, string $expected) use (&$process): void {
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        $process = null;
        if ($status !== 0 || trim($output) !== $expected) {
            throw new RuntimeException("child failed: $status $output $error");
        }
    };
    foreach (['teams', 'history'] as $kind) {
        $db->exec('UPDATE users SET is_active = 1');
        $db->exec('UPDATE tenant_memberships SET is_active = 1');
        $db->exec("INSERT IGNORE INTO membership_roles VALUES (1,'admin')");
        $db->beginTransaction();
        if (hogcare_write_actor($db, 1, 1, 1) === null) { throw new RuntimeException('missing actor'); }
        $db->exec('UPDATE tenant_memberships SET is_active = 0');
        $db->exec('DELETE FROM membership_roles');
        $db->exec('UPDATE users SET is_active = 0');
        $pipes = $start($kind);
        $waitForLock();
        $db->commit();
        $finish($pipes, 'denied');
        if ((int)$db->query('SELECT COUNT(*) FROM ' . ($kind === 'teams' ? 'teams' : 'case_history_entries'))->fetchColumn() !== 0) {
            throw new RuntimeException('write_after_revocation');
        }
    }
    // Reverse order: an authorized writer holding the actor lock commits
    // before offboarding can commit; revocation never overtakes that write.
    $db->exec('UPDATE users SET is_active = 1');
    $db->exec('UPDATE tenant_memberships SET is_active = 1');
    $db->exec("INSERT INTO membership_roles VALUES (1,'admin')");
    $db->beginTransaction();
    hogcare_write_actor($db, 1, 1, 1);
    $pipes = $start('offboard');
    $waitForLock();
    hogcare_teams_create($db, $actor, 'Demo Before Offboard');
    $db->commit();
    $finish($pipes, 'offboarded');
    if ((int)$db->query('SELECT COUNT(*) FROM teams')->fetchColumn() !== 1
        || (int)$db->query('SELECT is_active FROM tenant_memberships WHERE id = 1')->fetchColumn() !== 0) {
        throw new RuntimeException('incorrect_reverse_order');
    }
    echo "MySQL write revocation races ok (history/team stale snapshots, reverse ordering)\n";
} finally {
    if ($db->inTransaction()) { $db->rollBack(); }
    if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    $db->exec("DROP DATABASE `$schema`");
}
