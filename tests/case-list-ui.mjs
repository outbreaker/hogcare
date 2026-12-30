import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createServer } from 'vite';

const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
try {
  const { buildCaseListQuery, defaultCaseListFilters, defaultCasePhaseFilter, hasActiveCaseFilters, isStationDefaultActive, mergeCasePages, reloadCaseListPages, CASE_LIST_PAGE_SIZE } =
    await server.ssrLoadModule('/src/features/cases/case-list.ts');

  const empty = { search: '', status: '', stationId: '', assignment: '', phase: '' };
  assert.equal(buildCaseListQuery(1, empty, null),
    `api/case-assignments.php?tenantId=1&limit=${CASE_LIST_PAGE_SIZE}`);
  const filtered = buildCaseListQuery(2, {
    search: '  Innenpflege ', status: 'aktiv', stationId: '3', assignment: 'unassigned', phase: 'innen',
  }, { cursorIntakeAt: '2026-12-27T09:00:00', cursorCaseId: 42 });
  const params = new URLSearchParams(filtered.split('?')[1]);
  assert.equal(params.get('tenantId'), '2');
  assert.equal(params.get('search'), 'Innenpflege');
  assert.equal(params.get('status'), 'aktiv');
  assert.equal(params.get('stationId'), '3');
  assert.equal(params.get('assignment'), 'unassigned');
  assert.equal(params.get('phase'), 'innen');
  assert.equal(params.get('cursorIntakeAt'), '2026-12-27T09:00:00');
  assert.equal(params.get('cursorCaseId'), '42');

  assert.match(buildCaseListQuery(1, empty, null, 500), /limit=200/);
  assert.equal(hasActiveCaseFilters(empty), false);
  assert.equal(hasActiveCaseFilters({ ...empty, search: '  ' }), false);
  assert.equal(hasActiveCaseFilters({ ...empty, status: 'aktiv' }), true);
  // Rollen-Default Ort/Phase (#161): Leitung/Personal Station,
  // Admin/Paeppler/Tierarzt Alle Orte, Mehrfachrollen Union.
  assert.equal(defaultCasePhaseFilter(['stationsleitung']), 'station');
  assert.equal(defaultCasePhaseFilter(['stationspersonal']), 'station');
  assert.equal(defaultCasePhaseFilter(['admin']), '');
  assert.equal(defaultCasePhaseFilter(['innenpaeppler']), '');
  assert.equal(defaultCasePhaseFilter(['tierarzt']), '');
  assert.equal(defaultCasePhaseFilter(['admin', 'stationspersonal']), 'station');
  assert.equal(defaultCasePhaseFilter(['labor', 'innenpaeppler']), '');
  assert.deepEqual(defaultCaseListFilters(['stationsleitung']),
    { search: '', status: '', stationId: '', assignment: '', phase: 'station' });
  // Stations-Default ist keine Abweichung, Alle Orte bei Leitung schon.
  assert.equal(hasActiveCaseFilters(defaultCaseListFilters(['stationsleitung']), ['stationsleitung']), false);
  assert.equal(hasActiveCaseFilters(empty, ['stationsleitung']), true);
  assert.equal(hasActiveCaseFilters({ ...empty, phase: 'winterschlaf' }, ['admin']), true);
  // Sichtbare Kennzeichnung „Standard: Stations-Igel“ nur bei
  // unberührtem Rollen-Default. Manuelle Änderung löscht den
  // Marker dauerhaft, auch bei Rückkehr zu „Station“; manuelles
  // Station ohne Default-Rolle (Admin) ist nie ein Standard.
  assert.equal(isStationDefaultActive(
    defaultCaseListFilters(['stationsleitung']), ['stationsleitung'], true), true);
  assert.equal(isStationDefaultActive(
    defaultCaseListFilters(['admin', 'stationspersonal']),
    ['admin', 'stationspersonal'], true), true);
  assert.equal(isStationDefaultActive(
    { ...empty, phase: 'station' }, ['admin'], true), false);
  assert.equal(isStationDefaultActive(empty, ['stationsleitung'], true), false);
  assert.equal(isStationDefaultActive(
    { ...empty, phase: 'innen' }, ['stationspersonal'], false), false);
  // Weggewechselt und manuell zurück zu Station: kein Marker mehr.
  assert.equal(isStationDefaultActive(
    { ...empty, phase: 'station' }, ['stationsleitung'], false), false);
  // Aber „Filter zurücksetzen“ bleibt dann sichtbar, damit der
  // unberührte Rollen-Default wiederherstellbar ist (Copilot #172).
  assert.equal(hasActiveCaseFilters(
    { ...empty, phase: 'station' }, ['stationsleitung'], false), true);
  assert.equal(hasActiveCaseFilters(
    { ...empty, phase: 'station' }, ['stationspersonal'], false), true);
  // Unberührter Default: kein Reset nötig.
  assert.equal(hasActiveCaseFilters(
    defaultCaseListFilters(['stationsleitung']), ['stationsleitung'], true), false);
  // Ohne Stations-Default (Admin) erzeugt ein gelöschter Marker
  // allein keinen Reset-Button.
  assert.equal(hasActiveCaseFilters(empty, ['admin'], false), false);

  assert.deepEqual(
    mergeCasePages([{ id: 3 }, { id: 2 }], [{ id: 2 }, { id: 1 }]).map(item => item.id),
    [3, 2, 1], 'page merge dedupes overlap, keeps order');

  // Stiller Reload ueber 200 Faelle: alle sichtbaren Seiten per
  // Cursor, nichts faellt weg; Cursor bleibt fuer Weiterladen.
  const all = Array.from({ length: 260 }, (_, i) => ({ id: 260 - i }));
  const calls = [];
  const reloaded = await reloadCaseListPages(250, async (cursor, limit) => {
    calls.push({ cursor, limit });
    const start = cursor ? all.findIndex(item => item.id === cursor.cursorCaseId) + 1 : 0;
    const page = all.slice(start, start + limit);
    const last = page[page.length - 1];
    return { cases: page, nextCursor: start + limit < all.length
      ? { cursorIntakeAt: '2026-12-27T09:00:00', cursorCaseId: last.id } : null };
  });
  assert.equal(reloaded.cases.length, 250);
  assert.equal(reloaded.cases[249].id, 11);
  assert.deepEqual(calls.map(call => call.limit), [200, 50]);
  assert.equal(reloaded.nextCursor.cursorCaseId, 11);
  // Bestand geschrumpft: ohne Cursor sauber enden.
  const shrunk = await reloadCaseListPages(250, async () =>
    ({ cases: all.slice(0, 30), nextCursor: null }));
  assert.equal(shrunk.cases.length, 30);
  assert.equal(shrunk.nextCursor, null);

  const view = readFileSync('src/features/cases/CasesView.tsx', 'utf8');
  // Serverseitige Filter statt Client-Filter ueber max. 200 Zeilen.
  assert.match(view, /reloadCaseListPages\(cases\.length/);
  assert.match(view, /buildCaseListQuery\(tenant\.id, filters, nextCursor\)/);
  assert.doesNotMatch(view, /visibleCases/);
  assert.doesNotMatch(view, /höchstens 200 Fälle/);
  assert.match(view, /Weitere Fälle laden/);
  assert.match(view, /Filter zurücksetzen/);
  assert.match(view, /<label>Ort\/Phase/);
  for (const label of ['Alle Orte', 'Station', 'Innenpflege', 'Außenpflege',
    'Winterschlaf', 'Tierarzt', 'Nicht zugewiesen']) {
    assert.match(view, new RegExp(`>${label}</option>`), `phase option ${label}`);
  }
  assert.match(view, /defaultCaseListFilters\(roles\)/);
  assert.match(view, /isStationDefaultActive\(filters, roles, phaseDefaultUntouched\)/);
  assert.match(view, /hasActiveCaseFilters\(filters, roles, phaseDefaultUntouched\)/);
  // Manuelle Ort/Phase-Änderung löscht den Standard-Marker,
  // „Filter zurücksetzen“ stellt den unberührten Default her.
  assert.match(view, /setPhaseDefaultUntouched\(false\)/);
  assert.match(view, /setPhaseDefaultUntouched\(true\)/);
  assert.match(view, /Standard: Stations-Igel \(aktiv\)/);
  assert.match(view, /Gesamter Verein, unabhängig vom Filter/);
  assert.match(view, /Keine passenden Fälle gefunden\./);
  assert.match(view, /Noch keine Fälle vorhanden\./);
  // Kennzahlen/Kapazitaet nur aus summary (view_all), Zuweisungs-
  // filter nur fuer view_all-Rollen; Labor bekommt keine Liste.
  assert.match(view, /summary\.placeFree/);
  assert.match(view, /canViewAll && <label>Zuweisung/);
  // view_all aus tenant.permissions, keine hartkodierte Rollenliste.
  assert.match(view, /tenant\.permissions\.includes\('cases\.view_all'\)/);
  assert.doesNotMatch(view, /'stationsleitung', 'stationspersonal', 'tierarzt'/);
  const listRender = view.slice(view.indexOf('if (detailCaseId === null)'),
    view.indexOf('cases-print-root'));
  assert.doesNotMatch(listRender, /finder/i);
  assert.doesNotMatch(view, /confirm\(/);
  // #215: Falllisten-Badge nur bei offener entscheidungsbedürftiger
  // Auffälligkeit, mit Text/Anzahl statt nur Farbe.
  assert.match(view, /openAlertCount/);
  assert.match(view, /Auffälligkeit offen/);
  assert.match(view, /cases-alert-badge/);
  const casesCss = readFileSync('src/features/cases/cases.css', 'utf8');
  assert.match(casesCss, /\.cases-list li>div span\.cases-alert-badge\{/);
} finally {
  await server.close();
}
console.log('case list ui tests ok');

// Preview-Neuanstoß nach Deploy-Fehler.

// Preview-Neuanstoß nach Concurrency-Cancel.
