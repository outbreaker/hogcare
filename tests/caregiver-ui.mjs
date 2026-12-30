import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
  caregiverSections, nextTaskByCase, taskLabel, CAREGIVER_QUICK_ACTIONS,
} from '../src/features/caregiver/caregiver.js';

// Rollen-Startansichten (#168): nur Päppler-Rollen, Mehrfachrolle
// bekommt beide Bereiche, Labor/Station keinen.
assert.deepEqual(caregiverSections(['innenpaeppler']).map(s => s.title),
  ['Stationsrunde']);
assert.deepEqual(caregiverSections(['aussenpaeppler']).map(s => s.title),
  ['Meine Pflegefälle']);
assert.deepEqual(
  caregiverSections(['innenpaeppler', 'aussenpaeppler']).map(s => s.phase),
  ['innen', 'aussen']);
assert.deepEqual(caregiverSections(['labor']), []);
assert.deepEqual(caregiverSections(['stationspersonal']), []);
assert.deepEqual(caregiverSections([]), []);

// Nächste Aufgabe je Fall: nur offene, früheste Fälligkeit.
const next = nextTaskByCase([
  { caseId: 1, type: 'feeding', dueAt: '2026-12-30T12:00:00', event: null },
  { caseId: 1, type: 'weighing', dueAt: '2026-12-30T08:00:00', event: null },
  { caseId: 1, type: 'medication', dueAt: '2026-12-30T07:00:00',
    event: { status: 'gegeben' }, medication: { name: 'Demo-Mittel' } },
  { caseId: 2, type: 'medication', dueAt: '2026-12-30T09:00:00',
    event: null, medication: { name: 'Demo-Mittel' } },
]);
assert.equal(next.get(1).type, 'weighing');
assert.equal(taskLabel(next.get(2)), 'Medikation geben: Demo-Mittel');
assert.equal(taskLabel(null), 'Keine Aufgabe heute');

// Schnellaktionen deutsch, ohne Foto (Rest #29), Gabe im
// Medikation-Tab, Kontakt zur Station über Meldungsformular.
assert.deepEqual(CAREGIVER_QUICK_ACTIONS.map(a => a.label),
  ['Gewicht', 'Fütterung', 'Beobachtung', 'Gabe dokumentieren',
    'Station kontaktieren']);
assert.equal(CAREGIVER_QUICK_ACTIONS.find(a => a.key === 'medication').tab,
  'medikation');

const view = readFileSync('src/features/caregiver/CaregiverHome.tsx', 'utf8');
// Serverseitig gescopt: nur eigene Fälle je Phase, Aufgaben eigene.
assert.match(view, /assignment=mine&status=aktiv/);
assert.match(view, /phase=\$\{section\.phase\}/);
assert.match(view, /api\/tasks\.php\?tenantId=\$\{tenantId\}&scope=eigene/);
// Übergabe sichtbar bestätigt, Ablehnung und Vorgeschichte erreichbar.
assert.match(view, /Übergabe bestätigt · Ihnen zugewiesen/);
assert.match(view, /Ablehnung melden/);
assert.match(view, /Vorgeschichte lesen/);
assert.match(view, /Foto-Upload ist noch nicht freigeschaltet/);
// Keine Roh-Codes/Finder-PII in der Kartenansicht.
assert.doesNotMatch(view, /finder|adult|closureType/);
const css = readFileSync('src/features/caregiver/caregiver.css', 'utf8');
assert.match(css, /min-height:48px/);
const app = readFileSync('src/App.tsx', 'utf8');
assert.match(app, /CaregiverHome/);
assert.match(app, /HISTORY_OPEN_EVENT/);
assert.match(app, /ALERT_REPORT_OPEN_EVENT/);
const docs = readFileSync('docs/funktionen.md', 'utf8');
assert.match(docs, /Stationsrunde/);
assert.match(docs, /Meine Pflegefälle/);
console.log('caregiver-ui ok');
