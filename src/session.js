// Zentrale Behandlung abgelaufener/ungueltiger Sitzungen (Issue #14,
// Session-401-Slice). Viele Komponenten rufen die API direkt per fetch
// auf; ohne zentrale Behandlung zeigte die angemeldete Shell lokale
// Fehler wie "Bitte melden Sie sich an.", obwohl die Sitzung weg war.
// Der Interceptor beobachtet alle Same-Origin-API-Antworten und meldet
// ein echtes Session-401 per Event an die App, die dann sauber zur
// Anmeldung zurueckkehrt. Die Antwort selbst bleibt unveraendert, damit
// aufrufender Code sein bisheriges Fehlerverhalten behaelt.

export const SESSION_EXPIRED_EVENT = 'hogcare:session-expired';

// 401 dieser Endpunkte bedeutet nicht "Sitzung abgelaufen":
// login.php = falsche Zugangsdaten, password-reset.php und
// invitation-accept.php = Token-Fehler ohne Sitzung, health.php ist
// oeffentlich, logout.php behandelt die App selbst als Erfolg.
const NON_SESSION_401_ENDPOINTS = new Set([
  'login.php',
  'logout.php',
  'password-reset.php',
  'invitation-accept.php',
  'health.php',
]);

/**
 * Entscheidet, ob eine API-Antwort ein Session-401 ist.
 * @param {string} url Request-URL (relativ oder absolut)
 * @param {number} status HTTP-Status
 * @param {string|null|undefined} code `code` aus dem JSON-Body, falls vorhanden
 * @param {string} base Basis-URL der Seite (fuer relative URLs/Origin)
 */
export function isSessionExpiredResponse(url, status, code, base) {
  if (status !== 401) return false;
  // Gueltige Sitzung ohne aktiven Verein: me.php antwortet 401 mit
  // diesem Code plus Identitaet/CSRF. Das ist kein Ablauf, die App
  // zeigt dafuer eine eigene Ansicht.
  if (code === 'tenantless_session') return false;
  let parsed;
  try {
    parsed = new URL(url, base);
  } catch {
    return false;
  }
  // Nur eigene API: fremde Origins koennen 401 aus anderen Gruenden
  // liefern und duerfen die Sitzung nicht beenden.
  let baseUrl;
  try {
    baseUrl = new URL(base);
  } catch {
    return false;
  }
  if (parsed.origin !== baseUrl.origin) return false;
  const match = parsed.pathname.match(/(?:^|\/)api\/([^/]+\.php)$/);
  if (!match) return false;
  return !NON_SESSION_401_ENDPOINTS.has(match[1]);
}

const INSTALLED = Symbol.for('hogcare.sessionFetchInstalled');

/**
 * Installiert den Fetch-Interceptor genau einmal auf dem Fenster.
 * Meldet Session-401 als CustomEvent mit `detail.startedAt`
 * (Request-Start), damit die App veraltete Requests aus der Zeit vor
 * einer erneuten Anmeldung ignorieren kann.
 */
export function installSessionExpiryFetch(win) {
  if (!win || typeof win.fetch !== 'function' || win[INSTALLED]) return false;
  const originalFetch = win.fetch.bind(win);
  win[INSTALLED] = true;
  win.fetch = async (...args) => {
    const startedAt = Date.now();
    const response = await originalFetch(...args);
    if (response.status === 401) {
      const input = args[0];
      // fetch akzeptiert String, Request und URL; URL traegt href,
      // Request traegt url.
      const url = typeof input === 'string'
        ? input
        : typeof input?.href === 'string' ? input.href : input?.url ?? '';
      // Code aus einer Kopie lesen, Original-Body bleibt fuer den
      // Aufrufer ungelesen. Nicht-JSON (z. B. Proxy-401) zaehlt als
      // Session-401, ausser bei den ausgenommenen Endpunkten.
      let code = null;
      try {
        const data = await response.clone().json();
        if (data && typeof data.code === 'string') code = data.code;
      } catch {
        code = null;
      }
      if (isSessionExpiredResponse(url, response.status, code, win.location.href)) {
        win.dispatchEvent(new win.CustomEvent(SESSION_EXPIRED_EVENT, {
          detail: { startedAt },
        }));
      }
    }
    return response;
  };
  return true;
}
