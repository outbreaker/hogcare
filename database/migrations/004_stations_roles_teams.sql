-- HogCare Kern: Stationskuerzel, Mehrfachrollen, Teams (Issues #15-#17).
-- Additiv und rueckwaertskompatibel fuer die gemeinsame Test-DB:
-- bestehender Code ignoriert neue Spalten/Tabellen.
ALTER TABLE stations ADD COLUMN code VARCHAR(12) NULL;
UPDATE stations SET code = UPPER(LEFT(REPLACE(slug, '-', ''), 12)) WHERE code IS NULL;
ALTER TABLE stations MODIFY code VARCHAR(12) NOT NULL;
ALTER TABLE stations ADD UNIQUE KEY uq_station_tenant_code (tenant_id, code);

CREATE TABLE IF NOT EXISTS membership_roles (
  membership_id BIGINT UNSIGNED NOT NULL,
  role_key VARCHAR(50) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (membership_id, role_key),
  KEY idx_membership_role_key (role_key),
  CONSTRAINT fk_membership_role_membership FOREIGN KEY (membership_id)
    REFERENCES tenant_memberships(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- Backfill: bisheriges role_key 'admin' wird Mehrfachrolle, 'member'
-- bleibt bewusst ohne Fachrolle (nur Basiszugriff).
INSERT IGNORE INTO membership_roles (membership_id, role_key)
SELECT id, 'admin' FROM tenant_memberships WHERE role_key = 'admin';

CREATE TABLE IF NOT EXISTS teams (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(160) NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_team_tenant_name (tenant_id, name),
  CONSTRAINT fk_team_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS team_members (
  team_id BIGINT UNSIGNED NOT NULL,
  membership_id BIGINT UNSIGNED NOT NULL,
  team_role VARCHAR(20) NOT NULL DEFAULT 'member',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (team_id, membership_id),
  KEY idx_team_member_membership (membership_id),
  CONSTRAINT fk_team_member_team FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE CASCADE,
  CONSTRAINT fk_team_member_membership FOREIGN KEY (membership_id)
    REFERENCES tenant_memberships(id) ON DELETE CASCADE,
  CONSTRAINT chk_team_role CHECK (team_role IN ('leader', 'deputy', 'member'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
