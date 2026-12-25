import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { createServer } from 'vite';

const items = [
  { view: 'uebersicht', label: 'Übersicht', icon: '⌂' },
  { view: 'tagesliste', label: 'Tagesliste', icon: '☑' },
  { view: 'faelle', label: 'Fälle', icon: '🦔' },
  { view: 'labor', label: 'Labor', icon: '🧪' },
  { view: 'plaetze', label: 'Plätze', icon: '▦' },
  { view: 'teams', label: 'Teams', icon: '👥' },
  { view: 'schichten', label: 'Schichten', icon: '🗓' },
  { view: 'verwaltung', label: 'Verwaltung', icon: '⚙' },
];

const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
try {
  const { MobileNavigation } = await server.ssrLoadModule('/src/MobileNavigation.tsx');
  const render = (navItems, activeView) => renderToStaticMarkup(
    React.createElement(MobileNavigation, { items: navItems, activeView, onNavigate: () => {} }),
  );
  const overflow = render(items, 'verwaltung');
  assert.match(overflow, /class="bottom-nav has-more"/);
  assert.match(overflow, /aria-label="Mehr, aktueller Bereich: Verwaltung"[^>]*aria-expanded="false"/);
  assert.match(overflow, /aria-controls="mobile-nav-more-menu"[^>]*aria-current="page"/);
  assert.match(overflow, /id="mobile-nav-more-menu"[^>]*hidden=""/);
  assert.equal((overflow.match(/aria-current="page"/g) ?? []).length, 1);
  assert.match(overflow, /Mehr, aktueller Bereich: Verwaltung/);
  assert.match(overflow, />Verwaltung<\/button>/);

  const fourItems = render(items.slice(0, 4), 'labor');
  assert.match(fourItems, /class="bottom-nav"/);
  assert.doesNotMatch(fourItems, />Mehr<\/button>/);
  assert.equal((fourItems.match(/aria-current="page"/g) ?? []).length, 1);
  assert.match(fourItems, /aria-current="page"[^>]*><span aria-hidden="true">🧪<\/span>Labor<\/button>/);
  // Vereinswechsel: geänderte Bereichsliste setzt den Offen-Zustand zurück,
  // damit „Mehr“ nicht ohne Nutzeraktion wieder offen erscheint.
  const source = readFileSync('src/MobileNavigation.tsx', 'utf8');
  assert.match(source, /itemsSignature !== previousItemsSignature/);
  assert.match(source, /setMoreOpen\(false\);\s*\}/);
  console.log('mobile navigation tests ok');
} finally {
  await server.close();
}
