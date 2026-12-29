<?php
declare(strict_types=1);

function assertRotation(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
}

$root = dirname(__DIR__);
$script = (string)file_get_contents($root . '/scripts/rotate-demo-tenant.php');
$workflow = (string)file_get_contents($root . '/.github/workflows/reset-testdaten.yml');

foreach (['HOGCARE_ENVIRONMENT', 'HOGCARE_TEST_RESET_ENABLED', 'RESET', 'DB_DATABASE',
    'HOGCARE_RESET_ALLOWED_TARGET'] as $guard) {
    assertRotation(str_contains($script, $guard), "Reset guard includes $guard");
}
assertRotation(!preg_match('/\b(?:DELETE\s+FROM|TRUNCATE|DROP\s+TRIGGER|CREATE\s+TRIGGER|ALTER\s+TABLE)\b/i', $script),
    'rotation does not delete records, change schema, or swap triggers');
foreach (['Demo-Team ', "'Nord'", "'Süd'", 'innenpaeppler', 'aussenpaeppler',
    'demo-nebenstation', 'case_assignments', 'mobile_nav_order', "'deputy'",
    'INSERT INTO places', 'place_purposes', 'winterschlaf', "'tierarzt'",
    'abgeschlossen', 'auswilderung', 'case_person_details', 'example.invalid',
    'finder_contact', 'delivered_by'] as $seedItem) {
    assertRotation(str_contains($script, $seedItem), "seed covers $seedItem");
}
assertRotation(str_contains($workflow, 'workflow_dispatch:'), 'workflow is manual only');
assertRotation(!preg_match('/^\s*(?:schedule|push|pull_request):/m', $workflow),
    'workflow has no scheduled, push, or PR trigger');
assertRotation(str_contains($workflow, 'environment: dev'), 'workflow uses protected dev environment');
assertRotation(str_contains($workflow, 'HOGCARE_RESET_ALLOWED_TARGET: ${{ vars.HOGCARE_RESET_ALLOWED_TARGET }}'),
    'workflow passes the separately configured reset target allowlist');
assertRotation(str_contains($workflow, 'hogcare-dev-preview'), 'workflow serializes with preview deploys');
assertRotation(str_contains($workflow, 'shared') || str_contains($workflow, 'geteilt'),
    'workflow warns that previews share the database');

$guardCases = [
    ['HOGCARE_ENVIRONMENT' => 'prod', 'HOGCARE_TEST_RESET_ENABLED' => 'true',
        'HOGCARE_RESET_CONFIRMATION' => 'RESET', 'DB_DATABASE' => 'hogcare_demo',
        'DB_HOST' => 'localhost', 'DB_USER' => 'test', 'DB_PASSWORD' => 'test-only-not-a-credential',
        'HOGCARE_RESET_ALLOWED_TARGET' => 'localhost/hogcare_demo',
        'message' => 'Testumgebung'],
    ['HOGCARE_ENVIRONMENT' => 'dev', 'HOGCARE_TEST_RESET_ENABLED' => 'true',
        'HOGCARE_RESET_CONFIRMATION' => 'RESET', 'DB_DATABASE' => 'hogcare_prod',
        'DB_HOST' => 'localhost', 'DB_USER' => 'test', 'DB_PASSWORD' => 'test-only-not-a-credential',
        'HOGCARE_RESET_ALLOWED_TARGET' => 'localhost/hogcare_demo',
        'message' => 'Datenbankname'],
    ['HOGCARE_ENVIRONMENT' => 'dev', 'HOGCARE_TEST_RESET_ENABLED' => 'true',
        'HOGCARE_RESET_CONFIRMATION' => 'reset', 'DB_DATABASE' => 'hogcare_demo',
        'DB_HOST' => 'localhost', 'DB_USER' => 'test', 'DB_PASSWORD' => 'test-only-not-a-credential',
        'HOGCARE_RESET_ALLOWED_TARGET' => 'localhost/hogcare_demo',
        'message' => 'Bestätigung'],
    ['HOGCARE_ENVIRONMENT' => 'dev', 'HOGCARE_TEST_RESET_ENABLED' => 'true',
        'HOGCARE_RESET_CONFIRMATION' => 'RESET', 'DB_DATABASE' => 'hogcare_demo',
        'DB_HOST' => 'localhost;dbname=hogcare_prod', 'DB_USER' => 'test',
        'DB_PASSWORD' => 'test-only-not-a-credential', 'message' => 'Datenbankhost'],
    // Prod-förmiges Ziel trotz *_demo-Name und neutralem Host: Die
    // exakte Allowlist (getrennt von den DB-Secrets konfiguriert)
    // kennt dieses Ziel nicht, also Abbruch vor jeder Verbindung.
    ['HOGCARE_ENVIRONMENT' => 'dev', 'HOGCARE_TEST_RESET_ENABLED' => 'true',
        'HOGCARE_RESET_CONFIRMATION' => 'RESET', 'DB_DATABASE' => 'hogcare_demo',
        'DB_HOST' => 'localhost', 'DB_USER' => 'test', 'DB_PASSWORD' => 'test-only-not-a-credential',
        'HOGCARE_RESET_ALLOWED_TARGET' => 'dev-db.example.invalid/hogcare_demo',
        'message' => 'Allowlist'],
    ['HOGCARE_ENVIRONMENT' => 'dev', 'HOGCARE_TEST_RESET_ENABLED' => 'true',
        'HOGCARE_RESET_CONFIRMATION' => 'RESET', 'DB_DATABASE' => 'hogcare_demo',
        'DB_HOST' => 'localhost', 'DB_USER' => 'test', 'DB_PASSWORD' => 'test-only-not-a-credential',
        'HOGCARE_RESET_ALLOWED_TARGET' => 'localhost/andere_demo_db',
        'message' => 'Allowlist'],
    // Fehlende Allowlist ist fail-closed, kein Heuristik-Fallback.
    ['HOGCARE_ENVIRONMENT' => 'dev', 'HOGCARE_TEST_RESET_ENABLED' => 'true',
        'HOGCARE_RESET_CONFIRMATION' => 'RESET', 'DB_DATABASE' => 'hogcare_demo',
        'DB_HOST' => 'localhost', 'DB_USER' => 'test', 'DB_PASSWORD' => 'test-only-not-a-credential',
        'message' => 'Allowlist'],
];
foreach ($guardCases as $case) {
    $env = array_diff_key($case, ['message' => true]);
    $pipes = [];
    $process = proc_open([PHP_BINARY, $root . '/scripts/rotate-demo-tenant.php'],
        [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $root, $env);
    assertRotation(is_resource($process), 'guard subprocess starts');
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    assertRotation($status !== 0, 'unsafe guard case exits unsuccessfully');
    assertRotation(str_contains((string)$stderr, $case['message']), 'expected guard blocks before connection');
    assertRotation(!str_contains((string)$stdout . (string)$stderr, 'test-only-not-a-credential'),
        'guard never logs supplied database password');
}

echo "test-data rotation guards ok\n";
