import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createServer } from 'vite';

// Statistik-Sichtbarkeit UI (#160): Admin-Konfiguration mit allen
// Rollen, Admin immer, Reset auf Default, Navigation folgt
// statistics.view, ohne Recht Keine-Berechtigung-Ansicht.
const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
try {
  const { toggleStatisticsRole, DEFAULT_STATISTICS_ROLES } =
    await server.ssrLoadModule('/src/features/admin/StatisticsSettingsView.tsx');
  assert.deepEqual(DEFAULT_STATISTICS_ROLES, ['admin', 'stationsleitung']);
  assert.deepEqual(toggleStatisticsRole(['admin', 'stationsleitung'], 'stationspersonal'),
    ['admin', 'stationsleitung', 'stationspersonal']);
  assert.deepEqual(toggleStatisticsRole(['admin', 'stationsleitung'], 'stationsleitung'),
    ['admin']);
  // Admin kann nie abgewählt werden.
  assert.deepEqual(toggleStatisticsRole(['admin', 'labor'], 'admin'), ['admin', 'labor']);
  assert.deepEqual(toggleStatisticsRole(['labor'], 'admin'), ['admin', 'labor']);

  const view = readFileSync(
    new URL('../src/features/admin/StatisticsSettingsView.tsx', import.meta.url), 'utf8');
  assert.match(view, /api\/statistics-settings\.php/);
  assert.match(view, /Statistik-Sichtbarkeit/);
  assert.match(view, /Auf Default zurücksetzen/);
  assert.match(view, /disabled=\{key === 'admin'/);
  assert.match(view, /\(immer\)/);
  assert.match(view, /Erneut laden/);
  assert.doesNotMatch(view, /confirm\(/);
  // FormSheet (#176 Scheibe 6): Leseansicht, Snapshot, Reset im Sheet.
  assert.match(view, /import FormSheet from '..\/..\/FormSheet'/, 'FormSheet import');
  assert.match(view, /buttonDisplayMode\?: ButtonDisplayMode/, 'buttonDisplayMode Prop');
  assert.match(view, /icon="edit" mode=\{buttonDisplayMode\}[\s\S]*?label="Sichtbarkeit bearbeiten"/, 'Ausloeser edit');
  assert.match(view, /Statistik sehen: <strong>\{selectedLabels\.join\(', '\)\}<\/strong>/, 'Ist-Stand lesend');
  assert.match(view, /<FormSheet open title="Sichtbarkeit bearbeiten"/, 'Sheet-Titel');
  assert.match(view, /dirty=\{sheetDirty\} busy=\{busy\}/, 'dirty/busy ans Sheet');
  assert.match(view, /setSnapshot\(\[\.\.\.roles\]\)/, 'Snapshot beim Oeffnen');
  assert.match(view, /if \(snapshot\) setRoles\(\[\.\.\.snapshot\]\)/, 'Abbrechen verwirft auf Snapshot');
  assert.match(view, /className="admin-role-edit"/, 'Rollen-Feld wie MembersView');
  assert.match(view, /className="admin-role-option admin-statistics-role"/, 'Checkbox-Label ohne Stapeln');
  assert.match(view, /\{formError && <p className="error" role="alert">\{formError\}<\/p>\}/, 'Fehler im Formular');
  assert.match(view, /setOpen\(false\);\s+setNotice\(d\.changed === false/, 'Erfolg schliesst + Notice');
  assert.match(view, /icon="save" mode=\{buttonDisplayMode\}[\s\S]*?visibleLabel="Speichern"/, 'Primaer save Speichern');
  assert.match(view, /icon="reset" className="ghost" mode=\{buttonDisplayMode\}[\s\S]*?label="Auf Default zurücksetzen"/, 'Reset sekundaer/neutral (ghost) statt zweiter Primaer-Button');
  assert.match(view, /icon="close" className="ghost form-sheet-cancel-action"/, 'Abbrechen leicht rot');
  assert.match(view, /closest\('\.form-sheet'\)[\s\S]*?querySelector.*'\.form-sheet-close'/, 'Abbrechen klickt Sheet-Close');
  // Drei Buttons (Speichern/Default/Abbrechen) mobil eine Zeile wie Export.
  assert.match(view, /className="form-sheet-actions admin-sheet-actions-3"/, 'Drei-Button-Leiste');
  assert.doesNotMatch(view, /<dialog|showModal/, 'kein natives dialog');
  assert.doesNotMatch(view, /finderName|case_finder/);

  const app = readFileSync(new URL('../src/App.tsx', import.meta.url), 'utf8');
  // Navigation nur mit dynamischer Berechtigung, Konfiguration nur Admin.
  assert.match(app, /view: 'statistik', label: 'Statistik'.*permission: 'statistics\.view'/);
  assert.match(app, /can\(tenant, 'statistics\.configure'\)/);
  assert.match(app, /StatisticsSettingsView/);
  // Direktaufruf/alter View-State ohne Recht: deutsche
  // Keine-Berechtigung-Ansicht statt Daten oder stiller Übersicht.
  assert.match(app, /activeView === 'statistik' && \(can\(tenant, 'statistics\.view'\)/);
  assert.match(app, /Die Statistik ist für Ihre Rolle in diesem Verein nicht/);
  // Gespeicherte mobile Reihenfolge wird aus der berechtigten
  // Navigation abgeleitet, Statistik verschwindet ohne Recht.
  assert.match(app, /orderMobileNavItems\(\s*nav,\s*normalizeMobileNavOrder\(\s*tenant\.mobileNavOrder\s*\)\s*\)/);

  const css = readFileSync(
    new URL('../src/features/admin/admin.css', import.meta.url), 'utf8');
  assert.match(css, /\.admin-statistics-role\{[^}]*min-height:44px/);
  assert.match(css, /@media\(max-width:640px\)\{\.admin-statistics-settings fieldset\{grid-template-columns:1fr\}\}/);
  assert.match(css, /\.admin-sheet-actions-3\{flex-wrap:nowrap;gap:6px\}/, 'Drei-Button-Leiste eine Zeile mobil');
  assert.match(css, /\.admin-sheet-actions-3 button:not\(\.icon-button--icon\)\{flex:1 1 0;min-width:44px;min-height:48px/, 'Buttons schrumpfen gleichmaessig, Touch-Ziel bleibt');
  assert.match(view, /icon="retry" mode=\{buttonDisplayMode\}[\s\S]*?label="Erneut laden"/, 'Retry IconButton Modus');
assert.doesNotMatch(view, /<button/, 'kein plain button');
  assert.match(view, /if \(busy\) return;/, 'Doppel-Submit-Guard');
console.log('statistics settings ui tests ok');
} finally {
  await server.close();
}
