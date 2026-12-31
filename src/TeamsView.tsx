import { useCallback, useEffect, useRef, useState } from 'react';
import FormSheet from './FormSheet';
import IconButton, { type ButtonDisplayMode } from './IconButton';

type TeamRole = 'leader' | 'deputy' | 'member';
type PlaceCounts = { capacity: number; occupied: number; free: number };
type MemberPlaces = { innen: PlaceCounts; aussen: PlaceCounts };
type Member = {
  membershipId: number; displayName: string; teamRole: TeamRole; isRoleActive: boolean;
  places?: MemberPlaces | null;
};
type Team = {
  id: number; name: string; isActive: boolean;
  ownRole: TeamRole | null; canManageMembers: boolean; members: Member[];
  capacity?: MemberPlaces | null;
};
type Candidate = { membershipId: number; displayName: string };
type TeamsData = { teams: Team[]; candidates: Candidate[]; canCreate: boolean; withoutTeam?: Candidate[] };

const ROLE_LABEL: Record<TeamRole, string> = {
  leader: 'Teamleiter', deputy: 'Stellvertreter', member: 'Mitglied',
};

export function CapacityBar({ label, counts }: { label: string; counts: PlaceCounts }) {
  const percent = counts.capacity > 0
    ? Math.min(100, Math.round((counts.occupied / counts.capacity) * 100)) : 0;
  return <div className="capacity-row">
    <span className="capacity-label">{label}</span>
    <span className="capacity-bar" role="img"
      aria-label={`${label}: ${counts.free} frei, ${counts.occupied} von ${counts.capacity} belegt`}>
      <span className="capacity-fill" style={{ width: `${percent}%` }} />
    </span>
    <span className="capacity-text">{counts.free} frei · {counts.occupied} von {counts.capacity} belegt</span>
  </div>;
}

function initials(name: string) {
  return name.split(/\s+/).filter(Boolean).slice(0, 2)
    .map(part => part[0]?.toUpperCase() ?? '').join('') || '👥';
}

export function TeamMemberRow({ member, teamId, canManage, busy, act }: {
  member: Member; teamId: number; canManage: boolean; busy: boolean;
  act: (payload: Record<string, unknown>) => void;
}) {
  return <li className={member.teamRole === 'leader' && member.isRoleActive ? 'team-member-leader' : undefined}>
    <span className="team-member-main">
      <strong>{member.displayName}</strong>
      {member.places && (member.places.innen.capacity > 0 || member.places.aussen.capacity > 0) &&
        <span className="team-member-places">
          {member.places.innen.capacity > 0 &&
            <>Innen: {member.places.innen.free} frei von {member.places.innen.capacity}</>}
          {member.places.innen.capacity > 0 && member.places.aussen.capacity > 0 && ' · '}
          {member.places.aussen.capacity > 0 &&
            <>Außen: {member.places.aussen.free} frei von {member.places.aussen.capacity}</>}
        </span>}
    </span>
    {canManage
      ? <span className="team-member-actions">
          {member.isRoleActive
            ? <>
                <label className="sr-only" htmlFor={`role-${teamId}-${member.membershipId}`}>Teamrolle von {member.displayName}</label>
                <select id={`role-${teamId}-${member.membershipId}`} value={member.teamRole} disabled={busy}
                  onChange={e => act({ action: 'setMemberRole', teamId, membershipId: member.membershipId, teamRole: e.target.value })}>
                  {(Object.keys(ROLE_LABEL) as TeamRole[]).map(role =>
                    <option key={role} value={role}>{ROLE_LABEL[role]}</option>)}
                </select>
              </>
            : <span>Bisherige Teamrolle (inaktiv): {ROLE_LABEL[member.teamRole]}</span>}
          <button type="button" className="ghost" disabled={busy}
            onClick={() => act({ action: 'removeMember', teamId, membershipId: member.membershipId })}>
            Entfernen</button>
        </span>
      : <span>{member.isRoleActive ? ROLE_LABEL[member.teamRole] : `Bisherige Teamrolle (inaktiv): ${ROLE_LABEL[member.teamRole]}`}</span>}
  </li>;
}

/** Teams-Verwaltung (Issue #17). Rechte entscheidet das Backend;
 *  canCreate/canManageMembers steuern nur die Sichtbarkeit. */
type TeamForm =
  | { kind: 'create' }
  | { kind: 'rename'; teamId: number; teamName: string }
  | { kind: 'add'; teamId: number; teamName: string };

export default function TeamsView({ tenantId, csrfToken, buttonDisplayMode, reloadCounter = 0 }: {
  tenantId: number; csrfToken: string; buttonDisplayMode?: ButtonDisplayMode;
  reloadCounter?: number;
}) {
  const [data, setData] = useState<TeamsData | null>(null);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState(false);
  const [search, setSearch] = useState('');
  // Anlegen/Umbenennen/Person hinzufuegen im gemeinsamen FormSheet
  // (#176 Scheibe 2) statt Inline-Formularen und window.prompt.
  const [form, setForm] = useState<TeamForm | null>(null);
  const [formName, setFormName] = useState('');
  const [formMembershipId, setFormMembershipId] = useState('');
  const [formTeamRole, setFormTeamRole] = useState<TeamRole>('member');
  const [formError, setFormError] = useState('');
  const [initialForm, setInitialForm] = useState('');

  // Generation guard: TeamsView stays mounted across a Verein switch, so a
  // late GET/POST response for the previous tenant must never render under
  // the new one.
  const generationRef = useRef(0);
  // Load-Sequenz je GET: ueberlappende Refreshes (wiederholtes
  // Umschalten, #237) duerfen nicht mit derselben Generation
  // laufen, sonst ueberschreibt eine spaete alte Antwort die
  // neuere (Copilot-Fund PR #242). Getrennt von der Generation,
  // damit ein laufender POST nicht verworfen wird.
  const loadSeqRef = useRef(0);
  // Reload-Zaehler beim Mount merken: der Erst-Load laeuft schon,
  // nur spaetere Aenderungen laden erneut (#237, kein Doppel-GET).
  const seenReloadCounterRef = useRef(reloadCounter);

  const load = useCallback(async (generation: number) => {
    const seq = ++loadSeqRef.current;
    try {
      const response = await fetch(`api/teams.php?tenantId=${tenantId}`);
      const body = await response.json().catch(() => ({}));
      if (generation !== generationRef.current || seq !== loadSeqRef.current) return;
      if (!response.ok) throw new Error(body.error || 'Teams konnten nicht geladen werden.');
      setData(body as TeamsData);
      setError('');
    } catch (e) {
      if (generation !== generationRef.current || seq !== loadSeqRef.current) return;
      setError(e instanceof Error ? e.message : 'Teams konnten nicht geladen werden.');
    }
  }, [tenantId]);

  useEffect(() => {
    const generation = ++generationRef.current;
    setData(null);
    setError('');
    setBusy(false);
    setSearch('');
    setNotice('');
    setForm(null);
    setFormError('');
    void load(generation);
    return () => {
      if (generationRef.current === generation) generationRef.current += 1;
    };
  }, [load]);

  // Umschalten im gemeinsamen Bereich (#237) laedt frisch, ohne
  // Suche/Formular zu verwerfen.
  useEffect(() => {
    if (reloadCounter === seenReloadCounterRef.current) return;
    seenReloadCounterRef.current = reloadCounter;
    if (reloadCounter > 0) void load(generationRef.current);
  }, [reloadCounter, load]);

  async function act(payload: Record<string, unknown>,
    reportError: (message: string) => void = setError) {
    const generation = generationRef.current;
    setBusy(true);
    try {
      const response = await fetch('api/teams.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-HogCare-Request': '1', 'X-CSRF-Token': csrfToken },
        body: JSON.stringify({ tenantId, ...payload }),
      });
      const body = await response.json().catch(() => ({}));
      if (generation !== generationRef.current) return false;
      if (!response.ok) throw new Error(body.error || 'Aktion fehlgeschlagen.');
      // Laufende Refresh-GETs sind aelter als dieses POST-Ergebnis
      // und duerfen es nicht mehr ueberschreiben.
      loadSeqRef.current += 1;
      if (body.teams) setData(body as TeamsData); else await load(generation);
      if (generation !== generationRef.current) return false;
      reportError('');
      return true;
    } catch (e) {
      if (generation !== generationRef.current) return false;
      reportError(e instanceof Error ? e.message : 'Aktion fehlgeschlagen.');
      return false;
    } finally {
      if (generation === generationRef.current) setBusy(false);
    }
  }

  function openForm(next: TeamForm) {
    setForm(next);
    setFormError('');
    setError('');
    setNotice('');
    const name = next.kind === 'rename' ? next.teamName : '';
    setFormName(name);
    setFormMembershipId('');
    setFormTeamRole('member');
    setInitialForm(JSON.stringify({ name, membershipId: '', teamRole: 'member' }));
  }

  async function submitForm(event: React.FormEvent) {
    event.preventDefault();
    if (!form || busy) return;
    const payload = form.kind === 'create'
      ? { action: 'create', name: formName }
      : form.kind === 'rename'
        ? { action: 'rename', teamId: form.teamId, name: formName }
        : {
            action: 'addMember', teamId: form.teamId,
            membershipId: Number(formMembershipId), teamRole: formTeamRole,
          };
    if (await act(payload, setFormError)) {
      setNotice(form.kind === 'create' ? 'Team angelegt.'
        : form.kind === 'rename' ? 'Team umbenannt.' : 'Person hinzugefügt.');
      setForm(null);
    }
  }

  const formDirty = form !== null && JSON.stringify({
    name: formName, membershipId: formMembershipId, teamRole: formTeamRole,
  }) !== initialForm;

  if (!data) {
    return <section className="card"><h2>Teams</h2>
      {error ? <p className="error" role="alert">{error}</p> : <p>Teams werden geladen …</p>}</section>;
  }

  const query = search.trim().toLowerCase();
  const visibleWithoutTeam = (data.withoutTeam ?? []).filter(person =>
    query === '' || person.displayName.toLowerCase().includes(query));
  const visibleTeams = data.teams.filter(team =>
    query === '' || team.name.toLowerCase().includes(query)
      || team.members.some(m => m.displayName.toLowerCase().includes(query)));

  return <>
    <section className="card"><h2>Teams</h2>
      <p>Teams sind unabhängig von Rollen und können stationsübergreifend sein.
        Ein Teamwechsel ändert keine Fallrechte. Entfernen und Deaktivieren
        sind blockiert, solange aktive Fälle, offene Schichten oder offene
        Aufgaben bestehen.</p>
      {notice && <p className="ok" role="status">{notice}</p>}
      {error && <p className="error" role="alert">{error}</p>}
      {data.canCreate && <p className="team-admin-actions">
        <IconButton icon="plus" label="Team anlegen" mode={buttonDisplayMode}
          disabled={busy} onClick={() => openForm({ kind: 'create' })} />
      </p>}
      {data.teams.length === 0 && <p>Noch keinem Team zugeordnet.</p>}
      {(data.teams.length > 1 || (data.withoutTeam?.length ?? 0) > 0) && <label>Team oder Person suchen
        <input value={search} onChange={e => setSearch(e.target.value)} placeholder="Name" /></label>}
    </section>
    {visibleWithoutTeam.length > 0 && <section className="card">
      <h2>Ohne Team ({visibleWithoutTeam.length})</h2>
      <p className="muted">Diese Personen sind keinem aktiven Team zugeordnet.
        Nur für Stationsleitung und Admin sichtbar.</p>
      <ul className="rows">{visibleWithoutTeam.map(person =>
        <li key={person.membershipId}><strong>{person.displayName}</strong></li>)}</ul>
    </section>}
    {visibleTeams.map(team => {
      const available = data.candidates.filter(c => !team.members.some(m => m.membershipId === c.membershipId));
      const leaders = team.members.filter(m => m.teamRole === 'leader' && m.isRoleActive);
      const deputies = team.members.filter(m => m.teamRole === 'deputy' && m.isRoleActive);
      return <section className="card team-card" key={team.id}>
        <div className="team-card-head">
          <span className="team-avatar" aria-hidden="true">{initials(team.name)}</span>
          <div className="team-card-title">
            <h2>{team.name}</h2>
            <p className="team-card-meta">
              {team.members.length} {team.members.length === 1 ? 'Mitglied' : 'Mitglieder'}
              {leaders.length > 0 && <> · Leitung: <strong>{leaders.map(m => m.displayName).join(', ')}</strong></>}
              {deputies.length > 0 && <> · Stellvertretung: <strong>{deputies.map(m => m.displayName).join(', ')}</strong></>}
              {leaders.length === 0 && team.isActive && ' · Keine Teamleitung'}
            </p>
          </div>
          <span className={team.isActive ? 'badge active' : 'badge'}>{team.isActive ? 'Aktiv' : 'Deaktiviert'}</span>
        </div>
        {team.capacity && (team.capacity.innen.capacity > 0 || team.capacity.aussen.capacity > 0) &&
          <div className="team-capacity">
            {team.capacity.innen.capacity > 0 &&
              <CapacityBar label="Innenplätze" counts={team.capacity.innen} />}
            {team.capacity.aussen.capacity > 0 &&
              <CapacityBar label="Außenplätze" counts={team.capacity.aussen} />}
          </div>}
        {team.ownRole && <p>Ihre Rolle: {ROLE_LABEL[team.ownRole]}</p>}
        {team.members.length === 0 ? <p>Noch keine Mitglieder.</p>
          : <ul className="rows">{team.members.map(member =>
            <TeamMemberRow key={member.membershipId} member={member} teamId={team.id}
              canManage={team.canManageMembers && team.isActive} busy={busy} act={act} />)}</ul>}
        {(team.canManageMembers || data.canCreate) && <p className="team-admin-actions">
          {team.canManageMembers && team.isActive && available.length > 0 &&
            <IconButton icon="person-plus" className="ghost" mode={buttonDisplayMode}
              disabled={busy}
              label={`Person zu Team ${team.name} hinzufügen`} visibleLabel="Person hinzufügen"
              onClick={() => openForm({ kind: 'add', teamId: team.id, teamName: team.name })} />}
          {data.canCreate && <>
            <IconButton icon="edit" className="ghost" mode={buttonDisplayMode}
              disabled={busy} label={`Team ${team.name} umbenennen`} visibleLabel="Umbenennen"
              onClick={() => openForm({ kind: 'rename', teamId: team.id, teamName: team.name })} />
            <IconButton icon={team.isActive ? 'void' : 'check'} className="ghost"
              mode={buttonDisplayMode} disabled={busy}
              label={team.isActive ? `Team ${team.name} deaktivieren` : `Team ${team.name} aktivieren`}
              visibleLabel={team.isActive ? 'Deaktivieren' : 'Aktivieren'}
              onClick={() => void act({ action: 'setActive', teamId: team.id, isActive: !team.isActive })} />
          </>}
        </p>}
      </section>;
    })}
    {form && <FormSheet open
      title={form.kind === 'create' ? 'Team anlegen'
        : form.kind === 'rename' ? 'Team umbenennen' : 'Person hinzufügen'}
      subtitle={form.kind === 'add'
        ? `Team ${form.teamName} · Nach dem Speichern geht es zurück in dieselbe Teamliste mit Suche.`
        : 'Nach dem Speichern geht es zurück in dieselbe Teamliste mit Suche.'}
      dirty={formDirty} busy={busy} buttonDisplayMode={buttonDisplayMode}
      onClose={() => setForm(null)}>
      <form onSubmit={submitForm}>
        {formError && <p className="error" role="alert">{formError}</p>}
        {form.kind !== 'add'
          ? <label>{form.kind === 'create' ? 'Neues Team' : 'Neuer Teamname'}
              <input value={formName} onChange={e => setFormName(e.target.value)}
                minLength={2} maxLength={160} required placeholder="z. B. Team Nord" />
            </label>
          : <>
              <label>Person<select value={formMembershipId} required
                onChange={e => setFormMembershipId(e.target.value)}>
                <option value="">Bitte wählen</option>
                {data.candidates
                  .filter(c => !(data.teams.find(t => t.id === form.teamId)?.members ?? [])
                    .some(m => m.membershipId === c.membershipId))
                  .map(c => <option key={c.membershipId} value={c.membershipId}>{c.displayName}</option>)}
              </select></label>
              <label>Teamrolle<select value={formTeamRole}
                onChange={e => setFormTeamRole(e.target.value as TeamRole)}>
                {(Object.keys(ROLE_LABEL) as TeamRole[]).map(role =>
                  <option key={role} value={role}>{ROLE_LABEL[role]}</option>)}
              </select></label>
            </>}
        <div className="form-sheet-actions">
          <IconButton type="submit" icon="save" mode={buttonDisplayMode} disabled={busy}
            label={busy ? 'Speichern läuft …'
              : form.kind === 'create' ? 'Team anlegen'
                : form.kind === 'rename' ? 'Änderungen speichern' : 'Hinzufügen'} />
          <IconButton icon="close" className="ghost form-sheet-cancel-action"
            mode={buttonDisplayMode} label="Abbrechen" disabled={busy}
            onClick={event => {
              event.currentTarget.closest('.form-sheet')
                ?.querySelector<HTMLButtonElement>('.form-sheet-close')?.click();
            }} />
        </div>
      </form>
    </FormSheet>}
  </>;
}
