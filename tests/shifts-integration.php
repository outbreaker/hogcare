<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/shifts-lib.php';

function shiftsIntegrationAssert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
}
function shiftsIntegrationConnection(): PDO {
    $host = getenv('DB_HOST') ?: '127.0.0.1';
    $port = getenv('DB_PORT') ?: '3306';
    $database = getenv('DB_DATABASE') ?: '';
    $user = getenv('DB_USER') ?: '';
    $password = getenv('DB_PASSWORD');
    if ($database === '' || $user === '' || $password === false) {
        throw new RuntimeException('Shift-Integration benötigt die CI-Datenbank.');
    }
    return new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $database),
        $user,
        $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
}

if (!function_exists('pcntl_fork')) {
    fwrite(STDERR, "pcntl ist für den Paralleltest erforderlich.\n");
    exit(1);
}
$db = shiftsIntegrationConnection();
$tenantId = (int)$db->query('SELECT id FROM tenants ORDER BY id LIMIT 1')->fetchColumn();
shiftsIntegrationAssert($tenantId > 0, 'CI seed tenant exists');
$suffix = bin2hex(random_bytes(6));
$membershipIds = [];
$userIds = [];
foreach (['Leitung', 'Personal A', 'Personal B'] as $index => $roleLabel) {
    $db->prepare('INSERT INTO users (email, display_name, is_active) VALUES (?, ?, 1)')
        ->execute(["shift-test-$suffix-$index@example.invalid", "Test Schicht $roleLabel"]);
    $userIds[] = (int)$db->lastInsertId();
    $db->prepare(
        "INSERT INTO tenant_memberships (tenant_id, user_id, role_key, is_active)
         VALUES (?, ?, 'member', 1)"
    )->execute([$tenantId, $userIds[$index]]);
    $membershipIds[] = (int)$db->lastInsertId();
    $role = $index === 0 ? 'stationsleitung' : 'stationspersonal';
    $db->prepare('INSERT INTO membership_roles (membership_id, role_key) VALUES (?, ?)')
        ->execute([$membershipIds[$index], $role]);
}
$db->prepare(
    'INSERT INTO stations (tenant_id, slug, name, code, is_active) VALUES (?, ?, ?, ?, 1)'
)->execute([$tenantId, "shift-test-$suffix", 'Test-Schichtstation', "ST$suffix"]);
$stationId = (int)$db->lastInsertId();
$slot = hogcare_shift_create($db, $tenantId, $membershipIds[0], $userIds[0], [
    'stationId' => $stationId,
    'date' => date('Y-m-d', time() + 86400),
    'label' => 'Paralleltest',
    'startsAt' => '08:00',
    'endsAt' => '12:00',
    'capacity' => 1,
]);
$slotId = $slot['slotId'];
$db = null;

$results = [];
$children = [];
$startFile = tempnam(sys_get_temp_dir(), 'hogcare-shift-start-');
unlink($startFile);
foreach ([1, 2] as $index) {
    $resultFile = tempnam(sys_get_temp_dir(), 'hogcare-shift-result-');
    $pid = pcntl_fork();
    if ($pid === -1) {
        throw new RuntimeException('Paralleltest konnte nicht gestartet werden.');
    }
    if ($pid === 0) {
        for ($attempt = 0; $attempt < 10000 && !is_file($startFile); $attempt++) {
            usleep(1000);
        }
        if (!is_file($startFile)) {
            file_put_contents($resultFile, 'unexpected:barrier_timeout');
            exit(1);
        }
        try {
            $childDb = shiftsIntegrationConnection();
            hogcare_shift_join($childDb, $tenantId, $membershipIds[$index], $userIds[$index], $slotId);
            file_put_contents($resultFile, 'joined');
            exit(0);
        } catch (HogcareShiftException $e) {
            file_put_contents($resultFile, $e->errorCode);
            exit(0);
        } catch (Throwable $e) {
            file_put_contents($resultFile, 'unexpected:' . get_class($e));
            exit(1);
        }
    }
    $children[] = [$pid, $resultFile];
}
file_put_contents($startFile, 'go');
foreach ($children as [$pid, $resultFile]) {
    pcntl_waitpid($pid, $status);
    shiftsIntegrationAssert(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0, 'parallel worker completed');
    $results[] = (string)file_get_contents($resultFile);
    unlink($resultFile);
}
unlink($startFile);
sort($results);
shiftsIntegrationAssert($results === ['joined', 'shift_full'], 'only one participant gets the final place');
$verifyDb = shiftsIntegrationConnection();
$count = $verifyDb->prepare(
    'SELECT COUNT(*) FROM shift_participations WHERE tenant_id = ? AND slot_id = ? AND ended_at IS NULL'
);
$count->execute([$tenantId, $slotId]);
shiftsIntegrationAssert((int)$count->fetchColumn() === 1, 'one active entry remains after concurrent requests');
echo "shift integration ok\n";
