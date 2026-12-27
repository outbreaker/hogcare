-- Rollback Fall-Stammdaten (Issue #20): fruehere Version als neue
-- Aktion wiederherstellen. Dafuer braucht die append-only Historie
-- (028) Alt-/Neu-Werte je Aenderung; bisher standen dort nur
-- Feldnamen und Grund. Additiv/idempotent fuer die gemeinsame
-- Test-DB, rueckwaertskompatibel: alter Code kennt die Spalten
-- nicht und ignoriert sie. Bestandszeilen ohne Werte-Snapshot
-- (previous_values NULL) sind nicht wiederherstellbar und werden
-- serverseitig mit 409 abgelehnt, statt Werte zu erfinden.
-- Keine Finder-Spalten: Stammdaten sind Aufnahmegrund, Gewicht,
-- Geschlecht, Alter, Zustand und Notizen.
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_master_data_changes' AND COLUMN_NAME = 'change_kind');
SET @hogcare_sql = IF(@hogcare_exists = 0,
  'ALTER TABLE case_master_data_changes ADD COLUMN change_kind VARCHAR(32) NOT NULL DEFAULT ''update''',
  'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_master_data_changes' AND COLUMN_NAME = 'previous_values');
SET @hogcare_sql = IF(@hogcare_exists = 0,
  'ALTER TABLE case_master_data_changes ADD COLUMN previous_values JSON NULL',
  'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_master_data_changes' AND COLUMN_NAME = 'new_values');
SET @hogcare_sql = IF(@hogcare_exists = 0,
  'ALTER TABLE case_master_data_changes ADD COLUMN new_values JSON NULL',
  'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_master_data_changes' AND COLUMN_NAME = 'result_version');
SET @hogcare_sql = IF(@hogcare_exists = 0,
  'ALTER TABLE case_master_data_changes ADD COLUMN result_version BIGINT UNSIGNED NULL',
  'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_master_data_changes' AND COLUMN_NAME = 'rolled_back_change_id');
SET @hogcare_sql = IF(@hogcare_exists = 0,
  'ALTER TABLE case_master_data_changes ADD COLUMN rolled_back_change_id BIGINT UNSIGNED NULL',
  'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
