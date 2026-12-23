import assert from 'node:assert';
import { existsSync, readFileSync } from 'node:fs';

// Zentrale Konfiguration: Demo e.V., keine echten Daten, gültige Farben.
const config = JSON.parse(readFileSync('public/branding/branding.json', 'utf8'));
assert.equal(config.clubName, 'Demo e.V.');
assert.equal(config.productName, 'HogCare');
assert.match(config.title, /HogCare/);
for (const key of ['primary', 'dark', 'accent', 'border', 'background']) {
  assert.match(config.colors[key], /^#[0-9a-f]{6}$/i, `Farbe ${key}`);
}
assert.match(config.logo, /^branding\/[A-Za-z0-9._-]+\.(svg|png|jpg|jpeg|webp)$/i);
assert.ok(existsSync(`public/${config.logo}`), 'Logo-Datei im Branding-Ordner');
assert.ok(existsSync('public/branding/README.md'), 'Branding-Anleitung');

// Frontend nutzt die Konfiguration statt hartkodierter Demo-Texte.
const app = readFileSync('src/App.tsx', 'utf8');
assert.match(app, /loadBranding\(\)/);
assert.match(app, /applyBranding\(loaded\)/);
assert.match(app, /<h1>\{branding\.clubName\}<\/h1>/);
assert.match(app, /branding\.tagline/);
assert.match(app, /src=\{branding\.logo\}/);
assert.doesNotMatch(app, /<h1>Demo e\.V\.<\/h1>/);

// Validierung/Fallback: nur Hex-Farben, Logo nur im Branding-Ordner.
const branding = readFileSync('src/branding.ts', 'utf8');
assert.match(branding, /DEFAULT_BRANDING/);
assert.match(branding, /clubName: 'Demo e\.V\.'/);
assert.match(branding, /\/\^#\[0-9a-f\]\{6\}\$\/i/);
assert.match(branding, /branding\\\//);
assert.match(branding, /document\.title = branding\.title/);
assert.match(branding, /--brand-primary/);

// Theme: CSS-Variablen kommen aus dem Branding, Demo-Farben als Fallback.
const styles = readFileSync('src/styles.css', 'utf8');
assert.match(styles, /--green:var\(--brand-primary\)/);
assert.match(styles, /--lime:var\(--brand-accent\)/);
assert.match(styles, /\.brand-logo\{/);
assert.match(styles, /\.login-logo\{/);

// Health-API liest dieselbe zentrale Datei (keine zweite Namensquelle).
const health = readFileSync('public/api/health.php', 'utf8');
assert.match(health, /branding\/branding\.json/);
assert.match(health, /'Demo e\.V\.'/);
console.log('branding ok');
