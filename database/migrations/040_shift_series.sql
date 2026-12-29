-- Schicht-Serientermine (#212): Termine einer Serie teilen eine
-- series_id, damit sie einzeln, alle oder ab einem Tag geaendert/
-- geloescht werden koennen. Einzelschichten haben series_id NULL.
-- Additiv/idempotent, Bestand bleibt unveraendert gueltig.
CREATE TABLE IF NOT EXISTS shift_series (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL,
  created_by_membership_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_shift_series_tenant_id (tenant_id, id),
  CONSTRAINT fk_shift_series_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants(id),
  CONSTRAINT fk_shift_series_created_by_tenant FOREIGN KEY (tenant_id, created_by_membership_id)
    REFERENCES tenant_memberships(tenant_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shift_slots' AND COLUMN_NAME = 'series_id');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE shift_slots ADD COLUMN series_id BIGINT UNSIGNED NULL, ADD KEY idx_shift_slot_series (tenant_id, series_id, shift_date), ADD CONSTRAINT fk_shift_slot_series_tenant FOREIGN KEY (tenant_id, series_id) REFERENCES shift_series(tenant_id, id)', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
