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
  console.log('statistics settings ui tests ok');
} finally {
  await server.close();
}
