<?php
declare(strict_types=1);
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { echo "migration tests skipped: no pdo_sqlite\n"; exit(0); }
function run(array $env): array {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../database/migrate.php') . ' 2>&1';
    $proc = proc_open($cmd, [1=>['pipe','w']], $pipes, null, array_merge(getenv(), $env));
    $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
    return [proc_close($proc), $out];
}
function assertTrue(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }
$tmp = sys_get_temp_dir() . '/hogcare-mig-' . getmypid();
mkdir($tmp . '/migrations', 0777, true);
file_put_contents($tmp . '/migrations/002_second.sql', "CREATE TABLE b (id INTEGER PRIMARY KEY);\n");
file_put_contents($tmp . '/migrations/001_first.sql', "-- comment;\nCREATE TABLE a (id INTEGER PRIMARY KEY);\n");
$env = ['DB_DRIVER'=>'sqlite','DB_DATABASE'=>$tmp.'/test.db','HOGCARE_MIGRATIONS_DIR'=>$tmp.'/migrations'];
[$code,$out] = run($env);
assertTrue($code===0, "first run: $out");
assertTrue(strpos($out,'Applied 001_first.sql') < strpos($out,'Applied 002_second.sql'), 'order');
[$code,$out] = run($env);
assertTrue($code===0 && !str_contains($out,'Applied'), "idempotent second run: $out");
$pdo = new PDO('sqlite:'.$tmp.'/test.db');
assertTrue((int)$pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn()===2, 'recorded');
// Missing secrets fail closed (mysql default, empty values)
[$code,$out] = run(['DB_DRIVER'=>'mysql','DB_HOST'=>'','DB_DATABASE'=>'','DB_USER'=>'','DB_PASSWORD'=>'']);
assertTrue($code!==0 && str_contains($out,'Missing'), "missing secrets: $out");
// Package must not contain SQL / database dir
$pkg = file_get_contents(__DIR__ . '/../scripts/package.sh');
assertTrue(!str_contains($pkg,'database') && !str_contains($pkg,'db/'), 'package excludes SQL');
// 004/005: rerunnable guards, collision-free codes, tenant FKs.
$m004 = file_get_contents(__DIR__ . '/../database/migrations/004_stations_roles_teams.sql');
$m005 = file_get_contents(__DIR__ . '/../database/migrations/005_team_members_tenant_fk.sql');
assertTrue(str_contains($m004, 'information_schema.COLUMNS') && str_contains($m004, "'-', id"), '004 guarded collision-free code');
assertTrue(str_contains($m004, 'FOREIGN KEY (tenant_id, team_id)') && str_contains($m004, 'FOREIGN KEY (tenant_id, membership_id)'), '004 composite tenant FKs');
assertTrue(str_contains($m005, 'DELETE tm FROM team_members') && str_contains($m005, 'DROP FOREIGN KEY fk_team_member_team'), '005 repairs applied 004');
$m006 = file_get_contents(__DIR__ . '/../database/migrations/006_station_code_length.sql');
assertTrue(str_contains($m004, 'VARCHAR(32)') && str_contains($m004, 'WHERE code IS NULL'), '004 code fits BIGINT id, backfill only NULL');
assertTrue(str_contains($m006, 'VARCHAR(32)') && str_contains($m006, 'WHERE code IS NULL'), '006 repairs applied 004 code length');
$m007 = file_get_contents(__DIR__ . '/../database/migrations/007_invitations.sql');
assertTrue(str_contains($m007, 'token_hash CHAR(64) NOT NULL UNIQUE') && !str_contains($m007, 'token VARCHAR'), '007 nur Token-Hash');
assertTrue(str_contains($m007, 'FOREIGN KEY (tenant_id, invited_by_membership_id)') && str_contains($m007, 'FOREIGN KEY (tenant_id, team_id)'), '007 composite tenant FKs');
assertTrue(str_contains($m007, 'CREATE TABLE IF NOT EXISTS audit_events') && str_contains($m007, 'CREATE TABLE IF NOT EXISTS invitation_attempts'), '007 audit + rate-limit tabellen');
assertTrue(str_contains($m007, 'KEY idx_invitation_attempt_created (created_at)'), '007 cleanup-index created_at');
// 009: Aufnahme (008 = Audit-Log, PR #88), Finder getrennt, Zaehler, idempotente Guards.
$m009 = file_get_contents(__DIR__ . '/../database/migrations/009_cases.sql');
assertTrue(str_contains($m009, 'uq_station_tenant_id') && str_contains($m009, 'information_schema.STATISTICS'), '009 guarded station unique');
assertTrue(str_contains($m009, 'CREATE TABLE IF NOT EXISTS cases') && str_contains($m009, 'CREATE TABLE IF NOT EXISTS case_finder_details') && str_contains($m009, 'CREATE TABLE IF NOT EXISTS case_number_counters'), '009 tables if not exists');
assertTrue(str_contains($m009, 'UNIQUE KEY uq_case_station_year_seq') && str_contains($m009, 'UNIQUE KEY uq_case_tenant_idempotency'), '009 number + idempotency unique');
assertTrue(str_contains($m009, 'FOREIGN KEY (tenant_id, station_id)') && str_contains($m009, 'FOREIGN KEY (tenant_id, case_id)'), '009 composite tenant FKs');
$m012 = file_get_contents(__DIR__ . '/../database/migrations/012_station_active.sql');
assertTrue(str_contains($m012, 'information_schema.COLUMNS') && str_contains($m012, 'is_active TINYINT(1) NOT NULL DEFAULT 1'), '012 guarded active default');
$m013 = file_get_contents(__DIR__ . '/../database/migrations/013_station_code_case_unique.sql');
assertTrue(str_contains($m013, 'GENERATED ALWAYS AS (UPPER(code)) STORED') && str_contains($m013, 'UNIQUE KEY uq_station_tenant_code_upper (tenant_id, code_upper)'), '013 case-insensitive code unique');
assertTrue(str_contains($m013, 'information_schema.COLUMNS') && str_contains($m013, 'information_schema.STATISTICS'), '013 guarded rerunnable');
$m018 = file_get_contents(__DIR__ . '/../database/migrations/018_shift_calendar.sql');
$m020 = file_get_contents(__DIR__ . '/../database/migrations/020_medication.sql');
assertTrue(str_contains($m020, 'CREATE TABLE IF NOT EXISTS case_medication_records')
    && str_contains($m020, 'FOREIGN KEY (tenant_id, case_id)')
    && str_contains($m020, 'FOREIGN KEY (tenant_id, author_membership_id)'), '020 tenant-bound and rerunnable');
assertTrue(str_contains($m020, 'trg_case_medication_no_update') && str_contains($m020, 'trg_case_medication_no_delete')
    && !str_contains($m020, 'DROP TABLE'), '020 append-only guards');
$runner = file_get_contents(__DIR__ . '/../database/migrate.php');
assertTrue(str_contains($runner, "'case_medication_records' => 'trg_case_medication'")
    && str_contains($runner, 'CREATE TRIGGER trg_case_medication_no_update')
    && str_contains($runner, 'CREATE TRIGGER trg_case_medication_no_delete'), 'failure recovery includes medication');
assertTrue(str_contains($m018, 'CREATE TABLE IF NOT EXISTS shift_slots') && str_contains($m018, 'CREATE TABLE IF NOT EXISTS shift_participations'), '018 rerunnable shift tables');
assertTrue(str_contains($m018, 'FOREIGN KEY (tenant_id, station_id)') && str_contains($m018, 'FOREIGN KEY (tenant_id, membership_id)'), '018 tenant-bound references');
assertTrue(str_contains($m018, 'uq_shift_participation_active') && str_contains($m018, 'active_membership_id'), '018 duplicate active participation guard');
assertTrue(str_contains($m018, 'ended_at') && !str_contains($m018, 'DROP TABLE'), '018 keeps participation history additive');
assertTrue(str_contains($m018, 'uq_station_tenant_id') && str_contains($m018, 'information_schema.STATISTICS'), '018 guarded station parent key');
// 011: Plaetze additiv/idempotent, zusammengesetzte Tenant-FKs,
// Ueberbuchungs-CHECK, Nummer 011 gegen Kollision mit offenen PRs.
$m011 = file_get_contents(__DIR__ . '/../database/migrations/011_places.sql');
assertTrue(str_contains($m011, 'CREATE TABLE IF NOT EXISTS places'), '011 places idempotent');
assertTrue(str_contains($m011, 'CREATE TABLE IF NOT EXISTS place_purposes'), '011 purposes idempotent');
assertTrue(str_contains($m011, 'FOREIGN KEY (tenant_id, station_id)'), '011 station tenant FK');
assertTrue(str_contains($m011, 'FOREIGN KEY (tenant_id, owner_membership_id)'), '011 owner tenant FK');
assertTrue(str_contains($m011, 'FOREIGN KEY (tenant_id, place_id)'), '011 purpose tenant FK');
assertTrue(str_contains($m011, 'CHECK (occupied_count <= capacity)'), '011 no overbooking check');
assertTrue(str_contains($m011, 'information_schema.STATISTICS'), '011 guarded station unique key');
assertTrue(!str_contains($m011, 'DROP TABLE') && !str_contains($m011, 'DROP COLUMN'), '011 additive only');
$m017 = file_get_contents(__DIR__ . '/../database/migrations/017_case_contacts.sql');
assertTrue(str_contains($m017, 'CREATE TABLE IF NOT EXISTS case_contact_details'), '017 contact table idempotent');
assertTrue(str_contains($m017, 'information_schema.COLUMNS')
    && str_contains($m017, 'ADD COLUMN contact_payload_state TINYINT UNSIGNED NOT NULL DEFAULT 0'),
    '017 guards contact replay state');
assertTrue(str_contains($m017, 'intake_payload_hash CHAR(64) NULL'),
    '017 keeps contact replay fingerprint in the contact PII table');
assertTrue(str_contains($m017, 'PRIMARY KEY (case_id)') && str_contains($m017, 'FOREIGN KEY (tenant_id, case_id)')
    && str_contains($m017, 'REFERENCES cases(tenant_id, id) ON DELETE CASCADE'), '017 case- and tenant-bound contact');
foreach (['name', 'street', 'postal_code', 'city', 'phone', 'mobile', 'email', 'relationship', 'note'] as $field) {
    assertTrue((bool)preg_match('/\\b' . preg_quote($field, '/') . '\\s+(?:VARCHAR\\(\\d+\\)|TEXT) NULL\\b/i', $m017),
        "017 optional $field");
}
assertTrue(!str_contains($m017, 'CREATE TABLE IF NOT EXISTS contacts'), '017 no contact register');
// 033: strukturierte Kontakt-/Ueberbringer-Angaben (#159) additiv/
// idempotent, Rollen-CHECK, Tenant-FK, Legacy-Spalten unangetastet.
$m033 = file_get_contents(__DIR__ . '/../database/migrations/033_case_person_details.sql');
assertTrue(str_contains($m033, 'CREATE TABLE IF NOT EXISTS case_person_details'), '033 person table idempotent');
assertTrue(str_contains($m033, "CHECK (person_role IN ('finder_contact', 'delivered_by'))"), '033 role check');
assertTrue(str_contains($m033, 'PRIMARY KEY (case_id, person_role)')
    && str_contains($m033, 'FOREIGN KEY (tenant_id, case_id)')
    && str_contains($m033, 'REFERENCES cases(tenant_id, id) ON DELETE CASCADE'), '033 case- and tenant-bound persons');
foreach (['name', 'street', 'postal_code', 'city', 'phone', 'mobile', 'email', 'relationship', 'note'] as $field) {
    assertTrue((bool)preg_match('/\\b' . preg_quote($field, '/') . '\\s+(?:VARCHAR\\(\\d+\\)|TEXT) NULL\\b/i', $m033),
        "033 optional $field");
}
assertTrue(!str_contains($m033, 'DROP') && !str_contains($m033, 'ALTER TABLE case_finder_details'),
    '033 additive only, legacy finder columns untouched');
// 034: Statistik-Sichtbarkeit je Verein, rerunnable/idempotent
// (CREATE TABLE IF NOT EXISTS), Tenant-FK, kein Seed (keine Zeile =
// Default), additiv ohne DROP.
$m034 = file_get_contents(__DIR__ . '/../database/migrations/034_tenant_statistics_settings.sql');
assertTrue(str_contains($m034, 'CREATE TABLE IF NOT EXISTS tenant_statistics_settings'), '034 table if not exists (rerunnable)');
assertTrue(str_contains($m034, 'tenant_id BIGINT UNSIGNED NOT NULL PRIMARY KEY'), '034 one row per tenant');
assertTrue(str_contains($m034, 'CONSTRAINT fk_tenant_statistics_settings_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id)'), '034 tenant FK');
assertTrue(str_contains($m034, 'roles_json TEXT NOT NULL'), '034 roles list required');
assertTrue(!str_contains($m034, 'INSERT INTO'), '034 no seed, missing row is default');
assertTrue(!str_contains($m034, 'DROP TABLE') && !str_contains($m034, 'DROP COLUMN'), '034 additive only');
// 036: Seitenmenue eingeklappt je Nutzer, idempotent per
// information_schema-Guard, Default ausgeklappt, additiv.
$m036 = file_get_contents(__DIR__ . '/../database/migrations/036_user_sidebar_collapsed.sql');
assertTrue(str_contains($m036, "COLUMN_NAME = 'sidebar_collapsed'"), '036 guard');
assertTrue(str_contains($m036, 'ADD COLUMN sidebar_collapsed TINYINT(1) NOT NULL DEFAULT 0'), '036 default ausgeklappt');
assertTrue(!str_contains($m036, 'DROP'), '036 additive only');
// 035: Button-Darstellung je Nutzer, idempotent, Default Icon, additiv.
$m035 = file_get_contents(__DIR__ . '/../database/migrations/035_user_button_display_mode.sql');
assertTrue(str_contains($m035, 'information_schema.COLUMNS') && str_contains($m035, "button_display_mode VARCHAR(16) NOT NULL DEFAULT ''icon''"), '035 guarded default icon');
assertTrue(!str_contains($m035, 'DROP') && !str_contains($m035, 'UPDATE users'), '035 nur additiv');
// 037: Bekannte Kontakte, idempotent, Snapshot-Referenz, additiv.
$m037=file_get_contents(__DIR__.'/../database/migrations/037_known_contacts.sql');
assertTrue(str_contains($m037,'CREATE TABLE IF NOT EXISTS known_contacts'),'037 idempotent');
assertTrue(str_contains($m037,'known_contact_id')&&str_contains($m037,'ON DELETE RESTRICT'),'037 snapshot ref');
assertTrue(!str_contains($m037,'DROP TABLE'),'037 additive');
// 038: Tiername optional, idempotent, additiv.
$m038 = file_get_contents(__DIR__ . '/../database/migrations/038_case_animal_name.sql');
assertTrue(str_contains($m038, "COLUMN_NAME = 'animal_name'"), '038 guard');
assertTrue(str_contains($m038, 'ADD COLUMN animal_name VARCHAR(190) NULL'), '038 optional');
assertTrue(str_contains($m038, 'idx_case_tenant_animal_name (tenant_id, animal_name)'), '038 animal index');
assertTrue(str_contains($m038, 'idx_case_tenant_seq (tenant_id, case_number_seq)'), '038 seq index');
assertTrue(str_contains($m038, 'idx_finder_tenant_name (tenant_id, finder_name)'), '038 finder index');
assertTrue(!str_contains($m038, 'DROP'), '038 additive only');
echo "migration tests ok\n";
