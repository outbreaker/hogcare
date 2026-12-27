<?php
declare(strict_types=1);
// Zeitzonen-Vertrag (#109): PHP- und MySQL-Session Europe/Berlin,
// damit naive TIMESTAMP-API-Werte Berliner Wandzeit sind und nicht
// am Hosting-Default haengen. SQLite-CURRENT_TIMESTAMP ist UTC.
require_once __DIR__ . '/../public/api/bootstrap.php';

function tzAssert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
}

tzAssert(date_default_timezone_get() === 'Europe/Berlin', 'PHP default timezone Europe/Berlin');
$bootstrap = (string)file_get_contents(__DIR__ . '/../public/api/bootstrap.php');
tzAssert(str_contains($bootstrap, "SET time_zone = 'Europe/Berlin'"), 'MySQL session timezone Europe/Berlin');
tzAssert(str_contains($bootstrap, 'hogcare_mysql_berlin_session($connection)'), 'hogcare_db setzt Session-Zeitzone');
tzAssert(!str_contains($bootstrap, "SET time_zone = '$"), 'kein festes Offset-Fallback (DST)');

$sqlite = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
// Dieselbe naive Wandzeit: SQLite = UTC, MySQL-Session = Berlin
// (Winter +01, Sommer +02). Auth-Ablauf darf nicht um das Offset
// zu frueh/spaet greifen.
$winterUtc = hogcare_db_timestamp_epoch($sqlite, '2026-12-27 10:18:05');
tzAssert($winterUtc === strtotime('2026-12-27T10:18:05Z'), 'SQLite naive Zeit ist UTC');
tzAssert(hogcare_db_timestamp_epoch($sqlite, '2026-02-31 10:18:05') === null, 'ungueltige DB-Zeit null');
tzAssert(hogcare_db_timestamp_epoch($sqlite, 'kaputt') === null, 'kaputte DB-Zeit null');

// Echte MySQL-Pruefung nur im CI-Service: TIMESTAMP-Instant in UTC
// schreiben, ueber hogcare_db() als Berliner Wandzeit lesen
// (Sommer MESZ +02 und Winter MEZ +01, DST je Zeitpunkt).
if (getenv('GITHUB_ACTIONS') === 'true') {
    $root = new PDO('mysql:host=127.0.0.1;charset=utf8mb4', 'root', 'root', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $root->exec('DROP DATABASE IF EXISTS hogcare_timezone_test');
    $root->exec('CREATE DATABASE hogcare_timezone_test');
    try {
        $root->exec('USE hogcare_timezone_test');
        $root->exec('CREATE TABLE tz_probe (id INT PRIMARY KEY, ts TIMESTAMP NOT NULL)');
        $root->exec("SET time_zone = '+00:00'");
        $root->exec("INSERT INTO tz_probe (id, ts) VALUES
            (1, '2026-07-01 12:30:00'), (2, '2026-12-27 13:30:00')");
        foreach ([
            'DB_DRIVER' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306',
            'DB_DATABASE' => 'hogcare_timezone_test', 'DB_USER' => 'root',
            'DB_PASSWORD' => 'root',
        ] as $name => $value) { putenv($name . '=' . $value); }
        $db = hogcare_db();
        $rows = $db->query('SELECT id, ts FROM tz_probe ORDER BY id')
            ->fetchAll(PDO::FETCH_KEY_PAIR);
        tzAssert(($rows[1] ?? null) === '2026-07-01 14:30:00',
            'MySQL TIMESTAMP Sommer als Berlin-Wandzeit: ' . json_encode($rows));
        tzAssert(($rows[2] ?? null) === '2026-12-27 14:30:00',
            'MySQL TIMESTAMP Winter als Berlin-Wandzeit: ' . json_encode($rows));
        $zone = (string)$db->query('SELECT @@session.time_zone')->fetchColumn();
        tzAssert(in_array($zone, ['Europe/Berlin', '+01:00', '+02:00'], true),
            'MySQL Session-Zeitzone Berlin/Offset: ' . $zone);
        // Auth-Parser: Berliner Wandzeit aus MySQL = UTC-Instant oben.
        tzAssert(hogcare_db_timestamp_epoch($db, '2026-07-01 14:30:00')
            === strtotime('2026-07-01T12:30:00Z'), 'MySQL naive Zeit ist Berlin');
    } finally {
        $root->exec('DROP DATABASE IF EXISTS hogcare_timezone_test');
    }
}
echo "timezone tests ok\n";
