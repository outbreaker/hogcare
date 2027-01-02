import assert from 'node:assert/strict';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { createServer } from 'vite';
import { readFileSync } from 'node:fs';

const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
try {
  const { RoleCards, PermissionMatrix, filterPermissions, draftFromRoles, matrixDirty, cellEditable } =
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
  // Editor (#259 Scheibe 2): Checkboxen nur in editierbaren Zellen,
  // Admin-/Labor-/Kern-Grenzen, drei Rechte setzbar, Dirty-Erkennung.
  const editRoles = [
    { key: 'admin', label: 'Admin', description: '', memberCount: 1, permissions: ['dashboard.view', 'finder.view'], editable: false },
    { key: 'labor', label: 'Labor', description: '', memberCount: 1, permissions: ['dashboard.view'], editable: true },
    { key: 'custom_futterteam', label: 'Futterteam', description: 'Futter.', memberCount: 0, permissions: ['dashboard.view'], editable: true, isCustom: true },
  ];
  const editPermissions = [
    { key: 'dashboard.view', group: 'Übersicht', label: 'Übersicht sehen', description: '', roles: ['admin', 'labor', 'custom_futterteam'], core: true },
    { key: 'finder.view', group: 'Fälle', label: 'Finderdaten sehen', description: '', roles: ['admin'] },
    { key: 'export.run', group: 'Statistik und Export', label: 'Daten exportieren', description: '', roles: ['admin'], highRisk: true },
    { key: 'statistics.view', group: 'Statistik und Export', label: 'Statistik sehen', description: '', roles: ['admin'], highRisk: true },
    { key: 'stations.manage', group: 'Stationen', label: 'Stationsbetrieb verwalten', description: '', roles: ['admin'] },
    { key: 'tasks.assign', group: 'Pflege und Behandlung', label: 'Aufgaben zuweisen', description: '', roles: ['admin'] },
  ];
  const draft = draftFromRoles(editRoles);
  assert.equal(matrixDirty(editRoles, draft), false);
  draft.custom_futterteam = ['dashboard.view', 'export.run'];
  assert.equal(matrixDirty(editRoles, draft), true);
  assert.equal(cellEditable(editRoles[0], editPermissions[1], true), false, 'Admin-Spalte gesperrt');
  assert.equal(cellEditable(editRoles[1], editPermissions[1], true), false, 'Labor nie Finder');
  assert.equal(cellEditable(editRoles[2], editPermissions[0], true), false, 'Kernrecht gesperrt');
  assert.equal(cellEditable(editRoles[2], editPermissions[3], true), true, 'Statistik in Matrix setzbar');
  assert.equal(cellEditable(editRoles[2], editPermissions[3], false), false, 'Statistik neu nur Admin');
  assert.equal(cellEditable(editRoles[2], editPermissions[4], false), true, 'Stationsbetrieb setzbar');
  assert.equal(cellEditable(editRoles[2], editPermissions[5], false), true, 'Aufgaben zuweisen setzbar');
  assert.equal(cellEditable(editRoles[2], editPermissions[2], false), false, 'Hochrisiko nur Admin');
  assert.equal(cellEditable(editRoles[2], editPermissions[2], true), true, 'Admin darf Hochrisiko');
  const editMatrix = renderToStaticMarkup(React.createElement(PermissionMatrix, {
    roles: editRoles, permissions: editPermissions,
    draft: draftFromRoles(editRoles), actorIsAdmin: true, onToggle: () => {},
  }));
  assert.match(editMatrix, /type="checkbox"[^>]*aria-label="Finderdaten sehen für Futterteam"/);
  assert.doesNotMatch(editMatrix, /aria-label="Finderdaten sehen für Labor"/);
  assert.doesNotMatch(editMatrix, /aria-label="Übersicht sehen für/);
  assert.doesNotMatch(editMatrix, /Separat einstellbar|Noch ohne Funktion/);
  assert.match(editMatrix, /aria-label="Statistik sehen für Futterteam"/);
  const customCards = renderToStaticMarkup(React.createElement(RoleCards, { roles: editRoles }));
  assert.match(customCards, /Futterteam/);
  assert.match(customCards, /Eigene Rolle/);
  assert.match(view, /Neue Rolle anlegen/);
  assert.match(view, /update_matrix/);
  assert.match(view, /reset_matrix/);
  assert.match(view, /create_role/);
  assert.match(view, /form-sheet-cancel-action/);
  // Copilot #271: Stationsleitungs-Spalte fuer Nicht-Admins mit
  // Sperrgrund statt leerem Titel; Dirty-Stand an die App melden,
  // damit interne Navigation zurueckfragt statt still zu verwerfen.
  const leitungRoles = [
    { key: 'stationsleitung', label: 'Stationsleitung', description: '', memberCount: 1, permissions: ['dashboard.view', 'stations.manage'], editable: false },
    { key: 'custom_futterteam', label: 'Futterteam', description: '', memberCount: 0, permissions: ['dashboard.view'], editable: true, isCustom: true },
  ];
  const leitungMatrix = renderToStaticMarkup(React.createElement(PermissionMatrix, {
    roles: leitungRoles, permissions: editPermissions,
    draft: draftFromRoles(leitungRoles), actorIsAdmin: false, onToggle: () => {},
  }));
  assert.match(leitungMatrix, /Diese Spalte darf nur ein Admin ändern\./);
  assert.match(view, /onDirtyChange/);
  assert.match(app, /guardPermissionsLeave/);
  // Hash-Navigation (Teams/Organisation und Hauptansicht) oeffnet
  // dieselbe Dirty-Rueckfrage statt den Entwurf still zu verwerfen;
  // care.document wird nicht mehr ueber cases.view_all impliziert.
  assert.match(app, /const intendedHash = window\.location\.hash;[\s\S]*guardPermissionsLeave\(\(\) => \{\s*window\.location\.hash = intendedHash;/);
  assert.doesNotMatch(app, /permission === 'care\.document' && tenant\.permissions\.includes\('cases\.view_all'\)/);
  assert.match(app, /Ungespeicherte Änderungen/);
  assert.match(app, /Entwurf verwerfen/);
  // Regression #271 (Desktop + Mobil): Dirty Matrix -> Teams ->
  // Weiter bearbeiten (Entwurf bleibt) -> Teams erneut ->
  // Entwurf verwerfen muss navigieren. Der Discard-Handler loest
  // den History-Marker des Dialogs vor pending.run(), sonst macht
  // das FormSheet-Cleanup per history.back() die Navigation
  // rueckgaengig; Teams darf den noch nicht abgebauten Dialog
  // nach Bestaetigung nicht als fremdes FormSheet werten.
  const leaveDialog = app.slice(app.indexOf('title="Ungespeicherte Änderungen"'));
  assert.match(leaveDialog,
    /label="Weiter bearbeiten"\s*\n?\s*onClick=\{\(\) => setPendingPermissionsLeave\(null\)\}/,
    'Weiter bearbeiten schliesst nur die Rueckfrage');
  assert.match(leaveDialog,
    /setPendingPermissionsLeave\(null\);[\s\S]*permissionsLeaveConfirmedRef\.current = true;[\s\S]*window\.history\.replaceState\(null, '',[\s\S]*pending\.run\(\);/,
    'Verwerfen loest History-Marker vor der Navigation');
  assert.match(app,
    /formSheetOpen\(\) && !permissionsLeaveConfirmedRef\.current/,
    'Teams-Navigation nach Verwerfen nicht durch Dialog blockiert');
  // Mobil tief gescrollt: Rueckfrage am Viewport statt Dokumentanfang.
  const sheet = readFileSync(new URL('../src/FormSheet.tsx', import.meta.url), 'utf8');
  assert.match(sheet, /createPortal\(content, document\.body\)/,
    'FormSheet-Portal an document.body');
  const sheetCss = readFileSync(new URL('../src/form-sheet.css', import.meta.url), 'utf8');
  assert.match(sheetCss,
    /\.form-sheet-overlay\{position:fixed;inset:0;top:0;left:0;width:100dvw;height:100dvh;/,
    'Overlay fest am Viewport');
  assert.match(sheetCss, /safe-area-inset-top/,
    'Safe-Area oben mobil');
  // Stationsbetrieb ohne stations.admin: Kuerzel-Feld gesperrt.
  assert.match(app, /disabled=\{busy \|\| !canAdmin\}/);
  assert.match(css, /\.admin-matrix-check\{[^}]*min-height:44px/);
  console.log('permissions view ui tests ok');
} finally {
  await server.close();
}
