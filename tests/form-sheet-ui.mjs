import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { formSheetMarker, isOwnFormSheetEntry, isDeadFormSheetEntry } from '../src/form-sheet-history.js';
import {
  caseHistoryState, intakeHistoryState,
  isCurrentCaseHistoryEntry, isCurrentIntakeHistoryEntry,
} from '../src/features/cases/case-navigation.js';
const sheet = readFileSync('src/FormSheet.tsx', 'utf8');
const css = readFileSync('src/form-sheet.css', 'utf8');
const history = readFileSync('src/features/history/HistoryView.tsx', 'utf8');
const clinical = readFileSync('src/features/cases/ClinicalCases.tsx', 'utf8');
const inventory = readFileSync('docs/formular-inventar.md', 'utf8');
// Overlay PC/Tablet, eigene Seite Smartphone
assert.match(css, /\.form-sheet-overlay\{position:fixed/);
assert.match(css, /@media \(max-width:640px\)[\s\S]*height:100dvh/);
assert.match(css, /\.form-sheet-actions\{position:sticky/);
// Formulare im Sheet volle Breite, kein 420px-Kasten mit weißem Rand;
// zugleich nie breiter als das Sheet (Mobil-Ueberlauf PR #268).
assert.match(css, /\.form-sheet-body form\{[^}]*max-width:100%;min-width:0/);
assert.match(css, /min-height:48px/);
// Fokus, Escape, Rückfrage bei Entwurf, Browser-Zurück
assert.match(sheet, /aria-modal="true"/);
assert.match(sheet, /event\.key === 'Escape'/);
assert.match(sheet, /Ungespeicherte Eingaben|ungespeicherte Eingaben/);
assert.match(sheet, /Weiter bearbeiten/);
assert.match(sheet, /Entwurf verwerfen/);
assert.match(sheet, /pushState/);
assert.match(sheet, /popstate/);
assert.match(sheet, /previouslyFocused\?\.focus\(\)/);
// History-Eigentum: back() nur bei eigenem Marker (Copilot #190)
assert.equal(formSheetMarker({ hogcareFormSheet: 'a' }), 'a');
assert.equal(formSheetMarker({ hogcareFormSheet: '' }), null);
assert.equal(formSheetMarker(null), null);
assert.equal(isOwnFormSheetEntry({ hogcareFormSheet: 'a' }, 'a'), true);
assert.equal(isOwnFormSheetEntry({ hogcareFormSheet: 'b' }, 'a'), false);
assert.equal(isOwnFormSheetEntry(null, 'a'), false);
assert.equal(isOwnFormSheetEntry({ hogcareFormSheet: 'a' }, null), false);
assert.equal(isDeadFormSheetEntry({ hogcareFormSheet: 'a' }, false), true);
assert.equal(isDeadFormSheetEntry({ hogcareFormSheet: 'a' }, true), false);
assert.equal(isDeadFormSheetEntry({}, false), false);
assert.equal(isDeadFormSheetEntry(null, false), false);
// Parent-Navigation: back() nur bei eigenem Eintrag ohne Overlay oben
const caseTarget = { tenantId: 3, caseId: 7, returnTo: 'faelle' };
assert.equal(isCurrentCaseHistoryEntry(caseHistoryState(3, 7, 'faelle'), caseTarget), true);
assert.equal(isCurrentCaseHistoryEntry(
  { ...caseHistoryState(3, 7, 'faelle'), hogcareFormSheet: 'a' }, caseTarget), false);
assert.equal(isCurrentCaseHistoryEntry(caseHistoryState(3, 8, 'faelle'), caseTarget), false);
assert.equal(isCurrentCaseHistoryEntry(null, caseTarget), false);
const intakeTarget = { tenantId: 3, returnTo: 'uebersicht' };
assert.equal(isCurrentIntakeHistoryEntry(intakeHistoryState(3, 'uebersicht'), intakeTarget), true);
assert.equal(isCurrentIntakeHistoryEntry(
  { ...intakeHistoryState(3, 'uebersicht'), hogcareFormSheet: 'a' }, intakeTarget), false);
// StrictMode: Cleanup konsumiert verzögert, Remount bricht ab und
// verwendet den eigenen Eintrag wieder statt back()+erneutem Push.
assert.match(sheet, /consumeTimerRef\.current = window\.setTimeout/);
assert.match(sheet, /window\.clearTimeout\(consumeTimerRef\.current\)/);
assert.match(sheet, /isOwnFormSheetEntry\(window\.history\.state, markerRef\.current\)/);
assert.match(sheet, /isOwnFormSheetEntry\(window\.history\.state, marker\)/);
const app = readFileSync('src/App.tsx', 'utf8');
assert.match(app, /isCurrentCaseHistoryEntry\(window\.history\.state, caseTargetRef\.current\)/);
assert.match(app, /isCurrentIntakeHistoryEntry\(window\.history\.state, intakeTargetRef\.current\)/);
// Verlauf + Klinik umgestellt, Fehler im Formular
assert.match(history, /<FormSheet open/);
assert.match(history, /formError/);
assert.match(history, /dirty=\{JSON\.stringify\(draft\)/);
assert.match(clinical, /<FormSheet open/);
assert.match(clinical, />Neuer Eintrag<\/button>/);
assert.match(clinical, /formError/);
assert.doesNotMatch(clinical, /\{canWrite \? <form/);
// Inventar vollständig
for (const term of ['Verlauf', 'Klinik', 'Medikation', 'Fütterungsplan', 'Zuweisung',
  'Stammdaten', 'Labor', 'Teams', 'Schichten', 'Branding', 'Retention', 'Folgescheiben']) {
  assert.ok(inventory.includes(term), `Inventar fehlt: ${term}`);
}
console.log('form sheet ui tests ok');

assert.match(app, /isDeadFormSheetEntry\(event\.state, false\)/);

// Dirty-Unmount (Copilot #190): Reload/Tab-Schließen fragt zurück,
// Overlay deckt Navigation ab (z-index ueber Bottom-Nav/Dropdown).
assert.match(sheet, /addEventListener\('beforeunload', onBeforeUnload\)/);
assert.match(sheet, /removeEventListener\('beforeunload', onBeforeUnload\)/);
assert.match(sheet, /if \(!open \|\| !dirty\) return;/);
assert.match(sheet, /event\.preventDefault\(\);\s*event\.returnValue = '';/);
assert.match(css, /\.form-sheet-overlay\{position:fixed;inset:0;top:0;left:0;width:100dvw;height:100dvh;z-index:80/);

// Verwerfen darf laufendes Speichern nicht ueberholen (Copilot #190):
// closeNow prueft busy, Verwerfen-Button ist waehrend busy deaktiviert.
assert.match(sheet, /if \(closingRef\.current \|\| stateRef\.current\.busy\) return;/);
assert.match(sheet, /disabled=\{busy\} onClick=\{closeNow\}/);

// Abbrechen-Rueckfrage als eigenes Popup (#206): Overlay ueber dem
// Formular statt Banner darin, mobil Bottom-Sheet, Buttons
// rechtsbuendig, Verwerfen destruktiv abgesetzt, Weiter bearbeiten
// als Fokus-Default, Escape/Tab nur im Popup, Fokus-Rueckgabe.
assert.match(sheet, /form-sheet-discard-overlay/);
assert.match(sheet, /role="alertdialog"\s*\n?\s*aria-modal="true"/);
assert.ok(sheet.indexOf('form-sheet-discard-overlay') > sheet.indexOf('form-sheet-body'),
  'Popup muss nach dem Formular gerendert werden, nicht als Banner darin');
assert.doesNotMatch(sheet, /<header[\s\S]*form-sheet-discard[\s\S]*form-sheet-body/);
assert.match(css, /\.form-sheet-discard-overlay\{position:fixed;inset:0;top:0;left:0;width:100dvw;height:100dvh;z-index:95;display:grid;place-items:center/);
assert.match(css, /@media \(max-width:640px\)[\s\S]*\.form-sheet-discard-overlay\{padding:0;align-items:end\}/);
assert.match(css, /\.form-sheet-discard-actions\{[^}]*justify-content:flex-end/);
assert.match(css, /\.form-sheet-discard-danger\{background:#8f1d1d/);
assert.match(sheet, /if \(confirmDiscardRef\.current\) closeDiscardRef\.current\(\);/);
assert.match(sheet, /const container = confirmDiscardRef\.current \? discardRef\.current : dialogRef\.current;/);
assert.match(sheet, /discardRef\.current\?\.querySelector<HTMLElement>\('button:not\(\[disabled\]\)'\)\?\.focus\(\);/);
assert.match(sheet, /discardReturnRef\.current\?\.focus\(\);/);
assert.match(sheet, /label="Weiter bearbeiten" onClick=\{closeDiscard\}/);
assert.match(sheet, /label="Entwurf verwerfen"/);
assert.match(sheet, /event\.target === event\.currentTarget\) closeDiscard\(\);/);
assert.match(sheet, /if \(!confirmDiscardRef\.current\) \{\s*\n\s*discardReturnRef\.current/);

// Aktionsleisten aller Popup-Seiten wie „Fall aufnehmen“ (#176):
// Sticky-Leiste mit Rahmen/Schatten, Primär links, Abbrechen leicht
// rot rechts, Mobil nebeneinander statt Stapel, Symbol quadratisch.
assert.match(css, /\.form-sheet-actions\{[^}]*border:1px solid var\(--sage/);
assert.match(css, /\.form-sheet-actions\{[^}]*border-radius:14px;box-shadow:/);
assert.match(css, /\.form-sheet-actions \.icon-button--icon\{width:48px;height:48px/);
assert.match(css, /@media \(max-width:640px\)[\s\S]*\.form-sheet-actions\{flex-wrap:nowrap/);
// Sticky-Aktionsleiste respektiert die untere Safe-Area
// (Home-Indicator), Basis- und Mobil-Regel (Copilot #251).
assert.equal((css.match(/\.form-sheet-actions\{[^}]*bottom:calc\(8px \+ env\(safe-area-inset-bottom\)\)/g) ?? []).length, 2);
assert.match(css, /@media \(max-width:640px\)[\s\S]*\.form-sheet-actions\{flex-wrap:nowrap;bottom:calc\(8px \+ env\(safe-area-inset-bottom\)\)/);
assert.match(css, /\.form-sheet-actions button\[type=submit\]:not\(\.icon-button--icon\)\{flex:1 1 0\}/);
for (const [name, source] of Object.entries({
  history, clinical,
  master: readFileSync('src/features/cases/CaseMasterDataSection.tsx', 'utf8'),
  search: readFileSync('src/features/cases/CaseSearch.tsx', 'utf8'),
  assignment: readFileSync('src/features/cases/AssignmentSection.tsx', 'utf8'),
  shifts: readFileSync('src/features/shifts/ShiftCalendar.tsx', 'utf8'),
  teams: readFileSync('src/TeamsView.tsx', 'utf8'),
  alerts: readFileSync('src/features/alerts/CaseAlerts.tsx', 'utf8'),
  medication: readFileSync('src/features/cases/MedicationSection.tsx', 'utf8'),
  feeding: readFileSync('src/features/feeding/FeedingPlan.tsx', 'utf8'),
  exportView: readFileSync('src/features/admin/ExportView.tsx', 'utf8'),
  lab: readFileSync('src/features/lab/LabView.tsx', 'utf8'),
})) {
  // Kein plain <button> in einer form-sheet-actions-Leiste, Abbrechen
  // immer IconButton mit Modus und leicht roter Klasse.
  for (const bar of source.match(/form-sheet-actions[\s\S]*?<\/div>/g) ?? []) {
    assert.doesNotMatch(bar, /<button[\s>]/, `${name}: plain Button in Aktionsleiste`);
  }
  assert.doesNotMatch(source, />Abbrechen<\/button>/, `${name}: plain Abbrechen`);
}
assert.match(history, /icon="save" type="submit" mode=\{buttonDisplayMode\}/);
assert.match(history, /icon="search" label="Verlauf prüfen" mode=\{buttonDisplayMode\}\s+alwaysText/);
assert.match(clinical, /buttonDisplayMode\?: ButtonDisplayMode/);
assert.match(readFileSync('src/features/cases/CasesView.tsx', 'utf8'),
  /<ClinicalSection[\s\S]*?buttonDisplayMode=\{buttonDisplayMode\}/);
assert.match(readFileSync('src/features/cases/CaseSearch.tsx', 'utf8'),
  /icon="close" label="Abbrechen" mode=\{buttonDisplayMode\}\s+className="ghost form-sheet-cancel-action"/);
// Mobil (echtes Geraet, PR #268): Sheet und Dirty-Popup duerfen nie
// breiter als der Viewport werden; Inhalt (Fieldset/Warnung/Aktionen)
// schrumpft/bricht um, Speichern+Abbrechen bleiben erreichbar.
assert.match(css, /\.form-sheet-overlay\{[^}]*box-sizing:border-box;max-width:100dvw;overflow:hidden\}/);
assert.match(css, /\.form-sheet\{[^}]*min-width:0;max-width:100%;box-sizing:border-box/);
assert.match(css, /\.form-sheet-body\{[^}]*overflow-x:hidden[^}]*min-width:0;max-width:100%;box-sizing:border-box\}/);
assert.match(css, /\.form-sheet-body fieldset\{min-width:0;min-inline-size:0;max-width:100%;box-sizing:border-box\}/);
assert.match(css, /\.form-sheet-actions\{[^}]*min-width:0;max-width:100%;box-sizing:border-box/);
assert.match(css, /\.form-sheet-actions button\{min-height:48px;min-width:0;max-width:100%;box-sizing:border-box\}/);
assert.match(css, /\.form-sheet-discard-overlay\{[^}]*box-sizing:border-box;max-width:100dvw;overflow:hidden\}/);
assert.match(css, /\.form-sheet-discard\{[^}]*min-width:0;max-width:100%;box-sizing:border-box[^}]*overflow-x:hidden/);
assert.match(css, /@media \(max-width:640px\)[\s\S]*\.form-sheet\{width:100%;max-width:100dvw;/);
assert.match(css, /@media \(max-width:640px\)[\s\S]*\.form-sheet-discard\{width:100%;max-width:100dvw;/);

// Verwaltungs-Formulare nutzen FormSheet (#176 Scheibe 6): Rollen
// (MembersView) und CSV-Export (ExportView) mit Modus-Prop, Export
// ohne natives dialog und mit Bestätigungsschritt im selben Sheet.
const members = readFileSync('src/features/admin/MembersView.tsx', 'utf8');
const exportView = readFileSync('src/features/admin/ExportView.tsx', 'utf8');
const adminCss = readFileSync('src/features/admin/admin.css', 'utf8');
for (const [name, source] of Object.entries({ members, exportView })) {
  assert.match(source, /<FormSheet open/, `${name}: kein FormSheet`);
  assert.match(source, /buttonDisplayMode\?: ButtonDisplayMode/,
    `${name}: buttonDisplayMode-Prop fehlt`);
  assert.match(source, /buttonDisplayMode=\{buttonDisplayMode\}/,
    `${name}: Modus nicht ans Sheet gegeben`);
  assert.match(source,
    /icon="close" className="ghost form-sheet-cancel-action"/,
    `${name}: Abbrechen nicht leicht rot`);
}
assert.doesNotMatch(exportView, /<dialog/);
assert.doesNotMatch(exportView, /showModal/);
assert.equal((exportView.match(/<FormSheet/g) ?? []).length, 1,
  'Export: Bestätigung im selben Sheet, kein zweites Sheet');
assert.match(exportView, /dirty=\{dirty\} busy=\{downloading\}/);
assert.match(exportView, /label="Mit Finder-Daten herunterladen"/);
// Checkbox-Zeilen im Verwaltungs-Sheet nebeneinander statt gestapelt.
assert.match(adminCss,
  /\.form-sheet-body \.admin-export-finder,\.form-sheet-body \.admin-check-option\{display:flex/);
assert.match(adminCss,
  /\.form-sheet-body \.admin-export-finder input,\.form-sheet-body \.admin-check-option input\{width:22px;height:22px;min-height:0/);
// Review-Fixes Scheibe 6 in App.tsx: klinische Listen ohne
// intake-form im Sheet (zerdrueckte mobil den Button; die
// Fallaufnahme behaelt die Klasse), Abbrechen im eingabefreien
// Station-Deaktivieren-Sheet fokussiert, Eingaben waehrend
// busy/saving/submitting gesperrt.
const clinicalAdmin = app.slice(app.indexOf('function ClinicalListsAdmin'),
  app.indexOf('type ManagedStation'));
assert.doesNotMatch(clinicalAdmin, /intake-form/, 'kein intake-form im Sheet');
assert.match(app, /<form id="fallaufnahme-form" className="intake-form"/,
  'Fallaufnahme behaelt intake-form');
assert.equal((clinicalAdmin.match(/<(?:input|select)[^>\n]*disabled=\{saving\}/g) ?? []).length, 4,
  'klinische Eingaben saving gesperrt');
const stationAdmin = app.slice(app.indexOf('function StationAdmin'),
  app.indexOf('const formSheetOpen'));
// Copilot-Fund #270: Station-Retry als IconButton mit Modus statt
// nativem Text-Button (wie Branding-/Statistik-Retry).
assert.match(stationAdmin,
  /<IconButton icon="retry" className="ghost" mode=\{buttonDisplayMode\}\s*\n?\s*label="Erneut laden" disabled=\{loading \|\| busy\} onClick=\{\(\) => void load\(\)\} \/>/,
  'Station-Retry IconButton Modus');
assert.doesNotMatch(stationAdmin, />Erneut laden<\/button>/,
  'kein nativer Station-Retry-Button');
assert.match(stationAdmin, /label="Abbrechen" autoFocus disabled=\{busy\}/,
  'Station-Abbrechen autoFocus');
assert.equal((stationAdmin.match(/<input[^>]*disabled=\{busy\}/g) ?? []).length, 4,
  'Station-Eingaben busy gesperrt');
// #259: Kuerzel nur mit stations.admin aenderbar, stations.manage
// darf nur umbenennen; Anlegen/De-/Aktivieren ebenfalls canAdmin.
assert.match(stationAdmin, /disabled=\{busy \|\| !canAdmin\}/,
  'Stationskuerzel ohne stations.admin gesperrt');
assert.match(stationAdmin, /\{canAdmin && !loading && stations !== null/,
  'Station anlegen nur mit stations.admin');
assert.match(stationAdmin, /\{canAdmin && \(station\.isActive/,
  'De-/Aktivieren nur mit stations.admin');
// Desktop-Funde #270: Station aktivieren nur mit Bestätigung im
// FormSheet (wie Deaktivieren), Abbrechen leicht rot rechts,
// Aktivieren grün (Default-Button), Fehler im Sheet, busy-Sperre.
assert.match(stationAdmin, /onClick=\{\(\) => openActivate\(station\)\}/,
  'Aktivieren oeffnet Bestaetigung statt Schnellaktion');
assert.doesNotMatch(stationAdmin, /onClick=\{\(\) => void setActive\(station, true\)\}/,
  'kein direktes Aktivieren aus der Liste');
assert.match(stationAdmin, /<FormSheet open title="Station aktivieren"[\s\S]*?wirklich aktivieren\?/,
  'Aktivieren-FormSheet mit Rueckfrage');
assert.match(stationAdmin, /icon="check" mode=\{buttonDisplayMode\} alwaysText[\s\S]*?label="Ja, aktivieren" visibleLabel="Ja, aktivieren"/,
  'Ja, aktivieren als gruener Primaer-Button mit Modus');
assert.match(stationAdmin, /setActive\(activateStation, true\)/,
  'Aktivieren erst nach Bestaetigung');
assert.match(stationAdmin, /if \(saved\) \{\s*setDeactivateStation\(null\);\s*setActivateStation\(null\);/,
  'Erfolg schliesst Aktivieren-/Deaktivieren-Sheet');
const invitations = app.slice(app.indexOf('function InvitationsPanel'));
assert.equal((invitations.match(/<(?:input|select)[^>\n]*disabled=\{submitting\}/g) ?? []).length, 3,
  'Einladungs-Eingaben submitting gesperrt');
// Desktop-Fund #270: ungültige Einladungs-E-Mail zeigt deutsche
// Inline-Meldung im Formular statt nativer Browser-Validierung;
// Entwurf bleibt, Fokus geht ins Feld, aria-Verknüpfung gesetzt.
assert.match(invitations, /<form onSubmit=\{create\} noValidate>/,
  'Einladungsformular ohne native Validierung');
assert.match(invitations, /Bitte geben Sie eine gültige E-Mail-Adresse ein\./,
  'deutsche E-Mail-Fehlermeldung');
assert.match(invitations, /emailInputRef\.current\?\.focus\(\)/,
  'Fokus zurueck ins E-Mail-Feld');
assert.match(invitations, /aria-invalid=\{Boolean\(emailError\)\}/,
  'aria-invalid am E-Mail-Feld');
assert.match(invitations, /id="invitation-email-error" className="field-error" role="alert"/,
  'Inline-Fehler am Feld');
// Inventar: Export-Auswahl im Sheet, Audit-/Statistik-Filter bleiben.
assert.doesNotMatch(inventory, /Export-Filter/, 'kein Export-Filter in Liste mehr');
assert.match(inventory, /Export-Auswahl läuft dagegen im FormSheet/);
console.log('form sheet action bar tests ok');

// Scheibe 5 (#176): Labor Probe/Annahme/Befund/Ablehnung/Storno/
// Etikett im FormSheet, Fehler im Formular, Button-Modi.
const lab = readFileSync('src/features/lab/LabView.tsx', 'utf8');
for (const title of ['Probe anlegen', 'Annahme bestätigen', 'Befund eintragen',
  'Probe ablehnen', 'Probe stornieren', 'Probenetikett – Druckvorschau']) {
  assert.ok(lab.includes(`title="${title}"`), `Labor-FormSheet fehlt: ${title}`);
}
assert.doesNotMatch(lab, /lab-inline-form|confirm-actions|lab-label-section/);
assert.match(lab, /buttonDisplayMode\?: ButtonDisplayMode/);
assert.match(app, /<LabView[\s\S]*?buttonDisplayMode=\{buttonDisplayMode\}/);
assert.match(lab, /if \(inForm\) setFormError\(message\); else setError\(message\);/);
assert.match(lab, /className="ghost form-sheet-cancel-action"/);
assert.match(inventory, /Scheibe 5: umgestellt/);
assert.equal((lab.match(/<SheetCancel /g) ?? []).length, 6,
  'alle sechs Labor-Sheets mit Abbrechen leicht rot');
assert.equal((lab.match(/', true\)/g) ?? []).length >= 5, true,
  'alle Labor-Aktionen melden Fehler im Formular');
assert.doesNotMatch(lab, /setTimeout\(cleanup/,
  'Druckmodus ohne Timeout (Safari druckt asynchron)');
console.log('form sheet lab tests ok');
