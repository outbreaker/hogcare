import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
  CASE_TABS, CASE_TAB_KEYS, DEFAULT_CASE_TAB,
  caseHash, caseTabHash, caseTabHashSuffix, deepLinkCaseTabHashSuffix,
  nextCaseTabKey, parseCaseTab,
} from '../src/features/cases/case-navigation.js';

// Sieben Tabs in fester Reihenfolge, Pflege/Aufgaben weit vorne,
// ohne Chips/Badges (Issue #185).
assert.deepEqual(CASE_TABS, [
  { key: 'uebersicht', label: 'Übersicht' },
  { key: 'pflege', label: 'Pflege' },
  { key: 'aufgaben', label: 'Aufgaben' },
  { key: 'stammdaten', label: 'Stammdaten' },
  { key: 'medikation', label: 'Medikation' },
  { key: 'behandlung', label: 'Behandlung' },
  { key: 'anhaenge', label: 'Anhänge' },
]);
assert.equal(DEFAULT_CASE_TAB, 'uebersicht');

// Deep-Link: gültiger Tab aus dem Hash, ungültig/fehlend -> Übersicht.
assert.equal(parseCaseTab('#tab=medikation'), 'medikation');
assert.equal(parseCaseTab('#tenant=1&case=2&tab=behandlung'), 'behandlung');
assert.equal(parseCaseTab('#tab=unbekannt'), 'uebersicht');
assert.equal(parseCaseTab('#tab='), 'uebersicht');
assert.equal(parseCaseTab(''), 'uebersicht');
assert.equal(parseCaseTab(null), 'uebersicht');
assert.equal(parseCaseTab('#tenant=1&case=2'), 'uebersicht');

// Tabwechsel erhält vorhandene Hash-Parameter, ersetzt nur tab.
assert.equal(caseTabHash('#tenant=1&case=2', 'stammdaten'),
  '#tenant=1&case=2&tab=stammdaten');
assert.equal(caseTabHash('#tab=medikation&x=1', 'behandlung'),
  '#tab=behandlung&x=1');
assert.equal(caseTabHash('', 'unbekannt'), '#tab=uebersicht');
// Kanonischer Fallakten-Hash: Verein, Akte und Tab stehen immer
// in der URL, damit ein Reload dieselbe Akte im selben Tab
// öffnet (Anhänge eingeschlossen); ungültiger Tab -> Übersicht.
assert.equal(caseHash(1, 2, 'anhaenge'), '#tenant=1&case=2&tab=anhaenge');
assert.equal(caseHash(1, 2, 'uebersicht'), '#tenant=1&case=2&tab=uebersicht');
assert.equal(caseHash(3, 4, 'unbekannt'), '#tenant=3&case=4&tab=uebersicht');
assert.equal(caseHash(3, 4, ''), '#tenant=3&case=4&tab=uebersicht');
// Tab-Übergabeform des Deep-Link-Flows: nur der gültige Tab.
assert.equal(caseTabHashSuffix('#tenant=1&case=2&tab=medikation'), '#tab=medikation');
assert.equal(caseTabHashSuffix('#tenant=1&case=2'), '');
assert.equal(caseTabHashSuffix('#tab=unbekannt'), '');
// Öffnen: Tab nur aus Deep-Link auf genau diese Akte behalten;
// veralteter #tab aus der Liste wird nicht geerbt (Nachbar behält
// über caseTabHashSuffix, s. u.).
assert.equal(deepLinkCaseTabHashSuffix('#tenant=1&case=2&tab=medikation', 1, 2),
  '#tab=medikation');
assert.equal(deepLinkCaseTabHashSuffix('#tab=medikation', 1, 2), '');
assert.equal(deepLinkCaseTabHashSuffix('#tenant=1&case=3&tab=medikation', 1, 2), '');
assert.equal(deepLinkCaseTabHashSuffix('#tenant=9&case=2&tab=medikation', 1, 2), '');
assert.equal(deepLinkCaseTabHashSuffix('#tenant=1&case=2&tab=unbekannt', 1, 2), '');
assert.equal(deepLinkCaseTabHashSuffix('#tenant=1&case=2', 1, 2), '');

// Tastatur: Pfeile mit Umlauf, Home/End, andere Tasten ohne Eingriff.
assert.equal(nextCaseTabKey('uebersicht', 'ArrowRight'), 'pflege');
assert.equal(nextCaseTabKey('pflege', 'ArrowRight'), 'aufgaben');
assert.equal(nextCaseTabKey('aufgaben', 'ArrowRight'), 'stammdaten');
assert.equal(parseCaseTab('#tab=aufgaben'), 'aufgaben');
// Ohne Aufgaben-Tab (reines Labor) ueberspringt die Tastatur ihn.
const withoutTasks = CASE_TAB_KEYS.filter(key => key !== 'aufgaben');
assert.equal(nextCaseTabKey('pflege', 'ArrowRight', withoutTasks), 'stammdaten');
assert.equal(nextCaseTabKey('stammdaten', 'ArrowLeft', withoutTasks), 'pflege');
assert.equal(parseCaseTab('#tab=pflege'), 'pflege');
assert.equal(nextCaseTabKey('behandlung', 'ArrowRight'), 'anhaenge');
assert.equal(nextCaseTabKey('uebersicht', 'ArrowLeft'), 'anhaenge');
assert.equal(nextCaseTabKey('medikation', 'ArrowDown'), 'behandlung');
assert.equal(nextCaseTabKey('medikation', 'ArrowUp'), 'stammdaten');
assert.equal(nextCaseTabKey('medikation', 'Home'), 'uebersicht');
assert.equal(nextCaseTabKey('medikation', 'End'), 'anhaenge');
assert.equal(nextCaseTabKey('medikation', 'Enter'), null);
assert.equal(nextCaseTabKey('medikation', 'Tab'), null);
for (const key of CASE_TAB_KEYS) {
  assert.ok(CASE_TAB_KEYS.includes(nextCaseTabKey(key, 'ArrowRight')));
}

const view = readFileSync('src/features/cases/CasesView.tsx', 'utf8');
const app = readFileSync('src/App.tsx', 'utf8');
const css = readFileSync('src/features/cases/cases.css', 'utf8');

// Echte Tablist mit roving tabindex und verknüpften Panels.
assert.match(view, /role="tablist" aria-label="Bereiche der Fallakte"/);
assert.match(view, /role="tab"\n\s+id=\{`fall-tab-\$\{tab\.key\}`\} aria-selected=\{activeTab === tab\.key\}/);
assert.match(view, /aria-controls=\{`fall-panel-\$\{tab\.key\}`\}/);
assert.match(view, /tabIndex=\{activeTab === tab\.key \? 0 : -1\}/);
assert.match(view, /nextCaseTabKey\(tab\.key, event\.key, visibleCaseTabKeys\)/);
assert.match(view, /document\.getElementById\(`fall-tab-\$\{next\}`\)\?\.focus\(\)/);
for (const key of CASE_TAB_KEYS) {
  assert.match(view, new RegExp(`role="tabpanel" id="fall-panel-${key}"`));
  assert.match(view, new RegExp(`aria-labelledby="fall-tab-${key}"`));
  // Alle Panels gemountet, nur hidden (Entwürfe/Kontext bleiben).
  assert.match(view, new RegExp(`hidden=\\{activeTab !== '${key}'\\}`));
}
assert.doesNotMatch(view, /cases-(chips|badge)/, 'keine Chips/Badges an den Tabs');
assert.doesNotMatch(css, /cases-(chips|badge)/);

// Kartenkopf/Phasenleiste/Schnellaktionen bleiben über den Tabs.
assert.ok(view.indexOf('cases-file-head') < view.indexOf('role="tablist"'));
assert.ok(view.indexOf('cases-quick-actions') < view.indexOf('role="tablist"'));
// Keine sichtbare „Fallakte <Nummer>“ unter Vor/Zurück (doppelt
// zum Kartenkopf); Überschrift bleibt sr-only für Fokus/SR.
assert.match(view, /<h2 ref=\{detailHeadingRef\} tabIndex=\{-1\} className="sr-only">Fallakte/);

// Verteilung der Abschnitte auf die Panels.
const panel = (key) => {
  const start = view.indexOf(`id="fall-panel-${key}"`);
  const next = view.indexOf('role="tabpanel"', start + 1);
  return view.slice(start, next < 0 ? view.indexOf('</section>', start) : next);
};
// Status/Phase/Verantwortlich/Platz/Gewicht stehen im Kartenkopf
// (#162, keine ovalen Chips) und werden in der Übersicht nicht
// dupliziert; Station/Aufnahme stehen im Kopftitel.
assert.doesNotMatch(panel('uebersicht'), /cases-overview-summary/);
assert.match(view, /<dl className="cases-detail cases-file-meta"/);
for (const label of ['Status', 'Phase', 'Verantwortlich', 'Platz', 'Gewicht']) {
  assert.match(view, new RegExp(`<dt>${label}</dt>`));
}
const metaStart = view.indexOf('cases-file-meta');
const meta = view.slice(metaStart, view.indexOf('</dl>', metaStart));
assert.doesNotMatch(meta,
  /detail\.(intakeReason|condition|notes|finder)|<dt>(Fallnummer|Aufnahmegrund|Zustand|Notizen)<\/dt>/);
assert.match(meta, /'Nicht zugewiesen'/);
assert.match(meta, /'Kein Platz'/);
assert.match(css, /\.cases-file-meta\{[^}]*overflow-wrap:normal\}/);
// Lange ungetrennte Werte (Namen/Plätze/Stationen) müssen
// umbrechen können, statt den Kartenkopf zu sprengen.
assert.match(css, /\.cases-file-meta>\*\{min-width:0\}/);
assert.match(css, /\.cases-file-meta dd\{overflow-wrap:anywhere\}/);
assert.doesNotMatch(css, /\.cases-file-meta dd\{[^}]*overflow-wrap:normal\}/);
assert.doesNotMatch(css, /cases-overview-summary/);
assert.match(panel('uebersicht'), /renderHistory\(detail\.id, detail\.status === 'abgeschlossen', 'uebersicht',/);
// Boxenetikett nur über die Schnellaktion im Kartenkopf (#185):
// kein zweiter Button unten in der Übersicht, Felder/Vorschau
// stehen erst im Druckvorschau-Overlay (FormSheet).
assert.doesNotMatch(panel('uebersicht'), /cases-label-launch|id="fall-etikett"/);
assert.doesNotMatch(panel('uebersicht'),
  /<IconButton icon="label" label="Boxenetikett"/);
assert.doesNotMatch(css, /cases-label-launch/);
assert.match(view,
  /etikett: \{ label: 'Boxenetikett', icon: 'label',\s*\n\s*run: \(\) => goToTabSection\('uebersicht', \(\) =>\s*\n\s*setLabelOpen\(true\)\) \}/,
  'Schnellaktion oben öffnet das Overlay');
assert.match(panel('uebersicht'),
  /\{labelOpen && <FormSheet open title="Boxenetikett – Druckvorschau"/);
assert.match(panel('uebersicht'), /dirty=\{labelSnapshot[\s\S]*?buttonDisplayMode=\{buttonDisplayMode\}\s*onClose=\{\(\) => setLabelOpen\(false\)\}/);
assert.match(view, /const \[labelOpen, setLabelOpen\] = useState\(false\);/);
assert.match(view, /setLabelOpen\(false\);\s*\n\s*setPendingLabelCaseId\(current => current === detailCaseId \? current : null\);\s*\n\s*\}, \[tenant\.id, detailCaseId\]\);/,
  'Overlay schließt bei Fallwechsel');
assert.doesNotMatch(panel('uebersicht'), /MedicationSection|ClinicalSection|AssignmentSection/);
assert.match(panel('stammdaten'), /<AssignmentSection/);
assert.match(panel('stammdaten'), /<CaseMasterDataSection/);
assert.match(panel('medikation'), /<MedicationSection/);
assert.doesNotMatch(panel('medikation'), /ClinicalSection|AssignmentSection/);
assert.match(panel('behandlung'), /<ClinicalSection/);
assert.match(panel('anhaenge'), /renderAttachments/);
// Pflege-Einträge nicht doppelt in Behandlung (#207): kein
// Verlauf/Plan und kein Pflege-Hinweis dort.
assert.doesNotMatch(panel('behandlung'), /id="fall-verlauf"|renderHistory/);
assert.doesNotMatch(panel('behandlung'), /cases-care-link|Pflege-Tab öffnen/);
assert.doesNotMatch(css, /cases-care-link/);
// Pflege-Tab: Aktionsleiste direkt unter der Tab-Leiste vor dem
// Inhalt, dann Plan/Kurve/Verlauf über renderHistory.
assert.match(panel('pflege'), /cases-care-actions" aria-label="Pflege erfassen"/);
assert.ok(panel('pflege').indexOf('cases-care-actions')
  < panel('pflege').indexOf('id="fall-verlauf"'), 'Aktionsleiste vor Inhalt');
assert.match(panel('pflege'), /renderHistory\(detail\.id, detail\.status === 'abgeschlossen', 'pflege',/);
assert.match(view, /careEntryActions\(roles, detail\.status\)/);
assert.match(view, /visibleLabel=\{CARE_ACTION_CONFIG\[type\]\.label\}/);
assert.match(view, /mode=\{buttonDisplayMode\} className="ghost"\s*\n\s*onClick=\{\(\) => requestHistoryQuickAction\(/);
// Rechte der Aktionsleiste werden ausführbar in
// tests/history-ui.mjs geprüft (Rollenmatrix inkl. Mehrfachrollen,
// Labor und abgeschlossen), nicht nur per Regex.
for (const icon of ['observation', 'urine', 'feces']) {
  assert.match(readFileSync('src/IconButton.tsx', 'utf8'),
    new RegExp(`${icon}: <`));
}
// Sticky, mobil eine scrollbare Zeile, Touch-Ziele >= 44px.
assert.match(css, /\.cases-care-actions\{position:sticky;top:0;[^}]*overflow-x:auto/);
assert.match(css, /\.cases-tabpanel--pflege\{display:flex;flex-direction:column\}/,
  'Flex statt Grid, sonst hat sticky keinen Laufweg');
assert.doesNotMatch(css, /preview retry/);
assert.match(css, /\.cases-care-actions button\{[^}]*min-height:44px/);
assert.match(css, /\.cases-care-actions button\{[^}]*white-space:nowrap/);
// renderHistory-Teile in App: Übersicht = CaseAlerts, Pflege =
// FeedingPlan + Gewichtskurve + HistoryView.
assert.match(app, /renderHistory=\{\(caseId, closed, part, intakeWeight\) => part === 'uebersicht'/);
assert.match(app, /<CaseAlerts key=\{`alerts-\$\{tenant\.id\}-\$\{caseId\}`\}/);
assert.ok(app.indexOf('<FeedingPlan') < app.indexOf('<WeightCurveOverview')
  && app.indexOf('<WeightCurveOverview') < app.indexOf('<HistoryView'),
  'Pflege: Plan vor Kurve vor Verlauf');
const history = readFileSync('src/features/history/HistoryView.tsx', 'utf8');
assert.match(history, /export function WeightCurveOverview/);
assert.match(history, /addEventListener\(HISTORY_CHANGED_EVENT, onChanged\)/);
assert.match(history, /notifyHistoryChanged\(tenantId, caseId\);/);
// Kurve nicht doppelt: HistoryView selbst rendert sie nicht.
const historyViewPart = history.slice(history.indexOf('export default function HistoryView'));
assert.doesNotMatch(historyViewPart, /<WeightChart|Gewichtskurve/);
assert.match(app, /<HistoryView key=\{`\$\{tenant\.id\}-\$\{caseId\}`\}/);
assert.match(app, /<FeedingPlan key=\{`feeding-\$\{tenant\.id\}-\$\{caseId\}`\}/);

// Deep-Link-Verdrahtung: Öffnen liest Hash, Tabwechsel per
// replaceState mit erhaltenem History-State, Nachbar behält Tab.
assert.match(view, /const parsedTab = parseCaseTab\(window\.location\.hash\);/);
// Aufgaben-Tab lazy: erst beim ersten Oeffnen laden, danach
// gemountet; ungeoeffnet kein Tageslisten-Fetch/Intervall.
assert.match(view, /caseTasksVisitedFor/);
assert.match(view, /activeTab === 'aufgaben' \|\| caseTasksVisitedFor === detail\.id/);
assert.match(view, /window\.history\.replaceState\(window\.history\.state, '',/);
assert.doesNotMatch(view, /history\.pushState/, 'Tabwechsel stapelt keine History');
assert.match(view, /addEventListener\('hashchange', onHashChange\)/);
// Hash-Tabwechsel bei offenem FormSheet ignorieren und Hash auf
// den aktiven Tab zurücksetzen (kein unsichtbares Overlay).
assert.match(view, /if \(formSheetOpen\(\)\) \{[\s\S]*?caseHash\(tenant\.id, detailCaseId, activeTabRef\.current\)[\s\S]*?return;/);
// Tabwechsel/Normalisierung schreiben den kanonischen Hash mit
// Verein und Akte, nie nur #tab=… (Reload bliebe sonst ohne Akte).
assert.equal((view.match(/caseHash\(tenant\.id, detailCaseId,/g) ?? []).length, 3);
assert.doesNotMatch(view, /caseTabHash\(/);
// Auch Klick/Tastatur/Schnellaktion dürfen bei offenem FormSheet
// nicht wechseln: activateTab bricht vor jeder Änderung ab und
// meldet den Block, Schnellaktion und Fokuswechsel unterbleiben.
assert.match(view, /const activateTab = \(tab: CaseTabKey, scrollTab = true\) => \{[\s\S]*?if \(formSheetOpen\(\)\) return false;\s*setEntryMenuOpen\(false\);[\s\S]*?setActiveTab\(tab\);[\s\S]*?return true;\s*\n\s*\};/);
assert.match(view, /if \(!activateTab\(tab, false\)\) return;\s*\n\s*window\.requestAnimationFrame\(run\);/);
assert.match(view, /if \(activateTab\(next\)\) \{\s*\n\s*document\.getElementById\(`fall-tab-\$\{next\}`\)\?\.focus\(\);/);
// Navigation bei offenem FormSheet blockiert (Copilot #200):
// Zurück (oben+unten), Vorherige/Nächste inkl. Nachladen, sowie
// in App Akte öffnen/wechseln/schließen, Haupt-/Mobilnavigation,
// Vereinswechsel und Einstellungen. Overlay blockiert nur Maus.
assert.match(view, /const formSheetOpen = \(\) => document\.querySelector\(\s*'\.form-sheet, \.cases-contact-overlay'\) !== null;/);
assert.match(view, /const closeCase = \(\) => \{ if \(!formSheetOpen\(\)\) onCloseCase\(\); \};/);
assert.equal((view.match(/onClick=\{closeCase\}/g) ?? []).length, 2);
assert.doesNotMatch(view, /onClick=\{onCloseCase\}/);
assert.match(view, /async function openNextCase\(\) \{\s*\n\s*if \(formSheetOpen\(\)\) return;/);
assert.match(view, /const merged = await loadMoreCases\(\);[\s\S]*?if \(formSheetOpen\(\)\) return;[\s\S]*?onNavigateCase\(target\.id\)/);
assert.match(view, /if \(!formSheetOpen\(\) && neighbors\.previous\)/);
assert.match(app, /const formSheetOpen = \(\) => document\.querySelector\('\.form-sheet'\) !== null;/);
assert.match(app, /const openCase = useCallback\(\(caseTenantId: number, caseId: number,[\s\S]*?if \(formSheetOpen\(\) && !options\?\.replaceFormSheet\) return;\s*\n\s*if \(viewRef\.current !== 'fallaufnahme'\)/);
assert.match(app, /const navigateCase = useCallback\(\(caseId: number\) => \{\s*\n\s*if \(formSheetOpen\(\)\) return;/);
assert.match(app, /const closeCase = useCallback\(\(\) => \{\s*\n\s*if \(formSheetOpen\(\)\) return;/);
// Hauptmenü, Vereinswechsel (Wert zurücksetzen), Einstellungen,
// Mobilnavigation: Guard vor jeder Zustandsänderung.
assert.equal((app.match(/if \(formSheetOpen\(\)\) return;/g) ?? []).length, 5);
assert.match(app, /if \(formSheetOpen\(\)\) \{ e\.target\.value = String\(tenant\.id\); return; \}/);
// Aktiven Tab mobil sichtbar machen (Aktivierung/Deep-Link),
// Schnellaktionen scrollen stattdessen zum Abschnitt.
assert.match(view, /button\.scrollIntoView\(\{ block: 'nearest', inline: 'nearest' \}\)/);
assert.match(view, /pendingTabScrollRef\.current = tab !== DEFAULT_CASE_TAB;/);
assert.match(view, /const goToTabSection = \(tab: CaseTabKey, run: \(\) => void\) => \{/);
// Keine Live-Region um Tabs/Panels; Panels ohne tabIndex (alle
// enthalten fokussierbare Inhalte), Ladezustand als status.
assert.doesNotMatch(view, /cases-label-section" aria-live/);
assert.doesNotMatch(view, /role="tabpanel"[^>]*tabIndex/);
assert.match(view, /<p role="status">Fallakte wird geprüft …<\/p>/);
// Öffnen erbt keinen veralteten Tab; Etikett-Deep-Link übergibt
// ihn explizit, Nachbar-Akte behält ihn. Geschrieben wird immer
// der kanonische Hash mit tenant/case/tab (Reload-fest).
assert.match(app, /deepLinkTabHash\s*\n\s*\?\? deepLinkCaseTabHashSuffix\(window\.location\.hash, caseTenantId, caseId\)/);
assert.match(app, /const hash = caseHash\(caseTenantId, caseId, parseCaseTab\(tabSuffix\)\);/);
assert.match(app, /const tabHash = caseTabHashSuffix\(window\.location\.hash\);[\s\S]*?openCase\(labelTarget\.tenantId, labelTarget\.caseId, 'faelle', tabHash\)/);
assert.match(app, /const navigateCase = useCallback\(\(caseId: number\) => \{[\s\S]*?caseHash\(current\.tenantId, caseId,\s*\n\s*parseCaseTab\(window\.location\.hash\)\)/);
// Reload des eigenen Eintrags stellt die Akte ohne Extra-Push
// wieder her; Vorwärts in die offene Akte löst den Deep-Link-
// Flow nicht erneut aus (kein doppelter History-Eintrag).
assert.match(app, /const ownEntry = parseCaseHistoryState\(window\.history\.state\);[\s\S]*?setCaseTarget\(ownEntry\);[\s\S]*?casePushedRef\.current = true;/);
assert.match(app, /const isOpenCaseLink = link !== null[\s\S]*?setLabelTarget\(isOpenCaseLink \? null : link\);/);

// Menüband-Aktionen wechseln in den Ziel-Tab, Druck bleibt.
// Gewicht/Fütterung nur über „Neuer Eintrag“ (kein Duplikat).
assert.match(view, /goToTabSection\('pflege', \(\) =>\s*\n\s*requestHistoryQuickAction\(tenant\.id, detail\.id, type,/);
assert.doesNotMatch(view, /gewicht: \{ label: 'Gewicht erfassen'/);
assert.match(view, /goToTabSection\('medikation', \(\) =>\s*\n\s*scrollToCaseSection\('fall-medikation'\)\)/);
assert.match(view, /goToTabSection\('uebersicht', \(\) =>\s*\n\s*setLabelOpen\(true\)\)/,
  'Schnellaktion öffnet Etikett-Overlay statt zu scrollen');
assert.match(view, /druck: \{ label: 'Fallakte drucken', icon: 'print',\s*\n\s*run: \(\) => printWithMode\('cases-printing-file'\) \}/);

// Mobil horizontal scrollbar, Touch-Ziele >= 44px, hidden greift.
assert.match(css, /\.cases-tabs\{display:flex;[^}]*overflow-x:auto/);
assert.match(css, /\.cases-tabs button\{[^}]*min-height:44px/);
assert.match(css, /\.cases-tabs button\{[^}]*min-width:44px/);
assert.match(css, /\.cases-tabs button\{[^}]*white-space:nowrap/);
assert.match(css, /\.cases-tabpanel\[hidden\]\{display:none\}/);

// Druck: alle Panels sichtbar, Tab-Leiste aus; Etiketten-Modus
// zeigt nur die Etiketten aus dem Overlay im Übersicht-Panel.
assert.match(css, /body:not\(\.cases-printing-labels\) \.cases-tabs\{display:none!important\}/);
assert.match(css, /body:not\(\.cases-printing-labels\) \.cases-tabpanel\[hidden\]\{display:grid!important\}/);
assert.match(css, /body\.cases-printing-labels \.cases-label-section>\*:not\(\.cases-tabpanel--uebersicht\)\{display:none!important\}/);
assert.match(css, /body\.cases-printing-labels \.cases-tabpanel--uebersicht\{display:block!important\}/);
assert.match(css, /body\.cases-printing-labels \.cases-tabpanel--uebersicht>\*:not\(\.form-sheet-overlay\)\{display:none!important\}/);
assert.match(css, /body\.cases-printing-labels \.form-sheet-overlay\{display:block!important;position:static/);
assert.match(css, /body\.cases-printing-labels \.form-sheet-head,body\.cases-printing-labels \.form-sheet-discard\{display:none!important\}/);
assert.match(css, /body\.cases-printing-labels \.cases-label-block>\*:not\(\.cases-label-preview\)\{display:none!important\}/);

// Labor: keine neue Daten-/Rechte-Logik in der Tab-Schicht,
// Finder-Daten weiter nur serverseitig (kein .finder im View).
assert.doesNotMatch(view, /\.finder\b/);
console.log('case tabs ui tests ok');
