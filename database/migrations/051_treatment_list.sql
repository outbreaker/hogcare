-- Behandlungsliste (Issue #252): Behandlung bei der Fallaufnahme
-- wie klinischer Eintrag inkl. Auswahlliste. Die Check-Constraint
-- aus Migration 019 kennt 'treatment' noch nicht; erweitern und
-- neutrale Defaults fuer bestehende Vereine seeden. Additiv und
-- idempotent fuer die gemeinsame Test-DB, rueckwaertskompatibel:
-- alter Code kennt den Listen-Key nicht und zeigt ihn nicht an.
SET @hogcare_treatment = (SELECT COUNT(*)
  FROM information_schema.TABLE_CONSTRAINTS tc
  JOIN information_schema.CHECK_CONSTRAINTS cc
    ON cc.CONSTRAINT_SCHEMA = tc.CONSTRAINT_SCHEMA
   AND cc.CONSTRAINT_NAME = tc.CONSTRAINT_NAME
  WHERE tc.TABLE_SCHEMA = DATABASE()
    AND tc.TABLE_NAME = 'clinical_list_items'
    AND tc.CONSTRAINT_NAME = 'chk_clinical_list_key'
    AND cc.CHECK_CLAUSE LIKE '%treatment%');
SET @hogcare_sql = IF(@hogcare_treatment = 0,
  'ALTER TABLE clinical_list_items DROP CHECK chk_clinical_list_key, ADD CONSTRAINT chk_clinical_list_key CHECK (list_key IN (''intake_reason'',''diagnosis'',''finding'',''treatment''))',
  'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

-- Neutrale Defaults, keine Therapie-/Medikationsempfehlung.
INSERT INTO clinical_list_items (tenant_id, list_key, code, label, sort_order)
SELECT id, 'treatment', 'erstversorgung', 'Erstversorgung', 10
FROM tenants
ON DUPLICATE KEY UPDATE label = label;
INSERT INTO clinical_list_items (tenant_id, list_key, code, label, sort_order)
SELECT id, 'treatment', 'sonstige', 'Sonstige', 20
FROM tenants
ON DUPLICATE KEY UPDATE label = label;
