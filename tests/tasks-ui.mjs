import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { createServer } from 'vite';

process.env.TZ = 'Pacific/Honolulu';
const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
try {
  const { TaskList, displayTime, displayDosage, pendingCompletionAttempt, canCompleteCareTask, taskCompletionKey, markTaskCompleted, reconcileCompletedKeys } = await server.ssrLoadModule('/src/features/tasks/TaskList.tsx');
  assert.equal(displayTime('2026-01-01T00:00:00Z'), '01:00 MEZ');
  assert.equal(displayTime('2026-07-01T00:00:00Z'), '02:00 MESZ');
  assert.equal(displayTime('invalid'), 'Ungültige Uhrzeit');
  assert.equal(displayDosage('1.2'), '1,2');
  const markup = renderToStaticMarkup(React.createElement(TaskList, {
    tenantId: 1, returnReloadCounter: 0, onOpenCase: () => {},
  }));
  assert.match(markup, /Heute – Tagesliste und Aufgaben/);
  assert.match(markup, /Aktuelle Woche/);
  assert.match(readFileSync('src/features/tasks/TaskList.tsx', 'utf8'), /Fortschritt heute/);
  assert.match(readFileSync('src/features/tasks/TaskList.tsx', 'utf8'), /Nächste Termine/);
  assert.match(readFileSync('src/features/tasks/TaskList.tsx', 'utf8'), /Hinweise für heute/);
  assert.match(readFileSync('src/features/tasks/TaskList.tsx', 'utf8'), /tasks-case-card/);
  assert.match(markup, /Meine Fälle/);
  assert.match(markup, /Innenpflege/);
  assert.match(markup, /Außenpflege/);
  assert.match(markup, /Tagesliste wird geladen/);
  const source = readFileSync('src/features/tasks/TaskList.tsx', 'utf8');
  assert.match(source, /Überfällig/);
  assert.match(source, /Fütterung erledigt/);
  assert.match(source, /Medikation gegeben/);
  assert.match(source, /api\/medication\.php/);
  assert.match(source, /csrf_invalid/);
  assert.match(source, /api\/me\.php/);
  assert.match(source, /near_administration/);
  assert.equal(canCompleteCareTask(['tierarzt']), false, 'Tierarzt allein keine Care-Aktion');
  assert.equal(canCompleteCareTask(['tierarzt', 'labor']), false);
  assert.equal(canCompleteCareTask(['tierarzt', 'stationspersonal']), true);
  assert.equal(canCompleteCareTask(['stationspersonal']), true);
  assert.match(source, /Wiegen erledigt/);
  assert.match(source, /Säubern erledigt/);
  assert.match(source, /cleaning: 'Säubern'/);
  assert.match(source, /sample: 'Probe'/);
  assert.match(source, /warning: 'Warnung'/);
  assert.match(source, /appointment: 'Termin'/);
  assert.match(source, /scope=\$\{scope\}/);
  // Idempotenz: Schlüssel + Zeitpunkt bleiben pro Aufgabe stabil,
  // bis der Erfolg bestätigt ist; erst dann wird rotiert.
  const pending = new Map();
  let created = 0;
  const createKey = () => `key-${++created}`;
  const first = pendingCompletionAttempt(pending, '1:feeding:42:2026-12-26', '2026-12-26T08:00', createKey);
  const retry = pendingCompletionAttempt(pending, '1:feeding:42:2026-12-26', '2026-12-26T08:05', createKey);
  assert.equal(retry, first, 'Retry nach verlorener Antwort nutzt denselben Versuch');
  assert.equal(retry.key, 'key-1');
  assert.equal(retry.occurredAt, '2026-12-26T08:00', 'Zeitpunkt stabil für Replay-Abgleich');
  pending.delete('1:feeding:42:2026-12-26');
  const next = pendingCompletionAttempt(pending, '1:feeding:42:2026-12-26', '2026-12-26T09:00', createKey);
  assert.equal(next.key, 'key-2', 'Nach Erfolg neuer Schlüssel');
  // Doppelklick nach Erfolg: Aufgabe wird sofort optimistisch als
  // erledigt markiert und bleibt gesperrt, statt bis zum Reload
  // mit neuem Schlüssel erneut abhakbar zu sein.
  const careTasks = [
    { type: 'feeding', caseId: 42, dueAt: '2026-12-26', event: null, overdue: true },
    { type: 'weighing', caseId: 42, dueAt: '2026-12-26', event: null },
  ];
  const completedKey = taskCompletionKey(1, careTasks[0]);
  assert.equal(completedKey, '1:feeding:42:::2026-12-26');
  const marked = markTaskCompleted(careTasks, completedKey, 1, '2026-12-26T08:00');
  assert.equal(marked[0].event.status, 'erledigt');
  assert.equal(marked[0].event.administeredAt, '2026-12-26T08:00');
  assert.equal(marked[0].overdue, false);
  assert.equal(marked[1].event, null, 'Andere Aufgaben bleiben offen');
  assert.equal(careTasks[0].event, null, 'Original bleibt unverändert');
  assert.match(source, /completedKeysRef\.current\.has\(attemptKey\)/,
    'Erledigte Aufgabe kann nicht erneut abgehakt werden');
  // Abgleich mit Serverstand: Nur ein nach dem Erfolg gestarteter
  // Reload hebt die lokale Sperre auf (Korrektur/Ungültig in der
  // Fallakte macht die Aufgabe wieder abhakbar); ein älterer
  // Reload und nicht geladene Aufgaben bleiben gesperrt.
  const completed = new Map([[completedKey, 3], ['1:feeding:99:::2026-12-26', 3]]);
  assert.equal(reconcileCompletedKeys(completed, careTasks, 1, 3).size, 2,
    'Alter Reload hebt Sperre nicht auf');
  const reconciled = reconcileCompletedKeys(completed, careTasks, 1, 4);
  assert.equal(reconciled.has(completedKey), false,
    'Autoritativer Reload hebt Sperre auf');
  assert.equal(reconciled.size, 1, 'Nicht geladene Aufgabe bleibt gesperrt');
  assert.match(source, /setTasks\(current => markTaskCompleted/,
    'Erfolg markiert Aufgabe vor dem Reload als erledigt');
  assert.doesNotMatch(source, /idempotencyKey: newKey\(\)/,
    'Kein neuer Idempotenzschlüssel pro Aufruf');
  assert.match(markup, /role="status"/);
  assert.match(readFileSync('src/features/tasks/TaskList.tsx', 'utf8'),
    /handoverToStationLead && <span>Übernahme durch Stationsleitung<\/span>/);
  assert.match(readFileSync('src/features/tasks/TaskList.tsx', 'utf8'), /setError\(''\);[\s\S]*?if \(loadedTenantRef\.current !== tenantId\) setLoading\(true\);/);
  console.log('tasks UI tests ok');
} finally {
  await server.close();
}
