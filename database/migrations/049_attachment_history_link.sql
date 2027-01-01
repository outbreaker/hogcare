-- Bilder an Beobachtungen (Verlaufseintrag, Issue #29,
-- Christians Wunsch 2027-01-01) und klinische Bilder an allen
-- Arten (Diagnose/Befund/Behandlung/Wundversorgung/Kontrolle,
-- keine Schemaaenderung noetig). Ein Anhang gehoert hoechstens
-- zu einer Meldung ODER einem klinischen Eintrag ODER einer
-- Beobachtung; verknuepfte Anhaenge sind nur Bilder.
-- Additiv/idempotent fuer die gemeinsame Test-DB,
-- rueckwaertskompatibel: alter Code kennt die Spalte nicht.
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_attachments'
    AND COLUMN_NAME = 'history_entry_id');
SET @hogcare_sql = IF(@hogcare_exists = 0,
  'ALTER TABLE case_attachments ADD COLUMN history_entry_id BIGINT UNSIGNED NULL AFTER clinical_entry_id',
  'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_attachments'
    AND INDEX_NAME = 'idx_attachment_history');
SET @hogcare_sql = IF(@hogcare_exists = 0,
  'ALTER TABLE case_attachments ADD KEY idx_attachment_history (tenant_id, history_entry_id, created_at)',
  'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

-- Dreispaltige FK verhindert Verknuepfung zu einer Beobachtung
-- eines anderen Falls desselben Vereins.
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_history_entries'
    AND INDEX_NAME = 'uq_history_tenant_case_id');
SET @hogcare_sql = IF(@hogcare_exists = 0,
  'ALTER TABLE case_history_entries ADD UNIQUE KEY uq_history_tenant_case_id (tenant_id, case_id, id)',
  'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_attachments'
    AND CONSTRAINT_NAME = 'fk_attachment_history_tenant');
SET @hogcare_sql = IF(@hogcare_exists = 0,
  'ALTER TABLE case_attachments ADD CONSTRAINT fk_attachment_history_tenant FOREIGN KEY (tenant_id, case_id, history_entry_id) REFERENCES case_history_entries(tenant_id, case_id, id)',
  'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

-- Kategorie Beobachtung ergaenzen (Check aus 048 ersetzen).
SET @hogcare_clause = (SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA = DATABASE()
    AND CONSTRAINT_NAME = 'chk_attachment_category');
SET @hogcare_sql = IF(@hogcare_clause IS NOT NULL
    AND @hogcare_clause NOT LIKE '%beobachtung%',
  'ALTER TABLE case_attachments DROP CHECK chk_attachment_category', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_attachments'
    AND CONSTRAINT_NAME = 'chk_attachment_category');
SET @hogcare_sql = IF(@hogcare_exists = 0,
  'ALTER TABLE case_attachments ADD CONSTRAINT chk_attachment_category CHECK (category IN (''eingang'',''verletzung'',''verlauf'',''auswilderung'',''labor'',''roentgen'',''tierarzt'',''behoerde'',''sonstiges'',''auffaelligkeit'',''behandlung'',''beobachtung''))',
  'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

-- Verknuepfung und Kategorie muessen zusammenpassen, nie mehr
-- als ein Ziel, verknuepft nur Bilder (kein PDF).
SET @hogcare_clause = (SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA = DATABASE()
    AND CONSTRAINT_NAME = 'chk_attachment_link');
SET @hogcare_sql = IF(@hogcare_clause IS NOT NULL
    AND @hogcare_clause NOT LIKE '%history_entry_id%',
  'ALTER TABLE case_attachments DROP CHECK chk_attachment_link', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_attachments'
    AND CONSTRAINT_NAME = 'chk_attachment_link');
SET @hogcare_sql = IF(@hogcare_exists = 0,
  'ALTER TABLE case_attachments ADD CONSTRAINT chk_attachment_link CHECK (((alert_id IS NOT NULL) + (clinical_entry_id IS NOT NULL) + (history_entry_id IS NOT NULL) <= 1) AND ((category = ''auffaelligkeit'') = (alert_id IS NOT NULL)) AND ((category = ''behandlung'') = (clinical_entry_id IS NOT NULL)) AND ((category = ''beobachtung'') = (history_entry_id IS NOT NULL)) AND (alert_id IS NULL OR mime_type IN (''image/jpeg'',''image/png'',''image/webp'')) AND (clinical_entry_id IS NULL OR mime_type IN (''image/jpeg'',''image/png'',''image/webp'')) AND (history_entry_id IS NULL OR mime_type IN (''image/jpeg'',''image/png'',''image/webp'')))',
  'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
