-- Behandlung als Listenwert im klinischen Eintrag (Issue #252,
-- Copilot-Review PR #253): Migration 051 erweitert nur die
-- Constraint der Auswahlliste; case_clinical_entries kennt aus
-- Migration 019 nur 'diagnosis'/'finding', ein Behandlungs-Eintrag
-- mit list_key = 'treatment' wuerde an der DB scheitern. Eigene
-- Migration statt Nachtrag in 051, weil 051 in der gemeinsamen
-- Test-DB bereits aufgezeichnet ist und dort nicht erneut laeuft.
-- Additiv, idempotent, rueckwaertskompatibel: alter Code kennt den
-- Listen-Key nicht und zeigt ihn nicht an.
SET @hogcare_entry_treatment = (SELECT COUNT(*)
  FROM information_schema.TABLE_CONSTRAINTS tc
  JOIN information_schema.CHECK_CONSTRAINTS cc
    ON cc.CONSTRAINT_SCHEMA = tc.CONSTRAINT_SCHEMA
   AND cc.CONSTRAINT_NAME = tc.CONSTRAINT_NAME
  WHERE tc.TABLE_SCHEMA = DATABASE()
    AND tc.TABLE_NAME = 'case_clinical_entries'
    AND tc.CONSTRAINT_NAME = 'chk_clinical_entry_list_key'
    AND cc.CHECK_CLAUSE LIKE '%treatment%');
SET @hogcare_sql = IF(@hogcare_entry_treatment = 0,
  'ALTER TABLE case_clinical_entries DROP CHECK chk_clinical_entry_list_key, ADD CONSTRAINT chk_clinical_entry_list_key CHECK (list_key IS NULL OR list_key IN (''diagnosis'',''finding'',''treatment''))',
  'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
