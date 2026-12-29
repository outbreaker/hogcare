-- Zuweisung Zieltyp zuerst (#204): Station ohne Einzelperson und
-- Tierarzt-Verzeichnis (Kontakt, kein User). Additiv/rueckwaerts-
-- kompatibel: bestehende Zuweisungen (Person) bleiben gueltig,
-- membership_id wird nur nullable, neue Spalten sind optional.
CREATE TABLE IF NOT EXISTS veterinarians (
  tenant_id BIGINT UNSIGNED NOT NULL,
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(190) NOT NULL,
  contact_person VARCHAR(190) NULL,
  phone VARCHAR(64) NULL,
  email VARCHAR(190) NULL,
  street VARCHAR(190) NULL,
  postal_code VARCHAR(20) NULL,
  city VARCHAR(120) NULL,
  note TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id), UNIQUE KEY uq_veterinarian_tenant_id (tenant_id, id),
  KEY idx_veterinarian_tenant_name (tenant_id, name),
  CONSTRAINT fk_veterinarian_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- Stations-Kurzschluessel fuer zusammengesetzte FKs (falls fehlend).
SET @s=(SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='stations' AND INDEX_NAME='uq_station_tenant_id');
SET @q=IF(@s=0,'ALTER TABLE stations ADD UNIQUE KEY uq_station_tenant_id (tenant_id, id)','DO 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @s=(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='case_assignments' AND COLUMN_NAME='station_id');
SET @q=IF(@s=0,'ALTER TABLE case_assignments ADD COLUMN station_id BIGINT UNSIGNED NULL, ADD KEY idx_assignment_tenant_station (tenant_id, station_id, ended_at), ADD CONSTRAINT fk_assignment_station_tenant FOREIGN KEY (tenant_id, station_id) REFERENCES stations(tenant_id, id)','DO 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @s=(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='case_assignments' AND COLUMN_NAME='veterinarian_id');
SET @q=IF(@s=0,'ALTER TABLE case_assignments ADD COLUMN veterinarian_id BIGINT UNSIGNED NULL, ADD KEY idx_assignment_tenant_vet (tenant_id, veterinarian_id, ended_at), ADD CONSTRAINT fk_assignment_vet_tenant FOREIGN KEY (tenant_id, veterinarian_id) REFERENCES veterinarians(tenant_id, id)','DO 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @s=(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='case_assignments' AND COLUMN_NAME='target_type');
SET @q=IF(@s=0,'ALTER TABLE case_assignments ADD COLUMN target_type VARCHAR(16) NULL','DO 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
-- Person darf bei Station/Tierarzt-Kontakt leer sein.
ALTER TABLE case_assignments MODIFY membership_id BIGINT UNSIGNED NULL;
SET @s=(SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='case_assignments' AND CONSTRAINT_NAME='chk_assignment_target');
SET @q=IF(@s=0,'ALTER TABLE case_assignments ADD CONSTRAINT chk_assignment_target CHECK ((phase IN (''innen'',''aussen'') AND membership_id IS NOT NULL) OR (phase=''station'' AND veterinarian_id IS NULL) OR (phase=''tierarzt'' AND (membership_id IS NOT NULL OR veterinarian_id IS NOT NULL)))','DO 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
