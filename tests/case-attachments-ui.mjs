import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

// Anhaenge-Tab (#29): Upload oben als FormSheet, Galerie/Liste,
// Vorschau/Download nur ueber rechtegepruefte API, Button-Modi,
// Abbrechen leicht rot, Aktionen rechtsbuendig.
const ui = readFileSync('src/features/attachments/CaseAttachments.tsx', 'utf8');
const css = readFileSync('src/features/attachments/attachments.css', 'utf8');
const app = readFileSync('src/App.tsx', 'utf8');
const endpoint = readFileSync('public/api/case-attachments.php', 'utf8');
const lib = readFileSync('public/api/case-attachments-lib.php', 'utf8');

assert.match(ui, /label="Foto oder Dokument hochladen" visibleLabel="Hochladen"/);
assert.match(ui, /<FormSheet open/);
assert.match(ui, /accept="image\/jpeg,image\/png,image\/webp,application\/pdf/);
assert.match(ui, /'Idempotency-Key': pendingKey\.current/);
assert.match(ui, /body\.code === 'csrf_invalid'/);
assert.match(ui, /loading="lazy"/);
assert.match(ui, /Herunterladen/);
assert.match(ui, /attachments-cancel/);
assert.match(css, /\.attachments-cancel \{ background: #fbe9e7/);
assert.match(css, /justify-content: flex-end/);
assert.match(css, /@media \(max-width: 640px\)/);
assert.match(app, /renderAttachments=\{\(caseId, closed\)/);
// Keine Direktlinks in den Storage, nur API mit Fallzugriff.
assert.doesNotMatch(ui, /hogcare-storage|storage_key|storageKey/);
assert.match(endpoint, /hogcare_require_csrf/);
assert.match(endpoint, /Content-Security-Policy: default-src 'none'; sandbox/);
assert.match(lib, /HOGCARE_STORAGE_PATH/);
assert.match(lib, /hogcare-storage/);
assert.match(lib, /'dokumente' : 'fotos'/);
assert.match(lib, /random_bytes\(24\)/);
assert.match(lib, /0600/);
assert.match(lib, /hogcare_case_access/);
// Copilot-Funde: Draft-Reset beim Verwerfen, Runtime-Pfadvalidierung,
// Punktsegmente, PDF-Signatur am Anfang, Temp-Datei-Mover,
// EXIF 1-8, Idempotenz-Recheck unter Sperre.
assert.match(ui, /function resetDraft\(\)/);
assert.match(ui, /onClose=\{\(\) => \{ setFormOpen\(false\); resetDraft\(\); \}\}/);
assert.match(ui, /pendingKey\.current = null;/);
assert.match(lib, /in_array\('\.\.', explode\('\/', \$normalized\), true\)/);
assert.match(lib, /\$segment === '\.' \|\| \$segment === '\.\.'/);
assert.match(lib, /preg_match\('\/\^%PDF-/);
assert.match(lib, /hogcare_attachment_move_cleaned/);
assert.match(lib, /IMG_FLIP_VERTICAL/);
assert.match(lib, /hogcare_attachment_idempotent_existing/);
assert.match(lib, /uq_attachment_tenant_idempotency/);
console.log('case attachments ui tests ok');
