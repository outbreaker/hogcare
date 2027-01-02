import { useEffect, useMemo, useRef, useState } from 'react';
import './admin.css';
import FormSheet from '../../FormSheet';
import IconButton, { type ButtonDisplayMode } from '../../IconButton';
import { MemberRolesSheet, type Member, type MembersResponse } from './MembersView';

// Rechteverwaltung (Issue #165 lesend, #259 Scheibe 2 editierbar):
// Die Matrix kommt aus derselben serverseitigen Quelle wie die
// Prüfung (api/permissions.php). Admin ändert alle editierbaren
// Spalten, Stationsleitung nur innerhalb der serverseitigen
// Obergrenze; Admin-Spalte, Kernrecht und Labor-Finder-Grenze
// sind nicht editierbar. Statistik sehen ist hier setzbar.
export type PermissionRole = {
  key: string; label: string; description: string;
  memberCount: number; permissions: string[];
  isCustom?: boolean; editable?: boolean;
};
export type PermissionEntry = {
  key: string; group: string; label: string;
  description: string; roles: string[];
  core?: boolean; highRisk?: boolean;
};
export type PermissionsData = {
  roles: PermissionRole[]; permissions: PermissionEntry[];
  version?: number; canEdit?: boolean; canCreateRole?: boolean;
  actorIsAdmin?: boolean;
};

const LABOR_FORBIDDEN = ['finder.view', 'cases.edit_master_data', 'privacy.retention'];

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

export function RoleCards({ roles, onSelect, selectedKey }: {
  roles: PermissionRole[]; onSelect?: (role: PermissionRole) => void; selectedKey?: string;
}) {
  if (!roles.length) return <p>Keine Rollen vorhanden.</p>;
  return <ul className="admin-role-cards">{roles.map(role => <li key={role.key}>
    <button type="button" className="admin-role-card admin-role-card-button"
      disabled={!onSelect} aria-expanded={onSelect ? selectedKey === role.key : undefined}
      onClick={() => onSelect?.(role)}
      aria-label={`Personen mit Rolle ${role.label} anzeigen`}>
      <span className="admin-member-heading">
        <span className="admin-role-card-title">{role.label}</span>
        <span className="badge">{role.memberCount === 1
          ? '1 aktives Mitglied' : `${role.memberCount} aktive Mitglieder`}</span>
      </span>
      {role.isCustom && <span><span className="badge">Eigene Rolle</span></span>}
      <span>{role.description}</span>
      <span>{role.permissions.length === 1
        ? '1 Berechtigung' : `${role.permissions.length} Berechtigungen`}</span>
    </button>
  </li>)}</ul>;
}

export function filterRoleMembers(members: Member[], roleKey: string, query: string): Member[] {
  const needle = query.trim().toLocaleLowerCase('de-DE');
  return members.filter(member => member.roles.includes(roleKey)
    && (needle === '' || `${member.displayName} ${member.email ?? ''} ${member.teams.map(t => t.name).join(' ')}`
      .toLocaleLowerCase('de-DE').includes(needle)));
}

export type MatrixDraft = Record<string, string[]>;

export function draftFromRoles(roles: PermissionRole[]): MatrixDraft {
  return Object.fromEntries(roles.map(role => [role.key, [...role.permissions]]));
}

export function matrixDirty(roles: PermissionRole[], draft: MatrixDraft): boolean {
  return roles.some(role => {
    const current = [...(draft[role.key] ?? [])].sort();
    const stored = [...role.permissions].sort();
    return current.length !== stored.length
      || current.some((permission, index) => permission !== stored[index]);
  });
}

/** Zelle editierbar? Server prüft dieselben Grenzen noch einmal. */
export function cellEditable(
  role: PermissionRole, entry: PermissionEntry, actorIsAdmin: boolean,
): boolean {
  if (!role.editable || entry.core) return false;
  if (role.key === 'labor' && LABOR_FORBIDDEN.includes(entry.key)) return false;
  if (!actorIsAdmin && entry.highRisk && !role.permissions.includes(entry.key)) {
    return false;
  }
  return true;
}

export function PermissionMatrix({ roles, permissions, draft, actorIsAdmin = false, disabled = false, onToggle }: {
  roles: PermissionRole[]; permissions: PermissionEntry[];
  draft?: MatrixDraft; actorIsAdmin?: boolean; disabled?: boolean;
  onToggle?: (roleKey: string, permission: string, granted: boolean) => void;
}) {
  if (!permissions.length) {
    return <p>Keine Berechtigung gefunden. Bitte Suche oder Rollenfilter anpassen.</p>;
  }
  let lastGroup = '';
  const hasLaborLock = roles.some(role => role.key === 'labor')
    && permissions.some(entry => LABOR_FORBIDDEN.includes(entry.key));
  return <>
    <p className="admin-matrix-hint">Seitlich scrollen, um alle Rollen zu sehen.
      Ein Häkchen heißt: Diese Rolle darf das. Mehrfachrollen ergänzen sich.
      {hasLaborLock && <> Mit 🔒 gesperrte Labor-Zellen sind nicht änderbar:
        Labor erhält niemals Finder- oder Kontaktdaten und keine
        Datenschutz- und Löschrechte. Der genaue Grund steht als
        Tooltip an der jeweiligen Zelle.</>}</p>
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
              const allowed = draft
                ? (draft[role.key] ?? []).includes(entry.key)
                : entry.roles.includes(role.key);
              const editable = !!draft && !!onToggle
                && cellEditable(role, entry, actorIsAdmin);
              const lockReason = editable ? ''
                : entry.core ? 'Kernrecht, bleibt immer erlaubt.'
                : role.key === 'labor' && LABOR_FORBIDDEN.includes(entry.key)
                  ? entry.key === 'privacy.retention'
                    ? 'Labor erhält niemals Datenschutz- und Löschrechte.'
                    : 'Labor erhält niemals Finder- oder Kontaktdaten.'
                  : entry.highRisk && !actorIsAdmin
                    ? 'Diese Berechtigung darf nur ein Admin vergeben.'
                    : role.key === 'admin'
                      ? 'Die Admin-Rolle behält immer vollen Zugriff.'
                      : role.key === 'stationsleitung' && !actorIsAdmin
                        ? 'Diese Spalte darf nur ein Admin ändern.'
                        : '';
              const laborLock = role.key === 'labor'
                && LABOR_FORBIDDEN.includes(entry.key);
              return <td key={role.key} title={lockReason || undefined}
                className={allowed ? 'admin-matrix-yes' : undefined}>
                {editable
                  ? <label className="admin-matrix-check">
                      <input type="checkbox" checked={allowed} disabled={disabled}
                        aria-label={`${entry.label} für ${role.label}`}
                        onChange={event => onToggle(role.key, entry.key, event.target.checked)} />
                    </label>
                  : <>
                      <span aria-hidden="true">{allowed ? '✓' : '–'}
                        {laborLock && <span className="admin-matrix-lock"> 🔒</span>}
                      </span>
                      <span className="sr-only">{allowed ? 'Ja' : 'Nein'}
                        {lockReason ? `. ${lockReason}` : ''}</span>
                    </>}
              </td>;
            })}
          </tr>];
        })}</tbody>
      </table>
    </div>
  </>;
}

export default function PermissionsView({ tenantId, reloadCounter = 0, csrfToken, buttonDisplayMode, onChanged, onDirtyChange, viewerId = 0, isAdmin = false, canOpenRoleMembers = false }: {
  tenantId: number; reloadCounter?: number; csrfToken?: string; viewerId?: number; isAdmin?: boolean; canOpenRoleMembers?: boolean;
  buttonDisplayMode?: ButtonDisplayMode; onChanged?: () => void;
  onDirtyChange?: (dirty: boolean) => void;
}) {
  return <PermissionsContent key={tenantId} tenantId={tenantId}
    reloadCounter={reloadCounter} csrfToken={csrfToken}
    buttonDisplayMode={buttonDisplayMode} onChanged={onChanged}
    onDirtyChange={onDirtyChange} viewerId={viewerId} isAdmin={isAdmin}
    canOpenRoleMembers={canOpenRoleMembers} />;
}

function PermissionsContent({ tenantId, reloadCounter, csrfToken, buttonDisplayMode, onChanged, onDirtyChange, viewerId, isAdmin, canOpenRoleMembers }: {
  tenantId: number; reloadCounter: number; csrfToken?: string; viewerId: number; isAdmin: boolean; canOpenRoleMembers: boolean;
  buttonDisplayMode?: ButtonDisplayMode; onChanged?: () => void;
  onDirtyChange?: (dirty: boolean) => void;
}) {
  const [data, setData] = useState<PermissionsData | null>(null);
  const [draft, setDraft] = useState<MatrixDraft>({});
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [query, setQuery] = useState('');
  const [roleKey, setRoleKey] = useState('');
  const [confirmReset, setConfirmReset] = useState(false);
  const [createOpen, setCreateOpen] = useState(false);
  const [newLabel, setNewLabel] = useState('');
  const [newDescription, setNewDescription] = useState('');
  const [createError, setCreateError] = useState('');
  const [selectedRole, setSelectedRole] = useState<PermissionRole | null>(null);
  const [roleMembers, setRoleMembers] = useState<MembersResponse | null>(null);
  const [roleMembersLoading, setRoleMembersLoading] = useState(false);
  const [roleMembersError, setRoleMembersError] = useState('');
  const [memberQuery, setMemberQuery] = useState('');
  const [roleMember, setRoleMember] = useState<Member | null>(null);

  const dirty = !!data && matrixDirty(data.roles, draft);
  const dirtyRef = useRef(false);
  dirtyRef.current = dirty;

  function applyData(body: PermissionsData) {
    const next = {
      roles: Array.isArray(body.roles) ? body.roles : [],
      permissions: Array.isArray(body.permissions) ? body.permissions : [],
      version: body.version, canEdit: body.canEdit,
      canCreateRole: body.canCreateRole, actorIsAdmin: body.actorIsAdmin,
    };
    setData(next);
    setDraft(draftFromRoles(next.roles));
  }

  async function load(signal?: AbortSignal, preserveDraft = false) {
    setLoading(true);
    setError('');
    try {
      const response = await fetch(`api/permissions.php?tenantId=${tenantId}`, { signal });
      const body = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(body.error || 'Berechtigungen konnten nicht geladen werden.');
      if (!signal?.aborted) {
        if (preserveDraft) {
          const next = body as PermissionsData;
          setData({ roles: next.roles ?? [], permissions: next.permissions ?? [],
            version: next.version, canEdit: next.canEdit,
            canCreateRole: next.canCreateRole, actorIsAdmin: next.actorIsAdmin });
        } else applyData(body as PermissionsData);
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
    // Ungespeicherte Matrix-Aenderungen nie still verwerfen.
    if (reloadCounter > 0 && dirtyRef.current) {
      setNotice('Ungespeicherte Änderungen bleiben erhalten und wurden nicht neu geladen.');
      return;
    }
    const controller = new AbortController();
    void load(controller.signal);
    return () => controller.abort();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [tenantId, reloadCounter]);

  // App-Navigation (Seitenmenü, Vereinswechsel, Einstellungen)
  // fragt über diesen Stand zurück, statt den Entwurf still zu
  // verwerfen; beforeunload deckt nur Browser/Tab ab.
  useEffect(() => {
    onDirtyChange?.(dirty);
    return () => onDirtyChange?.(false);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [dirty]);

  useEffect(() => {
    if (!dirty) return;
    const warn = (event: BeforeUnloadEvent) => { event.preventDefault(); };
    window.addEventListener('beforeunload', warn);
    return () => window.removeEventListener('beforeunload', warn);
  }, [dirty]);

  const visible = useMemo(() => {
    if (!data) return [];
    const entries = data.canEdit
      ? data.permissions.map(entry => ({
          ...entry,
          roles: data.roles
            .filter(role => (draft[role.key] ?? []).includes(entry.key))
            .map(role => role.key),
        }))
      : data.permissions;
    return filterPermissions(entries, query, roleKey);
  }, [data, draft, query, roleKey]);

  async function post(body: Record<string, unknown>): Promise<PermissionsData> {
    const response = await fetch('api/permissions.php', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json', 'X-HogCare-Request': '1',
        'X-CSRF-Token': csrfToken ?? '',
      },
      body: JSON.stringify({ tenantId, ...body }),
    });
    const result = await response.json().catch(() => ({}));
    if (!response.ok) {
      throw new Error(result.error || 'Die Änderung konnte nicht gespeichert werden.');
    }
    return result as PermissionsData;
  }

  async function save() {
    if (!data || saving || !dirty) return;
    setSaving(true); setError(''); setNotice('');
    try {
      const grants = Object.fromEntries(data.roles
        .filter(role => role.editable)
        .map(role => [role.key, draft[role.key] ?? []]));
      applyData(await post({
        action: 'update_matrix', grants, expectedVersion: data.version,
      }));
      setNotice('Die Berechtigungen wurden gespeichert.');
      onChanged?.();
    } catch (saveError) {
      setError(saveError instanceof Error
        ? saveError.message : 'Die Änderung konnte nicht gespeichert werden.');
    } finally {
      setSaving(false);
    }
  }

  async function reset() {
    if (!data || saving) return;
    setSaving(true); setError(''); setNotice('');
    try {
      applyData(await post({
        action: 'reset_matrix', expectedVersion: data.version,
      }));
      setConfirmReset(false);
      setNotice('Die Berechtigungen wurden auf die Standardwerte zurückgesetzt.');
      onChanged?.();
    } catch (saveError) {
      setError(saveError instanceof Error
        ? saveError.message : 'Die Änderung konnte nicht gespeichert werden.');
    } finally {
      setSaving(false);
    }
  }

  async function createRole(event: React.FormEvent) {
    event.preventDefault();
    if (!data || saving || newLabel.trim().length < 2) return;
    setSaving(true); setCreateError('');
    try {
      applyData(await post({
        action: 'create_role', label: newLabel.trim(),
        description: newDescription.trim(), expectedVersion: data.version,
      }));
      setCreateOpen(false);
      setNewLabel(''); setNewDescription('');
      setNotice('Die Rolle wurde angelegt. Berechtigungen bitte in der Matrix vergeben und speichern.');
      onChanged?.();
    } catch (saveError) {
      setCreateError(saveError instanceof Error
        ? saveError.message : 'Die Rolle konnte nicht angelegt werden.');
    } finally {
      setSaving(false);
    }
  }

  async function openRole(role: PermissionRole) {
    setSelectedRole(role); setMemberQuery(''); setRoleMembersError('');
    window.requestAnimationFrame(() =>
      document.getElementById('admin-role-members')?.scrollIntoView({ block: 'nearest' }));
    setRoleMembersLoading(true);
    try {
      const response = await fetch(`api/members.php?tenantId=${tenantId}`);
      const body = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(body.error || 'Personen konnten nicht geladen werden.');
      setRoleMembers(body as MembersResponse);
    } catch (e) {
      setRoleMembers(null);
      setRoleMembersError(e instanceof Error ? e.message : 'Personen konnten nicht geladen werden.');
    } finally { setRoleMembersLoading(false); }
  }
  const createDirty = newLabel !== '' || newDescription !== '';

  return <section className="card admin-page" aria-live="polite">
    <h2>Rollen und Berechtigungen</h2>
    <p>Wer darf was in diesem Verein? Die Matrix kommt direkt aus der
      serverseitigen Prüfung. {data?.canEdit
        ? 'Häkchen ändern, dann ausdrücklich speichern oder verwerfen. '
          + 'Die Admin-Rolle behält immer vollen Zugriff und Labor erhält '
          + 'niemals Finder- oder Kontaktdaten und keine Datenschutz- '
          + 'und Löschrechte. „Statistik sehen“ wird '
          + 'direkt hier in der Matrix eingestellt.'
        : 'Sie ist für Ihre Rolle nur lesend. Rollen vergeben Admin und '
          + 'Stationsleitung über Einladungen und Mitglieder.'}
      {' '}Innen- und Außenpäppler sehen nur zugeordnete Fälle, und die
      Historie wird nie geändert, sondern nur ergänzt oder als
      ungültig markiert.</p>
    {notice && <p role="status">{notice}</p>}
    {error && <div role="alert" className="error">{error}
      <p><button type="button" className="ghost"
        onClick={() => void load()}>Erneut laden</button></p></div>}
    {loading && !data ? <p>Berechtigungen werden geladen …</p>
      : data && <>
        <RoleCards selectedKey={selectedRole?.key} onSelect={canOpenRoleMembers ? role => void openRole(role) : undefined} roles={data.canEdit
          ? data.roles.map(role => ({ ...role, permissions: draft[role.key] ?? [] }))
          : data.roles} />
        {selectedRole && <section id="admin-role-members" className="admin-role-members" aria-label={`Personen mit Rolle ${selectedRole.label}`}>
          <div className="admin-member-heading">
            <h3>Personen: {selectedRole.label}</h3>
            <IconButton icon="close" className="ghost" mode={buttonDisplayMode}
              label="Personenliste schließen" visibleLabel="Schließen"
              onClick={() => { setSelectedRole(null); setRoleMembers(null); }} />
          </div>
          <label>Person suchen
            <input type="search" value={memberQuery} placeholder="Name, E-Mail oder Team"
              onChange={event => setMemberQuery(event.target.value)} /></label>
          {roleMembersLoading ? <p>Personen werden geladen …</p>
            : roleMembersError ? <p className="error" role="alert">{roleMembersError}</p>
            : roleMembers && (() => {
              const list = filterRoleMembers(roleMembers.members, selectedRole.key, memberQuery);
              const labels = Object.fromEntries(data.roles.map(r => [r.key, r.label]));
              if (!list.length) return <p>{memberQuery
                ? 'Keine Person gefunden.' : 'Keine Personen mit dieser Rolle.'}</p>;
              return <ul className="admin-members">{list.map(member => <li key={member.id} className="admin-member">
                <div className="admin-member-heading"><h4>{member.displayName}</h4>
                  <span className="badge">{member.isOffboarded ? 'Ausgeschieden'
                    : member.isActive ? 'Aktiv' : 'Deaktiviert'}</span></div>
                {member.email && <p>E-Mail: {member.email}</p>}
                <p>Team: {member.teams.map(t => t.name).join(', ') || 'Kein Team'}</p>
                <p>Rollen: {member.roles.map(r => labels[r] ?? r).join(', ') || 'Keine'}</p>
                {member.canEditRoles && <div className="admin-actions">
                  <IconButton icon="edit" className="ghost" mode={buttonDisplayMode}
                    label={`Rollen von ${member.displayName} bearbeiten`}
                    visibleLabel="Rollen bearbeiten"
                    onClick={() => setRoleMember(member)} />
                </div>}
              </li>)}</ul>;
            })()}
        </section>}
        {data.canEdit && <div className="admin-matrix-actions">
          <IconButton icon="save" mode={buttonDisplayMode}
            disabled={saving || !dirty}
            label={saving ? 'Speichern läuft …' : 'Berechtigungen speichern'}
            visibleLabel={saving ? undefined : 'Speichern'}
            onClick={() => void save()} />
          <IconButton icon="close" className="ghost form-sheet-cancel-action"
            mode={buttonDisplayMode} label="Änderungen verwerfen"
            visibleLabel="Verwerfen" disabled={saving || !dirty}
            onClick={() => { setDraft(draftFromRoles(data.roles)); setError(''); }} />
          {data.canCreateRole && <IconButton icon="plus" className="ghost"
            mode={buttonDisplayMode} label="Neue Rolle anlegen"
            visibleLabel="Neue Rolle" disabled={saving || dirty}
            onClick={() => { setCreateError(''); setCreateOpen(true); }} />}
          {!confirmReset
            ? <IconButton icon="reset" className="ghost" mode={buttonDisplayMode}
                label="Auf Standardwerte zurücksetzen" visibleLabel="Standardwerte"
                disabled={saving} onClick={() => setConfirmReset(true)} />
            : <>
                <span>Alle Abweichungen zurücksetzen?</span>
                <IconButton icon="check" mode={buttonDisplayMode}
                  label="Zurücksetzen bestätigen" visibleLabel="Zurücksetzen"
                  disabled={saving} onClick={() => void reset()} />
                <IconButton icon="close" className="ghost form-sheet-cancel-action"
                  mode={buttonDisplayMode} label="Abbrechen"
                  disabled={saving} onClick={() => setConfirmReset(false)} />
              </>}
          {dirty && <span role="status">Ungespeicherte Änderungen.</span>}
        </div>}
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
        <PermissionMatrix roles={data.roles} permissions={visible}
          disabled={saving}
          draft={data.canEdit ? draft : undefined}
          actorIsAdmin={!!data.actorIsAdmin}
          onToggle={(role, permission, granted) => setDraft(current => ({
            ...current,
            [role]: granted
              ? [...(current[role] ?? []), permission]
              : (current[role] ?? []).filter(item => item !== permission),
          }))} />
      </>}
    {roleMember && roleMembers && <MemberRolesSheet tenantId={tenantId}
      csrfToken={csrfToken ?? ''} viewerId={viewerId} isAdmin={isAdmin}
      member={roleMember} buttonDisplayMode={buttonDisplayMode}
      availableRoles={roleMembers.availableRoles?.length ? roleMembers.availableRoles
        : (data?.roles ?? []).map(r => ({ key: r.key, label: r.label, isCustom: r.isCustom }))}
      onClose={() => setRoleMember(null)}
      onSaved={body => { setRoleMembers(body); setRoleMember(null);
        setNotice('Die Rollen wurden gespeichert.'); void load(undefined, dirtyRef.current); onChanged?.(); }} />}
    {createOpen && data && <FormSheet open title="Neue Rolle anlegen"
      dirty={createDirty} busy={saving} buttonDisplayMode={buttonDisplayMode}
      onClose={() => { setCreateOpen(false); setCreateError(''); }}>
      <form onSubmit={createRole}>
        <label>Rollenname
          <input value={newLabel} maxLength={80} required
            placeholder="z. B. Futterteam"
            onChange={event => setNewLabel(event.target.value)} /></label>
        <label>Beschreibung
          <input value={newDescription} maxLength={255}
            placeholder="Wofür ist diese Rolle da?"
            onChange={event => setNewDescription(event.target.value)} /></label>
        <p>Die Rolle startet nur mit „Übersicht sehen“. Weitere
          Berechtigungen danach in der Matrix vergeben und speichern;
          vergeben wird sie über Mitglieder oder Einladungen.</p>
        {createError && <p className="error" role="alert">{createError}</p>}
        <div className="form-sheet-actions">
          <IconButton type="submit" icon="save" mode={buttonDisplayMode}
            disabled={saving || newLabel.trim().length < 2}
            label={saving ? 'Speichern läuft …' : 'Rolle speichern'}
            visibleLabel={saving ? undefined : 'Speichern'} />
          <IconButton icon="close" className="ghost form-sheet-cancel-action"
            mode={buttonDisplayMode} label="Abbrechen" disabled={saving}
            onClick={event => {
              event.currentTarget.closest('.form-sheet')
                ?.querySelector<HTMLButtonElement>('.form-sheet-close')?.click();
            }} />
        </div>
      </form>
    </FormSheet>}
  </section>;
}
