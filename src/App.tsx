import { useEffect, useState } from 'react';
type Health = { status: string; app: string; tenant: string };
type Tenant = { id: number; slug: string; name: string; role: string };
type User = { id: number; email: string; displayName: string; tenants: Tenant[] };
type AuthResponse = { user: User; csrfToken: string };

export default function App() {
  const [health, setHealth] = useState<Health | null>(null);
  const [healthError, setHealthError] = useState('');
  const [user, setUser] = useState<User | null>(null);
  const [csrfToken, setCsrfToken] = useState('');
  const [authLoading, setAuthLoading] = useState(true);
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [authError, setAuthError] = useState('');
  const [submitting, setSubmitting] = useState(false);

  useEffect(() => {
    fetch('api/health.php').then(r => { if (!r.ok) throw new Error('API nicht erreichbar'); return r.json(); })
      .then(setHealth).catch(() => setHealthError('Die Demo-API ist gerade nicht erreichbar.'));
    fetch('api/me.php').then(async r => {
      if (r.status === 401) return null;
      if (!r.ok) throw new Error('Sitzung konnte nicht geprüft werden.');
      return r.json() as Promise<AuthResponse>;
    }).then(data => {
      if (data) { setUser(data.user); setCsrfToken(data.csrfToken); }
    }).catch(() => setAuthError('Die Anmeldung ist gerade nicht erreichbar.'))
      .finally(() => setAuthLoading(false));
  }, []);

  async function login(event: React.FormEvent) {
    event.preventDefault();
    setSubmitting(true);
    setAuthError('');
    try {
      const response = await fetch('api/login.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-HogCare-Request': '1' },
        body: JSON.stringify({ email, password }),
      });
      const data = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(data.error || 'Anmeldung fehlgeschlagen.');
      setUser(data.user);
      setCsrfToken(data.csrfToken);
      setPassword('');
    } catch (error) {
      setAuthError(error instanceof Error ? error.message : 'Anmeldung fehlgeschlagen.');
    } finally {
      setSubmitting(false);
    }
  }

  async function logout() {
    setSubmitting(true);
    setAuthError('');
    try {
      const response = await fetch('api/logout.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-HogCare-Request': '1', 'X-CSRF-Token': csrfToken },
        body: '{}',
      });
      if (!response.ok) throw new Error('Abmeldung fehlgeschlagen. Bitte laden Sie die Seite neu.');
      setUser(null);
      setCsrfToken('');
    } catch (error) {
      setAuthError(error instanceof Error ? error.message : 'Abmeldung fehlgeschlagen.');
    } finally {
      setSubmitting(false);
    }
  }

  return <main>
    <header><p className="eyebrow">HogCare</p><h1>Demo e.V.</h1><p>Grundgerüst für die Igelstations-Verwaltung. Fachfunktionen folgen in den nächsten Issues.</p></header>
    <section aria-live="polite">
      <h2>Systemstatus</h2>
      {health ? <p className="ok">Bereit: {health.app} für {health.tenant} ({health.status})</p> : healthError ? <p className="error">{healthError}</p> : <p>Prüfe Verbindung …</p>}
    </section>
    <section aria-live="polite">
      <h2>{user ? 'Angemeldet' : 'Anmelden'}</h2>
      {authLoading ? <p>Prüfe Sitzung …</p> : user ? <>
        <p className="ok">{user.displayName} ({user.email})</p>
        <ul>{user.tenants.map(tenant => <li key={tenant.id}>{tenant.name} – {tenant.role}</li>)}</ul>
        <button type="button" onClick={logout} disabled={submitting}>Abmelden</button>
      </> : <form onSubmit={login}>
        <label>E-Mail<input type="email" autoComplete="username" required value={email} onChange={e => setEmail(e.target.value)} /></label>
        <label>Passwort<input type="password" autoComplete="current-password" required value={password} onChange={e => setPassword(e.target.value)} /></label>
        <button type="submit" disabled={submitting}>{submitting ? 'Anmeldung läuft …' : 'Anmelden'}</button>
      </form>}
      {authError && <p className="error" role="alert">{authError}</p>}
    </section>
    <section><h2>Nächste Schritte</h2><ul><li>Auth und Rollen</li><li>Teams und Zuweisungen</li><li>Fallakte und Tagesliste</li></ul></section>
  </main>;
}
