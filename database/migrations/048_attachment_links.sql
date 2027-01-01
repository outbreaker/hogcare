-- Bilder an Auffaelligkeitsmeldungen und Behandlungseintraegen
-- (Issue #29, Christians Wunsch 2026-12-31). Ein Anhang gehoert
-- hoechstens zu einer Meldung ODER einem klinischen Eintrag;
-- verknuepfte Anhaenge sind nur Bilder. Additiv/idempotent fuer
-- die gemeinsame Test-DB, rueckwaertskompatibel: alter Code kennt
-- die Spalten nicht und ignoriert sie.
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_attachments'
    AND COLUMN_NAME = 'alert_id');
SET @hogcare_sql = IF(@hogcare_exists = 0,
  'ALTER TABLE case_attachments ADD COLUMN alert_id BIGINT UNSIGNED NULL AFTER case_id',
  'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_attachments'
    AND COLUMN_NAME = 'clinical_entry_id');
SET @hogcare_sql = IF(@hogcare_exists = 0,
  'ALTER TABLE case_attachments ADD COLUMN clinical_entry_id BIGINT UNSIGNED NULL AFTER alert_id',
  'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_attachments'
    AND INDEX_NAME = 'idx_attachment_alert');
SET @hogcare_sql = IF(@hogcare_exists = 0,
  'ALTER TABLE case_attachments ADD KEY idx_attachment_alert (tenant_id, alert_id, created_at)',
  'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_attachments'
    AND INDEX_NAME = 'idx_attachment_clinical');
SET @hogcare_sql = IF(@hogcare_exists = 0,
  'ALTER TABLE case_attachments ADD KEY idx_attachment_clinical (tenant_id, clinical_entry_id, created_at)',
  'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

-- Dreispaltige FKs verhindern Verknuepfung zu Meldung/Eintrag
-- eines anderen Falls desselben Vereins.
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_alerts'
    AND INDEX_NAME = 'uq_case_alert_tenant_case_id');
SET @hogcare_sql = IF(@hogcare_exists = 0,
  'ALTER TABLE case_alerts ADD UNIQUE KEY uq_case_alert_tenant_case_id (tenant_id, case_id, id)',
  'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_clinical_entries'
    AND INDEX_NAME = 'uq_clinical_tenant_case_id');
SET @hogcare_sql = IF(@hogcare_exists = 0,
  'ALTER TABLE case_clinical_entries ADD UNIQUE KEY uq_clinical_tenant_case_id (tenant_id, case_id, id)',
  'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_attachments'
    AND CONSTRAINT_NAME = 'fk_attachment_alert_tenant');
SET @hogcare_sql = IF(@hogcare_exists = 0,
  'ALTER TABLE case_attachments ADD CONSTRAINT fk_attachment_alert_tenant FOREIGN KEY (tenant_id, case_id, alert_id) REFERENCES case_alerts(tenant_id, case_id, id)',
  'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_attachments'
    AND CONSTRAINT_NAME = 'fk_attachment_clinical_tenant');
SET @hogcare_sql = IF(@hogcare_exists = 0,
  'ALTER TABLE case_attachments ADD CONSTRAINT fk_attachment_clinical_tenant FOREIGN KEY (tenant_id, case_id, clinical_entry_id) REFERENCES case_clinical_entries(tenant_id, case_id, id)',
  'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

-- Kategorien fuer verknuepfte Bilder ergaenzen.
SET @hogcare_clause = (SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA = DATABASE()
    AND CONSTRAINT_NAME = 'chk_attachment_category');
SET @hogcare_sql = IF(@hogcare_clause IS NOT NULL
    AND @hogcare_clause NOT LIKE '%auffaelligkeit%',
  'ALTER TABLE case_attachments DROP CHECK chk_attachment_category', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_attachments'
    AND CONSTRAINT_NAME = 'chk_attachment_category');
SET @hogcare_sql = IF(@hogcare_exists = 0,
  'ALTER TABLE case_attachments ADD CONSTRAINT chk_attachment_category CHECK (category IN (''eingang'',''verletzung'',''verlauf'',''auswilderung'',''labor'',''roentgen'',''tierarzt'',''behoerde'',''sonstiges'',''auffaelligkeit'',''behandlung''))',
  'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

-- Verknuepfung und Kategorie muessen zusammenpassen, nie beides,
-- verknuepft nur Bilder (kein PDF an Meldung/Behandlung).
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_attachments'
    AND CONSTRAINT_NAME = 'chk_attachment_link');
SET @hogcare_sql = IF(@hogcare_exists = 0,
  'ALTER TABLE case_attachments ADD CONSTRAINT chk_attachment_link CHECK ((alert_id IS NULL OR clinical_entry_id IS NULL) AND ((category = ''auffaelligkeit'') = (alert_id IS NOT NULL)) AND ((category = ''behandlung'') = (clinical_entry_id IS NOT NULL)) AND (alert_id IS NULL OR mime_type IN (''image/jpeg'',''image/png'',''image/webp'')) AND (clinical_entry_id IS NULL OR mime_type IN (''image/jpeg'',''image/png'',''image/webp'')))',
  'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
