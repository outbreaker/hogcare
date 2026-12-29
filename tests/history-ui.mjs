import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { createServer } from 'vite';

const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
try {
  const { default: HistoryView, WeightCurveOverview } = await server.ssrLoadModule('/src/features/history/HistoryView.tsx');
  const render = (roles, closed = false) => renderToStaticMarkup(React.createElement(HistoryView, {
    tenantId: 1, caseId: 2, csrfToken: 'test', onCsrfToken: () => {}, roles, closed,
  }));
  const care = render(['innenpaeppler']);
  for (const label of ['Gewicht', 'Fütterung', 'Beobachtung', 'Urin', 'Kot']) {
    assert.match(care, new RegExp(`>${label}</button>`));
  }
  const vet = render(['tierarzt']);
  assert.match(vet, />Beobachtung<\/button>/);
  assert.doesNotMatch(vet, />Gewicht<\/button>/);
  assert.match(render(['tierarzt', 'innenpaeppler']), />Gewicht<\/button>/);
  const lab = render(['labor']);
  assert.doesNotMatch(lab, />Beobachtung<\/button>/);
  assert.doesNotMatch(lab, />Gewicht<\/button>/);
  const closed = render(['stationspersonal'], true);
  assert.match(closed, /nur lesbar/);
  assert.doesNotMatch(closed, />Gewicht<\/button>/);
  assert.match(care, /Verlauf wird geladen/);
  // Gewichtskurve in der Übersicht (#185), nicht im Verlauf.
  assert.doesNotMatch(care, /Gewichtskurve/);
  const curve = renderToStaticMarkup(React.createElement(WeightCurveOverview, {
    tenantId: 1, caseId: 2,
  }));
  assert.match(curve, /Gewichtskurve wird geladen/);

  const component = readFileSync('src/features/history/HistoryView.tsx', 'utf8');
  const app = readFileSync('src/App.tsx', 'utf8');
  const cases = readFileSync('src/features/cases/CasesView.tsx', 'utf8');
  assert.match(app, /key=\{`\$\{tenant\.id\}-\$\{caseId\}`\}/);
  assert.match(cases, /detail.id === detailCaseId && renderHistory/);
  assert.match(component, /savingRef\.current/);
  assert.match(component, /pending\.current\.payload !== fingerprint/);
  assert.match(component, /cursorOccurredAt.*next\.cursorOccurredAt/);
  assert.match(component, /cursorId.*next\.cursorId/);
  assert.match(component, /entry\.isHead/);
  assert.match(component, /correctsEntryId = form\.target\.id/);
  assert.match(component, /correctionReason = draft\.correctionReason/);
  assert.match(component, /generation !== request\.current/);
  assert.match(component, /X-CSRF-Token/);
  assert.match(component, /'X-HogCare-Request': '1'/);
  assert.match(component, /send\(fresh\.csrfToken\)/);
  assert.match(component, /form\.kind !== 'void'\) payload\.occurredAt/);
  assert.match(component, /disabled=\{saving \|\| uncertain\}/);
  assert.doesNotMatch(component, /method: '(?:PUT|PATCH|DELETE)'/);
  console.log('history UI tests ok');
} finally {
  await server.close();
}
