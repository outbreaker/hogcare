import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
const app = readFileSync(new URL('../src/App.tsx', import.meta.url), 'utf8');
const css = readFileSync(new URL('../src/styles.css', import.meta.url), 'utf8');
const placesEndpoint = readFileSync(new URL('../public/api/places.php', import.meta.url), 'utf8');
assert.match(app, /Auch für Auswilderung geeignet/);
assert.match(app, /Auch für Winterschlaf geeignet/);
assert.match(app, /\['gehege', 'auswilderung', 'winterschlaf'\]/);
assert.match(app, /Persönlicher Name \(optional\)/);
assert.match(app, /Päppler-Plätze im Überblick/);
assert.match(app, /value\.places\} \$\{value\.places === 1 \? 'Platz' : 'Plätze'\} · Kapazität \$\{value\.capacity\} gesamt · \$\{value\.free\} frei · \$\{value\.occupied\} belegt/);
assert.match(app, /Anzahl der Innen- und Außenplätze sowie deren/);
// #176 Scheibe 2: Platz anlegen/bearbeiten im gemeinsamen FormSheet
// (Overlay/Formularseite, Dirty-Rueckfrage), kein natives Dialog-Element.
assert.doesNotMatch(app, /place-dialog/);
assert.match(app, /<FormSheet open\n      title=\{editingId === null \? 'Platz anlegen' : 'Platz bearbeiten'\}/);
assert.match(app, /dirty=\{formDirty\} busy=\{saving\}/);
assert.match(app, /form-sheet-cancel-action/);
assert.match(app, /allowedPurposes/);
assert.doesNotMatch(css, /\.place-dialog\{/);
assert.match(placesEndpoint, /hogcare_membership_roles_map\(/);
assert.doesNotMatch(placesEndpoint, /'roles' => hogcare_membership_roles\(\$db, \(int\)\$row\['id'\]\)/);
assert.match(app, /Nur freie Plätze/);
assert.match(app, /Alle Orte/);
assert.match(app, /placeTeamFilter/);
assert.match(app, /Voll belegt/);
assert.match(app, /Keine Plätze für diese Auswahl\./);
assert.match(css, /\.place-filters\{/);
// Mobil-Fund #232: Zweck-Checkboxen mobil einspaltig, lange Komposita
// („Auswilderungsplatz“) nicht mitten im Wort umbrechen.
assert.match(css, /\.purpose-grid\{grid-template-columns:1fr\}/);
assert.doesNotMatch(css, /\.purposes label\.check\{[^}]*overflow-wrap:anywhere/);
assert.match(css, /\.purposes label\.check\{[^}]*hyphens:none/);
console.log('places ui tests ok');
assert.match(app, /legacyPurposes = editingId !== null && isCaregiverPlace/);

// #243: Uebersicht-Karten nur Aggregate, Rechte-Gate + Backend-403.
// Feature-Konvention: Komponente/API-Zugriff/CSS in
// src/features/places/, App.tsx importiert/bindet nur ein.
const placesOverview = readFileSync(
  new URL('../src/features/places/PlacesOverview.tsx', import.meta.url), 'utf8');
const placesCss = readFileSync(
  new URL('../src/features/places/places.css', import.meta.url), 'utf8');
assert.match(placesOverview, /Plätze frei \/ belegt/);
assert.match(placesOverview, /Innenpäppler-Plätze/);
assert.match(placesOverview, /Außenpäppler-Plätze/);
assert.match(placesOverview, /Stationsplätze/);
assert.match(placesOverview, /api\/places\.php\?tenantId=\$\{tenantId\}&overview=1/);
assert.match(placesOverview, /import '\.\/places\.css'/);
assert.match(app, /import PlacesOverview from '\.\/features\/places\/PlacesOverview'/);
assert.match(app, /<PlacesOverview key=\{`places-overview-\$\{tenant\.id\}`\} tenantId=\{tenant\.id\}/);
assert.doesNotMatch(app, /function PlacesOverview/);
assert.match(app, /can\(tenant, 'places\.view_summary'\)\s*&& <PlacesOverview/);
assert.doesNotMatch(app, /can\(tenant, 'places\.view_all'\)\s*&& <PlacesOverview/);
assert.match(placesEndpoint, /overviewSummary/);
assert.match(placesCss, /\.places-overview-grid\{/);
assert.match(placesCss, /\.places-overview-card\{/);
assert.doesNotMatch(css, /\.places-overview/);
