import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createServer } from 'vite';

// Sichtbarkeits-Hinweis (#19): Zusatzrollen-Kontext erklaeren, ohne
// Finder-Daten oder neue Rechte.
const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
try {
  const { visibilityHint, labStatusClass, isOpenLabSample, splitLabSamples, labAnimalLabel } = await server.ssrLoadModule('/src/features/lab/LabView.tsx');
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
  assert.match(view, /aria-pressed/);
  assert.doesNotMatch(view, /finderName|findLocation|finderContact|contactPerson/);
  const css = readFileSync(new URL('../src/features/lab/lab.css', import.meta.url), 'utf8');
  assert.match(css, /\.lab-create-form\{max-width:none/);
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
  console.log('lab ui tests ok');
} finally {
  await server.close();
}
