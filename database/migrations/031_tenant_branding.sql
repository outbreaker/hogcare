-- Branding-Basis Admin-UI (Issue #15): vorhandene Branding-Werte
-- (#37) je Verein in der DB, nur Admin aendert sie (branding.manage).
-- Vereinsname bleibt tenants.name. Keine neue Vereinsanlage, kein
-- Logo-Upload (nur Pfad im Branding-Ordner), keine Farberkennung.
-- Additiv/idempotent, alter Code ignoriert die Tabelle und liest
-- weiter public/branding/branding.json.
CREATE TABLE IF NOT EXISTS tenant_branding (
  tenant_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  product_name VARCHAR(40) NOT NULL,
  title VARCHAR(120) NOT NULL,
  tagline VARCHAR(200) NOT NULL DEFAULT '',
  logo VARCHAR(120) NOT NULL,
  color_primary VARCHAR(7) NOT NULL,
  color_dark VARCHAR(7) NOT NULL,
  color_accent VARCHAR(7) NOT NULL,
  color_border VARCHAR(7) NOT NULL,
  color_background VARCHAR(7) NOT NULL,
  updated_by_membership_id BIGINT UNSIGNED NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_tenant_branding_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
