-- Schicht-Bedarf (#211): Geltungszeitraum je Template-Fenster.
-- starts_on/ends_on begrenzen, an welchen Tagen das Wochen-Template
-- wirksam ist (Beginn-Datum/Enddatum im Formular, Enddatum dort
-- standardmaessig heute). NULL = ohne Begrenzung, damit Bestand und
-- alte Clients unveraendert fuer alle Wochen gelten.
-- Additiv/idempotent; eigene Migration statt 043 zu aendern, weil
-- 043 auf der gemeinsamen Vorschau-DB schon angewendet sein kann.
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shift_demand_templates' AND COLUMN_NAME = 'starts_on');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE shift_demand_templates ADD COLUMN starts_on DATE NULL', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shift_demand_templates' AND COLUMN_NAME = 'ends_on');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE shift_demand_templates ADD COLUMN ends_on DATE NULL', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shift_demand_templates' AND CONSTRAINT_NAME = 'chk_shift_demand_template_dates');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE shift_demand_templates ADD CONSTRAINT chk_shift_demand_template_dates CHECK (starts_on IS NULL OR ends_on IS NULL OR ends_on >= starts_on)', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
