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
const casesCss = readFileSync('src/features/cases/cases.css', 'utf8');

assert.match(ui, /label="Foto oder Dokument hochladen" visibleLabel="Hochladen"/);
assert.match(ui, /<FormSheet open/);
assert.match(ui, /accept="image\/jpeg,image\/png,image\/webp,application\/pdf/);
assert.match(ui, /'Idempotency-Key': pendingKey\.current/);
assert.match(ui, /body\.code === 'csrf_invalid'/);
assert.match(ui, /loading="lazy"/);
assert.match(ui, /Herunterladen/);
// Kein sichtbarer Dateiname, nur Typ und Groesse.
assert.match(ui, /attachmentTypeLabel\(attachment\.mimeType\)\} · \{formatSize\(attachment\.sizeBytes\)/);
assert.doesNotMatch(ui, /\{attachment\.originalName\} ·/);
assert.match(ui, /case 'image\/jpeg': return 'JPG'/);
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
assert.match(lib, /\$segment === '\.\.'/);
assert.match(lib, /hogcare\.test\/hogcare-storage/);
assert.match(lib, /hogcare\/hogcare-storage/);
assert.doesNotMatch(lib, /hogcare_attachment_fallback_path/);
assert.match(lib, /\$segment === '\.' \|\| \$segment === '\.\.'/);
assert.match(lib, /preg_match\('\/\^%PDF-/);
assert.match(lib, /hogcare_attachment_move_cleaned/);
assert.match(lib, /IMG_FLIP_VERTICAL/);
assert.match(lib, /hogcare_attachment_idempotent_existing/);
assert.match(lib, /uq_attachment_tenant_idempotency/);
console.log('case attachments ui tests ok');

// Bilder an Meldung/Behandlung (Migration 048): Auswahl in den
// Formularen, Miniaturen am Eintrag, Teilfehler ohne Duplikat.
const alertsUi = readFileSync('src/features/alerts/CaseAlerts.tsx', 'utf8');
const clinicalUi = readFileSync('src/features/cases/ClinicalCases.tsx', 'utf8');
assert.match(ui, /export function ImagePicker/);
assert.match(ui, /multiple/);
assert.match(ui, /export async function uploadLinkedImages/);
assert.match(ui, /onUploaded/);
assert.match(ui, /export function LinkedAttachments/);
assert.match(ui, /attachments-thumbs/);
assert.match(ui, /Bild hinzufügen/);
assert.match(alertsUi, /<ImagePicker images=\{images\}/);
assert.match(alertsUi, /link: \{ alertId \}/);
assert.match(alertsUi, /Die Meldung ist gespeichert, aber nicht alle/);
assert.match(alertsUi, /Bilder erneut hochladen/);
assert.match(alertsUi, /<LinkedAttachments/);
assert.match(clinicalUi, /<ImagePicker images=\{images\}/);
assert.match(clinicalUi, /link: \{ clinicalEntryId: entryId \}/);
assert.match(clinicalUi, /Der Eintrag ist gespeichert, aber nicht alle/);
assert.doesNotMatch(clinicalUi, /entryType === 'treatment' && <div/);
assert.doesNotMatch(clinicalUi, /entryType !== 'treatment'/);
assert.match(clinicalUi, /<LinkedAttachments/);
assert.match(lib, /hogcare_attachment_link_target/);
assert.match(lib, /hogcare_attachment_is_staff/);
assert.match(lib, /MAX_PER_LINK/);

// Copilot-Re-Review: Batch statt N+1, Melder-Upload-Ausnahme,
// Storage wie FeWo im Document Root, relativ erlaubt.
assert.match(ui, /export function loadLinkedAttachments/);
assert.match(ui, /batch=\$\{batch\}/);
assert.doesNotMatch(ui, /linkQuery/);
assert.match(lib, /hogcare_attachments_linked_batch/);
assert.match(lib, /hogcare_attachment_upload_access/);
assert.match(lib, /pr-\\d\+/);
assert.match(endpoint, /batchLinks/);

// Beobachtung + alle klinischen Arten + Aufnahmefotos
// (Migration 049): Picker in Verlauf/Aufnahme, Miniaturen an der
// Beobachtung, Teilfehler ohne Duplikat, Kategorie Eingang.
const historyUi = readFileSync('src/features/history/HistoryView.tsx', 'utf8');
const appUi = readFileSync('src/App.tsx', 'utf8');
assert.match(ui, /historyEntryId/);
assert.match(ui, /'beobachtung'/);
assert.match(ui, /attachment\.originLabel/);
assert.match(historyUi, /<ImagePicker images=\{images\}/);
assert.match(historyUi, /link: \{ historyEntryId: entryId \}/);
assert.match(historyUi, /link=\{\{ historyEntryId: entry\.id \}\}/);
assert.match(historyUi, /Die Beobachtung ist gespeichert, aber nicht alle/);
assert.match(historyUi, /Bilder erneut hochladen/);
assert.match(appUi, /label="Fotos"/);
assert.match(appUi, /uploadIntakePhotos/);
assert.match(appUi, /link: \{\}/);
assert.match(appUi, /Fotos erneut hochladen/);
assert.match(endpoint, /historyEntryId/);
assert.match(lib, /case_history_entries/);
assert.doesNotMatch(lib, /entry_type.*!== 'treatment'/);

// Kamera oder Datei an ALLEN Bildstellen (Nutzerfund 01.01.2027):
// Ein reines Bild-Input oeffnet auf Android direkt die Fotos, die
// Kamera ist unerreichbar. Gemeinsamer Picker (Meldung, klinische
// Eintraege, Beobachtung, Aufnahme, nachtraeglich) und Anhaenge-Tab
// bieten deshalb zwei Wege: Foto aufnehmen (capture, je ein Foto)
// und Dateien auswaehlen (multiple, haengt an statt zu ersetzen).
assert.equal((ui.match(/capture="environment"/g) ?? []).length, 2,
  'Kamera-Input im Picker und im Anhaenge-Tab');
// Kurze Labels, damit Foto/Datei mobil nebeneinander passen
// (Nutzerfund 01.01.2027); volle Bezeichnung bleibt im aria-label.
assert.equal((ui.match(/visibleLabel="Foto"/g) ?? []).length, 2);
assert.equal((ui.match(/visibleLabel="Datei"/g) ?? []).length, 2);
assert.doesNotMatch(ui, /visibleLabel="Foto aufnehmen"/);
assert.doesNotMatch(ui, /visibleLabel="Dateien? auswählen"/);
assert.match(css, /\.attachments-picker-actions \{[^}]*flex-wrap: nowrap/);
assert.match(css,
  /\.attachments-picker \.attachments-picker-actions button \{[^}]*flex: 1 1 0/);
assert.match(ui, /icon="camera"/);
assert.match(ui, /onChange\(\[\.\.\.images, \.\.\.pendingImages\(files\)\]\)/,
  'Kamera- und Dateiauswahl haengen an die Auswahl an');
assert.match(ui, /images\.length >= MAX_LINKED_IMAGES/);
assert.match(css, /\.attachments-picker-actions/);
assert.match(css, /\.attachments-file-input \{ display: none; \}/);
assert.match(css,
  /\.attachments-linked-actions button \{[^}]*flex: 1 1 0/,
  'Bild hinzufuegen gleich breit wie andere Aktionen');
// Button-Darstellungsmodus erreicht jeden Picker.
for (const [name, source] of [['alerts', alertsUi], ['clinical', clinicalUi],
  ['history', historyUi], ['intake', appUi]]) {
  assert.match(source, /<ImagePicker[\s\S]{0,220}?buttonDisplayMode=/,
    `Button-Modus am Picker: ${name}`);
}
assert.match(ui, /<ImagePicker[\s\S]{0,220}?buttonDisplayMode=\{buttonDisplayMode\}/,
  'Button-Modus am Picker: nachtraeglich hinzufuegen');
assert.match(ui, /von \{MAX_LINKED_IMAGES\} Bildern ausgewählt/);

// Tagesliste Nur-Symbole (Nutzerfund 01.01.2027): „Bild
// hinzufügen“ ist auch im Nur-Symbol-Modus volle Zeile wie die
// Nachbar-Aktionen der Meldungskarte, nicht kompakt 48px.
assert.doesNotMatch(css,
  /\.attachments-linked-actions \.icon-button--icon/,
  'Bild hinzufuegen auch nur Symbol volle Breite');
// Hochladen und Abbrechen folgen beide demselben Button-Modus
// (Nutzerfund 01.01.2027), in beiden Anhaenge-Formularen
// (nachtraeglich hinzufuegen und Anhaenge-Tab) und im
// Loesch-Bestaetigungsdialog.
assert.equal((ui.match(
  /<IconButton icon="close" label="Abbrechen" mode=\{buttonDisplayMode\}/g)
  ?? []).length, 3, 'Abbrechen folgt Button-Modus wie Hochladen');
assert.doesNotMatch(ui, />Abbrechen<\/button>/,
  'kein Abbrechen-Button ohne Button-Modus');
// Desktop Meldungskarte (Nutzerfund 01.01.2027): alle Buttons
// inkl. „Bild hinzufügen“ in einer Zeile, einheitlich im
// Button-Modus (kein alwaysText); mobil bleibt die volle Zeile
// wie bei den Nachbar-Aktionen.
const alertsCss = readFileSync('src/features/alerts/alerts.css', 'utf8');
assert.ok(
  alertsUi.indexOf('<LinkedAttachments')
    < alertsUi.indexOf('<div className="alerts-card-actions">'),
  'Bildvorschau vor den Karten-Aktionen (#267)');
for (const label of ['Bearbeiten', 'Entscheiden', 'Meldung zurückziehen']) {
  assert.doesNotMatch(alertsUi,
    new RegExp(`visibleLabel="${label}" alwaysText`),
    `${label} folgt Button-Modus`);
}
assert.match(alertsCss,
  /\.alerts-card-actions\{display:flex;flex-wrap:wrap;[^}]*justify-content:flex-end/);
assert.match(alertsCss,
  /\.alerts-card-actions \.alerts-actions\{flex-wrap:nowrap/);
assert.doesNotMatch(alertsCss, /alerts-card-actions \.attachments-/);
assert.match(css,
  /@media \(min-width: 641px\) \{\s*\.alerts-item \.attachments-linked-actions button,\s*\.clinical-entry \.attachments-linked-actions button \{[^}]*flex: none/,
  'Desktop: Bild hinzufuegen normal breit');
// Behandlung Desktop (Nutzerfund 01.01.2027):
// Korrigieren/Stornieren/Bild hinzufuegen in einer Zeile,
// einheitlich im Button-Modus; Bildauswahl beim Anlegen im
// Formular.
assert.match(clinicalUi,
  /<IconButton icon="edit" label="Korrigieren" mode=\{buttonDisplayMode\}/);
assert.match(clinicalUi,
  /<IconButton icon="void" label="Stornieren" mode=\{buttonDisplayMode\}/);
assert.match(css,
  /\.clinical-entry \.attachments-linked,\s*\.clinical-entry \.attachments-linked-actions \{ display: contents; \}/);
assert.match(clinicalUi, /<ImagePicker images=\{images\}/,
  'Bildauswahl beim Anlegen im Eintragsformular');
// Aktenfoto im Kreis (Nutzerfund 01.01.2027): Fallliste-Karten
// wie Tagesliste-Karten, Fallakte-Kopf; Batch statt N+1,
// Initiale als ehrlicher Fallback ohne Foto.
assert.match(ui, /export function CasePhoto/);
assert.match(ui, /cover=\$\{cover\}/);
assert.match(css, /\.case-photo \{[^}]*border-radius: 50%/);
assert.match(css, /\.case-photo img \{[^}]*object-fit: cover/);
const casesUi = readFileSync('src/features/cases/CasesView.tsx', 'utf8');
const tasksUi = readFileSync('src/features/tasks/TaskList.tsx', 'utf8');
assert.match(casesUi, /<CasePhoto tenantId=\{tenant\.id\} caseId=\{item\.id\}/,
  'Aktenfoto in Fallliste-Karte');
assert.match(casesUi, /<CasePhoto tenantId=\{tenant\.id\} caseId=\{detail\.id\}/,
  'Aktenfoto im Fallakte-Kopf');
assert.match(tasksUi, /<CasePhoto tenantId=\{tenantId\} caseId=\{group\[0\]\.caseId\}/,
  'Aktenfoto in Tagesliste-Karte');

// Alle Anhaenge + Filter + Stern (Nutzerfund 01.01.2027):
// Typ Foto/Dokument, Herkunft allgemein/Meldung/Behandlung/
// Beobachtung, Kategorie; Stern macht Bild zum Aktenfoto.
assert.match(ui, /export function filterAttachments/);
assert.match(ui, /Anhänge nach Typ filtern/);
assert.match(ui, /Anhänge nach Herkunft filtern/);
assert.match(ui, /Anhänge nach Kategorie filtern/);
assert.match(ui, /Allgemeiner Anhang/);
assert.match(ui, /Behandlung \/ klinischer Eintrag/);
assert.match(ui, /Keine Anhänge für diesen Filter/);
assert.match(ui, /icon="star"/);
assert.match(ui, /aria-pressed=\{attachment\.isCasePhoto\}/);
assert.match(ui, /Als Aktenfoto markieren/);
assert.match(ui, /action', 'setCover'/);
assert.match(ui, /hogcare-cover-changed/);
assert.match(css, /\.attachments-filters/);
assert.match(css, /\.attachments-star--active/);
// Stern immer nur Symbol, aktiv gelb gefuellt, kein sichtbarer
// "Aktenfoto"-Text (Nutzerfund 01.01.2027); aria-label bleibt.
assert.match(ui, /icon="star"[\s\S]*?mode="icon"/,
  'Stern-Button immer Nur-Symbol');
assert.doesNotMatch(ui, /visibleLabel=\{attachment\.isCasePhoto/,
  'kein sichtbarer Aktenfoto-Text am Stern');
assert.doesNotMatch(ui, /★ Aktenfoto/,
  'kein Aktenfoto-Text-Badge');
assert.match(css, /\.attachments-star--active \.icon-button-icon \{[^}]*fill: #facc15/,
  'aktiver Stern gelb gefuellt');
// Kein Stern-Badge in den Metadaten, der Stern auf dem Button
// reicht; Ansehen/Herunterladen als Buttons statt Textlinks
// (Nutzerfund 01.01.2027).
assert.doesNotMatch(ui, /attachments-cover-badge/,
  'kein Stern-Badge in den Metadaten');
assert.doesNotMatch(css, /\.attachments-cover-badge/,
  'kein Badge-CSS mehr');
assert.match(ui, /function AttachmentActionLink/);
assert.match(ui, /<IconButton icon="observation"[\s\S]*?visibleLabel="Ansehen"/,
  'Ansehen (Bild) mit Icon als Button, Großansicht in der App');
assert.match(ui, /<AttachmentActionLink icon="open"[\s\S]*?visibleLabel="Öffnen"/,
  'Öffnen (Nicht-Bild) mit Icon als Button');
assert.match(ui, /<AttachmentActionLink icon="download"/,
  'Herunterladen mit Icon als Button');
assert.match(ui, /visibleLabel="Herunterladen" mode=\{buttonDisplayMode\}/,
  'Herunterladen folgt der Button-Darstellung');
assert.doesNotMatch(ui, /className="ghost attachments-download"/,
  'keine blossen Textlinks mehr');
assert.match(css, /\.attachments-action-link \{[^}]*border: 1px solid/,
  'Button-Link mit Rahmen wie button.ghost');
assert.match(css, /\.attachments-action-link:focus-visible/,
  'sichtbarer Fokus am Button-Link');
// Loeschen (Nutzerfund 01.01.2027): roter Muelleimer neben
// Herunterladen, immer nur Symbol, nur mit canDelete, erst nach
// Bestaetigung im Dialog (endgueltig, Abbrechen leicht rot).
assert.match(ui, /icon="trash"[\s\S]*?mode="icon"[\s\S]*?attachments-delete/,
  'roter Muelleimer immer Nur-Symbol');
assert.match(ui, /attachment\.canDelete/);
assert.match(ui, /Anhang löschen\?/);
assert.match(ui, /endgültig gelöscht/);
assert.match(ui, /action', 'delete'/);
assert.match(ui, /Anhang endgültig löschen/);
assert.match(css, /\.attachments-delete \{[^}]*color: #8f1d1d/,
  'Muelleimer rot');
assert.match(css, /\.attachments-delete-confirm \{[^}]*background: #8f1d1d/,
  'Loeschen-Bestaetigung rot gefuellt');
assert.match(lib, /hogcare_attachments_delete/);
assert.match(endpoint, /'delete'/);
assert.match(lib, /hogcare_attachments_set_cover/);
assert.match(lib, /is_case_photo = 1/);
assert.match(endpoint, /setCover/);
const migration050 = readFileSync(
  'database/migrations/050_attachment_case_photo.sql', 'utf8');
assert.match(migration050, /is_case_photo/);
assert.match(migration050, /chk_attachment_case_photo/);

assert.match(ui, /case-photo-hedgehog">🦔/);
assert.doesNotMatch(ui, /case-photo-initial/);

assert.match(ui, /Fallakte \$\{label\} öffnen/);
assert.match(casesUi, /onClick=\{\(\) => \{ setError\(''\); onOpenCase\(item\.id\); \}\}/);
assert.match(tasksUi, /onOpenCase\(group\[0\]\.caseId\)/);
assert.match(css, /\.case-photo-button/);

// Aktennummer ist der Titel, Igelname steht darunter
// (Nutzerfund 01.01.2027), in Fallliste und Fallakte-Kopf.
assert.match(casesUi, /<strong>\{item\.caseNumber\}<\/strong>/);
assert.match(casesUi, /cases-animal-name">\{item\.animalName\}/);
assert.match(casesUi, /<strong>\{detail\.caseNumber\}<\/strong>/);
assert.match(casesUi, /cases-animal-name">\{detail\.animalName\}/);
assert.doesNotMatch(casesUi, /<strong>\{item\.animalName/);
assert.match(casesCss, /\.cases-list li\{display:grid;grid-template-columns:auto minmax\(0,1fr\)/);
assert.match(casesCss, /\.cases-list li>\.icon-button\{grid-column:1\/-1;width:100%\}/);
assert.doesNotMatch(casesCss, /\.cases-list li>button\{width:100%\}/);

// Bild hinzufügen/entfernen gehört unter Bearbeiten der
// Auffälligkeit (Nutzerfund 01.01.2027): Karte nur Miniaturen.
assert.match(ui, /export function LinkedImagesEditor/);
assert.match(ui, /Wirklich entfernen/);
// Entfernen als X oben rechts auf dem Bild statt Button darunter
// (Nutzerfund 01.01.2027): Symbol-Button mit aria-label. Die
// Rueckfrage steht als lesbare Zeile unter der Bilderliste, nicht
// als Overlay auf dem Bild (Nutzerfund 01.01.2027: schwer lesbar).
assert.match(ui, /icon="close" mode="icon"[\s\S]*?label=\{`Bild entfernen:/);
assert.match(ui, /className="attachments-editor-remove"/);
assert.doesNotMatch(ui, /visibleLabel="Entfernen" mode=\{buttonDisplayMode\}/);
assert.match(css, /\.attachments-editor-thumb \{ position: relative/);
assert.match(css, /\.attachments-editor-thumb \.attachments-editor-remove \{[\s\S]*?position: absolute; top: 4px; right: 4px;/);
assert.doesNotMatch(css, /\.attachments-editor-confirm \{/);
assert.match(ui, /attachments-editor-confirm-bar[\s\S]*?Bild wirklich entfernen\?/);
assert.match(ui, /attachments-editor-confirm-bar[\s\S]*?visibleLabel="Wirklich entfernen"[\s\S]*?visibleLabel="Abbrechen"/);
assert.match(ui, /attachment\.canDelete/);
assert.match(alertsUi, /<LinkedImagesEditor/);
assert.match(alertsUi, /canAdd=\{false\}/);
assert.match(alertsUi, /<LinkedAttachments[\s\S]*?canAdd=\{false\}/);

// Nach Bild loeschen/hinzufuegen im Bearbeiten muss die
// Uebersichtskarte ohne Seiten-Reload aktualisieren
// (Nutzerfund 01.01.2027: erst Reload raeumte das Bild weg).
assert.match(ui, /hogcare-linked-attachments-changed/);
assert.match(ui, /addEventListener\('hogcare-linked-attachments-changed'/);
assert.match(ui, /notifyLinkedAttachmentsChanged\(tenantId, link\)/);

// Bild-Bearbeiten-Fix: ausgewaehlte, nicht hochgeladene Bilder
// sind Entwurf des Bearbeiten-Formulars (Dirty-Rueckfrage),
// laufende Bildoperationen sperren Speichern/Schliessen, ein
// fehlgeschlagener Reload nach erfolgreichem Upload/Entfernen
// darf den Erfolg nicht als Fehler ausgeben, Teilfehler zeigen
// hochgeladene Bilder sofort statt erst nach Reload.
assert.match(ui, /onStateChange\?: \(state: \{ busy: boolean; dirty: boolean \}\)/);
assert.match(ui, /onStateChange\?\.\(\{ busy, dirty: images\.length > 0 \}\)/);
assert.match(alertsUi, /onStateChange=\{onImagesStateChange\}/);
assert.match(alertsUi, /decisionRequested !== alert\.decisionRequested \|\| imagesDirty/);
assert.match(alertsUi, /busy=\{saving \|\| imagesBusy\}/);
assert.match(alertsUi, /disabled=\{saving \|\| stale \|\| imagesBusy\} label="Änderungen speichern"/);
assert.match(ui, /refreshAfterChange\('Bilder wurden hochgeladen\.'\)/);
assert.match(ui, /refreshAfterChange\('Bild wurde entfernt\.'\)/);
assert.match(ui, /Die Bilderliste konnte nicht /);
assert.match(ui, /previous\.filter\(item => item\.id !== attachment\.id\)/);
assert.match(ui, /if \(uploadedCount > 0\) \{\s*notifyLinkedAttachmentsChanged\(tenantId, link, origin\);/);
assert.match(ui, /detail\?\.origin === origin/);

// Testfunde #267: Großansicht in der App statt rohem Tab,
// Ladezustand im Bearbeiten-Dialog, Vorschau vor den Aktionen
// und nicht quadratisch beschnitten.
assert.match(ui, /export function ImageLightbox/);
assert.match(ui, /role="dialog"/);
assert.match(ui, /Großansicht schließen/);
assert.doesNotMatch(ui, /target="_blank"/);
assert.match(ui, /Bilder werden geladen …/);
assert.match(css, /\.attachments-thumbs img \{[^}]*width: 128px; height: 96px; object-fit: contain/);
assert.match(css, /\.attachments-lightbox-figure img \{[^}]*object-fit: contain/);
assert.ok(alertsUi.indexOf('<LinkedAttachments')
  < alertsUi.indexOf('className="alerts-actions"'),
  'Bildvorschau steht vor den Aktions-Schaltflächen');
// Review #269: verspäteter Alt-Load darf weder Fehler noch
// Ladezustand des jüngeren Loads überschreiben, auch nicht
// über den Event-Listener oder Refresh nach Upload/Entfernen.
assert.match(ui, /current === request\.current\) \{\s*setError\(loadError[\s\S]*?throw loadError;/);
assert.match(ui, /load\(\)\.catch\(\(\) => undefined\);\s*\};\s*window\.addEventListener\('hogcare-linked-attachments-changed'/);
assert.match(ui, /if \(alive\.current && current === request\.current\) \{\s*setLoading\(false\);/);
// Lightbox: Fokus-Falle/-Rückgabe, Escape vor FormSheet,
// Scroll-Lock, Backdrop, Schließen leicht rot im Button-Modus.
assert.match(ui, /closeRef\.current\?\.focus\(\)/);
assert.match(ui, /trigger\?\.focus\?\.\(\)/);
assert.match(ui, /event\.key === 'Escape'[\s\S]*?event\.stopPropagation\(\)/);
assert.match(ui, /event\.key === 'Tab'[\s\S]*?event\.preventDefault\(\)/);
assert.match(ui, /document\.body\.style\.overflow = 'hidden'/);
assert.match(ui, /event\.target === event\.currentTarget/);
assert.match(ui, /visibleLabel="Schließen" mode=\{buttonDisplayMode\} alwaysText[\s\S]*?form-sheet-cancel-action/);
assert.match(css, /\.attachments-lightbox \{[^}]*overflow-y: auto/);
assert.match(css, /\.attachments-lightbox-figure img \{[^}]*max-height: max\(120px, calc\(100dvh - 190px\)\)/);
// Mobilfund #269: Schließen oben rechts mit Safe-Area statt
// unten mittig über Bottom-Navigation/FormSheet-Fußzeile,
// Touch-Ziel >= 44px, Fokus sichtbar, Platz oben reserviert.
assert.match(css, /\.attachments-lightbox \{[^}]*padding: calc\(72px \+ env\(safe-area-inset-top/);
assert.match(css, /\.attachments-lightbox-close \{[^}]*position: fixed;[^}]*top: calc\(12px \+ env\(safe-area-inset-top[^}]*right: calc\(12px \+ env\(safe-area-inset-right[^}]*min-width: 44px; min-height: 44px;/);
assert.match(css, /\.attachments-lightbox-close:focus-visible \{[^}]*outline: 3px solid/);
assert.doesNotMatch(css, /\.attachments-lightbox-close \{ justify-self: center; \}/);
// PDF bleibt Link in neuem Tab, Bilder nicht.
assert.match(ui, /target: '_blank', rel: 'noreferrer'/);
assert.match(ui, /<AttachmentActionLink icon="open"[\s\S]*?href=\{fileUrl\(attachment, true\)\}/);
