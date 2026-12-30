-- Auffaelligkeitsmeldungen bearbeiten (#215): eigene offene/
-- dokumentierte Meldung darf der Melder korrigieren; die Meldung
-- wird als „Bearbeitet“ gekennzeichnet (wer/wann). Additiv/
-- idempotent, rueckwaertskompatibel: NULL = nie bearbeitet,
-- Altbestand und alter Code bleiben unveraendert. Nummer 045,
-- weil 043/044 in einem parallelen PR vergeben sind; der Runner
-- wendet nicht verzeichnete Migrationen in Dateireihenfolge an,
-- eine Luecke ist unproblematisch.
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_alerts' AND COLUMN_NAME = 'edited_by_membership_id');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE case_alerts ADD COLUMN edited_by_membership_id BIGINT UNSIGNED NULL', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_alerts' AND COLUMN_NAME = 'edited_at');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE case_alerts ADD COLUMN edited_at TIMESTAMP NULL', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

-- Bearbeiter vereinsgebunden wie Melder/Entscheider.
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_alerts' AND CONSTRAINT_NAME = 'fk_case_alert_edited_by_tenant');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE case_alerts ADD CONSTRAINT fk_case_alert_edited_by_tenant FOREIGN KEY (tenant_id, edited_by_membership_id) REFERENCES tenant_memberships(tenant_id, id)', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
