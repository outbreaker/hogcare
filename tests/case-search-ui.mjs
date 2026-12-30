import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
const app = readFileSync(new URL('../src/App.tsx', import.meta.url), 'utf8');
const search = readFileSync(new URL('../src/features/cases/CaseSearch.tsx', import.meta.url), 'utf8');
const css = readFileSync(new URL('../src/features/cases/case-search.css', import.meta.url), 'utf8');
const nav = await import('../src/features/cases/case-navigation.js');
// Einstieg neben Aufnahme, Rückkehr Übersicht.
assert.match(app, /Neuen Fall aufnehmen[\s\S]*Fall öffnen/);
assert.match(app, /openCase\(tenant\.id, caseId, 'uebersicht', undefined, \{ replaceFormSheet: true \}\)/);
// #216: Such-FormSheet ist beim Klick noch im DOM; Guard darf den
// Vorschlag nicht abbrechen, bleibt aber fuer andere Aufrufer aktiv.
assert.match(app, /if \(formSheetOpen\(\) && !options\?\.replaceFormSheet\) return;/);
assert.equal(nav.caseReturnLabel('uebersicht'), 'Zurück zur Übersicht');
assert.deepEqual(nav.caseListNeighbors([{ id: 1 }, { id: 2 }], 1, 'uebersicht'),
  { index: -1, previous: null, next: null });
// Overlay/Mobil-Seite über FormSheet, Debounce + Abbruch + Sequenz.
assert.match(search, /<FormSheet/);
assert.match(search, /setTimeout\(\(\) => \{[\s\S]*\}, 200\)/);
assert.match(search, /AbortController/);
assert.match(search, /seqRef\.current !== seq/);
assert.match(search, /openingRef/);
// Tastatur/Touch/Zustände.
assert.match(search, /ArrowDown/); assert.match(search, /ArrowUp/);
assert.match(search, /event\.key === 'Enter'/);
assert.match(search, /role="combobox"/); assert.match(search, /role="listbox"/);
assert.match(search, /Suche läuft/); assert.match(search, /Kein sichtbarer Fall/);
assert.match(search, /role="alert"/); assert.match(search, /Vorschläge erscheinen beim Tippen/);
assert.match(css, /min-height:56px/);
// Finder-Hinweis nur mit Recht, Labor-Einstieg statt Akte.
assert.match(search, /canFinder \? ' oder Findername'/);
assert.match(app, /canFinder=\{can\(tenant, 'finder\.view'\)[\s\S]*innenpaeppler[\s\S]*aussenpaeppler/);
assert.match(search, /placeName: string \| null/);
assert.match(search, /Platz: \$\{suggestion\.placeName\}/);
assert.match(search, /onOpenLab\(suggestion\.labSampleId\)/);
// Review-Fixes: pro Vorschlag canOpenCase, History-Ersatz, stale Treffer.
assert.match(search, /suggestion\.canOpenCase/);
assert.match(search, /setResults\(\[\]\); setActiveIndex\(-1\); setSearched\(false\)/);
assert.match(app, /hogcareFormSheet/);
assert.match(app, /focusSampleId=\{labFocusSampleId\}/);
assert.doesNotMatch(search, /event\.key === 'Home'/);
// POST statt GET: Suchbegriff nur im Body, nie in der URL (Logs/Verlauf).
assert.match(search, /method: 'POST'[\s\S]*action: 'searchCases', q: trimmed/);
assert.match(search, /'X-CSRF-Token': token/);
assert.doesNotMatch(search, /suggestions=1|&q=/);
assert.match(app, /<CaseSearch[\s\S]*csrfToken=\{csrfToken\} onCsrfToken=\{setCsrfToken\}/);
const endpoint = readFileSync(new URL('../public/api/case-assignments.php', import.meta.url), 'utf8');
assert.match(endpoint, /\$action === 'searchCases'/);
assert.doesNotMatch(endpoint, /INPUT_GET, '(suggestions|q)'/);
console.log('case search ui tests ok');
