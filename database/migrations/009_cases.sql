-- HogCare Aufnahme/Fallakte-Grundlage (Issue #22).
-- Additiv, idempotent und rueckwaertskompatibel fuer die gemeinsame
-- Test-DB: neue Tabellen plus ein abgesicherter Unique-Key auf stations.
-- Finder-Personendaten liegen bewusst in einer eigenen Tabelle, damit
-- Labor-Sichten sie strukturell nicht mitlesen koennen.
-- Kein Status-/Box-Modell hier: Werte sind noch offen (#23/#24) und
-- werden nicht erfunden, eine spaetere Migration ergaenzt sie additiv.
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stations' AND INDEX_NAME = 'uq_station_tenant_id');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE stations ADD UNIQUE KEY uq_station_tenant_id (tenant_id, id)', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

CREATE TABLE IF NOT EXISTS cases (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL,
  station_id BIGINT UNSIGNED NOT NULL,
  intake_at DATETIME NOT NULL,
  case_number_year SMALLINT UNSIGNED NOT NULL,
  case_number_seq INT UNSIGNED NOT NULL,
  case_number VARCHAR(64) NOT NULL,
  intake_reason VARCHAR(255) NULL,
  weight_grams INT UNSIGNED NULL,
  sex VARCHAR(64) NULL,
  age_class VARCHAR(64) NULL,
  condition_notes TEXT NULL,
  notes TEXT NULL,
  created_by_membership_id BIGINT UNSIGNED NOT NULL,
  idempotency_key VARCHAR(128) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_case_tenant_id (tenant_id, id),
  UNIQUE KEY uq_case_station_year_seq (station_id, case_number_year, case_number_seq),
  UNIQUE KEY uq_case_tenant_number (tenant_id, case_number),
  UNIQUE KEY uq_case_tenant_idempotency (tenant_id, idempotency_key),
  KEY idx_case_tenant_intake (tenant_id, intake_at),
  CONSTRAINT fk_case_station_tenant FOREIGN KEY (tenant_id, station_id)
    REFERENCES stations(tenant_id, id),
  CONSTRAINT fk_case_creator_tenant FOREIGN KEY (tenant_id, created_by_membership_id)
    REFERENCES tenant_memberships(tenant_id, id),
  CONSTRAINT chk_case_weight CHECK (weight_grams IS NULL OR weight_grams > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS case_finder_details (
  tenant_id BIGINT UNSIGNED NOT NULL,
  case_id BIGINT UNSIGNED NOT NULL,
  finder_name VARCHAR(190) NOT NULL,
  find_location VARCHAR(255) NOT NULL,
  finder_contact VARCHAR(190) NULL,
  delivered_by VARCHAR(190) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (case_id),
  KEY idx_finder_tenant (tenant_id),
  CONSTRAINT fk_finder_case_tenant FOREIGN KEY (tenant_id, case_id)
    REFERENCES cases(tenant_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS case_number_counters (
  tenant_id BIGINT UNSIGNED NOT NULL,
  station_id BIGINT UNSIGNED NOT NULL,
  year SMALLINT UNSIGNED NOT NULL,
  last_seq INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (tenant_id, station_id, year),
  CONSTRAINT fk_counter_station_tenant FOREIGN KEY (tenant_id, station_id)
    REFERENCES stations(tenant_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
