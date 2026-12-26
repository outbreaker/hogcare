-- Issue #121: persoenliche Reihenfolge der mobilen Menueleiste pro
-- Mitgliedschaft (Nutzer + Verein). NULL = Standardreihenfolge.
-- Idempotent und rueckwaertskompatibel fuer die gemeinsame Test-DB.
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tenant_memberships' AND COLUMN_NAME = 'mobile_nav_order');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE tenant_memberships ADD COLUMN mobile_nav_order VARCHAR(255) NULL', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
