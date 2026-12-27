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
-- Loesch-Aktivierung ist tenantbezogen und standardmaessig aus:
-- neue/echte Vereine loeschen nie, bis sie explizit aktiviert werden.
-- Nur der Demo-Verein (slug demo-ev, fiktive Daten) wird hier aktiviert.
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tenant_retention_settings' AND COLUMN_NAME = 'deletion_enabled');
SET @hogcare_sql = IF(@hogcare_exists = 0,
  'ALTER TABLE tenant_retention_settings ADD COLUMN deletion_enabled TINYINT UNSIGNED NOT NULL DEFAULT 0',
  'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
INSERT INTO tenant_retention_settings (tenant_id, deletion_enabled)
  SELECT id, 1 FROM tenants WHERE slug = 'demo-ev'
  ON DUPLICATE KEY UPDATE deletion_enabled = 1;
