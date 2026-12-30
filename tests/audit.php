<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/auth-lib.php';
function assertTrue(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }

// Migration 008: 007 ist durch offenen Einladungs-PR belegt, additiv,
// append-only per Trigger, FKs auf Verein/Akteur.
$m = file_get_contents(__DIR__ . '/../database/migrations/008_audit_events.sql');
assertTrue(str_contains($m, 'CREATE TABLE IF NOT EXISTS audit_events'), '008 idempotent create');
assertTrue(str_contains($m, 'BEFORE UPDATE ON audit_events') && str_contains($m, 'BEFORE DELETE ON audit_events'), '008 append-only triggers');
assertTrue(str_contains($m, 'DROP TRIGGER IF EXISTS trg_audit_events_no_update'), '008 trigger rerunnable');
assertTrue(str_contains($m, 'REFERENCES tenants(id)') && str_contains($m, 'REFERENCES users(id)'), '008 tenant/actor FKs');
assertTrue(file_exists(__DIR__ . '/../database/migrations/008_audit_events.sql'), 'audit migration is 008 (007 belongs to invitations)');
// Kanonisches Schema (007 #84 = 008): action UND event_type, tenant NULL.
assertTrue(str_contains($m, 'action VARCHAR(80) NULL') && str_contains($m, 'event_type VARCHAR(80) NULL'), '008 canonical action+event_type');
assertTrue(str_contains($m, 'tenant_id BIGINT UNSIGNED NULL'), '008 tenant nullable');
// 010 zieht Alt-Schemata (nur event_type bzw. nur action) nach.
$m010 = file_get_contents(__DIR__ . '/../database/migrations/010_audit_events_compat.sql');
assertTrue(str_contains($m010, "ADD COLUMN action VARCHAR(80) NULL") && str_contains($m010, "ADD COLUMN event_type VARCHAR(80) NULL"), '010 adds missing column guarded');
assertTrue(str_contains($m010, 'information_schema.COLUMNS'), '010 guarded by information_schema');
assertTrue(str_contains($m010, 'MODIFY tenant_id BIGINT UNSIGNED NULL') && str_contains($m010, 'MODIFY entity_id VARCHAR(64) NULL'), '010 tenant/entity canonical');
assertTrue(str_contains($m010, 'SET action = event_type') && str_contains($m010, 'SET event_type = action'), '010 backfills counterpart column');
assertTrue(str_contains($m010, 'BEFORE UPDATE ON audit_events') && str_contains($m010, 'BEFORE DELETE ON audit_events'), '010 append-only triggers');

// Anbindung an bestehende kritische Aktionen, ohne PII-Felder.
$login = file_get_contents(__DIR__ . '/../public/api/login.php');
$logout = file_get_contents(__DIR__ . '/../public/api/logout.php');
assertTrue(str_contains($login, 'hogcare_complete_login'), 'login uses audited transaction helper');
assertTrue(str_contains($logout, 'hogcare_logout_session'), 'logout uses audited helper');
assertTrue(str_contains($m010, 'LOCK TABLES audit_events WRITE') && str_contains($m010, 'UNLOCK TABLES'), '010 locks writes during trigger gap');
assertTrue(str_contains($m, 'LOCK TABLES audit_events WRITE') && str_contains($m, 'UNLOCK TABLES'), '008 locks writes during trigger gap');
assertTrue(strpos($m, 'LOCK TABLES audit_events WRITE') < strpos($m, 'DROP TRIGGER IF EXISTS trg_audit_events_no_update'), '008 locks before dropping triggers');
$runner = file_get_contents(__DIR__ . '/../database/migrate.php');
assertTrue(str_contains($runner, 'information_schema.TRIGGERS') && str_contains($runner, 'trg_audit_events_no_update'), 'runner restores missing audit triggers fail-closed');
assertTrue(str_contains($runner, 'EVENT_OBJECT_TABLE') && str_contains($runner, 'CRITICAL: append-only triggers could not be restored'), 'runner verifies triggers on audit_events and surfaces unrecoverable restore');
assertTrue(str_contains($runner, 'exit($appendOnlyRecoveryFailed ? 2 : 1)'), 'runner blocks deployment with exit 2 when restore fails');

// Bereinigung: Secrets/PII/Freitext fallen raus, Codes/Zahlen bleiben.
$clean = hogcare_audit_sanitize_metadata([
    'tenant_count' => 2,
    'status' => 'active',
    'reason' => 'superseded',
    'roles' => ['admin', 'labor', 'Demo Person'],
    'username' => 'alice',
    'comment' => 'abc',
    'password' => 'geheim',
    'session_token' => 'abc',
    'email' => 'demo@example.invalid',
    'display_name' => 'Demo Person',
    'finder_name' => 'Demo Finder',
    'note' => 'Freitext mit Leerzeichen',
    'nested' => ['role' => 'admin', 'csrf_token' => 'x'],
]);
assertTrue($clean === ['tenant_count' => 2, 'status' => 'active', 'reason' => 'superseded', 'roles' => ['admin', 'labor']], 'metadata allowlist: ' . json_encode($clean));

// Schicht-Bedarf (#211): Wochentag/Minuten alt+neu und Fenster-Codes
// wHHMM-HHMM-min-max (max. 12, leere Liste bleibt), Rest faellt raus.
$demandClean = hogcare_audit_sanitize_metadata([
    'station_id' => 1,
    'previous_station_id' => 2,
    'weekday' => 1,
    'previous_weekday' => 7,
    'start_minute' => 960,
    'end_minute' => 1140,
    'previous_start_minute' => 1320,
    'previous_end_minute' => 360,
    'starts_on' => 20261230,
    'ends_on' => 20261230,
    'previous_starts_on' => null,
    'previous_ends_on' => null,
    'windows' => ['w1600-1900-3-3', 'w2200-0600-1-100', 'kaputt', 'w1600-1900-3', 'Demo Person'],
    'previous_windows' => array_fill(0, 13, 'w0800-1200-1-2'),
    'notes' => 'Freitext',
]);
assertTrue($demandClean === [
    'station_id' => 1, 'previous_station_id' => 2,
    'weekday' => 1, 'previous_weekday' => 7,
    'start_minute' => 960, 'end_minute' => 1140,
    'previous_start_minute' => 1320, 'previous_end_minute' => 360,
    'starts_on' => 20261230, 'ends_on' => 20261230,
    'previous_starts_on' => null, 'previous_ends_on' => null,
    'windows' => ['w1600-1900-3-3', 'w2200-0600-1-100'],
    'previous_windows' => array_fill(0, 12, 'w0800-1200-1-2'),
], 'demand metadata allowlist: ' . json_encode($demandClean));
assertTrue(hogcare_audit_sanitize_metadata(['windows' => [], 'previous_windows' => []])
    === ['windows' => [], 'previous_windows' => []], 'leere Fensterlisten bleiben im Audit');

// SQLite-Block nur ueberspringen, MySQL-Integration unten laeuft unabhaengig.
if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE audit_events (id INTEGER PRIMARY KEY, tenant_id INTEGER, actor_user_id INTEGER, action TEXT, event_type TEXT, entity_type TEXT, entity_id TEXT, metadata TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$id = hogcare_audit_log($db, 1, 7, 'auth.login_success', 'user', 7, ['tenant_count' => 1, 'email' => 'demo@example.invalid']);
$row = $db->query('SELECT * FROM audit_events')->fetch();
assertTrue($id === 1 && $row['action'] === 'auth.login_success' && $row['event_type'] === 'auth.login_success' && (int)$row['actor_user_id'] === 7, 'audit row written action+event_type');
assertTrue(json_decode($row['metadata'], true) === ['tenant_count' => 1], 'no PII in stored metadata');
$id2 = hogcare_audit_log($db, null, null, 'system.bootstrap', 'tenant', null);
assertTrue($id2 === 2 && $db->query('SELECT metadata FROM audit_events WHERE id = 2')->fetchColumn() === null, 'system event without actor/metadata');
foreach ([['Bad Action', 'user', 1], ['auth.login_success', 'User!', 1], ['auth.login_success', 'user', 'a b']] as [$a, $e, $eid]) {
    $threw = false;
    try { hogcare_audit_log($db, 1, 7, $a, $e, $eid); } catch (InvalidArgumentException) { $threw = true; }
    assertTrue($threw, "invalid audit input rejected: $a/$e");
}
assertTrue((int)$db->query('SELECT COUNT(*) FROM audit_events')->fetchColumn() === 2, 'invalid input wrote nothing');
// Logout-Integration: normale und tenantlose Sitzung, Audit+Widerruf
// atomar, Rollback bei Audit-Fehler (Akteur 0 wird abgelehnt).
$db->exec('CREATE TABLE auth_sessions (id INTEGER PRIMARY KEY, user_id INTEGER, revoked_at TEXT)');
$db->exec('INSERT INTO auth_sessions (id, user_id) VALUES (1, 7), (2, 8), (3, 9)');
hogcare_logout_session($db, ['user' => ['id' => 7], 'sessionId' => 1]);
hogcare_logout_session($db, ['userId' => 8, 'sessionId' => 2]);
$rows = $db->query("SELECT actor_user_id, entity_id FROM audit_events WHERE action = 'auth.logout' ORDER BY id")->fetchAll();
assertTrue($rows === [['actor_user_id' => 7, 'entity_id' => '1'], ['actor_user_id' => 8, 'entity_id' => '2']], 'logout audit normal+tenantless: ' . json_encode($rows));
assertTrue((int)$db->query('SELECT COUNT(*) FROM auth_sessions WHERE revoked_at IS NOT NULL')->fetchColumn() === 2, 'logout revoked both sessions');
$threw = false;
try { hogcare_logout_session($db, ['userId' => 0, 'sessionId' => 3]); } catch (Throwable) { $threw = true; }
assertTrue($threw && $db->query('SELECT revoked_at FROM auth_sessions WHERE id = 3')->fetchColumn() === null, 'audit failure rolls back revocation');
// Login-Integration: Sitzung, last_login_at, Versuch und Audit atomar.
$loginDb = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$loginDb->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, is_active INTEGER, last_login_at TEXT)');
$loginDb->exec('CREATE TABLE auth_sessions (id INTEGER PRIMARY KEY, user_id INTEGER, token_hash TEXT, csrf_hash TEXT, expires_at TEXT, revoked_at TEXT, last_seen_at TEXT)');
$loginDb->exec('CREATE TABLE login_attempts (id INTEGER PRIMARY KEY, email_hash TEXT, ip_hash TEXT, success INTEGER DEFAULT 0, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$loginDb->exec('CREATE TABLE audit_events (id INTEGER PRIMARY KEY, tenant_id INTEGER, actor_user_id INTEGER, action TEXT, event_type TEXT, entity_type TEXT, entity_id TEXT, metadata TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$loginDb->exec('INSERT INTO users (id, is_active) VALUES (7, 1), (8, 1)');
$attemptId = hogcare_reserve_login_attempt($loginDb, hash('sha256', 'demo@example.invalid'), hash('sha256', '127.0.0.1'));
assertTrue($attemptId !== null, 'login attempt reserved');
assertTrue(hogcare_complete_login($loginDb, 7, $attemptId, hogcare_token(), time() + 86400, 1), 'login completes');
assertTrue((int)$loginDb->query('SELECT COUNT(*) FROM auth_sessions WHERE user_id = 7')->fetchColumn() === 1, 'login session committed');
assertTrue($loginDb->query('SELECT last_login_at FROM users WHERE id = 7')->fetchColumn() !== null, 'login last_login_at committed');
assertTrue((int)$loginDb->query("SELECT success FROM login_attempts WHERE id = $attemptId")->fetchColumn() === 1, 'login attempt marked success');
$auditRow = $loginDb->query("SELECT actor_user_id, entity_id, metadata FROM audit_events WHERE action = 'auth.login_success'")->fetch();
assertTrue($auditRow !== false && (int)$auditRow['actor_user_id'] === 7 && $auditRow['entity_id'] === '7'
    && json_decode((string)$auditRow['metadata'], true) === ['tenant_count' => 1], 'login audit row committed: ' . json_encode($auditRow));
// Audit-Fehler erzwingen: keine Sitzung, kein last_login_at, Versuch offen.
$attemptId2 = hogcare_reserve_login_attempt($loginDb, hash('sha256', 'zwei@example.invalid'), hash('sha256', '127.0.0.1'));
$loginDb->exec('DROP TABLE audit_events');
$threw = false;
try { hogcare_complete_login($loginDb, 8, $attemptId2, hogcare_token(), time() + 86400, 1); } catch (Throwable) { $threw = true; }
assertTrue($threw, 'login audit failure throws');
assertTrue((int)$loginDb->query('SELECT COUNT(*) FROM auth_sessions WHERE user_id = 8')->fetchColumn() === 0, 'audit failure leaves no session');
assertTrue($loginDb->query('SELECT last_login_at FROM users WHERE id = 8')->fetchColumn() === null, 'audit failure rolls back last_login_at');
assertTrue((int)$loginDb->query("SELECT success FROM login_attempts WHERE id = $attemptId2")->fetchColumn() === 0, 'audit failure rolls back attempt success');
}
// Echte Trigger-/Compat-Pruefung gegen MySQL (nur CI-Service): Alt-Schema
// aus #84 (nur event_type, tenant NOT NULL) anlegen, 008 + 010 einspielen,
// schreiben und UPDATE/DELETE muessen an den Triggern scheitern.
if (getenv('GITHUB_ACTIONS') === 'true') {
    $root = new PDO('mysql:host=127.0.0.1;charset=utf8mb4', 'root', 'root', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $root->exec('DROP DATABASE IF EXISTS hogcare_audit_test');
    $root->exec('CREATE DATABASE hogcare_audit_test');
    try {
        $my = new PDO('mysql:host=127.0.0.1;dbname=hogcare_audit_test;charset=utf8mb4', 'root', 'root', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $my->exec('CREATE TABLE tenants (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY)');
        $my->exec('CREATE TABLE users (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY)');
        $my->exec("INSERT INTO tenants (id) VALUES (1)");
        $my->exec("INSERT INTO users (id) VALUES (7)");
        // Alt-Schema #84 vor der Angleichung.
        $my->exec('CREATE TABLE audit_events (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, actor_user_id BIGINT UNSIGNED NULL, event_type VARCHAR(80) NOT NULL, entity_type VARCHAR(80) NOT NULL, entity_id BIGINT UNSIGNED NULL, metadata JSON NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, CONSTRAINT fk_audit_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id), CONSTRAINT fk_audit_actor FOREIGN KEY (actor_user_id) REFERENCES users(id)) ENGINE=InnoDB');
        $my->exec("INSERT INTO audit_events (tenant_id, actor_user_id, event_type, entity_type, entity_id) VALUES (1, 7, 'invite.created', 'invitation', 3)");
        foreach (['008_audit_events.sql', '010_audit_events_compat.sql', '010_audit_events_compat.sql'] as $file) {
            $sql = preg_replace('/^\s*--.*$/m', '', (string)file_get_contents(__DIR__ . '/../database/migrations/' . $file));
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) { $my->exec($stmt); }
        }
        $cols = $my->query("SELECT COLUMN_NAME, IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_events'")->fetchAll(PDO::FETCH_KEY_PAIR);
        $old = $my->query("SELECT action, event_type FROM audit_events WHERE entity_type = 'invitation'")->fetch();
        assertTrue($old['action'] === 'invite.created' && $old['event_type'] === 'invite.created', '010 backfilled action from event_type: ' . json_encode($old));
        assertTrue(($cols['action'] ?? null) === 'YES' && ($cols['event_type'] ?? null) === 'YES' && ($cols['tenant_id'] ?? null) === 'YES', 'compat schema canonical: ' . json_encode($cols));
        $aid = hogcare_audit_log($my, null, 7, 'auth.login_success', 'user', 7, ['tenant_count' => 1, 'username' => 'alice']);
        $arow = $my->query('SELECT * FROM audit_events WHERE id = ' . $aid)->fetch();
        assertTrue($arow['action'] === 'auth.login_success' && $arow['event_type'] === 'auth.login_success' && $arow['tenant_id'] === null, 'compat insert action+event_type, tenant null');
        assertTrue(json_decode((string)$arow['metadata'], true) === ['tenant_count' => 1], 'compat metadata allowlist');
        foreach (["UPDATE audit_events SET action = 'x' WHERE id = $aid", "DELETE FROM audit_events WHERE id = $aid"] as $mut) {
            $rejected = false;
            try { $my->exec($mut); } catch (PDOException) { $rejected = true; }
            assertTrue($rejected, "append-only trigger rejects: $mut");
        }
        assertTrue((int)$my->query('SELECT COUNT(*) FROM audit_events')->fetchColumn() === 2, 'audit rows intact after rejected mutations');
        // Fail-closed: scheitert eine Migration nach dem Trigger-Drop
        // (wie 010 im Backfill/CREATE TRIGGER), muss der Runner die
        // Trigger wiederherstellen, statt audit_events mutierbar zu lassen.
        $migDir = sys_get_temp_dir() . '/hogcare_audit_mig_' . getmypid();
        mkdir($migDir . '/migrations', 0777, true);
        file_put_contents($migDir . '/migrations/001_audit.sql', "CREATE TABLE IF NOT EXISTS audit_events (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, action VARCHAR(80) NULL) ENGINE=InnoDB;\nCREATE TABLE IF NOT EXISTS case_history_entries (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, note VARCHAR(80) NULL) ENGINE=InnoDB;\nCREATE TABLE IF NOT EXISTS case_clinical_entries (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, note VARCHAR(80) NULL) ENGINE=InnoDB;\nCREATE TABLE IF NOT EXISTS case_medication_records (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, note VARCHAR(80) NULL) ENGINE=InnoDB;\nDROP TRIGGER IF EXISTS trg_audit_events_no_update;\nCREATE TRIGGER trg_audit_events_no_update BEFORE UPDATE ON audit_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_events is append-only';\nDROP TRIGGER IF EXISTS trg_audit_events_no_delete;\nCREATE TRIGGER trg_audit_events_no_delete BEFORE DELETE ON audit_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_events is append-only';\nDROP TRIGGER IF EXISTS trg_case_history_no_update;\nCREATE TRIGGER trg_case_history_no_update BEFORE UPDATE ON case_history_entries FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'case_history_entries is append-only';\nDROP TRIGGER IF EXISTS trg_case_history_no_delete;\nCREATE TRIGGER trg_case_history_no_delete BEFORE DELETE ON case_history_entries FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'case_history_entries is append-only';\nDROP TRIGGER IF EXISTS trg_case_clinical_no_update;\nCREATE TRIGGER trg_case_clinical_no_update BEFORE UPDATE ON case_clinical_entries FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'case_clinical_entries is append-only';\nDROP TRIGGER IF EXISTS trg_case_clinical_no_delete;\nCREATE TRIGGER trg_case_clinical_no_delete BEFORE DELETE ON case_clinical_entries FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'case_clinical_entries is append-only';\nDROP TRIGGER IF EXISTS trg_case_medication_no_update;\nCREATE TRIGGER trg_case_medication_no_update BEFORE UPDATE ON case_medication_records FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'case_medication_records is append-only';\nDROP TRIGGER IF EXISTS trg_case_medication_no_delete;\nCREATE TRIGGER trg_case_medication_no_delete BEFORE DELETE ON case_medication_records FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'case_medication_records is append-only';\n");
        $runMigrate = static function () use ($migDir): int {
            $cmd = 'DB_HOST=127.0.0.1 DB_DATABASE=hogcare_audit_test DB_USER=root DB_PASSWORD=root HOGCARE_AUDIT_RECOVERY_DELAY_MS=10 HOGCARE_MIGRATIONS_DIR=' . escapeshellarg($migDir . '/migrations')
                . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../database/migrate.php') . ' 2>&1';
            $out = [];
            exec($cmd, $out, $code);
            $GLOBALS['hogcare_migrate_out'] = implode("\n", $out);
            return $code;
        };
        assertTrue($runMigrate() === 0, 'audit recovery setup migration applies');
        file_put_contents($migDir . '/migrations/002_failing.sql', "LOCK TABLES audit_events WRITE, case_history_entries WRITE, case_clinical_entries WRITE, case_medication_records WRITE;\nDROP TRIGGER IF EXISTS trg_audit_events_no_update;\nDROP TRIGGER IF EXISTS trg_audit_events_no_delete;\nDROP TRIGGER IF EXISTS trg_case_history_no_update;\nDROP TRIGGER IF EXISTS trg_case_history_no_delete;\nDROP TRIGGER IF EXISTS trg_case_clinical_no_update;\nDROP TRIGGER IF EXISTS trg_case_clinical_no_delete;\nDROP TRIGGER IF EXISTS trg_case_medication_no_update;\nDROP TRIGGER IF EXISTS trg_case_medication_no_delete;\nSELECT * FROM hogcare_missing_table_xyz;\n");
        assertTrue($runMigrate() !== 0, 'failing migration exits non-zero');
        $triggers = $my->query("SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY TRIGGER_NAME")->fetchAll(PDO::FETCH_COLUMN);
        assertTrue($triggers === ['trg_audit_events_no_delete', 'trg_audit_events_no_update', 'trg_case_clinical_no_delete', 'trg_case_clinical_no_update', 'trg_case_history_no_delete', 'trg_case_history_no_update', 'trg_case_medication_no_delete', 'trg_case_medication_no_update'], 'runner restored all append-only triggers after failure: ' . json_encode($triggers));
        $rejected = false;
        try { $my->exec("UPDATE audit_events SET action = 'x' WHERE id = $aid"); } catch (PDOException) { $rejected = true; }
        assertTrue($rejected, 'audit_events still append-only after failed migration');
        $my->exec("INSERT INTO case_history_entries (note) VALUES ('Demo')");
        $historyId = (int)$my->lastInsertId();
        foreach (["UPDATE case_history_entries SET note = 'x' WHERE id = $historyId", "DELETE FROM case_history_entries WHERE id = $historyId"] as $mut) {
            $rejected = false;
            try { $my->exec($mut); } catch (PDOException) { $rejected = true; }
            assertTrue($rejected, "case history still append-only after failed migration: $mut");
        }
        $my->exec("INSERT INTO case_clinical_entries (note) VALUES ('Demo')");
        $clinicalId = (int)$my->lastInsertId();
        foreach (["UPDATE case_clinical_entries SET note = 'x' WHERE id = $clinicalId", "DELETE FROM case_clinical_entries WHERE id = $clinicalId"] as $mut) {
            $rejected = false;
            try { $my->exec($mut); } catch (PDOException) { $rejected = true; }
            assertTrue($rejected, "case clinical still append-only after failed migration: $mut");
        }
        $my->exec("INSERT INTO case_medication_records (note) VALUES ('Demo')");
        $medicationId = (int)$my->lastInsertId();
        foreach (["UPDATE case_medication_records SET note = 'x' WHERE id = $medicationId", "DELETE FROM case_medication_records WHERE id = $medicationId"] as $mut) {
            $rejected = false;
            try { $my->exec($mut); } catch (PDOException) { $rejected = true; }
            assertTrue($rejected, "case medication still append-only after failed migration: $mut");
        }
        // Unheilbarer Fall: audit_events ist nur eine View, CREATE
        // TRIGGER scheitert dauerhaft (die echten Trigger haengen an
        // der umbenannten Tabelle und duerfen nicht zaehlen). Der
        // Runner darf das nicht still schlucken, sondern muss mit
        // CRITICAL + Exit 2 das Deployment blockieren.
        unlink($migDir . '/migrations/002_failing.sql');
        file_put_contents($migDir . '/migrations/003_failing.sql', "SELECT * FROM hogcare_missing_table_xyz;\n");
        $my->exec('RENAME TABLE audit_events TO audit_events_bak');
        $my->exec('CREATE VIEW audit_events AS SELECT * FROM audit_events_bak');
        assertTrue($runMigrate() === 2, 'unrecoverable trigger restore exits 2');
        assertTrue(str_contains((string)($GLOBALS['hogcare_migrate_out'] ?? ''), 'CRITICAL: append-only triggers could not be restored'), 'unrecoverable restore is surfaced loudly: ' . (string)($GLOBALS['hogcare_migrate_out'] ?? ''));
        assertTrue(str_contains((string)($GLOBALS['hogcare_migrate_out'] ?? ''), 'case_feeding_plans and/or case_master_data_changes may be mutable') && str_contains((string)($GLOBALS['hogcare_migrate_out'] ?? ''), 'CREATE TRIGGER trg_case_clinical_no_update BEFORE UPDATE ON case_clinical_entries') && str_contains((string)($GLOBALS['hogcare_migrate_out'] ?? ''), 'CREATE TRIGGER trg_case_clinical_no_delete BEFORE DELETE ON case_clinical_entries') && str_contains((string)($GLOBALS['hogcare_migrate_out'] ?? ''), 'CREATE TRIGGER trg_case_medication_no_update BEFORE UPDATE ON case_medication_records') && str_contains((string)($GLOBALS['hogcare_migrate_out'] ?? ''), 'CREATE TRIGGER trg_case_medication_no_delete BEFORE DELETE ON case_medication_records') && str_contains((string)($GLOBALS['hogcare_migrate_out'] ?? ''), 'CREATE TRIGGER trg_case_master_change_no_update BEFORE UPDATE ON case_master_data_changes') && str_contains((string)($GLOBALS['hogcare_migrate_out'] ?? ''), 'CREATE TRIGGER trg_case_master_change_no_delete BEFORE DELETE ON case_master_data_changes'), 'CRITICAL remediation includes clinical, medication and master-data triggers');
        $my->exec('DROP VIEW audit_events');
        $my->exec('RENAME TABLE audit_events_bak TO audit_events');
        unlink($migDir . '/migrations/003_failing.sql');
        unlink($migDir . '/migrations/001_audit.sql');
        rmdir($migDir . '/migrations');
        rmdir($migDir);
    } finally {
        $root->exec('DROP DATABASE IF EXISTS hogcare_audit_test');
    }
}
echo "audit tests ok\n";
