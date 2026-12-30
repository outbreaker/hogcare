-- Zuweisung Zieltyp zuerst (#204): Station ohne Einzelperson und
-- Tierarzt-Verzeichnis (Kontakt, kein User). Additiv/rueckwaerts-
-- kompatibel: bestehende Zuweisungen (Person) bleiben gueltig,
-- membership_id wird nur nullable, neue Spalten sind optional.
-- Idempotent auch bei Teil-Laeufen: Spalte, Index und FK werden
-- jeweils einzeln geprueft und ggf. nachgezogen.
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
-- station_id: Spalte, Index, FK einzeln.
SET @s=(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='case_assignments' AND COLUMN_NAME='station_id');
SET @q=IF(@s=0,'ALTER TABLE case_assignments ADD COLUMN station_id BIGINT UNSIGNED NULL','DO 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @s=(SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='case_assignments' AND INDEX_NAME='idx_assignment_tenant_station');
SET @q=IF(@s=0,'ALTER TABLE case_assignments ADD KEY idx_assignment_tenant_station (tenant_id, station_id, ended_at)','DO 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @s=(SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='case_assignments' AND CONSTRAINT_NAME='fk_assignment_station_tenant');
SET @q=IF(@s=0,'ALTER TABLE case_assignments ADD CONSTRAINT fk_assignment_station_tenant FOREIGN KEY (tenant_id, station_id) REFERENCES stations(tenant_id, id)','DO 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
-- veterinarian_id: Spalte, Index, FK einzeln.
SET @s=(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='case_assignments' AND COLUMN_NAME='veterinarian_id');
SET @q=IF(@s=0,'ALTER TABLE case_assignments ADD COLUMN veterinarian_id BIGINT UNSIGNED NULL','DO 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @s=(SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='case_assignments' AND INDEX_NAME='idx_assignment_tenant_vet');
SET @q=IF(@s=0,'ALTER TABLE case_assignments ADD KEY idx_assignment_tenant_vet (tenant_id, veterinarian_id, ended_at)','DO 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @s=(SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='case_assignments' AND CONSTRAINT_NAME='fk_assignment_vet_tenant');
SET @q=IF(@s=0,'ALTER TABLE case_assignments ADD CONSTRAINT fk_assignment_vet_tenant FOREIGN KEY (tenant_id, veterinarian_id) REFERENCES veterinarians(tenant_id, id)','DO 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @s=(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='case_assignments' AND COLUMN_NAME='target_type');
SET @q=IF(@s=0,'ALTER TABLE case_assignments ADD COLUMN target_type VARCHAR(16) NULL','DO 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
-- Person darf bei Station/Tierarzt-Kontakt leer sein.
ALTER TABLE case_assignments MODIFY membership_id BIGINT UNSIGNED NULL;
-- Altbestand angleichen: Winterschlaf war in der Vorschau kurz ein
-- Zieltyp/eine Phase, ist aber nur Zweck des Aussenplatzes. Vor dem
-- CHECK normalisieren, sonst scheitert er an solchen Zeilen.
UPDATE case_assignments SET phase = 'aussen' WHERE phase = 'winterschlaf';
UPDATE case_assignments SET target_type = 'aussen' WHERE target_type = 'winterschlaf';
-- Ungueltige Phase (Preview-Altbestand) faellt auf Station zurueck,
-- ungueltiger/fehlender Zieltyp auf die Phase; gueltiger Zieltyp ist
-- massgeblich und normalisiert eine abweichende Phase (z. B.
-- target_type = 'aussen' bei phase = 'innen'), sonst scheitert der
-- CHECK unten am Altbestand und blockiert den Deploy.
UPDATE case_assignments SET phase = 'station'
  WHERE phase NOT IN ('station','innen','aussen','tierarzt');
UPDATE case_assignments SET target_type = phase
  WHERE target_type IS NULL
     OR target_type NOT IN ('station','innen','aussen','tierarzt');
UPDATE case_assignments SET phase = target_type WHERE phase <> target_type;
-- Exklusive Ziel-Kombinationen des CHECK herstellen: fremde
-- Ziel-Spalten leeren, bei Tierarzt mit Person+Kontakt bleibt die
-- Person (Rechte/Sichtbarkeit), der Kontakt wird geleert.
UPDATE case_assignments SET station_id = NULL, veterinarian_id = NULL
  WHERE phase IN ('innen','aussen');
UPDATE case_assignments SET veterinarian_id = NULL WHERE phase = 'station';
UPDATE case_assignments SET station_id = NULL WHERE phase = 'tierarzt';
UPDATE case_assignments SET veterinarian_id = NULL
  WHERE phase = 'tierarzt' AND membership_id IS NOT NULL
    AND veterinarian_id IS NOT NULL;
-- Zeilen ohne zulaessiges Ziel (Innen/Aussen ohne Person, Tierarzt
-- ohne Person und Kontakt) werden Station-Zuweisungen ohne Person,
-- statt den Deploy zu blockieren; Platz und Historie bleiben.
UPDATE case_assignments SET phase = 'station', target_type = 'station',
    veterinarian_id = NULL
  WHERE (phase IN ('innen','aussen') AND membership_id IS NULL)
     OR (phase = 'tierarzt' AND membership_id IS NULL
         AND veterinarian_id IS NULL);
-- Zieltyp = Phase, Station aus dem Fall. Eine Legacy-Station-
-- Zuweisung mit Person behaelt ihre Person (membership_id bleibt).
UPDATE case_assignments a JOIN cases c ON c.tenant_id = a.tenant_id AND c.id = a.case_id
  SET a.station_id = c.station_id
  WHERE a.phase = 'station' AND a.station_id IS NULL;
-- Ziel-CHECK: exklusive Kombinationen je Phase, target_type = phase.
-- Alt-Station-Zuweisungen mit Person bleiben zulaessig; neue
-- Station-Zuweisungen ohne Person brauchen die Station.
SET @c=(SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME='chk_assignment_target');
SET @q=IF(@c IS NOT NULL AND @c NOT LIKE '%target_type%', 'ALTER TABLE case_assignments DROP CHECK chk_assignment_target', 'DO 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @s=(SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='case_assignments' AND CONSTRAINT_NAME='chk_assignment_target');
SET @q=IF(@s=0,'ALTER TABLE case_assignments ADD CONSTRAINT chk_assignment_target CHECK ((target_type IS NULL OR target_type = phase) AND ((phase IN (''innen'',''aussen'') AND membership_id IS NOT NULL AND station_id IS NULL AND veterinarian_id IS NULL) OR (phase = ''station'' AND veterinarian_id IS NULL AND (membership_id IS NOT NULL OR station_id IS NOT NULL)) OR (phase = ''tierarzt'' AND station_id IS NULL AND ((membership_id IS NOT NULL) <> (veterinarian_id IS NOT NULL)))))','DO 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
