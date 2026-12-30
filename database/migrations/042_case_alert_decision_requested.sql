-- Auffaelligkeitsmeldungen (#215): Entscheidung nur auf ausdrueckliche
-- Anfrage oder bei Verschlechterung. Normale Beobachtungen werden als
-- 'dokumentiert' gespeichert (kein offener Vorgang, keine
-- Falllisten-Hervorhebung). Additiv/idempotent, rueckwaertskompatibel:
-- decision_requested DEFAULT 1, damit Altbestand und alter Code
-- (Insert ohne die Spalte) entscheidungsbeduerftig bleiben; nichts
-- wird still geschlossen oder geloescht. Neuer Code schreibt den
-- Wert immer explizit (dokumentiert = 0).
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_alerts' AND COLUMN_NAME = 'decision_requested');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE case_alerts ADD COLUMN decision_requested TINYINT(1) NOT NULL DEFAULT 1', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

-- Status-CHECK um 'dokumentiert' erweitern, nur wenn noch nicht enthalten.
SET @hogcare_clause = (SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'chk_case_alert_status');
SET @hogcare_sql = IF(@hogcare_clause IS NOT NULL AND @hogcare_clause NOT LIKE '%dokumentiert%', 'ALTER TABLE case_alerts DROP CHECK chk_case_alert_status', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_alerts' AND CONSTRAINT_NAME = 'chk_case_alert_status');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE case_alerts ADD CONSTRAINT chk_case_alert_status CHECK (status IN (''offen'', ''dokumentiert'', ''entschieden'', ''zurueckgezogen''))', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

-- Entscheidungs-CHECK: 'dokumentiert' wie offen/zurueckgezogen ohne
-- Entscheidungsfelder, aber nur ohne Entscheidungsanfrage und nie bei
-- Verschlechterung (die ist immer entscheidungsbeduerftig = offen).
SET @hogcare_clause = (SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'chk_case_alert_decision');
SET @hogcare_sql = IF(@hogcare_clause IS NOT NULL AND @hogcare_clause NOT LIKE '%dokumentiert%', 'ALTER TABLE case_alerts DROP CHECK chk_case_alert_decision', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_alerts' AND CONSTRAINT_NAME = 'chk_case_alert_decision');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE case_alerts ADD CONSTRAINT chk_case_alert_decision CHECK (decision_requested IN (0, 1) AND (category <> ''verschlechterung'' OR decision_requested = 1) AND (status NOT IN (''offen'', ''entschieden'') OR decision_requested = 1) AND ((status IN (''offen'', ''zurueckgezogen'') AND decision IS NULL AND decided_by_membership_id IS NULL AND decided_at IS NULL AND resulting_assignment_id IS NULL) OR (status = ''dokumentiert'' AND decision_requested = 0 AND category <> ''verschlechterung'' AND decision IS NULL AND decided_by_membership_id IS NULL AND decided_at IS NULL AND resulting_assignment_id IS NULL) OR (status = ''entschieden'' AND decision IS NOT NULL AND decision IN (''rueckkehr'', ''tierarzt'', ''weiterleitung'', ''keine_aenderung'') AND decided_by_membership_id IS NOT NULL AND decided_at IS NOT NULL AND ((decision = ''keine_aenderung'' AND resulting_assignment_id IS NULL) OR (decision <> ''keine_aenderung'' AND resulting_assignment_id IS NOT NULL)))))', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

-- Offene entscheidungsbeduerftige Meldungen je Fall (Falllisten-Badge).
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'case_alerts' AND INDEX_NAME = 'idx_case_alert_case_open');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE case_alerts ADD KEY idx_case_alert_case_open (tenant_id, case_id, status, decision_requested)', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
