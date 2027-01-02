import assert from 'node:assert/strict';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { createServer } from 'vite';
import { readFileSync } from 'node:fs';

const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
try {
  const { RoleCards, PermissionMatrix, filterPermissions } =
    await server.ssrLoadModule('/src/features/admin/PermissionsView.tsx');
  const roles = [
    { key: 'admin', label: 'Admin', description: 'Voller Zugriff.', memberCount: 1, permissions: ['cases.assign', 'finder.view'] },
    { key: 'labor', label: 'Labor', description: 'Proben ohne Finder-Daten.', memberCount: 3, permissions: ['samples.result'] },
  ];
  const permissions = [
    { key: 'cases.assign', group: 'Fälle', label: 'Fälle zuweisen', description: 'An Station übergeben.', roles: ['admin'] },
    { key: 'finder.view', group: 'Fälle', label: 'Finder- und Kontaktdaten sehen', description: 'Labor nie.', roles: ['admin'] },
    { key: 'samples.result', group: 'Labor', label: 'Laborbefunde eintragen', description: 'Ergebnisse dokumentieren.', roles: ['admin', 'labor'] },
  ];
  const cards = renderToStaticMarkup(React.createElement(RoleCards, { roles }));
  assert.match(cards, /Admin/);
  assert.match(cards, /1 aktives Mitglied/);
  assert.match(cards, /3 aktive Mitglieder/);
  assert.match(cards, /2 Berechtigungen/);
  assert.match(cards, /1 Berechtigung</);
  assert.match(renderToStaticMarkup(React.createElement(RoleCards, { roles: [] })),
    /Keine Rollen vorhanden/);

  const matrix = renderToStaticMarkup(
    React.createElement(PermissionMatrix, { roles, permissions }));
  assert.match(matrix, /Berechtigungsmatrix, seitlich scrollbar/);
  assert.match(matrix, /Seitlich scrollen/);
  assert.match(matrix, /Fälle zuweisen/);
  assert.match(matrix, /Laborbefunde eintragen/);
  assert.match(matrix, /scope="rowgroup"[^>]*><span>Fälle<\/span></);
  assert.match(matrix, /scope="rowgroup"[^>]*><span>Labor<\/span></);
  assert.match(matrix, /✓/);
  assert.match(matrix, /sr-only">Ja</);
  assert.match(matrix, /sr-only">Nein</);
  // Keine Roh-Codes sichtbar.
  assert.doesNotMatch(matrix, /cases\.assign|finder\.view|samples\.result/);
  assert.match(renderToStaticMarkup(
    React.createElement(PermissionMatrix, { roles, permissions: [] })),
    /Keine Berechtigung gefunden/);

  assert.equal(filterPermissions(permissions, '', '').length, 3);
  assert.deepEqual(filterPermissions(permissions, 'zuweisen', '').map(p => p.key),
    ['cases.assign']);
  assert.deepEqual(filterPermissions(permissions, 'LABOR', '').map(p => p.key),
    ['finder.view', 'samples.result']);
  assert.deepEqual(filterPermissions(permissions, '', 'labor').map(p => p.key),
    ['samples.result']);
  assert.equal(filterPermissions(permissions, 'gibtsnicht', '').length, 0);

  // Verwaltung: Anker-Navigation, Matrix statt Platzhalter-Karte,
  // Statistik-Konfiguration nur verlinkt (nicht doppelt gebaut).
  const app = readFileSync(new URL('../src/App.tsx', import.meta.url), 'utf8');
  assert.match(app, /Abschnitte der Verwaltung/);
  assert.match(app, /verwaltung-rechte/);
  assert.match(app, /<PermissionsView/);
  assert.doesNotMatch(app, /Die Berechtigungsmatrix wird serverseitig geprüft\.<\/p>/);
  const view = readFileSync(
    new URL('../src/features/admin/PermissionsView.tsx', import.meta.url), 'utf8');
  assert.match(view, /api\/permissions\.php\?tenantId=/);
  assert.match(view, /Berechtigung suchen/);
  assert.match(view, /Nur Rechte dieser Rolle/);
  assert.match(view, /Berechtigungen werden geladen/);
  assert.match(view, /Erneut laden/);

  // Mobil: klebende erste Spalte inkl. Kopfzeile schmal genug, damit
  // Rollenspalten daneben sichtbar bleiben; Gruppenname bleibt beim
  // Seitlichscrollen stehen statt aus dem Bild zu laufen.
  const css = readFileSync(
    new URL('../src/features/admin/admin.css', import.meta.url), 'utf8');
  // Matrix scrollt nur in ihrem Container und zieht weder Seite
  // noch Bottom-Nav breiter als den Viewport.
  assert.match(css, /\.admin-matrix-scroll\{overflow-x:auto;width:100%;min-width:0;max-width:100%;box-sizing:border-box/);
  assert.match(css, /\.card\.admin-page\{min-width:0;max-width:100%;box-sizing:border-box\}/);
  assert.match(css, /\.admin-members\{[^}]*grid-template-columns:minmax\(0,1fr\)/);
  assert.match(css, /\.admin-audit-list\{[^}]*grid-template-columns:minmax\(0,1fr\)/);
  assert.match(css, /\.admin-matrix thead th:first-child\{[^}]*position:sticky;left:0/);
  assert.match(css, /\.admin-matrix-group th span\{position:sticky;left:12px/);
  assert.match(css, /@media\(max-width:640px\)\{[\s\S]*\.admin-matrix\{min-width:600px\}/);
  assert.match(css, /thead th:first-child,\.admin-matrix tbody th\[scope=row\]\{width:148px;min-width:148px;max-width:148px/);
  console.log('permissions view ui tests ok');
} finally {
  await server.close();
}
