import { readFileSync } from 'node:fs';
import assert from 'node:assert/strict';

const view = readFileSync('src/features/admin/RetentionView.tsx', 'utf8')
  .replace(/^\/\/.*$/gm, '');
assert.match(view, /action: 'delete_eligible'/, 'delete action');
assert.match(view, /deletionEnabled/, 'deletionEnabled gate');
assert.match(view, /admin-dialog/, 'in-app modal');
assert.match(view, /cancelButtonRef\.current\?\.focus\(\)/, 'focus cancel');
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
const dialog = view.slice(view.indexOf('admin-retention-dialog-description'));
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
console.log('retention ui tests ok');
