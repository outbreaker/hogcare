-- HogCare Audit-Schema angleichen (Issue #20, Copilot-Review PR #88).
-- 007 (#84, event_type, tenant NOT NULL, entity_id BIGINT) und 008
-- (#88, action, tenant NULL, entity_id VARCHAR) legten audit_events
-- frueher unterschiedlich an; CREATE TABLE IF NOT EXISTS liess das
-- zuerst angelegte Schema stehen und der andere Helper scheiterte.
-- Diese Migration fuehrt jede Variante auf das kanonische Schema:
-- action UND event_type (gleicher Wert, beide Helper schreiben beide),
-- tenant_id NULL (Login/Logout), entity_id VARCHAR(64). Jeder Schritt
-- ist per information_schema abgesichert und erneut ausfuehrbar
-- (MySQL committet DDL implizit). Alt-Zeilen werden gebackfillt:
-- die fehlende Gegen-Spalte bekommt den vorhandenen Wert, damit
-- Abfragen ueber action historische Ereignisse nicht auslassen.
-- Dafuer werden die Append-only-Trigger kurz entfernt und danach
-- neu angelegt (einmalige Migration, kein App-Update-Pfad).
CREATE TABLE IF NOT EXISTS audit_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NULL,
  actor_user_id BIGINT UNSIGNED NULL,
  action VARCHAR(80) NULL,
  event_type VARCHAR(80) NULL,
  entity_type VARCHAR(80) NOT NULL,
  entity_id VARCHAR(64) NULL,
  metadata JSON NULL,
  created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  KEY idx_audit_tenant_created (tenant_id, created_at),
  KEY idx_audit_actor_created (actor_user_id, created_at),
  KEY idx_audit_entity (entity_type, entity_id, created_at),
  CONSTRAINT fk_audit_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id),
  CONSTRAINT fk_audit_actor FOREIGN KEY (actor_user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_events' AND COLUMN_NAME = 'action');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE audit_events ADD COLUMN action VARCHAR(80) NULL', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_events' AND COLUMN_NAME = 'event_type');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE audit_events ADD COLUMN event_type VARCHAR(80) NULL', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
ALTER TABLE audit_events MODIFY tenant_id BIGINT UNSIGNED NULL;
ALTER TABLE audit_events MODIFY action VARCHAR(80) NULL;
ALTER TABLE audit_events MODIFY event_type VARCHAR(80) NULL;
ALTER TABLE audit_events MODIFY entity_id VARCHAR(64) NULL;
ALTER TABLE audit_events MODIFY created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6);
-- Schreibsperre fuer die kurze Trigger-Luecke: kein App-Traffic kann
-- waehrend Backfill/Trigger-Neuanlage Zeilen aendern. Scheitert die
-- Migration in dieser Luecke (Backfill oder CREATE TRIGGER), stellt
-- der Runner (database/migrate.php) fehlende Append-only-Trigger auf
-- derselben Verbindung und unter der noch gehaltenen Sperre wieder
-- her, bevor der Prozess endet und die Sperre faellt (fail-closed).
-- Die Migration bleibt als nicht angewendet vermerkt und ist
-- idempotent erneut ausfuehrbar.
LOCK TABLES audit_events WRITE;
DROP TRIGGER IF EXISTS trg_audit_events_no_update;
DROP TRIGGER IF EXISTS trg_audit_events_no_delete;
UPDATE audit_events SET action = event_type WHERE action IS NULL AND event_type IS NOT NULL;
UPDATE audit_events SET event_type = action WHERE event_type IS NULL AND action IS NOT NULL;
CREATE TRIGGER trg_audit_events_no_update
  BEFORE UPDATE ON audit_events
  FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_events is append-only';
DROP TRIGGER IF EXISTS trg_audit_events_no_delete;
CREATE TRIGGER trg_audit_events_no_delete
  BEFORE DELETE ON audit_events
  FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_events is append-only';
UNLOCK TABLES;
