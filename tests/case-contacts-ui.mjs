import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const editor = readFileSync('src/features/cases/ContactEditor.tsx', 'utf8');
const app = readFileSync('src/App.tsx', 'utf8');
const styles = readFileSync('src/features/cases/cases.css', 'utf8');
const globalStyles = readFileSync('src/styles.css', 'utf8');

assert.match(editor, /role="dialog" aria-modal="true"/);
assert.match(editor, /event\.key === 'Escape'/);
assert.match(editor, /Alle Angaben sind freiwillig/);
assert.match(editor, /Bitte geben Sie eine gültige E-Mail-Adresse ein/);
for (const field of ['name', 'street', 'postalCode', 'city', 'phone', 'mobile', 'email', 'relationship', 'note']) {
  assert.match(editor, new RegExp(`key: '${field}'|draft\\.${field}`), `${field} field`);
}
// Keine doppelte Kontaktperson unten in der Aufnahme: oben stehen
// Kontakt + Ueberbringer, die separate Kontaktperson bleibt nur in
// der Fallakte (Bestandsdaten weiter pflegbar).
assert.doesNotMatch(app, /Kontaktperson hinzufügen|Kontaktperson vorgemerkt|Keine Kontaktperson angegeben/);
// Kontakt/Ueberbringer (#159): Overlay wie Kontaktperson statt
// Freitext, Zusammenfassung mit Bearbeiten/Entfernen, Titel je Rolle.
assert.match(app, /Kontakt hinzufügen/);
assert.match(app, /Überbringer hinzufügen/);
assert.match(app, /Kontakt \(soweit bekannt\)/);
assert.match(app, /Überbringer \(falls abweichend\)/);
assert.match(app, /finderContactDetails: finderContact \|\| undefined/);
assert.match(app, /deliveredByDetails: deliveredBy \|\| undefined/);
assert.doesNotMatch(app, /fields\.finderContact|fields\.deliveredBy/);
// Feldfehler beider Overlays bleiben erhalten (je Ziel gespeichert,
// an beiden Zusammenfassungen sichtbar), nicht nur das erste Overlay.
assert.match(app, /contactErrorsByTarget/);
assert.match(app, /errorsByTarget\[target\] = personErrors/);
assert.match(app, /personFieldErrors\('finderContactDetails\.'\)/);
assert.match(app, /personFieldErrors\('deliveredByDetails\.'\)/);
assert.doesNotMatch(app, /setContactErrors\(personErrors\)/);
assert.match(editor, /label = 'Kontaktperson'/);
assert.match(editor, /\$\{label\} hinzufügen/);
// case-contacts.php nur noch Fallakte (MasterData), nicht Aufnahme.
assert.doesNotMatch(app, /case-contacts\.php/);
assert.match(styles, /\.cases-contact-overlay\{[^}]*place-items:center/);
assert.match(styles, /@media\(max-width:640px\)[\s\S]*?\.cases-contact-overlay\{align-items:end/);
assert.match(styles, /\.cases-contact-dialog\{[^}]*max-height:min\(88vh,760px\)/);
assert.doesNotMatch(globalStyles, /\.cases-contact-|\.contact-overlay/);
assert.match(editor,/Bekannten Kontakt suchen und auswählen oder direkt neu anlegen/);
assert.match(editor,/Neuen Kontakt anlegen/);
// Neuanlage oben mit Person-Plus-Icon vor Suche/Liste, nicht erst darunter.
assert.ok(editor.indexOf('label="Neuen Kontakt anlegen"') < editor.indexOf('Suche (Name, Telefon'), 'Neuanlage vor Suche');
assert.ok(editor.indexOf('label="Neuen Kontakt anlegen"') < editor.indexOf('cases-known-contacts'), 'Neuanlage vor Liste');
// Button-Darstellung (#180) gilt auch im Kontakt-Dialog: Modus wird
// durchgereicht, alle Buttons inkl. Speichern ohne alwaysText:
// Nur Symbol zeigt Speichern und Abbrechen nur als Symbol.
assert.match(editor,/icon="person-plus" label="Neuen Kontakt anlegen" mode=\{buttonDisplayMode\}/);
assert.doesNotMatch(editor,/label="Neuen Kontakt anlegen" alwaysText/);
assert.match(editor,/icon="check" visibleLabel="Auswählen" mode=\{buttonDisplayMode\}/);
assert.match(editor,/icon="save" mode=\{buttonDisplayMode\}/);
assert.doesNotMatch(editor,/icon="save" alwaysText/);
assert.match(editor,/icon="close" label="Abbrechen" mode=\{buttonDisplayMode\}/);
// Abbrechen leicht rot abgesetzt (Such- und Formularansicht),
// Bedeutung weiter ueber Icon+Label, nicht nur Farbe.
assert.equal((editor.match(/cases-contact-cancel/g) || []).length, 2);
assert.match(styles,/\.cases-contact-actions \.cases-contact-cancel\{background:#fdecec;color:#8f1d1d;border:1px solid #e0a0a0\}/);
assert.match(app,/buttonDisplayMode=\{buttonDisplayMode\}/);
assert.match(styles,/\.cases-contact-create\.icon-button--icon\{width:48px/);
// Kein Zurueck-zur-Suche-Button im Neuanlage-Formular; Aktionszeile
// kompakt in einer Reihe, Nur-Symbol quadratisch, kein Vollbreiten-
// Stapel auf dem Handy.
assert.doesNotMatch(editor,/Zur Suche/);
assert.doesNotMatch(editor,/icon="search"/);
assert.match(styles,/\.cases-contact-actions \.icon-button--icon\{width:48px;height:48px/);
assert.doesNotMatch(styles,/\.cases-contact-form \.cases-contact-actions\{display:grid/);
assert.match(styles,/\.cases-contact-form \.cases-contact-actions button\[type=submit\]:not\(\.icon-button--icon\)\{flex:1 1 auto\}/);
// Aktionszeilen im Dialog rechtsbuendig.
assert.match(styles,/\.cases-contact-dialog \.cases-contact-actions\{justify-content:flex-end;margin-top:12px;padding:10px/);
assert.match(styles,/\.cases-contact-create\{[^}]*width:100%[^}]*min-height:48px/);
// Suchansicht mit Grid-Abstand, damit der Fokus-Ring des Suchfelds
// die Kontaktkarte darunter nicht ueberlagert.
assert.match(editor,/cases-contact-form cases-contact-search/);
assert.match(styles,/\.cases-contact-search\{display:grid;gap:14px\}/);
assert.match(editor,/Möglicher vorhandener Kontakt/);
assert.match(editor,/known-contacts\.php/);
console.log('case contact UI ok');

assert.match(styles,/\.cases-known-contacts button\{[^}]*white-space:nowrap/);
assert.match(editor,/Ohne Namen'\}<\/strong>\{\[contact\.city[^}]*' · '/);

assert.match(editor,/searchSeq\.current\+\+; setResults\(\[\]\); setQuery/);
assert.match(editor,/return \(\) => \{ window\.clearTimeout\(timer\); searchSeq\.current\+\+; \}/);
assert.match(editor,/data\.fields/);
assert.match(editor,/key\.startsWith\('contact\.'\)/);
assert.match(editor,/setErrors\(fieldErrors\)/);

assert.match(editor,/caseId/);
assert.match(editor,/caseId=\$\{caseId\}/);
const master=readFileSync('src/features/cases/CaseMasterDataSection.tsx','utf8');
assert.match(master,/ContactEditor/);
assert.match(master,/caseId=\{caseId\}/);
assert.match(master,/Kontaktperson hinzufügen/);
assert.match(master,/case-contacts\.php/);
// Finder aus Kontakt: Kontaktname fuellt das Finder-Pflichtfeld,
// Suche/Neuanlage mit getipptem Findername vorbelegt.
assert.match(app,/finderName: value\.name\.trim\(\)/);
assert.match(app,/initialQuery=\{editorTarget === 'finderContact' \? fields\.finderName : ''\}/);
assert.match(editor,/initialQuery/);
// Buttons Modi (#180): Aufnahme- und Fallakte-Kontaktbuttons als
// IconButton mit Modus statt reiner Text-Buttons.
assert.match(app,/icon=\{finderContact \? 'edit' : 'person-plus'\}[\s\S]*?mode=\{buttonDisplayMode\}/);
assert.match(app,/icon="trash" className="ghost"\s+label="Kontakt entfernen"[\s\S]*?mode=\{buttonDisplayMode\}/);
assert.match(master,/icon=\{contactPerson \? 'edit' : 'person-plus'\}[\s\S]*?mode=\{buttonDisplayMode\}/);

// CSRF-403 ist kein Paeppler-Fallback: Token-Refresh + Retry, danach
// sichtbarer Fehler; nur echter Rechte-403 darf Snapshot sein.
assert.match(editor,/data\.code === 'csrf_invalid'/);
assert.match(editor,/fetch\('api\/me\.php'\)/);
assert.match(editor,/onCsrfToken\?\.\(fresh\.csrfToken\)/);
assert.match(editor,/response = await request\(fresh\.csrfToken\)/);
assert.match(editor,/Die Sitzung muss erneut angemeldet werden/);
const csrfGuard = editor.indexOf("data.code === 'csrf_invalid'", editor.indexOf('Echter Rechte-403') - 2000);
assert.ok(editor.indexOf('csrf_invalid') < editor.indexOf('Echter Rechte-403'), 'csrf vor fallback geprueft');
assert.match(app,/onCsrfToken=\{onCsrfToken\}/);
assert.match(master,/onCsrfToken=\{onCsrfToken\}/);
