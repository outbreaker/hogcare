import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
  caregiverSections, collectCaregiverCases, nextTaskByCase, taskLabel,
  CAREGIVER_QUICK_ACTIONS,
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

// Alle eigenen Fälle laden (Copilot #231): Seiten über den
// Keyset-Cursor nachladen, auch über die 200er-Grenze hinaus,
// Überlappungen deduplizieren, Cursor-Fortschritt erzwingen.
{
  const cursors = [];
  const page = (from, count, nextCursor) => ({
    cases: Array.from({ length: count }, (_, i) => ({ id: from + i })),
    nextCursor,
  });
  const all = await collectCaregiverCases(async cursor => {
    cursors.push(cursor);
    if (!cursor) return page(1, 200,
      { cursorIntakeAt: '2026-12-30T08:00:00', cursorCaseId: 200 });
    if (cursor.cursorCaseId === 200) return page(200, 51,
      { cursorIntakeAt: '2026-12-29T08:00:00', cursorCaseId: 250 });
    return page(251, 5, null);
  });
  assert.equal(all.length, 255);
  assert.equal(all.at(-1).id, 255);
  assert.deepEqual(cursors.map(c => c?.cursorCaseId ?? null), [null, 200, 250]);
  await assert.rejects(collectCaregiverCases(async () => ({
    cases: [{ id: 1 }],
    nextCursor: { cursorIntakeAt: '2026-12-30T08:00:00', cursorCaseId: 1 },
  })), /nicht vollständig geladen/);
  assert.deepEqual(await collectCaregiverCases(async () => ({})), []);
}

const view = readFileSync('src/features/caregiver/CaregiverHome.tsx', 'utf8');
// Serverseitig gescopt: nur eigene Fälle je Phase, Aufgaben eigene.
assert.match(view, /assignment=mine&status=aktiv/);
assert.match(view, /phase=\$\{section\.phase\}/);
assert.match(view, /collectCaregiverCases/);
assert.match(view, /cursorIntakeAt=/);
assert.match(view, /cursorCaseId=/);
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
// Gabe dokumentieren öffnet das Gabe-Formular per Event statt
// nur den Medikation-Tab zu zeigen (Copilot #231).
assert.match(app, /MEDICATION_EVENT_OPEN_EVENT/);
assert.doesNotMatch(app, /action === 'decline'\s*\n?\s*\|\| action === 'medication'\) return/);
assert.match(app, /form\.cases-medication-form/);
const nav = readFileSync('src/features/cases/case-navigation.js', 'utf8');
assert.match(nav, /MEDICATION_EVENT_OPEN_EVENT = 'hogcare:case-medication-event-open'/);
const medication = readFileSync('src/features/cases/MedicationSection.tsx', 'utf8');
assert.match(medication, /addEventListener\(MEDICATION_EVENT_OPEN_EVENT/);
assert.match(medication, /detail\?\.tenantId === tenantId && detail\?\.caseId === caseId/);
assert.match(medication, /pendingGabeOpenRef/);
assert.match(medication, /detail\.handled = true/);
assert.match(app, /if \(detail\.handled\) window\.clearInterval\(timer\)/);
assert.match(medication, /Keine offene Gabe ist aktuell fällig/);
assert.match(medication, /Die Gabe ist für Sie nicht freigegeben/);
assert.match(medication, /open\(\{ kind: 'event', order, due,/);
const docs = readFileSync('docs/funktionen.md', 'utf8');
assert.match(docs, /Stationsrunde/);
assert.match(docs, /Meine Pflegefälle/);
console.log('caregiver-ui ok');
