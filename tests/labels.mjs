import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import QRCode from 'qrcode';
import { buildCaseQrUrl } from '../src/features/cases/label-url.js';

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

const component = readFileSync(new URL('../src/features/cases/CasesView.tsx', import.meta.url), 'utf8');
assert.match(component, /QRCode\.toDataURL\(qrUrl/);
assert.match(component, /case-assignments\.php\?tenantId=\$\{tenant\.id\}&caseId=\$\{selectedId\}`/);
assert.match(component, /<h3>Fallakte<\/h3>/);
assert.match(component, /cases-detail/);
assert.match(component, /Fall nicht gefunden oder keine Berechtigung/);
assert.match(component, /setLabelName\('Igel'\)/);
assert.match(component, /setLabelHints\(''\)/);
assert.match(component, /detailError \? <>/);
assert.match(component, /Fall erneut laden/);
assert.match(component, /Etiketten drucken/);
assert.doesNotMatch(component, /\.finder\b/);
const styles = readFileSync(new URL('../src/features/cases/cases.css', import.meta.url), 'utf8');
assert.match(styles, /@media print/);
assert.match(styles, /\.shell:has\(\.cases-label-preview\)>\*{display:none!important}/);
assert.match(styles, /\.shell:has\(\.cases-label-preview\) \.content>\.cases-print-root/);
assert.match(styles, /-webkit-line-clamp:2/);
const app = readFileSync(new URL('../src/App.tsx', import.meta.url), 'utf8');
assert.match(app, /function caseLinkFromUrl\(\)/);
assert.match(app, /setView\('faelle'\)/);
assert.match(app, /addEventListener\('hashchange', onHashChange\)/);
assert.match(app, /setLabelTarget\(null\)/);
assert.match(app, /Sie dürfen diese Fallakte nicht öffnen/);
assert.match(app, /!labelLinkDenied && can\(tenant, 'cases\.view_assigned'\)/);
assert.match(app, /!labelLinkDenied && \(can\(tenant, 'cases\.create'\)/);
assert.match(app, /setLabelLinkDenied\(false\); setView\(item\.view\)/);

console.log('label tests ok');
