<?php
declare(strict_types=1);

if (getenv('GITHUB_ACTIONS') !== 'true'
    || getenv('DB_HOST') !== '127.0.0.1'
    || getenv('DB_DATABASE') !== 'hogcare_demo') {
    fwrite(STDERR, "Bootstrap-Integrationstest benötigt die isolierte CI-Datenbank.\n");
    exit(1);
}

$db = new PDO(
    'mysql:host=127.0.0.1;dbname=hogcare_demo;charset=utf8mb4',
    getenv('DB_USER'),
    getenv('DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);
// CI hat Migrationen und Demo-Seed zweimal ausgeführt: genau die acht
// fiktiven Demo-Personen (sechs Fachrollen, Mehrfachrolle, inaktiv)
// ohne Passwort und ohne Admin-Rolle, keine
// Duplikate, keine fremden Nutzer (Issue #12).
$demoCounts = [
    'users' => "SELECT COUNT(*) FROM users WHERE email LIKE 'demo-%@example.invalid'",
    'users_with_password' => "SELECT COUNT(*) FROM users WHERE email LIKE 'demo-%@example.invalid' AND password_hash IS NOT NULL",
    'all_users' => 'SELECT COUNT(*) FROM users',
    'stations' => "SELECT COUNT(*) FROM stations s JOIN tenants t ON t.id = s.tenant_id WHERE t.slug = 'demo-ev'",
    'memberships' => "SELECT COUNT(*) FROM tenant_memberships m JOIN tenants t ON t.id = m.tenant_id JOIN users u ON u.id = m.user_id WHERE t.slug = 'demo-ev' AND u.email LIKE 'demo-%@example.invalid' AND m.is_active = 1",
    'roles' => "SELECT COUNT(*) FROM membership_roles mr JOIN tenant_memberships m ON m.id = mr.membership_id JOIN tenants t ON t.id = m.tenant_id JOIN users u ON u.id = m.user_id WHERE t.slug = 'demo-ev' AND u.email LIKE 'demo-%@example.invalid'",
    'admin_roles' => "SELECT COUNT(*) FROM membership_roles mr JOIN tenant_memberships m ON m.id = mr.membership_id JOIN users u ON u.id = m.user_id WHERE u.email LIKE 'demo-%@example.invalid' AND mr.role_key = 'admin'",
    'teams' => "SELECT COUNT(*) FROM teams te JOIN tenants t ON t.id = te.tenant_id WHERE t.slug = 'demo-ev' AND te.name LIKE 'Demo-Team %'",
    'team_members' => "SELECT COUNT(*) FROM team_members tm JOIN tenants t ON t.id = tm.tenant_id WHERE t.slug = 'demo-ev'",
    'places' => "SELECT COUNT(*) FROM places p JOIN tenants t ON t.id = p.tenant_id WHERE t.slug = 'demo-ev' AND p.name LIKE 'Demo-Platz %'",
    'place_purposes' => "SELECT COUNT(*) FROM place_purposes pp JOIN tenants t ON t.id = pp.tenant_id WHERE t.slug = 'demo-ev'",
    'cases' => "SELECT COUNT(*) FROM cases c JOIN tenants t ON t.id = c.tenant_id WHERE t.slug = 'demo-ev' AND c.idempotency_key LIKE 'demo-case-%'",
    'finder_details' => "SELECT COUNT(*) FROM case_finder_details f JOIN cases c ON c.id = f.case_id JOIN tenants t ON t.id = c.tenant_id WHERE t.slug = 'demo-ev' AND c.idempotency_key LIKE 'demo-case-%'",
];
$expectedDemoCounts = [
    'users' => 8, 'users_with_password' => 0, 'all_users' => 8,
    'stations' => 2, 'memberships' => 7, 'roles' => 9,
    'admin_roles' => 0, 'teams' => 2, 'team_members' => 5,
    'places' => 3, 'place_purposes' => 5, 'cases' => 3, 'finder_details' => 3,
];
foreach ($demoCounts as $key => $sql) {
    if ((int)$db->query($sql)->fetchColumn() !== $expectedDemoCounts[$key]) {
        fwrite(STDERR, "Demo-Seed ist nicht idempotent oder unvollständig: $key\n");
        exit(1);
    }
}

// Zeilen statt nur Summen: exakte Zuordnung Slug/Name/Code, Person/Rolle
// (Mitgliedschaft und membership_roles) und Person/Team/Team-Rolle.
// Der Tierarzt fehlt in der Team-Map und darf kein Team haben.
$demoStations = [];
foreach ($db->query(
    "SELECT s.slug, s.name, s.code FROM stations s
     JOIN tenants t ON t.id = s.tenant_id WHERE t.slug = 'demo-ev' ORDER BY s.slug"
) as $row) {
    $demoStations[$row['slug']] = [$row['name'], $row['code']];
}
if ($demoStations !== [
    'demo-nebenstation' => ['Demo-Nebenstation', 'DEMO2'],
    'demo-station' => ['Demo-Station', 'DEMO'],
]) {
    fwrite(STDERR, "Demo-Seed: Stationen falsch zugeordnet.\n");
    exit(1);
}
$demoRoles = [];
foreach ($db->query(
    "SELECT u.email, m.role_key AS membership_role, mr.role_key AS role_key
     FROM membership_roles mr
     JOIN tenant_memberships m ON m.id = mr.membership_id
     JOIN tenants t ON t.id = m.tenant_id
     JOIN users u ON u.id = m.user_id
     WHERE t.slug = 'demo-ev' AND u.email LIKE 'demo-%@example.invalid'
     ORDER BY u.email, mr.role_key"
) as $row) {
    $demoRoles[$row['email']][0] = $row['membership_role'];
    $demoRoles[$row['email']][1][] = $row['role_key'];
}
if ($demoRoles !== [
    'demo-aussen@example.invalid' => ['aussenpaeppler', ['aussenpaeppler']],
    'demo-inaktiv@example.invalid' => ['stationspersonal', ['stationspersonal']],
    'demo-innen@example.invalid' => ['innenpaeppler', ['innenpaeppler']],
    'demo-labor@example.invalid' => ['labor', ['labor']],
    'demo-leitung@example.invalid' => ['stationsleitung', ['stationsleitung']],
    'demo-multi@example.invalid' => ['innenpaeppler', ['innenpaeppler', 'labor']],
    'demo-station@example.invalid' => ['stationspersonal', ['stationspersonal']],
    'demo-tierarzt@example.invalid' => ['tierarzt', ['tierarzt']],
]) {
    fwrite(STDERR, "Demo-Seed: Rollen falsch zugeordnet.\n");
    exit(1);
}
$demoTeamMembers = [];
foreach ($db->query(
    "SELECT u.email, te.name AS team_name, tm.team_role
     FROM team_members tm
     JOIN tenants t ON t.id = tm.tenant_id
     JOIN teams te ON te.id = tm.team_id
     JOIN tenant_memberships m ON m.id = tm.membership_id
     JOIN users u ON u.id = m.user_id
     WHERE t.slug = 'demo-ev' ORDER BY u.email"
) as $row) {
    $demoTeamMembers[$row['email']] = [$row['team_name'], $row['team_role']];
}
if ($demoTeamMembers !== [
    'demo-aussen@example.invalid' => ['Demo-Team Pflege', 'deputy'],
    'demo-innen@example.invalid' => ['Demo-Team Pflege', 'leader'],
    'demo-labor@example.invalid' => ['Demo-Team Pflege', 'member'],
    'demo-leitung@example.invalid' => ['Demo-Team Station', 'leader'],
    'demo-station@example.invalid' => ['Demo-Team Station', 'member'],
] || isset($demoTeamMembers['demo-tierarzt@example.invalid'])) {
    fwrite(STDERR, "Demo-Seed: Team-Mitgliedschaften falsch zugeordnet.\n");
    exit(1);
}

$email = 'bootstrap-ci@example.invalid';
$password = 'bootstrap-ci-test-password';
$name = 'Bootstrap CI';
$env = array_merge(getenv(), [
    'HOGCARE_ADMIN_EMAIL' => $email,
    'HOGCARE_ADMIN_PASSWORD' => $password,
    'HOGCARE_ADMIN_NAME' => $name,
    'HOGCARE_BOOTSTRAP_TENANT_SLUG' => 'demo-ev',
]);

function runBootstrap(array $env): string {
    $process = proc_open(
        ['bash', 'scripts/bootstrap-deploy-admin.sh'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        __DIR__ . '/..',
        $env
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Bootstrap-Integrationstest konnte den Prozess nicht starten.');
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || $stderr !== '') {
        throw new RuntimeException('Bootstrap-Integrationstest: Deploy-Wrapper fehlgeschlagen.');
    }
    return trim($stdout);
}

if (runBootstrap($env) !== 'Bootstrap admin created') {
    throw new RuntimeException('Bootstrap-Integrationstest: Admin wurde nicht angelegt.');
}
$query = $db->prepare(
    "SELECT u.id, u.password_hash, u.display_name, u.is_active, m.role_key, m.is_active AS membership_active,
            t.slug, mr.role_key AS extra_role
     FROM users u
     JOIN tenant_memberships m ON m.user_id = u.id
     JOIN tenants t ON t.id = m.tenant_id
     LEFT JOIN membership_roles mr ON mr.membership_id = m.id AND mr.role_key = 'admin'
     WHERE u.email = ?"
);
$query->execute([$email]);
$rows = $query->fetchAll();
if (count($rows) !== 1 || $rows[0]['display_name'] !== $name
    || (int)$rows[0]['is_active'] !== 1 || (int)$rows[0]['membership_active'] !== 1
    || $rows[0]['slug'] !== 'demo-ev' || $rows[0]['role_key'] !== 'admin'
    || $rows[0]['extra_role'] !== 'admin' || !password_verify($password, $rows[0]['password_hash'])) {
    throw new RuntimeException('Bootstrap-Integrationstest: gespeicherter Admin ist ungültig.');
}

$env['HOGCARE_ADMIN_PASSWORD'] = 'different-ci-test-password';
$env['HOGCARE_ADMIN_NAME'] = 'Different CI Name';
if (runBootstrap($env) !== 'Admin already exists, nothing changed') {
    throw new RuntimeException('Bootstrap-Integrationstest: vorhandener Admin nicht übersprungen.');
}
$query->execute([$email]);
if ($query->fetchAll() !== $rows || (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() !== 9) {
    throw new RuntimeException('Bootstrap-Integrationstest: vorhandener Admin wurde verändert.');
}
echo "bootstrap admin integration ok\n";
