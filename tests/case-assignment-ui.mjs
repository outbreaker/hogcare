import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { createServer } from 'vite';

const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
try {
  const { AssignmentSection, TARGET_LABELS, phaseGroups, eligiblePlaces, placeOptionLabel, targetPersons, targetPlaces } =
    await server.ssrLoadModule('/src/features/cases/AssignmentSection.tsx');
  assert.deepEqual(phaseGroups(['stationspersonal']), ['station']);
  assert.deepEqual(phaseGroups(['innenpaeppler', 'tierarzt']), ['innen', 'tierarzt']);
  assert.deepEqual(phaseGroups(['labor']), []);
  const candidates = {
    members: [{ membershipId: 3, displayName: 'Demo Innen', roles: ['innenpaeppler'] },
      { membershipId: 4, displayName: 'Demo Außen', roles: ['aussenpaeppler'] }],
    places: [
      { id: 1, name: 'Box', stationId: 1, ownerMembershipId: null, locationKind: 'innen', capacity: 2, occupied: 1, free: 1 },
      { id: 2, name: 'Fremd', stationId: 1, ownerMembershipId: 4, locationKind: 'innen', capacity: 1, occupied: 0, free: 1 },
      { id: 3, name: 'Andere Station', stationId: 2, ownerMembershipId: null, locationKind: 'innen', capacity: 1, occupied: 0, free: 1 },
      { id: 4, name: 'Eigen Innen', stationId: 1, ownerMembershipId: 3, locationKind: 'innen', locationLabel: 'Innenplatz', purposes: ['box'], purposeLabels: ['Box'], capacity: 1, occupied: 0, free: 1 },
      { id: 6, name: 'Eigen Innen', stationId: 1, ownerMembershipId: 3, locationKind: 'innen', locationLabel: 'Innenplatz', purposes: ['gehege'], purposeLabels: ['Gehege'], capacity: 2, occupied: 1, free: 1 },
      { id: 5, name: 'Eigen Außen', stationId: 1, ownerMembershipId: 3, locationKind: 'aussen', capacity: 1, occupied: 0, free: 1 },
      { id: 7, name: 'Wintergehege', stationId: 1, ownerMembershipId: 4, locationKind: 'aussen', locationLabel: 'Außenplatz', purposes: ['gehege', 'winterschlaf'], purposeLabels: ['Gehege', 'Winterschlafplatz'], capacity: 2, occupied: 1, free: 1 },
    ],
  };
  // Eigene Plätze nur bei passender Innen-/Außen-Rolle (Copilot-Fund
  // #135): Innen sieht Stations- + eigenen Innenplatz, nicht den
  // eigenen Außenplatz; Außen umgekehrt, Mehrfachrolle beide.
  assert.deepEqual(eligiblePlaces(candidates, 1, 3, ['innenpaeppler']).map(p => p.id), [1, 4, 6]);
  assert.deepEqual(eligiblePlaces(candidates, 1, 3, ['aussenpaeppler']).map(p => p.id), [1, 5]);
  assert.deepEqual(
    eligiblePlaces(candidates, 1, 3, ['innenpaeppler', 'aussenpaeppler']).map(p => p.id),
    [1, 4, 6, 5]);
  assert.deepEqual(eligiblePlaces(candidates, 1, 3, ['stationspersonal']).map(p => p.id), [1],
    'Station ohne Innen-/Außen-Rolle keine eigenen Plätze');
  assert.deepEqual(eligiblePlaces(candidates, 1, 3, ['tierarzt']), [], 'Tierarzt ohne Platz');
  assert.deepEqual(eligiblePlaces(candidates, 1, 3, ['labor']), [], 'Labor ohne Platz');

  // Gleiche persoenliche Namen bleiben ueber Art/Zweck und Kennung
  // unterscheidbar (#184, Copilot-High PR #187).
  assert.equal(placeOptionLabel(candidates.places[3]),
    'Eigen Innen · Innenplatz · Box (#4) (1 frei von 1, 0 belegt)');
  assert.equal(placeOptionLabel(candidates.places[4]),
    'Eigen Innen · Innenplatz · Gehege (#6) (1 frei von 2, 1 belegt)');

  candidates.placeTotals = [
    { ownerMembershipId: 3, stationId: 1, locationKind: 'innen', purpose: null, free: 2, total: 4 },
    { ownerMembershipId: 4, stationId: 1, locationKind: 'aussen', purpose: null, free: 1, total: 2 },
  ];
  candidates.stations = [{ id: 1, name: 'Demo-Station', code: 'DEMO' }];
  candidates.veterinarians = [{ id: 7, name: 'Demo Praxis', contactPerson: null, phone: null, email: null, city: 'Demo-Ort' }];
  // Zieltyp-Listen (#204): Rolle + frei/gesamt und Suche. Winterschlaf
  // ist kein Zieltyp, sondern Zweck eines Aussenplatzes.
  assert.deepEqual(Object.keys(TARGET_LABELS), ['innen', 'aussen', 'station', 'tierarzt']);
  assert.deepEqual(targetPersons(candidates, 'innen', 1, 'demo').map(p => [p.membershipId, p.free, p.total]), [[3, 2, 4]]);
  assert.deepEqual(targetPersons(candidates, 'aussen', 1, '').map(p => [p.membershipId, p.free, p.total]), [[4, 1, 2]]);
  // Kompakte Liste (#204): Team-Filter, volle default ausgeblendet,
  // aktuell zugewiesene Person bleibt sichtbar, Sortierung frei absteigend.
  candidates.members.push(
    { membershipId: 5, displayName: 'Demo Voll', roles: ['aussenpaeppler'],
      teams: [{ id: 1, name: 'Demo Team Nord' }] },
    { membershipId: 6, displayName: 'Demo Viel', roles: ['aussenpaeppler'],
      teams: [{ id: 2, name: 'Demo Team Süd' }] });
  candidates.members[1].teams = [{ id: 1, name: 'Demo Team Nord' }];
  candidates.teams = [{ id: 1, name: 'Demo Team Nord' }, { id: 2, name: 'Demo Team Süd' }];
  candidates.placeTotals.push(
    { ownerMembershipId: 5, stationId: 1, locationKind: 'aussen', purpose: null, free: 0, total: 2, occupied: 2 },
    { ownerMembershipId: 6, stationId: 1, locationKind: 'aussen', purpose: null, free: 3, total: 3, occupied: 0 });
  assert.deepEqual(targetPersons(candidates, 'aussen', 1, '').map(p => p.membershipId), [6, 4],
    'full hidden by default, most free first');
  assert.deepEqual(targetPersons(candidates, 'aussen', 1, '', { showFull: true }).map(p => p.membershipId), [6, 4, 5]);
  assert.deepEqual(targetPersons(candidates, 'aussen', 1, '', { currentMembershipId: 5 }).map(p => p.membershipId), [6, 4, 5],
    'current assignee stays visible when full');
  assert.deepEqual(targetPersons(candidates, 'aussen', 1, '', { teamId: 1 }).map(p => p.membershipId), [4]);
  assert.deepEqual(targetPersons(candidates, 'aussen', 1, 'süd').map(p => p.membershipId), [6],
    'search matches team name');
  assert.deepEqual(targetPlaces(candidates, 'innen', 1, 3).map(p => p.id), [4, 6]);
  assert.deepEqual(targetPlaces(candidates, 'aussen', 1, 4).map(p => p.id), [7]);
  assert.match(placeOptionLabel(candidates.places.at(-1)), /Winterschlafplatz/);
  const base = { tenantId: 1, caseId: 2, stationId: 1, status: 'aktiv',
    candidates, csrfToken: 'test', onCsrfToken: () => {}, onChanged: () => {} };
  const assignment = { id: 9, membershipId: 3, memberName: 'Demo Innen', placeId: 1,
    placeName: 'Box', phase: 'innen', phaseLabel: 'Innenpflege', assignedByName: 'Demo Leitung',
    assignedAt: '2026-12-26T09:05:00', handoverNote: 'Demo Info', endedAt: null,
    endReason: null, declineReason: null, isActive: true };
  const station = renderToStaticMarkup(React.createElement(AssignmentSection, {
    ...base, assignment, history: [assignment], canAssign: true, isAssignedToMe: false,
  }));
  assert.match(station, /Zuweisung/);
  assert.match(station, /Demo Innen/);
  assert.match(station, /Übergabe-Info: Demo Info/);
  // #185: Bearbeiten nur noch per FormSheet-Overlay, kein dauerhaftes
  // Inline-Formular; in der Akte steht nur der Ausloeser.
  assert.match(station, /aria-label="Zuweisung ändern"/);
  assert.doesNotMatch(station, /Übergabe speichern/);
  assert.doesNotMatch(station, /<textarea/);
  assert.doesNotMatch(station, /Zuweisung entziehen/);
  assert.match(station, /Zuweisungs-Historie/);

  const mine = renderToStaticMarkup(React.createElement(AssignmentSection, {
    ...base, assignment, history: [assignment], canAssign: false, isAssignedToMe: true,
    candidates: null,
  }));
  assert.match(mine, /Ihnen zugewiesen/);
  assert.match(mine, /Zuweisung ablehnen/);
  assert.doesNotMatch(mine, /Übergabe speichern/);

  const unassigned = renderToStaticMarkup(React.createElement(AssignmentSection, {
    ...base, assignment: null, canAssign: true, isAssignedToMe: false,
    history: [{ ...assignment, isActive: false, endReason: 'ablehnung',
      declineReason: 'Demo Grund', endedAt: '2026-12-26T10:00:00' }],
  }));
  assert.match(unassigned, /Nicht zugewiesen/);
  assert.match(unassigned, /Ablehnungsgrund: Demo Grund/);
  assert.match(unassigned, /aria-label="Zuweisen"/);

  const closed = renderToStaticMarkup(React.createElement(AssignmentSection, {
    ...base, status: 'abgeschlossen', assignment: null, history: [],
    canAssign: true, isAssignedToMe: false,
  }));
  assert.doesNotMatch(closed, /aria-label="Zuweisen"/);

  const component = readFileSync('src/features/cases/AssignmentSection.tsx', 'utf8');
  const cases = readFileSync('src/features/cases/CasesView.tsx', 'utf8');
  assert.match(cases, /<AssignmentSection/);
  assert.match(cases, /lastDecline/);
  // Fallliste: ohne aktive Zuweisung immer „Nicht zugewiesen“,
  // auch bei abgeschlossenem Fall (Copilot-Fund #135); der
  // Abschluss steht separat daneben statt den Status zu ersetzen.
  assert.match(cases, /: 'Nicht zugewiesen'\}/);
  assert.doesNotMatch(cases, /item\.status === 'aktiv' \? 'Nicht zugewiesen'/);
  assert.match(cases, /item\.status === 'abgeschlossen' \? ' · Abgeschlossen'/);
  // FormSheet-Muster (#176/#185): Dirty gegen Ausgangsstand, Busy
  // sperrt Schliessen, Abbrechen laeuft ueber die Sheet-Rueckfrage,
  // Erfolg schliesst, Fehler bleibt im Formular.
  assert.match(component, /import FormSheet from '..\/..\/FormSheet'/);
  assert.match(component, /<FormSheet open title=\{assignment \? 'Zuweisung ändern' : 'Fall zuweisen'\}/);
  assert.match(component, /dirty=\{stateKey !== initialAssign\}/);
  assert.match(component, /dirty=\{declineReason !== ''\} busy=\{busy\}/);
  assert.match(component, /querySelector<HTMLButtonElement>\('\.form-sheet-close'\)\?\.click\(\)/);
  assert.match(component, /\.then\(saved => \{ if \(saved\) \{ setSheet\(null\); onChanged\(\); \} \}\)/);
  // Gespeicherte Übergabe-Info wird beim Oeffnen vorbelegt, damit
  // Speichern bei gleicher Zuweisung sie editiert/leert statt sie
  // still zu verwerfen oder ungewollt zu löschen (Copilot-Fund #135).
  assert.match(component, /const note = assignment\?\.handoverNote \?\? '';/);
  assert.match(component, /expectedCurrentAssignmentId/);
  assert.match(component, /expectedHandoverNote: assignment\.handoverNote/);
  assert.match(component, /setHandoverNote\(assignment\?\.handoverNote \?\? ''\)/);
  // Schnellaktion im Kartenkopf (#209) öffnet dasselbe Formular
  // per Event, aber nur für diesen Fall/Verein und nur, wenn der
  // Button hier sichtbar wäre (aktiv, canAssign, Kandidaten).
  assert.match(component, /ASSIGNMENT_OPEN_EVENT = 'hogcare:case-assignment-open'/);
  assert.match(component, /target\?\.tenantId !== tenantId \|\| target\?\.caseId !== caseId/);
  assert.match(component, /if \(closed \|\| !canAssign \|\| !candidates \|\| sheet \|\| busy\) return;\s*openAssign\(\);/);
  assert.match(cases, /ASSIGNMENT_OPEN_EVENT/);
  assert.match(component, /X-CSRF-Token/);
  assert.match(component, /csrf_invalid/);
  assert.doesNotMatch(component, /confirm\(/);
  assert.doesNotMatch(component, /finder/i);
  // Zieltyp zuerst (#204) inkl. Station ohne Person, Tierarzt-Anlage,
  // Zusammenfassung, Button-Modus und hellrotem Abbrechen.
  for (const needle of ['1. Zieltyp', 'Innenpäppler', 'Außenpäppler',
    'kein freier Platz', 'frei von', 'Ohne bestimmte Person',
    'Alle Teams', 'Volle anzeigen', 'Infos ▾', 'aria-expanded',
    'role="combobox"', 'role="listbox"', 'aria-activedescendant',
    'Person wählen – Name oder Team filtern', 'personKeyDown',
    'Ein freier Platz wird belegt',
    'Neuen Tierarzt anlegen', 'createVeterinarian', 'confirmDuplicate',
    'Zusammenfassung:', 'targetType: target', 'buttonDisplayMode',
    'cases-assignment-cancel']) {
    assert.ok(component.includes(needle), `assignment target UI: ${needle}`);
  }
  assert.doesNotMatch(component, /winterschlaf: 'Winterschlaf'/);
  // Kein Platzwahl-Schritt bei Paepplern (#204): nur Anzahl, Server
  // belegt einen freien Platz; Stationsplatz bleibt optional.
  assert.doesNotMatch(component, /3\. Platz/);
  assert.match(component, /placeId: target === 'station' && placeId/);
  assert.match(component, /3\. Stationsplatz \(optional\)/);
  // Copilot-Funde #210: Notiz nur ans Originalziel, aktueller
  // (voller) Stationsplatz sichtbar, Duplikatbestaetigung erlischt
  // bei Feldänderung, Enter in Suche speichert nicht. Button-Modus
  // gilt auch fuer Speichern/Entziehen/Ablehnen (#204), kein
  // alwaysText in der Zuweisung; Platzfehler laedt die Liste neu.
  assert.doesNotMatch(component, /alwaysText/);
  for (const needle of ['function noteFor', 'chooseStation', 'chooseVet',
    'aktuell zugewiesen', 'Trotzdem anlegen',
    "code?.startsWith('place_')",
    "event.key === 'Enter'", 'aria-pressed']) {
    assert.ok(component.includes(needle), `assignment copilot fix: ${needle}`);
  }
  // Personen-Dropdown (#210): Combobox mit Filter, Pfeiltasten,
  // Escape schliesst nur das Dropdown; Checkbox-Text in einer
  // Zeile (spezifischer als .form-sheet-body label{display:grid}).
  assert.match(component, /event\.key === 'ArrowDown'/);
  assert.match(component, /event\.key === 'Escape' && personOpen/);
  assert.match(component, /<span>Volle anzeigen/);
  const casesCss = readFileSync('src/features/cases/cases.css', 'utf8');
  assert.match(casesCss, /\.cases-assignment-targets input\[type=radio\]:focus\{outline:none\}/);
  assert.match(casesCss, /input\[type=radio\]:focus-visible\{outline:2px solid var\(--green\)/);
  assert.match(casesCss, /\.cases-assignment-form label\.cases-assignment-showfull\{display:flex/);
  assert.match(casesCss, /\.cases-assignment-dropdown\{position:absolute/);
} finally {
  await server.close();
}
console.log('case assignment ui tests ok');
