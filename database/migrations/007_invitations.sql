-- HogCare Einladungen per Link + Beitritt mit Rollen (Issues #14, #16).
-- Additiv und rueckwaertskompatibel fuer die gemeinsame Test-DB.
-- Der Klartext-Token wird nie gespeichert, nur sein SHA-256-Hash.
-- Zusammengesetzte Fremdschluessel erzwingen denselben Verein fuer
-- einladende Mitgliedschaft und optionales Team (kein Cross-Tenant).
CREATE TABLE IF NOT EXISTS invitations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL,
  email VARCHAR(190) NOT NULL,
  token_hash CHAR(64) NOT NULL UNIQUE,
  invited_by_membership_id BIGINT UNSIGNED NOT NULL,
  team_id BIGINT UNSIGNED NULL,
  expires_at TIMESTAMP NOT NULL,
  accepted_at TIMESTAMP NULL,
  accepted_by_user_id BIGINT UNSIGNED NULL,
  revoked_at TIMESTAMP NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_invitation_tenant_id (tenant_id, id),
  KEY idx_invitation_tenant_email (tenant_id, email, accepted_at, revoked_at),
  KEY idx_invitation_tenant_created (tenant_id, created_at),
  CONSTRAINT fk_invitation_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id),
  CONSTRAINT fk_invitation_inviter_tenant FOREIGN KEY (tenant_id, invited_by_membership_id)
    REFERENCES tenant_memberships(tenant_id, id),
  CONSTRAINT fk_invitation_team_tenant FOREIGN KEY (tenant_id, team_id)
    REFERENCES teams(tenant_id, id),
  CONSTRAINT fk_invitation_accepted_by FOREIGN KEY (accepted_by_user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS invitation_roles (
  invitation_id BIGINT UNSIGNED NOT NULL,
  role_key VARCHAR(50) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (invitation_id, role_key),
  CONSTRAINT fk_invitation_role_invitation FOREIGN KEY (invitation_id)
    REFERENCES invitations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Minimales Audit-Log, append-only: Die Anwendung schreibt nur INSERTs,
-- es gibt keine Update-/Delete-Pfade und keine Admin-Oberflaeche dafuer.
-- Keine Tokens, Passwoerter oder Finder-Daten in metadata.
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

-- Rate-Limit fuer die oeffentliche Einladungsannahme (wie login_attempts,
-- nur Hashes von IP und Token, keine Klartextwerte).
CREATE TABLE IF NOT EXISTS invitation_attempts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ip_hash CHAR(64) NOT NULL,
  token_hash CHAR(64) NOT NULL,
  success TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_invitation_attempt_ip (ip_hash, success, created_at),
  KEY idx_invitation_attempt_token (token_hash, success, created_at),
  KEY idx_invitation_attempt_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
