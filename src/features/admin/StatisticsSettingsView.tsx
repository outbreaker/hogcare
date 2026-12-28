import { useEffect, useState } from 'react';
import './admin.css';

// Statistik-Sichtbarkeit je Verein (Issue #160): nur Admin
// (statistics.configure) stellt ein, welche Rollen die Statistik
// sehen; Default Admin + Stationsleitung, Admin immer (Checkbox
// fest gesetzt). Der Server prüft erneut, fremde Vereine 404,
// andere Rollen 403. Nach dem Speichern lädt die App die
// Berechtigungen neu, damit Navigation/API übereinstimmen.
export type StatisticsRole = { key: string; label: string };

export const DEFAULT_STATISTICS_ROLES = ['admin', 'stationsleitung'];

/** Rolle an-/abwählen; Admin bleibt immer enthalten. */
export function toggleStatisticsRole(selected: string[], role: string): string[] {
  if (role === 'admin') return selected.includes('admin') ? selected : ['admin', ...selected];
  return selected.includes(role)
    ? selected.filter(r => r !== role)
    : [...selected, role];
}

export default function StatisticsSettingsView({ tenantId, csrfToken, onSaved }: {
  tenantId: number; csrfToken: string; onSaved: () => void;
}) {
  const [roles, setRoles] = useState<string[] | null>(null);
  const [available, setAvailable] = useState<StatisticsRole[]>([]);
  const [isDefault, setIsDefault] = useState(true);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState('');
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState(false);

  async function load() {
    setLoading(true); setLoadError('');
    try {
      const r = await fetch(`api/statistics-settings.php?tenantId=${tenantId}`);
      const d = await r.json().catch(() => ({}));
      if (!r.ok) throw new Error(d.error || 'Statistik-Einstellungen konnten nicht geladen werden.');
      setRoles(Array.isArray(d.roles) ? d.roles : DEFAULT_STATISTICS_ROLES);
      setAvailable(Array.isArray(d.availableRoles) ? d.availableRoles : []);
      setIsDefault(d.isDefault !== false);
    } catch (e) {
      setLoadError(e instanceof Error ? e.message : 'Statistik-Einstellungen konnten nicht geladen werden.');
    } finally { setLoading(false); }
  }
  useEffect(() => { void load(); }, [tenantId]);

  async function save(body: { roles: string[] } | { reset: true }, doneText: string) {
    setBusy(true); setError(''); setNotice('');
    try {
      const r = await fetch('api/statistics-settings.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-HogCare-Request': '1', 'X-CSRF-Token': csrfToken },
        body: JSON.stringify({ tenantId, ...body }),
      });
      const d = await r.json().catch(() => ({}));
      if (!r.ok) throw new Error(d.error || 'Statistik-Einstellungen konnten nicht gespeichert werden.');
      setRoles(Array.isArray(d.roles) ? d.roles : DEFAULT_STATISTICS_ROLES);
      setIsDefault(d.isDefault !== false);
      setNotice(d.changed === false
        ? 'Keine Änderung – die Einstellung war bereits so gespeichert.'
        : doneText);
      onSaved();
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Statistik-Einstellungen konnten nicht gespeichert werden.');
    } finally { setBusy(false); }
  }

  return <section className="card" aria-live="polite">
    <h2>Statistik-Sichtbarkeit</h2>
    <p>Welche Rollen dieses Vereins die Statistik sehen dürfen.
      Standard ist Admin und Stationsleitung; nur ein Admin darf
      das ändern, und Admin behält immer Zugriff. Auch
      freigeschaltete Rollen erhalten in der Statistik niemals
      Finder- oder Kontaktdaten.</p>
    {loadError && <>
      <p className="error" role="alert">{loadError}</p>
      <div className="admin-actions">
        <button type="button" disabled={loading} onClick={() => void load()}>
          Erneut laden</button>
      </div>
    </>}
    {error && <p className="error" role="alert">{error}</p>}
    {notice && <p className="ok" role="status">{notice}</p>}
    {!roles
      ? (!loadError && <p>Statistik-Einstellungen werden geladen …</p>)
      : <form className="admin-statistics-settings" onSubmit={event => {
          event.preventDefault();
          void save({ roles }, 'Statistik-Sichtbarkeit wurde gespeichert.');
        }}>
        <fieldset>
          <legend>Rollen mit Statistik-Zugriff{isDefault ? ' (Standard)' : ''}</legend>
          {available.map(({ key, label }) => <label key={key}
            className="admin-statistics-role">
            <input type="checkbox" checked={key === 'admin' || roles.includes(key)}
              disabled={key === 'admin' || busy}
              onChange={() => setRoles(current => current
                ? toggleStatisticsRole(current, key) : current)} />
            <span>{label}{key === 'admin' ? ' (immer)' : ''}</span>
          </label>)}
        </fieldset>
        <div className="admin-actions">
          <button type="submit" disabled={busy}>Sichtbarkeit speichern</button>
          <button type="button" disabled={busy}
            onClick={() => void save({ reset: true },
              'Auf Standard zurückgesetzt: Admin und Stationsleitung.')}>
            Auf Default zurücksetzen</button>
        </div>
      </form>}
  </section>;
}
