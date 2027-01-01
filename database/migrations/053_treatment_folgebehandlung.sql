-- Folgebehandlung als neutraler Default der Behandlungsliste
-- (Issue #252) fuer bestehende Vereine; neue Vereine erhalten
-- denselben Wert ueber HOGCARE_CLINICAL_DEFAULTS. Additiv und
-- idempotent fuer die gemeinsame Test-DB, rueckwaertskompatibel:
-- alter Code zeigt den Listeneintrag nur als Auswahl an.
INSERT INTO clinical_list_items (tenant_id, list_key, code, label, sort_order)
SELECT id, 'treatment', 'folgebehandlung', 'Folgebehandlung', 20
FROM tenants
ON DUPLICATE KEY UPDATE label = label;
-- Sonstige bleibt letzter Eintrag.
UPDATE clinical_list_items
SET sort_order = 30
WHERE list_key = 'treatment' AND code = 'sonstige' AND sort_order = 20;
