<?php
declare(strict_types=1);

function rotationCheck(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
}

foreach (['DB_HOST', 'DB_DATABASE', 'DB_USER', 'DB_PASSWORD'] as $key) {
    if (getenv($key) === false || getenv($key) === '') {
        fwrite(STDERR, "Reset integration test requires database environment.\n");
        exit(1);
    }
}
$db = new PDO(
    'mysql:host=' . getenv('DB_HOST') . ';dbname=' . getenv('DB_DATABASE') . ';charset=utf8mb4',
    getenv('DB_USER'),
    getenv('DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);
$sourceId = (int)$db->query("SELECT id FROM tenants WHERE slug = 'demo-ev'")->fetchColumn();
rotationCheck($sourceId > 0, 'seeded demo tenant exists');

$user = $db->query(
    "SELECT u.id, m.id AS membership_id FROM users u
     JOIN tenant_memberships m ON m.user_id = u.id AND m.tenant_id = $sourceId
     WHERE u.email = 'demo-leitung@example.invalid'"
)->fetch();
rotationCheck($user !== false, 'demo role account exists');
$passwordHash = password_hash('integration-only', PASSWORD_DEFAULT);
$db->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([$passwordHash, (int)$user['id']]);
$db->prepare("UPDATE tenant_memberships SET mobile_nav_order = ? WHERE id = ?")
    ->execute(['[\"faelle\",\"plaetze\"]', (int)$user['membership_id']]);
$db->prepare('INSERT IGNORE INTO membership_roles (membership_id, role_key) VALUES (?, ?)')
    ->execute([(int)$user['membership_id'], 'stationsleitung']);
$roleRows = $db->prepare('SELECT role_key FROM membership_roles WHERE membership_id = ? ORDER BY role_key');
$roleRows->execute([(int)$user['membership_id']]);
$expectedRoles = $roleRows->fetchAll(PDO::FETCH_COLUMN);
$oldCaseCount = $db->prepare('SELECT COUNT(*) FROM cases WHERE tenant_id = ?');
$oldCaseCount->execute([$sourceId]);
$oldCasesBefore = (int)$oldCaseCount->fetchColumn();

putenv('HOGCARE_ENVIRONMENT=dev');
putenv('HOGCARE_TEST_RESET_ENABLED=true');
putenv('HOGCARE_RESET_CONFIRMATION=RESET');
$script = dirname(__DIR__) . '/scripts/rotate-demo-tenant.php';
for ($run = 1; $run <= 2; $run++) {
    $pipes = [];
    $process = proc_open([PHP_BINARY, $script],
        [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, dirname(__DIR__));
    rotationCheck(is_resource($process), 'reset CLI starts');
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    rotationCheck($status === 0, "rotation run $run succeeds without logging secret values: " . (string)$stderr);
    rotationCheck(str_contains((string)$stdout, 'cases: 6'), "rotation run $run reports six cases");

    $activeId = (int)$db->query("SELECT id FROM tenants WHERE slug = 'demo-ev'")->fetchColumn();
    rotationCheck($activeId !== $sourceId, "rotation run $run creates a fresh tenant");
    $copied = $db->prepare(
        'SELECT m.id, m.mobile_nav_order, u.password_hash
         FROM tenant_memberships m JOIN users u ON u.id = m.user_id
         WHERE m.tenant_id = ? AND m.user_id = ?'
    );
    $copied->execute([$activeId, (int)$user['id']]);
    $newMembership = $copied->fetch();
    rotationCheck($newMembership !== false, 'user membership is copied');
    rotationCheck(hash_equals($passwordHash, (string)$newMembership['password_hash']), 'user password hash is unchanged');
    rotationCheck($newMembership['mobile_nav_order'] === '["faelle","plaetze"]', 'personal navigation setting is copied');
    $newRoles = $db->prepare('SELECT role_key FROM membership_roles WHERE membership_id = ? ORDER BY role_key');
    $newRoles->execute([(int)$newMembership['id']]);
    rotationCheck($newRoles->fetchAll(PDO::FETCH_COLUMN) === $expectedRoles, 'all user roles are copied');

    $counts = $db->prepare(
        'SELECT
          (SELECT COUNT(*) FROM stations WHERE tenant_id = ?) AS stations,
          (SELECT COUNT(*) FROM teams WHERE tenant_id = ?) AS teams,
          (SELECT COUNT(*) FROM cases WHERE tenant_id = ?) AS cases,
          (SELECT COUNT(*) FROM case_assignments WHERE tenant_id = ?) AS assignments,
          (SELECT COUNT(*) FROM case_finder_details WHERE tenant_id = ?) AS finders'
    );
    $counts->execute([$activeId, $activeId, $activeId, $activeId, $activeId]);
    $seedCounts = $counts->fetch();
    rotationCheck(array_map('intval', $seedCounts) === [
        'stations' => 2, 'teams' => 2, 'cases' => 6, 'assignments' => 6, 'finders' => 6,
    ], "new tenant has exact baseline counts on run $run");
    $phases = $db->prepare('SELECT DISTINCT phase FROM case_assignments WHERE tenant_id = ? ORDER BY phase');
    $phases->execute([$activeId]);
    rotationCheck($phases->fetchAll(PDO::FETCH_COLUMN) === ['aussen', 'innen', 'station'],
        "station and both caregiver case types are present on run $run");
    $archived = $db->prepare(
        'SELECT slug, name FROM tenants WHERE id = ?'
    );
    $archived->execute([$sourceId]);
    $archive = $archived->fetch();
    rotationCheck($archive !== false && str_starts_with((string)$archive['slug'], 'demo-ev-archived-'),
        'previous tenant remains archived');
    $oldCaseCount->execute([$sourceId]);
    rotationCheck((int)$oldCaseCount->fetchColumn() === $oldCasesBefore, 'archived cases remain unchanged');
    $oldMembership = $db->prepare('SELECT is_active FROM tenant_memberships WHERE id = ?');
    $oldMembership->execute([(int)$user['membership_id']]);
    rotationCheck((int)$oldMembership->fetchColumn() === 0, 'archived tenant membership is inactive');
    $sourceId = $activeId;
}

echo "test-data rotation integration ok\n";
