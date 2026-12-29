import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const app = readFileSync('src/App.tsx', 'utf8');
const css = readFileSync('src/styles.css', 'utf8');

// #183: Panel-Symbol (Rechteck mit Seitenleiste + Pfeil) ohne
// sichtbaren Text, mit aria-expanded/controls und deutschem
// aria-label/Tooltip; Pfeilrichtung dreht sich mit dem Zustand.
assert.match(app, /className="sidebar-toggle"/);
assert.match(app, /aria-expanded=\{!sidebarCollapsed\}/);
assert.match(app, /aria-controls="hauptnavigation"/);
assert.match(app, /aria-label=\{sidebarCollapsed \? 'Seitenmenü ausklappen' : 'Seitenmenü einklappen'\}/);
assert.match(app, /title=\{sidebarCollapsed \? 'Seitenmenü ausklappen' : 'Seitenmenü einklappen'\}/);
assert.match(app, /<rect x="3" y="4" width="18" height="16" rx="3" \/>/);
assert.match(app, /<path d="M9 4v16" \/>/);
assert.match(app, /<path d="m13 9 3 3-3 3" \/>/);
assert.match(app, /<path d="m16 9-3 3 3 3" \/>/);
assert.doesNotMatch(app, />\{sidebarCollapsed \? 'Ausklappen' : 'Einklappen'\}</);
assert.match(app, /<nav id="hauptnavigation" aria-label="Hauptnavigation">/);
// Panel-Button sitzt in der Sidebar-Fusszeile rechts neben
// Nutzername/Rolle (nach der Navigation), nicht oben.
assert.match(app, /<div className="sidebar-footer">\s*<div className="sidebar-user">\s*<strong>\{user\.displayName\}<\/strong>\s*<span>\{tenant\.roleLabels\.join\(', '\) \|\| 'Mitglied'\}<\/span>\s*<\/div>\s*<button type="button" className="sidebar-toggle"/);
assert.ok(app.indexOf('<nav id="hauptnavigation"') < app.indexOf('className="sidebar-footer"'),
  'sidebar footer with toggle must come after the navigation');
// Eingeklappter Zustand kommt aus der User-Payload und wird
// serverseitig je Nutzer gespeichert (kein localStorage).
assert.match(app, /sidebarCollapsed\?: boolean/);
assert.match(app, /body: JSON\.stringify\(\{ sidebarCollapsed: next \}\)/);
assert.doesNotMatch(app, /localStorage[^\n]*sidebar/i);
// Jeder Eintrag traegt aria-label + Tooltip, aktiver Eintrag bleibt
// ueber aria-current erkennbar, auch nur mit Symbol.
assert.match(app, /aria-label=\{item\.label\} title=\{item\.label\}/);
assert.match(app, /aria-current=\{navView === item\.view \? 'page' : undefined\}/);
assert.match(app, /className="nav-label">\{item\.label\}/);
assert.match(app, /shell sidebar-collapsed/);
// Bottom-Navigation unveraendert vorhanden.
assert.match(app, /<MobileNavigation items=\{mobileNav\}/);

// CSS: eingeklappt schmal, Labels/Branding-Text/Nutzerblock aus,
// Inhalt nutzt die Breite, Touch-Ziele >= 44px.
assert.match(css, /\.shell\.sidebar-collapsed\{grid-template-columns:76px minmax\(0,1fr\)\}/);
assert.match(css, /\.shell\.sidebar-collapsed \.brand-text,\.shell\.sidebar-collapsed \.nav-label,\.shell\.sidebar-collapsed \.sidebar-user\{display:none\}/);
assert.match(css, /\.nav-item\{min-height:48px\}/);
assert.match(css, /\.sidebar-toggle\{[^}]*min-height:48px/);
assert.match(css, /\.sidebar-toggle\{[^}]*min-width:48px/);
// Fusszeile: Name/Rolle links, Button rechts; eingeklappt bleibt
// die Fusszeile sichtbar und zentriert den Button unten.
assert.match(css, /\.sidebar-footer\{flex:none;display:flex;align-items:center;justify-content:space-between/);
// Niedrige Viewports: Sidebar ist exakt Viewport-hoch, Branding und
// Fusszeile/Toggle schrumpfen nicht weg, nur die Navigation scrollt.
assert.match(css, /\.sidebar\{height:100vh;height:100dvh;min-height:0\}/);
assert.match(css, /\.sidebar \.brand\{flex:none\}/);
assert.match(css, /\.sidebar nav\{flex:1 1 auto;min-height:0;overflow-y:auto;align-content:start/);
assert.match(css, /\.shell\.sidebar-collapsed \.sidebar-footer\{justify-content:center\}/);
// Aktiver Eintrag eingeklappt auch ohne Farbsehen erkennbar (Inset-Ring + Balken, nicht nur Lime-Flaeche).
assert.match(css, /\.shell\.sidebar-collapsed \.nav-item\.active\{box-shadow:inset 0 0 0 3px var\(--dark\),inset 6px 0 0 var\(--dark\)\}/);
// Tablet schmaler, Handy: Sidebar weiter aus, Bottom-Nav unveraendert.
assert.match(css, /@media\(max-width:900px\)\{\s*\.shell\.sidebar-collapsed\{grid-template-columns:72px/);
assert.match(css, /@media\(max-width:640px\)\{\s*\.shell\.sidebar-collapsed\{display:block\}/);
assert.match(css, /\.bottom-nav\{display:none\}/);

console.log('sidebar ui tests ok');
