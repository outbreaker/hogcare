-- Retention-Loesch-Aktivierung (Issue #38, Nachtrag zu 029).
-- 029 wurde in der gemeinsamen Test-DB bereits angewendet und in
-- schema_migrations aufgezeichnet, bevor deletion_enabled in dieselbe
-- Datei aufgenommen wurde; der Runner ueberspringt aufgezeichnete
-- Versionen, die Spalte fehlte dort und api/retention.php antwortete
-- mit 500. Diese eigene Migration traegt die Spalte idempotent nach:
-- auf frischen DBs (029 enthaelt sie bereits) ist sie ein No-Op.
-- Loesch-Aktivierung ist tenantbezogen und standardmaessig aus:
-- neue/echte Vereine loeschen nie, bis sie explizit aktiviert werden.
-- Nur der Demo-Verein (slug demo-ev, fiktive Daten) wird aktiviert.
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
