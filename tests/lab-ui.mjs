import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createServer } from 'vite';

// Sichtbarkeits-Hinweis (#19): Zusatzrollen-Kontext erklaeren, ohne
// Finder-Daten oder neue Rechte.
const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
try {
  const { visibilityHint, labStatusClass, isOpenLabSample, splitLabSamples, labAnimalLabel, labActivityText } = await server.ssrLoadModule('/src/features/lab/LabView.tsx');
  assert.equal(visibilityHint({ visibilityReasons: ['labor'] }),
    'Sichtbar als: Labor (ausstehende Probe oder 14-Tage-Lesefenster)');
  assert.equal(visibilityHint({ visibilityReasons: ['station', 'labor'] }),
    'Sichtbar als: Station (alle Proben des Vereins) · Labor (ausstehende Probe oder 14-Tage-Lesefenster)');
  assert.equal(visibilityHint({ visibilityReasons: ['eigene_einreichung'] }),
    'Sichtbar als: eigene Einreichung zum zugewiesenen Fall');
  assert.equal(visibilityHint({ visibilityReasons: [] }), '');
  assert.equal(visibilityHint({}), '');

  // Statusklassen (#109): jeder Status eigene Klasse, Unbekanntes fail-safe.
  for (const status of ['erstellt', 'angenommen', 'befundet', 'abgelehnt', 'storniert']) {
    assert.equal(labStatusClass(status), `lab-status-${status}`);
  }
  assert.equal(labStatusClass('unbekannt'), 'lab-status-erstellt');

  // Split (#167): offen = erstellt/angenommen, Rest erreichbar, keine Roh-Codes.
  assert.equal(isOpenLabSample({ status: 'erstellt' }), true);
  assert.equal(isOpenLabSample({ status: 'angenommen' }), true);
  assert.equal(isOpenLabSample({ status: 'befundet' }), false);
  const split = splitLabSamples([{status:'befundet'},{status:'erstellt'},{status:'storniert'}]);
  assert.deepEqual(split.open.map(x=>x.status), ['erstellt']);
  assert.deepEqual(split.other.map(x=>x.status), ['befundet','storniert']);
  assert.equal(labAnimalLabel('adult'), 'Ausgewachsen');
  assert.equal(labAnimalLabel('female'), 'Weiblich');
  assert.equal(labAnimalLabel(null), null);
  // Fallakte (#167): Aktivitaet deutsch, Dezimalkomma, keine Roh-Codes.
  assert.equal(labActivityText({ weightGrams: 450, amountValue: null,
    amountUnitLabel: null, excretionLabel: null }), '450 g');
  assert.equal(labActivityText({ weightGrams: null, amountValue: '1.5',
    amountUnitLabel: 'Stück', excretionLabel: 'auffällig' }),
    '1,5 Stück · auffällig');

  const view = readFileSync(new URL('../src/features/lab/LabView.tsx', import.meta.url), 'utf8');
  assert.match(view, /visibilityHint\(sample\)/);
  assert.doesNotMatch(view, /finderName|findLocation|finderContact/);
  // Formular-Gruppen und Statuskarten (#109), Statustext immer sichtbar.
  assert.match(view, /lab-create-form/);
  assert.match(view, /<legend>Fall auswählen<\/legend>/);
  assert.match(view, /<legend>Probendaten<\/legend>/);
  assert.match(view, /Status: \{sample\.statusLabel\}/);
  assert.match(view, /lab-split/);
  assert.match(view, /Offene Proben/);
  assert.match(view, /Keine offenen Proben\./);
  assert.match(view, /Laborverlauf/);
  assert.match(view, /Fallakte/);
  assert.match(view, /Pflegeaktivitäten/);
  assert.match(view, /Keine Pflegeaktivitäten dokumentiert\./);
  assert.match(view, /caseFile: '1'/);
  assert.match(view, /Fallakte wird geladen/);
  assert.match(view, /Fallakte erneut laden/);
  assert.doesNotMatch(view, /authorDisplayName|authorMembershipId|medicationName|dosage/);
  // PII: keine Freitext-Felder aus der Fallakte in der Labor-UI.
  assert.doesNotMatch(view, /foodText|intakeReason|entry\.text|activity\.note/);
  assert.match(view, /Freitext-Notizen werden aus Datenschutzgründen nicht angezeigt/);
  // Hooks: Akte laedt nach Listen-Reload neu, Auswahl wird synchronisiert.
  assert.match(view, /\[selectedSampleIdForFile, data, loadCaseFile\]/);
  assert.match(view, /useCallback\(async \(sampleId/);
  assert.ok((view.match(/requestAnimationFrame\(\(\) => detailRef/g) ?? []).length >= 2,
    'fokus- und auswahl-scroll erst nach render');
  assert.match(view, /aria-pressed/);
  assert.doesNotMatch(view, /finderName|findLocation|finderContact|contactPerson/);
  const css = readFileSync(new URL('../src/features/lab/lab.css', import.meta.url), 'utf8');
  assert.match(css, /\.lab-create-form\{max-width:none/);
  // Scheibe 5 (#176): kein Inline-Formular mehr, Etikett-Druckmodus
  // zeigt nur die Etiketten aus dem FormSheet-Overlay.
  assert.doesNotMatch(view, /lab-inline-form|Vorschau schließen/);
  assert.match(view, /lab-printing-labels/);
  assert.match(css, /body\.lab-printing-labels \.lab-label-block>\*:not\(\.lab-label-preview\)\{display:none!important\}/);
  assert.match(css, /body\.lab-printing-labels \.form-sheet-overlay\{display:block!important/);
  assert.match(css, /@media\(max-width:640px\)[\s\S]*\.lab-sample-fields\{grid-template-columns:1fr\}/);
  // Keine Wortbrüche mitten in Metadaten/Etikett (globales overflow-wrap:anywhere).
  assert.match(css, /\.lab-sample-meta dt\{[^}]*overflow-wrap:normal/);
  assert.match(css, /\.lab-sample-meta dd\{[^}]*overflow-wrap:normal/);
  assert.doesNotMatch(css, /\.lab-sample-meta (dt|dd)\{[^}]*overflow-wrap:anywhere/);
  assert.match(css, /\.lab-sample-head h3\{[^}]*overflow-wrap:normal/);
  // Spezifität (#142): styles.css lädt nach lab.css, globales
  // .cards .card{border-top:…} darf den Status-Akzent nicht überschreiben.
  for (const status of ['erstellt', 'angenommen', 'befundet', 'abgelehnt', 'storniert']) {
    assert.match(css, new RegExp(`\\.lab-sample-card\\.lab-status-${status}[,{]`));
  }
  assert.match(css, /\.lab-split\{display:grid;grid-template-columns:minmax\(260px,360px\) minmax\(0,1fr\)/);
  assert.match(css, /@media\(max-width:900px\)[\s\S]*\.lab-split\{grid-template-columns:1fr\}/);
  assert.match(css, /\.lab-sample-item\{[^}]*min-height:44px/);
  assert.match(css, /\.lab-activities\{[^}]*overflow-wrap:anywhere/);
  // Kopf kompakt: keine doppelte Überschrift, Beschreibung nur
  // hinter dem (?)-Button, Split-Boxen gleich hoch/bündig.
  assert.doesNotMatch(view, /<h2>Labor und Proben<\/h2>/);
  assert.match(view, /icon="help"[\s\S]*mode="icon"[\s\S]*aria-expanded=\{infoOpen\} aria-controls="lab-info"/);
  assert.doesNotMatch(view, /visibleLabel="\?"/);
  assert.match(css, /\.lab-create-actions\{[^}]*margin-top:16px/);
  assert.match(css, /\.lab-info-button\{[^}]*width:48px;height:48px/);
  assert.match(view, /\{infoOpen && \([\s\S]*id="lab-info"[\s\S]*14 Tage lesbar/);
  assert.match(css, /\.lab-split\{[^}]*align-items:stretch/);
  assert.match(css, /\.lab-sample-list\{[^}]*height:100%/);
  assert.match(css, /\.lab-split-detail \.lab-sample-card\{[^}]*height:100%/);
  // Copilot-Fund PR #266: Schliessen/Oeffnen des Anlage-Sheets darf
  // keinen alten Suchfehler und keine alten Treffer zeigen; eine noch
  // laufende alte Suche wird per Sequenz entwertet, Oeffnen laedt frisch.
  assert.match(view, /const resetCaseSearch = \(\) => \{[\s\S]*casesSeqRef\.current \+= 1;[\s\S]*setCases\(\[\]\); setCasesError\(''\); setCasesLoading\(false\); setCaseSearch\(''\);/);
  assert.match(view, /onClose=\{\(\) => \{[\s\S]*setCreateOpen\(false\);[\s\S]*resetCaseSearch\(\);/);
  assert.match(view, /resetCaseSearch\(\);[\s\S]*setCreateOpen\(true\);[\s\S]*void loadCases\(generationRef\.current\);/);
  assert.match(view, /const seq = \+\+casesSeqRef\.current;[\s\S]*seq !== casesSeqRef\.current/);
  console.log('lab ui tests ok');
} finally {
  await server.close();
}
