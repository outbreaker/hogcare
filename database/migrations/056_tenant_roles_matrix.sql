-- Editierbare Berechtigungsmatrix und eigene Rollen je Verein
-- (Issue #259 Scheibe 2). Additiv/idempotent und
-- rueckwaertskompatibel: Ohne Zeilen gelten exakt die bisherigen
-- Standardwerte aus permissions-lib.php; aeltere App-Versionen
-- ignorieren die Tabellen. Eigene Rollen sind nur
-- Berechtigungsbuendel dieses Vereins, keine Fachrollen.
CREATE TABLE IF NOT EXISTS tenant_custom_roles (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL,
  role_key VARCHAR(50) NOT NULL,
  label VARCHAR(80) NOT NULL,
  description VARCHAR(255) NOT NULL DEFAULT '',
  created_by_user_id BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_tenant_custom_role_key (tenant_id, role_key),
  UNIQUE KEY uq_tenant_custom_role_label (tenant_id, label),
  KEY idx_tenant_custom_role_tenant (tenant_id),
  CONSTRAINT fk_tenant_custom_role_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS tenant_role_permission_overrides (
  tenant_id BIGINT UNSIGNED NOT NULL,
  role_key VARCHAR(50) NOT NULL,
  permission_key VARCHAR(80) NOT NULL,
  is_granted TINYINT(1) NOT NULL,
  updated_by_user_id BIGINT UNSIGNED NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id, role_key, permission_key),
  KEY idx_tenant_role_permission_tenant (tenant_id),
  CONSTRAINT fk_tenant_role_permission_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS tenant_permission_matrix_state (
  tenant_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  version INT UNSIGNED NOT NULL DEFAULT 1,
  updated_by_user_id BIGINT UNSIGNED NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_tenant_permission_matrix_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
