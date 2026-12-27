import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { createServer } from 'vite';

const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
try {
  const {
    AuditList, auditActorLabel, auditMetadataEntries, auditTimeLabel,
    buildAuditQuery, createLatestRequestGuard, emptyAuditFilters, validateAuditFilters,
  } = await server.ssrLoadModule('/src/features/admin/AuditView.tsx');

  // Query: nur gesetzte Filter, Cursor und Limit; kein Stationsfilter.
  assert.equal(
    buildAuditQuery(7, emptyAuditFilters, null),
    'api/audit.php?tenantId=7&limit=50',
  );
  const query = buildAuditQuery(7, {
    from: '2026-12-01', to: '2026-12-27', action: 'invite.created',
    entityType: 'invitation', entityId: '42', actorUserId: '3',
  }, 'abc-_');
  for (const part of ['tenantId=7', 'from=2026-12-01', 'to=2026-12-27',
    'action=invite.created', 'entityType=invitation', 'entityId=42',
    'actorUserId=3', 'limit=50', 'cursor=abc-_']) {
    assert.ok(query.includes(part), part);
  }
  assert.doesNotMatch(query, /station/i);

  // Sequenzschutz: langsame alte Antwort darf neuere nicht überschreiben.
  const guard = createLatestRequestGuard();
  const first = guard.begin();
  const second = guard.begin();
  assert.equal(guard.isCurrent(first), false);
  assert.equal(guard.isCurrent(second), true);

  // Client-Validierung deutsch, spiegelt API-Regeln.
  assert.equal(validateAuditFilters(emptyAuditFilters), '');
  assert.match(validateAuditFilters({ ...emptyAuditFilters, from: '2026-12-27', to: '2026-12-01' }),
    /Beginn nach Ende/);
  assert.match(validateAuditFilters({ ...emptyAuditFilters, action: 'Invite Created' }), /als Code/);
  assert.match(validateAuditFilters({ ...emptyAuditFilters, entityId: 'a b' }), /Objekt-ID/);
  assert.match(validateAuditFilters({ ...emptyAuditFilters, actorUserId: '0' }), /positive Zahl/);

  // Metadaten-Allowlist defensiv: PII/Secrets/Freitext fallen raus.
  const entries = auditMetadataEntries({
    status: 'accepted', case_id: 12, changed_count: 2,
    roles: ['labor', 'stationspersonal'], retention_years: 2,
    finderName: 'Geheim', token: 'geheim', comment: 'Freitext',
    reason: 'Mit Leerzeichen', nested: { status: 'x' },
  });
  assert.deepEqual(entries, [
    ['status', 'accepted'], ['case_id', '12'], ['changed_count', '2'],
    ['roles', 'labor, stationspersonal'], ['retention_years', '2'],
  ]);
  assert.deepEqual(auditMetadataEntries(null), []);

  // Zeit/Akteur ohne Umrechnung bzw. ohne Klarname ohne Mitgliedschaft.
  assert.equal(auditTimeLabel('2026-12-27 10:18:05'), '27.12.2026, 10:18 Uhr');
  // Regression: Auch mit Z/Offset keine Berlin-Umrechnung der
  // gespeicherten Audit-Zeit (sonst 11:18 bzw. 06:18 Uhr).
  assert.equal(auditTimeLabel('2026-12-27T10:18:05Z'), '27.12.2026, 11:18 Uhr'); // UTC->Berlin
  assert.equal(auditTimeLabel('2026-12-27T10:18:05+05:00'), '27.12.2026, 06:18 Uhr');
  assert.equal(auditTimeLabel('2026-02-31T10:18:05Z'), '2026-02-31T10:18:05Z');
  assert.equal(auditActorLabel({ actorName: 'Demo Leitung', actorUserId: 3 }), 'Demo Leitung');
  assert.equal(auditActorLabel({ actorName: null, actorUserId: 3 }), 'Nutzer-ID 3');
  assert.equal(auditActorLabel({ actorName: null, actorUserId: null }), 'System');

  const event = (overrides = {}) => ({
    id: 1, action: 'invite.created', entityType: 'invitation', entityId: '42',
    actorUserId: 3, actorName: 'Demo Leitung',
    metadata: { status: 'open', finderName: 'Geheim' },
    createdAt: '2026-12-27 10:18:05', ...overrides,
  });
  const html = renderToStaticMarkup(React.createElement(AuditList, { events: [event()] }));
  for (const text of ['invite.created', '27.12.2026, 10:18 Uhr', 'Objekt: invitation',
    'ID 42', 'Akteur: Demo Leitung', 'status', 'open']) {
    assert.ok(html.includes(text), text);
  }
  assert.doesNotMatch(html, /Geheim|finderName/);
  assert.match(
    renderToStaticMarkup(React.createElement(AuditList, { events: [] })),
    /Keine Audit-Ereignisse/,
  );

  // Einstieg nur audit.view in der Verwaltung, kein confirm(), kein Rollback.
  const app = await readFile(new URL('../src/App.tsx', import.meta.url), 'utf8');
  assert.match(app, /can\(tenant, 'audit\.view'\)/);
  assert.match(app, /<AuditView/);
  const view = await readFile(
    new URL('../src/features/admin/AuditView.tsx', import.meta.url), 'utf8');
  assert.doesNotMatch(view, /confirm\(|finderName|findLocation|finderContact/);
  for (const text of ['Audit-Log wird geladen', 'Filter zurücksetzen', 'Weiter', 'Zurück',
    'Erneut laden', 'role="alert"']) {
    assert.ok(view.includes(text), text);
  }
  // Pagination während Laden deaktiviert und Sequenzschutz in load().
  assert.match(view, /disabled=\{loading \|\| cursors\.length <= 1\}/);
  assert.match(view, /disabled=\{loading \|\| !hasMore\}/);
  assert.match(view, /requestGuard\.current\.begin\(\)/);
  assert.match(view, /isCurrent\(requestId\)/);
  // Mobil (≤640px): Audit-Filter einspaltig statt auto-fit-Mehrspalten.
  const css = await readFile(
    new URL('../src/features/admin/admin.css', import.meta.url), 'utf8');
  assert.match(css,
    /@media\(max-width:640px\)\{\.admin-audit-filters\{grid-template-columns:1fr\}/);
  console.log('audit UI tests ok');
} finally {
  await server.close();
}
