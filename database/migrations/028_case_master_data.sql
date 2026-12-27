-- Stammdaten-Bearbeitung und Fallabschluss-UI (Issue #24).
-- Additiv/idempotent fuer die gemeinsame Test-DB, rueckwaertskompatibel:
-- alter Code kennt Version und Aenderungshistorie nicht und ignoriert sie.
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cases' AND COLUMN_NAME = 'master_data_version');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE cases ADD COLUMN master_data_version BIGINT UNSIGNED NOT NULL DEFAULT 1', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

CREATE TABLE IF NOT EXISTS case_master_data_changes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL,
  case_id BIGINT UNSIGNED NOT NULL,
  actor_membership_id BIGINT UNSIGNED NOT NULL,
  reason VARCHAR(1000) NOT NULL,
  changed_fields JSON NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_case_master_change_tenant_id (tenant_id, id),
  KEY idx_case_master_change_case (tenant_id, case_id, created_at, id),
  CONSTRAINT fk_case_master_change_case_tenant FOREIGN KEY (tenant_id, case_id)
    REFERENCES cases(tenant_id, id),
  CONSTRAINT fk_case_master_change_actor_tenant FOREIGN KEY (tenant_id, actor_membership_id)
    REFERENCES tenant_memberships(tenant_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Append-only wie 015: Grund und geaenderte Felder sind Historie und
-- duerfen weder geaendert noch geloescht werden. Schreibsperre fuer
-- den Trigger-Tausch, damit kein App-Traffic in der Luecke zwischen
-- DROP und CREATE TRIGGER schreibt.
LOCK TABLES case_master_data_changes WRITE;
DROP TRIGGER IF EXISTS trg_case_master_change_no_update;
DROP TRIGGER IF EXISTS trg_case_master_change_no_delete;
CREATE TRIGGER trg_case_master_change_no_update
  BEFORE UPDATE ON case_master_data_changes
  FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'case_master_data_changes is append-only';
CREATE TRIGGER trg_case_master_change_no_delete
  BEFORE DELETE ON case_master_data_changes
  FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'case_master_data_changes is append-only';
UNLOCK TABLES;
