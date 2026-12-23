-- HogCare Audit-Log-Grundlage (Issue #20, Epic #55).
-- Nummer 008 bewusst gewaehlt: 007 ist durch den offenen Einladungs-PR
-- belegt. Der Runner zeichnet Dateinamen auf, daher ist die Reihenfolge
-- der Merges unkritisch und diese Migration additiv/rueckwaertskompatibel.
-- Append-only: keine UPDATE-/DELETE-Helfer im Code und Trigger als
-- zweite Verteidigungslinie, auch gegen Admins mit DB-Zugriff ueber die App.
-- Keine PII/Secrets: nur IDs, Aktions-/Entitaetscodes und bereinigte
-- Metadaten (siehe hogcare_audit_log in public/api/bootstrap.php).
CREATE TABLE IF NOT EXISTS audit_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NULL,
  actor_user_id BIGINT UNSIGNED NULL,
  action VARCHAR(80) NOT NULL,
  entity_type VARCHAR(80) NOT NULL,
  entity_id VARCHAR(64) NULL,
  metadata JSON NULL,
  created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  KEY idx_audit_tenant_created (tenant_id, created_at),
  KEY idx_audit_actor_created (actor_user_id, created_at),
  KEY idx_audit_entity (entity_type, entity_id, created_at),
  CONSTRAINT fk_audit_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id),
  CONSTRAINT fk_audit_actor FOREIGN KEY (actor_user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
DROP TRIGGER IF EXISTS trg_audit_events_no_update;
CREATE TRIGGER trg_audit_events_no_update
  BEFORE UPDATE ON audit_events
  FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_events is append-only';
DROP TRIGGER IF EXISTS trg_audit_events_no_delete;
CREATE TRIGGER trg_audit_events_no_delete
  BEFORE DELETE ON audit_events
  FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_events is append-only';
