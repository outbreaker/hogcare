import assert from 'node:assert';
import { readFileSync } from 'node:fs';

const view = readFileSync('src/features/admin/BrandingView.tsx', 'utf8');
const app = readFileSync('src/App.tsx', 'utf8');
const css = readFileSync('src/features/admin/admin.css', 'utf8');

assert.match(view, /api\/branding\.php\?tenantId=/, 'GET branding');
assert.match(view, /method: 'POST'/, 'POST branding');
assert.match(view, /Vereinsname/);
assert.match(view, /Primärfarbe/);
assert.match(view, /kein Upload/);
assert.doesNotMatch(view, /type="file"|confirm\(/, 'kein Upload/confirm');
assert.match(app, /can\(tenant, 'branding\.manage'\)/, 'Gate branding.manage');
assert.match(app, /normalizeBranding\(active\.branding\)/, 'Tenant-Branding angewendet');
// Ohne Zeile (branding null) und nach Logout gilt statisch, nie das
// Branding eines anderen Vereins.
assert.match(app, /branding\?: Branding \| null/, 'branding null typ');
assert.match(app, /active\?\.branding[\s\S]*?: staticBranding/, 'Fallback statisch');
assert.match(app, /setStaticBranding\(loaded\)/, 'statische Basis getrennt');
assert.match(app, /staticBranding=\{staticBranding\}/, 'statische Werte ans Formular');
// Formular: ehrliche Vorbefuellung, Titel aus Vereinsname, Retry, Laengen.
assert.match(view, /noch kein eigenes/, 'ehrlicher Hinweis ohne Zeile');
assert.match(view, /HogCare – \$\{clubName\}/, 'Titel-Default aus Vereinsname');
assert.match(view, /Erneut laden/, 'Ladefehler Retry');
assert.match(view, /maxLength=\{160\}/, 'Vereinsname 160');
assert.match(view, /Untertitel \(darf leer bleiben\)/, 'leere Tagline erlaubt');
assert.match(view, /changed === false/, 'keine Aenderung benannt');
const brandingTs = readFileSync('src/branding.ts', 'utf8');
assert.match(brandingTs, /clubName: text\(raw\.clubName, DEFAULT_BRANDING\.clubName, 160\)/, 'normalize clubName 160');
assert.match(brandingTs, /typeof raw\.tagline === 'string'/, 'leere Tagline bleibt leer');
// FormSheet (#176 Scheibe 6): Leseansicht mit Ausloeser, Formular nur
// im Sheet, Snapshot-Verwerfen, Fehler im Formular, Erfolg schliesst.
assert.match(view, /import FormSheet from '..\/..\/FormSheet'/, 'FormSheet import');
assert.match(view, /buttonDisplayMode\?: ButtonDisplayMode/, 'buttonDisplayMode Prop');
assert.match(view, /icon="edit" mode=\{buttonDisplayMode\}[\s\S]*?label="Branding bearbeiten"/, 'Ausloeser edit');
assert.match(view, /<FormSheet open title="Branding bearbeiten"/, 'Sheet-Titel');
assert.match(view, /dirty=\{sheetDirty\} busy=\{busy\}/, 'dirty/busy ans Sheet');
assert.match(view, /JSON\.stringify\(form\) !== JSON\.stringify\(snapshot\)/, 'dirty gegen Snapshot');
assert.match(view, /setSnapshot\(\{ \.\.\.form, colors: \{ \.\.\.form\.colors \} \}\)/, 'Snapshot beim Oeffnen');
assert.match(view, /if \(snapshot\) setForm\(snapshot\)/, 'Abbrechen verwirft auf Snapshot');
assert.match(view, /setFormError\(''\); setNotice\(''\);\s+setOpen\(true\)/, 'Fehler beim Oeffnen zurueckgesetzt');
assert.match(view, /\{formError && <p className="error" role="alert">\{formError\}<\/p>\}/, 'Fehler im Formular');
assert.match(view, /setOpen\(false\);\s+setNotice\(d\.changed === false/, 'Erfolg schliesst + Notice');
assert.match(view, /icon="save" mode=\{buttonDisplayMode\}[\s\S]*?visibleLabel="Speichern"/, 'Primaer save Speichern');
assert.match(view, /icon="close" className="ghost form-sheet-cancel-action"/, 'Abbrechen leicht rot');
assert.match(view, /closest\('\.form-sheet'\)[\s\S]*?querySelector.*'\.form-sheet-close'/, 'Abbrechen klickt Sheet-Close');
assert.match(view, /className="form-sheet-actions"/, 'Aktionsleiste im Sheet');
// Alle Eingaben (5 Text + Farbwahl + Hex) waehrend busy gesperrt.
assert.equal((view.match(/<input[^>\n]*disabled=\{busy\}/g) ?? []).length, 7,
  'Branding-Eingaben busy gesperrt');
assert.doesNotMatch(view, /<dialog|showModal/, 'kein natives dialog');
assert.match(css, /\.admin-branding\{/);
assert.match(css, /@media\(max-width:640px\)\{\.admin-branding\{grid-template-columns:1fr\}/, 'mobil einspaltig');
assert.match(view, /icon="retry" mode=\{buttonDisplayMode\}[\s\S]*?label="Erneut laden"/, 'Retry IconButton Modus');
assert.doesNotMatch(view, /<button/, 'kein plain button');
assert.match(view, /if \(!form \|\| busy\) return;/, 'Doppel-Submit-Guard');
console.log('branding admin ui tests ok');
