import { useEffect, useRef, useState } from 'react';
import './admin.css';

type Team = { id: number; name: string; teamRole: string };
export type Member = {
  id: number; userId: number | null; displayName: string; email: string | null;
  isActive: boolean; isOffboarded: boolean; canReactivate: boolean; roles: string[];
  teams: Team[]; cases: { id: number; caseNumber: string }[];
  shifts: { id: number; slotId: number; date: string; label: string }[];
};
type MembersResponse = { members: Member[] };
type Action = 'deactivate' | 'reactivate' | 'offboard' | 'password_reset_link';
type Selection = { member: Member; action: Action };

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

function dateLabel(date: string) {
  const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(date);
  return match ? `${match[3]}.${match[2]}.${match[1]}` : date;
}

export function MemberCard({ member, viewerId, isAdmin, activeAdmins, onAction, defaultExpanded = false }: {
  member: Member; viewerId: number; isAdmin: boolean; activeAdmins: number;
  onAction: (member: Member, action: Action) => void; defaultExpanded?: boolean;
}) {
  const [expanded, setExpanded] = useState(defaultExpanded);
  const detailsId = `admin-member-details-${member.id}`;
  const self = member.userId === viewerId;
  const protectedAdmin = member.roles.includes('admin') && !isAdmin;
  const lastAdmin = member.isActive && member.roles.includes('admin') && activeAdmins <= 1;
  const reason = self ? 'Die eigene Mitgliedschaft kann hier nicht geändert werden.'
    : protectedAdmin ? 'Nur Admins dürfen andere Admins verwalten.'
      : lastAdmin ? 'Der letzte aktive Admin kann nicht deaktiviert oder vollständig offboardet werden.' : '';
  const status = member.isOffboarded ? 'Ausgeschieden' : member.isActive ? 'Aktiv' : 'Deaktiviert';
  return <li className="admin-member">
    <div className="admin-member-heading">
      <div><h3>{member.displayName}</h3></div>
      <span className="badge">{status}</span>
    </div>
    <p>Rollen: {member.roles.map(role => roleLabels[role] ?? role).join(', ') || 'Keine'}</p>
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
        {member.isActive
          ? <button type="button" className="ghost" disabled={!!reason}
              onClick={() => onAction(member, 'deactivate')}>Deaktivieren</button>
          : member.canReactivate && !self && !protectedAdmin &&
            <button type="button" className="ghost"
              onClick={() => onAction(member, 'reactivate')}>Reaktivieren</button>}
        {member.isActive && <button type="button" className="ghost" disabled={self || protectedAdmin}
          onClick={() => onAction(member, 'password_reset_link')}>Reset-Link erstellen</button>}
        <button type="button" className="ghost" disabled={!!reason}
          onClick={() => onAction(member, 'offboard')}>Offboarding durchführen</button>
      </div>}
    </div>
  </li>;
}

export function MembersList({ members, viewerId, isAdmin, onAction }: {
  members: Member[]; viewerId: number; isAdmin: boolean;
  onAction: (member: Member, action: Action) => void;
}) {
  const activeAdmins = members.filter(member => member.isActive && member.roles.includes('admin')).length;
  if (!members.length) return <p>Keine Mitglieder vorhanden.</p>;
  return <ul className="admin-members">{members.map(member =>
    <MemberCard key={member.id} member={member} viewerId={viewerId} isAdmin={isAdmin}
      activeAdmins={activeAdmins} onAction={onAction} />)}</ul>;
}

export default function MembersView({ tenantId, csrfToken, viewerId, isAdmin }: {
  tenantId: number; csrfToken: string; viewerId: number; isAdmin: boolean;
}) {
  return <MembersContent key={tenantId} tenantId={tenantId} csrfToken={csrfToken}
    viewerId={viewerId} isAdmin={isAdmin} />;
}

function MembersContent({ tenantId, csrfToken, viewerId, isAdmin }: {
  tenantId: number; csrfToken: string; viewerId: number; isAdmin: boolean;
}) {
  const [data, setData] = useState<MembersResponse | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [resetLink, setResetLink] = useState('');
  const [selection, setSelection] = useState<Selection | null>(null);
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

  return <section className="card admin-page">
    <h2>Mitglieder verwalten</h2>
    <p>Deaktivieren sperrt den Zugang vorübergehend. Offboarding ist endgültig und pseudonymisiert die Person in diesem Verein.</p>
    {notice && <p role="status">{notice}</p>}
    {resetLink && <p className="invite-link"><input readOnly value={resetLink} aria-label="Reset-Link" /></p>}
    {!selection && error && <div role="alert" className="error">{error}
      <p><button type="button" className="ghost" onClick={() => void load()}>Erneut laden</button></p></div>}
    {loading ? <p>Mitglieder werden geladen …</p> : data &&
      <MembersList members={data.members} viewerId={viewerId} isAdmin={isAdmin} onAction={open} />}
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
  </section>;
}
