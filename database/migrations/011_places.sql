-- HogCare Plaetze-Grundlage (Issue #32): Innen-/Aussenplaetze mit
-- mehreren Zwecken, Notizen und Kapazitaet. Noch keine Fall-Zuweisung:
-- occupied_count ist die transaktionssichere Belegungs-Primitive, die
-- die spaetere Zuweisung (#33) in derselben Transaktion fortschreibt.
-- Additiv und rueckwaertskompatibel fuer die gemeinsame Test-DB:
-- aeltere Previews kennen diese Tabellen nicht und laufen unveraendert.
-- Nummer 011 bewusst gewaehlt: main endet bei 006, offene PRs belegen
-- bereits 007 (#84/#92), 008/010 (#88) und 009 (#89); 011 vermeidet
-- jede Kollision, der Runner wendet Migrationen in Dateinamenfolge an
-- und ueberspringt bereits angewendete, Luecken sind unkritisch.
-- MySQL committet DDL implizit: Der ALTER-Schritt ist per
-- information_schema abgesichert und nach Teilfehlern erneut ausfuehrbar.
--
-- Zusammengesetzte Fremdschluessel unten brauchen (tenant_id, id) als
-- eindeutigen Schluessel der Stationen (tenant_memberships hat ihn
-- bereits aus Migration 004).
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stations' AND INDEX_NAME = 'uq_station_tenant_id');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE stations ADD UNIQUE KEY uq_station_tenant_id (tenant_id, id)', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;

-- owner_membership_id NULL = Stationsplatz (pflegt die Stationsleitung),
-- gesetzt = eigener Platz dieser Person (Innen-/Aussenpaeppler zuhause).
-- Kein hartes Loeschen: is_active deaktiviert, Historie bleibt stabil.
-- Die CHECK-Bedingung ist das letzte Sicherheitsnetz gegen Ueberbuchung,
-- die eigentliche Pruefung laeuft transaktionssicher in places-lib.php.
CREATE TABLE IF NOT EXISTS places (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL,
  station_id BIGINT UNSIGNED NOT NULL,
  owner_membership_id BIGINT UNSIGNED NULL,
  created_by_membership_id BIGINT UNSIGNED NULL,
  name VARCHAR(160) NOT NULL,
  location_kind VARCHAR(10) NOT NULL,
  notes TEXT NULL,
  capacity INT UNSIGNED NOT NULL DEFAULT 1,
  occupied_count INT UNSIGNED NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_place_tenant_id (tenant_id, id),
  KEY idx_place_tenant_owner (tenant_id, owner_membership_id, is_active),
  KEY idx_place_tenant_station (tenant_id, station_id, is_active),
  CONSTRAINT fk_place_station_tenant FOREIGN KEY (tenant_id, station_id)
    REFERENCES stations(tenant_id, id),
  CONSTRAINT fk_place_owner_tenant FOREIGN KEY (tenant_id, owner_membership_id)
    REFERENCES tenant_memberships(tenant_id, id),
  CONSTRAINT fk_place_creator_tenant FOREIGN KEY (tenant_id, created_by_membership_id)
    REFERENCES tenant_memberships(tenant_id, id),
  CONSTRAINT chk_place_location CHECK (location_kind IN ('innen', 'aussen')),
  CONSTRAINT chk_place_capacity CHECK (capacity BETWEEN 1 AND 1000),
  CONSTRAINT chk_place_occupied CHECK (occupied_count <= capacity)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Ein Platz kann mehrere Zwecke erfuellen (z. B. Gehege und
-- Winterschlafplatz). tenant_id steht bewusst in der Tabelle: Der
-- zusammengesetzte Fremdschluessel erzwingt denselben Verein.
CREATE TABLE IF NOT EXISTS place_purposes (
  tenant_id BIGINT UNSIGNED NOT NULL,
  place_id BIGINT UNSIGNED NOT NULL,
  purpose VARCHAR(32) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (place_id, purpose),
  KEY idx_place_purpose_tenant (tenant_id, purpose),
  CONSTRAINT fk_place_purpose_place_tenant FOREIGN KEY (tenant_id, place_id)
    REFERENCES places(tenant_id, id) ON DELETE CASCADE,
  CONSTRAINT chk_place_purpose CHECK (purpose IN (
    'box', 'gehege', 'raum', 'intensiv',
    'aussengehege', 'winterschlaf', 'auswilderung'
  ))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
