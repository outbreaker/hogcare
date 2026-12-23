import { useEffect, useRef, useState } from 'react';

type Health = { status: string; app: string; tenant: string };
type Station = { id: number; slug: string; name: string; code: string };
type Team = { id: number; name: string; teamRole: string };
type Tenant = {
  id: number; slug: string; name: string; role: string;
  roles: string[]; roleLabels: string[]; permissions: string[];
  stations: Station[]; teams: Team[];
};
type User = { id: number; email: string; displayName: string; tenants: Tenant[] };
type AuthResponse = { user: User; csrfToken: string };
type View = 'uebersicht' | 'tagesliste' | 'faelle' | 'teams' | 'verwaltung';

const NAV: { view: View; label: string; icon: string; permission?: string }[] = [
  { view: 'uebersicht', label: 'Übersicht', icon: '⌂' },
  { view: 'tagesliste', label: 'Tagesliste', icon: '☑', permission: 'care.document' },
  { view: 'faelle', label: 'Fälle', icon: '🦔', permission: 'cases.view_assigned' },
  { view: 'teams', label: 'Teams', icon: '👥', permission: 'teams.view_own' },
  { view: 'verwaltung', label: 'Verwaltung', icon: '⚙', permission: 'stations.view' },
];

function can(tenant: Tenant, permission?: string) {
  return !permission || tenant.permissions.includes('*') || tenant.permissions.includes(permission)
    || (permission === 'cases.view_assigned' && tenant.permissions.includes('cases.view_all'))
    || (permission === 'teams.view_own' && tenant.permissions.includes('teams.view'))
    || (permission === 'care.document' && tenant.permissions.includes('cases.view_all'));
}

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
  const [view, setView] = useState<View>('uebersicht');
  const [tenantId, setTenantId] = useState<number | null>(null);
  const [userMenuOpen, setUserMenuOpen] = useState(false);
  const userMenuRef = useRef<HTMLDivElement>(null);
  const userButtonRef = useRef<HTMLButtonElement>(null);

  useEffect(() => {
    if (!userMenuOpen) return;
    function close(event: MouseEvent | KeyboardEvent) {
      if (event instanceof KeyboardEvent && event.key !== 'Escape') return;
      if (event instanceof MouseEvent && userMenuRef.current?.contains(event.target as Node)) return;
      setUserMenuOpen(false);
      if (event instanceof KeyboardEvent) userButtonRef.current?.focus();
    }
    document.addEventListener('mousedown', close);
    document.addEventListener('keydown', close);
    return () => {
      document.removeEventListener('mousedown', close);
      document.removeEventListener('keydown', close);
    };
  }, [userMenuOpen]);

  useEffect(() => {
    fetch('api/health.php').then(r => { if (!r.ok) throw new Error('API nicht erreichbar'); return r.json(); })
      .then(setHealth).catch(() => setHealthError('Die Demo-API ist gerade nicht erreichbar.'));
    fetch('api/me.php').then(async r => {
      if (r.status === 401) return null;
      if (!r.ok) throw new Error('Sitzung konnte nicht geprüft werden.');
      return r.json() as Promise<AuthResponse>;
    }).then(data => {
      if (data) { setUser(data.user); setCsrfToken(data.csrfToken); setTenantId(data.user.tenants[0]?.id ?? null); }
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
      setTenantId(data.user.tenants[0]?.id ?? null);
      setPassword('');
    } catch (error) {
      setAuthError(error instanceof Error ? error.message : 'Anmeldung fehlgeschlagen.');
    } finally {
      setSubmitting(false);
    }
  }

  async function logout() {
    if (submitting) return;
    setUserMenuOpen(false);
    setSubmitting(true);
    setAuthError('');
    const finishLogout = () => {
      setUser(null);
      setCsrfToken('');
      setTenantId(null);
      setPassword('');
      setView('uebersicht');
    };
    const requestLogout = (token: string) => fetch('api/logout.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-HogCare-Request': '1', 'X-CSRF-Token': token },
      body: '{}',
    });
    try {
      let response = await requestLogout(csrfToken);
      // 401 heißt: Sitzung ist bereits weg (z. B. Doppelklick/zweiter Tab) –
      // das ist eine erfolgreiche Abmeldung, kein Fehler.
      if (response.ok || response.status === 401) { finishLogout(); return; }
      const data = await response.json().catch(() => ({}));
      if (response.status === 403 && data.code === 'csrf_invalid') {
        // CSRF-Token veraltet (z. B. Login in anderem Tab): Sitzung prüfen,
        // frisches Token holen und genau einmal erneut abmelden.
        const me = await fetch('api/me.php');
        if (me.status === 401) { finishLogout(); return; }
        if (me.ok) {
          const fresh = await me.json().catch(() => null) as AuthResponse | null;
          if (fresh?.csrfToken) {
            setCsrfToken(fresh.csrfToken);
            response = await requestLogout(fresh.csrfToken);
            if (response.ok || response.status === 401) { finishLogout(); return; }
          }
        }
      }
      throw new Error('Abmeldung fehlgeschlagen. Bitte laden Sie die Seite neu.');
    } catch (error) {
      // Antwort kann verloren gehen, obwohl der Server die Sitzung bereits
      // widerrufen hat: dann zeigt me.php 401 und die UI meldet korrekt ab.
      const me = await fetch('api/me.php').catch(() => null);
      if (me?.status === 401) { finishLogout(); return; }
      setAuthError(error instanceof Error ? error.message : 'Abmeldung fehlgeschlagen.');
    } finally {
      setSubmitting(false);
    }
  }

  if (!user) {
    return <main className="login-main">
      <header><p className="eyebrow">HogCare</p><h1>Demo e.V.</h1><p>Die Igelstations-Verwaltung für Station, Innen- und Außenpäppler, Labor und Tierarzt.</p></header>
      <section aria-live="polite">
        <h2>Systemstatus</h2>
        {health ? <p className="ok">Bereit: {health.app} für {health.tenant} ({health.status})</p> : healthError ? <p className="error">{healthError}</p> : <p>Prüfe Verbindung …</p>}
      </section>
      <section aria-live="polite">
        <h2>Anmelden</h2>
        {authLoading ? <p>Prüfe Sitzung …</p> : <form onSubmit={login}>
          <label>E-Mail<input type="email" autoComplete="username" required value={email} onChange={e => setEmail(e.target.value)} /></label>
          <label>Passwort<input type="password" autoComplete="current-password" required value={password} onChange={e => setPassword(e.target.value)} /></label>
          <button type="submit" disabled={submitting}>{submitting ? 'Anmeldung läuft …' : 'Anmelden'}</button>
        </form>}
        {authError && <p className="error" role="alert">{authError}</p>}
      </section>
    </main>;
  }

  const tenant = user.tenants.find(t => t.id === tenantId) ?? user.tenants[0];
  const nav = NAV.filter(item => can(tenant, item.permission));
  const activeView = nav.some(item => item.view === view) ? view : 'uebersicht';
  const station = tenant.stations[0];

  return <div className="shell">
    <aside className="sidebar">
      <div className="brand"><span className="brand-mark" aria-hidden="true">🦔</span>
        <div><strong>HogCare</strong><span>{tenant.name}</span></div></div>
      <nav aria-label="Hauptnavigation">
        {nav.map(item => <button key={item.view} type="button"
          className={activeView === item.view ? 'nav-item active' : 'nav-item'}
          aria-current={activeView === item.view ? 'page' : undefined}
          onClick={() => setView(item.view)}>
          <span aria-hidden="true">{item.icon}</span>{item.label}</button>)}
      </nav>
      <div className="sidebar-user">
        <strong>{user.displayName}</strong>
        <span>{tenant.roleLabels.join(', ') || 'Mitglied'}</span>
      </div>
    </aside>
    <div className="content">
      <header className="topbar">
        <div><p className="eyebrow">{station ? `${station.name} · ${station.code}` : tenant.name}</p>
          <h1>{NAV.find(item => item.view === activeView)?.label}</h1></div>
        <div className="topbar-actions">
          {user.tenants.length > 1 && <label className="tenant-select">Verein
            <select value={tenant.id} onChange={e => { setTenantId(Number(e.target.value)); setView('uebersicht'); }}>
              {user.tenants.map(t => <option key={t.id} value={t.id}>{t.name}</option>)}
            </select></label>}
          <div className="user-menu" ref={userMenuRef}>
            <button type="button" className="user-button" ref={userButtonRef} aria-label={`Kontomenü für ${user.displayName} öffnen`}
              aria-haspopup="menu" aria-expanded={userMenuOpen} aria-controls="user-menu"
              onClick={() => setUserMenuOpen(open => !open)}>
              <span aria-hidden="true">👤⌄</span>
            </button>
            {userMenuOpen && <div id="user-menu" className="user-dropdown" role="menu" aria-label="Benutzermenü">
              <div className="user-dropdown-head">
                <strong>{user.displayName}</strong>
                <span>{user.email}</span>
                <span>{tenant.roleLabels.join(', ') || 'Mitglied'}</span>
              </div>
              {/* Spätere User-Funktionen hier ergänzen: Profil, Meine Plätze, Einstellungen. */}
              <button type="button" role="menuitem" onClick={logout} disabled={submitting}>
                {submitting ? 'Abmeldung läuft …' : 'Abmelden'}
              </button>
            </div>}
          </div>
        </div>
      </header>
      {authError && <p className="error" role="alert">{authError}</p>}
      {activeView === 'uebersicht' && <>
        <div className="cards">
          <section className="card"><h2>Station</h2>
            <p className="big">{station?.name ?? 'Keine Station'}</p>
            <p>Stationskürzel für Fallnummern: <strong>{station?.code ?? '–'}</strong></p></section>
          <section className="card"><h2>Meine Rollen</h2>
            <p className="big">{tenant.roleLabels.join(', ') || 'Mitglied'}</p>
            <p>Mehrfachrollen sind möglich, Rechte prüft das Backend.</p></section>
          <section className="card"><h2>Meine Teams</h2>
            <p className="big">{tenant.teams.length}</p>
            <p>{tenant.teams.map(t => t.name).join(', ') || 'Noch keinem Team zugeordnet.'}</p></section>
          <section className="card"><h2>Systemstatus</h2>
            <p className="big">{health ? 'Bereit' : 'Prüfe …'}</p>
            <p>{health ? `${health.app} für ${health.tenant} (${health.status})` : healthError || 'Verbindung wird geprüft.'}</p></section>
        </div>
        <section className="card"><h2>Nächste Schritte</h2>
          <ul><li>Fallaufnahme mit Finder und Fundort</li><li>Tagesliste und Aufgaben</li><li>Fallakte mit Verlauf, Gewicht und Fütterung</li></ul></section>
      </>}
      {activeView === 'tagesliste' && <section className="card empty"><h2>Tagesliste</h2>
        <p>Noch keine Aufgaben für heute. Die Tagesliste entsteht mit der Fallakte.</p></section>}
      {activeView === 'faelle' && <section className="card empty"><h2>Fälle</h2>
        <p>Noch keine Fälle sichtbar. Päppler sehen nur zugeordnete Fälle, Station und Leitung alle.</p></section>}
      {activeView === 'teams' && <section className="card"><h2>Teams</h2>
        {tenant.teams.length === 0 ? <p>Noch keinem Team zugeordnet. Teams sind unabhängig von Rollen und können stationsübergreifend sein.</p>
          : <ul className="rows">{tenant.teams.map(team => <li key={team.id}><strong>{team.name}</strong>
            <span>{team.teamRole === 'leader' ? 'Teamleiter' : team.teamRole === 'deputy' ? 'Stellvertreter' : 'Mitglied'}</span></li>)}</ul>}
      </section>}
      {activeView === 'verwaltung' && <>
        <section className="card"><h2>Stationen</h2>
          <ul className="rows">{tenant.stations.map(s => <li key={s.id}><strong>{s.name}</strong><span>Kürzel {s.code}</span></li>)}</ul></section>
        <section className="card"><h2>Rollen</h2>
          <p>Admin, Stationsleitung, Stationspersonal, Innenpäppler, Außenpäppler, Labor und Tierarzt.
          Die Berechtigungsmatrix wird serverseitig geprüft.</p></section>
      </>}
    </div>
    <nav className="bottom-nav" aria-label="Hauptnavigation mobil">
      {nav.map(item => <button key={item.view} type="button"
        className={activeView === item.view ? 'active' : ''}
        aria-current={activeView === item.view ? 'page' : undefined}
        onClick={() => setView(item.view)}>
        <span aria-hidden="true">{item.icon}</span>{item.label}</button>)}
    </nav>
  </div>;
}
