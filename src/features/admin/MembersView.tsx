import { useEffect, useRef, useState } from 'react';
import './admin.css';
import { formatGermanDate } from '../../date-time';
import FormSheet from '../../FormSheet';
import IconButton, { type ButtonDisplayMode } from '../../IconButton';

type Team = { id: number; name: string; teamRole: string };
export type Member = {
  id: number; userId: number | null; displayName: string; email: string | null;
  isActive: boolean; isOffboarded: boolean; canReactivate: boolean; canEditRoles?: boolean; roles: string[];
  teams: Team[]; cases: { id: number; caseNumber: string }[];
  places?: { id: number; name: string }[];
  shifts: { id: number; slotId: number; date: string; label: string }[];
};
export type AvailableRole = { key: string; label: string; isCustom?: boolean };
export type MembersResponse = {
  members: Member[]; availableRoles?: AvailableRole[];
  canManageMembers?: boolean; canAssignRoles?: boolean;
};
type Action = 'deactivate' | 'reactivate' | 'offboard' | 'password_reset_link';
type Selection = { member: Member; action: Action };

export const ROLE_KEYS = ['admin', 'stationsleitung', 'stationspersonal', 'innenpaeppler', 'aussenpaeppler', 'labor', 'tierarzt'];
const roleLabels: Record<string, string> = {
  admin: 'Admin', stationsleitung: 'Stationsleitung', stationspersonal: 'Stationspersonal',
  innenpaeppler: 'Innenpäppler', aussenpaeppler: 'Außenpäppler', labor: 'Labor', tierarzt: 'Tierarzt',
};
const teamRoleLabels: Record<string, string> = {
  leader: 'Teamleitung', deputy: 'Stellvertretung', member: 'Mitglied',
};
const actionLabels: Record<Action, string> = {
  deactivate: 'Deaktivieren', reactivate: 'Reaktivieren', offboard: 'Offboarding durchführen', password_reset_link: 'Reset-Link erstellen',
};

const dateLabel = (date: string) => formatGermanDate(date, date);

/** Live-Suche über vorhandene Listendaten: Name, E-Mail, Teams, Rollen. */
export function filterMembers(
  members: Member[], query: string, roleLabelMap?: Record<string, string>,
): Member[] {
  const needle = query.trim().toLocaleLowerCase('de-DE');
  if (!needle) return members;
  return members.filter(member => [
    member.displayName, member.email ?? '',
    ...member.teams.map(team => team.name),
    ...member.roles.flatMap(role => [role, roleLabelMap?.[role] ?? roleLabels[role] ?? '']),
  ].join(' ').toLocaleLowerCase('de-DE').includes(needle));
}

export function MemberSearch({ label, placeholder, value, onChange, buttonDisplayMode }: {
  label: string; placeholder: string; value: string;
  onChange: (value: string) => void; buttonDisplayMode?: ButtonDisplayMode;
}) {
  return <div className="admin-member-search">
    <label>{label}
      <input type="search" value={value} placeholder={placeholder}
        onChange={event => onChange(event.target.value)} /></label>
    {value && <IconButton icon="close" className="ghost" mode={buttonDisplayMode}
      label="Suche zurücksetzen" visibleLabel="Zurücksetzen"
      onClick={() => onChange('')} />}
  </div>;
}

export function MemberCard({ member, viewerId, isAdmin, activeAdmins, onAction, onEditRoles, buttonDisplayMode, defaultExpanded = false, roleLabelMap, canManageMembers = true }: {
  member: Member; viewerId: number; isAdmin: boolean; activeAdmins: number;
  canManageMembers?: boolean;
  roleLabelMap?: Record<string, string>;
  onAction: (member: Member, action: Action) => void;
  onEditRoles?: (member: Member) => void; buttonDisplayMode?: ButtonDisplayMode;
  defaultExpanded?: boolean;
}) {
  const [expanded, setExpanded] = useState(defaultExpanded);
  const detailsId = `admin-member-details-${member.id}`;
  const self = member.userId === viewerId;
  const protectedAdmin = member.roles.includes('admin') && !isAdmin;
  const lastAdmin = member.isActive && member.roles.includes('admin') && activeAdmins <= 1;
  const reason = self ? (member.canEditRoles
      ? 'Die eigene Mitgliedschaft kann hier nicht deaktiviert oder offboardet werden; Rollen können über „Rollen bearbeiten“ geändert werden.'
      : 'Die eigene Mitgliedschaft kann hier nicht deaktiviert oder offboardet werden.')
    : protectedAdmin ? 'Nur Admins dürfen andere Admins verwalten.'
      : lastAdmin ? 'Der letzte aktive Admin kann nicht deaktiviert oder vollständig offboardet werden.' : '';
  const status = member.isOffboarded ? 'Ausgeschieden' : member.isActive ? 'Aktiv' : 'Deaktiviert';
  return <li className="admin-member">
    <div className="admin-member-heading">
      <div><h3>{member.displayName}</h3></div>
      <span className="badge">{status}</span>
    </div>
    <p>Rollen: {member.roles.map(role => roleLabelMap?.[role] ?? roleLabels[role] ?? role).join(', ') || 'Keine'}</p>
    <p>Team: {member.teams.map(team => team.name).join(', ') || 'Kein Team'}</p>
    <button type="button" className="ghost admin-member-toggle" aria-expanded={expanded}
      aria-controls={detailsId} onClick={() => setExpanded(value => !value)}>
      {expanded ? 'Details ausblenden' : 'Details anzeigen'}
      <span aria-hidden="true">{expanded ? ' ▴' : ' ▾'}</span>
    </button>
    <div id={detailsId} className="admin-member-details" hidden={!expanded}>
      {member.email && <p>E-Mail: {member.email}</p>}
      <div className="admin-handover">
        <h4>Übergabe prüfen</h4>
        <p>Diese Einträge werden durch die Statusänderung nicht automatisch übergeben.
          Bitte die Übergabe gesondert organisieren.</p>
        {member.isOffboarded
          ? <p>Die angezeigten Teamfunktionen sind beendet und dienen nur der Übergabe.</p>
          : !member.isActive && <p>Die angezeigten Teamfunktionen sind derzeit inaktiv; bitte die Übergabe prüfen.</p>}
        <div className="admin-handover-grid">
          <div><h5>Fälle</h5>{member.cases.length
            ? <ul>{member.cases.map(item => <li key={item.id}>{item.caseNumber}</li>)}</ul>
            : <p>Keine offenen Fälle.</p>}</div>
          <div><h5>Plätze</h5>{(member.places ?? []).length
            ? <ul>{(member.places ?? []).map(item => <li key={item.id}>{item.name}</li>)}</ul>
            : <p>Keine eigenen Plätze.</p>}</div>
          <div><h5>Schichten</h5>{member.shifts.length
            ? <ul>{member.shifts.map(item => <li key={item.id}>{dateLabel(item.date)} · {item.label}</li>)}</ul>
            : <p>Keine bevorstehenden Schichten.</p>}</div>
          <div><h5>Teamfunktionen</h5>{member.teams.length
            ? <ul>{member.teams.map(team => <li key={team.id}>{team.name} · {teamRoleLabels[team.teamRole] ?? team.teamRole}</li>)}</ul>
            : <p>Keine Teamfunktionen.</p>}</div>
        </div>
      </div>
      {reason && !member.isOffboarded && <p className="admin-reason">{reason}</p>}
      {!member.isActive && !member.isOffboarded && !member.canReactivate && !reason &&
        <p className="admin-reason">Eine Reaktivierung ist derzeit nicht möglich.</p>}
      {!member.isOffboarded && <div className="admin-actions">
        {member.canEditRoles && onEditRoles &&
          <IconButton icon="edit" className="ghost" mode={buttonDisplayMode}
            label="Rollen bearbeiten" onClick={() => onEditRoles(member)} />}
        {canManageMembers && <>{member.isActive
          ? <button type="button" className="ghost" disabled={!!reason}
              onClick={() => onAction(member, 'deactivate')}>Deaktivieren</button>
          : member.canReactivate && !self && !protectedAdmin &&
            <button type="button" className="ghost"
              onClick={() => onAction(member, 'reactivate')}>Reaktivieren</button>}
        {member.isActive && <button type="button" className="ghost" disabled={self || protectedAdmin}
          onClick={() => onAction(member, 'password_reset_link')}>Reset-Link erstellen</button>}
        <button type="button" className="ghost" disabled={!!reason}
          onClick={() => onAction(member, 'offboard')}>Offboarding durchführen</button></>}
      </div>}
    </div>
  </li>;
}

export function MembersList({ members, viewerId, isAdmin, onAction, onEditRoles, buttonDisplayMode, roleLabelMap, canManageMembers = true, activeAdmins: activeAdminsProp }: {
  members: Member[]; viewerId: number; isAdmin: boolean; canManageMembers?: boolean;
  activeAdmins?: number;
  roleLabelMap?: Record<string, string>;
  onAction: (member: Member, action: Action) => void;
  onEditRoles?: (member: Member) => void; buttonDisplayMode?: ButtonDisplayMode;
}) {
  const activeAdmins = activeAdminsProp ?? members.filter(member => member.isActive && member.roles.includes('admin')).length;
  if (!members.length) return <p>Keine Mitglieder vorhanden.</p>;
  return <ul className="admin-members">{members.map(member =>
    <MemberCard key={member.id} member={member} viewerId={viewerId} isAdmin={isAdmin}
      activeAdmins={activeAdmins} onAction={onAction} onEditRoles={onEditRoles}
      canManageMembers={canManageMembers}
      buttonDisplayMode={buttonDisplayMode} roleLabelMap={roleLabelMap} />)}</ul>;
}


export function MemberRolesSheet({ tenantId, csrfToken, viewerId, isAdmin,
  member, availableRoles, buttonDisplayMode, onClose, onSaved }: {
  tenantId: number; csrfToken: string; viewerId: number; isAdmin: boolean;
  member: Member; availableRoles: AvailableRole[];
  buttonDisplayMode?: ButtonDisplayMode; onClose: () => void;
  onSaved: (body: MembersResponse) => void;
}) {
  const [selection, setSelection] = useState<string[]>([...member.roles]);
  const [error, setError] = useState('');
  const [saving, setSaving] = useState(false);
  const roleLabelMap = Object.fromEntries(availableRoles.map(r => [r.key, r.label]));
  const removed = member.roles.filter(role => !selection.includes(role));
  const dirty = removed.length > 0 || selection.some(role => !member.roles.includes(role));
  const selfEdit = member.userId === viewerId;
  async function submit(event: React.FormEvent) {
    event.preventDefault();
    if (saving || selection.length === 0 || !dirty) return;
    setSaving(true); setError('');
    try {
      const response = await fetch('api/members.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-HogCare-Request': '1', 'X-CSRF-Token': csrfToken },
        body: JSON.stringify({ tenantId, action: 'update_roles', membershipId: member.id,
          roles: selection, expectedRoles: member.roles }),
      });
      const body = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(body.error || 'Die Rollen konnten nicht gespeichert werden.');
      onSaved(body as MembersResponse);
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Die Rollen konnten nicht gespeichert werden.');
    } finally { setSaving(false); }
  }
  return <FormSheet open title={`Rollen bearbeiten: ${member.displayName}`}
    dirty={dirty} busy={saving} buttonDisplayMode={buttonDisplayMode} onClose={onClose}>
    <form onSubmit={submit}>
      <fieldset className="admin-role-edit"><legend>Rollen</legend>
        {availableRoles.map(({ key: role, label }) => {
          const adminLocked = role === 'admin' && !isAdmin;
          const selfLocked = selfEdit && (role === 'admin' || role === 'stationsleitung')
            && member.roles.includes(role);
          return <label key={role} className="admin-role-option">
            <input type="checkbox" checked={selection.includes(role)}
              disabled={saving || adminLocked || selfLocked}
              onChange={event => setSelection(current => event.target.checked
                ? [...current, role] : current.filter(item => item !== role))} />
            <span>{label}</span>
            {adminLocked && <small>Nur Admins dürfen die Admin-Rolle vergeben oder entziehen.</small>}
            {selfLocked && <small>Die eigene kritische Rolle kann hier nicht entfernt werden.</small>}
          </label>;
        })}
      </fieldset>
      {removed.length > 0 && <p role="alert" className="admin-role-warning">
        Entfernt wird: {removed.map(role => roleLabelMap[role] ?? roleLabels[role] ?? role).join(', ')}.
        Offene Fälle ({member.cases.length}), eigene Plätze ({(member.places ?? []).length}),
        bevorstehende Schichten ({member.shifts.length}) und Teamfunktionen ({member.teams.length})
        werden nicht automatisch übergeben oder gelöscht; bitte die Übergabe gesondert organisieren.</p>}
      {selection.length === 0 && <p className="error" role="alert">Bitte mindestens eine Rolle auswählen.</p>}
      {error && <p className="error" role="alert">{error}</p>}
      <div className="form-sheet-actions">
        <IconButton type="submit" icon="save" mode={buttonDisplayMode}
          disabled={saving || selection.length === 0 || !dirty}
          label={saving ? 'Speichern läuft …' : 'Rollen speichern'}
          visibleLabel={saving ? undefined : 'Speichern'} />
        <IconButton icon="close" className="ghost form-sheet-cancel-action"
          mode={buttonDisplayMode} label="Abbrechen" disabled={saving}
          onClick={event => {
            event.currentTarget.closest('.form-sheet')
              ?.querySelector<HTMLButtonElement>('.form-sheet-close')?.click();
          }} />
      </div>
    </form>
  </FormSheet>;
}

export default function MembersView({ tenantId, csrfToken, viewerId, isAdmin, buttonDisplayMode, onRolesChanged }: {
  tenantId: number; csrfToken: string; viewerId: number; isAdmin: boolean;
  buttonDisplayMode?: ButtonDisplayMode; onRolesChanged?: () => void;
}) {
  return <MembersContent key={tenantId} tenantId={tenantId} csrfToken={csrfToken}
    viewerId={viewerId} isAdmin={isAdmin} buttonDisplayMode={buttonDisplayMode}
    onRolesChanged={onRolesChanged} />;
}

function MembersContent({ tenantId, csrfToken, viewerId, isAdmin, buttonDisplayMode, onRolesChanged }: {
  tenantId: number; csrfToken: string; viewerId: number; isAdmin: boolean;
  buttonDisplayMode?: ButtonDisplayMode; onRolesChanged?: () => void;
}) {
  const [data, setData] = useState<MembersResponse | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [resetLink, setResetLink] = useState('');
  const [selection, setSelection] = useState<Selection | null>(null);
  const [roleMember, setRoleMember] = useState<Member | null>(null);
  const [query, setQuery] = useState('');
  const [saving, setSaving] = useState(false);
  const dialogRef = useRef<HTMLDialogElement>(null);
  const openerRef = useRef<HTMLElement | null>(null);
  const aliveRef = useRef(false);
  const savingRef = useRef(false);

  async function load(signal?: AbortSignal) {
    setLoading(true);
    setData(null);
    setError('');
    try {
      const response = await fetch(`api/members.php?tenantId=${tenantId}`, { signal });
      const body = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(body.error || 'Mitglieder konnten nicht geladen werden.');
      if (aliveRef.current && !signal?.aborted) setData(body as MembersResponse);
    } catch (loadError) {
      if (aliveRef.current && !signal?.aborted) setError(loadError instanceof Error ? loadError.message : 'Mitglieder konnten nicht geladen werden.');
    } finally {
      if (aliveRef.current && !signal?.aborted) setLoading(false);
    }
  }

  useEffect(() => {
    aliveRef.current = true;
    const controller = new AbortController();
    void load(controller.signal);
    return () => { aliveRef.current = false; controller.abort(); };
  }, [tenantId]);

  useEffect(() => {
    if (!selection) return;
    const dialog = dialogRef.current;
    dialog?.showModal();
    return () => {
      dialog?.close();
      if (openerRef.current?.isConnected) openerRef.current.focus();
    };
  }, [selection]);

  function open(member: Member, action: Action) {
    openerRef.current = document.activeElement instanceof HTMLElement ? document.activeElement : null;
    setError('');
    setNotice('');
    setSelection({ member, action });
  }

  async function submit() {
    if (!selection || savingRef.current) return;
    savingRef.current = true;
    setSaving(true);
    setError('');
    try {
      const response = await fetch('api/members.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-HogCare-Request': '1', 'X-CSRF-Token': csrfToken },
        body: JSON.stringify({ tenantId, action: selection.action, membershipId: selection.member.id }),
      });
      const body = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(body.error || 'Die Änderung konnte nicht gespeichert werden.');
      if (!aliveRef.current) return;
      if (selection.action === 'password_reset_link') {
        setResetLink(`${window.location.origin}${window.location.pathname}#reset=${encodeURIComponent(body.resetToken)}`);
        setSelection(null); setNotice('Reset-Link erstellt. Er gilt 60 Minuten und nur einmal. Bitte sicher an die Person weitergeben.');
        return;
      }
      setData(body as MembersResponse);
      setSelection(null);
      setNotice('Die Änderung wurde gespeichert. Bitte prüfen Sie die Übergabe.');
    } catch (saveError) {
      if (aliveRef.current) setError(saveError instanceof Error ? saveError.message : 'Die Änderung konnte nicht gespeichert werden.');
    } finally {
      savingRef.current = false;
      if (aliveRef.current) setSaving(false);
    }
  }

  function openRoles(member: Member) { setError(''); setNotice(''); setRoleMember(member); }

  const availableRoles: AvailableRole[] = data?.availableRoles?.length
    ? data.availableRoles
    : ROLE_KEYS.map(key => ({ key, label: roleLabels[key] }));
  const roleLabelMap = Object.fromEntries(
    availableRoles.map(role => [role.key, role.label]));
  const visibleMembers = data ? filterMembers(data.members, query, roleLabelMap) : [];
  const activeAdmins = data?.members.filter(
    member => member.isActive && member.roles.includes('admin')).length;

  return <section className="card admin-page">
    <h2>Mitglieder verwalten</h2>
    <p>Deaktivieren sperrt den Zugang vorübergehend. Offboarding ist endgültig und pseudonymisiert die Person in diesem Verein.</p>
    {notice && <p role="status">{notice}</p>}
    {resetLink && <p className="invite-link"><input readOnly value={resetLink} aria-label="Reset-Link" /></p>}
    {!selection && error && <div role="alert" className="error">{error}
      <p><button type="button" className="ghost" onClick={() => void load()}>Erneut laden</button></p></div>}
    {loading ? <p>Mitglieder werden geladen …</p> : data && <>
      <MemberSearch label="Mitglied suchen" placeholder="Name, E-Mail, Team oder Rolle"
        value={query} onChange={setQuery} buttonDisplayMode={buttonDisplayMode} />
      {query.trim() && <p role="status">{visibleMembers.length === 1
        ? '1 Mitglied gefunden.' : `${visibleMembers.length} Mitglieder gefunden.`}</p>}
      {query.trim() && !visibleMembers.length
        ? <p>Keine Mitglieder gefunden. Bitte Suche anpassen oder zurücksetzen.</p>
        : <MembersList members={visibleMembers} viewerId={viewerId} isAdmin={isAdmin} onAction={open}
          activeAdmins={activeAdmins}
          canManageMembers={data.canManageMembers !== false}
          onEditRoles={openRoles} buttonDisplayMode={buttonDisplayMode}
          roleLabelMap={roleLabelMap} />}
    </>}
    {selection && <dialog ref={dialogRef} className="admin-dialog" aria-labelledby="admin-dialog-title"
      aria-describedby="admin-dialog-description" onCancel={event => {
        event.preventDefault();
        if (!savingRef.current) { setError(''); setSelection(null); }
      }}>
      <h2 id="admin-dialog-title">{actionLabels[selection.action]}: {selection.member.displayName}</h2>
      <div id="admin-dialog-description">
        {selection.action === 'deactivate' && <p>Der Zugang zu diesem Verein wird sofort gesperrt.
          Name, E-Mail, Rollen und Teams bleiben erhalten. Eine spätere Reaktivierung ist möglich.</p>}
        {selection.action === 'offboard' && <p>Das Offboarding ist endgültig: Der Zugang endet,
          die Person wird in diesem Verein pseudonymisiert und Rollen und Teamfunktionen enden.
          Eine Reaktivierung ist nicht möglich.</p>}
        {selection.action === 'password_reset_link' && <p>Ein einmaliger Link zum Setzen eines neuen Passworts wird erstellt. Bestehende Sitzungen werden beim Einlösen widerrufen.</p>}
        {selection.action === 'reactivate' && <p>Der Zugang zu diesem Verein wird wieder ermöglicht.</p>}
        {selection.action !== 'reactivate' && <p>Fälle, Schichten und Teamfunktionen bitte gesondert übergeben.
          Die Änderung ist auch ohne vorherige Übergabe möglich.</p>}
      </div>
      {error && <p className="error" role="alert">{error}</p>}
      <div className="admin-actions">
        <button type="button" className="ghost" autoFocus disabled={saving}
          onClick={() => { setError(''); setSelection(null); }}>Abbrechen</button>
        <button type="button" disabled={saving} onClick={() => void submit()}>
          {saving ? 'Wird gespeichert …' : actionLabels[selection.action]}</button>
      </div>
    </dialog>}
    {roleMember && <MemberRolesSheet tenantId={tenantId} csrfToken={csrfToken}
      viewerId={viewerId} isAdmin={isAdmin} member={roleMember}
      availableRoles={availableRoles} buttonDisplayMode={buttonDisplayMode}
      onClose={() => setRoleMember(null)}
      onSaved={body => { setData(body); setRoleMember(null);
        setNotice('Die Rollen wurden gespeichert.'); onRolesChanged?.(); }} />}
  </section>;
}
