import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createServer } from 'vite';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';

const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
try {
  const mod = await server.ssrLoadModule('/src/IconButton.tsx');
  assert.equal(mod.DEFAULT_BUTTON_DISPLAY_MODE, 'icon');
  assert.deepEqual(mod.BUTTON_DISPLAY_MODES, ['icon', 'icon-text', 'text']);
  assert.equal(mod.normalizeButtonDisplayMode('text'), 'text');
  assert.equal(mod.normalizeButtonDisplayMode('icon-text'), 'icon-text');
  assert.equal(mod.normalizeButtonDisplayMode(undefined), 'icon');
  assert.equal(mod.normalizeButtonDisplayMode('emoji'), 'icon');

  const render = props => renderToStaticMarkup(
    React.createElement(mod.default, { icon: 'print', label: 'Fallakte drucken', ...props }));
  // Icon-Modus: Symbol, kein sichtbarer Text, aber aria-label + Tooltip.
  const iconOnly = render({ mode: 'icon' });
  assert.match(iconOnly, /<svg/);
  assert.match(iconOnly, /aria-label="Fallakte drucken"/);
  assert.match(iconOnly, /title="Fallakte drucken"/);
  assert.doesNotMatch(iconOnly, /icon-button-label/);
  // Icon+Text und Text.
  const both = render({ mode: 'icon-text' });
  assert.match(both, /<svg/);
  assert.match(both, /icon-button-label">Fallakte drucken</);
  const textOnly = render({ mode: 'text' });
  assert.doesNotMatch(textOnly, /<svg/);
  assert.match(textOnly, /icon-button-label">Fallakte drucken</);
  // Primaer/kritisch: immer Text, auch im Icon-Modus.
  const primary = render({ mode: 'icon', alwaysText: true });
  assert.match(primary, /icon-button-label">Fallakte drucken</);
  // alwaysText bricht den Nur-Text-Modus nicht: Text ja, Symbol nein.
  const primaryText = render({ mode: 'text', alwaysText: true });
  assert.doesNotMatch(primaryText, /<svg/);
  assert.match(primaryText, /icon-button-label">Fallakte drucken</);
  // Sichtbares Label darf kürzer sein als aria-label/Tooltip
  // (Nachbar-Akte: sichtbar ohne Fallnummer, aria mit Fallnummer).
  const neighbor = renderToStaticMarkup(React.createElement(mod.default, {
    icon: 'next', mode: 'icon-text', visibleLabel: 'Nächste Akte',
    label: 'Nächste Akte 2026-DEMO-0001 öffnen',
  }));
  assert.match(neighbor, /aria-label="Nächste Akte 2026-DEMO-0001 öffnen"/);
  assert.match(neighbor, /title="Nächste Akte 2026-DEMO-0001 öffnen"/);
  assert.match(neighbor, /icon-button-label">Nächste Akte</);
  assert.doesNotMatch(neighbor, /icon-button-label">Nächste Akte 2026/);
  // Kein Emoji als Symbol.
  assert.doesNotMatch(iconOnly + both + textOnly, /[\u{1F300}-\u{1FAFF}]/u);
} finally { await server.close(); }

const cases = readFileSync('src/features/cases/CasesView.tsx', 'utf8');
const app = readFileSync('src/App.tsx', 'utf8');
const css = readFileSync('src/icon-button.css', 'utf8');
const component = readFileSync('src/IconButton.tsx', 'utf8');
// Versuchsscheibe: Fallliste + Fallakte nutzen die zentrale Komponente.
for (const label of ['Filter zurücksetzen', 'Weitere Fälle laden',
  'Fallakte drucken', 'Fall erneut laden', 'Etiketten drucken',
  'Neuen Fall aufnehmen']) {
  assert.ok(cases.includes(label), `CasesView enthaelt ${label}`);
}
assert.match(cases, /icon="open" label=\{`Fall \$\{item\.caseNumber\} öffnen`\}/);
// Zurück zur Liste mit Listen-Symbol, Pfeile nur für Nachbar-Akten.
assert.match(cases, /icon="list" label=\{caseReturnLabel\(returnTo\)\}/);
assert.doesNotMatch(cases, /icon="back"/);
assert.match(component, /list: <><path d="M9 6h11M9 12h11M9 18h11" \/>/);
assert.match(component, /previous: <path d="M15 5l-7 7 7 7" \/>/);
assert.match(component, /next: <path d="M9 5l7 7-7 7" \/>/);
for (const icon of ['weight', 'feeding', 'medication', 'label', 'print']) {
  assert.ok(cases.includes(`icon: '${icon}'`), `Schnellaktion ${icon}`);
}
// Kritische Entwurfs-Aktionen bleiben Text-Buttons (Ausnahme).
assert.match(cases, /Entwurf behalten/);
assert.match(cases, /Entwurf verwerfen und zu/);
// Settings-Seite: drei Modi, sofort wirksam, serverseitig gespeichert.
for (const label of ['Nur Symbol', 'Symbol und Text', 'Nur Text', 'Button-Darstellung']) {
  assert.ok(app.includes(label), `Einstellungen enthaelt ${label}`);
}
assert.match(app, /buttonDisplayMode: nextMode/);
assert.match(app, /buttonDisplayMode=\{buttonDisplayMode\}/);
// Touch-Ziel und Fokus.
assert.match(css, /min-width:44px;min-height:44px/);
// Mobil: Schnellaktionen kompakt nebeneinander, Symbol quadratisch,
// kein Vollbreiten-Stapel; Waage/Futternapf eindeutig gezeichnet.
const casesCss = readFileSync('src/features/cases/cases.css', 'utf8');
assert.doesNotMatch(casesCss, /\.cases-quick-actions\{display:grid;grid-template-columns:1fr\}/);
assert.match(css, /\.cases-quick-actions \.icon-button--icon\{width:48px;height:48px;aspect-ratio:1/);
assert.match(component, /Balkenwaage/);
assert.match(component, /Futternapf mit Futterhügel und Löffel/);
assert.match(component, /aria-hidden="true" focusable="false"/);
// Liste + Vorherige/Nächste kompakt in einer Zeile über dem
// Falltitel; Drucken nur noch als Schnellaktion (kein Doppel).
assert.match(cases, /cases-detail-actions[\s\S]*icon="list"[\s\S]*icon="previous"[\s\S]*icon="next"[\s\S]*<h2 ref=\{detailHeadingRef\}/);
assert.equal((cases.match(/label: 'Fallakte drucken'/g) ?? []).length, 1,
  'Fallakte drucken nur als Schnellaktion');
assert.doesNotMatch(cases, /label="Fallakte drucken"/);
assert.match(casesCss, /\.cases-detail-actions\{display:flex;flex-wrap:wrap;gap:8px;width:100%/);
// Vorherige/Nächste mobil nebeneinander in einer Zeile, gleich breit,
// ohne Textumbruch; Zurück darüber, Nur-Symbol alles in einer Zeile.
assert.match(cases, /cases-detail-neighbors[\s\S]*icon="previous"[\s\S]*icon="next"/);
assert.match(casesCss, /\.cases-detail-neighbors\{display:flex;gap:8px;flex:1 1 auto;min-width:0\}/);
assert.match(casesCss, /\.cases-detail-neighbors button\{flex:1 1 0;min-width:0;white-space:nowrap\}/);
assert.match(casesCss, /@media\(max-width:640px\)\{[\s\S]*\.cases-detail-neighbors\{flex-basis:100%\}/);
assert.match(casesCss, /\.cases-detail-actions:has\(>\.icon-button--icon\) \.cases-detail-neighbors\{flex-basis:auto\}/);
assert.match(css, /\.cases-detail-neighbors \.icon-button--icon\{flex:none\}/);
assert.doesNotMatch(casesCss, /\.cases-detail-head button\{width:100%\}/);
assert.match(css, /\.cases-detail-actions \.icon-button--icon\{width:48px;height:48px;aspect-ratio:1/);
// Aufnahme: Fall aufnehmen/Abbrechen nebeneinander rechts, beide
// IconButtons mit persoenlicher Darstellung, kein mobiler Stapel.
assert.match(app, /intake-actions[\s\S]*icon="plus" type="submit"[\s\S]*mode=\{buttonDisplayMode\}[\s\S]*label=\{submitting \? 'Aufnahme läuft …' : 'Fall aufnehmen'\}/);
assert.match(app, /icon="close" label="Abbrechen" mode=\{buttonDisplayMode\}[\s\S]*intake-cancel/);
const globalCss = readFileSync('src/styles.css', 'utf8');
assert.match(globalCss, /\.intake-actions\{position:sticky;bottom:16px;margin-top:16px;z-index:5;display:flex;gap:8px;flex-wrap:nowrap;align-items:center;justify-content:flex-end;/);
assert.match(globalCss, /\.intake-actions \.icon-button--icon\{width:48px;height:48px/);
assert.doesNotMatch(globalCss, /\.intake-actions\{display:grid\}/);
assert.match(globalCss, /\.intake-actions button\[type=submit\]:not\(\.icon-button--icon\)\{flex:1 1 0;min-width:0/);
assert.match(globalCss, /\.intake-actions \.intake-cancel:not\(\.icon-button--icon\)\{flex:0 1 auto/);
assert.match(casesCss, /\.cases-contact-summary \.cases-contact-actions\{justify-content:flex-end\}/);
console.log('icon buttons ui tests ok');

// Preview-Neuanstoß.

// Preview-Neuanstoß.
