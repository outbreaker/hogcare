<?php
declare(strict_types=1);
// Zeitzonen-Vertrag (#109): PHP Europe/Berlin, MySQL-Session UTC (+00:00, keine TZ-Tabellen),
// TIMESTAMP=UTC-Instant mit Z in API, DATETIME=Berliner Wandzeit.
require_once __DIR__ . '/../public/api/bootstrap.php';

function tzAssert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
}

tzAssert(date_default_timezone_get() === 'Europe/Berlin', 'PHP default timezone Europe/Berlin');
$bootstrap = (string)file_get_contents(__DIR__ . '/../public/api/bootstrap.php');
$caseAssignments = (string)file_get_contents(__DIR__ . '/../public/api/case-assignments-lib.php');
tzAssert(!str_contains($caseAssignments, 'release_requested_at = CURRENT_TIMESTAMP'), 'release_requested_at nicht CURRENT_TIMESTAMP (UTC-Session)');
tzAssert(str_contains($caseAssignments, "release_requested_at = ?"), 'release_requested_at explizite Berlin-Wandzeit');
tzAssert(str_contains($bootstrap, "SET time_zone = '+00:00'"), 'MySQL session UTC');
tzAssert(str_contains($bootstrap, 'hogcare_mysql_utc_session($connection)'), 'hogcare_db setzt UTC-Session');
tzAssert(!str_contains($bootstrap, "SET time_zone = 'Europe/Berlin'"), 'keine benannte Zone (TZ-Tabellen)');
tzAssert(hogcare_mark_utc_instants(['createdAt'=>'2026-07-01 12:30:00','intakeAt'=>'2026-07-01 14:30:00','rejectedAt'=>'2026-07-01 14:30:00','rejected_at'=>'2026-07-01 14:30:00','releaseRequestedAt'=>'2026-07-01 14:30:00','release_requested_at'=>'2026-07-01 14:30:00'])===['createdAt'=>'2026-07-01T12:30:00Z','intakeAt'=>'2026-07-01 14:30:00','rejectedAt'=>'2026-07-01 14:30:00','rejected_at'=>'2026-07-01 14:30:00','releaseRequestedAt'=>'2026-07-01 14:30:00','release_requested_at'=>'2026-07-01 14:30:00'],'Instant Z, Wandzeit unveraendert, Labor rejectedAt und releaseRequestedAt Berlin-Wandzeit ohne Z');

$sqlite = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
// Naive TIMESTAMP-Zeit ist UTC (SQLite und MySQL-Session +00:00).
// Auth-Ablauf darf nicht um Berlin-Offset zu frueh/spaet greifen.
$winterUtc = hogcare_db_timestamp_epoch($sqlite, '2026-12-27 10:18:05');
tzAssert($winterUtc === strtotime('2026-12-27T10:18:05Z'), 'SQLite naive Zeit ist UTC');
tzAssert(hogcare_db_timestamp_epoch($sqlite, '2026-02-31 10:18:05') === null, 'ungueltige DB-Zeit null');
tzAssert(hogcare_db_timestamp_epoch($sqlite, 'kaputt') === null, 'kaputte DB-Zeit null');
tzAssert(hogcare_utc_timestamp_epoch('2026-07-01 22:30:00') === strtotime('2026-07-01T22:30:00Z'), 'naive TIMESTAMP-Zeit ist UTC, nicht Berlin');
tzAssert(hogcare_utc_timestamp_epoch('2026-07-01T22:30:00Z') === strtotime('2026-07-01T22:30:00Z'), 'explizites Z bleibt UTC');
// Berlin-Wandzeit-Helper: Sommer +02, Winter +01, Mitternacht Berlin
// ist in UTC noch Vortag (Schicht-DATE/TIME darf nicht UTC nutzen).
tzAssert(hogcare_berlin_wall_time(strtotime('2026-07-01T22:30:00Z')) === '2026-07-02 00:30:00', 'Berlin Sommer nach Mitternacht');
tzAssert(hogcare_berlin_wall_time(strtotime('2026-12-27T23:30:00Z')) === '2026-12-28 00:30:00', 'Berlin Winter nach Mitternacht');
$members = (string)file_get_contents(__DIR__ . '/../public/api/members-lib.php');
$retention = (string)file_get_contents(__DIR__ . '/../public/api/retention-lib.php');
tzAssert(!str_contains($members, 'shift_date > CURRENT_DATE') && !str_contains($members, 'starts_at > CURRENT_TIME'), 'Schichtfilter explizite Berlin-Werte statt UTC CURRENT_DATE/TIME');
foreach (['reactivated_at','deactivated_at','offboarded_at','pseudonymized_at'] as $field) {
    tzAssert(!str_contains($members, $field . ' = CURRENT_TIMESTAMP'), $field . ' DATETIME nicht CURRENT_TIMESTAMP (UTC-Session)');
}
tzAssert(!str_contains($retention, 'anonymized_at = CURRENT_TIMESTAMP'), 'anonymized_at DATETIME nicht CURRENT_TIMESTAMP (UTC-Session)');
tzAssert(str_contains($members, 'hogcare_berlin_wall_time()') && str_contains($retention, 'hogcare_berlin_wall_time()'), 'DATETIME-Schreiber nutzen Berlin-Helper');

// Echte MySQL-Pruefung nur im CI-Service: TIMESTAMP-Instant in UTC
// schreiben, ueber hogcare_db() als UTC lesen (Session +00:00).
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
        tzAssert(($rows[1] ?? null) === '2026-07-01 12:30:00',
            'MySQL TIMESTAMP Sommer als UTC: ' . json_encode($rows));
        tzAssert(($rows[2] ?? null) === '2026-12-27 13:30:00',
            'MySQL TIMESTAMP Winter als UTC: ' . json_encode($rows));
        $zone = (string)$db->query('SELECT @@session.time_zone')->fetchColumn();
        tzAssert($zone === '+00:00',
            'MySQL Session-Zeitzone UTC: ' . $zone);
        // Auth-Parser: UTC aus MySQL.
        tzAssert(hogcare_db_timestamp_epoch($db, '2026-07-01 12:30:00')
            === strtotime('2026-07-01T12:30:00Z'), 'MySQL naive Zeit ist UTC');
    } finally {
        $root->exec('DROP DATABASE IF EXISTS hogcare_timezone_test');
    }
}
echo "timezone tests ok\n";
