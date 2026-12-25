<?php
declare(strict_types=1);

function medicationIntegrationAssert(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException('Medikations-Integrationstest: ' . $message);
}

$host = getenv('DB_HOST') ?: '127.0.0.1';
$port = getenv('DB_PORT') ?: '3306';
$database = getenv('DB_DATABASE') ?: '';
$user = getenv('DB_USER') ?: '';
$password = getenv('DB_PASSWORD');
if ($database === '' || $user === '' || $password === false) {
    throw new RuntimeException('Medikations-Integration benötigt die CI-Datenbank.');
}
$db = new PDO(
    sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $database),
    $user,
    $password,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);
$migration = $db->prepare('SELECT 1 FROM schema_migrations WHERE version = ?');
$migration->execute(['020_medication.sql']);
medicationIntegrationAssert((bool)$migration->fetchColumn(), 'migration 020 was not applied');

$case = $db->query('SELECT tenant_id, id, created_by_membership_id FROM cases ORDER BY id LIMIT 1')->fetch();
medicationIntegrationAssert(is_array($case), 'seed case is available');
$tenantId = (int)$case['tenant_id'];
$caseId = (int)$case['id'];
$authorId = (int)$case['created_by_membership_id'];
$key = 'medication-mysql-' . bin2hex(random_bytes(12));
$db->beginTransaction();
try {
    $insert = $db->prepare(
        'INSERT INTO case_medication_records
            (tenant_id, case_id, author_membership_id, action, payload, idempotency_key, recorded_at)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $insert->execute([$tenantId, $caseId, $authorId, 'order', '{}', $key, gmdate('Y-m-d\TH:i:s\Z')]);
    $recordId = (int)$db->lastInsertId();

    foreach ([
        'UPDATE case_medication_records SET payload = ? WHERE id = ?' => ['{"changed":true}', $recordId],
        'DELETE FROM case_medication_records WHERE id = ?' => [$recordId],
    ] as $sql => $values) {
        try {
            $db->prepare($sql)->execute($values);
            throw new RuntimeException('append-only mutation unexpectedly succeeded');
        } catch (PDOException $e) {
            medicationIntegrationAssert(($e->errorInfo[0] ?? $e->getCode()) === '45000', 'append-only trigger rejected mutation');
        }
    }

    try {
        $insert->execute([$tenantId, $caseId, $authorId, 'unknown', '{}', $key . '-invalid', gmdate('Y-m-d\TH:i:s\Z')]);
        throw new RuntimeException('invalid action unexpectedly succeeded');
    } catch (PDOException $e) {
        // MySQL meldet CHECK-Verletzungen als HY000/3819, nicht 23000.
        medicationIntegrationAssert((int)($e->errorInfo[1] ?? 0) === 3819, 'action constraint rejected invalid value: ' . json_encode($e->errorInfo));
    }
} finally {
    if ($db->inTransaction()) $db->rollBack();
}

echo "medication mysql integration ok\n";
