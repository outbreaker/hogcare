-- HogCare Stationen verwalten (Issue #15): Deaktivieren statt Loeschen.
-- Additiv und rueckwaertskompatibel fuer die gemeinsame Test-DB:
-- Bestehende Stationen bleiben aktiv (Default 1), aeltere Previews
-- ohne diese Spalte in ihren Abfragen laufen unveraendert weiter.
-- MySQL committet DDL implizit: Jeder ALTER-Schritt ist daher einzeln
-- per information_schema abgesichert und nach Teilfehlern erneut ausfuehrbar.
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stations' AND COLUMN_NAME = 'is_active');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE stations ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stations' AND COLUMN_NAME = 'updated_at');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE stations ADD COLUMN updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
