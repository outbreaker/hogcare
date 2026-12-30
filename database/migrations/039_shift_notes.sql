-- Schicht-Bemerkungen (#178): Bezeichnung entfaellt im Formular,
-- optionale Bemerkungen stattdessen. Additiv/idempotent.
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shift_slots' AND COLUMN_NAME = 'notes');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE shift_slots ADD COLUMN notes VARCHAR(500) NULL', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
