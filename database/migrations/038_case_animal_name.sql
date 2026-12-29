-- Tiername (#179): optional, additiv/idempotent, fuer Live-Suche.
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cases' AND COLUMN_NAME = 'animal_name');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE cases ADD COLUMN animal_name VARCHAR(190) NULL', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cases' AND INDEX_NAME = 'idx_case_tenant_animal_name');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE cases ADD KEY idx_case_tenant_animal_name (tenant_id, animal_name)', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
