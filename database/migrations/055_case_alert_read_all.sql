-- Gelesen fuer alle durch die Stationsleitung (#255, Ergaenzung):
-- Meldungen ohne Entscheidungsbedarf kann die Stationsleitung
-- (oder Admin) fuer alle Benutzer als gelesen markieren, damit
-- sie in keiner Uebersicht mehr stehen; Entscheidungs-Hinweise
-- bleiben davon unberuehrt (offene Entscheidungen sind nicht
-- markierbar). Gespeichert wird die gelesene Version plus wer/
-- wann; Bearbeiten erhoeht die Version und macht die Meldung
-- wieder fuer alle ungelesen. Persoenlicher Gelesen-Stand
-- (Migration 054) bleibt daneben bestehen. Eigene Migration,
-- weil 054 auf der gemeinsamen Test-DB schon angewendet sein
-- kann. Additiv/idempotent, rueckwaertskompatibel.
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_alerts' AND COLUMN_NAME = 'read_all_version');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE case_alerts ADD COLUMN read_all_version INT UNSIGNED NULL', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_alerts' AND COLUMN_NAME = 'read_all_by_membership_id');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE case_alerts ADD COLUMN read_all_by_membership_id BIGINT UNSIGNED NULL', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_alerts' AND COLUMN_NAME = 'read_all_at');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE case_alerts ADD COLUMN read_all_at TIMESTAMP NULL', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_alerts' AND CONSTRAINT_NAME = 'fk_case_alert_read_all_by_tenant');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE case_alerts ADD CONSTRAINT fk_case_alert_read_all_by_tenant FOREIGN KEY (tenant_id, read_all_by_membership_id) REFERENCES tenant_memberships(tenant_id, id)', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
