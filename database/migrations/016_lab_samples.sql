-- HogCare Labor/Proben (Issues #19, #30).
-- Nummer 016 ist fuer Strang C reserviert (014/015 Parallelstraenge),
-- Luecken sind fuer den Runner unkritisch.
-- Additiv, idempotent und rueckwaertskompatibel fuer die gemeinsame
-- Test-DB: nur eine neue Tabelle, aeltere Previews kennen sie nicht.
--
-- Datenschutz: Diese Tabelle haelt bewusst KEINE Finder-Daten und
-- keinen Join-Pfad dorthin. case_finder_details wird von der
-- Labor-API nie gelesen; das DTO enthaelt keine Personennamen.
-- Sichtbarkeit (serverseitig in public/api/lab-lib.php):
-- Labor nur Ziel 'labor' und Status erstellt/angenommen, nach
-- Befund/Ablehnung noch 14 Tage lesend (lab_visible_until), danach
-- kein Laborzugriff mehr. Finder-Daten fuer Labor: nie.
--
-- Ablauf: erstellt -> angenommen -> befundet | abgelehnt
-- (ungenuegende Probe, Gemini-Challenge 2026-12-24), Storno nur
-- durch Stationspersonal/Admin aus erstellt/angenommen.
-- Keine Medikamenten-/Dosierungsfelder: Empfehlungen sind Freitext
-- ohne Therapieanordnung, Anordnungen laufen ueber die Medikation.
CREATE TABLE IF NOT EXISTS case_samples (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL,
  case_id BIGINT UNSIGNED NOT NULL,
  target_kind VARCHAR(16) NOT NULL,
  sample_type VARCHAR(16) NOT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'erstellt',
  label_code VARCHAR(96) NOT NULL,
  collected_at DATETIME NULL,
  submitted_by_membership_id BIGINT UNSIGNED NOT NULL,
  received_by_membership_id BIGINT UNSIGNED NULL,
  received_at DATETIME NULL,
  finding_by_membership_id BIGINT UNSIGNED NULL,
  finding_at DATETIME NULL,
  finding_text TEXT NULL,
  recommendation_text TEXT NULL,
  rejected_by_membership_id BIGINT UNSIGNED NULL,
  rejected_at DATETIME NULL,
  rejection_reason VARCHAR(1000) NULL,
  lab_visible_until DATETIME NULL,
  idempotency_key VARCHAR(128) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_sample_tenant_id (tenant_id, id),
  UNIQUE KEY uq_sample_tenant_label (tenant_id, label_code),
  UNIQUE KEY uq_sample_tenant_idempotency (tenant_id, idempotency_key),
  KEY idx_sample_tenant_status_target (tenant_id, status, target_kind),
  KEY idx_sample_tenant_case (tenant_id, case_id),
  KEY idx_sample_lab_window (tenant_id, target_kind, status, lab_visible_until),
  CONSTRAINT fk_sample_case_tenant FOREIGN KEY (tenant_id, case_id)
    REFERENCES cases(tenant_id, id),
  CONSTRAINT fk_sample_submitter_tenant FOREIGN KEY (tenant_id, submitted_by_membership_id)
    REFERENCES tenant_memberships(tenant_id, id),
  CONSTRAINT fk_sample_receiver_tenant FOREIGN KEY (tenant_id, received_by_membership_id)
    REFERENCES tenant_memberships(tenant_id, id),
  CONSTRAINT fk_sample_finding_tenant FOREIGN KEY (tenant_id, finding_by_membership_id)
    REFERENCES tenant_memberships(tenant_id, id),
  CONSTRAINT fk_sample_rejecter_tenant FOREIGN KEY (tenant_id, rejected_by_membership_id)
    REFERENCES tenant_memberships(tenant_id, id),
  CONSTRAINT chk_sample_target CHECK (target_kind IN ('station', 'labor')),
  CONSTRAINT chk_sample_type CHECK (sample_type IN (
    'urin', 'kot', 'haut', 'blut', 'parasiten', 'sonstige'
  )),
  CONSTRAINT chk_sample_status CHECK (status IN (
    'erstellt', 'angenommen', 'befundet', 'abgelehnt', 'storniert'
  )),
  CONSTRAINT chk_sample_received CHECK (
    (status = 'erstellt' AND received_at IS NULL AND received_by_membership_id IS NULL)
    OR (status IN ('angenommen', 'befundet', 'abgelehnt')
        AND received_at IS NOT NULL AND received_by_membership_id IS NOT NULL)
    OR status = 'storniert'
  ),
  CONSTRAINT chk_sample_finding CHECK (
    (status = 'befundet' AND finding_at IS NOT NULL
        AND finding_by_membership_id IS NOT NULL AND finding_text IS NOT NULL)
    OR (status <> 'befundet' AND finding_at IS NULL
        AND finding_by_membership_id IS NULL AND finding_text IS NULL
        AND recommendation_text IS NULL)
  ),
  CONSTRAINT chk_sample_rejected CHECK (
    (status = 'abgelehnt' AND rejected_at IS NOT NULL
        AND rejected_by_membership_id IS NOT NULL AND rejection_reason IS NOT NULL)
    OR (status <> 'abgelehnt' AND rejected_at IS NULL
        AND rejected_by_membership_id IS NULL AND rejection_reason IS NULL)
  ),
  -- 14-Tage-Lesefenster nur fuer Labor-Proben nach Befund/Ablehnung.
  CONSTRAINT chk_sample_lab_window CHECK (
    (target_kind = 'labor' AND status IN ('befundet', 'abgelehnt')
        AND lab_visible_until IS NOT NULL)
    OR ((target_kind <> 'labor' OR status NOT IN ('befundet', 'abgelehnt'))
        AND lab_visible_until IS NULL)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
