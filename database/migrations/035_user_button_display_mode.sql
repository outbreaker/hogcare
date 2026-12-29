-- Issue #180: persoenliche Button-Darstellung je Nutzer (nicht je
-- Verein/Mitgliedschaft): 'icon' (Default), 'icon-text' oder 'text'.
-- Additiv, idempotent und rueckwaertskompatibel fuer die gemeinsame
-- Test-DB; bestehende Nutzer erhalten den Default 'icon'.
SET @hogcare_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'button_display_mode');
SET @hogcare_sql = IF(@hogcare_exists = 0, 'ALTER TABLE users ADD COLUMN button_display_mode VARCHAR(16) NOT NULL DEFAULT ''icon''', 'DO 1');
PREPARE hogcare_stmt FROM @hogcare_sql;
EXECUTE hogcare_stmt;
DEALLOCATE PREPARE hogcare_stmt;
