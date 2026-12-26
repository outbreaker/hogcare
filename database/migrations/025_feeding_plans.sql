-- Fütterungsplan je Fall (Issue #26): eigene append-only Tabelle,
-- kein Verlaufseintrag. Verlauf dokumentiert die tatsächliche
-- Fütterung, der Plan die Vorgabe durch Stationspersonal
-- (Standard/individuell, Futterart/Menge/Wasser/Zeiten).
-- Korrektur/Ungültig ist ein neuer Eintrag auf dem Kettenkopf,
-- Originale bleiben unverändert. UNIQUE(tenant_id, corrects_entry_id)
-- verhindert Verzweigungen auch bei parallelen Anfragen.
-- Keine Finder-/Personendaten, keine Empfehlungen/Schwellen.
-- Additiv/idempotent für die gemeinsame Test-DB, rückwärtskompatibel:
-- alter Code kennt die Tabelle nicht und ignoriert sie.
CREATE TABLE IF NOT EXISTS case_feeding_plans (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL,
  case_id BIGINT UNSIGNED NOT NULL,
  entry_kind VARCHAR(16) NOT NULL DEFAULT 'normal',
  corrects_entry_id BIGINT UNSIGNED NULL,
  plan_kind VARCHAR(16) NULL,
  food_text VARCHAR(255) NULL,
  amount_value DECIMAL(10,3) NULL,
  amount_unit VARCHAR(16) NULL,
  water_text VARCHAR(255) NULL,
  schedule_text VARCHAR(255) NULL,
  note TEXT NULL,
  correction_reason VARCHAR(500) NULL,
  author_membership_id BIGINT UNSIGNED NOT NULL,
  idempotency_key VARCHAR(128) NOT NULL,
  recorded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_feeding_plan_tenant_id (tenant_id, id),
  UNIQUE KEY uq_feeding_plan_tenant_case_id (tenant_id, case_id, id),
  UNIQUE KEY uq_feeding_plan_tenant_idempotency (tenant_id, idempotency_key),
  UNIQUE KEY uq_feeding_plan_tenant_corrects (tenant_id, corrects_entry_id),
  KEY idx_feeding_plan_case_recorded (tenant_id, case_id, recorded_at, id),
  CONSTRAINT fk_feeding_plan_case_tenant FOREIGN KEY (tenant_id, case_id)
    REFERENCES cases(tenant_id, id),
  CONSTRAINT fk_feeding_plan_author_tenant FOREIGN KEY (tenant_id, author_membership_id)
    REFERENCES tenant_memberships(tenant_id, id),
  -- Ziel muss derselbe Verein und derselbe Fall sein (DB, nicht nur PHP).
  CONSTRAINT fk_feeding_plan_corrects_tenant_case
    FOREIGN KEY (tenant_id, case_id, corrects_entry_id)
    REFERENCES case_feeding_plans(tenant_id, case_id, id),
  CONSTRAINT chk_feeding_plan_kind CHECK (entry_kind IN ('normal', 'correction', 'void')),
  CONSTRAINT chk_feeding_plan_plan_kind CHECK (
    plan_kind IS NULL OR plan_kind IN ('standard', 'individual')),
  CONSTRAINT chk_feeding_plan_amount_unit CHECK (
    amount_unit IS NULL OR amount_unit IN ('g', 'ml', 'stueck')),
  CONSTRAINT chk_feeding_plan_amount CHECK (amount_value IS NULL OR amount_value > 0),
  CONSTRAINT chk_feeding_plan_amount_pair CHECK ((amount_value IS NULL) = (amount_unit IS NULL)),
  CONSTRAINT chk_feeding_plan_correction CHECK (
    (entry_kind = 'normal' AND corrects_entry_id IS NULL AND correction_reason IS NULL)
    OR (entry_kind IN ('correction', 'void') AND corrects_entry_id IS NOT NULL
        AND correction_reason IS NOT NULL)
  ),
  CONSTRAINT chk_feeding_plan_payload CHECK (
    (entry_kind = 'void' AND plan_kind IS NULL AND food_text IS NULL
      AND amount_value IS NULL AND water_text IS NULL
      AND schedule_text IS NULL AND note IS NULL)
    OR (entry_kind <> 'void' AND plan_kind IS NOT NULL AND food_text IS NOT NULL)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Append-only wie Verlauf (015): kein UPDATE/DELETE.
LOCK TABLES case_feeding_plans WRITE;
DROP TRIGGER IF EXISTS trg_case_feeding_plans_no_update;
DROP TRIGGER IF EXISTS trg_case_feeding_plans_no_delete;
CREATE TRIGGER trg_case_feeding_plans_no_update
  BEFORE UPDATE ON case_feeding_plans
  FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'case_feeding_plans is append-only';
CREATE TRIGGER trg_case_feeding_plans_no_delete
  BEFORE DELETE ON case_feeding_plans
  FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'case_feeding_plans is append-only';
UNLOCK TABLES;
