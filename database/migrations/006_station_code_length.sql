-- Reparatur fuer DBs, in denen 004 bereits lief: Stationskuerzel auf
-- VARCHAR(32) vergroessern, damit auch 20-stellige BIGINT-IDs als Suffix
-- passen. Bestehende Kuerzel bleiben unveraendert; nur NULL wird gefuellt.
ALTER TABLE stations MODIFY code VARCHAR(32) NULL;
UPDATE stations
SET code = CONCAT(LEFT(UPPER(REPLACE(slug, '-', '')), 11), '-', id)
WHERE code IS NULL OR code = ''
   OR code = CONCAT(LEFT(UPPER(REPLACE(slug, '-', '')), 11), '-');
ALTER TABLE stations MODIFY code VARCHAR(32) NOT NULL;
