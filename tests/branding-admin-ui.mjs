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
assert.match(css, /\.admin-branding\{/);
assert.match(css, /@media\(max-width:640px\)\{\.admin-branding\{grid-template-columns:1fr\}/, 'mobil einspaltig');
console.log('branding admin ui tests ok');
