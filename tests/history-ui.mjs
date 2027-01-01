import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { createServer } from 'vite';

const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
try {
  const { default: HistoryView, WeightCurveOverview, historyEntryTypes,
    periodAfterSave, sortHistoryEntries, isInvalidHistoryEntry } =
    await server.ssrLoadModule('/src/features/history/HistoryView.tsx');
  // „Alle Einträge“ ('') wird nach dem Speichern nie auf einen
  // kleineren Zeitraum zurückgesetzt, auch nicht bei einem
  // aktuellen Eintrag (Copilot #213); nur echte Erweiterung.
  assert.equal(periodAfterSave('', '5'), '');
  assert.equal(periodAfterSave('', '14'), '');
  assert.equal(periodAfterSave('', ''), '');
  assert.equal(periodAfterSave('5', '14'), '14');
  assert.equal(periodAfterSave('5', ''), '');
  assert.equal(periodAfterSave('14', '5'), '14');
  assert.equal(periodAfterSave('30', '30'), '30');
  // #215: neueste oben, gleiche Zeit später erfasst zuerst;
  // ungültig = nicht wirksam (ersetzt oder Ungültig-Markierung).
  assert.deepEqual(sortHistoryEntries([
    { id: 1, occurredAt: '2026-12-24T09:00:00' },
    { id: 3, occurredAt: '2026-12-24T09:00:00' },
    { id: 2, occurredAt: '2026-12-25T09:00:00' },
    { id: 4, occurredAt: '2026-12-23T09:00:00' },
  ]).map(entry => entry.id), [2, 3, 1, 4]);
  assert.equal(isInvalidHistoryEntry({ isEffective: true }), false);
  assert.equal(isInvalidHistoryEntry({ isEffective: false }), true);
  const { careEntryActions } =
    await server.ssrLoadModule('/src/features/cases/CasesView.tsx');
  // Rechte-Matrix ausführbar statt nur Regex (#209): Station und
  // Päppler alle fünf Arten, Tierarzt nur Beobachtung, Labor und
  // unbekannte/leere Rollen keine; Mehrfachrollen wirken als Union
  // (Labor+Tierarzt nur Beobachtung, Labor+Päppler alle fünf).
  const allCare = ['weight', 'feeding', 'observation', 'urine', 'feces', 'cleaning'];
  for (const role of ['admin', 'stationsleitung', 'stationspersonal',
    'innenpaeppler', 'aussenpaeppler']) {
    assert.deepEqual(historyEntryTypes([role]), allCare, role);
    assert.deepEqual(careEntryActions([role], 'aktiv'), allCare.slice(0, 5), role);
  }
  assert.deepEqual(historyEntryTypes(['tierarzt']), ['observation']);
  assert.deepEqual(careEntryActions(['tierarzt'], 'aktiv'), ['observation']);
  for (const roles of [['labor'], [], ['unbekannt']]) {
    assert.deepEqual(historyEntryTypes(roles), [], roles.join(','));
    assert.deepEqual(careEntryActions(roles, 'aktiv'), [], roles.join(','));
  }
  assert.deepEqual(historyEntryTypes(['labor', 'tierarzt']), ['observation']);
  assert.deepEqual(careEntryActions(['labor', 'tierarzt'], 'aktiv'),
    ['observation']);
  assert.deepEqual(historyEntryTypes(['tierarzt', 'innenpaeppler']), allCare);
  assert.deepEqual(careEntryActions(['labor', 'aussenpaeppler'], 'aktiv'),
    allCare.slice(0, 5));
  // Abgeschlossen/anderer Status: keine Aktionsleiste, auch nicht
  // für Admin/Päppler/Tierarzt.
  for (const roles of [['admin'], ['innenpaeppler'], ['tierarzt']]) {
    assert.deepEqual(careEntryActions(roles, 'abgeschlossen'), []);
    assert.deepEqual(careEntryActions(roles, ''), []);
  }
  const render = (roles, closed = false) => renderToStaticMarkup(React.createElement(HistoryView, {
    tenantId: 1, caseId: 2, csrfToken: 'test', onCsrfToken: () => {}, roles, closed,
  }));
  // Erfassungs-Buttons stehen in der Pflege-Aktionsleiste
  // (CasesView, #207), nicht mehr im Verlauf selbst.
  const care = render(['innenpaeppler']);
  for (const label of ['Gewicht', 'Fütterung', 'Beobachtung', 'Urin', 'Kot']) {
    assert.doesNotMatch(care, new RegExp(`>${label}</button>`));
  }
  assert.match(care, /Pflege-Aktionsleiste/);
  const closed = render(['stationspersonal'], true);
  assert.match(closed, /nur lesbar/);
  // Zeitraumfilter Default letzte 5 Tage, aktiv sichtbar (#207).
  assert.match(care, /Aktiver Zeitraum: letzte 5 Tage/);
  assert.match(care, /<option value="5" selected="">Letzte 5 Tage<\/option>/);
  assert.match(care, /Verlauf wird geladen/);
  // Gewichtskurve im Pflege-Tab (#207), nicht im Verlauf selbst.
  assert.doesNotMatch(care, /Gewichtskurve/);
  const curve = renderToStaticMarkup(React.createElement(WeightCurveOverview, {
    tenantId: 1, caseId: 2,
  }));
  assert.match(curve, /Gewichtskurve wird geladen/);
  // #205: Aufnahmegewicht als erster, gekennzeichneter Punkt in
  // Kurve und Liste; Duplikat (gleiche Minute/Wert, Format egal)
  // wird gekennzeichnet statt doppelt, gleicher Zeitpunkt mit
  // anderem Wert bleibt beides, ohne Aufnahmegewicht unverändert,
  // nur Aufnahmegewicht zeigt genau diesen Punkt.
  const { default: WeightChart, mergeIntakeWeight, weightChartGeometry } =
    await server.ssrLoadModule('/src/features/history/WeightChart.tsx');
  const intake = { occurredAt: '2026-12-28 09:00:00', weightGrams: 820 };
  const later = [
    { occurredAt: '2026-12-29T09:00:00', weightGrams: 855 },
    { occurredAt: '2026-12-28T20:00:00', weightGrams: 845 },
  ];
  const merged = mergeIntakeWeight(later, intake);
  assert.equal(merged.length, 3);
  assert.deepEqual(merged[0], { ...intake, isIntake: true });
  const chartHtml = renderToStaticMarkup(React.createElement(WeightChart, {
    points: merged, loading: false,
  }));
  assert.match(chartHtml, /820 g \(Aufnahmegewicht\)/);
  assert.ok(chartHtml.indexOf('820 g (Aufnahmegewicht)')
    < chartHtml.indexOf('845 g'), 'Aufnahmegewicht zuerst in der Liste');
  assert.ok(chartHtml.indexOf('845 g') < chartHtml.indexOf('855 g'),
    'Wiegewerte chronologisch');
  assert.match(chartHtml, /history-chart-point--intake/);
  assert.match(chartHtml, /darunter Aufnahmegewicht 820 Gramm/);
  const duplicate = mergeIntakeWeight(
    [{ occurredAt: '2026-12-28T09:00:00', weightGrams: 820 }, ...later],
    intake);
  assert.equal(duplicate.length, 3, 'kein Doppelpunkt');
  assert.equal(duplicate[0].isIntake, true);
  const sameTimeOtherValue = mergeIntakeWeight(
    [{ occurredAt: '2026-12-28T09:00:00', weightGrams: 830 }], intake);
  assert.equal(sameTimeOtherValue.length, 2);
  // Gleiche Minute, andere Sekunden (Copilot #228): Beide
  // Punkte bleiben, aber das Aufnahmegewicht steht in Kurve
  // und Liste vor dem Wiegeeintrag, auch wenn dessen
  // Sekundenanteil kleiner ist.
  const sameMinute = renderToStaticMarkup(React.createElement(WeightChart, {
    points: mergeIntakeWeight(
      [{ occurredAt: '2026-12-28T09:00:00', weightGrams: 830 }],
      { occurredAt: '2026-12-28 09:00:30', weightGrams: 820 }),
    loading: false,
  }));
  assert.ok(sameMinute.indexOf('820 g (Aufnahmegewicht)')
    < sameMinute.indexOf('830 g'),
  'Aufnahmegewicht zuerst innerhalb derselben Minute');
  // Geometrie auf Minutenbasis (Copilot #228): Punkte derselben
  // Minute invertieren die Zeitachse nicht, Polyline läuft nicht
  // rückwärts; Punktangaben nennen Datum und Uhrzeit.
  const sameMinuteGeometry = weightChartGeometry(mergeIntakeWeight(
    [{ occurredAt: '2026-12-28T09:00:00', weightGrams: 830 },
      { occurredAt: '2026-12-29T09:00:00', weightGrams: 855 }],
    { occurredAt: '2026-12-28 09:00:30', weightGrams: 820 }));
  assert.equal(sameMinuteGeometry.points[0].weightGrams, 820);
  assert.ok(sameMinuteGeometry.points[0].x
    <= sameMinuteGeometry.points[1].x,
  'keine rückwärts laufende Polyline innerhalb derselben Minute');
  assert.match(sameMinute, /28\.12\.2026, 09:00: 820 g \(Aufnahmegewicht\)/);
  assert.match(chartHtml, /28\.12\.2026, 09:00: 820 g \(Aufnahmegewicht\)/);
  assert.match(chartHtml, /darunter Aufnahmegewicht 820 Gramm am 28\.12\.2026, 09:00/);
  assert.deepEqual(mergeIntakeWeight(later, null), later);
  assert.deepEqual(mergeIntakeWeight(later,
    { occurredAt: '', weightGrams: 820 }), later);
  const onlyIntake = renderToStaticMarkup(React.createElement(WeightChart, {
    points: mergeIntakeWeight([], intake), loading: false,
  }));
  assert.match(onlyIntake, /820 g \(Aufnahmegewicht\)/);
  assert.doesNotMatch(onlyIntake, /Noch keine Gewichtseinträge/);
  const noIntake = renderToStaticMarkup(React.createElement(WeightChart, {
    points: mergeIntakeWeight(later, null), loading: false,
  }));
  assert.doesNotMatch(noIntake, /Aufnahmegewicht/);

  const component = readFileSync('src/features/history/HistoryView.tsx', 'utf8');
  const app = readFileSync('src/App.tsx', 'utf8');
  const cases = readFileSync('src/features/cases/CasesView.tsx', 'utf8');
  assert.match(app, /key=\{`\$\{tenant\.id\}-\$\{caseId\}`\}/);
  assert.match(cases, /detail.id === detailCaseId && renderHistory/);
  // #205 Verdrahtung: Fall-Detail (intakeAt/weightGrams) über
  // renderHistory in die Kurve; Stammdaten-Korrektur lädt das
  // Detail neu (onChanged), Wiege-Korrektur/Void die Kurve.
  assert.match(cases, /occurredAt: detail\.intakeAt, weightGrams: detail\.weightGrams/);
  assert.match(app, /intakeWeight=\{intakeWeight\}/);
  assert.match(component, /mergeIntakeWeight\(weights, intakeWeight \?\? null\)/);
  assert.match(component, /savingRef\.current/);
  assert.match(component, /pending\.current\.payload !== fingerprint/);
  assert.match(component, /cursorOccurredAt.*next\.cursorOccurredAt/);
  assert.match(component, /cursorId.*next\.cursorId/);
  assert.match(component, /entry\.isHead/);
  assert.match(component, /correctsEntryId = form\.target\.id/);
  assert.match(component, /correctionReason = draft\.correctionReason/);
  assert.match(component, /generation !== request\.current/);
  assert.match(component, /X-CSRF-Token/);
  assert.match(component, /'X-HogCare-Request': '1'/);
  assert.match(component, /send\(fresh\.csrfToken\)/);
  assert.match(component, /form\.kind !== 'void'\) payload\.occurredAt/);
  assert.match(component, /disabled=\{saving \|\| uncertain\}/);
  assert.doesNotMatch(component, /method: '(?:PUT|PATCH|DELETE)'/);
  // Öffnen per Event aus der Aktionsleiste, nur eigene Referenz
  // und erlaubte Art; Zeitraumfilter clientseitig auf Wandzeiten.
  // Event-Name nur in case-navigation.js, beide Seiten importieren.
  const nav = readFileSync('src/features/cases/case-navigation.js', 'utf8');
  assert.match(nav, /HISTORY_OPEN_EVENT = 'hogcare:case-history-open'/);
  assert.match(component, /import \{ HISTORY_OPEN_EVENT, HISTORY_PERIOD_EVENT \} from '..\/cases\/case-navigation\.js'/);
  assert.match(cases, /HISTORY_OPEN_EVENT/);
  assert.doesNotMatch(cases, /'hogcare:case-history-open'/);
  // Zeitraum vollständig nachladen, Rückdatierung erweitert ihn.
  assert.match(component, /periodComplete\(list, pageCursor, days\)/);
  assert.match(component, /limit: '100'/);
  assert.match(component, /Zeitraum wurde erweitert/);
  assert.match(component, /periodIncomplete/);
  assert.match(component, /detail\?\.tenantId === tenantId && detail\?\.caseId === caseId/);
  assert.match(component, /types\.includes\(detail\.type\)/);
  assert.match(component, /const \[periodDays, setPeriodDays\] = useState\('5'\);/);
  assert.match(cases, /cases-care-actions/);
  // #215: ungültige Einträge eingeklappt/abgehoben mit Badge und
  // Disclosure-Semantik, Anzahl sichtbar, Wiederherstellen im
  // aufgeklappten Zustand, Buttons rechtsbündig/44px (CSS).
  assert.match(component, /history-entry--invalid/);
  assert.match(component, /history-entry--valid/);
  assert.match(component, /Ungültige Einträge im gewählten Zeitraum: \{invalidCount\}/);
  assert.match(component, /aria-expanded=\{expanded\}/);
  // aria-controls zeigt immer auf den Details-Container, der
  // auch eingeklappt gerendert (hidden) wird (#219-Review).
  assert.match(component, /aria-controls=\{detailsId\}/);
  assert.doesNotMatch(component, /aria-controls=\{expanded \?/);
  assert.match(component, /hidden=\{invalid && !expanded\}/);
  // Klickbare Referenz (#219-Review): „Korrektur von“/
  // „Ungültig-Markierung von“/„ersetzt durch #…“ springt zum
  // Zieleintrag (ggf. Filter/Zeitraum erweitern, ungültiges
  // Ziel aufklappen, Scrollen + Fokus).
  assert.match(component, /className="history-entry-reference"/);
  assert.match(component, /aria-label=\{`Zu Eintrag #\$\{id\} springen`\}/);
  assert.match(component, /Korrektur von \{entryReference\(entry\.correctsEntryId\)\}/);
  assert.match(component, /Ungültig-Markierung von \{entryReference\(entry\.correctsEntryId\)\}/);
  assert.match(component, /ersetzt durch \{entryReference\(entry\.supersededById\)\}/);
  assert.match(component, /function jumpToEntry\(id: number\)/);
  // Geladenes Ziel mit anderer Eintragsart: Art-Filter trotzdem
  // aufheben, sonst bleibt der Sprung haengen.
  assert.match(component, /loadedTarget\.entryType !== filter/);
  // Seiten nur bis zum Zieleintrag laden, nicht den ganzen
  // Verlauf; manueller Filter-/Zeitraumwechsel verwirft einen
  // ausstehenden Sprung statt spaeter unerwartet zu springen.
  assert.match(component, /stopAtEntryId: number \| null = null/);
  assert.match(component, /list\.some\(entry => entry\.id === stopAtEntryId\)/);
  assert.match(component, /void load\(cursor, '', entries, filter, id\)/);
  // Art-Filter-Aufhebung beim Sprung: nur der Filter-Effekt lädt
  // neu und kennt das Ziel per Ref als stopAtEntryId; kein
  // zweiter Load in jumpToEntry, der per Generation verworfen
  // wuerde bzw. den ganzen Verlauf holen wuerde (#226-Review).
  assert.doesNotMatch(component, /void load\(null, '', \[\], '', id\)/);
  assert.match(component, /const jumpTargetRef = useRef<number \| null>\(null\)/);
  assert.match(component, /void load\(null, periodDays, \[\], filter, jumpTargetRef\.current\)/);
  // Ziel trotz Nachladen nicht gefunden (kein Cursor oder
  // 100-Seiten-Deckel) bzw. Ladefehler: Sprung verwerfen und
  // melden statt ausstehend zu bleiben.
  assert.match(component, /jumpTargetRef\.current === stopAtEntryId/);
  assert.match(component, /Der referenzierte Eintrag ist in den bisher geladenen Einträgen nicht enthalten/);
  assert.match(component, /Der referenzierte Eintrag wurde nicht gefunden/);
  assert.match(component, /setJumpTarget\(null\);\s+setPeriodDays\(days\)/);
  assert.match(component, /setJumpTarget\(null\); setFilter\(e\.target\.value\)/);
  assert.match(component, /id=\{`history-entry-\$\{entry\.id\}`\}/);
  assert.match(component, /prefers-reduced-motion: reduce/);
  assert.match(component, /behavior: reducedMotion \? 'auto' : 'smooth'/);
  // Kein Sprung waehrend Laden/Speichern/Formular, kein
  // unsichtbarer Verbrauch bei Tabwechsel, Nicht-Sprung-Loads
  // verwerfen das Ziel, geladenes Ziel nur kleinster Zeitraum.
  assert.match(component, /disabled=\{loading \|\| saving \|\| uncertain \|\| form !== null\}/);
  assert.match(component, /element\.checkVisibility\(\)/);
  assert.match(component, /if \(stopAtEntryId === null\) setJumpTarget\(null\);/);
  assert.match(component, /periodAfterSave\(periodDays, covering\)/);
  assert.match(component, /element\.focus\(\{ preventScroll: true \}\)/);
  assert.match(component, /Details anzeigen/);
  // Einklappen oben rechts in der Kopfzeile, immer Symbol.
  assert.match(component, /className="ghost history-entry-toggle"/);
  assert.match(component, /'Ungültig'/);
  assert.match(component, /<s>\{valueText\(entry\)\}<\/s>/);
  assert.match(component, /Wiederherstellen/);
  assert.match(component, /sortHistoryEntries\(periodCutoff/);
  const historyCss = readFileSync('src/features/history/history.css', 'utf8');
  assert.match(historyCss, /\.history-entry--invalid\{background:#eef0ea/);
  assert.match(historyCss, /\.history-entry-toggle\{margin-left:auto;flex:none\}/);
  assert.match(historyCss, /justify-content:flex-end/);
  assert.match(historyCss, /\.history-actions button\{min-height:44px\}/);
  assert.match(historyCss, /\.history-entry-reference\{[^}]*min-height:44px;min-width:44px/);
  assert.match(historyCss, /\.history-entry:focus\{outline:/);
  // Bilder-Retry nach Teilfehler: Eintragsfelder gesperrt (sonst
  // still verworfene Aenderungen), Bild-Picker bleibt bedienbar.
  assert.ok((component.match(/disabled=\{createdEntryId !== null\}/g) ?? []).length >= 8);
  assert.match(component, /<ImagePicker images=\{images\} disabled=\{saving \|\| uncertain\}/);
  console.log('history UI tests ok');
} finally {
  await server.close();
}
