import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { createServer } from 'vite';

process.env.TZ = 'Pacific/Honolulu';
const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
try {
  const { TaskList, displayTime, displayDosage } = await server.ssrLoadModule('/src/features/tasks/TaskList.tsx');
  assert.equal(displayTime('2026-01-01T00:00:00Z'), '01:00 MEZ');
  assert.equal(displayTime('2026-07-01T00:00:00Z'), '02:00 MESZ');
  assert.equal(displayTime('invalid'), 'Ungültige Uhrzeit');
  assert.equal(displayDosage('1.2'), '1,2');
  const markup = renderToStaticMarkup(React.createElement(TaskList, {
    tenantId: 1, returnReloadCounter: 0, onOpenCase: () => {},
  }));
  assert.match(markup, /Heute: Tagesliste/);
  assert.match(markup, /Meine Fälle/);
  assert.match(markup, /Innenpflege/);
  assert.match(markup, /Außenpflege/);
  assert.match(markup, /Tagesliste wird geladen/);
  const source = readFileSync('src/features/tasks/TaskList.tsx', 'utf8');
  assert.match(source, /Überfällig/);
  assert.match(source, /Fütterung erledigt/);
  assert.match(source, /Wiegen erledigt/);
  assert.match(source, /scope=\$\{scope\}/);
  assert.match(markup, /role="status"/);
  assert.match(readFileSync('src/features/tasks/TaskList.tsx', 'utf8'),
    /handoverToStationLead && <span>Übernahme durch Stationsleitung<\/span>/);
  assert.match(readFileSync('src/features/tasks/TaskList.tsx', 'utf8'), /setError\(''\);[\s\S]*?if \(loadedTenantRef\.current !== tenantId\) setLoading\(true\);/);
  console.log('tasks UI tests ok');
} finally {
  await server.close();
}
