import assert from 'node:assert';
import { readFileSync } from 'node:fs';
import {
  caseHistoryState, caseListNeighbors, caseReturnLabel, intakeHistoryState, intakeReturnLabel,
  parseCaseHistoryState, parseIntakeHistoryState, resolveCasePopState, resolveIntakePopState,
  scrollRestoreStep, scrollToSaveOnPopOpen, SCROLL_RESTORE_TIMEOUT_MS,
} from '../src/features/cases/case-navigation.js';

// Rückkehrziel bestimmt Beschriftung und Zielansicht (Issue #130).
assert.equal(caseReturnLabel('faelle'), 'Zurück zur Fallliste');
assert.equal(caseReturnLabel('tagesliste'), 'Zurück zur Tagesliste');

// History-State Roundtrip und Validierung gegen fremde States.
assert.deepEqual(
  parseCaseHistoryState(caseHistoryState(3, 7, 'tagesliste')),
  { tenantId: 3, caseId: 7, returnTo: 'tagesliste' });
assert.equal(parseCaseHistoryState(null), null);
assert.equal(parseCaseHistoryState({}), null);
assert.equal(parseCaseHistoryState({ hogcareCase: { tenantId: 3, caseId: 0, returnTo: 'faelle' } }), null);
assert.equal(parseCaseHistoryState({ hogcareCase: { tenantId: 3, caseId: 1.5, returnTo: 'faelle' } }), null);
assert.equal(parseCaseHistoryState({ hogcareCase: { tenantId: 3, caseId: 7, returnTo: 'labor' } }), null);
assert.equal(parseCaseHistoryState({ hogcareCase: { tenantId: 3, caseId: '7', returnTo: 'faelle' } }), null);
// Ohne oder mit ungültiger tenantId ist der State wertlos (Alt-States).
assert.equal(parseCaseHistoryState({ hogcareCase: { caseId: 7, returnTo: 'faelle' } }), null);
assert.equal(parseCaseHistoryState({ hogcareCase: { tenantId: 0, caseId: 7, returnTo: 'faelle' } }), null);
assert.equal(parseCaseHistoryState({ hogcareCase: { tenantId: '3', caseId: 7, returnTo: 'faelle' } }), null);

// Browser-Zurück schließt zum Ausgangskontext, Vorwärts öffnet erneut.
assert.deepEqual(
  resolveCasePopState(null, { tenantId: 3, caseId: 7, returnTo: 'tagesliste' }, 3),
  { action: 'close', returnTo: 'tagesliste' });
assert.deepEqual(
  resolveCasePopState(caseHistoryState(3, 7, 'faelle'), null, 3),
  { action: 'open', target: { tenantId: 3, caseId: 7, returnTo: 'faelle' } });
assert.deepEqual(resolveCasePopState(null, null, 3), { action: 'none' });
assert.deepEqual(resolveCasePopState({ fremd: true }, null, 3), { action: 'none' });
// Fremde tenantId (Vereinswechsel + Browser-Vorwärts) wird ignoriert,
// auch wenn gerade eine Akte offen ist oder noch kein Verein geladen ist.
assert.deepEqual(resolveCasePopState(caseHistoryState(9, 7, 'faelle'), null, 3), { action: 'none' });
assert.deepEqual(
  resolveCasePopState(caseHistoryState(9, 7, 'faelle'),
    { tenantId: 3, caseId: 5, returnTo: 'faelle' }, 3),
  { action: 'none' });
assert.deepEqual(resolveCasePopState(caseHistoryState(3, 7, 'faelle'), null, null), { action: 'none' });

// Vorwärts-Wiederöffnen sichert die Listen-Scrollposition fürs
// nächste Zurück; bei schon offener Akte bleibt die alte Sicherung.
assert.deepEqual(
  scrollToSaveOnPopOpen(null, { tenantId: 3, caseId: 7, returnTo: 'faelle' }, 640),
  { view: 'faelle', y: 640 });
assert.deepEqual(
  scrollToSaveOnPopOpen(null, { tenantId: 3, caseId: 7, returnTo: 'tagesliste' }, 0),
  { view: 'tagesliste', y: 0 });
assert.equal(
  scrollToSaveOnPopOpen({ tenantId: 3, caseId: 5, returnTo: 'faelle' },
    { tenantId: 3, caseId: 7, returnTo: 'faelle' }, 640),
  null);
assert.equal(scrollToSaveOnPopOpen(null, null, 640), null);

// Scroll-Wiederherstellung wartet auf Dokumenthöhe, max. ~3 s.
assert.equal(SCROLL_RESTORE_TIMEOUT_MS, 3000);
assert.equal(scrollRestoreStep(
  { savedY: 800, documentHeight: 2000, viewportHeight: 900, elapsedMs: 0 }), 'scroll');
assert.equal(scrollRestoreStep(
  { savedY: 800, documentHeight: 1000, viewportHeight: 900, elapsedMs: 100 }), 'wait');
assert.equal(scrollRestoreStep(
  { savedY: 800, documentHeight: 1000, viewportHeight: 900, elapsedMs: 3000 }), 'give-up');
assert.equal(scrollRestoreStep(
  { savedY: 0, documentHeight: 900, viewportHeight: 900, elapsedMs: 0 }), 'scroll');

// Verdrahtung: eigene Ansicht, Liste bleibt gemountet, Tagesliste
// kehrt zur Tagesliste zurück, kein Detail unter der Liste.
const app = readFileSync('src/App.tsx', 'utf8');
const cases = readFileSync('src/features/cases/CasesView.tsx', 'utf8');
assert.match(app, /'fallakte'/);
assert.match(app, /onOpenCase=\{caseId => openCase\(tenant\.id, caseId, 'tagesliste'\)\}/);
assert.match(app, /onOpenCase=\{caseId => openCase\(tenant\.id, caseId, 'faelle'\)\}/);
assert.match(app, /resolveCasePopState\(event\.state, caseTargetRef\.current, tenantIdRef\.current\)/);
assert.match(app, /activeView === 'faelle' \|\| activeView === 'fallakte'/);
assert.match(app, /window\.history\.pushState\(caseHistoryState/);
assert.match(app, /addEventListener\('popstate'/);
assert.match(cases, /if \(detailCaseId === null\) return/);
assert.match(cases, /caseReturnLabel\(returnTo\)/);
assert.doesNotMatch(cases, /linkedCaseId/);
// Fallaufnahme ist eine eigene Formularseite (#144): Formular bleibt
// gemountet (Entwurf erhalten), ist aber nur dort sichtbar; Liste und
// Akte bleiben darunter gemountet und werden nur ausgeblendet.
assert.match(app, /'fallaufnahme'/);
assert.match(app, /<div hidden=\{activeView !== 'fallaufnahme'\}>\s*<IntakeForm/);
assert.match(app, /<div hidden=\{activeView === 'fallaufnahme'\}><CasesView/);
assert.match(cases, /canCreate && <IconButton icon="plus" label="Neuen Fall aufnehmen" mode=\{buttonDisplayMode\} alwaysText onClick=\{onCreateCase\} \/>/);
assert.match(app, /onCreateCase=\{\(\) => openIntake\(tenant\.id, 'faelle'\)\}/);
assert.match(app, /openIntake\(tenant\.id, 'uebersicht'\)[^<]*>Neuen Fall aufnehmen<\/button>/);
assert.doesNotMatch(app, /setView\('faelle'\)\}>Fall aufnehmen<\/button>/);
assert.match(app, /visible=\{activeView === 'fallaufnahme'\}/);
assert.match(app, /returnReloadCounter=\{caseListReturnReload\}/);
assert.match(app, /onCreated=\{\(\) => setCaseListReturnReload\(value => value \+ 1\)\}/);
// Abbrechen in der Aufnahme ist IconButton (Button-Darstellung),
// Verhalten unveraendert: Entwurf verwerfen und zurueck.
assert.match(app, /icon="close" label="Abbrechen" mode=\{buttonDisplayMode\}[\s\S]*onClick=\{\(\) => \{ resetForm\(\); onBack\(\); \}\}/);
assert.match(app, /if \(!visible\) \{ setEditorTarget\(null\); if \(createdNumber\) resetForm\(\); \}/);
// Copilot #145: Akte über offener Aufnahme ersetzt den gepushten
// Aufnahme-Eintrag (replaceState) statt einen weiteren zu pushen,
// damit kein stale Intake-Eintrag unter der Akte zurückbleibt.
assert.match(app, /const intakeEntryUnderneath = intakePushedRef\.current[\s\S]*?hogcareFormSheet[\s\S]*?;[\s\S]*?if \(intakeEntryUnderneath\) \{\s*window\.history\.replaceState\(caseHistoryState/);
assert.match(app, /parseCaseHistoryState\(event\.state\)/);
assert.match(app, /parseIntakeHistoryState\(event\.state\)/);
assert.match(cases, /returnReloadCounter !== initialReturnReloadRef\.current/);
// History der Aufnahme: Roundtrip, fremder Verein, Zurück/Vorwärts.
assert.equal(intakeReturnLabel('faelle'), 'Zurück zur Fallliste');
assert.equal(intakeReturnLabel('uebersicht'), 'Zurück zur Übersicht');
assert.deepEqual(parseIntakeHistoryState(intakeHistoryState(3, 'faelle')),
  { tenantId: 3, returnTo: 'faelle' });
assert.equal(parseIntakeHistoryState({ hogcareIntake: { tenantId: 3, returnTo: 'labor' } }), null);
assert.deepEqual(resolveIntakePopState(null, { tenantId: 3, returnTo: 'uebersicht' }, 3),
  { action: 'close', returnTo: 'uebersicht' });
assert.deepEqual(resolveIntakePopState(intakeHistoryState(9, 'faelle'), null, 3),
  { action: 'none' });
assert.doesNotMatch(app, /activeView === 'faelle' && !labelLinkDenied && \(can\(tenant, 'cases\.create'\)/);
// Scroll-Abbruch bei Nutzer-Scrollen und Leeren bei Nav-Wechsel.
assert.match(app, /addEventListener\('wheel', onUserScroll/);
assert.match(app, /addEventListener\('touchmove', onUserScroll/);
assert.match(app, /leaveCaseViaNavigation\(\);\s*navigateToView\(item\.view\);\s*window\.scrollTo\(0, 0\);/);
// 1: popstate-Open sichert Scrollposition vor dem Öffnen.
assert.match(app, /scrollToSaveOnPopOpen\(\s*caseTargetRef\.current, result\.target, window\.scrollY\)/);
assert.match(app, /if \(savedScroll && viewRef\.current !== 'fallaufnahme'\) caseScrollRef\.current = savedScroll;/);
// 2: Etikett-Link verwandelt den eingehenden Hash-Eintrag vor dem
// Push in den Falllisten-Eintrag, damit Browser-Zurück das
// Fragment nicht wiederherstellt; den Tab des Deep-Links übergibt
// er explizit an openCase, das den kanonischen
// #tenant=…&case=…&tab=…-Hash pusht (#185, Reload-fest).
assert.match(app, /const tabHash = caseTabHashSuffix\(window\.location\.hash\);\s*window\.history\.replaceState\(null, '',\s*window\.location\.pathname \+ window\.location\.search\s*\+ mainViewHash\('', 'faelle'\)\);\s*openCase\(labelTarget\.tenantId, labelTarget\.caseId, 'faelle', tabHash\);/);
// 3: Hauptnavigation/Vereinswechsel konsumiert den gepushten
// History-Eintrag, damit Vorwärts die Akte nicht erneut öffnet.
assert.match(app, /const leaveCaseViaNavigation = useCallback\(\(\) => \{[\s\S]*?if \(casePushedRef\.current\) \{\s*window\.history\.replaceState\(null, '',/);
// +1: Einstellungsseite aus dem Kontomenü (#121) verlässt die Akte ebenso.
// +1: Session-401-Handler (#14) bereinigt die Akte vor der Anmeldung.
assert.equal((app.match(/leaveCaseViaNavigation\(\);/g) ?? []).length, 6);
// Liste lädt bei Rückkehr aus der Akte still neu.
assert.match(cases, /previousDetailRef\.current !== null && detailCaseId === null/);
assert.match(cases, /const silent = listReload > 0 \|\| returnReloadCounter !== initialReturnReloadRef\.current;/);
// Copilot R2: Abmelden bereinigt die Fallakten-Navigation.
assert.match(app, /const finishLogout = \(\) => \{[\s\S]*?leaveCaseViaNavigation\(\);[\s\S]*?setUser\(null\);/);
// Copilot R2: Tagesliste bleibt über den Aktenwechsel gemountet
// (nur ausgeblendet), Reload ohne sichtbaren Ladezustand.
assert.match(app, /activeView === 'fallakte' && caseTarget\?\.returnTo === 'tagesliste'[\s\S]*?<div hidden=\{activeView !== 'tagesliste'\}>[\s\S]*?<TaskList[\s\S]*?belowWeek=\{<AlertsOverview/);
const tasks = readFileSync('src/features/tasks/TaskList.tsx', 'utf8');
// Stiller Reload nur bei gleicher Auswahl; Tag-/Scope-Wechsel
// zeigt Ladezustand statt alter Zeilen (#239).
assert.match(tasks, /if \(loadedRequestRef\.current !== requestKey\) setLoading\(true\);/);
// Rückkehr aus der Akte erhöht den Reload-Zähler, obwohl TaskList
// gemountet bleibt; der Zähler löst den stillen Lade-Effect aus.
assert.match(app, /const \[taskListReturnReload, setTaskListReturnReload\] = useState\(0\);/);
assert.match(app, /const closeCaseTo = useCallback\(\(returnTo: CaseReturnView\) => \{\s*if \(returnTo === 'tagesliste'\) \{\s*setTaskListReturnReload\(value => value \+ 1\);\s*\}/);
assert.match(app, /<TaskList tenantId=\{tenant\.id\} roles=\{tenant\.roles\} csrfToken=\{csrfToken\}\s*onCsrfToken=\{setCsrfToken\}\s*returnReloadCounter=\{taskListReturnReload\}/);
assert.match(tasks, /returnReloadCounter: number;/);
assert.match(tasks, /\}, \[tenantId, scope, attempt, returnReloadCounter, selectedDate, caseId\]\);/);
// Copilot R2: stiller Listen-Reload beendet den Ladezustand.
assert.match(cases, /\.finally\(\(\) => \{ if \(listGeneration\.current === current\) setLoading\(false\); \}\);/);
assert.doesNotMatch(cases, /!cancelled && !silent/);
// Copilot: stiller Reload löscht eine veraltete Fehlermeldung der
// Initialanfrage, nur der Ladezustand bleibt an `silent` gekoppelt.
assert.match(cases, /setError\(''\);\s*if \(!silent\) setLoading\(true\);/);
// Vorherige/nächste Akte: aktuelle Listenreihenfolge, an den Enden
// kein Nachbar, Akte ausserhalb der Liste ohne geratene Nachbarn.
const neighborList = [{ id: 5 }, { id: 9 }, { id: 12 }];
assert.deepEqual(caseListNeighbors(neighborList, 9),
  { index: 1, previous: { id: 5 }, next: { id: 12 } });
assert.deepEqual(caseListNeighbors(neighborList, 5),
  { index: 0, previous: null, next: { id: 9 } });
assert.deepEqual(caseListNeighbors(neighborList, 12),
  { index: 2, previous: { id: 9 }, next: null });
assert.deepEqual(caseListNeighbors(neighborList, 7),
  { index: -1, previous: null, next: null });
assert.deepEqual(caseListNeighbors([], 5),
  { index: -1, previous: null, next: null });
// Copilot #182: Aus der Tagesliste geoeffnet darf die unabhaengige
// Fallliste nicht als Tageslistenreihenfolge dienen. Auch eine Akte
// in der Mitte der Fallliste bekommt dann keine Nachbarn, sodass
// beide Pfeile deaktiviert bleiben (inkl. kein Nachladen der
// naechsten Falllistenseite, weil index -1 ist).
assert.deepEqual(caseListNeighbors(neighborList, 9, 'tagesliste'),
  { index: -1, previous: null, next: null });
assert.deepEqual(caseListNeighbors(neighborList, 9, 'faelle'),
  { index: 1, previous: { id: 5 }, next: { id: 12 } });
// Verdrahtung: Nachbar-Navigation ersetzt den History-Eintrag und
// behält Rückkehrziel/Listenposition; Buttons an den Enden deaktiviert.
assert.match(app, /const navigateCase = useCallback\(\(caseId: number\) => \{[\s\S]*?window\.history\.replaceState\(\s*caseHistoryState\(current\.tenantId, caseId, current\.returnTo\)/);
assert.doesNotMatch(app, /const navigateCase = useCallback[\s\S]{0,700}?caseScrollRef\.current =/);
assert.match(app, /onNavigateCase=\{navigateCase\}/);
assert.match(cases, /caseListNeighbors\(cases, detailCaseId, returnTo\)/);
assert.match(cases, /Vorherige Akte aus der Tagesliste nicht verfügbar/);
assert.match(cases, /Nächste Akte aus der Tagesliste nicht verfügbar/);
assert.match(cases, /icon="previous"[\s\S]*?disabled=\{!neighbors\.previous\}/);
assert.match(cases, /icon="next"[\s\S]*?disabled=\{\(!neighbors\.next && !canLoadNextCase\) \|\| loadingMore\}/);
assert.match(cases, /Vorherige Akte \$\{neighbors\.previous\.caseNumber\} öffnen/);
assert.match(cases, /Nächste Akte \$\{neighbors\.next\.caseNumber\} öffnen/);
// Sichtbar nur „Vorherige/Nächste Akte“, Fallnummer nur im aria-label.
assert.match(cases, /icon="previous" visibleLabel="Vorherige Akte"/);
assert.match(cases, /icon="next" visibleLabel="Nächste Akte"/);
console.log('case navigation tests ok');

// CI erneut
