-- Aktenfoto-Stern im Anhaenge-Tab (Issue #29, Christians Wunsch
-- 2027-01-01): Genau ein Bild je Akte kann als Aktenfoto
-- markiert werden; die App setzt/entfernt den Stern in einer
-- Transaktion unter der Fall-Sperre. Ohne Stern gilt weiter das
-- aelteste Eingangsbild bzw. unverknuepfte Bild als Fallback.
-- Additiv/idempotent fuer die gemeinsame Test-DB,
-- rueckwaertskompatibel: alter Code kennt die Spalte nicht.
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_attachments'
    AND COLUMN_NAME = 'is_case_photo');
SET @hogcare_sql = IF(@hogcare_exists = 0,
  'ALTER TABLE case_attachments ADD COLUMN is_case_photo TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER history_entry_id',
  'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_attachments'
    AND INDEX_NAME = 'idx_attachment_case_photo');
SET @hogcare_sql = IF(@hogcare_exists = 0,
  'ALTER TABLE case_attachments ADD KEY idx_attachment_case_photo (tenant_id, case_id, is_case_photo)',
  'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_attachments'
    AND CONSTRAINT_NAME = 'chk_attachment_case_photo');
SET @hogcare_sql = IF(@hogcare_exists = 0,
  'ALTER TABLE case_attachments ADD CONSTRAINT chk_attachment_case_photo CHECK (is_case_photo IN (0, 1) AND (is_case_photo = 0 OR mime_type IN (''image/jpeg'',''image/png'',''image/webp'')))',
  'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
