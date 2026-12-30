import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
  addDays, filterShiftSlots, findShiftConflicts, isShiftGap, layoutShiftDay,
  layoutShiftEntries, mondayOf, shiftDayEntries, shiftGapBadge,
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

const slot = (overrides) => ({
  id: 1, stationId: 1, date: '2026-12-29', label: 'Frühschicht',
  startsAt: '08:00', endsAt: '12:00', free: 1, isActive: true,
  stationActive: true, isPast: false, participants: [], ...overrides,
});

// Luecke nur bei aktiv, nicht vergangen, ohne Person.
assert.equal(isShiftGap(slot({})), true);
assert.equal(isShiftGap(slot({ participants: [{ membershipId: 7 }] })), false);
assert.equal(isShiftGap(slot({ isPast: true })), false);
assert.equal(isShiftGap(slot({ isActive: false })), false);
assert.equal(isShiftGap(slot({ stationActive: false })), false,
  'Schicht an deaktivierter Station ist keine offene Luecke');

// Filter Station/Person/offen.
const slots = [
  slot({ id: 1 }),
  slot({ id: 2, stationId: 2, free: 0, participants: [{ membershipId: 8 }] }),
  slot({ id: 3, isPast: true }),
];
assert.deepEqual(filterShiftSlots(slots, { stationId: '2' }).map(s => s.id), [2]);
assert.deepEqual(filterShiftSlots(slots, { personId: '8' }).map(s => s.id), [2]);
assert.deepEqual(filterShiftSlots(slots, { onlyOpen: true }).map(s => s.id), [1]);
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

// Luecken-Badge aus gefilterten Eintraegen: freie Plaetze nur
// sichtbar, Personen-/Offen-Filter erzeugen keine falsche Luecke.
const gapDay = [
  slot({ id: 30, stationId: 1 }),
  slot({ id: 31, stationId: 2 }),
  slot({ id: 33, stationId: 3, stationActive: false }),
  slot({ id: 35, stationId: 1, participants: [{ membershipId: 7 }] }),
];
const badgeFor = (filters) => shiftGapBadge(
  shiftDayEntries(gapDay, '2026-12-29'),
  shiftDayEntries(filterShiftSlots(gapDay, filters), '2026-12-29'),
  filters);
assert.deepEqual(badgeFor({}), { type: 'free', free: 2 });
assert.deepEqual(badgeFor({ stationId: '1' }), { type: 'free', free: 1 });
assert.deepEqual(badgeFor({ stationId: '9' }), { type: 'empty', free: 0 });
assert.deepEqual(badgeFor({ personId: '99' }), { type: 'none', free: 0 });
assert.deepEqual(shiftGapBadge(
  shiftDayEntries([slot({ id: 32, participants: [{ membershipId: 7 }] })], '2026-12-29'), [],
  { onlyOpen: true }), { type: 'none', free: 0 },
  'besetzte Schicht ist bei nur-offen keine Luecke');
assert.deepEqual(shiftGapBadge([], [], {}), { type: 'empty', free: 0 });
// Schicht an deaktivierter Station: vorhanden, aber keine Luecke.
assert.deepEqual(badgeFor({ stationId: '3' }), { type: 'none', free: 0 },
  'deaktivierte Station ist keine leere Luecke');
// Nur deaktivierte Schicht, kein Filter: vorhanden, keine Luecke.
assert.deepEqual(shiftGapBadge(
  shiftDayEntries([slot({ id: 34, isActive: false })], '2026-12-29'),
  shiftDayEntries([slot({ id: 34, isActive: false })], '2026-12-29'),
  {}), { type: 'none', free: 0 },
  'nur deaktivierte Schicht ohne Filter ist keine leere Luecke');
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
  'Alle Stationen', 'Alle Personen', 'Nur offene Schichten',
  'Lücke: keine Schicht', 'Noch niemand – Lücke', 'Europe/Berlin']) {
  assert.ok(calendar.includes(text), `Kalender fehlt: ${text}`);
}
assert.match(calendar, /layoutShiftEntries\(dayEntries\)/);
// Deaktivierte/vergangene Schicht ohne Person ist keine Luecke.
assert.match(calendar, /gap \? 'Noch niemand – Lücke' : 'Noch niemand'/);
assert.match(calendar, /shiftDayEntries\(filteredAll, date\)/);
assert.match(calendar, /shiftGapBadge\(dayEntriesAll, dayEntries, shiftFilters\)/);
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
// Tageskopf: "Heute"-Badge bricht als Ganzes um statt zeichenweise
// (globales overflow-wrap:anywhere in .content).
assert.match(css, /\.shifts-day-title\{[^}]*flex-wrap:wrap[^}]*overflow-wrap:normal\}/);
assert.match(css, /\.shifts-day-title>\*\{flex:none;white-space:nowrap\}/);
// Tageskopf mobil zwei Zeilen: Pille + Plus oben, Luecke-Badge
// darunter (drei Elemente in einer Zeile ueberlagerten sich,
// Heute-Pille schrumpfte unter ihren Inhalt), Heute-Badge
// kompakt, Plus im Icon-Modus fest 48px.
assert.match(css, /\.shifts-day-title \.badge\{padding:2px 7px;font-size:\.75rem\}/);
assert.match(css, /\.shifts-week:not\(\.shifts-week-day\) \.shifts-cal-day-head\{[^}]*display:grid;grid-template-columns:minmax\(0,1fr\) auto;grid-template-rows:auto auto[^}]*gap:6px/);
assert.match(css, /\.shifts-cal-day-head \.shifts-day-title\{grid-column:1;grid-row:1/);
assert.match(css, /\.shifts-cal-day-head \.shifts-day-add\{grid-column:2;grid-row:1/);
assert.match(css, /\.shifts-cal-day-head \.shifts-gap-badge\{grid-column:1\/-1;grid-row:2/);
assert.match(css, /\.shifts-week:not\(\.shifts-week-day\) \.shifts-day-title\{[^}]*flex-wrap:nowrap/);
assert.match(css, /\.shifts-week:not\(\.shifts-week-day\) \.shifts-gap-badge\{[^}]*min-width:0;max-width:100%;overflow-wrap:anywhere/);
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
assert.match(css, /\.shifts-block-gap\{border-style:dashed/);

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
assert.match(calendar, /shifts-cancel-action/);
assert.match(calendar, /shifts-danger-action/);
assert.match(calendar, /confirmation\.danger \? 'shifts-danger-confirm'/);
assert.match(css, /\.shifts-cancel-action\{background:#fdecec/);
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
assert.doesNotMatch(api, /Nur Admin und Stationsleitung dürfen/);

console.log('shifts ui tests ok');
