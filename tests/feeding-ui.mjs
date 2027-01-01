import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { createServer } from 'vite';

const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
try {
  const { default: WeightChart, weightChartGeometry } =
    await server.ssrLoadModule('/src/features/history/WeightChart.tsx');
  const empty = renderToStaticMarkup(React.createElement(WeightChart, { points: [], loading: false }));
  assert.match(empty, /Noch keine Gewichtseinträge/);
  const single = renderToStaticMarkup(React.createElement(WeightChart, {
    points: [{ occurredAt: '2026-12-20T09:00:00', weightGrams: 420 }], loading: false,
  }));
  assert.match(single, /420 g/);
  assert.doesNotMatch(single, /<polyline/);
  const chart = weightChartGeometry([
    { occurredAt: '2026-12-22T09:00:00', weightGrams: 450 },
    { occurredAt: '2026-12-20T09:00:00', weightGrams: 400 },
  ]);
  assert.equal(chart.points[0].weightGrams, 400, 'chronologisch sortiert');
  assert.ok(chart.points[1].x > chart.points[0].x, 'x steigt mit Zeit');
  assert.ok(chart.points[1].y < chart.points[0].y, 'y sinkt bei mehr Gewicht');

  const { default: FeedingPlan, FeedingOverview, formatAmount } =
    await server.ssrLoadModule('/src/features/feeding/FeedingPlan.tsx');
  assert.equal(formatAmount('12.500', 'g'), '12,5 g');
  assert.equal(formatAmount('120', 'g'), '120 g');
  assert.equal(formatAmount('100.000', 'g'), '100 g');
  assert.equal(formatAmount('0.500', 'ml'), '0,5 ml');
  const render = (roles, closed = false) => renderToStaticMarkup(React.createElement(FeedingPlan, {
    tenantId: 1, caseId: 2, csrfToken: 'test', onCsrfToken: () => {}, roles, closed,
  }));
  assert.match(render(['stationspersonal']), /Fütterungsplan wird geladen/);
  assert.match(render(['innenpaeppler']), /Fütterungsplan/);
  assert.match(render(['stationspersonal'], true), /nur lesbar/);
  const overview = renderToStaticMarkup(React.createElement(FeedingOverview, {
    tenantId: 1, returnReloadCounter: 0, onOpenCase: () => {},
  }));
  assert.match(overview, /Fütterungspläne und Gewichte/);

  const component = readFileSync('src/features/feeding/FeedingPlan.tsx', 'utf8');
  const app = readFileSync('src/App.tsx', 'utf8');
  assert.match(app, /FeedingOverview/);
  // Copilot: Übersicht erhält den Rückkehr-Reload der Tagesliste,
  // sonst bleiben Plan/Gewicht nach Akten-Rückkehr veraltet.
  assert.match(app, /<FeedingOverview key=\{tenant\.id\} tenantId=\{tenant\.id\}\s*returnReloadCounter=\{taskListReturnReload\}/);
  assert.match(component, /returnReloadCounter: number;/);
  assert.match(component, /\}, \[tenantId, attempt, returnReloadCounter\]\);/);
  assert.match(component, /if \(loadedTenantRef\.current !== tenantId\) setLoading\(true\);/);
  assert.match(app, /<FeedingPlan/);
  // #185: Plan-Formular im FormSheet-Overlay, Fehler im Formular.
  assert.match(component, /import FormSheet from '..\/..\/FormSheet'/);
  assert.match(component, /<FormSheet open/);
  assert.match(component, /dirty=\{JSON\.stringify\(draft\) !== JSON\.stringify\(initialDraft\)\}/);
  assert.match(component, /busy=\{saving\} buttonDisplayMode=\{buttonDisplayMode\}/);
  assert.match(component, /form-sheet-cancel-action/);
  assert.match(app, /buttonDisplayMode=\{buttonDisplayMode\}\s*\/>\s*<WeightCurveOverview/);
  // #176 Scheibe 3: 409 verwirft den Entwurf nicht mehr.
  assert.doesNotMatch(component, /status === 409\) \{\s*setForm\(null\)/);
  assert.match(component, /Entwurf nicht still verwerfen/);
  assert.match(component, /setFormError\(e instanceof Error/);
  // Copilot PR #251: fehlgeschlagener Reload nach 409 leert den
  // letzten bekannten Plan nicht und sperrt Aktionen bis zum
  // erfolgreichen Reload, sonst wäre "anlegen" trotz Plan möglich.
  assert.match(component, /if \(loadedKey\.current !== key\) \{ setEntries\(\[\]\); setEffective\(null\); \}/);
  assert.match(component, /!closed && writeRole && canWrite && !form && !loading && !error/);
  assert.match(component, /const refreshed = await load\(\);/);
  assert.match(component, /erst neu laden, bevor ein neuer Plan angelegt/);
  assert.match(component, /X-CSRF-Token/);
  assert.doesNotMatch(component, /confirm\(/);
  assert.doesNotMatch(component, /method: '(?:PUT|PATCH|DELETE)'/);
  console.log('feeding UI tests ok');
} finally {
  await server.close();
}
