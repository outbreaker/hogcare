import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { createServer } from 'vite';

const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
try {
  const { default: CaseAlerts, AlertsOverview, ALERT_CATEGORIES, ALERT_DECISIONS, formatAlertTime } =
    await server.ssrLoadModule('/src/features/alerts/CaseAlerts.tsx');
  assert.deepEqual(ALERT_CATEGORIES.map(([value]) => value),
    ['verschlechterung', 'futterverweigerung', 'verletzt', 'rueckkehrbedarf', 'sonstige']);
  assert.deepEqual(ALERT_DECISIONS.map(([value]) => value),
    ['rueckkehr', 'tierarzt', 'weiterleitung', 'keine_aenderung']);
  assert.equal(formatAlertTime('2026-12-26T09:05:00'), '26.12.2026, 09:05');

  const base = { tenantId: 1, csrfToken: 'test', onCsrfToken: () => {} };
  const detail = renderToStaticMarkup(React.createElement(CaseAlerts, {
    ...base, caseId: 2, closed: false, roles: ['innenpaeppler'],
  }));
  assert.match(detail, /Auffälligkeitsmeldungen/);
  const closed = renderToStaticMarkup(React.createElement(CaseAlerts, {
    ...base, caseId: 2, closed: true, roles: ['stationspersonal'],
  }));
  assert.match(closed, /abgeschlossen/);
  const overview = renderToStaticMarkup(React.createElement(AlertsOverview, {
    ...base, roles: ['stationspersonal'], onOpenCase: () => {},
  }));
  assert.match(overview, /Offene Auffälligkeitsmeldungen/);
  const own = renderToStaticMarkup(React.createElement(AlertsOverview, {
    ...base, roles: ['innenpaeppler'], onOpenCase: () => {},
  }));
  assert.match(own, /Meine Auffälligkeitsmeldungen/);
  const lab = renderToStaticMarkup(React.createElement(AlertsOverview, {
    ...base, roles: ['labor'], onOpenCase: () => {},
  }));
  assert.equal(lab, '', 'Labor sieht keine Meldungsliste');

  const component = readFileSync('src/features/alerts/CaseAlerts.tsx', 'utf8');
  const app = readFileSync('src/App.tsx', 'utf8');
  assert.match(app, /<CaseAlerts/);
  assert.match(app, /<AlertsOverview/);
  assert.match(component, /X-CSRF-Token/);
  assert.doesNotMatch(component, /confirm\(/);
  assert.doesNotMatch(component, /finder/i);
  assert.match(component, /canWithdraw/);
  assert.match(component, /reporterMembershipId === viewerMembershipId/);
  assert.match(component, /phaseOptions\.length > 1[\s\S]*?required/);
} finally {
  await server.close();
}
console.log('case alerts ui tests ok');
