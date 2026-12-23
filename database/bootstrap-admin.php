<?php
declare(strict_types=1);
/**
 * Ersten Admin eines Vereins anlegen (nur CLI, nie Web-Endpunkt).
 * Env: DB_HOST, DB_DATABASE, DB_USER, DB_PASSWORD,
 *      HOGCARE_BOOTSTRAP_ADMIN_EMAIL, HOGCARE_BOOTSTRAP_ADMIN_PASSWORD,
 *      optional HOGCARE_BOOTSTRAP_ADMIN_NAME, HOGCARE_BOOTSTRAP_TENANT_SLUG.
 * Idempotent und nicht-destruktiv: existiert bereits ein aktiver Admin
 * fuer den Verein, wird nichts geaendert. Eine bereits existierende
 * E-Mail wird abgelehnt (kein Passwort-Reset, keine Reaktivierung,
 * keine Promotion); Bootstrap nur mit ungenutzter E-Mail.
 */
if (PHP_SAPI !== 'cli') { fwrite(STDERR, "Nur CLI\n"); exit(1); }
foreach (['DB_HOST','DB_DATABASE','DB_USER','DB_PASSWORD','HOGCARE_BOOTSTRAP_ADMIN_EMAIL','HOGCARE_BOOTSTRAP_ADMIN_PASSWORD'] as $name) {
    if (!getenv($name)) { fwrite(STDERR, "HOGCARE_BOOTSTRAP_ERROR=missing_env\n"); exit(1); }
}
$email = strtolower(trim((string)getenv('HOGCARE_BOOTSTRAP_ADMIN_EMAIL')));
$password = (string)getenv('HOGCARE_BOOTSTRAP_ADMIN_PASSWORD');
$name = trim((string)(getenv('HOGCARE_BOOTSTRAP_ADMIN_NAME') ?: 'Admin'));
$tenantSlug = trim((string)(getenv('HOGCARE_BOOTSTRAP_TENANT_SLUG') ?: 'demo-ev'));
if (strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) { fwrite(STDERR, "HOGCARE_BOOTSTRAP_ERROR=invalid_email\n"); exit(1); }
if ($name === '' || strlen($name) > 160) { fwrite(STDERR, "HOGCARE_BOOTSTRAP_ERROR=invalid_name\n"); exit(1); }
if (strlen($password) < 12 || strlen($password) > 1024) { fwrite(STDERR, "HOGCARE_BOOTSTRAP_ERROR=invalid_password\n"); exit(1); }
try {
    $pdo = new PDO(
        'mysql:host=' . getenv('DB_HOST') . ';dbname=' . getenv('DB_DATABASE') . ';charset=utf8mb4',
        getenv('DB_USER'),
        getenv('DB_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
    );
} catch (Throwable) {
    fwrite(STDERR, "HOGCARE_BOOTSTRAP_ERROR=db_connection\n");
    exit(1);
}
require_once __DIR__ . '/bootstrap-admin-lib.php';
try {
    $result = hogcare_bootstrap_admin($pdo, $tenantSlug, $email, $password, $name);
    fwrite(STDOUT, $result === 'exists' ? "Admin already exists, nothing changed\n" : "Bootstrap admin created\n");
} catch (Throwable $e) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    // Nur sichere Kategorie ausgeben, nie Meldung/Secret-Werte.
    $message = $e->getMessage();
    $category = 'bootstrap_failed';
    if (str_contains($message, 'User already exists')) { $category = 'existing_user'; }
    elseif (str_contains($message, 'Tenant')) { $category = 'tenant_failed'; }
    elseif ($e instanceof PDOException && (string)$e->getCode() === '42S02') { $category = 'db_schema_missing'; }
    elseif ($e instanceof PDOException && (string)$e->getCode() === '23000') { $category = 'db_constraint'; }
    elseif ($e instanceof PDOException) { $category = 'db_error'; }
    fwrite(STDERR, "HOGCARE_BOOTSTRAP_ERROR=$category\n");
    exit(1);
}
