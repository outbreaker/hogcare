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
// Produktname/Titel ohne HogCare fallen auf Demo-Werte zurueck.
assert.match(branding, /\/hogcare\/i\.test\(productName\)/);
assert.match(branding, /\/hogcare\/i\.test\(title\)/);
assert.match(app, /login-logo-fallback/);
assert.match(branding, /--brand-primary/);
// Kontrast-Gate: Palette nur bei lesbaren Textpaaren (WCAG 4.5:1 bzw.
// Fokus-Ring 3:1), sonst Demo-Palette – kein Weiß auf Weiß per Fork-Farbe.
assert.match(branding, /function readableColors/);
assert.match(branding, /\['#ffffff', colors\.primary, 4\.5\]/);
assert.match(branding, /\[colors\.dark, colors\.accent, 4\.5\]/);
assert.match(branding, /readableColors\(parsedColors\) \? parsedColors : \{ \.\.\.DEFAULT_BRANDING\.colors \}/);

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
assert.match(health, /stripos\(\$clean, 'hogcare'\)/);
// Health-API nutzt dieselben Limits wie das Frontend (productName 40,
// clubName 160 wie tenants.name), sonst meldet sie einen anderen
// Namen als Login/Sidebar.
assert.match(health, /'productName' => \[&\$app, 40\]/);
assert.match(health, /'clubName' => \[&\$tenant, 160\]/);
// Deploy-Artefakt: Branding-Dateien sind freigegeben, die Anleitung
// bleibt im Repo und wird nicht deployed (Preview-Deploy #90).
const guard = readFileSync('scripts/check-deploy-artifact.sh', 'utf8');
assert.match(guard, /api\|assets\|branding/);
assert.match(guard, /branding\/branding\.json/);
// Remote-Allowlist muss synchron sein, sonst bricht der naechste
// Main-Deploy an den bereits deployten Branding-Dateien ab.
const remoteGuard = readFileSync('scripts/check-remote-files.sh', 'utf8');
assert.match(remoteGuard, /branding\/branding\.json\|branding\/\*\.svg/);
const packaging = readFileSync('scripts/package.sh', 'utf8');
assert.match(packaging, /rm -f dist-package\/branding\/README\.md/);
console.log('branding ok');
