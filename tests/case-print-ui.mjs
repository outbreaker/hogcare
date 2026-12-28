import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createServer } from 'vite';

const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
try {
  const { formatPrintDate } = await server.ssrLoadModule(
    '/src/features/cases/CasesView.tsx');
  // Druckdatum deutsch TT.MM.JJJJ.
  assert.equal(formatPrintDate(new Date(2026, 11, 27)), '27.12.2026');
  assert.equal(formatPrintDate(new Date(2026, 0, 5)), '05.01.2026');
} finally {
  await server.close();
}

const view = readFileSync('src/features/cases/CasesView.tsx', 'utf8');
const css = readFileSync('src/features/cases/cases.css', 'utf8');

// Drucken nur als Schnellaktion der geladenen, bereits sichtbaren
// Akte (kein zweiter Button über dem Titel); kein neuer Datenabruf
// fuer den Druck (Labor nur Sichtbares, nie Finder-PII ueber das
// bestehende DTO hinaus).
assert.match(view, /druck: \{ label: 'Fallakte drucken', icon: 'print',/);
assert.equal((view.match(/Fallakte drucken/g) ?? []).length, 1,
  'nur ein Drucken-Button in der Fallakte');
assert.match(view, /Fallakte drucken/);
assert.match(view, /printWithMode\('cases-printing-file'\)/);
assert.match(view, /printWithMode\('cases-printing-labels'\)/);
assert.doesNotMatch(view, /\.finder\b/);
assert.equal((view.match(/window\.print\(\)/g) ?? []).length, 1,
  'window.print nur zentral in printWithMode');

// Druckkopf nur im Druck: Fallnummer, Station, Druckdatum.
assert.match(view, /cases-print-header/);
assert.match(view, /Fallakte \{detail\.caseNumber\}/);
assert.match(view, /Station: \$\{detail\.stationName\}/);
assert.match(view, /Druckdatum: \{formatPrintDate\(\)\}/);
assert.match(css, /\.cases-print-header\{display:none}/);

// Etiketten nur im Etiketten-Modus, Akte sonst (auch Strg+P).
assert.match(css, /body\.cases-printing-labels \.shell:has\(\.cases-label-preview\)/);
assert.doesNotMatch(css, /^\s*\.shell:has\(\.cases-label-preview\)\{/m,
  'Etiketten-Print nicht mehr unscoped');

// Root-Check nur auf sichtbarem CasesView-Wrapper: waehrend der
// Fallaufnahme bleibt die Akte in einem hidden-Wrapper im DOM
// (App.tsx), ein unscoped :has(.cases-print-root) wuerde dort
// matchen, die Aufnahme ausblenden und Strg+P leer drucken.
const app = readFileSync('src/App.tsx', 'utf8');
assert.match(app, /<div hidden=\{activeView === 'fallaufnahme'\}><CasesView/);
assert.match(app, /<div hidden=\{activeView !== 'fallaufnahme'\}>/);
const scopedRoot =
  'body:not(.cases-printing-labels) '
  + '.shell:has(>.content>div:not([hidden])>.cases-print-root)';
assert.equal(css.split(scopedRoot).length - 1, 6,
  'alle Akten-Druckregeln auf nicht-hidden Wrapper gescoped');
assert.doesNotMatch(css,
  /body:not\(\.cases-printing-labels\) \.shell:has\(\.cases-print-root\)/,
  'kein unscoped Root-Check (Aufnahme-Druck nicht leer)');

// Navigation/Buttons/Formulare im Akten-Druck ausblenden,
// Verlauf dagegen sichtbar (history.css versteckt ihn sonst).
for (const part of ['.sidebar', '.bottom-nav', '.topbar']) {
  assert.ok(css.includes(part), part);
}
assert.match(css, /\.cases-print-root button,/);
assert.match(css, /\.cases-print-root form,/);
assert.match(css, /\.cases-label-block,/);
assert.match(css, /\.cases-print-root \.history-view\{display:block!important}/);
assert.match(css, /body:not\(\.cases-printing-labels\) \.cases-print-header\{display:flex!important/);

console.log('case print ui tests ok');
