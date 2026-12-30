import { useCallback, useEffect, useRef, useState } from 'react';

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
export default function TeamsView({ tenantId, csrfToken }: { tenantId: number; csrfToken: string }) {
  const [data, setData] = useState<TeamsData | null>(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [newName, setNewName] = useState('');
  const [search, setSearch] = useState('');
  const [addSelection, setAddSelection] = useState<Record<number, { membershipId: string; teamRole: TeamRole }>>({});

  // Generation guard: TeamsView stays mounted across a Verein switch, so a
  // late GET/POST response for the previous tenant must never render under
  // the new one.
  const generationRef = useRef(0);

  const load = useCallback(async (generation: number) => {
    try {
      const response = await fetch(`api/teams.php?tenantId=${tenantId}`);
      const body = await response.json().catch(() => ({}));
      if (generation !== generationRef.current) return;
      if (!response.ok) throw new Error(body.error || 'Teams konnten nicht geladen werden.');
      setData(body as TeamsData);
      setError('');
    } catch (e) {
      if (generation !== generationRef.current) return;
      setError(e instanceof Error ? e.message : 'Teams konnten nicht geladen werden.');
    }
  }, [tenantId]);

  useEffect(() => {
    const generation = ++generationRef.current;
    setData(null);
    setError('');
    setBusy(false);
    setSearch('');
    setNewName('');
    setAddSelection({});
    void load(generation);
    return () => {
      if (generationRef.current === generation) generationRef.current += 1;
    };
  }, [load]);

  async function act(payload: Record<string, unknown>) {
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
      if (body.teams) setData(body as TeamsData); else await load(generation);
      if (generation !== generationRef.current) return false;
      setError('');
      return true;
    } catch (e) {
      if (generation !== generationRef.current) return false;
      setError(e instanceof Error ? e.message : 'Aktion fehlgeschlagen.');
      return false;
    } finally {
      if (generation === generationRef.current) setBusy(false);
    }
  }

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
      {error && <p className="error" role="alert">{error}</p>}
      {data.canCreate && <form className="team-form" onSubmit={async e => {
        e.preventDefault();
        if (await act({ action: 'create', name: newName })) setNewName('');
      }}>
        <label>Neues Team<input value={newName} onChange={e => setNewName(e.target.value)}
          minLength={2} maxLength={160} required placeholder="z. B. Team Nord" /></label>
        <button type="submit" disabled={busy}>Team anlegen</button>
      </form>}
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
      const selection = addSelection[team.id] ?? { membershipId: '', teamRole: 'member' as TeamRole };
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
        {team.canManageMembers && team.isActive && available.length > 0 && <form className="team-form"
          onSubmit={e => {
            e.preventDefault();
            if (selection.membershipId) void act({
              action: 'addMember', teamId: team.id,
              membershipId: Number(selection.membershipId), teamRole: selection.teamRole,
            });
          }}>
          <label>Person hinzufügen<select value={selection.membershipId} required
            onChange={e => setAddSelection(s => ({ ...s, [team.id]: { ...selection, membershipId: e.target.value } }))}>
            <option value="">Bitte wählen</option>
            {available.map(c => <option key={c.membershipId} value={c.membershipId}>{c.displayName}</option>)}
          </select></label>
          <label>Teamrolle<select value={selection.teamRole}
            onChange={e => setAddSelection(s => ({ ...s, [team.id]: { ...selection, teamRole: e.target.value as TeamRole } }))}>
            {(Object.keys(ROLE_LABEL) as TeamRole[]).map(role =>
              <option key={role} value={role}>{ROLE_LABEL[role]}</option>)}
          </select></label>
          <button type="submit" disabled={busy}>Hinzufügen</button>
        </form>}
        {data.canCreate && <p className="team-admin-actions">
          <button type="button" className="ghost" disabled={busy} onClick={() => {
            const name = window.prompt('Neuer Teamname', team.name);
            if (name) void act({ action: 'rename', teamId: team.id, name });
          }}>Umbenennen</button>{' '}
          <button type="button" className="ghost" disabled={busy}
            onClick={() => void act({ action: 'setActive', teamId: team.id, isActive: !team.isActive })}>
            {team.isActive ? 'Deaktivieren' : 'Aktivieren'}</button>
        </p>}
      </section>;
    })}
  </>;
}
