import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createServer } from 'vite';

const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
try {
  const { buildCaseListQuery, hasActiveCaseFilters, mergeCasePages, CASE_LIST_PAGE_SIZE } =
    await server.ssrLoadModule('/src/features/cases/case-list.ts');

  const empty = { search: '', status: '', stationId: '', assignment: '' };
  assert.equal(buildCaseListQuery(1, empty, null),
    `api/case-assignments.php?tenantId=1&limit=${CASE_LIST_PAGE_SIZE}`);
  const filtered = buildCaseListQuery(2, {
    search: '  Innenpflege ', status: 'aktiv', stationId: '3', assignment: 'unassigned',
  }, { cursorIntakeAt: '2026-12-27T09:00:00', cursorCaseId: 42 });
  const params = new URLSearchParams(filtered.split('?')[1]);
  assert.equal(params.get('tenantId'), '2');
  assert.equal(params.get('search'), 'Innenpflege');
  assert.equal(params.get('status'), 'aktiv');
  assert.equal(params.get('stationId'), '3');
  assert.equal(params.get('assignment'), 'unassigned');
  assert.equal(params.get('cursorIntakeAt'), '2026-12-27T09:00:00');
  assert.equal(params.get('cursorCaseId'), '42');

  assert.match(buildCaseListQuery(1, empty, null, 500), /limit=200/);
  assert.equal(hasActiveCaseFilters(empty), false);
  assert.equal(hasActiveCaseFilters({ ...empty, search: '  ' }), false);
  assert.equal(hasActiveCaseFilters({ ...empty, status: 'aktiv' }), true);

  assert.deepEqual(
    mergeCasePages([{ id: 3 }, { id: 2 }], [{ id: 2 }, { id: 1 }]).map(item => item.id),
    [3, 2, 1], 'page merge dedupes overlap, keeps order');

  const view = readFileSync('src/features/cases/CasesView.tsx', 'utf8');
  // Serverseitige Filter statt Client-Filter ueber max. 200 Zeilen.
  assert.match(view, /buildCaseListQuery\(tenant\.id, filters, null, limit\)/);
  assert.match(view, /buildCaseListQuery\(tenant\.id, filters, nextCursor\)/);
  assert.doesNotMatch(view, /visibleCases/);
  assert.doesNotMatch(view, /höchstens 200 Fälle/);
  assert.match(view, /Weitere Fälle laden/);
  assert.match(view, /Filter zurücksetzen/);
  assert.match(view, /Keine passenden Fälle gefunden\./);
  assert.match(view, /Noch keine Fälle vorhanden\./);
  // Kennzahlen/Kapazitaet nur aus summary (view_all), Zuweisungs-
  // filter nur fuer view_all-Rollen; Labor bekommt keine Liste.
  assert.match(view, /summary\.placeFree/);
  assert.match(view, /canViewAll && <label>Zuweisung/);
  const listRender = view.slice(view.indexOf('if (detailCaseId === null)'),
    view.indexOf('cases-print-root'));
  assert.doesNotMatch(listRender, /finder/i);
  assert.doesNotMatch(view, /confirm\(/);
} finally {
  await server.close();
}
console.log('case list ui tests ok');
