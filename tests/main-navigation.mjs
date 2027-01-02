import assert from 'node:assert';
import { readFileSync } from 'node:fs';
import {
  MAIN_VIEWS, adminTabHash, isMainView, mainViewHash, parseAdminTab, parseMainView,
} from '../src/main-navigation.js';

// Reload in der Tagesliste bleibt in der Tagesliste (#163): Die
// Hauptansicht steht als #view=<key> im Hash und wird beim Start
// wieder gelesen. Fallakte/Fallaufnahme sind keine Hauptansichten.
assert.equal(parseMainView('#view=tagesliste'), 'tagesliste');
assert.equal(parseMainView('#view=uebersicht'), 'uebersicht');
assert.equal(parseMainView('#view=einstellungen'), 'einstellungen');
assert.equal(parseMainView('#view=fallakte'), null);
assert.equal(parseMainView('#view=fallaufnahme'), null);
assert.equal(parseMainView('#view=unbekannt'), null);
assert.equal(parseMainView('#view='), null);
assert.equal(parseMainView(''), null);
assert.equal(parseMainView(null), null);
assert.equal(isMainView('tagesliste'), true);
assert.equal(isMainView('fallakte'), false);
assert.ok(MAIN_VIEWS.includes('tagesliste'));
// Gemeinsamer Menuepunkt Teams/Organisation (#237): neuer und
// Alt-Links bilden auf ihn ab, sein Vereins-Parameter ist kein
// Etikett-Deep-Link; bei anderen Ansichten bleibt tenant fremd.
assert.equal(parseMainView('#view=teams-organisation&ansicht=organisation&tenant=7'),
  'teams-organisation');
assert.equal(parseMainView('#view=teams'), 'teams-organisation');
assert.equal(parseMainView('#view=organisation&tenant=7'), 'teams-organisation');
assert.equal(parseMainView('#view=tagesliste&tenant=7'), null);
assert.ok(!MAIN_VIEWS.includes('teams'));
assert.ok(!MAIN_VIEWS.includes('organisation'));

// Token-/Etikett-Deep-Links besitzen den Hash: nie als
// Hauptansicht lesen, auch wenn zusätzlich ein view darin steht.
assert.equal(parseMainView('#invite=geheim&view=tagesliste'), null);
assert.equal(parseMainView('#reset=geheim&view=tagesliste'), null);
assert.equal(parseMainView('#tenant=1&case=2&view=tagesliste'), null);
assert.equal(parseMainView('#tenant=1&sample=2&view=labor'), null);

// Synchronisieren setzt die Ansicht, entfernt Token-/Deep-Link-
// Parameter und den veralteten Fallakten-Tab, erhält aber
// unbekannte Parameter. Ungültig gilt als Übersicht.
assert.equal(mainViewHash('', 'tagesliste'), '#view=tagesliste');
assert.equal(mainViewHash('#view=uebersicht', 'tagesliste'), '#view=tagesliste');
assert.equal(mainViewHash('#tab=pflege', 'tagesliste'), '#view=tagesliste');
assert.equal(
  mainViewHash('#invite=geheim&reset=geheim&tenant=1&case=2&sample=3&tab=pflege&x=1', 'labor'),
  '#x=1&view=labor');
assert.equal(mainViewHash('#view=tagesliste', 'unbekannt'), '#view=uebersicht');

// Verdrahtung in der App: Startansicht aus dem Hash, aktive
// Hauptansicht per replaceState zurückschreiben (kein eigener
// History-Eintrag, Akte/Aufnahme pushen darüber), manueller
// Hashwechsel wechselt die Hauptansicht, offene Akte/Aufnahme
// und noch nicht konsumierte Deep-Links bleiben unangetastet.
const app = readFileSync('src/App.tsx', 'utf8');
assert.match(app, /parseMainView\(window\.location\.hash\)/);
assert.match(app, /adminTabHash\(window\.location\.hash/);
assert.match(app, /window\.history\.replaceState\(window\.history\.state, '',\s*window\.location\.pathname \+ window\.location\.search \+ hash\);/);
assert.match(app, /if \(!isMainView\(view\) \|\| view === 'teams-organisation'\s*\|\| inviteToken \|\| resetToken\s*\|\| labelTarget \|\| sampleLabelTarget\) return;/);
// Ungespeicherter Matrix-Entwurf (#259) oeffnet beim Hash-Wechsel
// weg aus der Verwaltung dieselbe Rueckfrage wie interne
// Navigation und wendet den gewuenschten Hash erst nach
// Verwerfen an, sonst wechselt die Hauptansicht direkt.
assert.match(app, /guardPermissionsLeave/);
assert.match(app, /if \(mainView && !formSheetOpen\(\)\s*&& !caseTargetRef\.current && !intakeTargetRef\.current\) \{[\s\S]*setView\(mainView\);/);
// Teams/Organisation synchronisiert seinen Hash selbst (#237),
// generische Synchronisierung laesst ihn stehen.
assert.match(app, /view === 'teams-organisation'\s*\|\| inviteToken/);
// Nicht berechtigte Hash-Ansicht wird auf Uebersicht zurueckgesetzt
// (State + Hash), Statistik behaelt ihre Verweigerungsansicht (#239).
assert.match(app, /if \(!allowed\) setView\('uebersicht'\);/);
assert.match(app, /view === 'statistik'\) return;/);
assert.match(app, /can\(currentTenant, entry\.permission\)/);
// Verwaltung als Tabs (#272): Deep-Link, Alt-Anker, Statistik-Alias
// auf Rechte, Tab bleibt nur in der Verwaltung erhalten.
assert.equal(parseAdminTab('#view=verwaltung&tab=branding'), 'branding');
assert.equal(parseAdminTab('#view=verwaltung&tab=statistik'), 'rechte');
assert.equal(parseAdminTab('#verwaltung-rechte'), 'rechte');
assert.equal(parseAdminTab('#view=verwaltung'), null);
assert.equal(adminTabHash('', 'audit'), '#view=verwaltung&tab=audit');
assert.equal(mainViewHash('#view=verwaltung&tab=branding', 'verwaltung'),
  '#view=verwaltung&tab=branding');
assert.equal(mainViewHash('#view=verwaltung&tab=branding', 'labor'), '#view=labor');
console.log('main navigation tests ok');
