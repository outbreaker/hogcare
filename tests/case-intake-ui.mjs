import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

// Fallaufnahme #169: nummerierte Abschnitte, Sticky-Aktion,
// Box-Reservierung über die bestehende Zuweisung und Erfolgsseite
// mit Etikett/Fall öffnen. Designreferenz aus dem Ticket:
// Kartenlayout untereinander (Schritt 4 direkt nach Schritt 3),
// Sticky-Aktion unten.
// Fotos direkt bei der Aufnahme (#29, Kategorie Eingang).
const app = readFileSync('src/App.tsx', 'utf8');
const cases = readFileSync('src/features/cases/CasesView.tsx', 'utf8');
const navigation = readFileSync(
  'src/features/cases/case-navigation.js', 'utf8');
const css = readFileSync('src/styles.css', 'utf8');
const endpoint = readFileSync('public/api/case-assignments.php', 'utf8');

const intake = app.slice(app.indexOf('function IntakeForm'),
  app.indexOf('function ContactDetails'));
assert.ok(intake.length > 1000, 'IntakeForm gefunden');

// Fünf nummerierte Abschnitte in der Reihenfolge des Issues,
// als Karten mit Badge (Zielbild) und sr-only-Schrittnummer.
const legends = [...intake.matchAll(
  /<legend><span className="intake-step-badge" aria-hidden="true">(\d)<\/span><span className="sr-only">Schritt \d: <\/span>([^<]+)<\/legend>/g)]
  .map(match => `${match[1]}. ${match[2]}`);
assert.deepEqual(legends, [
  '1. Igel',
  '2. Fundort und Finder',
  '3. Kontakt und Überbringer',
  '4. Platz/Box',
  '5. Abschluss',
]);
// Kartenoptik + kompaktere Schrift, Touch-Ziele bleiben >= 44px.
assert.match(css, /\.intake-group\{[^}]*background:#fff;[^}]*border-radius:16px;box-shadow:/);
assert.match(css, /\.intake-step-badge\{[^}]*background:var\(--dark\);color:#fff/);
assert.match(css, /\.intake-card\{[^}]*font-size:\.92rem\}/);
assert.match(css, /\.intake-group label\{[^}]*font-size:\.88rem/);
// Diagnosen, Behandlung und Freitext nutzen die ganze Zeile.
for (const cls of ['wide intake-diagnoses', 'wide intake-treatment',
  'wide intake-notes']) {
  assert.ok(intake.includes(`className="${cls}"`), `Ganze Zeile: ${cls}`);
}

// Pflichtfelder mit *, kein "(optional)" mehr in der Aufnahme
// (#252, ersetzt die #169-Kennzeichnung).
for (const label of ['Station *', 'Datum/Uhrzeit der Aufnahme *',
  'Finder *', 'Fundort *']) {
  assert.ok(intake.includes(label), `Pflichtfeld ${label}`);
}
for (const label of ['Tiername', 'Aufnahmegrund', 'Diagnose',
  'Diagnose hinzufügen', 'Diagnosebilder', 'Behandlung',
  'Behandlungsbilder',
  'Gewicht in Gramm', 'Geschlecht', 'Alter', 'Freitext',
  'Kontakt (soweit bekannt)', 'Überbringer (falls abweichend)',
  'Freie Box an der gewählten Station', 'Bitte wählen',
  'Keine Auswahl', 'Keine Box reservieren',
  'Alle Angaben in diesem Schritt sind freiwillig.']) {
  assert.ok(intake.includes(label), `Feld ohne (optional): ${label}`);
}
assert.doesNotMatch(intake, /optional/i,
  'kein (optional) in der Fallaufnahme');
assert.doesNotMatch(intake, /Zustand|fields\.condition/,
  'Zustand nicht mehr in der Fallaufnahme (#252)');
// Diagnosen einzeln hinzufuegen/entfernen, Behandlung inkl.
// Liste und Bildern, Teilfehler-Retry ohne Duplikat (#252).
assert.match(intake, /label="Diagnose hinzufügen"/);
// Ueberschrift "Diagnose" (Singular), Dropdown ohne sichtbare
// Ueberschrift, Freitext in eigener Zeile darunter; gleiches
// Layout bei Behandlung. Bilder je Diagnose am Eintrag.
assert.match(intake, /<strong>Diagnose<\/strong>/);
assert.doesNotMatch(intake,
  /<strong>Diagnosen<\/strong>|<label>Diagnose \{index \+ 1\}/);
assert.doesNotMatch(intake, /<label>Auswahl|<label>Behandlung\s|<label>Behandlung Freitext/);
assert.match(intake, /<select aria-label=\{`Diagnose \$\{index \+ 1\}`\}/);
assert.match(intake, /<select aria-label="Behandlung"/);
assert.equal((intake.match(/<label>Freitext/g) ?? []).length, 2,
  'Freitext Diagnose und Behandlung');
// Jede Diagnose steht in eigenem Rahmen mit Nummerierung links,
// damit mehrere Eintraege auseinanderzuhalten sind.
assert.match(intake, /className="intake-clinical-row intake-diagnosis-row"/);
assert.match(intake, /className="intake-diagnosis-number"[\s\S]*?\{index \+ 1\}/);
assert.match(intake, /className="intake-diagnosis-fields"/);
assert.match(css, /\.intake-diagnosis-row\{grid-template-columns:36px minmax\(0,1fr\);[^}]*border:1px solid var\(--sage\);border-radius:12px/);
assert.match(css, /\.intake-diagnosis-number\{[^}]*border-radius:50%;background:var\(--dark\);color:#fff/);
assert.match(intake, /label="Diagnosebilder"/);
assert.match(intake, /row\.entryId !== null && row\.images\.length > 0/);
assert.match(intake, /link: \{ clinicalEntryId: entryId \}, images: row\.images/);
assert.match(intake, /diagnoses\.some\(row => row\.images\.length > 0 && !row\.listId/,
  'Diagnosebilder ohne Eintrag werden nicht lautlos verworfen');
// Buttons eine Zeile, einheitlicher Modus: jeder IconButton der
// Aufnahme nutzt buttonDisplayMode, Gruppen brechen nicht um.
assert.equal((intake.match(/<IconButton/g) ?? []).length,
  (intake.match(/mode=\{buttonDisplayMode\}/g) ?? []).length,
  'alle Intake-Buttons im einheitlichen Modus');
assert.match(css, /\.intake-success-actions\{[^}]*flex-wrap:nowrap/);
assert.match(css, /\.intake-retry-actions\{[^}]*flex-wrap:nowrap/);
assert.match(css, /\.intake-actions\{[^}]*flex-wrap:nowrap/);
assert.match(css,
  /\.intake-clinical-row\{[^}]*grid-template-columns:minmax\(0,1fr\)/);
assert.match(intake, /Diagnose \$\{index \+ 1\} entfernen/);
// Diagnose entfernen nur nach Bestaetigung im Popup, nie direkt
// per Muelleimer: Button merkt sich nur die Zeile, entfernt wird
// erst im Popup, Abbrechen schliesst ohne Aenderung.
assert.match(intake,
  /onClick=\{\(\) => setDiagnosisRemoveId\(row\.id\)\}/);
assert.doesNotMatch(intake,
  /label=\{`Diagnose \$\{index \+ 1\} entfernen`\}[\s\S]{0,300}current\.filter/,
  'Muelleimer entfernt nicht direkt');
assert.match(intake, /title=\{`Diagnose \$\{removeIndex \+ 1\} entfernen\?`\}/);
assert.match(intake, /Gespeichert ist noch nichts, in der Fallakte/);
assert.match(intake,
  /label=\{`Diagnose \$\{removeIndex \+ 1\} endgültig entfernen`\}/);
assert.match(intake, /visibleLabel="Entfernen" mode=\{buttonDisplayMode\} alwaysText/);
assert.match(intake,
  /current\.filter\(item => item\.id !== removeRow\.id/);
assert.match(intake, /onClose=\{\(\) => setDiagnosisRemoveId\(null\)\}/);
assert.match(css, /\.intake-diagnosis-remove-confirm\{background:#8f1d1d;color:#fff/);
assert.match(css, /\.intake-diagnosis-remove-cancel\{background:#fdecec;color:#8f1d1d/);
assert.match(intake, /i\.key === 'treatment'/);
assert.match(intake, /entryType: 'treatment'/);
assert.match(intake, /link: \{ clinicalEntryId: entryId \}/);
assert.match(intake, /!row\.saved && \(row\.listId \|\| row\.text\.trim\(\)\)/);
assert.match(intake, /\{ \.\.\.item, saved: true, entryId \}/);
assert.match(intake, /treatmentImages\.length > 0 && !treatment\.listId/,
  'Behandlungsbilder ohne Eintrag werden nicht lautlos verworfen');
assert.equal((intake.match(/aria-required="true"/g) ?? []).length, 4);

// Keine Roh-Codes in der Aufnahme: Geschlecht/Alter sind deutsche
// Auswahlen statt Freitext, in dem z. B. adult stehen könnte.
assert.match(intake, /<option value="Weiblich">Weiblich<\/option>/);
assert.match(intake, /<option value="Männlich">Männlich<\/option>/);
assert.match(intake, /<option value="Ausgewachsen">Ausgewachsen<\/option>/);
assert.doesNotMatch(intake, /value=\{fields\.sex\} onChange=\{set\('sex'\)\}/);
assert.doesNotMatch(intake, /value=\{fields\.ageClass\} onChange=\{set\('ageClass'\)\}/);
assert.doesNotMatch(intake, />adult</);

// Kontakt-/Überbringer-Overlay und Button-Modi nicht zurückgebaut.
assert.match(intake, /<ContactEditor open=\{contactEditorOpen\}/);
assert.match(intake, /buttonDisplayMode=\{buttonDisplayMode\}/);
assert.match(intake, /label=\{finderContact \? 'Kontakt bearbeiten' : 'Kontakt hinzufügen'\}/);
assert.match(intake, /label=\{deliveredBy \? 'Überbringer bearbeiten' : 'Überbringer hinzufügen'\}/);
assert.match(intake, /initialQuery=\{editorTarget === 'finderContact' \? fields\.finderName : ''\}/);

// Sticky-Aktion rechtsbündig, Abbrechen leicht rot und verwirft,
// Zurück oben erhält den Entwurf (nur onBack, kein resetForm).
assert.match(css, /\.intake-actions\{position:sticky;bottom:16px;margin-top:16px;z-index:5;display:flex;[^}]*justify-content:flex-end/);
assert.match(css, /\.intake-actions\{bottom:calc\(84px \+ env\(safe-area-inset-bottom\)\)/);
assert.match(css, /\.intake-actions \.intake-cancel\{background:#fdecec;color:#8f1d1d/);
assert.match(intake, /icon="close" label="Abbrechen" mode=\{buttonDisplayMode\}[\s\S]*?onClick=\{\(\) => \{ resetForm\(\); onBack\(\); \}\}/);
assert.match(intake, /className="ghost" disabled=\{submitting\} onClick=\{onBack\}>← \{intakeReturnLabel\(returnTo\)\}/);
assert.match(css, /\.intake-group input,\.intake-group select,\.intake-group textarea\{min-height:44px/);

// Schritt 4 Platz/Box steht direkt nach Schritt 3, auch auf
// breiten Bildschirmen keine rechte Spalte und kein Sticky-Box-Block:
// Formular bleibt einspaltig, Reihenfolge 1 bis 5 wie im DOM.
assert.match(css, /\.intake-form\{display:grid;grid-template-columns:1fr;gap:16px\}/);
assert.doesNotMatch(css, /intake-section-box\{grid-column:2/);
assert.doesNotMatch(css, /intake-section-fund,\.intake-section-kontakt\{grid-column:1\}/);
assert.ok(intake.indexOf('intake-section-kontakt')
  < intake.indexOf('intake-section-box')
  && intake.indexOf('intake-section-box')
  < intake.indexOf('intake-section-abschluss'),
  'Schritt 4 direkt nach Schritt 3, vor Schritt 5');
assert.doesNotMatch(css, /intake-condition/);
assert.match(intake, /label="Fotos"/);
assert.match(intake, /uploadIntakePhotos/);

// Box nur über bestehende Zuweisungs-/Kapazitätslogik: Kandidaten
// laden, freie Stationsplätze der gewählten Station filtern, nach
// Fallanlage als Station mit Platz und expectedCurrentAssignmentId
// null zuweisen. Keine eigene Kapazitätsrechnung im Frontend.
assert.match(intake, /api\/case-assignments\.php\?tenantId=\$\{tenant\.id\}&candidates=1/);
assert.match(intake, /place\.ownerMembershipId === null && place\.free > 0/);
assert.match(intake, /intakePlaces\.filter\(place => place\.stationId === stationId\)/);
assert.match(intake, /targetType: 'station', stationId: targetStationId,\s*placeId: place\.id, expectedCurrentAssignmentId: null/);
assert.match(intake, /setSelectedPlaceId\(''\);\s*\}\}>/);
assert.match(intake, /Freie Plätze werden geladen …/);
assert.match(intake, /keine freie Box verfügbar\. Die Aufnahme ist auch ohne Box möglich/);
assert.match(intake, /Die Aufnahme ist auch ohne Box möglich/);
assert.match(intake, /Sie dürfen keine Fälle zuweisen/);
assert.match(intake,
  /if \(!visible \|\| !canAssign \|\| \(createdNumber && !assignmentError\)\) \{[\s\S]*?setPlacesLoading\(false\);[\s\S]*?return undefined;/,
  'Verlassen setzt Box-Ladezustand zurueck (#267)');
assert.match(intake, /setPlacesLoading\(false\); setPlacesError\(''\);/,
  'Abbrechen setzt Box-Ladezustand zurueck (#267)');
// Gleichnamige Boxen verschiedener Stationen sind an der
// Stationsangabe unterscheidbar (#267).
assert.match(app,
  /function intakePlaceLabel\(place: IntakePlace, stationName\?: string\)/);
assert.match(intake, /intakePlaceLabel\(place, selectedStationName\)/);
assert.match(intake, /selectedPlace\.name.*selectedStationName/);
// Abbrechen schliesst deterministisch statt nur per popstate:
// eigener History-Eintrag wird ersetzt, Ansicht sofort gewechselt.
const closeIntake = app.slice(app.indexOf('const closeIntake ='),
  app.indexOf('const leaveCaseViaNavigation'));
assert.match(closeIntake, /window\.history\.replaceState\(null/);
assert.match(closeIntake, /closeIntakeTo\(intakeTargetRef\.current\.returnTo\)/);
assert.doesNotMatch(closeIntake, /window\.history\.back\(\)/,
  'Abbrechen haengt nicht am popstate-Dispatch (#267)');

// Kandidaten-Endpunkt: ohne cases.assign 403 ohne Daten,
// Cross-Tenant bleibt vorher 404, keine Finder-PII in Kandidaten.
assert.match(endpoint, /filter_input\(INPUT_GET, 'candidates', FILTER_UNSAFE_RAW\) === '1'/);
assert.match(endpoint, /hogcare_case_intake_station_places\(\$db, \$tenantId, \$roles\)/);
assert.match(endpoint, /'code' => 'assignment_forbidden'/);
assert.ok(endpoint.indexOf("hogcare_cases_membership")
  < endpoint.indexOf("'candidates'"), 'Mitgliedschaft vor Kandidaten');

// Erfolgsseite: Fallnummer, Box-Status, Etikett drucken, Fall
// öffnen, weiterer Fall, zurück. Keine Finder-/Kontakt-PII dort.
const success = intake.slice(
  intake.indexOf('if (createdNumber) {\n    const successBusy'),
  intake.indexOf('return <section className="card intake-card">'));
for (const label of ['Fall aufgenommen', 'Fallnummer', 'Box/Platz',
  'Boxenetikett drucken', 'Fall öffnen', 'Weiteren Fall aufnehmen',
  'Keine Box zugewiesen', 'Über die Aufnahme nicht reserviert']) {
  assert.ok(success.includes(label), `Erfolgsseite ${label}`);
}
assert.doesNotMatch(success, /finderName|findLocation|finderContact|deliveredBy|ContactDetails/);
assert.match(success, /onOpenCase\(createdCaseId, true\)/);
assert.match(success, /onOpenCase\(createdCaseId, false\)/);
assert.match(success, /Box erneut reservieren/);
assert.match(success, /Diagnosen\/Behandlung erneut speichern/);

// Etikett über die bestehende Druckvorschau der Fallakte öffnen,
// nicht über eine zweite Etikett-Logik in der Aufnahme.
assert.match(navigation, /CASE_LABEL_OPEN_EVENT = 'hogcare:case-label-open'/);
assert.match(app, /openCase\(targetTenantId, caseId, returnTo, '#tab=uebersicht'\)/);
assert.match(app, /new CustomEvent\(CASE_LABEL_OPEN_EVENT/);
assert.match(cases, /addEventListener\(CASE_LABEL_OPEN_EVENT, onLabelOpen\)/);
assert.match(cases, /detailEvent\.caseId !== detailCaseId/);
assert.match(cases, /setPendingLabelCaseId\(detailCaseId\)/);
assert.match(cases, /setLabelName\(detail\.animalName\?\.trim\(\) \|\| 'Igel'\)/);
assert.match(cases, /setLabelOpen\(true\)/);
assert.doesNotMatch(intake, /cases-print-label|QRCode|window\.print/);

// Review-Fixes: Sticky-Leiste außerhalb des Formular-Grids (sonst
// kein Mitlaufweg), Submit per form-Attribut verbunden.
assert.match(intake, /<form id="fallaufnahme-form" className="intake-form"/);
assert.ok(intake.indexOf('</form>') < intake.indexOf('className="intake-actions"'),
  'Sticky-Aktion nach dem Formular');
assert.match(intake, /type="submit" form="fallaufnahme-form"/);
// Keine Roh-Codes sichtbar: weder Box-ID noch Stationscode in der
// Aufnahme; Alternativbox wählbar, Fokus auf Erfolgs-Überschrift.
assert.doesNotMatch(app, /\(#\$\{place\.id\}\)/);
assert.doesNotMatch(intake, /\{s\.name\} \(\{s\.code\}\)/);
assert.match(intake, /<option key=\{s\.id\} value=\{s\.id\}>\{s\.name\}<\/option>/);
assert.match(success, /Andere freie Box wählen/);
assert.match(intake, /if \(visible && createdNumber\) headingRef\.current\?\.focus\(\);/);
// Kandidaten-Endpunkt liefert serverseitig nur freie Stationsplätze
// ueber die dedizierte leichte Abfrage, nicht die vollen Kandidaten;
// das Verhalten prueft tests/case-intake-places-endpoint.php per HTTP.
assert.match(endpoint, /\['candidates' => \['places' => \$stationPlaces\]\]/);
const intakeBranch = endpoint.slice(endpoint.indexOf("'candidates', FILTER_UNSAFE_RAW"),
  endpoint.indexOf("$stationId = filter_input"));
assert.doesNotMatch(intakeBranch, /hogcare_case_assignment_candidates/);
// Etikett-Intervall stoppt bei Navigation weg von der Akte.
assert.match(app, /current\.caseId !== caseId\s*\n\s*\|\| current\.tenantId !== targetTenantId/);

// Copilot-Fix: Listen-Reload (onCreated) erst nach Box-Reservierung,
// Diagnosen und Behandlung, sonst laedt die gemountete Fallliste den neuen
// Fall ohne Box/Diagnose und korrigiert das nie. Auch die Retries
// auf der Erfolgsseite laden erst nach ihrem Abschluss neu.
const submitBody = intake.slice(intake.indexOf('async function submit'),
  intake.indexOf('async function persistContact'));
assert.ok(submitBody.indexOf('await reserveSelectedPlace')
  < submitBody.indexOf('await saveIntakeClinical'),
  'Box-Reservierung vor Diagnosen/Behandlung');
assert.ok(submitBody.indexOf('await saveIntakeClinical')
  < submitBody.indexOf('onCreated();'),
  'onCreated erst nach Reservierung und Diagnosen/Behandlung');
assert.equal((submitBody.match(/onCreated\(\);/g) ?? []).length, 1,
  'genau ein Reload-Ausloeser im Submit');
assert.match(success,
  /reserveSelectedPlace\(createdCaseId, selectedPlace,[\s\S]*?\)\.then\(\(\) => onCreated\(\)\)/);
assert.match(success,
  /saveIntakeClinical\(createdCaseId\)\.then\(\(\) => onCreated\(\)\)/);

// Copilot-Fix: mobile Aufnahme-Aktionen schneiden die Beschriftung
// nicht per Ellipsis ab, sondern lassen sie umbrechen.
const mobileSubmit = css.match(
  /\.intake-actions button\[type=submit\]:not\(\.icon-button--icon\)\{([^}]*)\}/);
assert.ok(mobileSubmit, 'mobile Submit-Regel gefunden');
assert.match(mobileSubmit[1], /white-space:normal/);
assert.doesNotMatch(mobileSubmit[1], /nowrap|overflow:hidden|text-overflow/);
const mobileCancel = css.match(
  /\.intake-actions \.intake-cancel:not\(\.icon-button--icon\)\{([^}]*)\}/);
assert.ok(mobileCancel, 'mobile Abbrechen-Regel gefunden');
assert.match(mobileCancel[1], /white-space:normal/);
assert.doesNotMatch(mobileCancel[1], /nowrap|overflow:hidden|text-overflow/);

// Retry behält keine veraltete Boxliste: Auch bei identischer
// Fehlermeldung wird die Liste nach fehlgeschlagener Reservierung
// neu geladen (placesReload), Retry-Buttons rechtsbündig.
assert.match(intake,
  /setAssignmentError\(error instanceof Error[\s\S]*?setPlacesReload\(value => value \+ 1\);/);
assert.equal((success.match(/className="intake-retry-actions"/g) ?? []).length, 3,
  'alle Retry-Buttons im rechtsbündigen Wrapper');
assert.match(success, /Fotos erneut hochladen/);
assert.match(css,
  /\.intake-retry-actions\{display:flex;[^}]*justify-content:flex-end/);
// Vorgemerktes Etikett verfällt bei Ladefehler/Tabwechsel/Zeitablauf
// statt bei späterem Laden unerwartet aufzugehen.
assert.match(cases,
  /if \(detailError \|\| activeTab !== 'uebersicht'[\s\S]*?setPendingLabelCaseId\(null\); return;/);
assert.match(cases,
  /window\.setTimeout\(\s*\(\) => setPendingLabelCaseId\(null\), 10000\)/);

console.log('case intake ui tests ok');
