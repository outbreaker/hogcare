import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
  allowedTeamsOrganisationViews, normalizeMobileNavOrder,
  normalizeNavView, parseTeamsOrganisationHash, parseTeamsOrganisationTenant,
  teamsOrganisationHash,
} from '../src/teams-organisation-nav.js';

// Deep-Link bildet die aktive View ab, Alt-Links fuehren zur
// passenden View (#237), andere Hash-Flows bleiben unberuehrt.
assert.equal(parseTeamsOrganisationHash('#view=teams-organisation&ansicht=teams'), 'teams');
assert.equal(parseTeamsOrganisationHash('#view=teams-organisation&ansicht=organisation'), 'organisation');
assert.equal(parseTeamsOrganisationHash('#view=teams-organisation'), 'teams');
assert.equal(parseTeamsOrganisationHash('#view=teams'), 'teams');
assert.equal(parseTeamsOrganisationHash('#view=organisation'), 'organisation');
assert.equal(parseTeamsOrganisationHash('#tenant=1&case=2'), null);
assert.equal(parseTeamsOrganisationHash('#invite=abc'), null);
assert.equal(parseTeamsOrganisationHash('#view=teams-organisation&case=2'), null);
assert.equal(parseTeamsOrganisationHash('#view=teams&sample=2'), null);
assert.equal(parseTeamsOrganisationHash(''), null);
assert.equal(teamsOrganisationHash('organisation'),
  '#view=teams-organisation&ansicht=organisation');
assert.equal(parseTeamsOrganisationHash(teamsOrganisationHash('teams')), 'teams');
assert.equal(parseTeamsOrganisationTenant(teamsOrganisationHash('teams', 7)), 7);
assert.equal(parseTeamsOrganisationTenant('#view=teams'), null);
assert.equal(parseTeamsOrganisationTenant('#tenant=7&case=2'), null);

// Rechte-Sichtbarkeit: nur erlaubte View, Labor ohne Team keine,
// Labor als Teammitglied beide (ohne Finder-PII, API prueft erneut).
assert.deepEqual(allowedTeamsOrganisationViews(['teams.view_own'], false),
  ['teams', 'organisation']);
assert.deepEqual(allowedTeamsOrganisationViews(['teams.view'], false),
  ['teams', 'organisation']);
assert.deepEqual(allowedTeamsOrganisationViews(['*'], false),
  ['teams', 'organisation']);
assert.deepEqual(allowedTeamsOrganisationViews([], true),
  ['teams', 'organisation']);
assert.deepEqual(allowedTeamsOrganisationViews(['stations.view'], false),
  ['organisation']);
assert.deepEqual(allowedTeamsOrganisationViews([], false), []);

// Gespeicherte Mobil-Reihenfolge: Alt-Schluessel migrieren und
// deduplizieren, frueheste Position gewinnt.
assert.equal(normalizeNavView('teams'), 'teams-organisation');
assert.equal(normalizeNavView('organisation'), 'teams-organisation');
assert.equal(normalizeNavView('faelle'), 'faelle');
assert.deepEqual(
  normalizeMobileNavOrder(['organisation', 'faelle', 'teams', 'labor']),
  ['teams-organisation', 'faelle', 'labor']);
assert.deepEqual(normalizeMobileNavOrder(null), null);
assert.deepEqual(normalizeMobileNavOrder(undefined), null);

// Verdrahtung in App: ein Menuepunkt, Umschalter mit Tab-Semantik,
// beide Views gemountet (hidden) fuer Suche/Filter/Scroll-Erhalt.
const app = readFileSync(new URL('../src/App.tsx', import.meta.url), 'utf8');
assert.ok(app.includes("view: 'teams-organisation', label: 'Teams'"));
assert.ok(!app.includes("view: 'teams', label:"));
assert.ok(!app.includes("view: 'organisation', label:"));
assert.ok(!app.includes('Teams & Organisation'));
assert.ok(app.includes('teams-organisation-icon--${subView}'));
assert.ok(app.includes('<ButtonIcon name="hierarchy" />'));
assert.ok(!app.includes('🌳'), 'Organisation kein Baum-Emoji mehr');
const iconButton = readFileSync(
  new URL('../src/IconButton.tsx', import.meta.url), 'utf8');
assert.ok(iconButton.includes("'hierarchy'"));
assert.match(iconButton, /hierarchy: <g strokeWidth=/);
assert.ok(iconButton.includes('fill="currentColor"'));
for (const needle of [
  'role="tablist"', 'role="tab"', "'tabpanel'", 'aria-selected',
  'teams-organisation-switch', 'parseTeamsOrganisationHash',
  'allowedTeamsOrganisationViews',
  "hidden={activeTeamsOrganisationView !== 'teams'}",
  "hidden={activeTeamsOrganisationView !== 'organisation'}",
  'buttonDisplayMode',
]) assert.ok(app.includes(needle), `App ohne ${needle}`);
assert.match(app, /normalizeMobileNavOrder\(\s*tenant\.mobileNavOrder\s*\)/);
// Hash-Wechsel bei laufender App uebernimmt den Verein aus dem Link.
assert.match(app, /onHashChange[\s\S]*?parseTeamsOrganisationTenant\(window\.location\.hash\)[\s\S]*?setTenantId\(linkTenantId\)/);
// Fremder/unbekannter Verein im Link wird abgewiesen statt die
// Ansicht unter fremder ID zu oeffnen (Copilot-Fund PR #242),
// sowohl beim Hash-Wechsel als auch beim initialen Deep-Link.
assert.match(app, /!currentUser\.tenants\.some\(t => t\.id === linkTenantId\)/);
assert.match(app, /linkTenantId && !user\.tenants\.some\(t => t\.id === linkTenantId\)/);
// Initialer Deep-Link auf gueltigen Nicht-Standard-Verein: Die
// Unteransicht-Korrektur wartet, bis tenantId dem Link folgt, statt
// ansicht/tenant mit dem Default-Verein zu ueberschreiben
// (Copilot-Hinweis PR #242).
assert.match(app, /const linkTenantId = parseTeamsOrganisationTenant\(window\.location\.hash\);\s*if \(linkTenantId && linkTenantId !== tenantId\) return;/);
const css = readFileSync(new URL('../src/styles.css', import.meta.url), 'utf8');
assert.match(css, /\.teams-organisation-switch button\{[^}]*min-height:48px/);
assert.match(css, /\.teams-organisation-switch\{[^}]*flex-wrap:wrap/);
// Aktives Umschalter-Icon hell auf dunklem Grund (alle Button-Modi):
// Teams-Emoji invertiert, Hierarchie-SVG via currentColor ohne Filter.
assert.match(css, /\.teams-organisation-switch button\.active \.teams-organisation-icon--teams\{[^}]*filter:brightness\(0\) invert\(1\)/);
assert.ok(!css.includes('button.active .teams-organisation-icon--organisation'),
  'Hierarchie-SVG darf nicht invertiert werden');

// Kein Doppel-GET beim ersten Oeffnen: Reload-Zaehler beim Mount
// merken, nur Aenderungen laden erneut (Copilot-Fund PR #242).
for (const file of ['../src/TeamsView.tsx',
  '../src/features/organisation/OrganisationView.tsx']) {
  const view = readFileSync(new URL(file, import.meta.url), 'utf8');
  assert.ok(view.includes('useRef(reloadCounter)'), `${file} ohne Mount-Zaehler`);
  assert.ok(view.includes('reloadCounter === seenReloadCounterRef.current'),
    `${file} ohne Erst-Mount-Guard`);
  // Load-Sequenz je GET: eine spaete Antwort eines ueberholten
  // Refreshes darf die neuere nicht ueberschreiben
  // (Copilot-Fund PR #242).
  assert.ok(view.includes('const seq = ++loadSeqRef.current'),
    `${file} ohne Load-Sequenz je GET`);
  assert.ok(view.includes('seq !== loadSeqRef.current'),
    `${file} ohne Stale-Response-Guard`);
}

console.log('teams organisation nav tests ok');
