-- Retention-Loeschung/Anonymisierung (Issue #38, Rest-Slice).
-- Finder-Zeilen bleiben als anonymisierte Huelle bestehen (Name/Fundort
-- sind NOT NULL und die Akte laedt die Kontaktperson nur mit Finder-
-- Zeile); anonymized_at markiert ehrlich und idempotent, dass die
-- Personendaten entfernt wurden. Additiv/idempotent fuer die
-- gemeinsame Test-DB, alter Code ignoriert die Spalte.
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_finder_details' AND COLUMN_NAME = 'anonymized_at');
SET @hogcare_sql = IF(@hogcare_exists = 0,
  'ALTER TABLE case_finder_details ADD COLUMN anonymized_at DATETIME NULL',
  'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
