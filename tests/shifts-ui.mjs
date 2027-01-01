import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
  absMinutes, addDays, berlinWallFromAbsMinutes, demandCoverage,
  demandDaySummary, demandTemplateActiveOn, demandTemplateHasOccurrence,
  demandTemplateMaxSimultaneous, demandTemplateOverlap,
  demandWindowDaySlice, demandWindowHasOpenDayGap,
  effectiveDemandWindows, filterShiftSlots, findShiftConflicts,
  intervalsOverlap, isLoadedDemandDate, layoutShiftDay, layoutShiftEntries,
  loadedDemandDateRange, mondayOf, shiftDayEntries,
  shiftTimeRange, slotInterval, weekDays,
} from '../src/features/shifts/shift-calendar.js';

const calendar = readFileSync('src/features/shifts/ShiftCalendar.tsx', 'utf8');
const css = readFileSync('src/features/shifts/shifts.css', 'utf8');
const lib = readFileSync('public/api/shifts-lib.php', 'utf8');
const api = readFileSync('public/api/shifts.php', 'utf8');
const docs = readFileSync('docs/funktionen.md', 'utf8');

// Woche Mo-So, auch ueber Monats-/Jahresgrenze und am Sonntag.
assert.equal(mondayOf('2026-12-29'), '2026-12-28'); // Dienstag
assert.equal(mondayOf('2027-01-03'), '2026-12-28'); // Sonntag gehoert zur Vorwoche
assert.equal(mondayOf('2026-12-28'), '2026-12-28');
assert.deepEqual(weekDays('2026-12-28'), [
  '2026-12-28', '2026-12-29', '2026-12-30', '2026-12-31',
  '2027-01-01', '2027-01-02', '2027-01-03',
]);
assert.equal(addDays('2026-12-28', -7), '2026-12-21');
assert.equal(addDays('2026-02-28', 1), '2026-03-01');

// Intervalle inkl. Uebernacht; Beginn = Ende ist ungueltig.
assert.equal(slotInterval('2026-12-29', '08:00', '08:00'), null);
const overnight = slotInterval('2026-12-29', '22:00', '06:00');
assert.equal(overnight.end - overnight.start, 8 * 60);

// Zeitumstellung (DST): absolute Minuten sind Epoch-Minuten aus
// Berliner Wandzeit. Fruehjahrstag 23, Herbsttag 25 Stunden;
// doppelte Stunde = Winterzeit (wie PHP-Backend), nicht
// existierende Stunde wird vorgeschoben (02:30 -> 03:30).
assert.equal(absMinutes('2026-03-30', '00:00')
  - absMinutes('2026-03-29', '00:00'), 23 * 60, 'Fruehjahrstag 23 Std.');
assert.equal(absMinutes('2026-10-26', '00:00')
  - absMinutes('2026-10-25', '00:00'), 25 * 60, 'Herbsttag 25 Std.');
assert.equal(absMinutes('2026-10-25', '02:30') * 60, 1792891800,
  'doppelte Stunde als Winterzeit wie PHP');
assert.equal(absMinutes('2026-03-29', '02:30'),
  absMinutes('2026-03-29', '03:30'), 'nicht existierende Stunde vorgeschoben');
assert.deepEqual(berlinWallFromAbsMinutes(absMinutes('2026-10-25', '02:30')),
  { date: '2026-10-25', time: '02:30' });
const springNight = slotInterval('2026-03-28', '22:00', '06:00');
assert.equal(springNight.end - springNight.start, 7 * 60,
  'Uebernacht in die Sommerzeit ist eine Stunde kuerzer');
const fallNight = slotInterval('2026-10-24', '22:00', '06:00');
assert.equal(fallNight.end - fallNight.start, 9 * 60,
  'Uebernacht in die Winterzeit ist eine Stunde laenger');
// Template-Ueberschneidung wie serverseitig in Normal- und
// Umstellungswochen: Wandzeiten sehen frei aus, wirksame
// Zeitpunkte kollidieren am Umstellungssonntag.
const dstTemplate = (weekday, startsAt, endsAt) => ({ weekday, startsAt, endsAt });
assert.equal(demandTemplateOverlap(
  dstTemplate(7, '03:00', '04:00'),
  [dstTemplate(6, '23:00', '02:30')])?.weekday, 6,
  'Fruehjahrs-Spill Sa->So kollidiert mit Sonntag-Fenster');
assert.equal(demandTemplateOverlap(
  dstTemplate(7, '03:00', '04:00'),
  [dstTemplate(6, '23:00', '02:00')]), null,
  'DST-Anschlusszeit Sa->So bleibt frei');
assert.equal(demandTemplateOverlap(
  dstTemplate(7, '02:30', '03:30'),
  [dstTemplate(7, '01:30', '02:30')]), null,
  'DST-Anschlusszeit Sonntag bleibt frei');
// Geltungszeitraum: getrennte Zeitraeume duerfen dieselbe Zeit
// belegen, ueberschneidende nicht; leer = ohne Begrenzung.
assert.equal(demandTemplateOverlap(
  { ...dstTemplate(3, '08:00', '12:00'), startsOn: '2027-01-06', endsOn: '2027-01-06' },
  [{ ...dstTemplate(3, '08:00', '12:00'), startsOn: '2026-12-30', endsOn: '2026-12-30' }]),
null, 'Nachfolger mit getrenntem Zeitraum kollidiert nicht');
assert.ok(demandTemplateOverlap(
  { ...dstTemplate(3, '08:00', '12:00'), startsOn: '2026-12-30', endsOn: null },
  [{ ...dstTemplate(3, '08:00', '12:00'), startsOn: null, endsOn: '2026-12-30' }]),
'ueberschneidender Zeitraum kollidiert');
// Nur echte gemeinsame Starttage kollidieren: Zeitraum-
// Ueberschneidung nur an einem anderen Wochentag (Mo-Fenster
// 05.-06.01. gegen 06.-12.01., gemeinsamer Tag ist Dienstag)
// und Sommer-Fenster ohne Umstellungssonntag sind frei, der
// Uebernacht-Spill ueber eine Periodengrenze kollidiert dagegen.
assert.equal(demandTemplateOverlap(
  { ...dstTemplate(1, '08:00', '12:00'), startsOn: '2026-01-05', endsOn: '2026-01-06' },
  [{ ...dstTemplate(1, '08:00', '12:00'), startsOn: '2026-01-06', endsOn: '2026-01-12' }]),
null, 'Zeitraum-Ueberschneidung ohne gemeinsamen Wochentag frei');
assert.equal(demandTemplateOverlap(
  { ...dstTemplate(7, '03:00', '04:00'), startsOn: '2026-06-01', endsOn: '2026-08-31' },
  [{ ...dstTemplate(6, '23:00', '02:30'), startsOn: '2026-06-01', endsOn: '2026-08-31' }]),
null, 'Sommer-Fenster ohne Umstellungssonntag frei');
assert.ok(demandTemplateOverlap(
  { ...dstTemplate(7, '03:00', '04:00'), startsOn: '2026-03-29', endsOn: '2026-03-29' },
  [{ ...dstTemplate(6, '23:00', '02:30'), startsOn: '2026-03-28', endsOn: '2026-03-28' }]),
'Spill ueber Periodengrenze am Umstellungssonntag kollidiert');
assert.ok(demandTemplateOverlap(
  { ...dstTemplate(7, '01:00', '03:00'), startsOn: '2026-06-07', endsOn: '2026-06-07' },
  [{ ...dstTemplate(6, '22:00', '02:00'), startsOn: '2026-06-06', endsOn: '2026-06-06' }]),
'Spill ueber Periodengrenze kollidiert auch ohne DST');
assert.equal(demandTemplateOverlap(
  { ...dstTemplate(7, '02:45', '04:00'), startsOn: '2026-03-29', endsOn: '2026-03-29' },
  [{ ...dstTemplate(7, '02:30', '03:00'), startsOn: '2026-03-29', endsOn: '2026-03-29' }]),
null, 'leeres Fenster nur am Umstellungssonntag kollidiert nicht');
// Nie wirksame Fenster: Wochentag kommt im Zeitraum nicht vor
// oder einziges Vorkommen ist leer (Umstellungssonntag).
assert.equal(demandTemplateHasOccurrence(
  { ...dstTemplate(5, '08:00', '12:00'), startsOn: '2026-12-30', endsOn: '2026-12-30' }),
false, 'Freitag-Fenster nur Mittwoch nie wirksam');
assert.equal(demandTemplateHasOccurrence(
  { ...dstTemplate(7, '02:30', '03:00'), startsOn: '2026-03-29', endsOn: '2026-03-29' }),
false, 'leeres Fenster nur am Umstellungssonntag nie wirksam');
assert.equal(demandTemplateHasOccurrence(
  { ...dstTemplate(7, '02:30', '03:00'), startsOn: '2026-03-29', endsOn: '2026-04-05' }),
true, 'Fenster ab Umstellungssonntag in Folgewoche wirksam');
// Limit zaehlt gleichzeitig wirksame Fenster, nicht paarweise:
// 12 einzelne Mittwoche nacheinander plus langer Nachfolger = 2.
const sequentialWednesdays = Array.from({ length: 12 }, (_, index) => {
  const date = addDays('2026-01-07', index * 7);
  return { ...dstTemplate(3, '08:00', '12:00'), startsOn: date, endsOn: date };
});
assert.equal(demandTemplateMaxSimultaneous(
  { ...dstTemplate(3, '13:00', '14:00'), startsOn: '2026-01-01', endsOn: '2026-12-31' },
  sequentialWednesdays), 2,
'nacheinander abgelaufene Fenster zaehlen nicht gleichzeitig');
assert.equal(demandTemplateMaxSimultaneous(
  { ...dstTemplate(3, '13:00', '14:00'), startsOn: '2026-01-07', endsOn: '2026-01-07' },
  Array.from({ length: 12 }, () => (
    { ...dstTemplate(3, '08:00', '12:00'), startsOn: '2026-01-07', endsOn: '2026-01-07' }))),
13, '13 gleichzeitig wirksame Fenster erkannt');
assert.equal(demandTemplateActiveOn(
  { startsOn: '2026-12-30', endsOn: '2026-12-30' }, '2026-12-30'), true);
assert.equal(demandTemplateActiveOn(
  { startsOn: '2026-12-30', endsOn: '2026-12-30' }, '2027-01-06'), false,
  'abgelaufenes Template nicht wirksam');
// Effektive Fenster nur im Zeitraum (Mi 30.12.2026 ja, Mi
// 06.01.2027 nein), Bestand ohne Daten weiter jede Woche.
const datedTemplate = {
  id: 9, stationId: 1, stationName: 'Demo-Station', stationActive: true,
  weekday: 3, startsOn: '2026-12-30', endsOn: '2026-12-30',
  startsAt: '08:00', endsAt: '12:00', minPersons: 1, maxPersons: 1, notes: null,
};
assert.deepEqual(effectiveDemandWindows(
  { demandTemplates: [datedTemplate] }, ['2026-12-30'], 1)
  .map(window => [window.date, window.startsOn, window.endsOn]),
[['2026-12-30', '2026-12-30', '2026-12-30']],
'datiertes Template am Geltungstag wirksam');
assert.deepEqual(effectiveDemandWindows(
  { demandTemplates: [datedTemplate] }, ['2027-01-06'], 1), [],
'abgelaufenes Template erzeugt kein Fenster');
// Fenster in der nicht existierenden Stunde ist am
// Fruehjahrs-Sonntag nicht wirksam statt rueckwaerts zu zeigen.
assert.deepEqual(effectiveDemandWindows({
  demandTemplates: [{
    id: 1, stationId: 1, stationName: 'Demo-Station', stationActive: true,
    weekday: 7, startsAt: '02:30', endsAt: '03:00',
    minPersons: 1, maxPersons: 1, notes: null,
  }],
}, ['2026-03-29'], 1), [], 'leeres DST-Fenster nicht wirksam');
assert.equal(intervalsOverlap(
  slotInterval('2026-03-29', '02:30', '03:00'),
  slotInterval('2026-03-29', '01:00', '04:00')), false,
  'leeres DST-Fenster ueberschneidet nichts (Override-Validierung)');

const slot = (overrides) => ({
  id: 1, stationId: 1, date: '2026-12-29', label: 'Frühschicht',
  startsAt: '08:00', endsAt: '12:00', free: 1, isActive: true,
  stationActive: true, isPast: false, participants: [], ...overrides,
});

// Filter Station/Person; onlyOpen ohne Bedarf unten bei den
// Bedarfs-Tests (kein festgelegter Bedarf = keine Luecke).
const slots = [
  slot({ id: 1 }),
  slot({ id: 2, stationId: 2, free: 0, participants: [{ membershipId: 8 }] }),
  slot({ id: 3, isPast: true }),
];
assert.deepEqual(filterShiftSlots(slots, { stationId: '2' }).map(s => s.id), [2]);
assert.deepEqual(filterShiftSlots(slots, { personId: '8' }).map(s => s.id), [2]);
assert.deepEqual(filterShiftSlots(slots, { onlyOpen: true }).map(s => s.id), []);
assert.deepEqual(filterShiftSlots(slots, {}).map(s => s.id), [1, 2, 3]);

// Doppelbelegung der Person, auch Uebernacht vom Vortag; die
// bearbeitete Schicht und inaktive Schichten zaehlen nicht.
const night = slot({
  id: 10, date: '2026-12-28', startsAt: '22:00', endsAt: '06:00',
  participants: [{ membershipId: 7 }],
});
const conflicts = findShiftConflicts({
  dates: ['2026-12-29'], startsAt: '05:00', endsAt: '09:00', stationId: 1,
  label: 'Frühschicht', personId: '7', slots: [night],
});
assert.deepEqual(conflicts.map(c => c.type), ['person']);
assert.deepEqual(findShiftConflicts({
  dates: ['2026-12-29'], startsAt: '05:00', endsAt: '09:00', stationId: 1,
  label: 'Frühschicht', personId: '7', slots: [night], editingId: 10,
}), []);
assert.deepEqual(findShiftConflicts({
  dates: ['2026-12-29'], startsAt: '06:00', endsAt: '09:00', stationId: 1,
  label: 'Frühschicht', personId: '7', slots: [night],
}), [], 'Anschluss ohne Ueberschneidung ist kein Konflikt');
// Gleiche Station/Zeit ist kein Konflikt: jede Person bekommt
// einen eigenen Eintrag.
assert.deepEqual(findShiftConflicts({
  dates: ['2026-12-29'], startsAt: '08:00', endsAt: '12:00', stationId: 1,
  label: 'Frühschicht', personId: '9', slots: [slot({ id: 5, participants: [{ membershipId: 7 }] })],
}), [], 'gleiche Zeit fuer andere Person ist eigener Eintrag');

// Zeitachse und Block-Layout mit Spalten bei Ueberschneidung.
assert.deepEqual(shiftTimeRange([]), { fromHour: 7, toHour: 19 });
assert.deepEqual(shiftTimeRange([slot({ startsAt: '05:30', endsAt: '23:00' })]),
  { fromHour: 5, toHour: 23 });
assert.equal(shiftTimeRange([slot({ startsAt: '22:00', endsAt: '06:00' })]).toHour, 24);
const layout = layoutShiftDay([
  slot({ id: 1, startsAt: '08:00', endsAt: '12:00' }),
  slot({ id: 2, startsAt: '10:00', endsAt: '14:00' }),
  slot({ id: 3, startsAt: '14:00', endsAt: '18:00' }),
  slot({ id: 4, startsAt: '22:00', endsAt: '06:00' }),
]);
assert.deepEqual(layout.map(item => [item.slot.id, item.column, item.columns]),
  [[1, 0, 2], [2, 1, 2], [3, 0, 1], [4, 0, 1]]);
assert.equal(layout[3].overnight, true);
assert.equal(layout[3].endMin, 1440);

// Uebernacht-Fortsetzung am Folgetag, auch vom Sonntag vor der
// Woche auf den Montag; Zeitachse beginnt dann um 00:00 Uhr.
const sundayNight = slot({
  id: 20, date: '2026-12-27', startsAt: '22:00', endsAt: '06:00',
});
assert.deepEqual(shiftDayEntries([sundayNight], '2026-12-27')
  .map(e => [e.continuation, e.topMin, e.endMin]), [[false, 1320, 1440]]);
assert.deepEqual(shiftDayEntries([sundayNight], '2026-12-28')
  .map(e => [e.continuation, e.topMin, e.endMin]), [[true, 0, 360]]);
assert.deepEqual(shiftDayEntries([sundayNight], '2026-12-29'), []);
// Ende exakt Mitternacht: keine Fortsetzung mit Dauer null am Folgetag.
const midnightEnd = slot({ id: 22, date: '2026-12-28', startsAt: '22:00', endsAt: '00:00' });
assert.deepEqual(shiftDayEntries([midnightEnd], '2026-12-28')
  .map(e => [e.continuation, e.topMin, e.endMin]), [[false, 1320, 1440]]);
assert.deepEqual(shiftDayEntries([midnightEnd], '2026-12-29'), [],
  'Mitternachts-Ende erzeugt keinen Fortsetzungsblock');
assert.equal(shiftTimeRange([sundayNight], ['2026-12-28']).fromHour, 0);
assert.deepEqual(layoutShiftDay([sundayNight], '2026-12-28')
  .map(e => [e.continuation, e.column, e.columns]), [[true, 0, 1]]);
assert.deepEqual(layoutShiftEntries(shiftDayEntries(
  [sundayNight, slot({ id: 21, date: '2026-12-28', startsAt: '05:00', endsAt: '09:00' })],
  '2026-12-28')).map(e => [e.slot.id, e.column, e.columns]),
  [[20, 0, 2], [21, 1, 2]], 'Fortsetzung ueberlappt Fruehschicht in Spalten');

// --- Bedarf (#211): Template Mo-Fr/Sa/So, Override ersetzt nur den
// Tag, leerer Override und nicht festgelegt sind neutral, 0/0 ist
// Kein Bedarf, Luecke nur unter Min, Teilabdeckung segmentweise.
const tpl = (overrides) => ({
  id: 1, stationId: 1, stationName: 'Demo-Station', stationActive: true,
  weekday: 1, startsAt: '08:00', endsAt: '12:00',
  minPersons: 2, maxPersons: 3, notes: null, ...overrides,
});
const demand = {
  demandTemplates: [
    ...[1, 2, 3, 4, 5].map(weekday => tpl({ id: weekday, weekday })),
    tpl({ id: 6, weekday: 6, startsAt: '09:00', endsAt: '13:00', minPersons: 1, maxPersons: 1 }),
    tpl({ id: 7, weekday: 7, startsAt: '22:00', endsAt: '06:00', minPersons: 1, maxPersons: 1 }),
    tpl({ id: 8, stationId: 2, stationName: 'Demo-Außenstelle', minPersons: 0, maxPersons: 0 }),
  ],
  demandOverrides: [{
    id: 101, stationId: 1, stationName: 'Demo-Station', stationActive: true,
    date: '2026-12-29', startsAt: '10:00', endsAt: '14:00',
    minPersons: 1, maxPersons: 1, notes: null,
  }],
  demandOverrideDays: [
    { stationId: 1, stationName: 'Demo-Station', stationActive: true, date: '2026-12-29' },
    { stationId: 1, stationName: 'Demo-Station', stationActive: true, date: '2026-12-30' },
  ],
};
const week = weekDays('2026-12-28'); // Mo 28.12.2026 .. So 03.01.2027
const stationWeek = effectiveDemandWindows(demand, week, 1);
const byDate = (windows, date) => windows.filter(window => window.date === date);
assert.deepEqual(byDate(stationWeek, '2026-12-28').map(w => [w.source, w.templateId, w.startsAt]),
  [['template', 1, '08:00']], 'Montag aus Template');
assert.deepEqual(byDate(stationWeek, '2026-12-29').map(w => [w.source, w.overrideId, w.startsAt, w.minPersons]),
  [['override', 101, '10:00', 1]], 'Override ersetzt Template nur an diesem Tag');
assert.deepEqual(byDate(stationWeek, '2026-12-30'), [],
  'leerer Override: angepasst ohne Fenster, kein Template');
assert.deepEqual(byDate(stationWeek, '2026-12-31').map(w => w.source), ['template']);
assert.deepEqual(byDate(stationWeek, '2027-01-02').map(w => [w.startsAt, w.minPersons]),
  [['09:00', 1]], 'Samstag eigenes Template-Fenster');
const sundayNightDemand = byDate(stationWeek, '2027-01-03')[0];
assert.equal(sundayNightDemand.endAbs - sundayNightDemand.startAbs, 8 * 60,
  'Bedarf Ende vor Beginn endet am Folgetag');
// Folgewoche: Override wirkt nicht weiter, Template gilt wieder.
const nextWeek = effectiveDemandWindows(
  demand, ['2027-01-04', '2027-01-05', '2027-01-06'], 1);
assert.deepEqual(nextWeek.map(w => [w.date, w.source]), [
  ['2027-01-04', 'template'], ['2027-01-05', 'template'], ['2027-01-06', 'template'],
], 'Folgewoche wieder Template');
// Station-Filter der Materialisierung.
assert.ok(effectiveDemandWindows(demand, week, 2)
  .every(window => window.stationId === 2));

const coverageFor = (dates, daySlots, stationId = 1, input = demand) =>
  demandCoverage(effectiveDemandWindows(input, dates, stationId), daySlots);
const personSlot = (overrides) => slot({
  participants: [{ membershipId: 7, isActive: true }], ...overrides,
});

// Fehlt 2 / fehlt 1 / erfuellt am Montag (Min 2).
let monday = coverageFor(['2026-12-28'], []);
assert.equal(monday[0].status, 'gap');
assert.equal(monday[0].missingMax, 2);
assert.deepEqual(demandDaySummary(monday, '2026-12-28'), { type: 'gap', missing: 2 });
monday = coverageFor(['2026-12-28'], [personSlot({ id: 40, date: '2026-12-28' })]);
assert.equal(monday[0].missingMax, 1, 'eine Person: fehlt 1');
assert.deepEqual(demandDaySummary(monday, '2026-12-28'), { type: 'gap', missing: 1 });
monday = coverageFor(['2026-12-28'], [
  personSlot({ id: 40, date: '2026-12-28' }),
  personSlot({ id: 41, date: '2026-12-28', participants: [{ membershipId: 8 }] }),
]);
assert.equal(monday[0].status, 'fulfilled');
assert.deepEqual([monday[0].occupiedMin, monday[0].occupiedMax], [2, 2]);
assert.deepEqual(demandDaySummary(monday, '2026-12-28'), { type: 'fulfilled', missing: 0 });

// Teilabdeckung ehrlich segmentweise: 08-10 voll, 10-12 fehlt 1.
const partial = coverageFor(['2026-12-28'], [
  personSlot({ id: 42, date: '2026-12-28', endsAt: '10:00' }),
  personSlot({ id: 43, date: '2026-12-28', participants: [{ membershipId: 8 }] }),
])[0];
assert.deepEqual(partial.segments.map(s => s.occupied), [2, 1]);
assert.deepEqual(partial.missingSegments.map(s => [s.startAbs, s.endAbs, s.missing]),
  [[absMinutes('2026-12-28', '10:00'), absMinutes('2026-12-28', '12:00'), 1]]);
assert.deepEqual([partial.occupiedMin, partial.occupiedMax], [1, 2]);

// Ueber Max kennzeichnen (Samstag Min/Max 1, zwei Personen).
const saturday = coverageFor(['2027-01-02'], [
  personSlot({ id: 44, date: '2027-01-02', startsAt: '09:00', endsAt: '13:00' }),
  personSlot({
    id: 45, date: '2027-01-02', startsAt: '09:00', endsAt: '13:00',
    participants: [{ membershipId: 8 }],
  }),
]);
assert.equal(saturday[0].status, 'over');
assert.equal(saturday[0].hasGap, false);
assert.deepEqual(demandDaySummary(saturday, '2027-01-02'), { type: 'over', missing: 0 });
// Luecke und Ueber-Max in verschiedenen Segmenten: Luecke gewinnt.
const gapAndOver = demandCoverage(
  effectiveDemandWindows({
    demandTemplates: [tpl({ minPersons: 2, maxPersons: 2 })],
    demandOverrides: [], demandOverrideDays: [],
  }, ['2026-12-28'], 1),
  [
    personSlot({ id: 46, date: '2026-12-28', endsAt: '10:00' }),
    personSlot({ id: 47, date: '2026-12-28', endsAt: '10:00', participants: [{ membershipId: 8 }] }),
    personSlot({ id: 48, date: '2026-12-28', endsAt: '10:00', participants: [{ membershipId: 9 }] }),
    personSlot({ id: 49, date: '2026-12-28' }),
  ])[0];
assert.equal(gapAndOver.hasGap, true);
assert.equal(gapAndOver.hasOver, true);
assert.equal(gapAndOver.status, 'gap');

// 0/0 = Kein Bedarf (nie Luecke, kein Ueber-Max), nicht festgelegt
// ist neutral und keine Luecke, leerer Override ebenso.
const noDemandDay = coverageFor(['2026-12-28'], [
  personSlot({ id: 50, stationId: 2, date: '2026-12-28' }),
], 2);
assert.equal(noDemandDay[0].status, 'none');
assert.equal(noDemandDay[0].hasGap, false);
assert.equal(noDemandDay[0].hasOver, false);
assert.deepEqual(demandDaySummary(noDemandDay, '2026-12-28'), { type: 'none', missing: 0 });
assert.deepEqual(demandDaySummary(
  coverageFor(['2026-12-31'], [], 2), '2026-12-31'),
{ type: 'unset', missing: 0 }, 'kein Fenster: Bedarf nicht festgelegt, keine Luecke');
assert.deepEqual(demandDaySummary(
  coverageFor(['2026-12-30'], []), '2026-12-30'),
{ type: 'unset', missing: 0 }, 'leerer Override neutral');
// Erfuellt schlaegt Kein Bedarf in der Tages-Zusammenfassung.
assert.deepEqual(demandDaySummary(
  demandCoverage(effectiveDemandWindows(demand, ['2026-12-28']), [
    personSlot({ id: 40, date: '2026-12-28' }),
    personSlot({ id: 41, date: '2026-12-28', participants: [{ membershipId: 8 }] }),
  ]), '2026-12-28'),
{ type: 'fulfilled', missing: 0 });
// Fehlende Personen: Maximum gleichzeitiger Fehlbesetzung am Tag,
// nicht Summe ueber Fenster. Gleichzeitig zwei Stationen fehlt je
// 2 => fehlt 4; zwei Fenster nacheinander fehlt je 2 => fehlt 2.
const twoStationsGap = demandCoverage(effectiveDemandWindows({
  demandTemplates: [
    tpl({ minPersons: 1, maxPersons: 1 }),
    tpl({ id: 9, stationId: 2, stationName: 'Demo-Außenstelle', minPersons: 1, maxPersons: 1 }),
  ],
  demandOverrides: [], demandOverrideDays: [],
}, ['2026-12-28']), []);
assert.deepEqual(demandDaySummary(twoStationsGap, '2026-12-28'),
  { type: 'gap', missing: 2 });
assert.deepEqual(demandDaySummary(twoStationsGap, '2026-12-28', 2),
  { type: 'gap', missing: 1 }, 'Station-Filter in der Zusammenfassung');
const simultaneousGap = demandCoverage(effectiveDemandWindows({
  demandTemplates: [
    tpl({ minPersons: 2, maxPersons: 2 }),
    tpl({
      id: 9, stationId: 2, stationName: 'Demo-Außenstelle',
      minPersons: 2, maxPersons: 2,
    }),
  ],
  demandOverrides: [], demandOverrideDays: [],
}, ['2026-12-28']), []);
assert.deepEqual(demandDaySummary(simultaneousGap, '2026-12-28'),
  { type: 'gap', missing: 4 }, 'gleichzeitig fehlt je 2 an zwei Stationen: fehlt 4');
const sequentialGap = demandCoverage(effectiveDemandWindows({
  demandTemplates: [
    tpl({ startsAt: '08:00', endsAt: '10:00', minPersons: 2, maxPersons: 2 }),
    tpl({ id: 9, startsAt: '10:00', endsAt: '12:00', minPersons: 2, maxPersons: 2 }),
  ],
  demandOverrides: [], demandOverrideDays: [],
}, ['2026-12-28']), []);
assert.deepEqual(demandDaySummary(sequentialGap, '2026-12-28'),
  { type: 'gap', missing: 2 }, 'nacheinander fehlt je 2: Badge fehlt 2, nicht 4');

// Nur aktive Schichten an aktiver Station mit aktiven Personen
// zaehlen, Personen je Segment dedupliziert.
const counting = coverageFor(['2026-12-28'], [
  personSlot({ id: 51, date: '2026-12-28' }),
  personSlot({ id: 52, date: '2026-12-28' }), // dieselbe Person doppelt
  personSlot({
    id: 53, date: '2026-12-28',
    participants: [{ membershipId: 8, isActive: false }],
  }),
  personSlot({ id: 54, date: '2026-12-28', isActive: false, participants: [{ membershipId: 9 }] }),
  personSlot({
    id: 55, date: '2026-12-28', stationActive: false,
    participants: [{ membershipId: 10 }],
  }),
])[0];
assert.deepEqual([counting.occupiedMin, counting.occupiedMax, counting.missingMax],
  [1, 1, 1], 'deaktivierte Schicht/Person zaehlt nicht, keine Doppelzaehlung');
// Fenster an inaktiver Station ist keine Luecke in der Zusammenfassung.
const inactiveStation = demandCoverage(effectiveDemandWindows({
  demandTemplates: [tpl({ stationActive: false })],
  demandOverrides: [], demandOverrideDays: [],
}, ['2026-12-28']), []);
assert.deepEqual(demandDaySummary(inactiveStation, '2026-12-28'),
  { type: 'unset', missing: 0 }, 'inaktive Station zaehlt nicht als Luecke');
// Stationsfilter genau auf die inaktive Station mit Bedarf:
// 'inactive' (Badge Station deaktiviert) statt nicht festgelegt.
assert.deepEqual(demandDaySummary(inactiveStation, '2026-12-28', 1),
  { type: 'inactive', missing: 0 });
assert.deepEqual(demandDaySummary(inactiveStation, '2026-12-28', 2),
  { type: 'unset', missing: 0 }, 'andere Station ohne Bedarf bleibt unset');
// Vertrag inaktive Station: Fenster selbst ist keine Luecke
// (missing/over 0, Status none), auch im Tagesausschnitt.
assert.equal(inactiveStation[0].status, 'none',
  'inaktive Station: Coverage-Status none statt gap');
assert.deepEqual(
  [inactiveStation[0].hasGap, inactiveStation[0].hasOver,
    inactiveStation[0].missingMax],
  [false, false, 0], 'inaktive Station: keine Luecke, kein Ueber-Max');
assert.ok(inactiveStation[0].segments.every(
  segment => segment.missing === 0 && segment.over === 0),
'inaktive Station: Segmente missing/over 0');
const inactiveSlice = demandWindowDaySlice(inactiveStation[0], '2026-12-28');
assert.deepEqual(
  [inactiveSlice.status, inactiveSlice.hasGap, inactiveSlice.hasOver],
  ['none', false, false], 'inaktive Station: Tagesausschnitt none');
assert.equal(demandWindowHasOpenDayGap(inactiveStation[0], '2026-12-28'), false,
  'inaktive Station: keine offene Luecke');

// Uebernacht-Bedarf vom Vortag deckt den Folgetag (Vortag mitgeben).
const overnightOnly = {
  demandTemplates: [tpl({
    weekday: 7, startsAt: '22:00', endsAt: '06:00', minPersons: 1, maxPersons: 1,
  })],
  demandOverrides: [], demandOverrideDays: [],
};
const overnightCoverage = coverageFor(['2027-01-03', '2027-01-04'], [
  personSlot({
    id: 56, date: '2027-01-03', startsAt: '22:00', endsAt: '06:00',
  }),
], 1, overnightOnly);
assert.deepEqual(demandDaySummary(overnightCoverage, '2027-01-04'),
  { type: 'fulfilled', missing: 0 }, 'Nachtschicht deckt Uebernacht-Bedarf am Folgetag');
assert.deepEqual(demandDaySummary(
  coverageFor(['2027-01-03', '2027-01-04'], [], 1, overnightOnly), '2027-01-04'),
{ type: 'gap', missing: 1 }, 'Uebernacht-Luecke am Folgetag sichtbar');

// Tagesausschnitt geclippt, beide Richtungen: Fenster Mo 22-Di 06
// Min 1. Person Mo 22-Di 02 => Luecke nur Dienstag, nicht Montag.
const nightWindowDemand = {
  demandTemplates: [tpl({
    weekday: 1, startsAt: '22:00', endsAt: '06:00', minPersons: 1, maxPersons: 1,
  })],
  demandOverrides: [], demandOverrideDays: [],
};
const nightEarly = coverageFor(['2026-12-28', '2026-12-29'], [
  personSlot({ id: 57, date: '2026-12-28', startsAt: '22:00', endsAt: '02:00' }),
], 1, nightWindowDemand);
assert.deepEqual(demandDaySummary(nightEarly, '2026-12-28'),
  { type: 'fulfilled', missing: 0 }, 'Mo-Abend gedeckt: keine Luecke am Montag');
assert.deepEqual(demandDaySummary(nightEarly, '2026-12-29'),
  { type: 'gap', missing: 1 }, 'Luecke Di 02-06 nur am Dienstag');
assert.equal(demandWindowDaySlice(nightEarly[0], '2026-12-28').hasGap, false);
assert.equal(demandWindowDaySlice(nightEarly[0], '2026-12-29').hasGap, true);
assert.deepEqual(
  demandWindowDaySlice(nightEarly[0], '2026-12-29').missingSegments
    .map(s => [s.startAbs, s.endAbs]),
  [[absMinutes('2026-12-29', '02:00'), absMinutes('2026-12-29', '06:00')]],
  'fehlendes Segment auf den Kalendertag geclippt');
// Umgekehrt Person Di 00-06 => Luecke nur Mo-Abend, nicht Dienstag.
const nightLate = coverageFor(['2026-12-28', '2026-12-29'], [
  personSlot({ id: 58, date: '2026-12-29', startsAt: '00:00', endsAt: '06:00' }),
], 1, nightWindowDemand);
assert.deepEqual(demandDaySummary(nightLate, '2026-12-28'),
  { type: 'gap', missing: 1 }, 'Luecke Mo 22-24 nur am Montag');
assert.deepEqual(demandDaySummary(nightLate, '2026-12-29'),
  { type: 'fulfilled', missing: 0 }, 'Di-Frueh gedeckt: keine Luecke am Dienstag');
assert.equal(demandWindowHasOpenDayGap(nightLate[0], '2026-12-29'), false,
  'onlyOpen-Zeile Dienstag ohne Luecke im Tagesausschnitt');
assert.equal(demandWindowHasOpenDayGap(nightLate[0], '2026-12-28'), true);

// onlyOpen = nur echte Luecken: Schicht im fehlbesetzten Segment
// bleibt, andere Station/Zeit/deaktiviert nicht; ohne Deckungsliste
// keine Schichten (kein Bedarf = keine Luecke).
const gapCoverage = coverageFor(['2026-12-28'], [
  personSlot({ id: 60, date: '2026-12-28' }),
]);
const gapSlots = [
  personSlot({ id: 60, date: '2026-12-28' }),
  slot({ id: 61, date: '2026-12-28', startsAt: '12:00', endsAt: '14:00' }),
  slot({ id: 62, stationId: 2, date: '2026-12-28' }),
  slot({ id: 63, date: '2026-12-28', isActive: false }),
  slot({ id: 64, date: '2026-12-28', stationActive: false }),
];
assert.deepEqual(
  filterShiftSlots(gapSlots, { onlyOpen: true }, gapCoverage).map(s => s.id),
  [60], 'nur Schicht im fehlbesetzten Segment derselben Station');
assert.deepEqual(filterShiftSlots(gapSlots, { onlyOpen: true }).map(s => s.id), [],
  'ohne Bedarf keine Luecke');
assert.deepEqual(
  filterShiftSlots(gapSlots, { onlyOpen: true }, []).map(s => s.id), []);
assert.deepEqual(filterShiftSlots(gapSlots, {}).map(s => s.id),
  [60, 61, 62, 63, 64]);

// onlyOpen Vergangenheit: nur Luecken mit fehlendem Segment in der
// Zukunft (Segmentende > nowAbs). Luecke Mo 08-12, jetzt 10 Uhr:
// Schicht im zukuenftigen Teil bleibt, rein vergangene Schicht und
// der Filter nach Segmentende nicht. Badge zeigt Historie weiter.
const gapNow = absMinutes('2026-12-28', '10:00');
const pastPartSlot = personSlot({
  id: 65, date: '2026-12-28', startsAt: '08:00', endsAt: '09:00',
});
assert.deepEqual(filterShiftSlots(
  [gapSlots[0], pastPartSlot], { onlyOpen: true, nowAbs: gapNow }, gapCoverage,
).map(s => s.id), [60], 'nur Schicht im noch zukuenftigen Luecken-Segment');
assert.deepEqual(filterShiftSlots(
  gapSlots, { onlyOpen: true, nowAbs: absMinutes('2026-12-28', '12:00') },
  gapCoverage).map(s => s.id), [], 'Segmentende erreicht: keine offene Luecke');
assert.deepEqual(filterShiftSlots(
  gapSlots, { onlyOpen: true, nowAbs: absMinutes('2026-12-28', '07:00') },
  gapCoverage).map(s => s.id), [60], 'vor der Luecke bleibt sie offen');
assert.equal(demandWindowHasOpenDayGap(gapCoverage[0], '2026-12-28', gapNow), true,
  'Bedarfszeile heute mit zukuenftigem Segment bleibt');
assert.equal(demandWindowHasOpenDayGap(
  gapCoverage[0], '2026-12-28', absMinutes('2026-12-28', '12:00')), false,
  'Bedarfszeile nach Segmentende nicht mehr onlyOpen');
assert.deepEqual(demandDaySummary(gapCoverage, '2026-12-28'),
  { type: 'gap', missing: 1 }, 'Badge zeigt historische Luecke weiter');

// Bedarf am Zeitumstellungstag: Fenster 00-04 Uhr Herbsttag ohne
// Schicht ist eine Luecke ueber 5 echte Stunden, Tagesausschnitt
// und Badge clippen auf den 25-Stunden-Tag (nicht +1440).
const dstDemand = demandCoverage(effectiveDemandWindows({
  demandTemplates: [{
    id: 90, stationId: 1, stationName: 'Demo-Station', stationActive: true,
    weekday: 7, startsAt: '00:00', endsAt: '04:00',
    minPersons: 1, maxPersons: 1, notes: null,
  }],
}, ['2026-10-25']), []);
assert.equal(dstDemand[0].endAbs - dstDemand[0].startAbs, 5 * 60,
  'Bedarfsfenster Herbsttag 00-04 = 5 Stunden');
assert.equal(demandWindowDaySlice(dstDemand[0], '2026-10-25').hasGap, true);
assert.deepEqual(demandDaySummary(dstDemand, '2026-10-25'),
  { type: 'gap', missing: 1 });
assert.equal(demandWindowHasOpenDayGap(
  dstDemand[0], '2026-10-25', absMinutes('2026-10-25', '03:30')), true,
  'Luecke in doppelter Stunde bleibt bis Fensterende offen');
// Leere Fruehjahrs-Schicht erzeugt keine Phantom-Segmentgrenzen.
const springDemand = demandCoverage(effectiveDemandWindows({
  demandTemplates: [{
    id: 91, stationId: 1, stationName: 'Demo-Station', stationActive: true,
    weekday: 7, startsAt: '01:00', endsAt: '04:00',
    minPersons: 1, maxPersons: 1, notes: null,
  }],
}, ['2026-03-29']), [slot({
  date: '2026-03-29', startsAt: '02:30', endsAt: '03:00',
  participants: [{ membershipId: 7, isActive: true }],
})]);
assert.equal(springDemand[0].segments.length, 1,
  'leere DST-Schicht ohne Phantom-Segmente');
assert.equal(springDemand[0].status, 'gap');

// Override-Datum nur im geladenen Bereich Woche-1 bis Woche+7,
// sonst wuerde ein nicht geladener Override ersetzt (Datenverlust).
assert.deepEqual(loadedDemandDateRange('2026-12-28'),
  { min: '2026-12-27', max: '2027-01-04' });
assert.equal(isLoadedDemandDate('2026-12-27', '2026-12-28'), true);
assert.equal(isLoadedDemandDate('2027-01-04', '2026-12-28'), true);
assert.equal(isLoadedDemandDate('2026-12-26', '2026-12-28'), false);
assert.equal(isLoadedDemandDate('2027-01-05', '2026-12-28'), false);
assert.equal(isLoadedDemandDate('', '2026-12-28'), false);

// Mehrtages-Auswahl teilt eine Start-/Endzeit (<24h): Uebernacht
// Mo 22-06 und Di 22-06 ueberschneiden sich nicht selbst.
assert.deepEqual(findShiftConflicts({
  dates: ['2026-12-28', '2026-12-29'], startsAt: '22:00', endsAt: '06:00',
  stationId: 1, label: 'Nachtschicht', personId: '7', slots: [],
}), [], 'gleiche Zeit an Folgetagen ist keine Selbst-Kollision');

// UI: Wochen-Default Mo-So, Navigation, optional Tag, Filter, Luecken.
assert.match(calendar, /useState<'week' \| 'day'>\('week'\)/);
assert.match(calendar, /mondayOf\(today\)/);
for (const text of ['Vorherige Woche', 'Nächste Woche', 'Heute', 'Woche', 'Tag',
  'Alle Stationen', 'Alle Personen', 'Nur Lücken (Bedarf nicht gedeckt)',
  'Keine Schicht', 'Noch niemand', 'Europe/Berlin',
  'Wochen-Template festlegen', 'Wochen-Template', 'Tag anpassen', 'Template',
  'angepasst für diesen Tag', 'angepasst: kein Bedarf festgelegt',
  'Auf Template zurücksetzen', 'Bedarf nicht festgelegt', 'Kein Bedarf',
  'Bedarf erfüllt', 'Über Max', 'Lücke · fehlt']) {
  assert.ok(calendar.includes(text), `Kalender fehlt: ${text}`);
}
assert.match(calendar, /layoutShiftEntries\(dayEntries\)/);
// Keine Luecken-Heuristik mehr: Schicht ohne Person ist neutral
// frei, Luecke kommt nur aus der Bedarfsdeckung.
for (const oldText of ['Keine Schicht – Lücke', 'Lücke: keine Schicht',
  'Noch niemand – Lücke', 'Nur offene Schichten', 'isShiftGap', 'shiftGapBadge']) {
  assert.ok(!calendar.includes(oldText), `Alter Luecken-Text noch da: ${oldText}`);
}
assert.match(calendar, /shiftDayEntries\(filteredAll, date\)/);
assert.match(calendar, /demandDaySummary\(\s*demandCoverageList, date, stationFilter \|\| null\)/);
assert.match(calendar, /filterShiftSlots\(data\?\.slots \?\? \[\], shiftFilters, demandCoverageList\)/);
assert.match(calendar, /effectiveDemandWindows\(/);
assert.match(calendar, /addDays\(visibleDays\[0\], -1\)/);
for (const action of ["action: 'demandTemplateSave'", "action: 'demandTemplateDelete'",
  "action: 'demandOverrideSave'", "action: 'demandOverrideReset'", 'data?.canDemand',
  'canDemand: boolean', 'demandTemplates: DemandTemplate[]',
  'demandOverrides: DemandOverride[]', 'demandOverrideDays: DemandOverrideDay[]',
  'isActive?: boolean']) {
  assert.ok(calendar.includes(action), `Bedarf fehlt: ${action}`);
}
// Bedarfs-Formular: kein Moduswechsel (Tag kommt aus dem Kalender),
// Station, Wochentage frei waehlbar (mehrere), Fensterliste,
// Validierung deutsch, Serverfehler im Formular, Dirty-Erkennung.
for (const text of ['Wochentage (mehrere möglich)',
  'Vorhandene Fenster an den gewählten Wochentagen', 'Fenster hinzufügen',
  'Fenster entfernen', 'Min. Personen', 'Max. Personen',
  'Beginn und Ende dürfen nicht gleich sein',
  'ganze Zahlen von 0 bis 100', 'darf nicht größer als Max. Personen sein',
  'überschneidet sich mit einem vorhandenen Template-Fenster',
  'überschneiden sich.', 'höchstens 500 Zeichen',
  'Template-Fenster speichern', 'Bedarf für einen Tag anpassen',
  'Bedarf für diesen Tag speichern', '(im Kalender gewählt)',
  'Bitte mindestens einen Wochentag auswählen.',
  'weekdays: demandForm.weekdays', 'toggleDemandWeekday(weekday, e.target.checked)',
  'Beginn-Datum', 'Enddatum', 'Geltungszeitraum',
  'Enddatum ist', 'standardmäßig heute',
  'startsOn: demandForm.startsOn || null', 'endsOn: demandForm.endsOn || null',
  'startsOn: today, endsOn: today',
  'Das Enddatum darf nicht vor dem Beginn-Datum liegen.',
  'demandTemplateMaxSimultaneous(', 'demandTemplateHasOccurrence({ ...demandForm, weekday })',
  'nie wirksam', 'min="2000-01-01" max="2100-12-31"',
  'demandTemplateActiveOn(entry, date)',
  'Besetzung unter Min-Bedarf', '0 = keiner gebraucht']) {
  assert.ok(calendar.includes(text), `Bedarfs-Formular fehlt: ${text}`);
}
assert.match(calendar, /dirty=\{JSON\.stringify\(demandForm\) !== initialDemandForm\}/);
// Kein Modus-/Datumsfeld im Bedarfsformular: der anzupassende Tag
// wird im Kalender an der Bedarfszeile gewaehlt (Tag anpassen),
// das Formular zeigt ihn nur fest an. Speicher-Guard gegen nicht
// geladene Tage bleibt.
for (const gone of ['Art des Bedarfs', 'switchDemandMode', 'demand-mode',
  'changeDemandDate', 'changeDemandWeekday']) {
  assert.ok(!calendar.includes(gone), `Alter Modus/Datum noch da: ${gone}`);
}
assert.match(calendar, /visibleLabel="Tag anpassen"/);
assert.match(calendar, /openDemandOverride\(\s*row\.coverage!\.stationId, row\.coverage!\.date\)/);
assert.match(calendar, /openDemandOverride\(row\.stationId, day\.date\)/);
assert.ok(calendar.includes(
  'Bitte zuerst in die Woche dieses Tages wechseln, '),
'Override-Datum ausserhalb: deutsche Meldung fehlt');
assert.match(calendar,
  /demandForm\.mode === 'override' && !demandDateLoaded\(demandForm\.date\)/);
// Dirty-Guard: Stationswechsel/Bearbeiten bei ungespeicherten
// Eingaben erst nach Bestaetigung; Wochentage toggeln verwirft
// nichts und braucht keinen Guard.
assert.ok(calendar.includes('Ungespeicherte Eingaben verwerfen?'));
for (const guardUse of [
  'guardDemandChange(form => (form.mode',
  'guardDemandChange(form => ({',
  'form => resetDemandTemplateFields(form)']) {
  assert.ok(calendar.includes(guardUse), `Dirty-Guard fehlt: ${guardUse}`);
}
// Limits/Hinweise: Override max 12, Template neu bei 12 deaktiviert
// (Bearbeiten bleibt), Bemerkung fuer alle Rollen sichtbar.
assert.match(calendar, /label="Fenster hinzufügen" disabled=\{demandOverrideLimitReached\}/);
assert.ok(calendar.includes('Höchstens 12 Fenster pro Tag'));
assert.ok(calendar.includes('Höchstens 12 Fenster pro Wochentag'));
assert.match(calendar, /disabled=\{saving \|\| loading \|\| demandTemplateLimitReached\}/);
assert.match(calendar, /label="Neues Fenster" disabled=\{demandFullWeekdays\.length > 0\}/);
assert.ok((calendar.match(/für alle Rollen sichtbar – keine Personendaten/g) ?? [])
  .length >= 2, 'Bemerkungs-Hinweis in Template- und Override-Fenstern');
// Inaktive Station aufraeumbar: Loeschen (Template) bzw.
// Zuruecksetzen (Override) mit Bestaetigung, kein Bearbeiten.
assert.match(calendar, /!row\.coverage\.stationActive\s*\n\s*&& row\.coverage\.source === 'template'/);
assert.match(calendar, /confirmDeleteDemandTemplate\(\{[\s\S]*?\}, false\)/);
assert.match(calendar, /data\.canDemand && \(row\.stationActive \|\| row\.marker\)/);
assert.match(calendar, /case 'inactive': return 'Station deaktiviert';/);
assert.match(css, /\.shifts-demand-badge--inactive/);
// Leerer Override-Marker bleibt neben Uebernacht-Spill sichtbar
// (Reset erreichbar), ausser ein Override-Fenster startet an dem Tag.
assert.match(calendar, /const overrideStartsToday = windows\.some\(window =>/);
assert.match(calendar, /window\.source === 'override' && window\.date === date/);
assert.match(calendar, /!\(marker && !overrideStartsToday\)\) continue;/);
// Dirty-Entwurf: Loeschen des bearbeiteten Fensters setzt die
// Ausgangsbasis immer auf den zurueckgesetzten Stand (kein
// Phantom-Dirty); Reset aus dem Formular nennt den Verlust.
assert.match(calendar, /const editingDeleted = demandForm\.editingTemplateId === template\.id;/);
assert.match(calendar, /if \(editingDeleted\) setInitialDemandForm\(JSON\.stringify\(next\)\);/);
assert.doesNotMatch(calendar, /wasClean/);
assert.ok(calendar.includes(
  'Ungespeicherte Eingaben im Bedarfsformular gehen dabei verloren.'),
'Reset-Bestaetigung nennt Verlust des dirty Entwurfs');
assert.match(calendar, /const dirtyDraft = fromForm\s*\n\s*&& JSON\.stringify\(demandForm\) !== initialDemandForm;/);
// Mehrere Wochentage: Ueberlappung je gewaehltem Tag pruefen,
// Limit je gewaehltem Tag (Vorschlag ohne bearbeitete Zeile + 1).
assert.match(calendar, /for \(const weekday of demandForm\.weekdays\) \{/);
assert.match(calendar, /demandTemplateOverlap\(\{ \.\.\.demandForm, weekday \}, existing\)/);
assert.match(calendar, /const demandFullWeekdays = demandForm\.weekdays\.filter\(weekday =>/);
// Stationsfilter: Platzhalter-Option, wenn die gefilterte
// (inaktive) Station nicht mehr in den Optionen steht.
assert.ok(calendar.includes(
  '<option value={stationFilter}>Station (Filter aktiv)</option>'),
'Stationsfilter ohne Fallback-Option');
assert.match(calendar, /stationFilter !== '' && !stationOptions\.some\(/);
// Override-Fenster-Felder: eindeutige Accessible Names mit Nummer.
for (const field of ['Beginn', 'Ende', 'Min. Personen', 'Max. Personen',
  'Bemerkung (optional)']) {
  assert.ok(calendar.includes(
    'aria-label={`Fenster ${index + 1}: ' + field + '`}'),
  `Override-Feld ohne eindeutiges aria-label: ${field}`);
}
// onlyOpen Zukunft + Tagesausschnitt in den Bedarfszeilen.
assert.match(calendar, /demandWindowHasOpenDayGap\(window, date, nowAbs\)/);
// Uhr-Timer: nowAbs/today aktualisieren sich bei offener Seite,
// nowAbs als Epoch-Minuten (Wandzeit liefe in doppelter Stunde
// rueckwaerts), Timer wird beim Unmount gestoppt.
assert.match(calendar, /window\.setInterval\(\(\) => setNowMs\(Date\.now\(\)\), 30000\)/);
assert.match(calendar, /window\.clearInterval\(timer\)/);
assert.match(calendar, /const nowAbs = Math\.floor\(nowMs \/ 60000\);/);
assert.match(calendar, /berlinTodayInput\(new Date\(nowMs\)\)/);
assert.ok(!calendar.includes('berlinDateTimeInput'),
  'nowAbs nicht aus Wandzeit ableiten (DST)');
assert.ok(calendar.includes('demandTemplateOverlap({ ...demandForm, weekday }, existing)'));
assert.ok(!calendar.includes("slotInterval('2026-01-05'"),
  'Template-Validierung nicht an festem Normaltag (DST)');
// Leeres Override-Fenster am Fruehjahrs-Umstellungstag (02:30-03:00)
// wird im Formular und serverseitig abgelehnt statt wirkungslos
// gespeichert.
assert.ok(calendar.includes('hat an diesem Tag keine wirksame Dauer'),
  'Override-Validierung lehnt leeres DST-Fenster ab');
assert.ok(lib.includes('wirksame Dauer (Zeitumstellung)'),
  'Server lehnt leeres DST-Override-Fenster ab');
assert.match(calendar, /demandCoverageLabel\(row\.coverage, row\.slice!\)/);
assert.match(calendar, /setDemandFormError\(saveError/);
assert.match(calendar, /setDemandFormOpen\(false\);\s*setDemandForm\(emptyDemandForm\(\)\)/);
assert.match(calendar, /Fortsetzung vom Vortag/);
assert.match(calendar, /shifts-block-continuation/);
assert.match(css, /\.shifts-block-continuation\{/);
assert.match(calendar, /shifts-time-axis/);
// Klick auf Tag/Zeit waehlt vor, Block-Klick zeigt Karte darunter.
assert.match(calendar, /onClick=\{event => createAt\(date, event\)\}/);
// Zeitachse tastaturbedienbar: Spur fokussierbar, Pfeile waehlen die
// Startzeit, Eingabe legt an; Tasten auf Bloecken bleiben deren Sache,
// Scrollbereich der Woche ist per Tastatur erreichbar.
assert.match(calendar, /tabIndex=\{data\.canManage && date >= today && data\.stations\.length > 0 \? 0 : undefined\}/);
assert.match(calendar, /onKeyDown=\{event => onAxisKeyDown\(date, event\)\}/);
assert.match(calendar, /ArrowDown: 30, ArrowUp: -30, PageDown: 60, PageUp: -60/);
assert.match(calendar, /event\.key === 'Home' \|\| event\.key === 'End'/);
assert.match(calendar, /event\.key === 'Enter' \|\| event\.key === ' '/);
assert.match(calendar, /if \(event\.target !== event\.currentTarget\) return;/);
assert.match(calendar, /Zeitachse \$\{formatDate\(date\)\}: Startzeit/);
assert.match(calendar, /shifts-axis-cursor/);
assert.match(calendar, /tabIndex=\{0\} role="region"/);
assert.match(css, /\.shifts-axis-cursor\{[^}]*pointer-events:none\}/);
assert.match(css, /\.shifts-cal-track:focus-visible\{outline:3px solid/);
assert.match(calendar, /openCreate\(date\)/);
assert.match(calendar, /id=\{`shift-card-\$\{slot\.id\}`\}/);

// FormSheet (#176) fuer Anlegen/Bearbeiten, Person/Tage/Zeiten,
// Validierung Ende/Konflikte/Doppelbelegung sichtbar, gleiche Woche.
assert.match(calendar, /import FormSheet from '..\/..\/FormSheet'/);
assert.match(calendar, /<FormSheet open/);
assert.match(calendar, /dirty=\{JSON\.stringify\(form\) !== initialForm\}/);
for (const text of ['Tage in dieser Woche', 'Person (optional', 'Beginn', 'Ende',
'Start- und Endzeit dürfen nicht gleich sein',
  'Doppelbelegung:', 'bereits beendet',
  'zurück in dieselbe Woche', 'keine Serie']) {
  assert.ok(calendar.includes(text), `Formular fehlt: ${text}`);
}
assert.match(calendar, /findShiftConflicts\(\{/);
// Serientermine (#212): Wiederholung taeglich/woechentlich bis
// Enddatum, Geltungsbereich einzeln/alle/ab Tag beim Bearbeiten
// und Loeschen, Serientermin im Detail gekennzeichnet.
for (const text of ['Wiederholung', 'Täglich (Serie)', 'Wöchentlich (Serie)',
  'Serie ab', 'Serie bis (einschließlich)', 'Wochentage der Serie',
  'Änderung gilt für', 'Löschen gilt für', 'Nur dieser Termin',
  'Dieser und alle folgenden', 'Alle Termine der Serie', 'Serientermin']) {
  assert.ok(calendar.includes(text), `Serie fehlt: ${text}`);
}
assert.match(calendar, /seriesId: number \| null/);
assert.match(calendar, /scope: form\.scope/);
assert.match(calendar, /action: 'deactivate', slotId: slot\.id, scope/);
assert.match(calendar, /frequency: form\.repeat, until: form\.seriesUntil/);

// Eine Person je Eintrag, keine Vertretung: Detail ist nur Ansicht
// (Bearbeiten + Loeschen-Symbol rechtsbuendig), Person wird im
// Formular geaendert.
for (const action of ["action: 'deactivate'", "action: 'reactivate'",
  "action: 'create'", "action: 'update'", 'membershipId: data.canAssign']) {
  assert.ok(calendar.includes(action), `Aktion fehlt: ${action}`);
}
assert.doesNotMatch(calendar, /action: 'substitute'|Vertretung|replacesDisplayName|Person zuteilen/);
assert.match(calendar, /data\.canManage/);
assert.match(calendar, /data\.canAssign/);
assert.match(calendar, /'Serientermin löschen\?' : 'Schicht löschen\?'/);
assert.match(calendar, /icon="trash" className="ghost shifts-danger-action"/);
assert.match(calendar, /label="Aktivieren"/);
assert.match(calendar, /label="Löschen"/);
assert.match(calendar, /<h4>Person<\/h4>/);
assert.match(css, /\.shifts-actions\{[^}]*justify-content:flex-end/);
assert.match(css, /\.shifts-form \.form-sheet-actions\{justify-content:flex-end\}/);

// Sichtbares Fenster wird geladen (auch aeltere Wochen), Vortag fuer
// Uebernacht-Konflikte; Backend erzwingt eine Person je Eintrag.
assert.match(calendar, /from=\$\{from\}&to=\$\{to\}/);
// Beide Randtage laden (Uebernacht Sonntag->Folgemontag), frische
// Konfliktpruefung vor dem Schreiben, keine Stale-Woche als Luecke,
// kein Doppel-Submit, Station-Platzhalter bleibt leer statt 0.
assert.match(calendar, /const to = addDays\(week, 7\)/);
assert.match(calendar, /freshFrom = addDays\(formDates\[0\], -1\)/);
assert.match(calendar, /loadedTenantId !== tenantId/);
assert.match(calendar, /setLoadedTenantId\(loadTenantId\)/);
assert.match(calendar, /previousTenantRef/);
// Reload-Race: Reloads aus asynchronen Aktionen (mutate/saveSlot)
// laden die aktuell gezeigte Woche/den aktuellen Verein statt der
// Closure-Woche vom Aktionsstart; Antworten fuer eine inzwischen
// verlassene Woche/einen anderen Verein werden verworfen.
assert.match(calendar, /async function load\(week = weekStartRef\.current\)/);
assert.match(calendar, /weekStartRef\.current = weekStart/);
assert.match(calendar, /tenantIdRef\.current = tenantId/);
assert.match(calendar, /week !== weekStartRef\.current/);
assert.match(calendar, /loadTenantId !== tenantIdRef\.current/);
assert.doesNotMatch(calendar, /async function load\(week = weekStart\)/);
assert.match(calendar, /saving \|\| savingRef\.current/);
assert.match(calendar, /stationId: e\.target\.value === '' \? '' : Number/);
// Deaktivierte Station ist kein Anlageziel: Filter darauf wird nicht
// vorbelegt, ohne aktive Station oeffnet auch die Zeitachse kein
// Formular, und eine zwischenzeitlich deaktivierte Station wird im
// Formular bzw. gegen den frischen Stand abgefangen.
assert.match(calendar, /data\.stations\.some\(station => String\(station\.id\) === stationFilter\)/);
assert.match(calendar, /!data\?\.canManage \|\| dataStale \|\| data\.stations\.length === 0/);
assert.match(calendar, /Die gewählte Station ist deaktiviert\. Bitte eine aktive Station auswählen\./);
assert.match(calendar, /freshStations\.some\(station => station\.id === form\.stationId\)/);
assert.match(calendar, /<option disabled value=\{form\.stationId\}>/);
assert.match(calendar, /station\.isActive === false \? ' \(deaktiviert\)'/);
assert.match(api, /\(\$fromDate === null\) !== \(\$toDate === null\)/);
assert.match(css, /\.shifts-axis-spacer\{height:152px\}/);
// Tagesansicht: Tag ist oben in den Chips markiert, kein doppelter
// Tageskopf (Tag/Luecken-Badge/+ Schicht) ueber der Zeitachse; die
// Wochenansicht behaelt den Kopf je Tag, Achse ohne Leerraum im Tag.
assert.match(calendar, /\{viewMode === 'week' && <header className="shifts-cal-day-head">/);
assert.match(css, /\.shifts-week-day \.shifts-axis-spacer\{height:0\}/);
// Buttons eine Zeile: Kalender-Navigation und Tages-Chips brechen
// nicht um, sondern scrollen bei Platzmangel horizontal.
assert.match(css, /\.shifts-cal-nav\{[^}]*flex-wrap:nowrap[^}]*overflow-x:auto[^}]*\}/);
assert.match(css, /\.shifts-cal-nav button\{flex:none;white-space:nowrap\}/);
assert.match(css, /\.shifts-day-chips\{[^}]*flex-wrap:nowrap[^}]*overflow-x:auto[^}]*\}/);
assert.doesNotMatch(css, /\.shifts-cal-nav,\.shifts-filters\{display:grid\}/);
assert.match(css, /\.shifts-cal-day-head\{height:152px[^}]*overflow-wrap:normal\}/);
// Tageskopf bricht als Ganzes um statt zeichenweise (globales
// overflow-wrap:anywhere in .content).
assert.match(css, /\.shifts-day-title\{[^}]*flex-wrap:wrap[^}]*overflow-wrap:normal\}/);
assert.match(css, /\.shifts-day-title>\*\{flex:none;white-space:nowrap\}/);
// Heute: kein Badge, der Tag ist eingefaerbt (Kopf/Spur/Chip),
// aria-label nennt "heute" statt der reinen Farbe.
assert.ok(!calendar.includes('<span className="badge">Heute</span>'),
  'Heute-Badge entfernt');
assert.match(css, /\.shifts-today\{background:#eef6e2/);
assert.match(css, /\.shifts-today \.shifts-day-title\{background:var\(--green\);color:#fff/);
assert.match(css, /\.shifts-today \.shifts-cal-track\{background-color:#f4f9ea/);
assert.match(css, /\.shifts-day-chips button\.shifts-day-chip-today\{/);
assert.ok(calendar.includes("date === today ? ', heute' : ''"),
  'Heute im aria-label benannt');
// Tageskopf mobil zwei Zeilen: Pille + Plus oben, Luecke-Badge
// darunter (drei Elemente in einer Zeile ueberlagerten sich),
// Plus im Icon-Modus fest 48px.
assert.match(css, /\.shifts-week:not\(\.shifts-week-day\) \.shifts-cal-day-head\{[^}]*display:grid;grid-template-columns:minmax\(0,1fr\) auto;grid-template-rows:auto auto[^}]*gap:6px/);
assert.match(css, /\.shifts-cal-day-head \.shifts-day-title\{grid-column:1;grid-row:1/);
assert.match(css, /\.shifts-cal-day-head \.shifts-day-add\{grid-column:2;grid-row:1/);
assert.match(css, /\.shifts-cal-day-head \.shifts-demand-badge\{grid-column:1\/-1;grid-row:2/);
assert.match(css, /\.shifts-week:not\(\.shifts-week-day\) \.shifts-day-title\{[^}]*flex-wrap:nowrap/);
assert.match(css, /\.shifts-week:not\(\.shifts-week-day\) \.shifts-demand-badge\{[^}]*min-width:0;max-width:100%;overflow-wrap:anywhere/);
assert.match(css, /\.shifts-day-add\.icon-button--icon\{width:48px;height:48px;padding:0\}/);
assert.match(api, /'from'/);
assert.match(api, /date_invalid/);
assert.match(lib, /\?string \$fromDate = null, \?string \$toDate = null/);
assert.doesNotMatch(lib, /replacesDisplayName|hogcare_shift_substitute/);
// Konfliktpruefung serverseitig in der Transaktion (Vereins-Sperre).
assert.doesNotMatch(lib, /hogcare_shift_assert_no_duplicate|shift_duplicate/);
assert.match(lib, /function hogcare_shift_assert_person_free/);
assert.match(lib, /'shift_person_conflict'/);
assert.match(lib, /HOGCARE_SHIFT_CAPACITY = 1/);
// Ohne Fenster bleibt das alte Verhalten (14 Tage zurueck + Zukunft).
assert.match(lib, /modify\('-14 days'\)/);

// Smartphone: kompakte Wochenliste, grosse Touch-Ziele, Tag mit Achse.
assert.match(css, /@media\(max-width:760px\)/);
assert.match(css, /\.shifts-week:not\(\.shifts-week-day\) \.shifts-block\{position:static!important/);
assert.match(css, /min-height:56px/);
assert.match(css, /\.shifts-cal-nav button[^{]*\{min-height:48px\}/);
assert.match(css, /\.shifts-block\{[^}]*min-height:48px/);
assert.doesNotMatch(css, /\.shifts-block-gap\{/);
// Bedarf: Badges nicht abgeschnitten, Zeilen mobil gestapelt,
// Touch-Ziele mindestens 44px (hier 48px).
assert.match(css, /\.shifts-demand-badge\{[^}]*white-space:normal;min-width:0;max-width:100%/);
assert.match(css, /\.shifts-demand-badge--gap\{background:#fff3d6/);
assert.match(css, /\.shifts-demand-badge--over\{background:#f0ecf7/);
assert.match(css, /\.shifts-demand-row\{[^}]*flex-wrap:wrap[^}]*min-width:0;max-width:100%\}/);
assert.match(css, /\.shifts-demand-row-actions button[^}]*min-height:48px/);
assert.match(css, /\.shifts-demand-row\{display:grid;grid-template-columns:minmax\(0,1fr\)/);
assert.match(css, /\.shifts-demand-window-fields\{display:grid;grid-template-columns:repeat\(2,minmax\(0,1fr\)\)/);

// Doku beschreibt den Wochenkalender.
for (const text of ['Wochenkalender', 'Montag bis Sonntag', 'Lücken',
  'Formular-Overlay', 'unabhängige',
  'Einzelschichten', 'tägliche oder wöchentliche',
  'Geltungsbereich']) {
  assert.ok(docs.includes(text), `Doku fehlt: ${text}`);
}

// Checkboxen duerfen nicht von .form-sheet-body input (width:100%)
// aufgeblaeht werden: spezifische Regel mit fester Groesse.
assert.match(css, /\.shifts-form \.shifts-day-check input\[type="checkbox"\][^{]*\{[^}]*width:20px;height:20px;min-height:0;padding:0/);

// Person-Default beim Anlegen: Filterperson, sonst man selbst, nur mit
// canAssign (shifts.assign); Bearbeiten zeigt die eine Person.
assert.match(calendar, /personId: !data\.canAssign \? ''/);
assert.match(calendar, /person\.membershipId === data\.viewerMembershipId/);
assert.match(calendar, /personId: slot\.participants\[0\]/);

// Kapazitaet ist kein Eingabefeld mehr, immer eine Person.
assert.doesNotMatch(calendar, /Plätze \(Kapazität\)/);
assert.match(calendar, /capacity: 1/);

// Bezeichnung raus, Bemerkungen rein.
assert.doesNotMatch(calendar, /shift-slot-label|>Bezeichnung</);
assert.match(calendar, /Bemerkungen \(optional\)/);
assert.match(calendar, /slot\.notes/);

// Keine Liste unter dem Kalender, nur ausgewaehlte Schicht als Detail.
assert.doesNotMatch(calendar, /Schichten dieser Woche/);
assert.match(calendar, /slot\.id === selectedSlotId/);
assert.match(calendar, /Ausgewählte Schicht/);

// Einfachklick oeffnet Detail als Overlay, Tastatur (Enter/Leertaste)
// ebenfalls; kein Doppelklick noetig. Dialog mit Escape, Fokus-
// Falle und Fokus-Rueckgabe wie der Bestaetigungsdialog.
assert.doesNotMatch(calendar, /onDoubleClick|Doppelklick|doppelt antippen/);
assert.match(calendar, /onClick=\{event => \{\s*event\.stopPropagation\(\);\s*openDetail\(slot\.id\);\s*\}\}/);
assert.match(calendar, /shifts-detail-overlay/);
assert.match(calendar, /detailDialogRef/);
assert.match(calendar, /detailReturnFocusRef/);

// Buttons als IconButtons mit persoenlicher Button-Darstellung,
// damit die Steuerleiste mobil in eine Zeile passt.
assert.match(calendar, /buttonDisplayMode/);
for (const icon of ['previous', 'today', 'next', 'week', 'day', 'plus', 'reset', 'close', 'edit', 'trash', 'save', 'check', 'retry']) {
  assert.ok(calendar.includes(`icon="${icon}"`), `IconButton fehlt: ${icon}`);
}
// Alle Schicht-Aktionen folgen der Button-Darstellung; Farben:
// Abbrechen leicht rot, Entfernen/Deaktivieren rot, Bestaetigen
// bei destruktiven Aktionen dunkelrot, Primaer bleibt gruen.
assert.doesNotMatch(calendar, />Entfernen<\/button>|>Selbst eintragen<\/button>|>Zuteilen<\/button>|>Deaktivieren<\/button>|>Abbrechen<\/button>|>Bestätigen<\/button>/);
assert.match(calendar, /form-sheet-cancel-action/); // Abbrechen einheitlich wie Fallaufnahme
assert.match(calendar, /shifts-danger-action/);
assert.match(calendar, /confirmation\.danger \? 'shifts-danger-confirm'/);
assert.match(readFileSync('src/form-sheet.css','utf8'), /\.form-sheet-cancel-action\{background:#fdecec/);
assert.match(css, /\.shifts-danger-confirm\{background:#8f1d1d/);
assert.match(css, /\.shifts-cal-nav \.icon-button--icon\{flex:1 1 0;min-width:0;width:auto;max-width:48px/);
// Mobil reine Icons in der Kalender-Leiste, auch im Text-Modus und
// bei "Neue Schicht" (kein alwaysText), sonst Ueberlauf/Scroll.
assert.match(calendar, /matchMedia\('\(max-width: 760px\)'\)/);
assert.match(calendar, /const navButtonMode: ButtonDisplayMode = compactNav \? 'icon'/);
assert.match(calendar, /alwaysText=\{!compactNav\}/);
assert.doesNotMatch(calendar, /shifts-cal-nav[\s\S]{0,2000}mode=\{buttonDisplayMode\}/);
// Mobil: Tages-Chips ohne Scroll, Filter zweispaltig, Aktionen
// nebeneinander statt Vollbreiten-Stapel.
assert.match(css, /\.shifts-day-chips\{overflow-x:visible/);
assert.match(css, /\.shifts-filters\{display:grid;grid-template-columns:minmax\(0,1fr\) minmax\(0,1fr\)/);
assert.doesNotMatch(css, /\.shifts-actions>button\{flex:1 1 100%/);

// Tagesansicht mobil: Seite darf nicht breiter als der Viewport
// werden (Grid-Min-Content von Chips/Filter/Karte sprengte die
// Breite, Seite horizontal scrollbar, Navigation angeschnitten).
assert.match(css, /\.shifts-page\{display:grid;grid-template-columns:minmax\(0,1fr\)[^}]*min-width:0;max-width:100%\}/);
assert.match(css, /\.shifts-page>\.card\{margin:0;min-width:0;max-width:100%\}/);
assert.match(css, /\.shifts-cal-head\{display:grid;grid-template-columns:minmax\(0,1fr\);min-width:0\}/);
assert.match(css, /\.shifts-day-chips\{overflow-x:visible;display:grid;grid-template-columns:repeat\(7,minmax\(0,1fr\)\)/);
assert.match(css, /\.shifts-day-chips button\{width:100%;max-width:100%;min-width:0[^}]*white-space:nowrap/);
assert.match(css, /\.shifts-day-chips button\.ghost\{padding:6px 0\}/);
assert.match(css, /\.shifts-day-chips button:not\(\.ghost\)\{border:1px solid transparent\}/);
assert.match(css, /\.shifts-day-chips button>span\{min-width:0;max-width:100%;overflow:hidden\}/);
assert.match(css, /\.shifts-days-field\{[^}]*min-width:0;max-width:100%\}/);
assert.match(css, /\.shifts-days-field legend\{[^}]*max-width:100%;overflow-wrap:anywhere\}/);
assert.match(css, /\.shifts-week-day\{grid-template-columns:44px minmax\(0,1fr\);overflow-x:hidden\}/);

// Mobil keine Ueberlagerungen: Tages-Chips stapeln Wochentag/
// Datum (Datum als Ganzes in der Chip-Breite), Steuerleiste
// teilt die Breite, Plus je Tag mobil reines Icon, Detail-
// Overlay/Dialog nie hoeher als der Viewport, Badge im
// Detail bricht um statt ueber die Karte zu ragen.
assert.match(calendar, /shifts-day-chip-date/);
assert.match(css, /\.shifts-day-chips button\{[^}]*display:grid;place-items:center[^}]*overflow:hidden/);
// Sieben Chips teilen sich die Kartenbreite: volles Datum passt
// mobil nicht, nur Wochentag + Tageszahl (Datum im aria-label).
assert.match(calendar, /shifts-day-chip-day/);
assert.match(css, /\.shifts-day-chip-day\{display:none\}/);
assert.match(css, /\.shifts-day-chips \.shifts-day-chip-date\{display:none\}/);
assert.match(css, /\.shifts-day-chips \.shifts-day-chip-day\{display:block[^}]*white-space:nowrap\}/);
assert.match(calendar, /shifts-day-add"\s*\n\s*mode=\{compactNav \? 'icon' : buttonDisplayMode\}/);
assert.match(css, /\.shifts-detail-overlay\{[^}]*max-height:calc\(100dvh - 32px\)/);
assert.match(css, /\.shifts-dialog-backdrop \.shifts-detail-overlay\{padding:14px;max-height:calc\(100dvh - 24px\)/);
assert.match(css, /\.shifts-card-heading \.badge\{white-space:normal;overflow-wrap:anywhere;max-width:100%\}/);
assert.match(css, /\.shifts-actions>button\{min-width:0\}/);
// Basis-Grid-Zeilen (Badge Zeile 2, Plus Zeile 3) mobil durch
// das Zwei-Zeilen-Raster ersetzt (Pille/Plus Zeile 1, Badge 2).
assert.match(css, /grid-template-rows:auto auto/);

// Copilot-Fund: 403-Meldungen nennen alle drei editierenden Rollen.
assert.match(api, /Nur Admin, Stationsleitung und Stationspersonal dürfen Schichten verwalten/);
assert.match(api, /Nur Admin, Stationsleitung und Stationspersonal dürfen eine Person eintragen oder entfernen/);
assert.doesNotMatch(api, /Nur Admin und Stationsleitung dürfen Schichten/);
// Bedarf (#211) dagegen nur Admin/Stationsleitung (Backend).
assert.match(api, /Nur Admin und Stationsleitung dürfen den Bedarf festlegen/);

console.log('shifts ui tests ok');
