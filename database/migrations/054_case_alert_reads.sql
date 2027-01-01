-- Gelesen-Stand je Benutzer fuer Auffaelligkeitsmeldungen ohne
-- Entscheidungsbedarf (#255): dokumentierte Meldungen lassen sich
-- in der Uebersicht ausblenden und per Filter wieder einblenden.
-- Gespeichert wird die gelesene Version der Meldung; Bearbeiten
-- erhoeht die Version und macht sie automatisch wieder ungelesen.
-- Persoenlicher Ansichtsstand (kein Audit, nicht append-only:
-- Ungelesen loescht die eigene Zeile). Nummer 054, weil ein
-- paralleler PR 051-053 belegt; Luecken sind fuer den Runner ok.
-- Additiv/idempotent, rueckwaertskompatibel: alter Code kennt die
-- Tabelle nicht und ignoriert sie.
CREATE TABLE IF NOT EXISTS case_alert_reads (
  tenant_id BIGINT UNSIGNED NOT NULL,
  alert_id BIGINT UNSIGNED NOT NULL,
  membership_id BIGINT UNSIGNED NOT NULL,
  read_version INT UNSIGNED NOT NULL,
  read_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id, alert_id, membership_id),
  KEY idx_case_alert_read_member (tenant_id, membership_id, alert_id),
  CONSTRAINT fk_case_alert_read_alert_tenant
    FOREIGN KEY (tenant_id, alert_id) REFERENCES case_alerts(tenant_id, id),
  CONSTRAINT fk_case_alert_read_member_tenant
    FOREIGN KEY (tenant_id, membership_id)
    REFERENCES tenant_memberships(tenant_id, id),
  CONSTRAINT chk_case_alert_read_version CHECK (read_version >= 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
