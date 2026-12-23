-- Idempotenter Demo-Seed, mehrfach ausführbar, nur fiktive Daten.
INSERT INTO tenants (slug, name) VALUES ('demo-ev','Demo e.V.')
ON DUPLICATE KEY UPDATE name=VALUES(name);
INSERT INTO stations (tenant_id, slug, name, code)
SELECT id,'demo-station','Demo-Station','DEMO' FROM tenants WHERE slug='demo-ev'
ON DUPLICATE KEY UPDATE name=VALUES(name), code=VALUES(code);
