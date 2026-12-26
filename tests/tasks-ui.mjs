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
  assert.match(markup, /Tagesliste/);
  assert.match(markup, /Tagesliste wird geladen/);
  assert.match(markup, /role="status"/);
  assert.match(readFileSync('src/features/tasks/TaskList.tsx', 'utf8'),
    /handoverToStationLead && <span>Übernahme durch Stationsleitung<\/span>/);
  assert.match(readFileSync('src/features/tasks/TaskList.tsx', 'utf8'), /setError\(''\);[\s\S]*?if \(loadedTenantRef\.current !== tenantId\) setLoading\(true\);/);
  console.log('tasks UI tests ok');
} finally {
  await server.close();
}
