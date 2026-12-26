import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createServer } from 'vite';

// Sichtbarkeits-Hinweis (#19): Zusatzrollen-Kontext erklaeren, ohne
// Finder-Daten oder neue Rechte.
const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
try {
  const { visibilityHint } = await server.ssrLoadModule('/src/features/lab/LabView.tsx');
  assert.equal(visibilityHint({ visibilityReasons: ['labor'] }),
    'Sichtbar als: Labor (ausstehende Probe oder 14-Tage-Lesefenster)');
  assert.equal(visibilityHint({ visibilityReasons: ['station', 'labor'] }),
    'Sichtbar als: Station (alle Proben des Vereins) · Labor (ausstehende Probe oder 14-Tage-Lesefenster)');
  assert.equal(visibilityHint({ visibilityReasons: ['eigene_einreichung'] }),
    'Sichtbar als: eigene Einreichung zum zugewiesenen Fall');
  assert.equal(visibilityHint({ visibilityReasons: [] }), '');
  assert.equal(visibilityHint({}), '');

  const view = readFileSync(new URL('../src/features/lab/LabView.tsx', import.meta.url), 'utf8');
  assert.match(view, /visibilityHint\(sample\)/);
  assert.doesNotMatch(view, /finderName|findLocation|finderContact/);
  console.log('lab ui tests ok');
} finally {
  await server.close();
}
