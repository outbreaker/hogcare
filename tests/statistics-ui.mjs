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
    validateStatisticsRange, emptyStatisticsNote, pluralize,
  } = await server.ssrLoadModule('/src/features/statistics/StatisticsView.tsx');

  // Gezählte 0 bleibt 0, fehlende Datenbasis bleibt „keine Daten“.
  assert.equal(formatCount(0), '0');
  assert.equal(formatCount(1234), '1.234');
  assert.equal(formatCount(null), 'keine Daten');
  assert.equal(formatCount(undefined), 'keine Daten');
  assert.equal(formatDays(0), '0 Tage');
  assert.equal(formatDays(1), '1 Tag');
  assert.equal(formatDays(12.5), '12,5 Tage');
  assert.equal(formatDays(null), 'keine Daten');
  assert.equal(formatPercent(0).replace(/\u00a0/g, ' '), '0 %');
  assert.equal(formatPercent(0.625).replace(/\u00a0/g, ' '), '62,5 %');
  assert.equal(formatPercent(null), 'keine Daten');

  // Singular nur bei genau 1, Plural bei 0 und >1.
  assert.equal(pluralize(1, 'Aufnahme', 'Aufnahmen'), 'Aufnahme');
  assert.equal(pluralize(21, 'Aufnahme', 'Aufnahmen'), 'Aufnahmen');
  assert.equal(pluralize(0, 'Abschluss', 'Abschlüsse'), 'Abschlüsse');
  assert.equal(pluralize(6, 'Abschluss', 'Abschlüsse'), 'Abschlüsse');
  assert.equal(pluralize(1, 'Eintrag', 'Einträge'), 'Eintrag');
  assert.equal(pluralize(2, 'Eintrag', 'Einträge'), 'Einträge');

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
  // 5-Jahres-Maximum wie die API: [Beginn, Beginn + 5 Jahre), Ende also
  // spätestens Beginn + 5 Jahre − 1 Tag; darüber Formularfehler statt 422.
  assert.equal(validateStatisticsRange('2021-01-01', '2025-12-31'), '');
  assert.equal(validateStatisticsRange('2021-01-01', '2026-01-01'),
    'Der Zeitraum ist zu lang (höchstens 5 Jahre).');
  assert.equal(validateStatisticsRange('2021-06-15', '2026-06-14'), '');
  assert.equal(validateStatisticsRange('2021-06-15', '2026-06-15'),
    'Der Zeitraum ist zu lang (höchstens 5 Jahre).');
  // Schaltjahr: 29.02.2024 + 5 Jahre läuft wie in PHP auf 01.03.2029 über,
  // spätestes Ende daher 28.02.2029.
  assert.equal(validateStatisticsRange('2024-02-29', '2029-02-28'), '');
  assert.equal(validateStatisticsRange('2024-02-29', '2029-03-01'),
    'Der Zeitraum ist zu lang (höchstens 5 Jahre).');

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
  // Bei Validierungsfehler wird ein bestehender Ladefehler gelöscht,
  // damit nicht beide Banner (inkl. Retry) gleichzeitig erscheinen.
  assert.match(view,
    /if \(invalid\) \{[\s\S]*?setError\(''\);[\s\S]*?setValidationError\(invalid\);[\s\S]*?return;/);
  assert.match(view, /Zuletzt geladene Auswahl/);
  assert.equal(view.match(/Erneut versuchen/g).length, 1);
  assert.match(view, /\{error && <section[\s\S]*?Erneut versuchen/);
  assert.match(view, /Alle Stationen/);
  assert.match(view, /Laufendes Jahr/);
  assert.match(view, /Auswilderungsquote/);
  // Karten-Beschriftungen und Diagnose-Einträge mit Singular/Plural,
  // keine fest verdrahteten Singular-/Pluralformen mehr.
  assert.match(view, /pluralize\(data\.admissions\.total, 'Aufnahme', 'Aufnahmen'\)/);
  assert.match(view, /pluralize\(data\.closures\.total, 'Abschluss', 'Abschlüsse'\)/);
  assert.match(view, /pluralize\(row\.entryCount, 'Eintrag', 'Einträge'\)/);
  assert.doesNotMatch(view, /<p>Aufnahme im Zeitraum<\/p>/);
  assert.doesNotMatch(view, /<p>Abschluss im Zeitraum<\/p>/);
  assert.doesNotMatch(view, /\} Einträge\)/);
  // Diagnosen-Häufigkeit über Zeit: unterschiedliche Fälle je
  // Monat/Diagnose, Zählweise benannt, leer = keine Daten statt 0.
  assert.match(view, /Diagnosen je Monat/);
  assert.match(view, /unterschiedliche Fälle je/);
  assert.match(view, /Monate ohne Katalog-Diagnose werden nicht als/);
  assert.match(view, /data\.diagnoses\.byMonth\.length === 0/);
  assert.match(view, /Keine Daten: keine Katalog-Diagnosen im Zeitraum gezählt/);
  assert.match(view, /monthLabel\(month\.month\)/);
  assert.match(view, /pluralize\(row\.caseCount, 'Fall', 'Fälle'\)/);
  assert.match(view, /Verweildauer \(Median\)/);
  assert.match(view, /Kosten/);
  // Kosten-Wert null darf nicht als 0 gerendert werden.
  assert.match(view, /data\.costs\.value === null/);

  const app = readFileSync(new URL('../src/App.tsx', import.meta.url), 'utf8');
  assert.match(app, /view: 'statistik', label: 'Statistik'.*permission: 'statistics\.view'/);
  assert.match(app, /activeView === 'statistik' && \(can\(tenant, 'statistics\.view'\)/);

  // Mobil-Navigation: neuer Eintrag muss speicherbar sein (Whitelist).
  const authLib = readFileSync(
    new URL('../public/api/auth-lib.php', import.meta.url), 'utf8');
  assert.match(authLib, /HOGCARE_MOBILE_NAV_VIEWS = \[[^\]]*'statistik'/);

  const css = readFileSync(
    new URL('../src/features/statistics/statistics.css', import.meta.url), 'utf8');
  assert.match(css, /@media\(max-width:640px\)[\s\S]*\.statistics-filter-fields\{grid-template-columns:1fr\}/);
  assert.match(css, /@media\(max-width:640px\)[\s\S]*\.cards\.statistics-cards\{grid-template-columns:1fr\}/);
  // Kartenüberschriften („Auswilderungsquote“) nicht mitten im Wort
  // umbrechen: globales overflow-wrap:anywhere überschreiben,
  // nur deutsche Silbentrennung zulassen.
  assert.match(css,
    /\.statistics-cards \.card h3\{overflow-wrap:normal;word-break:normal;hyphens:auto\}/);
  console.log('statistics ui tests ok');
} finally {
  await server.close();
}

// Vorschau-Neuanstoß.
