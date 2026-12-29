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
  // Erfassungs-Buttons stehen in der Pflege-Aktionsleiste
  // (CasesView, #207), nicht mehr im Verlauf selbst.
  const care = render(['innenpaeppler']);
  for (const label of ['Gewicht', 'Fütterung', 'Beobachtung', 'Urin', 'Kot']) {
    assert.doesNotMatch(care, new RegExp(`>${label}</button>`));
  }
  assert.match(care, /Pflege-Aktionsleiste/);
  const closed = render(['stationspersonal'], true);
  assert.match(closed, /nur lesbar/);
  // Zeitraumfilter Default letzte 5 Tage, aktiv sichtbar (#207).
  assert.match(care, /Aktiver Zeitraum: letzte 5 Tage/);
  assert.match(care, /<option value="5" selected="">Letzte 5 Tage<\/option>/);
  assert.match(care, /Verlauf wird geladen/);
  // Gewichtskurve im Pflege-Tab (#207), nicht im Verlauf selbst.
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
  // Öffnen per Event aus der Aktionsleiste, nur eigene Referenz
  // und erlaubte Art; Zeitraumfilter clientseitig auf Wandzeiten.
  assert.match(component, /HISTORY_OPEN_EVENT = 'hogcare:case-history-open'/);
  assert.match(component, /detail\?\.tenantId === tenantId && detail\?\.caseId === caseId/);
  assert.match(component, /types\.includes\(detail\.type\)/);
  assert.match(component, /const \[periodDays, setPeriodDays\] = useState\('5'\);/);
  assert.match(cases, /cases-care-actions/);
  console.log('history UI tests ok');
} finally {
  await server.close();
}
