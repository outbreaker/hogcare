-- Seitenmenue eingeklappt je Nutzer (Issue #183): persoenliche
-- Darstellungseinstellung, geraeteuebergreifend, Default
-- ausgeklappt (0). Additiv/idempotent fuer die gemeinsame Test-DB,
-- rueckwaertskompatibel: alter Code kennt die Spalte nicht und
-- ignoriert sie; neuer Code liest vor der Migration den Default.
-- 035 ist fuer die Button-Darstellung (#180) reserviert.
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'sidebar_collapsed');
SET @hogcare_sql = IF(@hogcare_exists = 0,
  'ALTER TABLE users ADD COLUMN sidebar_collapsed TINYINT(1) NOT NULL DEFAULT 0',
  'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
