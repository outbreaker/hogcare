import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
const sheet = readFileSync('src/FormSheet.tsx', 'utf8');
const css = readFileSync('src/form-sheet.css', 'utf8');
const history = readFileSync('src/features/history/HistoryView.tsx', 'utf8');
const clinical = readFileSync('src/features/cases/ClinicalCases.tsx', 'utf8');
const inventory = readFileSync('docs/formular-inventar.md', 'utf8');
// Overlay PC/Tablet, eigene Seite Smartphone
assert.match(css, /\.form-sheet-overlay\{position:fixed/);
assert.match(css, /@media \(max-width:640px\)[\s\S]*height:100dvh/);
assert.match(css, /\.form-sheet-actions\{position:sticky/);
assert.match(css, /min-height:48px/);
// Fokus, Escape, Rückfrage bei Entwurf, Browser-Zurück
assert.match(sheet, /aria-modal="true"/);
assert.match(sheet, /event\.key === 'Escape'/);
assert.match(sheet, /Ungespeicherte Eingaben|ungespeicherte Eingaben/);
assert.match(sheet, /Weiter bearbeiten/);
assert.match(sheet, /Entwurf verwerfen/);
assert.match(sheet, /pushState/);
assert.match(sheet, /popstate/);
assert.match(sheet, /previouslyFocused\?\.focus\(\)/);
// Verlauf + Klinik umgestellt, Fehler im Formular
assert.match(history, /<FormSheet open/);
assert.match(history, /formError/);
assert.match(history, /dirty=\{JSON\.stringify\(draft\)/);
assert.match(clinical, /<FormSheet open/);
assert.match(clinical, />Neuer Eintrag<\/button>/);
assert.match(clinical, /formError/);
assert.doesNotMatch(clinical, /\{canWrite \? <form/);
// Inventar vollständig
for (const term of ['Verlauf', 'Klinik', 'Medikation', 'Fütterungsplan', 'Zuweisung',
  'Stammdaten', 'Labor', 'Teams', 'Schichten', 'Branding', 'Retention', 'Folgescheiben']) {
  assert.ok(inventory.includes(term), `Inventar fehlt: ${term}`);
}
console.log('form sheet ui tests ok');
