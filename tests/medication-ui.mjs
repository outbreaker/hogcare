import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { createServer } from 'vite';

process.env.TZ = 'Pacific/Honolulu';
const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
try {
  const { MedicationSection, MedicationWarnings, MedicationSubmitFeedback, medicationFailure, medicationInstant,
    medicationReasonRequired, medicationDefaultAdministrationTime,
    MedicationOverviewSummary, medicationOverviewItems } =
    await server.ssrLoadModule('/src/features/cases/MedicationSection.tsx');
  assert.equal(medicationInstant('2026-03-01T12:34'), '2026-03-01T11:34:00Z');
  assert.equal(medicationInstant('2026-07-01T12:34'), '2026-07-01T10:34:00Z');
  assert.throws(() => medicationInstant('2026-03-29T02:30'), /Zeitumstellung/);
  const shiftedStart = medicationInstant('2026-03-29T02:30', '', true);
  assert.equal(shiftedStart, '2026-03-29T01:00:00Z');
  assert.equal(medicationInstant('2026-03-29T02:30', '', true), shiftedStart);
  assert.equal(medicationInstant('2026-03-29T03:00', '', true), '2026-03-29T01:00:00Z');
  assert.throws(() => medicationInstant('2026-10-25T02:30'), /zweimal/);
  assert.equal(medicationInstant('2026-10-25T02:30', '120'), '2026-10-25T00:30:00Z');
  assert.equal(medicationInstant('2026-10-25T02:30', '60'), '2026-10-25T01:30:00Z');
  assert.throws(() => medicationInstant('invalid'), /gültigen Berliner Zeitpunkt/);
  assert.equal(medicationDefaultAdministrationTime('gegeben', '2026-03-01T11:34:00Z', undefined, new Date('2026-03-01T12:00:00Z')), '2026-03-01T12:34');
  assert.equal(medicationDefaultAdministrationTime('vergessen', '2026-03-01T11:34:00Z', undefined, new Date('2026-03-01T12:00:00Z')), '2026-03-01T13:00');
  assert.equal(medicationDefaultAdministrationTime('gegeben', '2026-03-01T11:34:00Z', '2026-03-01T11:40:00Z'), '2026-03-01T12:40');
  for (const status of ['vergessen', 'verspaetet', 'abgelehnt']) {
    assert.equal(medicationReasonRequired('event', status), true);
    assert.equal(medicationReasonRequired('correction', status), true);
  }
  assert.equal(medicationReasonRequired('event', 'gegeben'), false);
  assert.equal(medicationReasonRequired('correction', 'gegeben'), true);
  const schedule = { name: 'Testpräparat', dosage: '1,2', unit: 'ml', application: 'oral',
    intervalMinutes: 60, startsAt: '2020-01-01T00:00:00Z', endsAt: '2020-01-02T00:00:00Z', reason: 'Test',
    weightGramsContext: 850 };
  const record = { id: 1, action: 'order', data: schedule, authorName: 'Demo', authorMembershipId: 9, recordedAt: '2019-12-31T23:00:00Z' };
  const original = { id: 3, action: 'event', authorName: 'Demo', authorMembershipId: 9, recordedAt: '2020-01-01T00:01:00Z',
    data: { ...schedule, status: 'gegeben', administeredAt: '2020-01-01T00:00:00Z' } };
  const voided = { ...original, id: 4, action: 'correct', data: { ...original.data, kind: 'void', reason: 'Test' } };
  const data = { orders: [{ id: 1, versionId: 1, stopped: true, data: schedule, history: [record] }],
    events: [{ id: 3, orderId: 1, versionId: 1, dueAt: '2020-01-01T00:00:00Z',
      current: voided, history: [original, voided], void: true }],
    grants: [], eligibleAssignee: { personId: 9, displayName: 'Demo', assignmentId: 7 },
    due: [{ orderId: 1, versionId: 1, dueAt: '2020-01-01T00:00:00Z', eventId: null }],
    dueWindow: { truncated: false, nextCursor: null } };
  const render = (status = 'aktiv', initialData = data) => renderToStaticMarkup(React.createElement(MedicationSection, {
    tenantId: 1, caseId: 2, roles: ['stationspersonal'], csrfToken: 'test',
    onCsrfToken: () => {}, status, isAssignedToMe: false, assignment: null, initialData,
  }));
  const open = render();
  assert.match(open, /01:00 MEZ/);
  assert.doesNotMatch(open, /Testpräparat.*offen/);
  assert.doesNotMatch(open, /aria-label="Testpräparat, fällig .* dokumentieren"/);
  assert.match(open, /Testpräparat · 1,2 ml · oral · alle 60 Minuten.*Abgesetzt/);
  assert.match(open, /Storniert/);
  assert.doesNotMatch(open, /aria-label="Testpräparat, .* stornieren"/);
  assert.match(open, /Freigabe erteilen/);
  assert.match(open, /Kontextgewicht 850 g/);
  const closed = render('abgeschlossen');
  assert.match(closed, /nur lesbar/);
  assert.doesNotMatch(closed, /· offen|Nächste Fälligkeit:|>Fälligkeiten</);
  assert.doesNotMatch(closed, />Dokumentieren<\/button>|>Freigabe erteilen<\/button>|>Medikation anordnen<\/button>/);

  const now = Date.now();
  const active = { ...schedule, name: 'Aktuell', startsAt: new Date(now - 3600000).toISOString(),
    endsAt: new Date(now + 3600000).toISOString() };
  const future = { ...active, name: 'Künftig', startsAt: new Date(now + 600000).toISOString() };
  const futureData = { ...data, orders: [{ id: 1, versionId: 2, stopped: false, data: future,
    nextDueAt: new Date(now + 60000).toISOString(),
    history: [{ ...record, data: active }, { ...record, id: 2, action: 'revise', data: future }] }] };
  const scheduled = render('aktiv', futureData);
  assert.match(scheduled, /Aktuell.*Aktuell wirksam/);
  assert.match(scheduled, /Wirksam .* bis /);
  assert.match(scheduled, /Nächste Fälligkeit:/);
  assert.match(scheduled, /Zuletzt angeordnete Version: Künftig/);

  // Übersichtskarte (#162, Copilot #240): echte Zusammenfassung
  // der aktuell wirksamen Anordnung mit Dosierung statt reinem
  // Navigationshinweis; künftige/abgesetzte Versionen zählen nicht.
  const overviewItems = medicationOverviewItems(futureData, 'aktiv', now);
  assert.deepEqual(overviewItems, [{ orderId: 1, name: 'Aktuell',
    dosage: '1,2', unit: 'ml', application: 'oral', intervalMinutes: 60,
    nextDueAt: futureData.orders[0].nextDueAt }]);
  assert.deepEqual(medicationOverviewItems(data, 'aktiv', now), [],
    'abgesetzte Anordnung ist nicht aktuell wirksam');
  assert.equal(medicationOverviewItems(futureData, 'abgeschlossen', now)[0]
    .nextDueAt, null, 'abgeschlossen ohne Fälligkeit');
  // Regression (Copilot #240): order.nextDueAt wird serverseitig
  // über alle Versionen berechnet. Endet die aktuell wirksame
  // Version vor der nächsten Fälligkeit (hier: Revision startet
  // in 10 Minuten, Fälligkeit erst dann), darf die Übersicht die
  // alte Dosierung nicht mit der Fälligkeit der Revision zeigen.
  const revisionDueData = { ...futureData, orders: [{ ...futureData.orders[0],
    nextDueAt: future.startsAt }] };
  assert.equal(medicationOverviewItems(revisionDueData, 'aktiv', now)[0]
    .nextDueAt, null, 'Fälligkeit der späteren Revision wird nicht vermischt');
  const justBeforeData = { ...futureData, orders: [{ ...futureData.orders[0],
    nextDueAt: new Date(now + 599000).toISOString() }] };
  assert.equal(medicationOverviewItems(justBeforeData, 'aktiv', now)[0]
    .nextDueAt, justBeforeData.orders[0].nextDueAt,
    'Fälligkeit innerhalb der wirksamen Version bleibt sichtbar');
  const overview = state => renderToStaticMarkup(React.createElement(
    MedicationOverviewSummary, { overview: state, tenantId: 1, caseId: 2 }));
  const ready = overview({ tenantId: 1, caseId: 2, state: 'ready',
    items: overviewItems });
  assert.match(ready, /Aktuell<\/strong> · 1,2 ml · oral · alle 60 Minuten/);
  assert.match(ready, /Nächste Fälligkeit:/);
  // Regression (Copilot #240): Die API normalisiert deutsche
  // Eingaben wie "1,25" beim Speichern zu "1.25"; die Übersicht
  // muss wieder das deutsche Dezimalkomma zeigen.
  const normalized = overview({ tenantId: 1, caseId: 2, state: 'ready',
    items: [{ ...overviewItems[0], dosage: '1.25' }] });
  assert.match(normalized, /Aktuell<\/strong> · 1,25 ml · oral/);
  assert.doesNotMatch(normalized, /1\.25 ml/);
  assert.doesNotMatch(ready, /Künftig/);
  assert.match(overview({ tenantId: 1, caseId: 2, state: 'ready', items: [] }),
    /Keine aktuell wirksame Anordnung\./);
  assert.match(overview(null), /Medikation wird geladen …/);
  assert.match(overview({ tenantId: 1, caseId: 2, state: 'error', items: [] }),
    /role="alert">Medikation konnte nicht geladen werden\./);
  // Fallwechsel: Zusammenfassung eines anderen Falls darf nie
  // (auch nicht kurz) in dieser Akte erscheinen.
  const foreign = overview({ tenantId: 1, caseId: 99, state: 'ready',
    items: overviewItems });
  assert.match(foreign, /Medikation wird geladen …/);
  assert.doesNotMatch(foreign, /Aktuell|1,2 ml/);

  const source = readFileSync('src/features/cases/MedicationSection.tsx', 'utf8');
  const apiSource = readFileSync('public/api/medication.php', 'utf8');
  assert.match(source, /14 \* 86400000 \+ 3600000/);
  assert.match(apiSource, /14 \* 86400 \+ 3600/);
  assert.match(source, /heute-13|midnight - 13 \* 86400000/);
  // #185: mode-Formular im FormSheet-Overlay; Dirty gegen den
  // Ausgangsstand beim Oeffnen, Busy nur beim Speichern (Pending/
  // Unsicher-Abbrechen bleibt moeglich), Abbrechen ueber Sheet.
  assert.match(source, /import FormSheet from '..\/..\/FormSheet'/);
  assert.match(source, /<FormSheet open/);
  assert.match(source, /dirty=\{JSON\.stringify\(\[form, eventStatus, at,/);
  assert.match(source, /busy=\{saving\} buttonDisplayMode=\{buttonDisplayMode\} onClose=\{cancel\}/);
  assert.match(source, /querySelector<HTMLButtonElement>\('\.form-sheet-close'\)\?\.click\(\)/);
  assert.match(source, /window\.setInterval\(refresh, 60000\)/);
  assert.match(source, /addEventListener\('focus', focus\)/);
  const warning = { eventId: 37, medication: 'Testpräparat', dueAt: '2020-01-01T00:00:00Z',
    administeredAt: '2020-01-01T00:02:00Z', status: 'verspaetet' };
  const warningMarkup = renderToStaticMarkup(React.createElement(MedicationWarnings, { warnings: [warning] }));
  assert.match(warningMarkup, /Testpräparat · fällig .*01:00 MEZ.*Verspätet · Zeitpunkt .*01:02 MEZ/);
  assert.doesNotMatch(warningMarkup, /37/);
  const payload = { action: 'event' };
  const confirmed = medicationFailure(409, { code: 'near_administration', warnings: [warning] }, payload, []);
  assert.deepEqual(confirmed, { payload, warnings: [warning], uncertain: false });
  for (const status of [400, 403, 404, 409, 422, 429]) {
    assert.equal(medicationFailure(status, { error: 'Fehler' }, payload, [warning]), null);
  }
  assert.equal(medicationFailure(409, { code: 'near_administration', warnings: [{ eventId: 37 }] }, payload, []), null);
  const uncertain = medicationFailure(500, {}, payload, [warning]);
  assert.deepEqual(uncertain, { payload, warnings: [warning], uncertain: true });
  const feedback = pending => renderToStaticMarkup(React.createElement(MedicationSubmitFeedback,
    { error: 'Bitte prüfen', pending, saving: false, retry: () => {}, edit: () => {} }));
  assert.match(feedback(null), /Bitte prüfen.*type="submit"/);
  assert.doesNotMatch(feedback(null), /Unverändert erneut versuchen|Geprüft und trotzdem speichern/);
  assert.match(feedback(confirmed), /Testpräparat.*Geprüft und trotzdem speichern.*Eingaben bearbeiten/);
  assert.match(feedback(uncertain), /könnte bereits gespeichert sein.*Unverändert erneut versuchen/);
  assert.doesNotMatch(feedback(uncertain), /Eingaben bearbeiten|Geprüft und trotzdem speichern/);
  assert.match(source, /warningEventIds: warnings\.map\(warning => warning\.eventId\)/);
  assert.match(source, /setPending\(\{ payload, warnings, uncertain: true \}\)/);
  assert.match(source, /Die Änderung könnte bereits gespeichert sein/);
  assert.match(source, /!pending\.uncertain &&/);
  assert.match(source, /<form className="cases-medication-form"[\s\S]*<MedicationSubmitFeedback error=\{formError\}/);
  // Sheet-Aktionen (Speichern/Wiederholen + Abbrechen) sticky in
  // form-sheet-actions; Fehler/Warnungen bleiben darüber.
  assert.match(source, /<div className="form-sheet-actions">[\s\S]*?\{cancel\}\s*\n\s*<\/div>/);
  assert.match(source, /cancel=\{<IconButton icon="close" className="ghost form-sheet-cancel-action"/);
  assert.match(source, /<IconButton type="submit" icon="save" mode=\{buttonDisplayMode\}/);
  const feedbackWithCancel = renderToStaticMarkup(React.createElement(
    MedicationSubmitFeedback, { error: '', pending: null, saving: false,
      retry: () => {}, edit: () => {},
      cancel: React.createElement('button', { type: 'button' }, 'Abbrechen') }));
  assert.match(feedbackWithCancel,
    /<div class="form-sheet-actions"><button type="submit"[^>]*aria-label="Speichern"[^>]*>.*<\/button><button type="button">Abbrechen<\/button><\/div>/);
  assert.match(source, /disabled=\{saving \|\| !!pending\}/);
  assert.doesNotMatch(source, /setData\(null\)/);
  assert.match(source, /due\.versionId/);
  assert.match(source, /summary\(mode\.version\.data\)/);
  assert.match(source, /const canCorrect = staff;/);
  assert.match(source, /Person: \{assignee/);
  assert.match(source, /afterDueAt/);
  assert.match(source, /startsAt: next\.kind === 'revise' \? ''/);
  assert.match(source, /medicationInstant\(form\.startsAt, startsOffset, true\)/);
  assert.match(source, /startsAt: medicationInstant\(form\.startsAt, offsets\.startsAt, true\)/);
  assert.match(source, /endsAt: medicationInstant\(form\.endsAt, offsets\.endsAt, true\)/);
  console.log('medication UI tests ok');
} finally {
  await server.close();
}
