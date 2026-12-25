-- Retention Finder/Kontakt (Issue #38): konfigurierbare Frist pro Verein.
-- Default 2 Jahre nach Fallabschluss-Jahr. Nur Einstellung, keine Loeschung.
CREATE TABLE IF NOT EXISTS tenant_retention_settings (
  tenant_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  retention_years TINYINT UNSIGNED NOT NULL DEFAULT 2,
  updated_by_membership_id BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_retention_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id),
  CONSTRAINT fk_retention_membership_tenant FOREIGN KEY (tenant_id, updated_by_membership_id) REFERENCES tenant_memberships(tenant_id, id),
  CONSTRAINT chk_retention_years CHECK (retention_years BETWEEN 0 AND 30)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tenant_retention_settings' AND CONSTRAINT_NAME = 'fk_retention_membership_tenant');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE tenant_retention_settings ADD CONSTRAINT fk_retention_membership_tenant FOREIGN KEY (tenant_id, updated_by_membership_id) REFERENCES tenant_memberships(tenant_id, id)', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
