-- HogCare Stationen (Issue #15, Copilot-Review PR #92): Kuerzel-
-- Eindeutigkeit je Verein unabhaengig von Gross-/Kleinschreibung
-- auch auf DB-Ebene atomar erzwingen. Der Unique-Key aus 004 liegt
-- auf dem rohen code; bei case-sensitiver Kollation koennten sonst
-- parallele Anlagen DEMO und demo nebeneinander speichern, obwohl
-- die API-Pruefung (UPPER(code)) beide passieren liesse. Die API
-- normalisiert neue Kuerzel zwar auf Grossbuchstaben und liefert
-- weiterhin die freundliche 409-Meldung; diese Migration macht die
-- Garantie unabhaengig von Kollation und Schreibpfad.
-- Additiv/rueckwaertskompatibel: code_upper ist eine generierte
-- Spalte, aeltere Previews lesen/schreiben sie nicht. Jeder Schritt
-- ist per information_schema abgesichert und nach MySQL-Teilfehlern
-- (impliziter DDL-Commit) erneut ausfuehrbar. Bestehen bereits
-- Kuerzel, die sich nur in der Schreibweise unterscheiden, schlaegt
-- das Anlegen des Unique-Keys fehl (fail-closed) und die doppelten
-- Kuerzel muessen erst manuell bereinigt werden.
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stations' AND COLUMN_NAME = 'code_upper');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE stations ADD COLUMN code_upper VARCHAR(32) GENERATED ALWAYS AS (UPPER(code)) STORED', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stations' AND INDEX_NAME = 'uq_station_tenant_code_upper');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE stations ADD UNIQUE KEY uq_station_tenant_code_upper (tenant_id, code_upper)', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
