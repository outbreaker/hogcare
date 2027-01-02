import { readFileSync } from 'node:fs';
import assert from 'node:assert/strict';

const view = readFileSync('src/features/admin/RetentionView.tsx', 'utf8')
  .replace(/^\/\/.*$/gm, '');
assert.match(view, /action: 'delete_eligible'/, 'delete action');
assert.match(view, /deletionEnabled/, 'deletionEnabled gate');
// FormSheet (#176 Scheibe 6): Frist-Formular und Loesch-Bestaetigung
// im gemeinsamen Sheet, kein natives dialog/confirm mehr.
assert.match(view, /import FormSheet from '..\/..\/FormSheet'/, 'FormSheet import');
assert.match(view, /buttonDisplayMode\?: ButtonDisplayMode/, 'buttonDisplayMode Prop');
assert.match(view, /icon="edit" mode=\{buttonDisplayMode\}[\s\S]*?label="Frist bearbeiten"/, 'Frist-Ausloeser edit');
assert.match(view, /Frist: <strong>\{data\.retentionYears\} Jahre<\/strong>/, 'Ist-Frist lesend');
assert.match(view, /<FormSheet open title="Frist bearbeiten"/, 'Frist-Sheet');
assert.match(view, /Number\(years\) !== data\.retentionYears/, 'dirty gegen Ist-Frist');
assert.match(view, /if \(data\) setYears\(String\(data\.retentionYears\)\)/, 'Abbrechen verwirft Frist-Entwurf');
assert.match(view, /setEditOpen\(false\);\s+setNotice\('Frist wurde gespeichert\.'\)/, 'Frist-Erfolg schliesst + Notice');
assert.match(view, /title="Personendaten endgültig löschen\?" dirty=\{false\} busy=\{busy\}/, 'Loesch-Sheet dirty false busy');
assert.match(view, /icon="trash" mode=\{buttonDisplayMode\} alwaysText[\s\S]*?visibleLabel="Endgültig löschen"/, 'Primaer trash alwaysText');
assert.match(view, /icon="close"[\s\S]*?className="ghost form-sheet-cancel-action"/, 'Abbrechen leicht rot');
// Eingabefreies Loesch-Sheet: Abbrechen als sichere Standardaktion
// fokussiert; Frist-Eingabe waehrend busy gesperrt.
assert.match(view, /label="Abbrechen" autoFocus disabled=\{busy\}/, 'Abbrechen autoFocus');
assert.match(view, /value=\{years\} disabled=\{busy\}/, 'Frist-Eingabe busy gesperrt');
assert.match(view, /closest\('\.form-sheet'\)[\s\S]*?querySelector.*'\.form-sheet-close'/, 'Abbrechen klickt Sheet-Close');
assert.match(view, /\{formError && <p className="error" role="alert">\{formError\}<\/p>\}/, 'Fehler im Sheet');
assert.match(view, /setDeleteOpen\(false\);\s+setNotice\(retentionDeletionMessage\(d\)\)/, 'Loesch-Erfolg schliesst + Notice');
assert.doesNotMatch(view, /<dialog|showModal|admin-dialog/, 'kein natives dialog');
assert.match(view, /nicht rückgängig/, 'consequence note');
assert.match(view, /nur Zählwerte/, 'audit counts only');
// Loesch-Ergebnis: alle vier Gruppenarten der API im Typ und in der
// Erfolgsmeldung, damit die Aufschluesselung zur Gesamtzahl passt.
assert.match(view, /finderContactGroupCount: number; deliveredByGroupCount: number;/,
  'deletion type person counters');
assert.match(view, /\$\{result\.finderContactGroupCount\} Kontakt/, 'message finder_contact count');
assert.match(view, /\$\{result\.deliveredByGroupCount\} Überbringer/, 'message delivered_by count');
// Dialog darf keine Dry-Run-Zahlen als bestaetigte Menge suggerieren:
// der Server loescht alle beim Lauf loeschfaehigen Gruppen.
const dialog = view.slice(view.indexOf('title="Personendaten endgültig löschen?"'));
assert.match(dialog, /Alle aktuell löschfähigen Personen-Gruppen/, 'dialog general scope');
assert.match(dialog, /Server prüft die\s+Löschfähigkeit beim Lauf erneut/, 'dialog server recheck');
assert.match(dialog, /Anzahl kann sich seit der\s+Vorschau geändert haben/, 'dialog count may differ');
assert.doesNotMatch(dialog, /eligibleGroupCount|eligibleCaseCount/, 'dialog no dry-run counts');
assert.doesNotMatch(view, /(?<![\w.])confirm\s*\(/, 'no native confirm');
// Verwaiste bekannte Kontakte (#177, Copilot #192): Zaehler in der
// Vorschau, Loeschbutton auch ohne Gruppen, Dialog und Meldung
// beruecksichtigen sie.
assert.match(view, /eligibleKnownContactCount/, 'orphan count type');
assert.match(view, /eligibleGroupCount > 0 \|\| eligibleKnown > 0/, 'canDelete includes orphans');
assert.match(view, /verwaiste bekannte Kontakte löschfähig/, 'orphan count shown');
assert.match(dialog, /verwaiste bekannte Kontakte ohne Fall-Referenz/, 'dialog orphan scope');
assert.match(view, /knownContactDeletedCount/, 'deletion orphan count');
assert.match(view, /deletedGroupCount === 0 && known === 0/, 'message empty only without orphans');
const css = readFileSync('src/features/admin/admin.css', 'utf8');
assert.match(css, /admin-retention-actions button\{min-height:44px\}/, 'touch target');
assert.match(view, /icon="trash" mode=\{buttonDisplayMode\} disabled=\{busy\}[\s\S]*?visibleLabel="Personendaten löschen …"/, 'Loesch-Ausloeser IconButton Modus');
assert.doesNotMatch(view, /<button/, 'kein plain button in Retention');
assert.equal((view.match(/if \(busy\) return;/g) ?? []).length, 2, 'Doppel-Submit-Guards Frist+Loeschung');
console.log('retention ui tests ok');
