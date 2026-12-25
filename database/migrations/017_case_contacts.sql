-- Fallgebundene Kontaktperson (Issue #100), kein CRM/Adressbuch.
-- Alle Felder sind optional; die zusammengesetzte FK verhindert
-- vereinsuebergreifende Kontakte. Finder-Daten bleiben separat.
-- Der Intake-Status 2 ist ein PII-freier Replay-Tombstone nach Änderung/Entfernung.
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cases' AND COLUMN_NAME = 'contact_payload_state');
SET @hogcare_sql = IF(@hogcare_exists = 0,
  'ALTER TABLE cases ADD COLUMN contact_payload_state TINYINT UNSIGNED NOT NULL DEFAULT 0',
  'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

CREATE TABLE IF NOT EXISTS case_contact_details (
  tenant_id BIGINT UNSIGNED NOT NULL,
  case_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(190) NULL,
  street VARCHAR(190) NULL,
  postal_code VARCHAR(20) NULL,
  city VARCHAR(120) NULL,
  phone VARCHAR(64) NULL,
  mobile VARCHAR(64) NULL,
  email VARCHAR(190) NULL,
  relationship VARCHAR(100) NULL,
  note TEXT NULL,
  intake_payload_hash CHAR(64) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (case_id),
  KEY idx_case_contact_tenant (tenant_id),
  CONSTRAINT fk_case_contact_case_tenant FOREIGN KEY (tenant_id, case_id)
    REFERENCES cases(tenant_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
