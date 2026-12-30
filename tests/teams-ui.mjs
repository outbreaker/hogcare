import assert from 'node:assert/strict';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { createServer } from 'vite';

const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
try {
  const { TeamMemberRow } = await server.ssrLoadModule('/src/TeamsView.tsx');
  const render = (isRoleActive, canManage) => renderToStaticMarkup(React.createElement(TeamMemberRow, {
    member: { membershipId: 2, displayName: 'Demo', teamRole: 'leader', isRoleActive },
    teamId: 1, canManage, busy: false, act: () => {},
  }));
  const active = render(true, true);
  assert.match(active, /<select/);
  assert.doesNotMatch(active, /Bisherige Teamrolle/);
  const inactive = render(false, true);
  assert.match(inactive, /Bisherige Teamrolle \(inaktiv\): Teamleiter/);
  assert.doesNotMatch(inactive, /<select/);
  assert.match(inactive, /Entfernen/);
  assert.match(render(false, false), /Bisherige Teamrolle \(inaktiv\): Teamleiter/);
  const { CapacityBar } = await server.ssrLoadModule('/src/TeamsView.tsx');
  const bar = renderToStaticMarkup(React.createElement(CapacityBar, {
    label: 'Innenplätze', counts: { capacity: 4, occupied: 1, free: 3 },
  }));
  assert.match(bar, /3 frei · 1 von 4 belegt/);
  assert.match(bar, /width:25%/);
  const { readFileSync } = await import('node:fs');
  const view = readFileSync(new URL('../src/TeamsView.tsx', import.meta.url), 'utf8');
  const css = readFileSync(new URL('../src/styles.css', import.meta.url), 'utf8');
  assert.match(view, /team-avatar/);
  assert.match(view, /Leitung: <strong>/);
  assert.match(view, /Ohne Team \(/);
  assert.match(view, /Keine Teamleitung/);
  assert.match(css, /\.capacity-bar\{/);
  assert.match(css, /\.team-card-meta\{[^}]*overflow-wrap:normal/);
  console.log('team UI tests ok');
} finally {
  await server.close();
}
