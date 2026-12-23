-- Idempotenter Demo-Seed, mehrfach ausfuehrbar, nur fiktive Daten (Issue #12).
-- Nur fuer CI/DEV, niemals PROD. Der Seed laeuft nicht im Deploy.
-- Eindeutige Praefixe fuer die gemeinsame Test-DB: Slug demo-...,
-- E-Mail demo-...@example.invalid, Teams "Demo-Team ...".
-- Keine Passwoerter: password_hash bleibt NULL, damit ist kein Login
-- moeglich. Bewusst kein Demo-Admin, damit der Bootstrap-Admin der
-- einzige Admin bleibt und weiter angelegt werden kann.
-- Faelle, Laborproben und Plaetze folgen erst mit ihren Fachtabellen;
-- sie existieren noch nicht und werden hier nicht vorweggenommen.
INSERT INTO tenants (slug, name) VALUES ('demo-ev','Demo e.V.')
ON DUPLICATE KEY UPDATE name=VALUES(name);
-- stations hat zwei Unique-Keys: (tenant_id, slug) und (tenant_id, code).
-- slug mit aktualisieren, damit auch eine Kollision nur ueber den Code
-- (z. B. DEMO unter fremdem Slug) die Demo-Station wiederherstellt.
-- Liegen Slug und Code dagegen auf zwei verschiedenen Zeilen, schlaegt
-- das Update bewusst mit Duplicate-Key fehl, statt eine fremde Zeile zu
-- kapern oder zu loeschen; dann im Demo-Mandanten manuell bereinigen.
INSERT INTO stations (tenant_id, slug, name, code)
SELECT id,'demo-station','Demo-Station','DEMO' FROM tenants WHERE slug='demo-ev'
UNION ALL
SELECT id,'demo-nebenstation','Demo-Nebenstation','DEMO2' FROM tenants WHERE slug='demo-ev'
ON DUPLICATE KEY UPDATE slug=VALUES(slug), name=VALUES(name), code=VALUES(code);

-- Eine fiktive Person je Fachrolle (ohne Admin). Ein manuell gesetztes
-- Passwort wird beim erneuten Seed nicht ueberschrieben.
INSERT INTO users (email, password_hash, display_name, is_active) VALUES
  ('demo-leitung@example.invalid', NULL, 'Demo Leitung', 1),
  ('demo-station@example.invalid', NULL, 'Demo Stationspersonal', 1),
  ('demo-innen@example.invalid', NULL, 'Demo Innenpflege', 1),
  ('demo-aussen@example.invalid', NULL, 'Demo Aussenpflege', 1),
  ('demo-labor@example.invalid', NULL, 'Demo Labor', 1),
  ('demo-tierarzt@example.invalid', NULL, 'Demo Tierarzt', 1)
ON DUPLICATE KEY UPDATE display_name=VALUES(display_name), is_active=1;

INSERT INTO tenant_memberships (tenant_id, user_id, role_key, is_active)
SELECT t.id, u.id, v.role_key, 1
FROM tenants t
JOIN (
  SELECT 'demo-leitung@example.invalid' AS email, 'stationsleitung' AS role_key
  UNION ALL SELECT 'demo-station@example.invalid', 'stationspersonal'
  UNION ALL SELECT 'demo-innen@example.invalid', 'innenpaeppler'
  UNION ALL SELECT 'demo-aussen@example.invalid', 'aussenpaeppler'
  UNION ALL SELECT 'demo-labor@example.invalid', 'labor'
  UNION ALL SELECT 'demo-tierarzt@example.invalid', 'tierarzt'
) v
JOIN users u ON u.email = v.email
WHERE t.slug = 'demo-ev'
ON DUPLICATE KEY UPDATE role_key=VALUES(role_key), is_active=1;

INSERT IGNORE INTO membership_roles (membership_id, role_key)
SELECT m.id, m.role_key
FROM tenant_memberships m
JOIN tenants t ON t.id = m.tenant_id AND t.slug = 'demo-ev'
JOIN users u ON u.id = m.user_id AND u.email LIKE 'demo-%@example.invalid'
WHERE m.role_key <> 'admin';

-- Ausnahme vom Nicht-Loeschen: Eine versehentliche Admin-Rolle einer
-- Demo-Person wuerde den Bootstrap blockieren und wird entfernt.
DELETE mr FROM membership_roles mr
JOIN tenant_memberships m ON m.id = mr.membership_id
JOIN tenants t ON t.id = m.tenant_id AND t.slug = 'demo-ev'
JOIN users u ON u.id = m.user_id AND u.email LIKE 'demo-%@example.invalid'
WHERE mr.role_key = 'admin';

INSERT INTO teams (tenant_id, name, is_active)
SELECT id, 'Demo-Team Station', 1 FROM tenants WHERE slug='demo-ev'
UNION ALL
SELECT id, 'Demo-Team Pflege', 1 FROM tenants WHERE slug='demo-ev'
ON DUPLICATE KEY UPDATE is_active=1;

-- Demo Tierarzt bleibt bewusst ohne Team (Teams sind optional/unabhaengig).
INSERT INTO team_members (tenant_id, team_id, membership_id, team_role)
SELECT t.id, te.id, m.id, v.team_role
FROM tenants t
JOIN (
  SELECT 'demo-leitung@example.invalid' AS email, 'Demo-Team Station' AS team_name, 'leader' AS team_role
  UNION ALL SELECT 'demo-station@example.invalid', 'Demo-Team Station', 'member'
  UNION ALL SELECT 'demo-innen@example.invalid', 'Demo-Team Pflege', 'leader'
  UNION ALL SELECT 'demo-aussen@example.invalid', 'Demo-Team Pflege', 'deputy'
  UNION ALL SELECT 'demo-labor@example.invalid', 'Demo-Team Pflege', 'member'
) v
JOIN users u ON u.email = v.email
JOIN tenant_memberships m ON m.tenant_id = t.id AND m.user_id = u.id
JOIN teams te ON te.tenant_id = t.id AND te.name = v.team_name
WHERE t.slug = 'demo-ev'
ON DUPLICATE KEY UPDATE team_role=VALUES(team_role);
