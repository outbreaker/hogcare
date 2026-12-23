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
if ((int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() !== 0) {
    fwrite(STDERR, "Bootstrap-Integrationstest benötigt eine leere Benutzertabelle.\n");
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
if ($query->fetchAll() !== $rows || (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() !== 1) {
    throw new RuntimeException('Bootstrap-Integrationstest: vorhandener Admin wurde verändert.');
}
echo "bootstrap admin integration ok\n";
