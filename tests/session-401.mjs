import assert from 'node:assert';
import { readFileSync } from 'node:fs';
import {
  SESSION_EXPIRED_EVENT, installSessionExpiryFetch, isSessionExpiredResponse,
} from '../src/session.js';

const base = 'https://hogcare.test.outbreaker.org/pr-149/';

// Echtes Session-401 auf geschuetzten Endpunkten, relativ und absolut.
assert.equal(isSessionExpiredResponse('api/cases.php?tenantId=1', 401, null, base), true);
assert.equal(isSessionExpiredResponse('api/me.php', 401, null, base), true);
assert.equal(isSessionExpiredResponse(
  'https://hogcare.test.outbreaker.org/pr-149/api/lab.php', 401, undefined, base), true);

// Kein Session-401: andere Status, oeffentliche/Token-Endpunkte,
// falsche Zugangsdaten, Logout, tenantlose gueltige Sitzung.
assert.equal(isSessionExpiredResponse('api/cases.php', 403, null, base), false);
assert.equal(isSessionExpiredResponse('api/cases.php', 200, null, base), false);
assert.equal(isSessionExpiredResponse('api/login.php', 401, null, base), false);
assert.equal(isSessionExpiredResponse('api/logout.php', 401, null, base), false);
assert.equal(isSessionExpiredResponse('api/password-reset.php', 401, null, base), false);
assert.equal(isSessionExpiredResponse('api/invitation-accept.php', 401, null, base), false);
assert.equal(isSessionExpiredResponse('api/health.php', 401, null, base), false);
assert.equal(isSessionExpiredResponse('api/me.php', 401, 'tenantless_session', base), false);

// Keine eigene API: fremde Origin, Nicht-API-Pfade, kaputte URL.
assert.equal(isSessionExpiredResponse('https://example.org/api/cases.php', 401, null, base), false);
assert.equal(isSessionExpiredResponse('branding/branding.json', 401, null, base), false);
assert.equal(isSessionExpiredResponse('apiary/cases.php', 401, null, base), false);
assert.equal(isSessionExpiredResponse('api/cases.php/extra', 401, null, base), false);

// Interceptor: Event nur bei Session-401, Antwort unveraendert lesbar,
// Installation idempotent.
function fakeWindow(responses) {
  const listeners = new Map();
  return {
    location: { href: base },
    CustomEvent: class { constructor(type, init) { this.type = type; this.detail = init?.detail; } },
    addEventListener(type, fn) { listeners.set(type, fn); },
    dispatchEvent(event) { listeners.get(event.type)?.(event); return true; },
    fetch: async () => responses.shift(),
    events: [],
    listen() {
      this.addEventListener(SESSION_EXPIRED_EVENT, e => this.events.push(e));
    },
  };
}
const jsonResponse = (status, body) => new Response(JSON.stringify(body), {
  status, headers: { 'Content-Type': 'application/json' },
});

const win = fakeWindow([
  jsonResponse(401, { error: 'Bitte melden Sie sich an.' }),
  jsonResponse(401, { code: 'tenantless_session', email: 'demo@example.org' }),
  jsonResponse(401, { error: 'E-Mail oder Passwort ist nicht korrekt.' }),
  jsonResponse(200, { ok: true }),
  new Response('<html>proxy</html>', { status: 401 }),
]);
win.listen();
assert.equal(installSessionExpiryFetch(win), true);
assert.equal(installSessionExpiryFetch(win), false);

let response = await win.fetch('api/tasks.php?tenantId=1');
assert.equal(response.status, 401);
assert.equal((await response.json()).error, 'Bitte melden Sie sich an.');
assert.equal(win.events.length, 1);
assert.equal(typeof win.events[0].detail.startedAt, 'number');

await win.fetch('api/me.php');
await win.fetch('api/login.php', { method: 'POST' });
await win.fetch('api/me.php');
assert.equal(win.events.length, 1);

// Nicht-JSON-401 (z. B. Proxy) auf geschuetztem Endpunkt zaehlt auch.
await win.fetch('api/cases.php', { method: 'POST' });
assert.equal(win.events.length, 2);

// Request-Objekt statt String wird ebenfalls erkannt.
const win2 = fakeWindow([jsonResponse(401, { error: 'Bitte melden Sie sich an.' })]);
win2.listen();
installSessionExpiryFetch(win2);
await win2.fetch(new Request('https://hogcare.test.outbreaker.org/pr-149/api/lab.php'));
assert.equal(win2.events.length, 1);

// URL-Objekt statt String wird ebenfalls erkannt, ausgenommene
// Endpunkte bleiben auch als URL ausgenommen.
const win3 = fakeWindow([
  jsonResponse(401, { error: 'Bitte melden Sie sich an.' }),
  jsonResponse(401, { error: 'E-Mail oder Passwort ist nicht korrekt.' }),
]);
win3.listen();
installSessionExpiryFetch(win3);
await win3.fetch(new URL('api/cases.php', base));
assert.equal(win3.events.length, 1);
await win3.fetch(new URL('api/login.php', base), { method: 'POST' });
assert.equal(win3.events.length, 1);

// App-Anbindung: Handler vorhanden, veraltete Requests werden
// ignoriert (Gleichstand zaehlt als veraltet, Millisekunden-
// aufloesung von Date.now()), Interceptor vor dem Render installiert.
const app = readFileSync(new URL('../src/App.tsx', import.meta.url), 'utf8');
assert.match(app, /SESSION_EXPIRED_EVENT/);
assert.match(app, /Ihre Sitzung ist abgelaufen\. Bitte melden Sie sich erneut an\./);
assert.match(app, /startedAt <= sessionEstablishedAtRef\.current/);
const main = readFileSync(new URL('../src/main.tsx', import.meta.url), 'utf8');
assert.ok(main.indexOf('installSessionExpiryFetch(window)') <
  main.indexOf('createRoot('), 'Interceptor vor erstem Render');

console.log('session-401 ok');
