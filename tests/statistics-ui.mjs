import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createServer } from 'vite';

// Statistik-UI (#39): fehlende Daten nie als echte 0, Filter/Presets,
// keine Finder-Felder, Navigation nur mit statistics.view.
const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
try {
  const {
    formatCount, formatDays, formatPercent, monthLabel, formatPeriodDate,
    presetRange, statisticsUrl, isEmptyStatistics, closureLabel,
    validateStatisticsRange, emptyStatisticsNote,
  } = await server.ssrLoadModule('/src/features/statistics/StatisticsView.tsx');

  // Gezählte 0 bleibt 0, fehlende Datenbasis bleibt „keine Daten“.
  assert.equal(formatCount(0), '0');
  assert.equal(formatCount(1234), '1.234');
  assert.equal(formatCount(null), 'keine Daten');
  assert.equal(formatCount(undefined), 'keine Daten');
  assert.equal(formatDays(0), '0 Tage');
  assert.equal(formatDays(12.5), '12,5 Tage');
  assert.equal(formatDays(null), 'keine Daten');
  assert.equal(formatPercent(0).replace(/\u00a0/g, ' '), '0 %');
  assert.equal(formatPercent(0.625).replace(/\u00a0/g, ' '), '62,5 %');
  assert.equal(formatPercent(null), 'keine Daten');

  assert.equal(monthLabel('2026-01'), 'Januar 2026');
  assert.equal(monthLabel('kaputt'), 'kaputt');
  assert.equal(formatPeriodDate('2026-12-27'), '27.12.2026');
  assert.equal(closureLabel('auswilderung'), 'Auswilderung');
  assert.equal(closureLabel('tierarzt'), 'Übergabe an Tierarzt (historisch)');
  assert.equal(closureLabel('unbekannt'), 'Unbekannt');

  assert.deepEqual(presetRange('laufendes-jahr', '2026-12-27'),
    { from: '2026-01-01', to: '2026-12-27' });
  assert.deepEqual(presetRange('letztes-jahr', '2026-12-27'),
    { from: '2025-01-01', to: '2025-12-31' });
  assert.deepEqual(presetRange('letzte-30-tage', '2026-01-15'),
    { from: '2025-12-17', to: '2026-01-15' });

  // Station-Filter: API gibt stationId her, ohne Auswahl kein Parameter.
  assert.equal(statisticsUrl(1, '2026-01-01', '2026-12-27', null),
    'api/statistics.php?tenantId=1&from=2026-01-01&to=2026-12-27');
  assert.equal(statisticsUrl(1, '2026-01-01', '2026-12-27', 2),
    'api/statistics.php?tenantId=1&from=2026-01-01&to=2026-12-27&stationId=2');

  // Validierung: leerer/umgekehrter Zeitraum ist ein Formularfehler,
  // kein Ladefehler (kein Retry auf den alten Zeitraum).
  assert.equal(validateStatisticsRange('', '2026-12-27'),
    'Bitte Beginn und Ende des Zeitraums angeben.');
  assert.equal(validateStatisticsRange('2026-01-01', ''),
    'Bitte Beginn und Ende des Zeitraums angeben.');
  assert.equal(validateStatisticsRange('2026-12-27', '2026-01-01'),
    'Der Beginn darf nicht nach dem Ende liegen.');
  assert.equal(validateStatisticsRange('2026-01-01', '2026-01-01'), '');
  assert.equal(validateStatisticsRange('2026-01-01', '2026-12-27'), '');

  const empty = {
    admissions: { total: 0 }, closures: { total: 0 },
    diagnoses: { casesWithDiagnosis: 0 },
    medications: {
      ordersCreatedInPeriod: 0,
      administrations: { total: 0, unknownAdministeredAt: 0 },
    },
    costs: { status: 'not_captured', value: null },
  };
  assert.equal(isEmptyStatistics(empty), true);
  assert.equal(isEmptyStatistics({
    ...empty, admissions: { total: 1 },
  }), false);

  // Leer-Banner: Gaben ohne Zeitpunkt sind keinem Zeitraum zugeordnet
  // und dürfen dem Banner nicht widersprechen.
  assert.match(emptyStatisticsNote(empty),
    /dem Zeitraum zugeordnete Medikamente gezählt\.$/);
  const onlyUnknown = {
    ...empty,
    medications: {
      ordersCreatedInPeriod: 0,
      administrations: { total: 0, unknownAdministeredAt: 1 },
    },
  };
  assert.equal(isEmptyStatistics(onlyUnknown), true);
  assert.match(emptyStatisticsNote(onlyUnknown),
    /1 Medikamentengabe ohne Zeitpunkt ist keinem Zeitraum zugeordnet/);
  assert.match(emptyStatisticsNote({
    ...empty,
    medications: {
      ordersCreatedInPeriod: 0,
      administrations: { total: 0, unknownAdministeredAt: 3 },
    },
  }), /3 Medikamentengaben ohne Zeitpunkt sind keinem Zeitraum zugeordnet/);

  const view = readFileSync(
    new URL('../src/features/statistics/StatisticsView.tsx', import.meta.url), 'utf8');
  assert.doesNotMatch(view, /finderName|findLocation|finderContact|case_finder/);
  assert.doesNotMatch(view, /confirm\(/);
  assert.match(view, /keine Daten\/unbekannt/);
  assert.match(view, /Keine Daten im gewählten Zeitraum/);
  assert.match(view, /emptyStatisticsNote\(data\)/);
  assert.match(view, /Statistik wird geladen/);
  assert.match(view, /Statistik nicht verfügbar/);
  // Validierungsfehler getrennt vom Ladefehler: eigenes Banner ohne
  // Retry, alte Daten als zuletzt geladene Auswahl gekennzeichnet.
  // „Erneut versuchen“ gibt es nur einmal, im Ladefehler-Banner.
  assert.match(view, /validationError && <section[\s\S]*?Zeitraum prüfen/);
  assert.match(view, /Zuletzt geladene Auswahl/);
  assert.equal(view.match(/Erneut versuchen/g).length, 1);
  assert.match(view, /\{error && <section[\s\S]*?Erneut versuchen/);
  assert.match(view, /Alle Stationen/);
  assert.match(view, /Laufendes Jahr/);
  assert.match(view, /Auswilderungsquote/);
  assert.match(view, /Verweildauer \(Median\)/);
  assert.match(view, /Kosten/);
  // Kosten-Wert null darf nicht als 0 gerendert werden.
  assert.match(view, /data\.costs\.value === null/);

  const app = readFileSync(new URL('../src/App.tsx', import.meta.url), 'utf8');
  assert.match(app, /view: 'statistik', label: 'Statistik'.*permission: 'statistics\.view'/);
  assert.match(app, /activeView === 'statistik' && can\(tenant, 'statistics\.view'\)/);

  // Mobil-Navigation: neuer Eintrag muss speicherbar sein (Whitelist).
  const authLib = readFileSync(
    new URL('../public/api/auth-lib.php', import.meta.url), 'utf8');
  assert.match(authLib, /HOGCARE_MOBILE_NAV_VIEWS = \[[^\]]*'statistik'/);

  const css = readFileSync(
    new URL('../src/features/statistics/statistics.css', import.meta.url), 'utf8');
  assert.match(css, /@media\(max-width:640px\)[\s\S]*\.statistics-filter-fields\{grid-template-columns:1fr\}/);
  assert.match(css, /@media\(max-width:640px\)[\s\S]*\.cards\.statistics-cards\{grid-template-columns:1fr\}/);
  console.log('statistics ui tests ok');
} finally {
  await server.close();
}
