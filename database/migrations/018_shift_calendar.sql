-- Schichtkalender: Slots und historisierte Teilnahmen (Issue #35).
-- Beide Tabellen sind tenantgebunden; zusammengesetzte Fremdschluessel
-- verhindern Bezüge zu fremden Stationen oder Mitgliedschaften.
-- Der zusammengesetzte FK auf stations braucht (tenant_id, id) als
-- eindeutigen Parent-Key: Migration 009 legt ihn bereits an, hier wie
-- in 011 idempotent abgesichert wiederholt, damit 018 eigenstaendig
-- gegen jede bestehende Struktur laeuft.
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stations' AND INDEX_NAME = 'uq_station_tenant_id');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE stations ADD UNIQUE KEY uq_station_tenant_id (tenant_id, id)', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

CREATE TABLE IF NOT EXISTS shift_slots (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL,
  station_id BIGINT UNSIGNED NOT NULL,
  shift_date DATE NOT NULL,
  label VARCHAR(120) NOT NULL,
  starts_at TIME NOT NULL,
  ends_at TIME NOT NULL,
  capacity SMALLINT UNSIGNED NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_by_membership_id BIGINT UNSIGNED NOT NULL,
  updated_by_membership_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_shift_slot_tenant_id (tenant_id, id),
  KEY idx_shift_slot_station_date (tenant_id, station_id, shift_date, is_active),
  CONSTRAINT fk_shift_slot_station_tenant FOREIGN KEY (tenant_id, station_id)
    REFERENCES stations(tenant_id, id),
  CONSTRAINT fk_shift_slot_created_by_tenant FOREIGN KEY (tenant_id, created_by_membership_id)
    REFERENCES tenant_memberships(tenant_id, id),
  CONSTRAINT fk_shift_slot_updated_by_tenant FOREIGN KEY (tenant_id, updated_by_membership_id)
    REFERENCES tenant_memberships(tenant_id, id),
  CONSTRAINT chk_shift_slot_capacity CHECK (capacity BETWEEN 1 AND 500),
  CONSTRAINT chk_shift_slot_label CHECK (CHAR_LENGTH(TRIM(label)) BETWEEN 1 AND 120),
  CONSTRAINT chk_shift_slot_active CHECK (is_active IN (0, 1)),
  CONSTRAINT chk_shift_slot_times CHECK (starts_at <> ends_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS shift_participations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL,
  slot_id BIGINT UNSIGNED NOT NULL,
  membership_id BIGINT UNSIGNED NOT NULL,
  assigned_by_membership_id BIGINT UNSIGNED NOT NULL,
  replaces_membership_id BIGINT UNSIGNED NULL,
  assigned_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  ended_at TIMESTAMP(6) NULL,
  ended_by_membership_id BIGINT UNSIGNED NULL,
  end_reason VARCHAR(24) NULL,
  active_membership_id BIGINT UNSIGNED GENERATED ALWAYS AS (IF(ended_at IS NULL, membership_id, NULL)) STORED,
  UNIQUE KEY uq_shift_participation_active (tenant_id, slot_id, active_membership_id),
  UNIQUE KEY uq_shift_participation_tenant_id (tenant_id, id),
  KEY idx_shift_participation_slot (tenant_id, slot_id, ended_at),
  KEY idx_shift_participation_member (tenant_id, membership_id, ended_at),
  CONSTRAINT fk_shift_participation_slot_tenant FOREIGN KEY (tenant_id, slot_id)
    REFERENCES shift_slots(tenant_id, id),
  CONSTRAINT fk_shift_participation_member_tenant FOREIGN KEY (tenant_id, membership_id)
    REFERENCES tenant_memberships(tenant_id, id),
  CONSTRAINT fk_shift_participation_assigned_by_tenant FOREIGN KEY (tenant_id, assigned_by_membership_id)
    REFERENCES tenant_memberships(tenant_id, id),
  CONSTRAINT fk_shift_participation_replaces_tenant FOREIGN KEY (tenant_id, replaces_membership_id)
    REFERENCES tenant_memberships(tenant_id, id),
  CONSTRAINT fk_shift_participation_ended_by_tenant FOREIGN KEY (tenant_id, ended_by_membership_id)
    REFERENCES tenant_memberships(tenant_id, id),
  CONSTRAINT chk_shift_participation_end CHECK (
    (ended_at IS NULL AND ended_by_membership_id IS NULL AND end_reason IS NULL)
    OR (ended_at IS NOT NULL AND ended_by_membership_id IS NOT NULL AND end_reason IS NOT NULL
        AND end_reason IN ('self_leave', 'removed', 'substituted'))
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
