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
  { view: 'teams-organisation', label: 'Teams & Organisation', icon: '👥' },
  { view: 'schichten', label: 'Schichten', icon: '🗓' },
  { view: 'verwaltung', label: 'Verwaltung', icon: '⚙' },
];

const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
try {
  const { MobileNavigation, MobileNavOrderEditor, orderMobileNavItems } = await server.ssrLoadModule('/src/MobileNavigation.tsx');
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
  // #121: persoenliche Reihenfolge, fehlende angehaengt, nicht
  // berechtigte/unbekannte Schluessel machen nichts sichtbar.
  const permitted = items.filter(item => item.view !== 'verwaltung');
  assert.deepEqual(
    orderMobileNavItems(permitted, ['organisation', 'verwaltung', 'unbekannt', 'teams', 'faelle']).map(i => i.view),
    ['teams-organisation', 'faelle', 'uebersicht', 'tagesliste', 'labor', 'plaetze', 'schichten'],
  );
  assert.deepEqual(orderMobileNavItems(items, null).map(i => i.view), items.map(i => i.view));
  assert.deepEqual(orderMobileNavItems(items, []).map(i => i.view), items.map(i => i.view));
  const reordered = orderMobileNavItems(items, ['verwaltung', 'schichten', 'teams-organisation', 'plaetze']);
  const navHtml = render(reordered, 'uebersicht');
  assert.ok(navHtml.indexOf('>Verwaltung</button>') < navHtml.indexOf('>Mehr</button>'), 'erste vier primaer');
  // Editor: deutsche Labels, Enden deaktiviert, Reset, Feedback.
  const editor = renderToStaticMarkup(React.createElement(MobileNavOrderEditor, {
    items: reordered, hasCustomOrder: true, saving: false,
    notice: 'Reihenfolge gespeichert.', error: '', onMove: () => {}, onReset: () => {},
  }));
  assert.match(editor, /<section class="mobile-nav-order" aria-labelledby="mobile-nav-order-title">/);
  assert.match(editor, /id="mobile-nav-order-title"[^>]*>Mobile Menüleiste sortieren<\/p>/);
  assert.doesNotMatch(editor, /role="menu(item)?"/);
  assert.match(editor, /disabled="" aria-label="Verwaltung nach oben"/);
  assert.match(editor, /disabled="" aria-label="Labor nach unten"/);
  assert.match(editor, /Standardreihenfolge wiederherstellen/);
  assert.match(editor, /role="status">Reihenfolge gespeichert\.</);
  assert.match(editor, /<small>Unten<\/small>/);
  assert.match(editor, /<small>Mehr<\/small>/);
  console.log('mobile navigation tests ok');
} finally {
  await server.close();
}
