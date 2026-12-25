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
  console.log('team UI tests ok');
} finally {
  await server.close();
}
