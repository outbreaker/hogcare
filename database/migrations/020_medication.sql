-- Alle Medikationsänderungen sind unveränderliche Ereignisse.
CREATE TABLE IF NOT EXISTS case_medication_records (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL,
  case_id BIGINT UNSIGNED NOT NULL,
  author_membership_id BIGINT UNSIGNED NOT NULL,
  action VARCHAR(16) NOT NULL,
  order_id BIGINT UNSIGNED NULL,
  target_id BIGINT UNSIGNED NULL,
  payload LONGTEXT NOT NULL,
  warnings TEXT NULL,
  idempotency_key VARCHAR(128) NOT NULL,
  recorded_at VARCHAR(20) NOT NULL,
  UNIQUE KEY uq_medication_tenant_id (tenant_id, id),
  UNIQUE KEY uq_medication_tenant_case_id (tenant_id, case_id, id),
  UNIQUE KEY uq_medication_idempotency (tenant_id, idempotency_key),
  KEY idx_medication_case (tenant_id, case_id, id),
  CONSTRAINT fk_medication_case FOREIGN KEY (tenant_id, case_id) REFERENCES cases(tenant_id, id),
  CONSTRAINT fk_medication_author FOREIGN KEY (tenant_id, author_membership_id) REFERENCES tenant_memberships(tenant_id, id),
  CONSTRAINT fk_medication_order FOREIGN KEY (tenant_id, case_id, order_id) REFERENCES case_medication_records(tenant_id, case_id, id),
  CONSTRAINT chk_medication_action CHECK (action IN ('order','revise','stop','grant','revoke','event','correct'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

LOCK TABLES case_medication_records WRITE;
DROP TRIGGER IF EXISTS trg_case_medication_no_update;
DROP TRIGGER IF EXISTS trg_case_medication_no_delete;
CREATE TRIGGER trg_case_medication_no_update BEFORE UPDATE ON case_medication_records
  FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'case_medication_records is append-only';
CREATE TRIGGER trg_case_medication_no_delete BEFORE DELETE ON case_medication_records
  FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'case_medication_records is append-only';
UNLOCK TABLES;
