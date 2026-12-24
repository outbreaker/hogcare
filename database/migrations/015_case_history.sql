-- HogCare Verlauf (Issue #25, Korrektur-Ausschnitt aus #20).
-- Nummer 015 ist in Welle 0 fuer Strang B reserviert (014 = Strang A).
-- Append-only: Eintraege werden nie geaendert/geloescht. Korrektur und
-- Ungueltig-Markierung (void) sind neue Eintraege, die per
-- corrects_entry_id auf den bisherigen Kopf der Kette zeigen.
-- UNIQUE(tenant_id, corrects_entry_id) verhindert Verzweigungen auch
-- bei parallelen Anfragen; korrigiert wird immer der Kettenkopf.
-- Keine Finder-/Personendaten in dieser Tabelle: Labor bekommt
-- strukturell keinen Join-Pfad zu case_finder_details.
-- Additiv/idempotent fuer die gemeinsame Test-DB, rueckwaertskompatibel.
CREATE TABLE IF NOT EXISTS case_history_entries (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL,
  case_id BIGINT UNSIGNED NOT NULL,
  entry_type VARCHAR(16) NOT NULL,
  entry_kind VARCHAR(16) NOT NULL DEFAULT 'normal',
  occurred_at DATETIME NOT NULL,
  recorded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  author_membership_id BIGINT UNSIGNED NOT NULL,
  phase_snapshot VARCHAR(32) NULL,
  weight_grams INT UNSIGNED NULL,
  food_text VARCHAR(255) NULL,
  amount_value DECIMAL(10,3) NULL,
  amount_unit VARCHAR(16) NULL,
  excretion_status VARCHAR(16) NULL,
  note TEXT NULL,
  corrects_entry_id BIGINT UNSIGNED NULL,
  correction_reason VARCHAR(500) NULL,
  idempotency_key VARCHAR(128) NOT NULL,
  UNIQUE KEY uq_history_tenant_id (tenant_id, id),
  UNIQUE KEY uq_history_tenant_case_type_id (tenant_id, case_id, entry_type, id),
  UNIQUE KEY uq_history_tenant_idempotency (tenant_id, idempotency_key),
  UNIQUE KEY uq_history_tenant_corrects (tenant_id, corrects_entry_id),
  KEY idx_history_case_occurred (tenant_id, case_id, occurred_at, id),
  KEY idx_history_case_type_occurred (tenant_id, case_id, entry_type, occurred_at, id),
  CONSTRAINT fk_history_case_tenant FOREIGN KEY (tenant_id, case_id)
    REFERENCES cases(tenant_id, id),
  CONSTRAINT fk_history_author_tenant FOREIGN KEY (tenant_id, author_membership_id)
    REFERENCES tenant_memberships(tenant_id, id),
  -- Ziel muss derselbe Verein, derselbe Fall und derselbe Typ sein:
  -- der zusammengesetzte FK erzwingt das in der DB, nicht nur in PHP.
  CONSTRAINT fk_history_corrects_tenant_case_type
    FOREIGN KEY (tenant_id, case_id, entry_type, corrects_entry_id)
    REFERENCES case_history_entries(tenant_id, case_id, entry_type, id),
  CONSTRAINT chk_history_type CHECK (entry_type IN ('weight', 'feeding', 'observation', 'urine', 'feces')),
  CONSTRAINT chk_history_kind CHECK (entry_kind IN ('normal', 'correction', 'void')),
  CONSTRAINT chk_history_amount_unit CHECK (amount_unit IS NULL OR amount_unit IN ('g', 'ml', 'stueck')),
  CONSTRAINT chk_history_excretion CHECK (excretion_status IS NULL OR excretion_status IN ('normal', 'auffaellig', 'keine')),
  CONSTRAINT chk_history_weight CHECK (weight_grams IS NULL OR weight_grams BETWEEN 1 AND 100000),
  CONSTRAINT chk_history_amount CHECK (amount_value IS NULL OR amount_value > 0),
  CONSTRAINT chk_history_amount_pair CHECK ((amount_value IS NULL) = (amount_unit IS NULL)),
  CONSTRAINT chk_history_correction CHECK (
    (entry_kind = 'normal' AND corrects_entry_id IS NULL AND correction_reason IS NULL)
    OR (entry_kind IN ('correction', 'void') AND corrects_entry_id IS NOT NULL AND correction_reason IS NOT NULL)
  ),
  CONSTRAINT chk_history_void_payload CHECK (
    entry_kind <> 'void'
    OR (weight_grams IS NULL AND food_text IS NULL AND amount_value IS NULL
        AND excretion_status IS NULL AND note IS NULL)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Schreibsperre fuer den Trigger-Tausch wie in 008: kein App-Traffic
-- in der Luecke zwischen DROP und CREATE TRIGGER.
LOCK TABLES case_history_entries WRITE;
DROP TRIGGER IF EXISTS trg_case_history_no_update;
DROP TRIGGER IF EXISTS trg_case_history_no_delete;
CREATE TRIGGER trg_case_history_no_update
  BEFORE UPDATE ON case_history_entries
  FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'case_history_entries is append-only';
CREATE TRIGGER trg_case_history_no_delete
  BEFORE DELETE ON case_history_entries
  FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'case_history_entries is append-only';
UNLOCK TABLES;
