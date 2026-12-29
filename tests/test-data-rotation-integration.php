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
    ->execute(['["faelle","plaetze"]', (int)$user['membership_id']]);
$db->prepare('INSERT IGNORE INTO membership_roles (membership_id, role_key) VALUES (?, ?)')
    ->execute([(int)$user['membership_id'], 'stationsleitung']);
$roleRows = $db->prepare('SELECT role_key FROM membership_roles WHERE membership_id = ? ORDER BY role_key');
$roleRows->execute([(int)$user['membership_id']]);
$expectedRoles = $roleRows->fetchAll(PDO::FETCH_COLUMN);
$oldCaseCount = $db->prepare('SELECT COUNT(*) FROM cases WHERE tenant_id = ?');

putenv('HOGCARE_ENVIRONMENT=dev');
putenv('HOGCARE_TEST_RESET_ENABLED=true');
putenv('HOGCARE_RESET_CONFIRMATION=RESET');
// Exakte Reset-Allowlist getrennt von den DB-Secrets: nur dieses
// eine Host/Datenbank-Ziel darf rotiert werden.
putenv('HOGCARE_RESET_ALLOWED_TARGET=' . getenv('DB_HOST') . '/' . getenv('DB_DATABASE'));
$script = dirname(__DIR__) . '/scripts/rotate-demo-tenant.php';
for ($run = 1; $run <= 2; $run++) {
    // Baseline je Lauf neu setzen: Im zweiten Lauf ist die Quelle
    // der im ersten Lauf erzeugte Mandant (9 Fälle statt Seed-Stand),
    // und die zu prüfende alte Membership ist die des Quellmandanten.
    $oldCaseCount->execute([$sourceId]);
    $oldCasesBefore = (int)$oldCaseCount->fetchColumn();
    $sourceMembership = $db->prepare(
        'SELECT id FROM tenant_memberships WHERE tenant_id = ? AND user_id = ?'
    );
    $sourceMembership->execute([$sourceId, (int)$user['id']]);
    $sourceMembershipId = (int)$sourceMembership->fetchColumn();
    rotationCheck($sourceMembershipId > 0, "source membership exists on run $run");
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
    rotationCheck(str_contains((string)$stdout, 'cases: 9'), "rotation run $run reports nine cases");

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
          (SELECT COUNT(*) FROM case_finder_details WHERE tenant_id = ?) AS finders,
          (SELECT COUNT(*) FROM case_person_details WHERE tenant_id = ?) AS persons,
          (SELECT COUNT(*) FROM places WHERE tenant_id = ?) AS places,
          (SELECT COUNT(*) FROM place_purposes WHERE tenant_id = ?) AS purposes'
    );
    $counts->execute(array_fill(0, 8, $activeId));
    $seedCounts = $counts->fetch();
    rotationCheck(array_map('intval', $seedCounts) === [
        'stations' => 2, 'teams' => 2, 'cases' => 9, 'assignments' => 9,
        'finders' => 9, 'persons' => 18, 'places' => 8, 'purposes' => 10,
    ], "new tenant has exact baseline counts on run $run");
    $phases = $db->prepare('SELECT DISTINCT phase FROM case_assignments WHERE tenant_id = ? ORDER BY phase');
    $phases->execute([$activeId]);
    rotationCheck($phases->fetchAll(PDO::FETCH_COLUMN) === ['aussen', 'innen', 'station', 'tierarzt'],
        "station, both caregiver and vet case types are present on run $run");
    $seedShape = $db->prepare(
        "SELECT
          (SELECT COUNT(*) FROM case_assignments a
             JOIN place_purposes pp ON pp.place_id = a.place_id AND pp.tenant_id = a.tenant_id
            WHERE a.tenant_id = ? AND a.ended_at IS NULL AND pp.purpose = 'winterschlaf') AS wintering,
          (SELECT COUNT(*) FROM case_assignments
            WHERE tenant_id = ? AND phase = 'tierarzt' AND place_id IS NULL AND ended_at IS NULL) AS vet,
          (SELECT COUNT(*) FROM cases
            WHERE tenant_id = ? AND status = 'abgeschlossen' AND closure_type = 'auswilderung'
              AND closed_at IS NOT NULL AND closed_by_membership_id IS NOT NULL) AS completed,
          (SELECT COUNT(*) FROM case_assignments
            WHERE tenant_id = ? AND ended_at IS NOT NULL AND end_reason = 'abschluss') AS ended,
          (SELECT COUNT(*) FROM case_finder_details
            WHERE tenant_id = ? AND finder_contact LIKE '%@example.invalid'
              AND delivered_by IS NOT NULL AND delivered_by <> '') AS finder_contacts,
          (SELECT COUNT(DISTINCT purpose) FROM place_purposes WHERE tenant_id = ?) AS purpose_kinds,
          (SELECT COALESCE(SUM(occupied_count), 0) FROM places WHERE tenant_id = ?) AS occupied,
          (SELECT COUNT(*) FROM case_assignments
            WHERE tenant_id = ? AND ended_at IS NULL AND place_id IS NOT NULL) AS placed_active"
    );
    $seedShape->execute(array_fill(0, 8, $activeId));
    $shape = array_map('intval', $seedShape->fetch());
    rotationCheck($shape['wintering'] === 1, "one active wintering case on run $run");
    rotationCheck($shape['vet'] === 1, "one active vet case without place on run $run");
    rotationCheck($shape['completed'] === 1 && $shape['ended'] === 1,
        "one completed case with ended assignment on run $run");
    rotationCheck($shape['finder_contacts'] === 9,
        "all cases carry synthetic finder contact and deliverer on run $run");
    rotationCheck($shape['purpose_kinds'] === 5,
        "places cover box/gehege/raum/aussengehege/winterschlaf on run $run");
    rotationCheck($shape['occupied'] === $shape['placed_active'] && $shape['occupied'] === 7,
        "place occupancy matches active placed assignments on run $run");
    $teamRoles = $db->prepare(
        "SELECT t.name,
                SUM(tm.team_role = 'leader') AS leaders,
                SUM(tm.team_role = 'deputy') AS deputies,
                SUM(tm.team_role = 'member') AS members
         FROM teams t JOIN team_members tm ON tm.team_id = t.id AND tm.tenant_id = t.tenant_id
         WHERE t.tenant_id = ? GROUP BY t.id, t.name ORDER BY t.name"
    );
    $teamRoles->execute([$activeId]);
    $rosters = $teamRoles->fetchAll();
    rotationCheck(count($rosters) === 2, "two teams seeded on run $run");
    foreach ($rosters as $roster) {
        rotationCheck((int)$roster['leaders'] === 1 && (int)$roster['deputies'] === 1,
            "team {$roster['name']} has exactly one leader and one deputy on run $run");
    }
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
    $oldMembership->execute([$sourceMembershipId]);
    rotationCheck((int)$oldMembership->fetchColumn() === 0, 'archived tenant membership is inactive');
    $sourceId = $activeId;
}

echo "test-data rotation integration ok\n";
