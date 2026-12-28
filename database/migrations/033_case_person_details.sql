-- Strukturierte Kontakt-/Ueberbringer-Angaben der Fallaufnahme
-- (Issue #159), analog case_contact_details (Migration 017).
-- Additiv/idempotent/rueckwaertskompatibel fuer die gemeinsame
-- Test-DB: neue Tabelle, alter Code ignoriert sie. Die Legacy-
-- Freitextspalten case_finder_details.finder_contact/delivered_by
-- bleiben unveraendert lesbar (kein Datenverlust, keine
-- Zwangsmigration bestehender Werte). Alle Felder optional;
-- die zusammengesetzte FK verhindert vereinsuebergreifende Zeilen.
-- Labor-Sichten joinen diese Tabelle strukturell nie.
CREATE TABLE IF NOT EXISTS case_person_details (
  tenant_id BIGINT UNSIGNED NOT NULL,
  case_id BIGINT UNSIGNED NOT NULL,
  person_role VARCHAR(32) NOT NULL,
  name VARCHAR(190) NULL,
  street VARCHAR(190) NULL,
  postal_code VARCHAR(20) NULL,
  city VARCHAR(120) NULL,
  phone VARCHAR(64) NULL,
  mobile VARCHAR(64) NULL,
  email VARCHAR(190) NULL,
  relationship VARCHAR(100) NULL,
  note TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (case_id, person_role),
  KEY idx_case_person_tenant (tenant_id),
  CONSTRAINT fk_case_person_case_tenant FOREIGN KEY (tenant_id, case_id)
    REFERENCES cases(tenant_id, id) ON DELETE CASCADE,
  CONSTRAINT chk_case_person_role CHECK (person_role IN ('finder_contact', 'delivered_by'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
