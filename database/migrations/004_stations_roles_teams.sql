-- HogCare Kern: Stationskuerzel, Mehrfachrollen, Teams (Issues #15-#17).
-- Additiv und rueckwaertskompatibel fuer die gemeinsame Test-DB.
-- MySQL committet DDL implizit: Jeder ALTER-Schritt ist daher einzeln
-- per information_schema abgesichert und nach Teilfehlern erneut ausfuehrbar.
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stations' AND COLUMN_NAME = 'code');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE stations ADD COLUMN code VARCHAR(32) NULL', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
-- Bestehende Kuerzel (z. B. DEMO) bleiben unveraendert. Nur neue NULL-
-- Werte werden gefuellt, kollisionsfrei durch die global eindeutige
-- Stations-ID als Suffix. VARCHAR(32) traegt auch 20-stellige BIGINT-IDs
-- plus Praefix und Bindestrich; vor dem Backfill vergroessern, falls eine
-- Teilausfuehrung die Spalte noch schmaler angelegt hat.
ALTER TABLE stations MODIFY code VARCHAR(32) NULL;
UPDATE stations
SET code = CONCAT(LEFT(UPPER(REPLACE(slug, '-', '')), 11), '-', id)
WHERE code IS NULL OR code = ''
   OR code = CONCAT(LEFT(UPPER(REPLACE(slug, '-', '')), 11), '-');
ALTER TABLE stations MODIFY code VARCHAR(32) NOT NULL;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stations' AND INDEX_NAME = 'uq_station_tenant_code');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE stations ADD UNIQUE KEY uq_station_tenant_code (tenant_id, code)', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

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

-- Zusammengesetzte Fremdschluessel unten brauchen (tenant_id, id) als
-- eindeutigen Schluessel der Elterntabellen.
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tenant_memberships' AND INDEX_NAME = 'uq_membership_tenant_id');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE tenant_memberships ADD UNIQUE KEY uq_membership_tenant_id (tenant_id, id)', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

CREATE TABLE IF NOT EXISTS teams (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(160) NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_team_tenant_name (tenant_id, name),
  UNIQUE KEY uq_team_tenant_id (tenant_id, id),
  CONSTRAINT fk_team_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- tenant_id steht bewusst in team_members: Die zusammengesetzten
-- Fremdschluessel erzwingen denselben Verein fuer Team und Mitgliedschaft.
CREATE TABLE IF NOT EXISTS team_members (
  tenant_id BIGINT UNSIGNED NOT NULL,
  team_id BIGINT UNSIGNED NOT NULL,
  membership_id BIGINT UNSIGNED NOT NULL,
  team_role VARCHAR(20) NOT NULL DEFAULT 'member',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (team_id, membership_id),
  KEY idx_team_member_membership (membership_id),
  KEY idx_team_member_tenant (tenant_id),
  CONSTRAINT fk_team_member_team_tenant FOREIGN KEY (tenant_id, team_id)
    REFERENCES teams(tenant_id, id) ON DELETE CASCADE,
  CONSTRAINT fk_team_member_membership_tenant FOREIGN KEY (tenant_id, membership_id)
    REFERENCES tenant_memberships(tenant_id, id) ON DELETE CASCADE,
  CONSTRAINT chk_team_role CHECK (team_role IN ('leader', 'deputy', 'member'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
