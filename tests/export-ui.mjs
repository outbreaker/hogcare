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
  // Bestätigungsdialog fokussiert die sichere Standardaktion
  // „Abbrechen“, nicht den Export mit Finder-Daten.
  assert.match(view, /cancelButtonRef\.current\?\.focus\(\)/);
  assert.match(view,
    /<button type="button" ref=\{cancelButtonRef\}[\s\S]*?>\s*Abbrechen\s*<\/button>/);
  assert.doesNotMatch(view, /confirmButtonRef/);
  // Mobil (≤640px): Export-Filter einspaltig, Buttons volle Breite.
  const css = await readFile(
    new URL('../src/features/admin/admin.css', import.meta.url), 'utf8');
  assert.match(css,
    /@media\(max-width:640px\)\{\.admin-export-filters\{grid-template-columns:1fr\}/);
  assert.match(css, /\.admin-export-actions button\{min-height:44px\}/);
  console.log('export UI tests ok');
} finally {
  await server.close();
}
