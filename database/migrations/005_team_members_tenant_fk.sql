-- Reparatur fuer DBs, in denen die erste Fassung von 004 bereits lief:
-- team_members bekommt tenant_id und zusammengesetzte Fremdschluessel,
-- damit Team und Mitgliedschaft immer zum selben Verein gehoeren.
-- Alle Schritte sind einzeln abgesichert und nach Teilfehlern wiederholbar.
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tenant_memberships' AND INDEX_NAME = 'uq_membership_tenant_id');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE tenant_memberships ADD UNIQUE KEY uq_membership_tenant_id (tenant_id, id)', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'teams' AND INDEX_NAME = 'uq_team_tenant_id');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE teams ADD UNIQUE KEY uq_team_tenant_id (tenant_id, id)', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'team_members' AND COLUMN_NAME = 'tenant_id');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE team_members ADD COLUMN tenant_id BIGINT UNSIGNED NULL', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
UPDATE team_members tm JOIN teams t ON t.id = tm.team_id
SET tm.tenant_id = t.tenant_id WHERE tm.tenant_id IS NULL;
-- Ungueltige Alt-Verknuepfungen ueber Vereinsgrenzen entfernen, bevor die
-- zusammengesetzten Fremdschluessel sie ohnehin ablehnen wuerden.
DELETE tm FROM team_members tm
JOIN teams t ON t.id = tm.team_id
JOIN tenant_memberships m ON m.id = tm.membership_id
WHERE t.tenant_id <> m.tenant_id OR tm.tenant_id <> t.tenant_id;
ALTER TABLE team_members MODIFY tenant_id BIGINT UNSIGNED NOT NULL;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'team_members' AND CONSTRAINT_NAME = 'fk_team_member_team' AND CONSTRAINT_TYPE = 'FOREIGN KEY');
SET @hogcare_sql = IF(@hogcare_exists > 0, 'ALTER TABLE team_members DROP FOREIGN KEY fk_team_member_team', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'team_members' AND CONSTRAINT_NAME = 'fk_team_member_membership' AND CONSTRAINT_TYPE = 'FOREIGN KEY');
SET @hogcare_sql = IF(@hogcare_exists > 0, 'ALTER TABLE team_members DROP FOREIGN KEY fk_team_member_membership', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'team_members' AND CONSTRAINT_NAME = 'fk_team_member_team_tenant' AND CONSTRAINT_TYPE = 'FOREIGN KEY');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE team_members ADD CONSTRAINT fk_team_member_team_tenant FOREIGN KEY (tenant_id, team_id) REFERENCES teams(tenant_id, id) ON DELETE CASCADE', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'team_members' AND CONSTRAINT_NAME = 'fk_team_member_membership_tenant' AND CONSTRAINT_TYPE = 'FOREIGN KEY');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE team_members ADD CONSTRAINT fk_team_member_membership_tenant FOREIGN KEY (tenant_id, membership_id) REFERENCES tenant_memberships(tenant_id, id) ON DELETE CASCADE', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
