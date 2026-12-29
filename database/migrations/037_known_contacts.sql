-- Bekannte Kontakte (#177): vereinsbezogene schlanke Liste, kein CRM.
-- Fall-Snapshots bleiben in case_contact_details/case_person_details;
-- known_contact_id ist nur Referenz, Aenderungen am bekannten Kontakt
-- veraendern historische Snapshots nicht.
CREATE TABLE IF NOT EXISTS known_contacts (
  tenant_id BIGINT UNSIGNED NOT NULL,
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(190) NULL, street VARCHAR(190) NULL, postal_code VARCHAR(20) NULL,
  city VARCHAR(120) NULL, phone VARCHAR(64) NULL, mobile VARCHAR(64) NULL,
  email VARCHAR(190) NULL, relationship VARCHAR(100) NULL, note TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id), UNIQUE KEY uq_known_contact_tenant_id (tenant_id, id),
  KEY idx_known_contact_tenant_name (tenant_id, name),
  CONSTRAINT fk_known_contact_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
SET @s=(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='case_contact_details' AND COLUMN_NAME='known_contact_id');
SET @q=IF(@s=0,'ALTER TABLE case_contact_details ADD COLUMN known_contact_id BIGINT UNSIGNED NULL, ADD KEY idx_case_contact_known (tenant_id, known_contact_id), ADD CONSTRAINT fk_case_contact_known FOREIGN KEY (tenant_id, known_contact_id) REFERENCES known_contacts(tenant_id,id) ON DELETE RESTRICT','DO 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @s=(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='case_person_details' AND COLUMN_NAME='known_contact_id');
SET @q=IF(@s=0,'ALTER TABLE case_person_details ADD COLUMN known_contact_id BIGINT UNSIGNED NULL, ADD KEY idx_case_person_known (tenant_id, known_contact_id), ADD CONSTRAINT fk_case_person_known FOREIGN KEY (tenant_id, known_contact_id) REFERENCES known_contacts(tenant_id,id) ON DELETE RESTRICT','DO 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
-- Bestand dedupliziert uebernehmen (exakte Feldgleichheit, kein Merge bei Abweichung)
INSERT INTO known_contacts (tenant_id,name,street,postal_code,city,phone,mobile,email,relationship,note)
SELECT DISTINCT tenant_id,name,street,postal_code,city,phone,mobile,email,relationship,note FROM (
 SELECT tenant_id,name,street,postal_code,city,phone,mobile,email,relationship,note FROM case_contact_details
 UNION ALL SELECT tenant_id,name,street,postal_code,city,phone,mobile,email,relationship,note FROM case_person_details) s
WHERE COALESCE(name,street,postal_code,city,phone,mobile,email,relationship,note) IS NOT NULL
AND NOT EXISTS (SELECT 1 FROM known_contacts k WHERE k.tenant_id=s.tenant_id AND k.name<=>s.name AND k.street<=>s.street AND k.postal_code<=>s.postal_code AND k.city<=>s.city AND k.phone<=>s.phone AND k.mobile<=>s.mobile AND k.email<=>s.email AND k.relationship<=>s.relationship AND k.note<=>s.note);
UPDATE case_contact_details c JOIN known_contacts k ON k.tenant_id=c.tenant_id AND k.name<=>c.name AND k.street<=>c.street AND k.postal_code<=>c.postal_code AND k.city<=>c.city AND k.phone<=>c.phone AND k.mobile<=>c.mobile AND k.email<=>c.email AND k.relationship<=>c.relationship AND k.note<=>c.note SET c.known_contact_id=k.id WHERE c.known_contact_id IS NULL;
UPDATE case_person_details c JOIN known_contacts k ON k.tenant_id=c.tenant_id AND k.name<=>c.name AND k.street<=>c.street AND k.postal_code<=>c.postal_code AND k.city<=>c.city AND k.phone<=>c.phone AND k.mobile<=>c.mobile AND k.email<=>c.email AND k.relationship<=>c.relationship AND k.note<=>c.note SET c.known_contact_id=k.id WHERE c.known_contact_id IS NULL;
