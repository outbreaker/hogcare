import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { createServer } from 'vite';

const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
try {
  const {
    buildExportQuery, countCsvDataRows, emptyExportFilters,
    exportFilename, exportResultMessage, validateExportFilters,
  } = await server.ssrLoadModule('/src/features/admin/ExportView.tsx');

  // Query exakt auf API-Vertrag; Standard ohne Finder-PII.
  assert.equal(
    buildExportQuery(7, emptyExportFilters),
    'api/export.php?tenantId=7&includeFinder=0',
  );
  const query = buildExportQuery(7, {
    from: '2026-01-01', to: '2026-12-27', stationId: '3', includeFinder: true,
  });
  for (const part of ['tenantId=7', 'stationId=3', 'from=2026-01-01',
    'to=2026-12-27', 'includeFinder=1']) {
    assert.ok(query.includes(part), part);
  }

  // Client-Validierung deutsch, spiegelt API-Regeln.
  assert.equal(validateExportFilters(emptyExportFilters), '');
  assert.match(validateExportFilters({ ...emptyExportFilters, from: '2026-12-27', to: '2026-01-01' }),
    /Beginn nach Ende/);
  assert.match(validateExportFilters({ ...emptyExportFilters, stationId: '0' }), /Station/);
  assert.match(validateExportFilters({ ...emptyExportFilters, from: '27.12.2026' }), /Zeitraum/);

  // Dateiname aus Content-Disposition, ohne Pfade/Traversal.
  assert.equal(exportFilename('attachment; filename="hogcare-faelle.csv"'), 'hogcare-faelle.csv');
  assert.equal(exportFilename('attachment; filename="../../geheim.csv"'), 'geheim.csv');
  assert.equal(exportFilename(null), 'hogcare-faelle.csv');
  assert.equal(exportFilename('attachment; filename="a b.csv"'), 'hogcare-faelle.csv');

  // Leerzustand: nur Kopfzeile = 0 Fälle; Quotes/CRLF/BOM korrekt.
  assert.equal(countCsvDataRows('\uFEFF"Fallnummer";"Station"\r\n'), 0);
  assert.equal(countCsvDataRows('"Fallnummer"\r\n"2026-DEMO-0001"\r\n'), 1);
  assert.equal(countCsvDataRows('"Kopf"\n"a\nb";"x""y"\n"c"\n'), 2);
  assert.match(exportResultMessage(0, false), /Keine Fälle/);
  assert.equal(exportResultMessage(1, false),
    'CSV mit 1 Fall wurde heruntergeladen.');
  assert.equal(exportResultMessage(22, false),
    'CSV mit 22 Fällen wurde heruntergeladen.');
  assert.match(exportResultMessage(2, true), /2 Fällen und Finder-Spalten/);

  // Einstieg nur export.run, Finder-Opt-in nur mit finder.view,
  // In-App-Bestätigung statt confirm(), deutsche Zustände.
  const app = await readFile(new URL('../src/App.tsx', import.meta.url), 'utf8');
  assert.match(app, /can\(tenant, 'export\.run'\)/);
  assert.match(app, /<ExportView/);
  assert.match(app, /canFinder=\{can\(tenant, 'finder\.view'\)\}/);
  const view = await readFile(
    new URL('../src/features/admin/ExportView.tsx', import.meta.url), 'utf8');
  assert.doesNotMatch(view, /confirm\(/);
  for (const text of ['CSV-Export', 'CSV herunterladen', 'Filter zurücksetzen',
    'Export wird erstellt', 'role="alert"', 'Alle Stationen',
    'Finder-Spalten aufnehmen', 'Mit Finder-Daten exportieren?',
    'Mit Finder-Daten herunterladen', 'Abbrechen',
    'Standardmäßig ohne Finder-Daten', '10.000 Fälle']) {
    assert.ok(view.includes(text), text);
  }
  // Opt-in wird ohne finder.view nie gesendet; Download als Blob-Datei.
  assert.match(view, /includeFinder: filters\.includeFinder && canFinder/);
  assert.match(view, /URL\.createObjectURL\(blob\)/);
  assert.match(view, /link\.download = exportFilename/);
  assert.match(view, /disabled=\{downloading\}/);
  // Auswahl im FormSheet (#176 Scheibe 6): Seite nur Beschreibung +
  // Auslöser, Formular nur im Sheet, kein natives dialog mehr.
  assert.doesNotMatch(view, /<dialog/);
  assert.doesNotMatch(view, /showModal/);
  assert.match(view, /import FormSheet from '\.\.\/\.\.\/FormSheet';/);
  assert.match(view, /buttonDisplayMode\?: ButtonDisplayMode/);
  assert.match(view,
    /<IconButton icon="download" className="admin-export-open"\s*\n?\s*mode=\{buttonDisplayMode\} label="CSV-Export" visibleLabel="CSV-Export"/);
  assert.match(view,
    /<FormSheet open title="CSV-Export"[\s\S]*?dirty=\{dirty\} busy=\{downloading\} buttonDisplayMode=\{buttonDisplayMode\}/);
  assert.match(view,
    /const dirty = JSON\.stringify\(filters\) !== JSON\.stringify\(emptyExportFilters\);/);
  // Primär/Abbrechen/Reset als IconButtons in der Aktionsleiste,
  // Abbrechen leicht rot rechts über die Sheet-Schließen-Aktion.
  assert.match(view,
    /<IconButton type="submit" icon="download" mode=\{buttonDisplayMode\}\s*\n?\s*label="CSV herunterladen" visibleLabel="Herunterladen"/);
  assert.match(view,
    /<IconButton icon="reset" className="ghost" mode=\{buttonDisplayMode\}\s*\n?\s*label="Filter zurücksetzen" visibleLabel="Zurücksetzen"/);
  assert.match(view,
    /<IconButton icon="close" className="ghost form-sheet-cancel-action"\s*\n?\s*mode=\{buttonDisplayMode\} label="Abbrechen" disabled=\{downloading\}\s*\n?\s*onClick=\{event => \{\s*\n?\s*event\.currentTarget\.closest\('\.form-sheet'\)\s*\n?\s*\?\.querySelector<HTMLButtonElement>\('\.form-sheet-close'\)\?\.click\(\);/);
  // Drei Buttons (Herunterladen/Zurücksetzen/Abbrechen) bleiben mobil
  // in einer Zeile (Basis 0, gleichmaessig schrumpfen); die
  // Finder-Bestätigung mit zwei Buttons bekommt die Klasse nicht.
  assert.equal((view.match(/admin-sheet-actions-3/g) ?? []).length, 1);
  // Fokus zurück aus der Finder-Bestätigung: Die Auswahl mountet neu,
  // Primäraktion per autoFocus (beim ersten Öffnen fokussiert das
  // FormSheet danach das erste Eingabefeld).
  assert.match(view,
    /label="CSV herunterladen" visibleLabel="Herunterladen"\s*\n?\s*autoFocus disabled=\{downloading\}/);
  for (const bar of view.match(/form-sheet-actions[\s\S]*?<\/div>/g) ?? []) {
    assert.doesNotMatch(bar, /<button[\s>]/, 'plain Button in Export-Aktionsleiste');
  }
  assert.doesNotMatch(view, />Abbrechen<\/button>/);
  // Finder-Bestätigung als Schritt im selben Sheet: Warntext,
  // Primär alwaysText, Abbrechen zurück zur Auswahl ohne Download
  // und als sichere Standardaktion fokussiert (autoFocus).
  assert.match(view, /\{confirmFinder \? <div className="admin-export-confirm">/);
  assert.match(view, /className="admin-export-warning"/);
  assert.match(view,
    /<IconButton icon="download" mode=\{buttonDisplayMode\} alwaysText\s*\n?\s*label="Mit Finder-Daten herunterladen" disabled=\{downloading\}\s*\n?\s*onClick=\{\(\) => void download\(\)\} \/>/);
  assert.match(view,
    /<IconButton icon="close" className="ghost form-sheet-cancel-action"\s*\n?\s*mode=\{buttonDisplayMode\} label="Abbrechen" autoFocus\s*\n?\s*disabled=\{downloading\}\s*\n?\s*onClick=\{\(\) => \{ setError\(''\); setConfirmFinder\(false\); \}\} \/>/);
  assert.equal((view.match(/<FormSheet/g) ?? []).length, 1,
    'kein verschachteltes/zweites Sheet für die Bestätigung');
  // Erfolg schließt das Sheet (Notice auf der Seite), Fehler bleibt
  // im offenen Sheet: closeSheet nur im Erfolgszweig nach setNotice.
  assert.match(view,
    /setNotice\(exportResultMessage\(rowCount, active\.includeFinder\)\);[\s\S]*?closeSheet\(\);\s*\n?\s*\} catch/);
  assert.ok(view.indexOf('{notice && <p role="status">{notice}</p>}')
    < view.indexOf('<FormSheet'), 'Notice auf der Seite, nicht im Sheet');
  assert.ok(view.indexOf('role="alert"') > view.indexOf('<FormSheet'),
    'Fehler im Formular/Sheet');
  // Mobil: Filter im Sheet einspaltig ohne Überlauf, Finder-Checkbox
  // nebeneinander (Sheet-Spezifität wie .admin-role-option schlägt
  // die generischen .form-sheet-body label/input-Regeln).
  const css = await readFile(
    new URL('../src/features/admin/admin.css', import.meta.url), 'utf8');
  assert.match(css,
    /\.form-sheet-body \.admin-export-filters\{grid-template-columns:1fr;min-width:0;max-width:100%;box-sizing:border-box/);
  assert.match(css,
    /\.form-sheet-body \.admin-export-finder,\.form-sheet-body \.admin-check-option\{display:flex;align-items:start;gap:10px;min-height:44px;min-width:0;max-width:100%;box-sizing:border-box;flex-wrap:nowrap/);
  assert.match(css,
    /\.form-sheet-body \.admin-export-finder input,\.form-sheet-body \.admin-check-option input\{width:22px;height:22px;min-height:0;flex:0 0 auto/);
  assert.match(css,
    /\.form-sheet-body \.admin-export-finder span,\.form-sheet-body \.admin-check-option span\{flex:1 1 auto;min-width:0;overflow-wrap:anywhere\}/);
  assert.match(css, /\.admin-check-option\{display:flex/);
  assert.match(css,
    /@media\(max-width:640px\)\{\.admin-export-filters\{grid-template-columns:1fr\}/);
  assert.match(css,
    /@media\(max-width:640px\)\{\.form-sheet-body \.form-sheet-actions\.admin-sheet-actions-3\{flex-wrap:nowrap;gap:6px\}\.form-sheet-body \.form-sheet-actions\.admin-sheet-actions-3 button:not\(\.icon-button--icon\)\{flex:1 1 0;min-width:44px;min-height:48px/);
  assert.doesNotMatch(css, /admin-sheet-actions-3\{flex-wrap:wrap\}/,
    'Abbrechen faellt nicht als zweite Zeile darunter');
  console.log('export UI tests ok');
} finally {
  await server.close();
}
