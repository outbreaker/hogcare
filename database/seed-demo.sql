-- Idempotenter Demo-Seed, mehrfach ausfuehrbar, nur fiktive Daten (Issue #12).
-- Nur fuer CI/DEV, niemals PROD. Der Seed laeuft nicht im Deploy.
-- Eindeutige Praefixe fuer die gemeinsame Test-DB: Slug demo-...,
-- E-Mail demo-...@example.invalid, Teams "Demo-Team ...".
-- Keine Passwoerter: password_hash bleibt NULL, damit ist kein Login
-- moeglich. Bewusst kein Demo-Admin, damit der Bootstrap-Admin der
-- einzige Admin bleibt und weiter angelegt werden kann.
-- Benoetigt alle Migrationen bis einschliesslich 029. Serielle Ausfuehrung:
-- kein paralleler Seed oder App-Schreibzugriff waehrend des Seed-Laufs.
-- Erneuter Lauf: Seed ist idempotent und loescht nichts (Ausnahme:
-- Admin-Rolle einer Demo-Person). Er ergaenzt fehlende Zeilen und
-- stellt nur die per ON DUPLICATE KEY UPDATE genannten Felder sowie
-- Finder-Daten vollstaendig wieder her (anonymisierte Retention-Huellen nie); vorhandene Plaetze und
-- Faelle werden nicht ueberschrieben. Vollstaendiges Zuruecksetzen
-- nur ueber isolierte DB/Snapshot oder separat autorisiertes
-- Entfernen der Demo-Zeilen in FK-Reihenfolge + Seed; nie PROD.
-- Vor jeder Aenderung globale Benutzerkollisionen ablehnen. Auch ein
-- nachtraeglich gesetztes Passwort erfordert eine manuelle Klaerung.
CREATE TEMPORARY TABLE IF NOT EXISTS demo_seed_user_guard (
  ok TINYINT NOT NULL,
  CONSTRAINT chk_demo_user_identity CHECK (ok = 1)
);
INSERT INTO demo_seed_user_guard (ok)
SELECT IF(COUNT(*) = 0, 1, 0)
FROM users u
JOIN (
  SELECT 'demo-leitung@example.invalid' AS email, 'Demo Leitung' AS display_name
  UNION ALL SELECT 'demo-station@example.invalid', 'Demo Stationspersonal'
  UNION ALL SELECT 'demo-innen@example.invalid', 'Demo Innenpflege'
  UNION ALL SELECT 'demo-aussen@example.invalid', 'Demo Aussenpflege'
  UNION ALL SELECT 'demo-labor@example.invalid', 'Demo Labor'
  UNION ALL SELECT 'demo-tierarzt@example.invalid', 'Demo Tierarzt'
  UNION ALL SELECT 'demo-multi@example.invalid', 'Demo Mehrfachrolle'
  UNION ALL SELECT 'demo-inaktiv@example.invalid', 'Demo Inaktiv'
) v ON v.email = u.email
WHERE u.password_hash IS NOT NULL OR NOT (u.display_name <=> v.display_name);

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

-- Eine fiktive Person je Fachrolle (ohne Admin).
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
-- Retention-Anonymisierung (anonymized_at, Migration 029) gewinnt
-- immer gegen den Seed-Reset: Eine anonymisierte Finder-Huelle wird
-- nie mit Demo-Personendaten wiederhergestellt, sondern bleibt bzw.
-- wird erneut auf die Platzhalter gezwungen.
ON DUPLICATE KEY UPDATE
  finder_name=IF(anonymized_at IS NULL, VALUES(finder_name), 'Anonymisiert'),
  find_location=IF(anonymized_at IS NULL, VALUES(find_location), 'Anonymisiert'),
  finder_contact=IF(anonymized_at IS NULL, VALUES(finder_contact), NULL),
  delivered_by=IF(anonymized_at IS NULL, VALUES(delivered_by), NULL);
-- Counter nie zuruecksetzen (GREATEST), sonst vergibt die Aufnahme
-- eine Demo-Seq erneut. Folge: naechste echte Test-Aufnahme in der
-- Demo-Station 2026 startet bei 9903; das ist im Demo-Mandanten ok.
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

-- Die nachfolgenden Daten nur an vollstaendige Demo-Identitaeten binden.
-- Ein kollidierender fremder Fall/Platz wird weder veraendert noch genutzt.
SET @demo_tenant = (SELECT id FROM tenants WHERE slug = 'demo-ev');
SET @demo_station_member = (SELECT m.id FROM tenant_memberships m JOIN users u ON u.id = m.user_id WHERE m.tenant_id = @demo_tenant AND u.email = 'demo-station@example.invalid');
SET @demo_leitung = (SELECT m.id FROM tenant_memberships m JOIN users u ON u.id = m.user_id WHERE m.tenant_id = @demo_tenant AND u.email = 'demo-leitung@example.invalid');
SET @demo_innen = (SELECT m.id FROM tenant_memberships m JOIN users u ON u.id = m.user_id WHERE m.tenant_id = @demo_tenant AND u.email = 'demo-innen@example.invalid');
SET @demo_aussen = (SELECT m.id FROM tenant_memberships m JOIN users u ON u.id = m.user_id WHERE m.tenant_id = @demo_tenant AND u.email = 'demo-aussen@example.invalid');
SET @demo_labor = (SELECT m.id FROM tenant_memberships m JOIN users u ON u.id = m.user_id WHERE m.tenant_id = @demo_tenant AND u.email = 'demo-labor@example.invalid');
SET @demo_case1 = (SELECT c.id FROM cases c JOIN stations s ON s.id = c.station_id AND s.tenant_id = c.tenant_id WHERE c.tenant_id = @demo_tenant AND s.slug = 'demo-station' AND c.created_by_membership_id = @demo_station_member AND c.intake_at = '2026-01-05 09:00:00' AND c.case_number_year = 2026 AND c.case_number_seq = 9901 AND c.case_number = '2026-DEMO-9901' AND c.idempotency_key = 'demo-case-9901' AND c.intake_reason = 'Demo-Aufnahme' AND c.notes = 'Nur Demo-Daten');
SET @demo_case2 = (SELECT c.id FROM cases c JOIN stations s ON s.id = c.station_id AND s.tenant_id = c.tenant_id WHERE c.tenant_id = @demo_tenant AND s.slug = 'demo-station' AND c.created_by_membership_id = @demo_leitung AND c.intake_at = '2026-01-06 10:30:00' AND c.case_number_year = 2026 AND c.case_number_seq = 9902 AND c.case_number = '2026-DEMO-9902' AND c.idempotency_key = 'demo-case-9902' AND c.intake_reason = 'Demo-Aufnahme' AND c.notes = 'Nur Demo-Daten');
SET @demo_case3 = (SELECT c.id FROM cases c JOIN stations s ON s.id = c.station_id AND s.tenant_id = c.tenant_id WHERE c.tenant_id = @demo_tenant AND s.slug = 'demo-nebenstation' AND c.created_by_membership_id = @demo_station_member AND c.intake_at = '2026-01-07 14:15:00' AND c.case_number_year = 2026 AND c.case_number_seq = 9903 AND c.case_number = '2026-DEMO2-9903' AND c.idempotency_key = 'demo-case-9903' AND c.intake_reason = 'Demo-Aufnahme' AND c.notes = 'Nur Demo-Daten');
SET @demo_place1 = (SELECT p.id FROM places p JOIN stations s ON s.id = p.station_id AND s.tenant_id = p.tenant_id WHERE p.tenant_id = @demo_tenant AND s.slug = 'demo-station' AND p.owner_membership_id IS NULL AND p.created_by_membership_id = @demo_leitung AND p.name = 'Demo-Platz Station' AND p.location_kind = 'innen' AND p.notes = 'Fiktiver Demo-Platz');
SET @demo_place2 = (SELECT p.id FROM places p JOIN stations s ON s.id = p.station_id AND s.tenant_id = p.tenant_id WHERE p.tenant_id = @demo_tenant AND s.slug = 'demo-station' AND p.owner_membership_id = @demo_innen AND p.created_by_membership_id = @demo_innen AND p.name = 'Demo-Platz Innenpflege' AND p.location_kind = 'innen' AND p.notes = 'Fiktiver Demo-Platz');
SET @demo_place3 = (SELECT p.id FROM places p JOIN stations s ON s.id = p.station_id AND s.tenant_id = p.tenant_id WHERE p.tenant_id = @demo_tenant AND s.slug = 'demo-nebenstation' AND p.owner_membership_id = @demo_aussen AND p.created_by_membership_id = @demo_aussen AND p.name = 'Demo-Platz Aussenpflege' AND p.location_kind = 'aussen' AND p.notes = 'Fiktiver Demo-Platz');

-- Fremde und bereits beendete Zuweisungen bleiben bestehen. Freie Kapazitaet wird
-- anhand ALLER aktiven Zuweisungen geprueft, nicht anhand des Counters.
INSERT INTO case_assignments (tenant_id, case_id, membership_id, place_id, phase, assigned_by_membership_id, handover_note)
SELECT @demo_tenant, v.case_id, v.member_id, p.id, v.phase, @demo_leitung, 'Fiktive Demo-Zuweisung'
FROM (
  SELECT @demo_case1 AS case_id, @demo_station_member AS member_id, @demo_place1 AS place_id, 'station' AS phase
  UNION ALL SELECT @demo_case2, @demo_innen, @demo_place2, 'innen'
  UNION ALL SELECT @demo_case3, @demo_aussen, @demo_place3, 'aussen'
) v
JOIN cases c ON c.tenant_id = @demo_tenant AND c.id = v.case_id AND c.status = 'aktiv'
JOIN places p ON p.tenant_id = @demo_tenant AND p.id = v.place_id AND p.is_active = 1
WHERE v.member_id IS NOT NULL AND @demo_leitung IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM case_assignments a WHERE a.tenant_id = @demo_tenant AND a.case_id = v.case_id)
  AND (SELECT COUNT(*) FROM case_assignments a WHERE a.tenant_id = @demo_tenant AND a.place_id = p.id AND a.ended_at IS NULL) < p.capacity;

-- Nur eindeutig identifizierte Demo-Plaetze anfassen. Ueberbelegung
-- bricht wegen chk_place_occupied sichtbar ab statt sie zu maskieren.
UPDATE places p
LEFT JOIN (
  SELECT tenant_id, place_id, COUNT(*) AS used_count FROM case_assignments
  WHERE ended_at IS NULL AND place_id IS NOT NULL GROUP BY tenant_id, place_id
) a ON a.tenant_id = p.tenant_id AND a.place_id = p.id
SET p.occupied_count = COALESCE(a.used_count, 0)
WHERE p.tenant_id = @demo_tenant AND p.id IN (@demo_place1, @demo_place2, @demo_place3);

-- Stabile Idempotenzschluessel: vorhandene Eintraege nie ueberschreiben.
INSERT IGNORE INTO case_history_entries (tenant_id, case_id, entry_type, occurred_at, author_membership_id, phase_snapshot, weight_grams, food_text, note, idempotency_key)
SELECT @demo_tenant, @demo_case1, 'weight', '2026-01-05 10:00:00', @demo_station_member, 'station', 620, NULL, NULL, 'demo-history-weight-9901'
WHERE @demo_case1 IS NOT NULL AND @demo_station_member IS NOT NULL
UNION ALL SELECT @demo_tenant, @demo_case2, 'feeding', '2026-01-06 11:00:00', @demo_innen, 'innen', NULL, 'Demo-Futter', NULL, 'demo-history-feeding-9902'
WHERE @demo_case2 IS NOT NULL AND @demo_innen IS NOT NULL
UNION ALL SELECT @demo_tenant, @demo_case3, 'observation', '2026-01-07 15:00:00', @demo_aussen, 'aussen', NULL, NULL, 'Fiktive Beobachtung', 'demo-history-observation-9903'
WHERE @demo_case3 IS NOT NULL AND @demo_aussen IS NOT NULL;

INSERT IGNORE INTO case_samples (tenant_id, case_id, target_kind, sample_type, status, label_code, collected_at, submitted_by_membership_id, received_by_membership_id, received_at, finding_by_membership_id, finding_at, finding_text, lab_visible_until, idempotency_key)
SELECT @demo_tenant, @demo_case1, 'labor', 'kot', 'erstellt', 'DEMO-PROBE-9901', '2026-01-05 10:00:00', @demo_station_member, NULL, NULL, NULL, NULL, NULL, NULL, 'demo-sample-9901'
WHERE @demo_case1 IS NOT NULL AND @demo_station_member IS NOT NULL
UNION ALL SELECT @demo_tenant, @demo_case2, 'labor', 'urin', 'angenommen', 'DEMO-PROBE-9902', '2026-01-06 11:00:00', @demo_station_member, @demo_labor, '2026-01-06 12:00:00', NULL, NULL, NULL, NULL, 'demo-sample-9902'
WHERE @demo_case2 IS NOT NULL AND @demo_station_member IS NOT NULL AND @demo_labor IS NOT NULL
UNION ALL SELECT @demo_tenant, @demo_case3, 'labor', 'haut', 'befundet', 'DEMO-PROBE-9903', '2026-01-07 15:00:00', @demo_station_member, @demo_labor, '2026-01-07 16:00:00', @demo_labor, '2026-01-08 10:00:00', 'Fiktiver Demo-Befund', '2026-01-22 10:00:00', 'demo-sample-9903'
WHERE @demo_case3 IS NOT NULL AND @demo_station_member IS NOT NULL AND @demo_labor IS NOT NULL;

-- Diagnose/Behandlung (Schema aus #105): nur Freitext, keine
-- Therapie- oder Medikationsempfehlung. Append-only, daher INSERT IGNORE
-- mit stabilen Idempotenzschluesseln; vorhandene Eintraege nie aendern.
INSERT IGNORE INTO case_clinical_entries (tenant_id, case_id, entry_type, entry_kind, occurred_at, author_membership_id, phase_snapshot, list_item_id, list_key, list_label_snapshot, free_text, corrects_entry_id, correction_reason, idempotency_key)
SELECT @demo_tenant, @demo_case1, 'diagnosis', 'normal', '2026-01-05 11:00:00', @demo_station_member, 'station', NULL, NULL, NULL, 'Fiktive Demo-Diagnose', NULL, NULL, 'demo-clinical-diagnosis-9901'
WHERE @demo_case1 IS NOT NULL AND @demo_station_member IS NOT NULL
UNION ALL SELECT @demo_tenant, @demo_case1, 'treatment', 'normal', '2026-01-05 12:00:00', @demo_station_member, 'station', NULL, NULL, NULL, 'Fiktive Demo-Behandlung', NULL, NULL, 'demo-clinical-treatment-9901'
WHERE @demo_case1 IS NOT NULL AND @demo_station_member IS NOT NULL
UNION ALL SELECT @demo_tenant, @demo_case2, 'finding', 'normal', '2026-01-06 12:30:00', @demo_innen, 'innen', NULL, NULL, NULL, 'Fiktiver Demo-Befund', NULL, NULL, 'demo-clinical-finding-9902'
WHERE @demo_case2 IS NOT NULL AND @demo_innen IS NOT NULL;

INSERT IGNORE INTO case_contact_details (tenant_id, case_id, name, city, relationship, note)
SELECT c.tenant_id, c.id, 'Demo Kontaktperson', 'Demo-Ort', 'Demo-Kontakt', 'Fiktive Kontaktdaten'
FROM cases c WHERE c.tenant_id = @demo_tenant AND c.id = @demo_case1 AND c.contact_payload_state = 0;

-- Der Slot bleibt nach dem ersten Lauf unveraendert, auch wenn sein Datum
-- inzwischen vergangen ist. Ein erneuter Lauf ist kein Kalender-Reset.
INSERT INTO shift_slots (tenant_id, station_id, shift_date, label, starts_at, ends_at, capacity, created_by_membership_id, updated_by_membership_id)
SELECT t.id, s.id, CURRENT_DATE + INTERVAL 7 DAY, 'Demo-Schicht', '09:00:00', '12:00:00', 3, @demo_leitung, @demo_leitung
FROM tenants t JOIN stations s ON s.tenant_id = t.id AND s.slug = 'demo-station'
WHERE t.id = @demo_tenant AND @demo_leitung IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM shift_slots slot WHERE slot.tenant_id = t.id AND slot.station_id = s.id AND slot.label = 'Demo-Schicht' AND slot.created_by_membership_id = @demo_leitung);
