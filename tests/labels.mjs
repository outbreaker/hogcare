import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import QRCode from 'qrcode';
import { buildCaseQrUrl } from '../src/features/cases/label-url.js';
import { buildSampleQrUrl } from '../src/features/lab/sample-label-url.js';
import { createLabelQr, isLabelSize, LABEL_SIZES } from '../src/label-print.js';

const url = new URL(buildCaseQrUrl(42, 7, 'https://hogcare.test/pr-36/?discard=1#old'));
assert.equal(url.origin, 'https://hogcare.test');
assert.equal(url.pathname, '/pr-36/');
assert.equal(url.search, '');
assert.deepEqual([...new URLSearchParams(url.hash.slice(1))], [
  ['case', '42'], ['tenant', '7'],
]);
assert.doesNotMatch(url.toString(), /finder|person|token|permission/i);
const sanitized = new URL(buildCaseQrUrl(42, 7, [
  'https://', 'user', ':', 'secret', '@hogcare.test/pr-36/',
].join('')));
assert.equal(sanitized.username, '');
assert.equal(sanitized.password, '');
for (const invalid of [[0, 1], [1, 0], [1.5, 1], [Number.MAX_SAFE_INTEGER + 1, 1]]) {
  assert.throws(() => buildCaseQrUrl(invalid[0], invalid[1], 'https://hogcare.test/'));
}
assert.throws(() => buildCaseQrUrl(1, 1, 'file:///tmp/'));
assert.match(await QRCode.toDataURL(url.toString()), /^data:image\/png;base64,/);

const sampleUrl = new URL(buildSampleQrUrl(81, 7,
  'https://hogcare.test/pr-36/?discard=1#old'));
assert.equal(sampleUrl.origin, 'https://hogcare.test');
assert.equal(sampleUrl.pathname, '/pr-36/');
assert.equal(sampleUrl.search, '');
assert.deepEqual([...new URLSearchParams(sampleUrl.hash.slice(1))], [
  ['sample', '81'], ['tenant', '7'],
]);
assert.doesNotMatch(sampleUrl.toString(), /finder|person|contact|finding|jwt|token/i);
assert.throws(() => buildSampleQrUrl(0, 7, 'https://hogcare.test/'));
assert.throws(() => buildSampleQrUrl(81, 7, 'file:///tmp/'));
assert.match(await QRCode.toDataURL(sampleUrl.toString()), /^data:image\/png;base64,/);

assert.deepEqual(LABEL_SIZES.map(size => size.key), ['gross', 'kompakt']);
assert.ok(isLabelSize('kompakt') && !isLabelSize('riesig'));
assert.equal(await createLabelQr(async () => 'qr-ok', 50), 'qr-ok');
await assert.rejects(createLabelQr(async () => { throw new Error('kaputt'); }, 50), /kaputt/);
await assert.rejects(createLabelQr(() => new Promise(() => {}), 10), /QR-Zeitlimit/);

const component = readFileSync(new URL('../src/features/cases/CasesView.tsx', import.meta.url), 'utf8');
assert.match(component, /QRCode\.toDataURL\(qrUrl/);
assert.match(component, /case-assignments\.php\?tenantId=\$\{tenant\.id\}&caseId=\$\{detailCaseId\}`/);
assert.match(component, /<h2 ref=\{detailHeadingRef\} tabIndex=\{-1\} className=\"sr-only\">Fallakte/);
assert.match(component, /cases-detail/);
assert.match(component, /Fall nicht gefunden oder keine Berechtigung/);
assert.match(component, /setLabelName\('Igel'\)/);
assert.match(component, /setLabelHints\(''\)/);
assert.match(component, /detailError \? <>/);
assert.match(component, /Fall erneut laden/);
assert.match(component, /Etiketten drucken/);
assert.match(component, /Box\/Platz:/);
assert.match(component, /Aufnahme: \{formatDate\(detail\.intakeAt\)\}/);
assert.match(component, /latestWeightGrams \?\? detail\.weightGrams/);
assert.match(component, /Warnung: \{labelHints\.trim\(\)\}/);
assert.match(component, /Etikettengröße/);
assert.match(component, /QR-Code erneut erstellen/);
assert.match(component, /createLabelQr/);
assert.doesNotMatch(component, /\.finder\b/);
const styles = readFileSync(new URL('../src/features/cases/cases.css', import.meta.url), 'utf8');
assert.match(styles, /@media print/);
assert.match(styles, /\.shell:has\(\.cases-label-preview\)>\*{display:none!important}/);
assert.match(styles, /body\.cases-printing-labels \.shell:has\(\.cases-label-preview\) \.content \.cases-print-root/);
assert.match(styles, /\.cases-label-hints\{[^}]*-webkit-line-clamp:4;overflow:hidden/);
assert.match(styles, /width:94mm;height:62mm;overflow:hidden/);
assert.match(styles, /cases-label-preview--kompakt/);
assert.match(styles, /width:62mm;height:42mm;overflow:hidden/);
const app = readFileSync(new URL('../src/App.tsx', import.meta.url), 'utf8');
assert.match(app, /function sampleLinkFromUrl\(\)/);
assert.match(app, /setView\('labor'\)/);
assert.match(app, /sampleLabelLinkDenied/);
assert.match(app, /useCallback\(\(\) => setSampleLabelTarget\(null\), \[\]\)/);
assert.match(app, /linkedSampleId=\{sampleLabelTarget\?\.tenantId === tenant\.id \? sampleLabelTarget\.sampleId : null\}/);
assert.match(app, /function caseLinkFromUrl\(\)/);
assert.match(app, /setView\('faelle'\)/);
assert.match(app, /addEventListener\('hashchange', onHashChange\)/);
assert.match(app, /setLabelTarget\(null\)/);
assert.match(app, /Sie dürfen diese Fallakte nicht öffnen/);
assert.match(app, /!labelLinkDenied && can\(tenant, 'cases\.view_assigned'\)/);
assert.match(app, /can\(tenant, 'cases\.create'\) && <div hidden=\{activeView !== 'fallaufnahme'\}>/);
assert.match(app, /setLabelLinkDenied\(false\);[\s\S]*?navigateToView\(item\.view\)/);

const lab = readFileSync(new URL('../src/features/lab/LabView.tsx', import.meta.url), 'utf8');
assert.match(lab, /label: '1'/);
assert.match(lab, /body\.error \|\| 'Probe nicht gefunden oder keine Berechtigung\.'/);
assert.match(lab, /QRCode\.toDataURL\(labelQrUrl/);
assert.match(lab, /Etikett drucken/);
assert.match(lab, /Anzahl Etiketten/);
assert.match(lab, /label\.labelCode/);
assert.match(lab, /label\.caseNumber/);
assert.match(lab, /label\.sampleTypeLabel/);
assert.match(lab, /Etikettengröße/);
assert.match(lab, /QR-Code erneut erstellen/);
assert.match(lab, /createLabelQr/);
assert.doesNotMatch(lab, /label\.(finding|recommendation|rejectionReason)/);
assert.doesNotMatch(lab, /lastLinkedSampleId/);
assert.match(lab, /!\['abgelehnt', 'storniert'\]\.includes\(sample\.status\)/);
const labStyles = readFileSync(new URL('../src/features/lab/lab.css', import.meta.url), 'utf8');
assert.match(labStyles, /@media print/);
assert.match(labStyles, /overflow-wrap:anywhere/);
assert.match(labStyles, /align-content:start/);
assert.match(labStyles, /width:94mm;height:62mm;overflow:hidden/);
assert.match(labStyles, /\.lab-print-details span\{[^}]*-webkit-line-clamp:2;overflow:hidden/);
assert.match(labStyles, /lab-label-preview--kompakt/);
assert.match(labStyles, /width:62mm;height:42mm;overflow:hidden/);

// Scheibe 4 (#176): Dirty-Rückfrage + Aktionsleiste wie Aufnahme.
assert.match(component, /labelSnapshot/);
assert.doesNotMatch(component, /dirty=\{false\} buttonDisplayMode/);
assert.match(component, /cases-label-actions form-sheet-actions/);
// Copilot-Review #254: Verwerfen stellt den Ausgangsstand wieder
// her, der Entwurf taucht beim Wiederoeffnen nicht wieder auf.
assert.match(component, /function closeLabel\(\)/);
assert.match(component, /JSON\.parse\(labelSnapshot\)/);
assert.match(component, /onClose=\{closeLabel\}/);
assert.match(component, /icon="close" label="Abbrechen"[\s\S]*?form-sheet-cancel-action/);
console.log('label tests ok');
