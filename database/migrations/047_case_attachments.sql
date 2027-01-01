-- Bilder und Dokumente in der Fallakte (Issue #29).
-- Dateien liegen ausserhalb des Webroots im Hauptordner im Root des
-- Webspace (wie FeWoDashboard): <Hauptordner>/<Stationsname>-<ID>/
-- <Aktennummer>/fotos|dokumente/<zufall>.<ext>. In der DB steht nur
-- der relative Storage-Key, nie ein absoluter Pfad und nie eine URL.
-- Additiv/idempotent fuer die gemeinsame Test-DB.
CREATE TABLE IF NOT EXISTS case_attachments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL,
  case_id BIGINT UNSIGNED NOT NULL,
  category VARCHAR(32) NOT NULL,
  description VARCHAR(500) NULL,
  original_name VARCHAR(255) NOT NULL,
  mime_type VARCHAR(100) NOT NULL,
  size_bytes BIGINT UNSIGNED NOT NULL,
  sha256 CHAR(64) NOT NULL,
  storage_key VARCHAR(512) NOT NULL,
  uploaded_by_membership_id BIGINT UNSIGNED NOT NULL,
  idempotency_key VARCHAR(128) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_attachment_tenant_id (tenant_id, id),
  UNIQUE KEY uq_attachment_storage_key (storage_key),
  UNIQUE KEY uq_attachment_tenant_idempotency (tenant_id, idempotency_key),
  KEY idx_attachment_case (tenant_id, case_id, created_at),
  CONSTRAINT fk_attachment_case_tenant FOREIGN KEY (tenant_id, case_id)
    REFERENCES cases(tenant_id, id),
  CONSTRAINT fk_attachment_uploader_tenant FOREIGN KEY (tenant_id, uploaded_by_membership_id)
    REFERENCES tenant_memberships(tenant_id, id),
  CONSTRAINT chk_attachment_category CHECK (category IN
    ('eingang','verletzung','verlauf','auswilderung','labor','roentgen','tierarzt','behoerde','sonstiges')),
  CONSTRAINT chk_attachment_size CHECK (size_bytes > 0 AND size_bytes <= 10485760)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
