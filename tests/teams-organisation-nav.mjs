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
assert.ok(app.includes("view: 'teams-organisation', label: 'Teams & Organisation'"));
assert.ok(!app.includes("view: 'teams', label:"));
assert.ok(!app.includes("view: 'organisation', label:"));
for (const needle of [
  'role="tablist"', 'role="tab"', "'tabpanel'", 'aria-selected',
  'teams-organisation-switch', 'parseTeamsOrganisationHash',
  'allowedTeamsOrganisationViews', 'normalizeMobileNavOrder(tenant.mobileNavOrder)',
  "hidden={activeTeamsOrganisationView !== 'teams'}",
  "hidden={activeTeamsOrganisationView !== 'organisation'}",
  'buttonDisplayMode',
]) assert.ok(app.includes(needle), `App ohne ${needle}`);
const css = readFileSync(new URL('../src/styles.css', import.meta.url), 'utf8');
assert.match(css, /\.teams-organisation-switch button\{[^}]*min-height:48px/);
assert.match(css, /\.teams-organisation-switch\{[^}]*flex-wrap:wrap/);

console.log('teams organisation nav tests ok');
