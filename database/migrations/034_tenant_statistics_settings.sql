-- Statistik-Sichtbarkeit je Verein (Issue #160): welche Rollen die
-- Statistik sehen duerfen, als JSON-Liste von Rollen-Codes.
-- Keine Zeile = Default Admin + Stationsleitung (bestehende und neue
-- Vereine erhalten so den Default ohne Seed); Admin darf immer,
-- auch wenn er in der Liste fehlt. Nur Admin aendert die
-- Konfiguration (statistics.configure). Additiv/idempotent, alter
-- Code ignoriert die Tabelle.
CREATE TABLE IF NOT EXISTS tenant_statistics_settings (
  tenant_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  roles_json TEXT NOT NULL,
  updated_by_membership_id BIGINT UNSIGNED NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_tenant_statistics_settings_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
