-- Idempotenter Demo-Seed, mehrfach ausfuehrbar, nur fiktive Daten (Issue #12).
-- Nur fuer CI/DEV, niemals PROD. Der Seed laeuft nicht im Deploy.
-- Eindeutige Praefixe fuer die gemeinsame Test-DB: Slug demo-...,
-- E-Mail demo-...@example.invalid, Teams "Demo-Team ...".
-- Keine Passwoerter: password_hash bleibt NULL, damit ist kein Login
-- moeglich. Bewusst kein Demo-Admin, damit der Bootstrap-Admin der
-- einzige Admin bleibt und weiter angelegt werden kann.
-- Faelle und Plaetze sind seit Migration 009/011 enthalten (Issue #12).
-- Laborproben und Fall-Zuweisungen folgen erst mit ihren Fachtabellen
-- (Strang A/C) und werden hier nicht vorweggenommen; occupied_count
-- bleibt deshalb ehrlich 0, statt eine Zuweisung vorzutäuschen.
-- Erneuter Lauf: Seed ist idempotent und loescht nichts (Ausnahme:
-- Admin-Rolle einer Demo-Person). Er ergaenzt fehlende Zeilen und
-- stellt nur die per ON DUPLICATE KEY UPDATE genannten Felder sowie
-- Finder-Daten vollstaendig wieder her; vorhandene Plaetze und
-- Faelle werden nicht ueberschrieben. Vollstaendiges Zuruecksetzen
-- nur ueber isolierte DB/Snapshot oder separat autorisiertes
-- Entfernen der Demo-Zeilen in FK-Reihenfolge + Seed; nie PROD.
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

-- Mehrfachrolle (Innenpaeppler + Labor) als eigene Demo-Person, damit
-- die Rollenvereinigung testbar ist, ohne die reine Labor-Person zu
-- verwaessern (Labor ohne Zusatzrolle sieht keine Finder-Daten).
-- Ebenfalls ohne Passwort, also ohne Login.
INSERT INTO users (email, password_hash, display_name, is_active) VALUES
  ('demo-multi@example.invalid', NULL, 'Demo Mehrfachrolle', 1)
ON DUPLICATE KEY UPDATE display_name=VALUES(display_name), is_active=1;
INSERT INTO tenant_memberships (tenant_id, user_id, role_key, is_active)
SELECT t.id, u.id, 'innenpaeppler', 1
FROM tenants t JOIN users u ON u.email = 'demo-multi@example.invalid'
WHERE t.slug = 'demo-ev'
ON DUPLICATE KEY UPDATE role_key=VALUES(role_key), is_active=1;
INSERT IGNORE INTO membership_roles (membership_id, role_key)
SELECT m.id, v.role_key
FROM tenants t
JOIN users u ON u.email = 'demo-multi@example.invalid'
JOIN tenant_memberships m ON m.tenant_id = t.id AND m.user_id = u.id
JOIN (SELECT 'innenpaeppler' AS role_key UNION ALL SELECT 'labor') v
WHERE t.slug = 'demo-ev';

-- Offgeboardete Demo-Person (#21): Konto und Mitgliedschaft inaktiv,
-- kein Passwort. Historische Eintraege bleiben lesbar, Zugriff gibt es
-- nicht. Ein erneuter Seed stellt den Zustand auch nach manueller
-- Reaktivierung wieder her und widerruft dann vorhandene Sessions.
INSERT INTO users (email, password_hash, display_name, is_active) VALUES
  ('demo-inaktiv@example.invalid', NULL, 'Demo Inaktiv', 0)
ON DUPLICATE KEY UPDATE display_name=VALUES(display_name), is_active=0;
UPDATE auth_sessions sess
JOIN users u ON u.id = sess.user_id
SET sess.revoked_at = CURRENT_TIMESTAMP
WHERE u.email = 'demo-inaktiv@example.invalid'
  AND sess.revoked_at IS NULL;
INSERT INTO tenant_memberships (tenant_id, user_id, role_key, is_active)
SELECT t.id, u.id, 'stationspersonal', 0
FROM tenants t JOIN users u ON u.email = 'demo-inaktiv@example.invalid'
WHERE t.slug = 'demo-ev'
ON DUPLICATE KEY UPDATE role_key=VALUES(role_key), is_active=0;
INSERT IGNORE INTO membership_roles (membership_id, role_key)
SELECT m.id, 'stationspersonal'
FROM tenants t
JOIN users u ON u.email = 'demo-inaktiv@example.invalid'
JOIN tenant_memberships m ON m.tenant_id = t.id AND m.user_id = u.id
WHERE t.slug = 'demo-ev';

-- Plaetze (#32): Stationsplatz (owner NULL), eigener Innen- und
-- Aussenplatz. places hat keinen Unique-Key auf (tenant_id, name),
-- Idempotenz daher ueber NOT EXISTS; der Seed laeuft seriell
-- (CI/manuell), nicht parallel. Umbenannte Demo-Plaetze werden nicht
-- zurueckbenannt, sondern beim naechsten Seed neu angelegt.
INSERT INTO places (tenant_id, station_id, owner_membership_id, created_by_membership_id, name, location_kind, notes, capacity, occupied_count, is_active)
SELECT t.id, s.id, NULL, m.id, 'Demo-Platz Station', 'innen', 'Fiktiver Demo-Platz', 4, 0, 1
FROM tenants t
JOIN stations s ON s.tenant_id = t.id AND s.slug = 'demo-station'
JOIN users u ON u.email = 'demo-leitung@example.invalid'
JOIN tenant_memberships m ON m.tenant_id = t.id AND m.user_id = u.id
WHERE t.slug = 'demo-ev'
  AND NOT EXISTS (SELECT 1 FROM places p WHERE p.tenant_id = t.id AND p.station_id = s.id AND p.owner_membership_id IS NULL AND p.created_by_membership_id = m.id AND p.name = 'Demo-Platz Station' AND p.location_kind = 'innen' AND p.notes = 'Fiktiver Demo-Platz');
INSERT INTO places (tenant_id, station_id, owner_membership_id, created_by_membership_id, name, location_kind, notes, capacity, occupied_count, is_active)
SELECT t.id, s.id, m.id, m.id, 'Demo-Platz Innenpflege', 'innen', 'Fiktiver Demo-Platz', 2, 0, 1
FROM tenants t
JOIN stations s ON s.tenant_id = t.id AND s.slug = 'demo-station'
JOIN users u ON u.email = 'demo-innen@example.invalid'
JOIN tenant_memberships m ON m.tenant_id = t.id AND m.user_id = u.id
WHERE t.slug = 'demo-ev'
  AND NOT EXISTS (SELECT 1 FROM places p WHERE p.tenant_id = t.id AND p.station_id = s.id AND p.owner_membership_id = m.id AND p.created_by_membership_id = m.id AND p.name = 'Demo-Platz Innenpflege' AND p.location_kind = 'innen' AND p.notes = 'Fiktiver Demo-Platz');
INSERT INTO places (tenant_id, station_id, owner_membership_id, created_by_membership_id, name, location_kind, notes, capacity, occupied_count, is_active)
SELECT t.id, s.id, m.id, m.id, 'Demo-Platz Aussenpflege', 'aussen', 'Fiktiver Demo-Platz', 3, 0, 1
FROM tenants t
JOIN stations s ON s.tenant_id = t.id AND s.slug = 'demo-nebenstation'
JOIN users u ON u.email = 'demo-aussen@example.invalid'
JOIN tenant_memberships m ON m.tenant_id = t.id AND m.user_id = u.id
WHERE t.slug = 'demo-ev'
  AND NOT EXISTS (SELECT 1 FROM places p WHERE p.tenant_id = t.id AND p.station_id = s.id AND p.owner_membership_id = m.id AND p.created_by_membership_id = m.id AND p.name = 'Demo-Platz Aussenpflege' AND p.location_kind = 'aussen' AND p.notes = 'Fiktiver Demo-Platz');
-- Zwecke nur an die vollstaendige Seed-Identitaet haengen (Station,
-- Owner/Creator als Demo-Mitgliedschaften, Art und Notiz). Ein gleich
-- benannter fremder Platz in einer anderen Station bleibt unberuehrt.
INSERT IGNORE INTO place_purposes (tenant_id, place_id, purpose)
SELECT p.tenant_id, p.id, v.purpose
FROM places p
JOIN tenants t ON t.id = p.tenant_id AND t.slug = 'demo-ev'
JOIN stations s ON s.id = p.station_id AND s.tenant_id = t.id
JOIN tenant_memberships cm ON cm.id = p.created_by_membership_id AND cm.tenant_id = t.id
JOIN users cu ON cu.id = cm.user_id
LEFT JOIN tenant_memberships om ON om.id = p.owner_membership_id AND om.tenant_id = t.id
LEFT JOIN users ou ON ou.id = om.user_id
JOIN (
  SELECT 'Demo-Platz Station' AS place_name, 'demo-station' AS station_slug, NULL AS owner_email, 'demo-leitung@example.invalid' AS creator_email, 'innen' AS location_kind, 'intensiv' AS purpose
  UNION ALL SELECT 'Demo-Platz Station', 'demo-station', NULL, 'demo-leitung@example.invalid', 'innen', 'box'
  UNION ALL SELECT 'Demo-Platz Innenpflege', 'demo-station', 'demo-innen@example.invalid', 'demo-innen@example.invalid', 'innen', 'raum'
  UNION ALL SELECT 'Demo-Platz Aussenpflege', 'demo-nebenstation', 'demo-aussen@example.invalid', 'demo-aussen@example.invalid', 'aussen', 'aussengehege'
  UNION ALL SELECT 'Demo-Platz Aussenpflege', 'demo-nebenstation', 'demo-aussen@example.invalid', 'demo-aussen@example.invalid', 'aussen', 'winterschlaf'
) v ON v.place_name = p.name
  AND v.station_slug = s.slug
  AND v.creator_email = cu.email
  AND v.location_kind = p.location_kind
  AND p.notes = 'Fiktiver Demo-Platz'
  AND ((v.owner_email IS NULL AND p.owner_membership_id IS NULL) OR v.owner_email = ou.email);

-- Demo-Faelle (#22) mit fiktiven Finder-Daten. INSERT IGNORE statt
-- ON DUPLICATE KEY UPDATE: Eine Kollision ueber Fallnummer/Seq mit
-- einer fremden Zeile darf diese nie ueberschreiben (kein Hijack);
-- der Demo-Fall fehlt dann sichtbar und die Seq ist manuell zu
-- bereinigen. Seq 9901-9903 liegt weit ueber realen Test-Aufnahmen.
INSERT IGNORE INTO cases (tenant_id, station_id, intake_at, case_number_year, case_number_seq, case_number, intake_reason, weight_grams, sex, age_class, condition_notes, notes, created_by_membership_id, idempotency_key)
SELECT t.id, s.id, '2026-01-05 09:00:00', 2026, 9901, '2026-DEMO-9901', 'Demo-Aufnahme', 620, NULL, 'adult', 'Fiktiver Demo-Fall', 'Nur Demo-Daten', m.id, 'demo-case-9901'
FROM tenants t
JOIN stations s ON s.tenant_id = t.id AND s.slug = 'demo-station'
JOIN users u ON u.email = 'demo-station@example.invalid'
JOIN tenant_memberships m ON m.tenant_id = t.id AND m.user_id = u.id
WHERE t.slug = 'demo-ev';
INSERT IGNORE INTO cases (tenant_id, station_id, intake_at, case_number_year, case_number_seq, case_number, intake_reason, weight_grams, sex, age_class, condition_notes, notes, created_by_membership_id, idempotency_key)
SELECT t.id, s.id, '2026-01-06 10:30:00', 2026, 9902, '2026-DEMO-9902', 'Demo-Aufnahme', 380, NULL, 'juvenile', 'Fiktiver Demo-Fall', 'Nur Demo-Daten', m.id, 'demo-case-9902'
FROM tenants t
JOIN stations s ON s.tenant_id = t.id AND s.slug = 'demo-station'
JOIN users u ON u.email = 'demo-leitung@example.invalid'
JOIN tenant_memberships m ON m.tenant_id = t.id AND m.user_id = u.id
WHERE t.slug = 'demo-ev';
INSERT IGNORE INTO cases (tenant_id, station_id, intake_at, case_number_year, case_number_seq, case_number, intake_reason, weight_grams, sex, age_class, condition_notes, notes, created_by_membership_id, idempotency_key)
SELECT t.id, s.id, '2026-01-07 14:15:00', 2026, 9903, '2026-DEMO2-9903', 'Demo-Aufnahme', 810, NULL, 'adult', 'Fiktiver Demo-Fall Nebenstation', 'Nur Demo-Daten', m.id, 'demo-case-9903'
FROM tenants t
JOIN stations s ON s.tenant_id = t.id AND s.slug = 'demo-nebenstation'
JOIN users u ON u.email = 'demo-station@example.invalid'
JOIN tenant_memberships m ON m.tenant_id = t.id AND m.user_id = u.id
WHERE t.slug = 'demo-ev';
-- Finder-Daten nur an die vollstaendige Seed-Identitaet haengen. Der
-- idempotency_key allein reicht nicht: Eine fremde Zeile mit gleichem
-- Key, aber anderer Station/Nummer/Ersteller/Notiz bleibt unberuehrt.
INSERT INTO case_finder_details (tenant_id, case_id, finder_name, find_location, finder_contact, delivered_by)
SELECT c.tenant_id, c.id, 'Demo Finder', 'Demo-Fundort', NULL, NULL
FROM cases c
JOIN tenants t ON t.id = c.tenant_id AND t.slug = 'demo-ev'
JOIN stations s ON s.id = c.station_id AND s.tenant_id = t.id
JOIN tenant_memberships m ON m.id = c.created_by_membership_id AND m.tenant_id = t.id
JOIN users u ON u.id = m.user_id
JOIN (
  SELECT 'demo-case-9901' AS idempotency_key, 'demo-station' AS station_slug, 'demo-station@example.invalid' AS creator_email, '2026-01-05 09:00:00' AS intake_at, 9901 AS seq, '2026-DEMO-9901' AS case_number
  UNION ALL SELECT 'demo-case-9902', 'demo-station', 'demo-leitung@example.invalid', '2026-01-06 10:30:00', 9902, '2026-DEMO-9902'
  UNION ALL SELECT 'demo-case-9903', 'demo-nebenstation', 'demo-station@example.invalid', '2026-01-07 14:15:00', 9903, '2026-DEMO2-9903'
) v ON v.idempotency_key = c.idempotency_key
  AND v.station_slug = s.slug
  AND v.creator_email = u.email
  AND v.intake_at = c.intake_at
  AND v.seq = c.case_number_seq
  AND v.case_number = c.case_number
WHERE c.case_number_year = 2026
  AND c.intake_reason = 'Demo-Aufnahme'
  AND c.notes = 'Nur Demo-Daten'
ON DUPLICATE KEY UPDATE finder_name=VALUES(finder_name), find_location=VALUES(find_location), finder_contact=VALUES(finder_contact), delivered_by=VALUES(delivered_by);
-- Counter nie zuruecksetzen (GREATEST), sonst vergibt die Aufnahme
-- eine Demo-Seq erneut. Folge: naechste echte Test-Aufnahme in der
-- Demo-Station 2026 startet bei 9904; das ist im Demo-Mandanten ok.
INSERT INTO case_number_counters (tenant_id, station_id, year, last_seq)
SELECT t.id, s.id, 2026, 9902 FROM tenants t
JOIN stations s ON s.tenant_id = t.id AND s.slug = 'demo-station'
WHERE t.slug = 'demo-ev'
ON DUPLICATE KEY UPDATE last_seq=GREATEST(last_seq, VALUES(last_seq));
INSERT INTO case_number_counters (tenant_id, station_id, year, last_seq)
SELECT t.id, s.id, 2026, 9903 FROM tenants t
JOIN stations s ON s.tenant_id = t.id AND s.slug = 'demo-nebenstation'
WHERE t.slug = 'demo-ev'
ON DUPLICATE KEY UPDATE last_seq=GREATEST(last_seq, VALUES(last_seq));
