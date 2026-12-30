-- Schicht-Bedarf (#211): Wochen-Template je Station plus
-- Tages-Overrides. Ein Marker in shift_demand_override_days ersetzt
-- das Template des Starttags vollstaendig; auch 0 Fenster sind ein
-- gueltiger (neutraler) Override. Uebernacht-Fenster (Ende < Start)
-- enden am Folgetag. Additiv/idempotent, Bestand bleibt gueltig.
-- Zusammengesetzte FKs brauchen (tenant_id, id) als Parent-Key auf
-- stations (009) und tenant_memberships (004); hier wie in 018
-- idempotent abgesichert wiederholt.
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stations' AND INDEX_NAME = 'uq_station_tenant_id');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE stations ADD UNIQUE KEY uq_station_tenant_id (tenant_id, id)', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tenant_memberships' AND INDEX_NAME = 'uq_membership_tenant_id');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE tenant_memberships ADD UNIQUE KEY uq_membership_tenant_id (tenant_id, id)', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

CREATE TABLE IF NOT EXISTS shift_demand_templates (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL,
  station_id BIGINT UNSIGNED NOT NULL,
  weekday TINYINT UNSIGNED NOT NULL,
  starts_at TIME NOT NULL,
  ends_at TIME NOT NULL,
  min_persons SMALLINT UNSIGNED NOT NULL,
  max_persons SMALLINT UNSIGNED NOT NULL,
  notes VARCHAR(500) NULL,
  created_by_membership_id BIGINT UNSIGNED NOT NULL,
  updated_by_membership_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_shift_demand_template_tenant_id (tenant_id, id),
  KEY idx_shift_demand_template_station_weekday (tenant_id, station_id, weekday),
  CONSTRAINT fk_shift_demand_template_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants(id),
  CONSTRAINT fk_shift_demand_template_station_tenant FOREIGN KEY (tenant_id, station_id)
    REFERENCES stations(tenant_id, id),
  CONSTRAINT fk_shift_demand_template_created_by_tenant FOREIGN KEY (tenant_id, created_by_membership_id)
    REFERENCES tenant_memberships(tenant_id, id),
  CONSTRAINT fk_shift_demand_template_updated_by_tenant FOREIGN KEY (tenant_id, updated_by_membership_id)
    REFERENCES tenant_memberships(tenant_id, id),
  CONSTRAINT chk_shift_demand_template_weekday CHECK (weekday BETWEEN 1 AND 7),
  CONSTRAINT chk_shift_demand_template_persons CHECK (
    min_persons >= 0 AND max_persons >= min_persons AND max_persons <= 100
  ),
  CONSTRAINT chk_shift_demand_template_times CHECK (starts_at <> ends_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS shift_demand_override_days (
  tenant_id BIGINT UNSIGNED NOT NULL,
  station_id BIGINT UNSIGNED NOT NULL,
  demand_date DATE NOT NULL,
  created_by_membership_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id, station_id, demand_date),
  CONSTRAINT fk_shift_demand_override_day_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants(id),
  CONSTRAINT fk_shift_demand_override_day_station_tenant FOREIGN KEY (tenant_id, station_id)
    REFERENCES stations(tenant_id, id),
  CONSTRAINT fk_shift_demand_override_day_created_by_tenant FOREIGN KEY (tenant_id, created_by_membership_id)
    REFERENCES tenant_memberships(tenant_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS shift_demand_overrides (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL,
  station_id BIGINT UNSIGNED NOT NULL,
  demand_date DATE NOT NULL,
  starts_at TIME NOT NULL,
  ends_at TIME NOT NULL,
  min_persons SMALLINT UNSIGNED NOT NULL,
  max_persons SMALLINT UNSIGNED NOT NULL,
  notes VARCHAR(500) NULL,
  created_by_membership_id BIGINT UNSIGNED NOT NULL,
  updated_by_membership_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_shift_demand_override_tenant_id (tenant_id, id),
  KEY idx_shift_demand_override_station_date (tenant_id, station_id, demand_date),
  CONSTRAINT fk_shift_demand_override_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants(id),
  CONSTRAINT fk_shift_demand_override_station_tenant FOREIGN KEY (tenant_id, station_id)
    REFERENCES stations(tenant_id, id),
  CONSTRAINT fk_shift_demand_override_day FOREIGN KEY (tenant_id, station_id, demand_date)
    REFERENCES shift_demand_override_days(tenant_id, station_id, demand_date),
  CONSTRAINT fk_shift_demand_override_created_by_tenant FOREIGN KEY (tenant_id, created_by_membership_id)
    REFERENCES tenant_memberships(tenant_id, id),
  CONSTRAINT fk_shift_demand_override_updated_by_tenant FOREIGN KEY (tenant_id, updated_by_membership_id)
    REFERENCES tenant_memberships(tenant_id, id),
  CONSTRAINT chk_shift_demand_override_persons CHECK (
    min_persons >= 0 AND max_persons >= min_persons AND max_persons <= 100
  ),
  CONSTRAINT chk_shift_demand_override_times CHECK (starts_at <> ends_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
