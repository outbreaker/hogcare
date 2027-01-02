import { useEffect, useMemo, useState } from 'react';
import './admin.css';

// Rechteverwaltung (Issue #165): Rollen-Karten und verständliche
// Berechtigungsmatrix aus der serverseitigen Quelle
// (api/permissions.php liest dieselbe Matrix wie die Prüfung).
// Nur lesend: Änderungen laufen über Einladungen/Mitglieder und
// die Statistik-Sichtbarkeit, nie über diese Ansicht.
export type PermissionRole = {
  key: string; label: string; description: string;
  memberCount: number; permissions: string[];
};
export type PermissionEntry = {
  key: string; group: string; label: string;
  description: string; roles: string[];
};
export type PermissionsData = { roles: PermissionRole[]; permissions: PermissionEntry[] };

/** Suche über Label/Beschreibung/Gruppe, optional nur Rechte einer Rolle. */
export function filterPermissions(
  permissions: PermissionEntry[], query: string, roleKey: string,
): PermissionEntry[] {
  const needle = query.trim().toLocaleLowerCase('de-DE');
  return permissions.filter(entry =>
    (roleKey === '' || entry.roles.includes(roleKey))
    && (needle === ''
      || `${entry.label} ${entry.description} ${entry.group}`
        .toLocaleLowerCase('de-DE').includes(needle)));
}

export function RoleCards({ roles }: { roles: PermissionRole[] }) {
  if (!roles.length) return <p>Keine Rollen vorhanden.</p>;
  return <ul className="admin-role-cards">{roles.map(role => <li key={role.key}
    className="admin-role-card">
    <div className="admin-member-heading">
      <h3>{role.label}</h3>
      <span className="badge">{role.memberCount === 1
        ? '1 aktives Mitglied' : `${role.memberCount} aktive Mitglieder`}</span>
    </div>
    <p>{role.description}</p>
    <p>{role.permissions.length === 1
      ? '1 Berechtigung' : `${role.permissions.length} Berechtigungen`}</p>
  </li>)}</ul>;
}

export function PermissionMatrix({ roles, permissions }: PermissionsData) {
  if (!permissions.length) {
    return <p>Keine Berechtigung gefunden. Bitte Suche oder Rollenfilter anpassen.</p>;
  }
  let lastGroup = '';
  return <>
    <p className="admin-matrix-hint">Seitlich scrollen, um alle Rollen zu sehen.
      Ein Häkchen heißt: Diese Rolle darf das. Mehrfachrollen ergänzen sich.</p>
    <div className="admin-matrix-scroll" tabIndex={0}
      aria-label="Berechtigungsmatrix, seitlich scrollbar">
      <table className="admin-matrix">
        <caption className="sr-only">Berechtigungen je Rolle</caption>
        <thead><tr>
          <th scope="col">Berechtigung</th>
          {roles.map(role => <th key={role.key} scope="col">{role.label}</th>)}
        </tr></thead>
        <tbody>{permissions.map(entry => {
          const groupRow = entry.group !== lastGroup
            ? <tr key={`group-${entry.group}`} className="admin-matrix-group">
                <th scope="rowgroup" colSpan={roles.length + 1}>
                  <span>{entry.group}</span>
                </th>
              </tr>
            : null;
          lastGroup = entry.group;
          return [groupRow, <tr key={entry.key}>
            <th scope="row">
              <span>{entry.label}</span>
              <small>{entry.description}</small>
            </th>
            {roles.map(role => {
              const allowed = entry.roles.includes(role.key);
              return <td key={role.key} className={allowed ? 'admin-matrix-yes' : undefined}>
                <span aria-hidden="true">{allowed ? '✓' : '–'}</span>
                <span className="sr-only">{allowed ? 'Ja' : 'Nein'}</span>
              </td>;
            })}
          </tr>];
        })}</tbody>
      </table>
    </div>
  </>;
}

export default function PermissionsView({ tenantId, reloadCounter = 0 }: {
  tenantId: number; reloadCounter?: number;
}) {
  return <PermissionsContent key={tenantId} tenantId={tenantId} reloadCounter={reloadCounter} />;
}

function PermissionsContent({ tenantId, reloadCounter }: { tenantId: number; reloadCounter: number }) {
  const [data, setData] = useState<PermissionsData | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [query, setQuery] = useState('');
  const [roleKey, setRoleKey] = useState('');

  async function load(signal?: AbortSignal) {
    setLoading(true);
    setError('');
    try {
      const response = await fetch(`api/permissions.php?tenantId=${tenantId}`, { signal });
      const body = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(body.error || 'Berechtigungen konnten nicht geladen werden.');
      if (!signal?.aborted) {
        setData({
          roles: Array.isArray(body.roles) ? body.roles : [],
          permissions: Array.isArray(body.permissions) ? body.permissions : [],
        });
      }
    } catch (loadError) {
      if (!signal?.aborted) {
        setError(loadError instanceof Error
          ? loadError.message : 'Berechtigungen konnten nicht geladen werden.');
      }
    } finally {
      if (!signal?.aborted) setLoading(false);
    }
  }

  useEffect(() => {
    const controller = new AbortController();
    void load(controller.signal);
    return () => controller.abort();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [tenantId, reloadCounter]);

  const visible = useMemo(
    () => data ? filterPermissions(data.permissions, query, roleKey) : [],
    [data, query, roleKey]);

  return <section className="card admin-page" aria-live="polite">
    <h2>Rollen und Berechtigungen</h2>
    <p>Wer darf was in diesem Verein? Die Matrix kommt direkt aus der
      serverseitigen Prüfung und ist hier nur lesend. Rollen vergeben
      Admin und Stationsleitung über Einladungen und Mitglieder;
      die Statistik-Sichtbarkeit stellt ein Admin weiter unten ein.
      Innen- und Außenpäppler sehen nur zugeordnete Fälle, Labor
      erhält niemals Finder- oder Kontaktdaten, und die Historie
      wird nie geändert, sondern nur ergänzt oder als ungültig markiert.</p>
    {error && <div role="alert" className="error">{error}
      <p><button type="button" className="ghost"
        onClick={() => void load()}>Erneut laden</button></p></div>}
    {loading && !data ? <p>Berechtigungen werden geladen …</p>
      : data && <>
        <RoleCards roles={data.roles} />
        <div className="admin-matrix-filters">
          <label>Berechtigung suchen
            <input type="search" value={query}
              placeholder="z. B. Fälle zuweisen"
              onChange={event => setQuery(event.target.value)} /></label>
          <label>Nur Rechte dieser Rolle
            <select value={roleKey} onChange={event => setRoleKey(event.target.value)}>
              <option value="">Alle Rollen</option>
              {data.roles.map(role =>
                <option key={role.key} value={role.key}>{role.label}</option>)}
            </select></label>
        </div>
        <PermissionMatrix roles={data.roles} permissions={visible} />
      </>}
  </section>;
}
