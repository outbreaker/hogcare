-- HogCare Audit-Log-Grundlage (Issue #20, Epic #55).
-- Nummer 008 bewusst gewaehlt: 007 ist durch den offenen Einladungs-PR
-- belegt. Beide definieren dasselbe kanonische Schema (siehe unten),
-- 010 zieht bereits angelegte Alt-Schemata nach, daher ist die
-- Merge-Reihenfolge von #84 und #88 unkritisch.
-- Append-only: keine UPDATE-/DELETE-Helfer im Code und Trigger als
-- zweite Verteidigungslinie, auch gegen Admins mit DB-Zugriff ueber die App.
-- Keine PII/Secrets: nur IDs, Aktions-/Entitaetscodes und bereinigte
-- Metadaten (siehe hogcare_audit_log in public/api/bootstrap.php).
-- Kanonisches Audit-Schema, identisch in 007 (#84) und 008 (#88):
-- action und event_type tragen denselben Wert (beide Helper schreiben
-- beide Spalten), tenant_id ist fuer Login/Logout ohne Verein NULL.
-- Bereits angelegte Alt-Schemata zieht 010_audit_events_compat.sql nach.
CREATE TABLE IF NOT EXISTS audit_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NULL,
  actor_user_id BIGINT UNSIGNED NULL,
  action VARCHAR(80) NULL,
  event_type VARCHAR(80) NULL,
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
-- Schreibsperre fuer den Trigger-Tausch (wie 010): Laeuft 008 gegen
-- eine bereits bestehende audit_events-Tabelle (z. B. aus 007), kann
-- kein App-Traffic in der Luecke zwischen DROP und CREATE TRIGGER
-- Zeilen aendern oder loeschen. Scheitert die Migration in der
-- Luecke, stellt der Runner (database/migrate.php) fehlende
-- Append-only-Trigger unter der noch gehaltenen Sperre wieder her.
LOCK TABLES audit_events WRITE;
DROP TRIGGER IF EXISTS trg_audit_events_no_update;
DROP TRIGGER IF EXISTS trg_audit_events_no_delete;
CREATE TRIGGER trg_audit_events_no_update
  BEFORE UPDATE ON audit_events
  FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_events is append-only';
CREATE TRIGGER trg_audit_events_no_delete
  BEFORE DELETE ON audit_events
  FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_events is append-only';
UNLOCK TABLES;
