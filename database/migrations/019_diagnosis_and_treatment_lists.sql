-- HogCare Diagnose und Behandlung (Issue #27).
-- Mandantenbezogene, erweiterbare Auswahllisten und append-only
-- klinische Falleintraege. Additiv und idempotent fuer gemeinsame DBs.
CREATE TABLE IF NOT EXISTS clinical_list_items (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL,
  list_key VARCHAR(32) NOT NULL,
  code VARCHAR(64) NOT NULL,
  label VARCHAR(255) NOT NULL,
  sort_order INT UNSIGNED NOT NULL DEFAULT 0,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_clinical_list_tenant_code (tenant_id, list_key, code),
  UNIQUE KEY uq_clinical_list_tenant_id (tenant_id, id),
  KEY idx_clinical_list_active (tenant_id, list_key, is_active, sort_order, id),
  CONSTRAINT fk_clinical_list_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants(id) ON DELETE CASCADE,
  CONSTRAINT chk_clinical_list_key CHECK (list_key IN ('intake_reason','diagnosis','finding')),
  CONSTRAINT chk_clinical_list_label CHECK (CHAR_LENGTH(TRIM(label)) BETWEEN 1 AND 255)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Neutrale Defaults, keine Therapie-/Medikationsempfehlung.
INSERT INTO clinical_list_items (tenant_id, list_key, code, label, sort_order)
SELECT id, 'intake_reason', 'zufallsfund', 'Zufallsfund', 10
FROM tenants
ON DUPLICATE KEY UPDATE label = label;
INSERT INTO clinical_list_items (tenant_id, list_key, code, label, sort_order)
SELECT id, 'intake_reason', 'abgabe', 'Abgabe', 20
FROM tenants
ON DUPLICATE KEY UPDATE label = label;
INSERT INTO clinical_list_items (tenant_id, list_key, code, label, sort_order)
SELECT id, 'intake_reason', 'fund_sichtung', 'Fund-/Sichtung', 30
FROM tenants
ON DUPLICATE KEY UPDATE label = label;
INSERT INTO clinical_list_items (tenant_id, list_key, code, label, sort_order)
SELECT id, 'diagnosis', 'unklar', 'Unklar', 10
FROM tenants
ON DUPLICATE KEY UPDATE label = label;
INSERT INTO clinical_list_items (tenant_id, list_key, code, label, sort_order)
SELECT id, 'diagnosis', 'untersuchung_ausstehend', 'Untersuchung ausstehend', 20
FROM tenants
ON DUPLICATE KEY UPDATE label = label;
INSERT INTO clinical_list_items (tenant_id, list_key, code, label, sort_order)
SELECT id, 'finding', 'unauffaellig', 'Unauffällig', 10
FROM tenants
ON DUPLICATE KEY UPDATE label = label;
INSERT INTO clinical_list_items (tenant_id, list_key, code, label, sort_order)
SELECT id, 'finding', 'auffaellig', 'Auffällig', 20
FROM tenants
ON DUPLICATE KEY UPDATE label = label;
INSERT INTO clinical_list_items (tenant_id, list_key, code, label, sort_order)
SELECT id, 'finding', 'untersuchung_ausstehend', 'Untersuchung ausstehend', 30
FROM tenants
ON DUPLICATE KEY UPDATE label = label;

CREATE TABLE IF NOT EXISTS case_clinical_entries (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL,
  case_id BIGINT UNSIGNED NOT NULL,
  entry_type VARCHAR(16) NOT NULL,
  entry_kind VARCHAR(16) NOT NULL DEFAULT 'normal',
  occurred_at DATETIME NOT NULL,
  recorded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  author_membership_id BIGINT UNSIGNED NOT NULL,
  phase_snapshot VARCHAR(32) NULL,
  list_item_id BIGINT UNSIGNED NULL,
  list_key VARCHAR(32) NULL,
  list_label_snapshot VARCHAR(255) NULL,
  free_text TEXT NULL,
  corrects_entry_id BIGINT UNSIGNED NULL,
  correction_reason VARCHAR(500) NULL,
  idempotency_key VARCHAR(128) NOT NULL,
  UNIQUE KEY uq_clinical_tenant_id (tenant_id, id),
  UNIQUE KEY uq_clinical_tenant_case_type_id (tenant_id, case_id, entry_type, id),
  UNIQUE KEY uq_clinical_tenant_idempotency (tenant_id, idempotency_key),
  UNIQUE KEY uq_clinical_tenant_corrects (tenant_id, corrects_entry_id),
  KEY idx_clinical_case_occurred (tenant_id, case_id, occurred_at, id),
  CONSTRAINT fk_clinical_case_tenant FOREIGN KEY (tenant_id, case_id)
    REFERENCES cases(tenant_id, id),
  CONSTRAINT fk_clinical_author_tenant FOREIGN KEY (tenant_id, author_membership_id)
    REFERENCES tenant_memberships(tenant_id, id),
  CONSTRAINT fk_clinical_entry_list_tenant FOREIGN KEY (tenant_id, list_item_id)
    REFERENCES clinical_list_items(tenant_id, id),
  CONSTRAINT fk_clinical_corrects_tenant_case_type
    FOREIGN KEY (tenant_id, case_id, entry_type, corrects_entry_id)
    REFERENCES case_clinical_entries(tenant_id, case_id, entry_type, id),
  CONSTRAINT chk_clinical_type CHECK (entry_type IN ('diagnosis','finding','treatment','woundcare','control')),
  CONSTRAINT chk_clinical_kind CHECK (entry_kind IN ('normal','correction','void')),
  CONSTRAINT chk_clinical_entry_list_key CHECK (list_key IS NULL OR list_key IN ('diagnosis','finding')),
  CONSTRAINT chk_clinical_correction CHECK (
    (entry_kind = 'normal' AND corrects_entry_id IS NULL AND correction_reason IS NULL)
    OR (entry_kind IN ('correction','void') AND corrects_entry_id IS NOT NULL AND correction_reason IS NOT NULL)
  ),
  CONSTRAINT chk_clinical_void CHECK (
    entry_kind <> 'void' OR (list_item_id IS NULL AND list_key IS NULL AND free_text IS NULL)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Snapshot-Spalte auch nachtraeglich sichern, falls eine Vorschau die
-- Tabelle in der gemeinsamen Test-DB bereits ohne sie angelegt hat.
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_clinical_entries'
    AND COLUMN_NAME = 'list_label_snapshot');
SET @hogcare_sql = IF(@hogcare_exists = 0,
  'ALTER TABLE case_clinical_entries ADD COLUMN list_label_snapshot VARCHAR(255) NULL AFTER list_key',
  'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

LOCK TABLES case_clinical_entries WRITE;
DROP TRIGGER IF EXISTS trg_case_clinical_no_update;
DROP TRIGGER IF EXISTS trg_case_clinical_no_delete;
CREATE TRIGGER trg_case_clinical_no_update
  BEFORE UPDATE ON case_clinical_entries
  FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'case_clinical_entries is append-only';
CREATE TRIGGER trg_case_clinical_no_delete
  BEFORE DELETE ON case_clinical_entries
  FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'case_clinical_entries is append-only';
UNLOCK TABLES;
