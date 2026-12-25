import assert from 'node:assert/strict';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { createServer } from 'vite';

const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
try {
  const { MembersList } = await server.ssrLoadModule('/src/features/admin/MembersView.tsx');
  const member = (overrides = {}) => ({
    id: 2, userId: 2, displayName: 'Testperson', email: 'test@example.invalid',
    isActive: true, isOffboarded: false, canReactivate: true, roles: ['stationspersonal'],
    teams: [{ id: 1, name: 'Team Nord', teamRole: 'leader' }],
    cases: [{ id: 1, caseNumber: '2026-TEST-1' }],
    shifts: [{ id: 1, slotId: 1, date: '2026-12-31', label: 'Frühdienst' }],
    ...overrides,
  });
  const render = (members, props = {}) => renderToStaticMarkup(React.createElement(MembersList, {
    members, viewerId: 1, isAdmin: true, onAction: () => {}, ...props,
  }));
  const active = render([member()]);
  assert.match(active, />Aktiv</);
  assert.match(active, />Deaktivieren<\/button>/);
  assert.match(active, />Offboarding durchführen<\/button>/);
  assert.doesNotMatch(active, />Reaktivieren<\/button>/);
  for (const text of ['2026-TEST-1', '31.12.2026', 'Frühdienst', 'Team Nord', 'Teamleitung']) {
    assert.ok(active.includes(text), text);
  }
  const inactive = render([member({ isActive: false })]);
  assert.match(inactive, />Deaktiviert</);
  assert.match(inactive, />Reaktivieren<\/button>/);
  assert.match(inactive, />Offboarding durchführen<\/button>/);
  assert.match(inactive, /Teamfunktionen sind derzeit inaktiv/);
  const offboarded = render([member({ userId: null, isActive: false, isOffboarded: true, email: null, roles: [] })]);
  assert.match(offboarded, />Ausgeschieden</);
  assert.doesNotMatch(offboarded, /<button/);
  assert.match(offboarded, /2026-TEST-1/);
  assert.match(offboarded, /Team Nord/);
  assert.match(offboarded, /Teamfunktionen sind beendet/);
  assert.match(render([]), /Keine Mitglieder vorhanden/);
  const self = render([member({ userId: 1 })]);
  assert.match(self, /eigene Mitgliedschaft/);
  assert.match(self, /disabled="">Deaktivieren/);
  assert.match(self, /disabled="">Offboarding durchführen/);
  const lastAdmin = render([member({ roles: ['admin'] })]);
  assert.match(lastAdmin, /letzte aktive Admin/);
  assert.match(lastAdmin, /disabled="">Offboarding durchführen/);
  const manager = render([member({ roles: ['admin'], isActive: false })], { isAdmin: false });
  assert.match(manager, /Nur Admins/);
  assert.doesNotMatch(manager, />Reaktivieren<\/button>/);
  const unavailable = render([member({ isActive: false, canReactivate: false })]);
  assert.match(unavailable, /Reaktivierung ist derzeit nicht möglich/);
  assert.doesNotMatch(unavailable, />Reaktivieren<\/button>/);
  assert.doesNotMatch(render([member({ roles: ['admin'] }), member({ id: 3, userId: 3, roles: ['admin'] })]), /letzte aktive Admin/);
  console.log('members UI tests ok');
} finally {
  await server.close();
}
