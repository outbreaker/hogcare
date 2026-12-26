-- Auffaelligkeitsmeldungen und Rueckkehr/Tierarzt/Weiterleitung
-- (Issue #34). Tierarzt wird eine Phase der Zuweisung (Ueberweisung,
-- Fall bleibt aktiv), keine Abschlussart. Die Meldung ist ein eigener
-- Vorgang (offen/entschieden/zurueckgezogen), kein Fallstatus.
-- Additiv/idempotent fuer die gemeinsame Test-DB, rueckwaertskompatibel:
-- alter Code kennt Tabelle und Phase nicht und ignoriert sie; die
-- erweiterte CHECK-Liste laesst alle bisherigen Werte zu.
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_assignments' AND INDEX_NAME = 'uq_assignment_tenant_id');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE case_assignments ADD UNIQUE KEY uq_assignment_tenant_id (tenant_id, id)', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

-- Phasen-CHECK um 'tierarzt' erweitern, nur wenn noch nicht enthalten.
SET @hogcare_clause = (SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'chk_assignment_phase');
SET @hogcare_sql = IF(@hogcare_clause IS NOT NULL AND @hogcare_clause NOT LIKE '%tierarzt%', 'ALTER TABLE case_assignments DROP CHECK chk_assignment_phase', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_assignments' AND CONSTRAINT_NAME = 'chk_assignment_phase');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE case_assignments ADD CONSTRAINT chk_assignment_phase CHECK (phase IN (''station'', ''innen'', ''aussen'', ''tierarzt''))', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

CREATE TABLE IF NOT EXISTS case_alerts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL,
  case_id BIGINT UNSIGNED NOT NULL,
  reporter_membership_id BIGINT UNSIGNED NOT NULL,
  -- Zuweisung zum Meldezeitpunkt: Eine Entscheidung auf veralteter
  -- Zuweisung (Fall inzwischen uebergeben) wird mit 409 abgelehnt.
  assignment_id BIGINT UNSIGNED NULL,
  category VARCHAR(32) NOT NULL,
  note TEXT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'offen',
  idempotency_key VARCHAR(128) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  decided_by_membership_id BIGINT UNSIGNED NULL,
  decided_at TIMESTAMP NULL,
  decision VARCHAR(32) NULL,
  decision_note TEXT NULL,
  resulting_assignment_id BIGINT UNSIGNED NULL,
  version INT UNSIGNED NOT NULL DEFAULT 1,
  UNIQUE KEY uq_case_alert_tenant_id (tenant_id, id),
  UNIQUE KEY uq_case_alert_tenant_idempotency (tenant_id, idempotency_key),
  KEY idx_case_alert_open (tenant_id, status, created_at, id),
  KEY idx_case_alert_case (tenant_id, case_id, created_at, id),
  KEY idx_case_alert_reporter (tenant_id, reporter_membership_id, created_at, id),
  CONSTRAINT fk_case_alert_case_tenant FOREIGN KEY (tenant_id, case_id)
    REFERENCES cases(tenant_id, id),
  CONSTRAINT fk_case_alert_reporter_tenant FOREIGN KEY (tenant_id, reporter_membership_id)
    REFERENCES tenant_memberships(tenant_id, id),
  CONSTRAINT fk_case_alert_assignment_tenant FOREIGN KEY (tenant_id, assignment_id)
    REFERENCES case_assignments(tenant_id, id),
  CONSTRAINT fk_case_alert_decided_by_tenant FOREIGN KEY (tenant_id, decided_by_membership_id)
    REFERENCES tenant_memberships(tenant_id, id),
  CONSTRAINT fk_case_alert_resulting_tenant FOREIGN KEY (tenant_id, resulting_assignment_id)
    REFERENCES case_assignments(tenant_id, id),
  CONSTRAINT chk_case_alert_category CHECK (category IN
    ('verschlechterung', 'futterverweigerung', 'verletzt', 'rueckkehrbedarf', 'sonstige')),
  CONSTRAINT chk_case_alert_status CHECK (status IN ('offen', 'entschieden', 'zurueckgezogen')),
  CONSTRAINT chk_case_alert_decision CHECK (
    (status = 'offen' AND decision IS NULL AND decided_by_membership_id IS NULL
      AND decided_at IS NULL AND resulting_assignment_id IS NULL)
    OR (status = 'zurueckgezogen' AND decision IS NULL
      AND decided_by_membership_id IS NULL AND decided_at IS NULL
      AND resulting_assignment_id IS NULL)
    OR (status = 'entschieden' AND decision IS NOT NULL
      AND decision IN ('rueckkehr', 'tierarzt', 'weiterleitung', 'keine_aenderung')
      AND decided_by_membership_id IS NOT NULL AND decided_at IS NOT NULL
      AND ((decision = 'keine_aenderung' AND resulting_assignment_id IS NULL)
        OR (decision <> 'keine_aenderung' AND resulting_assignment_id IS NOT NULL)))
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
