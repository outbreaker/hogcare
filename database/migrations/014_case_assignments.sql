-- HogCare Kernpfad Zuweisung/Status (Issues #18/#33, Grundlage #23/#24).
-- Nummer 014 ist fuer Strang A reserviert (Welle 0). Additiv und
-- rueckwaertskompatibel fuer die gemeinsame Test-DB: bestehende Faelle
-- werden 'aktiv', aeltere Previews kennen die neuen Spalten/Tabellen
-- nicht und laufen unveraendert. MySQL committet DDL implizit, daher
-- ist jeder ALTER-Schritt einzeln per information_schema abgesichert
-- und nach Teilfehlern erneut ausfuehrbar.
-- Fachlich (entschiedene Defaults): Fall aktiv/abgeschlossen plus
-- Abschlussart, Phase kommt aus der Zuweisung (Snapshot, damit ein
-- spaeterer Rollenwechsel die Historie nicht umschreibt), genau eine
-- aktive verantwortliche Person plus optional ein Platz.
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cases' AND COLUMN_NAME = 'status');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE cases ADD COLUMN status VARCHAR(16) NOT NULL DEFAULT ''aktiv''', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cases' AND COLUMN_NAME = 'closure_type');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE cases ADD COLUMN closure_type VARCHAR(32) NULL', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cases' AND COLUMN_NAME = 'closed_at');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE cases ADD COLUMN closed_at DATETIME NULL', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cases' AND COLUMN_NAME = 'closed_by_membership_id');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE cases ADD COLUMN closed_by_membership_id BIGINT UNSIGNED NULL', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cases' AND COLUMN_NAME = 'closure_note');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE cases ADD COLUMN closure_note TEXT NULL', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
-- Aussenpaeppler markiert Auswilderungsbereitschaft, Abschluss bleibt
-- Sache der Station (#24); die Markierung ist kein Statuswechsel.
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cases' AND COLUMN_NAME = 'release_requested_at');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE cases ADD COLUMN release_requested_at DATETIME NULL', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cases' AND COLUMN_NAME = 'release_requested_by_membership_id');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE cases ADD COLUMN release_requested_by_membership_id BIGINT UNSIGNED NULL', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cases' AND CONSTRAINT_NAME = 'chk_case_status');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE cases ADD CONSTRAINT chk_case_status CHECK (status IN (''aktiv'', ''abgeschlossen''))', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cases' AND CONSTRAINT_NAME = 'chk_case_closure');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE cases ADD CONSTRAINT chk_case_closure CHECK ((status = ''aktiv'' AND closure_type IS NULL AND closed_at IS NULL AND closed_by_membership_id IS NULL) OR (status = ''abgeschlossen'' AND closure_type IS NOT NULL AND closure_type IN (''auswilderung'', ''euthanasie'', ''rueckgabe_finder'', ''tod'', ''tierarzt'', ''verlegung'') AND closed_at IS NOT NULL AND closed_by_membership_id IS NOT NULL))', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cases' AND CONSTRAINT_NAME = 'fk_case_closed_by_tenant');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE cases ADD CONSTRAINT fk_case_closed_by_tenant FOREIGN KEY (tenant_id, closed_by_membership_id) REFERENCES tenant_memberships(tenant_id, id)', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cases' AND CONSTRAINT_NAME = 'fk_case_release_by_tenant');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE cases ADD CONSTRAINT fk_case_release_by_tenant FOREIGN KEY (tenant_id, release_requested_by_membership_id) REFERENCES tenant_memberships(tenant_id, id)', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cases' AND INDEX_NAME = 'idx_case_tenant_status_intake');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE cases ADD KEY idx_case_tenant_status_intake (tenant_id, status, intake_at)', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

-- Explizite Zuweisung mit Historie: beendete Zeilen bleiben stehen
-- (Uebergabe/Ablehnung/Abschluss/Entzug), nie hart loeschen. Die
-- generierte Spalte erzwingt datenbankseitig hoechstens eine aktive
-- Zuweisung je Fall, auch wenn zwei Stationen parallel zuweisen.
-- tenant_id steht in der Tabelle, zusammengesetzte Fremdschluessel
-- erzwingen denselben Verein fuer Fall, Person und Platz.
CREATE TABLE IF NOT EXISTS case_assignments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL,
  case_id BIGINT UNSIGNED NOT NULL,
  membership_id BIGINT UNSIGNED NOT NULL,
  place_id BIGINT UNSIGNED NULL,
  phase VARCHAR(16) NOT NULL,
  assigned_by_membership_id BIGINT UNSIGNED NOT NULL,
  assigned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  handover_note TEXT NULL,
  ended_at TIMESTAMP NULL,
  ended_by_membership_id BIGINT UNSIGNED NULL,
  end_reason VARCHAR(16) NULL,
  decline_reason TEXT NULL,
  active_case_id BIGINT UNSIGNED GENERATED ALWAYS AS (IF(ended_at IS NULL, case_id, NULL)) STORED,
  UNIQUE KEY uq_assignment_active_case (tenant_id, active_case_id),
  KEY idx_assignment_tenant_case (tenant_id, case_id, assigned_at),
  KEY idx_assignment_tenant_member (tenant_id, membership_id, ended_at),
  KEY idx_assignment_tenant_place (tenant_id, place_id, ended_at),
  CONSTRAINT fk_assignment_case_tenant FOREIGN KEY (tenant_id, case_id)
    REFERENCES cases(tenant_id, id),
  CONSTRAINT fk_assignment_member_tenant FOREIGN KEY (tenant_id, membership_id)
    REFERENCES tenant_memberships(tenant_id, id),
  CONSTRAINT fk_assignment_place_tenant FOREIGN KEY (tenant_id, place_id)
    REFERENCES places(tenant_id, id),
  CONSTRAINT fk_assignment_assigned_by_tenant FOREIGN KEY (tenant_id, assigned_by_membership_id)
    REFERENCES tenant_memberships(tenant_id, id),
  CONSTRAINT fk_assignment_ended_by_tenant FOREIGN KEY (tenant_id, ended_by_membership_id)
    REFERENCES tenant_memberships(tenant_id, id),
  CONSTRAINT chk_assignment_phase CHECK (phase IN ('station', 'innen', 'aussen')),
  CONSTRAINT chk_assignment_end CHECK (
    (ended_at IS NULL AND end_reason IS NULL AND ended_by_membership_id IS NULL)
    OR (ended_at IS NOT NULL AND end_reason IS NOT NULL
        AND end_reason IN ('uebergabe', 'ablehnung', 'abschluss', 'entzug')
        AND ended_by_membership_id IS NOT NULL)
  ),
  CONSTRAINT chk_assignment_decline CHECK (
    (end_reason IS NOT NULL AND end_reason = 'ablehnung' AND decline_reason IS NOT NULL)
    OR ((end_reason IS NULL OR end_reason <> 'ablehnung') AND decline_reason IS NULL)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
