import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
  buildOrganisationTree, defaultExpandedIds, expandableIds,
  filterOrganisationTree, flattenVisible,
} from '../src/features/organisation/organisation-tree.js';

const ROLE_KEYS = {
  Admin: 'admin', Stationsleitung: 'stationsleitung',
  Stationspersonal: 'stationspersonal', 'Innenpäppler': 'innenpaeppler',
  'Außenpäppler': 'aussenpaeppler', Labor: 'labor', Tierarzt: 'tierarzt',
};
const person = (membershipId, displayName, roleLabels, extra = {}) => ({
  membershipId, displayName, isActive: true,
  roles: roleLabels.map(label => ROLE_KEYS[label]), roleLabels, ...extra,
});
const data = {
  tenant: { id: 1, name: 'Demo e.V.' },
  scope: {
    canViewStations: true, canViewAllTeams: true, canViewAllPersons: true,
    includesInactiveTeams: true, includesInactivePersons: true,
  },
  stations: [
    { id: 1, name: 'Demo-Station', code: 'DEMO', isActive: true },
    { id: 2, name: 'Demo-Nebenstation', code: 'NEBEN', isActive: false },
  ],
  teams: [
    {
      id: 1, name: 'Team Nord', isActive: true,
      members: [
        { ...person(3, 'Multi Demo', ['Innenpäppler', 'Außenpäppler']), teamRole: 'leader' },
        { ...person(6, 'Labor Demo', ['Labor']), teamRole: 'member' },
      ],
    },
    {
      id: 2, name: 'Team Süd', isActive: true,
      members: [
        { ...person(3, 'Multi Demo', ['Innenpäppler', 'Außenpäppler']), teamRole: 'deputy' },
      ],
    },
    { id: 3, name: 'Team Leer', isActive: true, members: [] },
  ],
  persons: [
    { ...person(3, 'Multi Demo', ['Innenpäppler', 'Außenpäppler']), teamCount: 2 },
    { ...person(4, 'Ohne Team Demo', ['Innenpäppler']), teamCount: 0 },
    { ...person(6, 'Labor Demo', ['Labor']), teamCount: 1 },
  ],
};

const root = buildOrganisationTree(data);
assert.equal(root.label, 'Demo e.V.');
assert.deepEqual(root.children.map(branch => branch.label),
  ['Stationen', 'Teams', 'Rollen', 'Nicht zugeordnet']);
// Keine erfundene Hierarchie: Unter Stationen stehen keine
// Personen/Teams, nur der Leer-Hinweis; Teams haengen nie unter
// einer Station. Leere Stationen sind als leer gekennzeichnet.
const stationen = root.children[0];
assert.ok(stationen.children.every(station =>
  station.children.length === 1 && station.children[0].kind === 'note'));
assert.match(stationen.children[0].meta, /leer \(keine Personen\/Teams zugeordnet\)/);
assert.match(stationen.children[1].meta, /inaktiv · leer/);
assert.match(stationen.children[0].children[0].label, /Keine Personen oder Teams/);
const teams = root.children[1];
assert.match(teams.children[0].meta, /2 Mitglieder · Leitung: Multi Demo/);
assert.match(teams.children[2].meta, /leer/);
assert.equal(teams.children[2].children[0].kind, 'note');
// Rollen unter dem Team: Mitglieder je Rolle aufklappbar
// gruppiert, Mehrfachrollen unter jeder Rolle.
assert.deepEqual(teams.children[0].children.map(node => node.label),
  ['Innenpäppler', 'Außenpäppler', 'Labor']);
assert.deepEqual(teams.children[0].children[2].children.map(node => node.label),
  ['Labor Demo']);
// Mehrfachmitgliedschaft/-rollen: dieselbe membershipId, Teamrollen
// Teamleitung/Stellvertretung gekennzeichnet.
const nordLeader = teams.children[0].children[0].children[0];
const suedDeputy = teams.children[1].children[0].children[0];
assert.equal(nordLeader.membershipId, suedDeputy.membershipId);
assert.match(nordLeader.meta, /Teamleitung · Innenpäppler, Außenpäppler/);
assert.match(suedDeputy.meta, /Stellvertretung/);
// Teamleitung fett: nur der Leader im Team-Kontext ist markiert.
assert.equal(nordLeader.isTeamLeader, true);
assert.equal(suedDeputy.isTeamLeader, false);
// Rollen-Zweig zwischen Teams und Nicht zugeordnet: jede Rolle
// aufklappbar mit ihren Personen, Mehrfachrollen in jeder Rolle,
// Reihenfolge wie HOGCARE_ROLES.
const rollen = root.children[2];
assert.deepEqual(rollen.children.map(node => node.label),
  ['Innenpäppler', 'Außenpäppler', 'Labor']);
assert.deepEqual(rollen.children[0].children.map(node => node.label),
  ['Multi Demo', 'Ohne Team Demo']);
assert.deepEqual(rollen.children[1].children.map(node => node.label), ['Multi Demo']);
assert.match(rollen.children[0].meta, /2 Personen/);
assert.equal(rollen.children[0].children[0].membershipId, 3);
assert.equal(rollen.children[0].children[0].isTeamLeader, false,
  'keine Teamleitung ausserhalb des Team-Kontexts');
// Person ohne Rolle verschwindet nicht, sondern steht unter
// „Ohne Rolle“.
const ohneRolle = buildOrganisationTree({
  ...data, persons: [{ ...person(7, 'Rollenlos Demo', []), teamCount: 0 }],
});
assert.deepEqual(ohneRolle.children[2].children.map(node => node.label),
  ['Ohne Rolle']);
// Nicht zugeordnet: nur Personen ohne Team.
const unassigned = root.children[3];
assert.deepEqual(unassigned.children.map(node => node.label), ['Ohne Team Demo']);

// Eigene Sicht (Paeppler/Labor): keine Stationen, kein
// Nicht-zugeordnet-Zweig, Team-Zweig als "Meine Teams".
const ownRoot = buildOrganisationTree({
  ...data,
  scope: { ...data.scope, canViewStations: false, canViewAllTeams: false, canViewAllPersons: false },
  stations: [], persons: [], teams: [data.teams[0]],
});
assert.deepEqual(ownRoot.children.map(branch => branch.label), ['Meine Teams']);

// Suche: Treffer mit uebergeordneten Knoten, Geschwister weg;
// Team-Treffer behaelt den Teilbaum; ohne Treffer null.
const hit = filterOrganisationTree(root, 'ohne team');
assert.deepEqual(hit.children.map(branch => branch.label),
  ['Rollen', 'Nicht zugeordnet']);
assert.equal(hit.children[1].children[0].label, 'Ohne Team Demo');
const personHit = filterOrganisationTree(root, 'multi');
assert.deepEqual(personHit.children.map(branch => branch.label), ['Teams', 'Rollen']);
assert.deepEqual(personHit.children[0].children.map(team => team.label),
  ['Team Nord', 'Team Süd']);
assert.deepEqual(personHit.children[0].children[0].children.map(n => n.label),
  ['Innenpäppler', 'Außenpäppler']);
const teamHit = filterOrganisationTree(root, 'team nord');
assert.equal(teamHit.children[0].children[0].children.length, 3,
  'Team-Treffer behaelt alle Rollen-Gruppen');
assert.equal(filterOrganisationTree(root, 'gibtsnicht'), null);
assert.equal(filterOrganisationTree(root, '  '), root);
// Umlaut-Faltung in der Suche.
assert.ok(filterOrganisationTree(root, 'sued'));
// Suche trifft Namen/Rollen/Kuerzel, nicht Meta-Zaehler: "team"
// zeigt den Teams-Zweig und die Person "Ohne Team Demo" (Name),
// aber nicht den ganzen Nicht-zugeordnet-Zweig ueber dessen Meta;
// "1" findet nichts, Vereinsname findet die Wurzel.
const teamHitAll = filterOrganisationTree(root, 'team');
assert.deepEqual(teamHitAll.children.map(b => b.label),
  ['Teams', 'Rollen', 'Nicht zugeordnet']);
assert.deepEqual(teamHitAll.children[2].children.map(n => n.label), ['Ohne Team Demo']);
assert.equal(filterOrganisationTree(root, '1'), null);
assert.equal(filterOrganisationTree(root, 'Demo e.V.'), root);
assert.ok(filterOrganisationTree(root, 'labor'));
assert.ok(filterOrganisationTree(root, 'DEMO'));
// Gefilterte Zaehler-Metas zeigen Treffer statt Gesamtzahlen.
const multiHit = filterOrganisationTree(root, 'multi');
assert.match(multiHit.children[0].meta, /2 Treffer/);
assert.match(multiHit.children[0].children[0].meta, /1 Mitglied \(Treffer\)/);

// Aufklappen: Standard Verein+Zweige, alle IDs fuer Alle-aufklappen,
// Flatten fuer Tastatur (zugeklappte Teams verstecken Mitglieder).
assert.deepEqual(defaultExpandedIds(root),
  ['verein', 'stationen', 'teams', 'rollen', 'nicht-zugeordnet']);
assert.ok(expandableIds(root).includes('team:1'));
assert.ok(expandableIds(root).includes('rollen:rolle:labor'),
  'Rollen einzeln aufklappbar');
assert.ok(expandableIds(root).includes('station:1'));
assert.ok(expandableIds(root).includes('team:1:rolle:labor'),
  'Rollen im Team einzeln aufklappbar');
const rows = flattenVisible(root, new Set(defaultExpandedIds(root)));
assert.ok(rows.some(row => row.node.id === 'team:1' && !row.expanded));
assert.ok(!rows.some(row => row.node.membershipId === 3));
const allRows = flattenVisible(root, null);
assert.equal(allRows.filter(row => row.node.membershipId === 3).length, 6,
  'Multi Demo: 2 Teams x 2 Rollen + 2 Rollen im Rollen-Zweig');
assert.equal(
  allRows.find(row => row.node.id === 'team:1:rolle:innenpaeppler:person:3').parentId,
  'team:1:rolle:innenpaeppler');

// Verdrahtung: echte Tree-Semantik, Tastatur, Button-Modus, Suche,
// Aufklappzustand je Verein, keine Schreibaktionen/PII-Felder.
const view = readFileSync(new URL(
  '../src/features/organisation/OrganisationView.tsx', import.meta.url), 'utf8');
for (const needle of [
  'role="tree"', 'role="treeitem"', 'role="group"', 'aria-expanded',
  'aria-level', 'aria-selected', 'ArrowDown', 'ArrowUp', 'ArrowRight',
  'ArrowLeft', 'Home', 'End', 'Enter', 'Alle aufklappen',
  'Alle zuklappen', 'buttonDisplayMode', 'sessionStorage',
  'api/organisation.php?tenantId=', 'data-membership-id',
  // Aufklappzustand je Verein+Nutzer, [] bleibt erhalten.
  'expanded:${tenantId}:${userId}', 'stored === null',
  'organisation-item--leader',
]) assert.ok(view.includes(needle), `OrganisationView ohne ${needle}`);
// Klick zieht den DOM-Fokus auf den Knoten (nicht nur den
// Roving-Tabindex), sonst ist die Tastatursteuerung nach einem
// Mausklick tot, weil der Fokus auf <body> faellt.
assert.match(view, /onClick=\{\(\) => \{\s*\/\/ DOM-Fokus[\s\S]*?focusRow\(node\.id\);/);
// onFocus darf nur den tatsaechlich fokussierten Knoten setzen:
// Das Event blubbert durch die verschachtelten treeitems, sonst
// ueberschreibt zuletzt die Wurzel den fokussierten Knoten.
assert.ok(view.includes('event.target === event.currentTarget'),
  'onFocus ohne target/currentTarget-Pruefung');
assert.ok(!/email|telefon|finder/i.test(view.replace(/Keine Kontakt-\/Finder-PII[^.]*\./, '')),
  'keine Kontakt-/Finder-PII in der Ansicht');
const app = readFileSync(new URL('../src/App.tsx', import.meta.url), 'utf8');
// #237: ein gemeinsamer Menuepunkt mit Umschalter statt zwei Eintraegen.
assert.ok(app.includes("view: 'teams-organisation', label: 'Teams & Organisation'"));
assert.ok(!app.includes("view: 'organisation', label:"));
assert.ok(app.includes('<OrganisationView'));
const css = readFileSync(new URL(
  '../src/features/organisation/organisation.css', import.meta.url), 'utf8');
assert.match(css, /min-height: 44px/);
assert.match(css, /@media \(max-width: 640px\)/);
assert.ok(!/overflow-x:\s*(auto|scroll)/.test(css), 'kein horizontales Scrollen');
assert.ok(!/opacity\s*:/.test(css), 'inaktive Zeilen ohne opacity (Kontrast Meta-Zeile)');
// Teamleitung fett, uebrige Personennamen normal.
assert.match(css, /\.organisation-item--leader > \.organisation-row strong \{[^}]*font-weight: 800/);
assert.match(css, /\.organisation-item--person > \.organisation-row strong \{[^}]*font-weight: 400/);

console.log('organisation ui tests ok');
