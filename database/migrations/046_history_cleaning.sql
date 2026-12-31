-- Saeubern als append-only Verlaufstyp (#163): Tagesliste hakt
-- darueber ab, Korrektur/Ungueltig wie alle Verlaufstypen.
-- Idempotent: CHECK nur ersetzen, wenn 'cleaning' noch fehlt.
SET @hogcare_clause = (SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'chk_history_type');
SET @hogcare_sql = IF(@hogcare_clause IS NOT NULL AND @hogcare_clause NOT LIKE '%cleaning%', 'ALTER TABLE case_history_entries DROP CHECK chk_history_type', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_history_entries' AND CONSTRAINT_NAME = 'chk_history_type');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE case_history_entries ADD CONSTRAINT chk_history_type CHECK (entry_type IN (''weight'', ''feeding'', ''observation'', ''urine'', ''feces'', ''cleaning''))', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
