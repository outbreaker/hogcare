import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { createServer } from 'vite';

process.env.TZ = 'Pacific/Honolulu';
const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
try {
  const { TaskList, displayTime, displayDosage, pendingCompletionAttempt, canCompleteCareTask, taskProgress, taskCompletionKey, markTaskCompleted, reconcileCompletedKeys, taskTimelineIcon, taskTargetTab } = await server.ssrLoadModule('/src/features/tasks/TaskList.tsx');
  assert.equal(displayTime('2026-01-01T00:00:00Z'), '01:00 MEZ');
  assert.equal(displayTime('2026-07-01T00:00:00Z'), '02:00 MESZ');
  assert.equal(displayTime('invalid'), 'Ungültige Uhrzeit');
  assert.equal(displayDosage('1.2'), '1,2');
  const markup = renderToStaticMarkup(React.createElement(TaskList, {
    tenantId: 1, returnReloadCounter: 0, onOpenCase: () => {},
  }));
  assert.match(markup, /Heute – Tagesliste und Aufgaben/);
  assert.match(markup, /Woche – Tag wählen/);
  assert.match(readFileSync('src/features/tasks/TaskList.tsx', 'utf8'), /Fortschritt heute/);
  // Fortschritt oben rechts neben dem Titel (Tablet/Desktop),
  // mobil unter der Liste: Panel steht in der Kopfzeile, nicht
  // mehr in der Seitenspalte; CSS ordnet es mobil ans Ende.
  assert.match(readFileSync('src/features/tasks/TaskList.tsx', 'utf8'), /tasks-head[\s\S]*?\{progressPanel\}/);
  assert.doesNotMatch(readFileSync('src/features/tasks/TaskList.tsx', 'utf8'), /<aside className="tasks-aside">\s*<section className="tasks-panel" aria-label=\{isTodaySelected \? 'Fortschritt/);
  const progressCss = readFileSync('src/features/tasks/tasks.css', 'utf8');
  assert.match(progressCss, /\.tasks-head\{display:flex;justify-content:space-between/);
  assert.match(progressCss, /\.tasks-progress-panel\{flex:0 1 340px;[^}]*margin-left:auto\}/);
  assert.match(progressCss, /@media\(max-width:600px\)\{[\s\S]*?\.tasks-head\{display:contents\}[\s\S]*?\.tasks-progress-panel\{order:6/);
  assert.match(readFileSync('src/features/tasks/TaskList.tsx', 'utf8'), /Nächste Termine/);
  assert.match(readFileSync('src/features/tasks/TaskList.tsx', 'utf8'), /Hinweise für heute/);
  assert.match(readFileSync('src/features/tasks/TaskList.tsx', 'utf8'), /tasks-case-card/);
  assert.match(markup, /Meine Fälle/);
  assert.match(markup, /Innenpflege/);
  assert.match(markup, /Außenpflege/);
  assert.match(markup, /Tagesliste wird geladen/);
  const source = readFileSync('src/features/tasks/TaskList.tsx', 'utf8');
  assert.match(source, /Überfällig/);
  assert.match(source, /Fütterung erledigt/);
  assert.match(source, /Medikation gegeben/);
  // Scheibe 4 (#176): Wiegen mit Eingabe im FormSheet, kein
  // Inline-Gewichtsfeld in der Liste; Abhaken ohne Eingabe bleibt.
  assert.match(source, /import FormSheet from '..\/..\/FormSheet'/);
  assert.match(source, /label="Gewicht erfassen" visibleLabel="Wiegen"/);
  assert.match(source, /<FormSheet open title="Gewicht erfassen"/);
  assert.match(source, /dirty=\{weightInput !== '' && !weighLocked\}/);
  assert.match(source, /className="ghost form-sheet-cancel-action"/);
  assert.doesNotMatch(source, /weights\[task\.caseId\]/);
  assert.match(source, /label="Fütterung erledigt"/);
  assert.match(source, /label="Säubern erledigt"/);
  assert.match(source, /weighLocked/);
  assert.match(source, /fieldset disabled=\{saving !== '' \|\| weighLocked \|\| stale\}/);
  assert.match(source, /Unverändert erneut versuchen/);
  assert.match(source, /result\.notAttempted/);
  // Copilot-Review #254: Ladefehler sperrt das Wiegen (alte Liste
  // unverifiziert), fehlgeschlagener Versuch kommt beim
  // Wiederoeffnen gesperrt mit Wert + Fehler zurueck, statt einen
  // korrigierten Wert unter dem alten Idempotenzschluessel zu senden.
  assert.match(source, /const stale = Boolean\(error\) \|\|/);
  assert.match(source, /if \(error\) return \{ ok: false, notAttempted: true/);
  assert.match(source, /failedWeighDrafts\.current\.get\(taskCompletionKey\(tenantId, task\)\)/);
  assert.match(source, /setWeightInput\(draft\?\.input \?\? ''\)/);
  assert.match(source, /setWeighLocked\(Boolean\(draft\)\)/);
  assert.match(source, /failedWeighDrafts\.current\.set\(draftKey, \{ input: weightInput, error: message \}\)/);
  assert.match(source, /failedWeighDrafts\.current\.delete\(draftKey\)/);
  assert.match(source, /api\/medication\.php/);
  assert.match(source, /csrf_invalid/);
  assert.match(source, /api\/me\.php/);
  assert.match(source, /near_administration/);
  assert.equal(canCompleteCareTask(['tierarzt']), false, 'Tierarzt allein keine Care-Aktion');
  assert.equal(canCompleteCareTask(['tierarzt', 'labor']), false);
  assert.equal(canCompleteCareTask(['tierarzt', 'stationspersonal']), true);
  assert.equal(canCompleteCareTask(['stationspersonal']), true);
  // Fortschritt nur über selbst abschließbare Aufgaben: Nur lesbare
  // Medikation (canComplete false, offen wie erledigt) und andere
  // nicht abhakbare Aufgaben senken den Prozentsatz nicht.
  const progressTask = (type, canComplete, done) => ({
    type, canComplete, event: done ? { status: 'erledigt', administeredAt: '2026-12-26T08:00' } : null,
  });
  const isDone = task => Boolean(task.event);
  assert.deepEqual(taskProgress([
    progressTask('medication', false, false),
    progressTask('medication', false, true),
    progressTask('feeding', true, true),
    progressTask('weighing', true, false),
    progressTask('cleaning', false, false),
    progressTask('sample', false, false),
  ], ['innenpaeppler'], isDone), { done: 1, total: 2, percent: 50 },
  'Päppler ohne Medikationsfreigabe: nur Pflegeaufgaben zählen');
  assert.deepEqual(taskProgress([
    progressTask('medication', false, false),
    progressTask('feeding', true, false),
    progressTask('weighing', true, true),
  ], ['tierarzt'], isDone), { done: 0, total: 0, percent: 100 },
  'Tierarzt allein: keine abschließbare Aufgabe im Nenner');
  assert.deepEqual(taskProgress([
    progressTask('medication', true, true),
    progressTask('medication', true, false),
    progressTask('medication', undefined, false),
    progressTask('feeding', undefined, true),
  ], ['innenpaeppler'], isDone), { done: 2, total: 3, percent: 67 },
  'Mit Freigabe zählt Medikation; ohne canComplete-Angabe nur Pflege');
  assert.match(source, /Gewicht erfassen/);
  assert.match(source, /Säubern erledigt/);
  // Erledigt-Buttons zeigen sichtbar nur „Erledigt“ (aria-Label bleibt
  // ausführlich), damit die Karten schmal bleiben.
  for (const label of ['Fütterung erledigt', 'Säubern erledigt']) {
    assert.match(source,
      new RegExp(`label="${label}" visibleLabel="Erledigt"`), label);
  }
  assert.match(source, /cleaning: 'Säubern'/);
  assert.match(source, /sample: 'Probe'/);
  assert.match(source, /warning: 'Warnung'/);
  assert.match(source, /appointment: 'Termin'/);
  assert.match(source, /scope=\$\{scope\}/);
  // Idempotenz: Schlüssel + Zeitpunkt bleiben pro Aufgabe stabil,
  // bis der Erfolg bestätigt ist; erst dann wird rotiert.
  const pending = new Map();
  let created = 0;
  const createKey = () => `key-${++created}`;
  const first = pendingCompletionAttempt(pending, '1:feeding:42:2026-12-26', '2026-12-26T08:00', createKey);
  const retry = pendingCompletionAttempt(pending, '1:feeding:42:2026-12-26', '2026-12-26T08:05', createKey);
  assert.equal(retry, first, 'Retry nach verlorener Antwort nutzt denselben Versuch');
  assert.equal(retry.key, 'key-1');
  assert.equal(retry.occurredAt, '2026-12-26T08:00', 'Zeitpunkt stabil für Replay-Abgleich');
  pending.delete('1:feeding:42:2026-12-26');
  const next = pendingCompletionAttempt(pending, '1:feeding:42:2026-12-26', '2026-12-26T09:00', createKey);
  assert.equal(next.key, 'key-2', 'Nach Erfolg neuer Schlüssel');
  // Doppelklick nach Erfolg: Aufgabe wird sofort optimistisch als
  // erledigt markiert und bleibt gesperrt, statt bis zum Reload
  // mit neuem Schlüssel erneut abhakbar zu sein.
  const careTasks = [
    { type: 'feeding', caseId: 42, dueAt: '2026-12-26', event: null, overdue: true },
    { type: 'weighing', caseId: 42, dueAt: '2026-12-26', event: null },
  ];
  const completedKey = taskCompletionKey(1, careTasks[0]);
  assert.equal(completedKey, '1:feeding:42:::2026-12-26');
  const marked = markTaskCompleted(careTasks, completedKey, 1, '2026-12-26T08:00');
  assert.equal(marked[0].event.status, 'erledigt');
  assert.equal(marked[0].event.administeredAt, '2026-12-26T08:00');
  assert.equal(marked[0].overdue, false);
  assert.equal(marked[1].event, null, 'Andere Aufgaben bleiben offen');
  assert.equal(careTasks[0].event, null, 'Original bleibt unverändert');
  assert.match(source, /completedKeysRef\.current\.has\(attemptKey\)/,
    'Erledigte Aufgabe kann nicht erneut abgehakt werden');
  // Abgleich mit Serverstand: Nur ein nach dem Erfolg gestarteter
  // Reload hebt die lokale Sperre auf (Korrektur/Ungültig in der
  // Fallakte macht die Aufgabe wieder abhakbar); ein älterer
  // Reload und nicht geladene Aufgaben bleiben gesperrt.
  const completed = new Map([[completedKey, 3], ['1:feeding:99:::2026-12-26', 3]]);
  assert.equal(reconcileCompletedKeys(completed, careTasks, 1, 3).size, 2,
    'Alter Reload hebt Sperre nicht auf');
  const reconciled = reconcileCompletedKeys(completed, careTasks, 1, 4);
  assert.equal(reconciled.has(completedKey), false,
    'Autoritativer Reload hebt Sperre auf');
  assert.equal(reconciled.size, 1, 'Nicht geladene Aufgabe bleibt gesperrt');
  assert.match(source, /setTasks\(current => markTaskCompleted/,
    'Erfolg markiert Aufgabe vor dem Reload als erledigt');
  assert.doesNotMatch(source, /idempotencyKey: newKey\(\)/,
    'Kein neuer Idempotenzschlüssel pro Aufruf');
  assert.match(markup, /role="status"/);
  assert.match(readFileSync('src/features/tasks/TaskList.tsx', 'utf8'),
    /handoverToStationLead && <span>Übernahme durch Stationsleitung<\/span>/);
  // Tag-/Scope-Wechsel laedt sichtbar statt alte Zeilen bedienbar
  // zu lassen; stiller Reload nur bei gleicher Auswahl (#239).
  assert.match(readFileSync('src/features/tasks/TaskList.tsx', 'utf8'),
    /const requestKey = `\$\{tenantId\}:\$\{scope\}:\$\{selectedDate\}:\$\{caseId \?\? ''\}`;[\s\S]*?if \(loadedRequestRef\.current !== requestKey\) setLoading\(true\);/);
  assert.match(readFileSync('src/features/tasks/TaskList.tsx', 'utf8'),
    /if \(loading\) return \{ ok: false, notAttempted: true/);
  // Wochenleiste: Tage sind Buttons, gewaehlter Tag laedt per date=,
  // heute bleibt markiert; Fallkarten-Titel + Oeffnen-Icon klickbar.
  assert.match(source, /className=\{'tasks-day'/);
  assert.match(source, /setSelectedDate\(isToday \? '' : dayKey\)/);
  assert.match(source, /&date=\$\{selectedDate\}/);
  assert.match(source, /aria-pressed=\{isSelected\}/);
  assert.match(source, /tasks-case-title/);
  assert.match(source, /tasks-case-open/);
  assert.match(source, /icon="open" className="ghost tasks-case-open"/);
  // Button-Modi (#180/#193): alle Aktions-Buttons als IconButton
  // mit persoenlichem Modus, kein festes Text-/Icon-Button mehr.
  for (const label of ['Medikation gegeben', 'Gewicht erfassen',
    'Fütterung erledigt', 'Säubern erledigt', 'Erneut laden']) {
    assert.match(source, new RegExp(`label="${label}"[\\s\\S]{0,120}mode=\\{buttonDisplayMode\\}`), label);
  }
  assert.match(source, /buttonDisplayMode\?: ButtonDisplayMode/);
  assert.doesNotMatch(source, />Medikation gegeben<\/button>/);
  // Warnungen nicht doppelt: Hinweise-Panel nur im Aufgaben-Tab,
  // Tagesliste zaehlt sie nicht (Meldungen stehen darunter).
  assert.match(source, /const hintsPanel = caseId && !loading && !error && currentTenant/);
  // Hinweise links neben dem Fortschritt in der Kopfzeile
  // (Tablet/Desktop); mobil im Aufgaben-Tab der Akte die
  // Reihenfolge Fortschritt, Hinweise, Aufgaben.
  assert.match(source, /tasks-head--case[\s\S]*?\{hintsPanel\}\s*\{progressPanel\}/);
  assert.doesNotMatch(source, /<aside className="tasks-aside">[\s\S]*?Hinweise für/);
  // Kein sichtbarer Titel im Aufgaben-Tab der Akte, Hinweise
  // bekommen den freien Raum links neben dem Fortschritt.
  assert.match(progressCss, /\.tasks-head--case\{display:grid;grid-template-columns:minmax\(0,1fr\) minmax\(260px,340px\)/);
  assert.match(progressCss, /@media\(max-width:600px\)\{[\s\S]*?\.tasks-hints-panel\{order:7/);
  assert.match(progressCss, /\.tasks-view--case \.tasks-progress-panel\{order:0;margin-top:0\}/,
    'Mobil Akte: Fortschritt zuerst');
  assert.match(progressCss, /\.tasks-view--case \.tasks-hints-panel\{order:1\}/,
    'Mobil Akte: Hinweise nach dem Fortschritt');
  assert.match(progressCss, /\.tasks-view--case \.tasks-layout\{order:3;margin-top:12px\}/,
    'Mobil Akte: Aufgaben nach den Hinweisen');
  assert.match(source, /countedTasks = caseId \? tasks : tasks\.filter\(task => task\.type !== 'warning'\)/);
  assert.doesNotMatch(source, /<h2 className="tasks-title">\{caseId \? 'Aufgaben dieser Akte'/);
  assert.match(source, /aria-label=\{caseId \? 'Aufgaben dieser Akte' : undefined\}/);
  assert.match(source, /&caseId=\$\{caseId\}/);
  assert.match(source, /isTodaySelected && !completed && task\.type === 'cleaning'/);
  // #163 Christians Wuensche: Eintraege mit Igelname + Box statt
  // Station, Probe-Direktbutton, Fallkarten einklappbar.
  assert.match(source, /const caseMeta = \[task\.animalName \|\| task\.caseNumber,/);
  assert.match(source, /task\.placeName \?\? null\]/);
  assert.doesNotMatch(source, /task\.caseNumber\} · \{task\.stationName/);
  assert.match(source, /label=\{`\$\{task\.sample\?\.label \?\? 'Probe'\} öffnen`\}/);
  assert.match(source, /visibleLabel="Probe öffnen"/);
  // Probe oeffnen hat ein eigenes Probengefaess-Symbol, nicht das
  // allgemeine Akte-Oeffnen-Icon daneben.
  assert.match(source, /<IconButton icon="sample" mode=\{buttonDisplayMode\}[\s\S]{0,160}visibleLabel="Probe öffnen"/);
  assert.doesNotMatch(source, /<IconButton icon="open" mode=\{buttonDisplayMode\}[\s\S]{0,160}visibleLabel="Probe öffnen"/);
  assert.match(readFileSync('src/IconButton.tsx', 'utf8'), /sample: <>/);
  assert.match(source, /onOpenSample\(task\.sampleId!\)/);
  assert.match(source, /const \[collapsedCases, setCollapsedCases\]/);
  assert.match(source, /aria-expanded=\{!collapsed\}/);
  // Kopf-Aktionen rechts oben auf Titelhoehe, Meta darunter.
  assert.match(source, /className="tasks-case-actions"/);
  // Ueberfaellig-Label direkt an der Ueberschrift, nicht bei den
  // Buttons; Einklappen immer nur Symbol rechts in der Zeile,
  // unabhaengig von der Button-Darstellung; Fallakte-Button mit
  // kurzem Text statt "Fallakte oeffnen".
  assert.match(source, /group\[0\]\.animalName \|\| group\[0\]\.caseNumber\}\s*\{\/\* Ueberfaellig-Label direkt an der Ueberschrift[\s\S]{0,200}tasks-chip-overdue">Überfällig<\/span>\}<\/h3>/,
    'Ueberfaellig-Label direkt an der Ueberschrift');
  assert.doesNotMatch(source, /tasks-case-actions">\s*\{group\.some\(task => task\.overdue/,
    'Ueberfaellig-Label nicht mehr bei den Buttons');
  assert.match(source, /className="ghost tasks-case-toggle" mode="icon"/,
    'Einklappen immer Symbol, unabhaengig von der Button-Darstellung');
  assert.doesNotMatch(source, /visibleLabel=\{collapsed \? 'Aufklappen' : 'Einklappen'\}/,
    'Einklappen ohne sichtbaren Text');
  assert.match(source, /visibleLabel="Fallakte"/, 'Fallakte-Button kurz beschriftet');
  // Reihenfolge im Kartenkopf: Fallakte links mit Symbol+Text
  // nebeneinander, Einklappen-Symbol rechts daneben.
  assert.match(source, /className="ghost tasks-case-open"\s*mode="icon-text"[\s\S]{0,300}className="ghost tasks-case-toggle" mode="icon"/,
    'Fallakte Symbol+Text links, Einklappen-Symbol rechts');
  assert.doesNotMatch(source, /visibleLabel="Fallakte öffnen"/,
    'Kein langes Fallakte-oeffnen als Button-Text');
  assert.match(source, /className="tasks-case-meta"/);
  const caseHeadCss = readFileSync('src/features/tasks/tasks.css', 'utf8');
  assert.match(caseHeadCss, /grid-template-areas:"photo title actions" "photo meta meta"/);
  assert.match(caseHeadCss, /\.tasks-case-actions\{grid-area:actions/);
  // Fallnummer mobil nicht senkrecht: kein overflow-wrap:anywhere
  // am Kartenkopf-Titel, Aktions-Buttons duerfen zweizeilig werden.
  assert.match(caseHeadCss, /\.tasks-case-card header h3,\.tasks-case-title,\.tasks-case-meta\{overflow-wrap:normal;word-break:normal;hyphens:none\}/);
  assert.match(caseHeadCss, /\.tasks-case-actions \.tasks-case-toggle,\.tasks-case-actions \.tasks-case-open\{padding-inline:8px;white-space:normal/);
  // Fallakte Symbol+Text nebeneinander, nicht uebereinander:
  // kein inline-grid auf dem IconButton (stapelt Icon ueber Text).
  assert.match(caseHeadCss, /\.tasks-case-actions \.icon-button\.tasks-case-open\{display:inline-flex;flex-direction:row;[^}]*white-space:nowrap\}/,
    'Fallakte-Icon und -Text nebeneinander');
  assert.match(source, /\{!collapsed && <ul className="tasks-list">/);
  assert.match(source, /group\[0\]\.placeName \? ` · \$\{group\[0\]\.placeName\}` : ''/);
  const app = readFileSync('src/App.tsx', 'utf8');
  // Meldungen direkt unter der Datumsleiste: App gibt sie als
  // belowWeek an die Tagesliste, gerendert zwischen Wochenleiste
  // und Filtern, nicht ueber der Tagesliste.
  assert.match(app, /belowWeek=\{<AlertsOverview/);
  assert.ok(source.indexOf('className="tasks-week"')
    < source.indexOf('className="tasks-below-week"')
    && source.indexOf('className="tasks-below-week"')
    < source.indexOf('className="tasks-filters"'),
    'Meldungen stehen direkt unter der Datumsleiste');
  assert.match(source, /belowWeek\?: ReactNode/);
  assert.match(app, /onOpenSample=\{sampleId => \{[\s\S]{0,120}setLabFocusSampleId\(sampleId\);[\s\S]{0,60}setView\('labor'\);/);
  // Verlauf links je Akte: Icon im Kreis + Linie, Klick an die
  // passende Aktenstelle bzw. Probe direkt; Saeubern/Termin ohne
  // Ziel (nur bestaetigen bzw. keine Akte).
  assert.equal(taskTimelineIcon({ type: 'medication' }), 'medication');
  assert.equal(taskTimelineIcon({ type: 'feeding' }), 'feeding');
  assert.equal(taskTimelineIcon({ type: 'weighing' }), 'weight');
  assert.equal(taskTimelineIcon({ type: 'cleaning' }), 'cleaning');
  assert.equal(taskTimelineIcon({ type: 'warning' }), 'warning');
  assert.equal(taskTimelineIcon({ type: 'appointment' }), 'today');
  assert.equal(taskTimelineIcon({ type: 'sample', sample: { label: 'Kot-Probe' } }), 'feces');
  assert.equal(taskTimelineIcon({ type: 'sample', sample: { label: 'Urin-Probe' } }), 'urine');
  assert.equal(taskTimelineIcon({ type: 'sample', sample: { label: 'Probe' } }), 'observation');
  assert.equal(taskTargetTab({ type: 'medication' }), 'medikation');
  assert.equal(taskTargetTab({ type: 'feeding' }), 'pflege');
  assert.equal(taskTargetTab({ type: 'weighing' }), 'pflege');
  assert.equal(taskTargetTab({ type: 'sample' }), 'behandlung');
  assert.equal(taskTargetTab({ type: 'warning' }), 'uebersicht');
  assert.equal(taskTargetTab({ type: 'cleaning' }), null, 'Saeubern nur bestaetigen');
  assert.equal(taskTargetTab({ type: 'appointment' }), null);
  assert.match(source, /tasks-rail/);
  assert.match(source, /onOpenCase\(task\.caseId, targetTab\)/);
  assert.match(source, /onOpenSample\(task\.sampleId!\)/);
  const tasksCss = readFileSync('src/features/tasks/tasks.css', 'utf8');
  assert.match(tasksCss, /\.tasks-list li::before/, 'Verlaufslinie');
  assert.match(tasksCss, /\.tasks-timeline-icon\{[^}]*border-radius:50%/);
  // Mobil-Funde: Woche/Filter nicht abgeschnitten, Linie nur in
  // der Icon-Spalte (Grid), Zahlen mit erklaertem Nenner.
  assert.match(tasksCss, /\.tasks-list li\{display:grid;grid-template-columns:44px minmax\(0,1fr\)/);
  assert.match(tasksCss, /\.tasks-entry\{grid-column:2/);
  assert.match(tasksCss, /\.tasks-day-count-label\{display:none\}/);
  assert.match(tasksCss, /\.tasks-filters\{grid-template-columns:repeat\(2,minmax\(0,1fr\)\)\}/, 'Filter mobil zweispaltig, Aussenpflege ohne Ueberlauf');
  assert.match(tasksCss, /\.tasks-case-card header\{grid-template-columns:auto minmax\(0,1fr\) minmax\(0,auto\)\}/, 'Aktenfoto-Kreis plus Titel, Aktionen rechts');
  assert.match(tasksCss, /\.tasks-case-actions\{flex-wrap:wrap;max-width:9rem\}/, 'Einklappen weicht aus statt zu ueberlagern');
  assert.match(source, /tasks-day-count-label/);
  assert.match(source, /abhakbare Aufgaben erledigt/);
  assert.match(source, /von \{countedTasks\.length\} Aufgaben offen/);
  assert.match(readFileSync('src/App.tsx', 'utf8'),
    /openCaseQuick\(caseId, tab, 'open', 'tagesliste'\)/,
    'Rueckkehr aus der Akte bleibt Tagesliste');
  // Verlauf-Icons mittig zur Kartenhoehe, Linie ohne
  // Unterbrechung von Icon-Mitte zu Icon-Mitte.
  assert.match(tasksCss, /\.tasks-rail\{align-self:stretch;place-items:center;padding-top:0\}/,
    'Icon-Kreis mittig zur Kartenhoehe');
  assert.match(tasksCss, /\.tasks-list li::before\{top:0;bottom:-13px\}/,
    'Linie durch Kartenkante und Listenabstand weiter');
  assert.match(tasksCss, /\.tasks-list li:first-child::before\{top:50%\}/,
    'Linie beginnt an der Mitte des ersten Icons');
  assert.match(tasksCss, /\.tasks-list li:last-child::before\{display:block;bottom:50%\}/,
    'Linie endet an der Mitte des letzten Icons');
  assert.match(tasksCss, /\.tasks-list li:only-child::before\{display:none\}/,
    'Einzelne Karte ohne Linie');
  assert.match(tasksCss, /\.tasks-rail\{grid-row:1\/3\}/,
    'Mobil mittig ueber Eintrag- und Aktionszeile');
  // Termine sind keine Akten-Verlaufseintraege: keine
  // Verbindungslinie zwischen den Termin-Karten.
  assert.match(source, /tasks-list tasks-list--appointments/,
    'Terminliste eigens gekennzeichnet');
  assert.match(tasksCss, /\.tasks-list\.tasks-list--appointments li::before,\s*\.tasks-list\.tasks-list--appointments li:last-child::before\{display:none\}/,
    'Keine Verbindungslinie bei Terminen, auch nicht beim letzten (Spezifitaet gegen li:last-child)');
  console.log('tasks UI tests ok');
} finally {
  await server.close();
}
