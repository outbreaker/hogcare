import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createServer } from 'vite';

const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
try {
  const mod = await server.ssrLoadModule('/src/features/cases/CasesView.tsx');
  assert.equal(mod.germanPhaseLabel('station', 'station'), 'Station');
  assert.equal(mod.germanPhaseLabel('innen', 'innen'), 'Innenpflege');
  assert.equal(mod.germanPhaseLabel('unbekannt-code', 'unbekannt-code'), 'Phase unbekannt');
  const assignment = { phase: 'innen' };
  const reached = mod.reachedCasePhases('aktiv', assignment,
    [{ phase: 'station' }, { phase: 'tierarzt' }]);
  assert.deepEqual([...reached].sort(), ['aufnahme', 'innen', 'station', 'tierarzt']);
  assert.ok(mod.reachedCasePhases('abgeschlossen', null, []).has('abschluss'));
  // Legacy-Codes: erreicht + genau ein aria-current. Winterschlaf ist
  // keine Backend-Phase und darf weder Schritt noch aktuelle Phase sein.
  assert.equal(mod.normalizeCasePhase('innenpflege'), 'innen');
  assert.equal(mod.normalizeCasePhase('aussenpflege'), 'aussen');
  assert.equal(mod.normalizeCasePhase('winterschlaf'), null);
  assert.equal(mod.normalizeCasePhase('labor'), null);
  assert.equal(mod.germanPhaseLabel('winterschlaf', 'winterschlaf'), 'Phase unbekannt');
  assert.ok(!mod.reachedCasePhases('aktiv', { phase: 'winterschlaf' },
    [{ phase: 'innenpflege' }]).has('winterschlaf'));
  assert.ok(mod.reachedCasePhases('aktiv', null,
    [{ phase: 'aussenpflege' }]).has('aussen'));
  assert.equal(mod.currentCasePhase('aktiv', { phase: 'winterschlaf' }), null);
  assert.equal(mod.currentCasePhase('aktiv', { phase: 'innenpflege' }), 'innen');
  assert.equal(mod.currentCasePhase('aktiv', null), 'aufnahme');
  assert.equal(mod.currentCasePhase('abgeschlossen', { phase: 'station' }), 'abschluss');
  assert.deepEqual(mod.CASE_PHASE_STEPS.map(step => step.key),
    ['aufnahme', 'station', 'innen', 'aussen', 'tierarzt', 'abschluss']);
  // Schnellaktionen nur erlaubte bestehende Aktionen.
  assert.deepEqual(mod.caseQuickActions(['labor'], 'aktiv', false), ['etikett', 'druck']);
  assert.deepEqual(mod.caseQuickActions(['innenpaeppler'], 'aktiv', true),
    ['gewicht', 'fuetterung', 'medikation', 'etikett', 'druck', 'auffaelligkeit']);
  // Tierarzt darf Medikation anordnen und bekommt die Schnellaktion
  // auch ohne eigene Zuweisung, aber keine Pflege-Schnellaktionen.
  assert.deepEqual(mod.caseQuickActions(['tierarzt'], 'aktiv', false),
    ['medikation', 'etikett', 'druck']);
  assert.deepEqual(mod.caseQuickActions(['admin'], 'abgeschlossen', false),
    ['etikett', 'druck']);
  // Zuweisung-Schnellaktion (#209): nur mit serverseitigem
  // canAssign (cases.assign: Stationsleitung/Stationspersonal/
  // Admin), geladenen Kandidaten und nur bei aktivem Fall –
  // exakt wie der Button in den Stammdaten. Päppler/Labor/
  // Tierarzt und abgeschlossene Fälle bekommen sie nicht, auch
  // nicht über eine eigene Zuweisung.
  for (const role of ['stationsleitung', 'stationspersonal', 'admin']) {
    assert.deepEqual(mod.caseQuickActions([role], 'aktiv', false, true, true),
      ['gewicht', 'fuetterung', 'medikation', 'etikett', 'druck', 'zuweisung',
        'auffaelligkeit'], role);
    // Ohne Kandidaten kein Button: der Klick könnte kein
    // Formular öffnen, nur den Hinweis im Abschnitt zeigen.
    assert.deepEqual(mod.caseQuickActions([role], 'aktiv', false, true, false),
      ['gewicht', 'fuetterung', 'medikation', 'etikett', 'druck',
        'auffaelligkeit'], role);
  }
  assert.deepEqual(mod.caseQuickActions(['stationsleitung'], 'aktiv', false, false, true),
    ['gewicht', 'fuetterung', 'medikation', 'etikett', 'druck', 'auffaelligkeit']);
  assert.deepEqual(mod.caseQuickActions(['innenpaeppler'], 'aktiv', true, false),
    ['gewicht', 'fuetterung', 'medikation', 'etikett', 'druck', 'auffaelligkeit']);
  // Auffälligkeit melden spiegelt canReport: Päppler nur bei
  // eigener Zuweisung, Tierarzt/Labor nie (auch nicht zugewiesen).
  assert.deepEqual(mod.caseQuickActions(['aussenpaeppler'], 'aktiv', false),
    ['gewicht', 'fuetterung', 'etikett', 'druck']);
  assert.ok(!mod.caseQuickActions(['tierarzt'], 'aktiv', true)
    .includes('auffaelligkeit'));
  assert.ok(!mod.caseQuickActions(['labor'], 'aktiv', true)
    .includes('auffaelligkeit'));
  assert.deepEqual(mod.caseQuickActions(['labor'], 'aktiv', false, false),
    ['etikett', 'druck']);
  assert.deepEqual(mod.caseQuickActions(['tierarzt'], 'aktiv', false, false),
    ['medikation', 'etikett', 'druck']);
  assert.deepEqual(mod.caseQuickActions(['stationspersonal'], 'abgeschlossen', false, true, true),
    ['etikett', 'druck']);
  // Zielaktion bei offenem Verlauf-Formular: nur dasselbe neue
  // Formular fokussieren, sonst Wechsel erst nach Bestätigung.
  assert.equal(mod.historyQuickActionDecision(null, null, 'weight'), 'open');
  assert.equal(mod.historyQuickActionDecision('weight', 'normal', 'weight'), 'focus');
  assert.equal(mod.historyQuickActionDecision('feeding', 'normal', 'weight'),
    'confirm-switch');
  assert.equal(mod.historyQuickActionDecision('weight', 'correction', 'weight'),
    'confirm-switch');
  assert.equal(mod.historyQuickActionDecision('feeding', 'void', 'feeding'),
    'confirm-switch');
  assert.equal(mod.historyFormLabel('feeding', 'normal'), 'Fütterung');
  assert.equal(mod.historyFormLabel('weight', 'correction'), 'Korrektur: Gewicht');
} finally { await server.close(); }

const view = readFileSync('src/features/cases/CasesView.tsx', 'utf8');
const historyView = readFileSync('src/features/history/HistoryView.tsx', 'utf8');
const css = readFileSync('src/features/cases/cases.css', 'utf8');
assert.match(view, /cases-file-head/);
assert.doesNotMatch(view, /cases-chips/, 'keine doppelten Chips im Kartenkopf');
assert.doesNotMatch(css, /cases-chips/);
assert.match(view, /cases-phase-bar/);
assert.match(view, /aria-current=\{current \? 'step' : undefined\}/);
assert.match(view, /Schnellaktionen/);
assert.doesNotMatch(view, /\.finder\b/, 'Kopf ohne Finder-PII');
for (const id of ['fall-verlauf', 'fall-medikation']) {
  assert.match(view, new RegExp(id));
}
// Boxenetikett nur als Schnellaktion oben, kein Button unten (#185).
assert.doesNotMatch(view, /cases-label-launch|id="fall-etikett"/);
assert.match(view, /etikett: \{ label: 'Boxenetikett', icon: 'label'/);
// Zuweisung oben (#209): Label wie der Button in den Stammdaten,
// Wechsel in den Stammdaten-Tab und Formular per Event öffnen.
assert.match(view, /caseQuickActions\(roles, detail\.status, detail\.isAssignedToMe,\s*detail\.canAssign, Boolean\(candidates\)\)/);
assert.match(view, /label: detail\.assignment \? 'Zuweisung ändern' : 'Zuweisen',\s*icon: 'assign'/);
assert.match(view, /goToTabSection\('stammdaten', \(\) => \{\s*scrollToCaseSection\('fall-zuweisung'\);\s*window\.dispatchEvent\(new CustomEvent\(ASSIGNMENT_OPEN_EVENT/);
// Auffälligkeit melden oben in der Funktionsleiste: Übersicht
// zeigen, Abschnitt scrollen, Meldeformular per Event öffnen.
assert.match(view, /auffaelligkeit: \{\s*label: 'Auffälligkeit melden', icon: 'observation'/);
assert.match(view, /goToTabSection\('uebersicht', \(\) => \{\s*scrollToCaseSection\('fall-auffaelligkeiten'\);\s*window\.dispatchEvent\(new CustomEvent\(ALERT_REPORT_OPEN_EVENT/);
assert.match(css, /\.cases-quick-actions button\{min-height:44px\}/);
assert.doesNotMatch(view, /Stammdaten-Gewicht:/);
// Offener Verlauf-Entwurf wird nicht verworfen, Fokus mit tabIndex.
assert.match(view, /form\.history-form/);
assert.match(view, /heading\.tabIndex = -1/);
// Zielunterscheidung über stabile Formular-Kennung statt nur Klasse;
// Wechsel nur über ausdrückliche Bestätigung, sichere Vorauswahl.
assert.match(historyView, /data-history-entry-type=\{form\.type\}/);
assert.match(historyView, /data-history-entry-kind=\{form\.kind\}/);
assert.match(view, /dataset\.historyEntryType/);
assert.match(view, /dataset\.historyEntryKind/);
assert.match(view, /Entwurf behalten/);
assert.match(view, /Entwurf verwerfen und zu/);
assert.match(view, /historySwitchKeepRef\.current\?\.focus\(\)/);
assert.doesNotMatch(view, /window\.confirm|[^a-z]confirm\(/);
assert.match(css, /\.cases-history-switch-actions button\{min-height:44px\}/);
assert.doesNotMatch(css, /cases-(file|phase)[^{]*\{[^}]*overflow-wrap:anywhere/);
assert.match(css, /overflow-wrap:normal/);
assert.match(css, /\.cases-phase-bar\{[^}]*grid-template-columns:repeat\(6,minmax\(0,1fr\)\)/);
// Tablet-Breakpoint: zwei Reihen à drei Schritte, keine Label-Überlappung.
assert.match(css, /@media\(max-width:900px\)\{\s*\.cases-phase-bar\{grid-template-columns:repeat\(3,minmax\(0,1fr\)\)\}\s*\}/);
// Mobil: Phasenleiste zwei Spalten unter 640px.
assert.match(css, /@media\(max-width:640px\)\{\s*\.cases-file-head\{padding:14px\}\s*\.cases-phase-bar\{grid-template-columns:repeat\(2,minmax\(0,1fr\)\)\}/);
assert.match(css, /\.cases-phase-bar li span,\.cases-phase-bar li small\{max-width:100%;min-width:0;overflow-wrap:normal\}/);
console.log('case file head ui tests ok');

// Preview-Neuanstoß nach Concurrency-Cancel.
