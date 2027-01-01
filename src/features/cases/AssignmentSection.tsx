import { useEffect, useState } from 'react';
import { formatGermanDateTimeMedium } from '../../date-time';
import FormSheet from '../../FormSheet';
import IconButton, { type ButtonDisplayMode } from '../../IconButton';
import { ASSIGNMENT_DECLINE_OPEN_EVENT } from './case-navigation.js';

export type Assignment = {
  id: number; membershipId: number | null; memberName: string | null;
  stationId?: number | null; stationName?: string | null;
  veterinarianId?: number | null; veterinarianName?: string | null;
  targetType?: string | null;
  placeId: number | null; placeName: string | null;
  phase: string; phaseLabel: string;
  assignedByName: string | null; assignedAt: string;
  handoverNote: string | null; endedAt: string | null;
  endReason: string | null; declineReason: string | null; isActive: boolean;
};
export type Candidates = {
  members: { membershipId: number; displayName: string; roles: string[];
    teams?: { id: number; name: string }[] }[];
  teams?: { id: number; name: string }[];
  places: { id: number; name: string; stationId: number;
    ownerMembershipId: number | null; locationKind: string;
    locationLabel?: string; purposes?: string[]; purposeLabels?: string[];
    capacity: number; occupied: number; free: number }[];
  placeTotals?: { ownerMembershipId: number; stationId: number;
    locationKind: string; purpose: string | null; free: number; total: number;
    occupied?: number }[];
  stations?: { id: number; name: string; code: string }[];
  veterinarians?: { id: number; name: string; contactPerson: string | null;
    city: string | null }[];
} | null;

export type TargetType = 'innen' | 'aussen' | 'station' | 'tierarzt';
export const TARGET_LABELS: Record<TargetType, string> = {
  innen: 'Innenpäppler', aussen: 'Außenpäppler', station: 'Station',
  tierarzt: 'Tierarzt',
};
const END_LABELS: Record<string, string> = {
  uebergabe: 'Übergabe', ablehnung: 'Abgelehnt', entzug: 'Zuweisung entzogen',
  abschluss: 'Fall abgeschlossen',
};

export function phaseGroups(roles: string[]): string[] {
  const groups: string[] = [];
  if (roles.includes('stationsleitung') || roles.includes('stationspersonal')) groups.push('station');
  if (roles.includes('innenpaeppler')) groups.push('innen');
  if (roles.includes('aussenpaeppler')) groups.push('aussen');
  if (roles.includes('tierarzt')) groups.push('tierarzt');
  return groups;
}

export function eligiblePlaces(candidates: Candidates, stationId: number,
  membershipId: number | null, roles: string[]) {
  if (!candidates || membershipId === null) return [];
  const groups = phaseGroups(roles);
  if (groups.length === 0
    || (groups.length === 1 && groups[0] === 'tierarzt')) return [];
  return candidates.places.filter(place => place.stationId === stationId
    && (place.ownerMembershipId === null
      || (place.ownerMembershipId === membershipId
        && groups.includes(place.locationKind))));
}

const LOCATION_LABELS: Record<string, string> = {
  innen: 'Innenplatz', aussen: 'Außenplatz',
};
export function placeOptionLabel(place: NonNullable<Candidates>['places'][number]): string {
  const kind = place.locationLabel ?? LOCATION_LABELS[place.locationKind] ?? place.locationKind;
  const purposes = (place.purposeLabels ?? []).join(', ');
  return `${place.name} · ${kind}${purposes ? ` · ${purposes}` : ''} (#${place.id})`
    + ` (${place.free} frei von ${place.capacity}, ${place.occupied} belegt)`;
}

/** Personen zum Zieltyp (#204): passende Rolle, frei/gesamt aus den
 *  Platzsummen der Fall-Station. Kompakt fuer 50-100 Personen:
 *  Team-Filter, volle Personen standardmaessig ausgeblendet
 *  (aktuell zugewiesene Person bleibt sichtbar), Sortierung
 *  meiste freie Plaetze zuerst, dann Name. */
export function targetPersons(candidates: Candidates, target: TargetType,
  stationId: number, query: string,
  options: { teamId?: number | null; showFull?: boolean;
    currentMembershipId?: number | null } = {}) {
  if (!candidates) return [];
  const role = target === 'innen' ? 'innenpaeppler'
    : target === 'aussen' ? 'aussenpaeppler' : null;
  const q = query.trim().toLocaleLowerCase('de-DE');
  return candidates.members
    .filter(member => role !== null && member.roles.includes(role))
    .filter(member => !options.teamId
      || (member.teams ?? []).some(team => team.id === options.teamId))
    .filter(member => q === ''
      || member.displayName.toLocaleLowerCase('de-DE').includes(q)
      || (member.teams ?? []).some(team =>
        team.name.toLocaleLowerCase('de-DE').includes(q)))
    .map(member => {
      const totals = (candidates.placeTotals ?? []).filter(total =>
        total.ownerMembershipId === member.membershipId
        && total.stationId === stationId
        && total.purpose === null && total.locationKind === target);
      const total = totals.reduce((sum, item) => sum + item.total, 0);
      const free = totals.reduce((sum, item) => sum + item.free, 0);
      return { ...member, free, total,
        occupied: totals.reduce((sum, item) => sum + (item.occupied ?? 0), 0) };
    })
    .filter(person => options.showFull || person.free > 0
      || person.membershipId === options.currentMembershipId)
    .sort((a, b) => b.free - a.free
      || a.displayName.localeCompare(b.displayName, 'de-DE'));
}

export const ROLE_LABELS: Record<string, string> = {
  admin: 'Admin', stationsleitung: 'Stationsleitung',
  stationspersonal: 'Stationspersonal', innenpaeppler: 'Innenpäppler',
  aussenpaeppler: 'Außenpäppler', labor: 'Labor', tierarzt: 'Tierarzt',
};

/** Freie eigene Plätze der Person zum Zieltyp. */
export function targetPlaces(candidates: Candidates, target: TargetType,
  stationId: number, membershipId: number | null) {
  if (!candidates || membershipId === null) return [];
  return candidates.places.filter(place => place.stationId === stationId
    && place.ownerMembershipId === membershipId && place.free > 0
    && place.locationKind === target);
}

const formatDateTime = (value: string | null) =>
  formatGermanDateTimeMedium(value, value ?? '');

function assignmentTarget(assignment: Assignment | null): TargetType {
  const target = assignment?.targetType;
  if (target === 'innen' || target === 'aussen' || target === 'station'
    || target === 'tierarzt') return target;
  // Altbestand aus der Vorschau: Winterschlaf war kurz ein Zieltyp,
  // ist aber nur ein Zweck des Aussenplatzes (Phase bleibt massgeblich).
  if (target === 'winterschlaf') return assignment?.phase === 'innen' ? 'innen' : 'aussen';
  if (assignment?.phase === 'innen') return 'innen';
  if (assignment?.phase === 'aussen') return 'aussen';
  if (assignment?.phase === 'tierarzt') return 'tierarzt';
  return 'station';
}
function assignmentName(assignment: Assignment): string {
  return assignment.memberName ?? assignment.veterinarianName
    ?? assignment.stationName ?? 'Station';
}

// Schnellaktion „Zuweisung“ im Kartenkopf (#209): CasesView
// wechselt in den Stammdaten-Tab und meldet das Öffnen per Event
// mit Fall-/Vereinsreferenz (Muster Verlauf #207), das Formular
// selbst bleibt hier. Rechte prüft weiter die API beim Speichern.
export const ASSIGNMENT_OPEN_EVENT = 'hogcare:case-assignment-open';

export function AssignmentSection({ tenantId, caseId, stationId, status, assignment,
  history, candidates, canAssign, isAssignedToMe, csrfToken, onCsrfToken, onChanged,
  buttonDisplayMode }: {
  tenantId: number; caseId: number; stationId: number;
  status: 'aktiv' | 'abgeschlossen'; assignment: Assignment | null;
  history: Assignment[]; candidates: Candidates; canAssign: boolean;
  isAssignedToMe: boolean; csrfToken: string;
  onCsrfToken: (token: string) => void; onChanged: () => void;
  buttonDisplayMode?: ButtonDisplayMode;
}) {
  const [target, setTarget] = useState<TargetType>(assignmentTarget(assignment));
  const [search, setSearch] = useState('');
  const [teamId, setTeamId] = useState('');
  const [showFull, setShowFull] = useState(false);
  const [infoId, setInfoId] = useState<number | null>(null);
  const [personOpen, setPersonOpen] = useState(false);
  const [personActive, setPersonActive] = useState(-1);
  const [memberId, setMemberId] = useState(
    assignment?.membershipId ? String(assignment.membershipId) : '');
  const [placeId, setPlaceId] = useState(assignment?.placeId ? String(assignment.placeId) : '');
  const [stationSel, setStationSel] = useState(
    String(assignment?.stationId ?? stationId));
  const [vetId, setVetId] = useState(
    assignment?.veterinarianId ? String(assignment.veterinarianId) : '');
  const [vetCreate, setVetCreate] = useState(false);
  const [vetFields, setVetFields] = useState({ name: '', contactPerson: '',
    phone: '', email: '', street: '', postalCode: '', city: '', note: '' });
  const [vetDuplicates, setVetDuplicates] = useState<NonNullable<Candidates>['veterinarians']>([]);
  const [extraVets, setExtraVets] = useState<NonNullable<Candidates>['veterinarians']>([]);
  const [handoverNote, setHandoverNote] = useState(assignment?.handoverNote ?? '');
  const [declineReason, setDeclineReason] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [sheet, setSheet] = useState<'assign' | 'decline' | null>(null);
  const [initialAssign, setInitialAssign] = useState('');

  const stateKey = JSON.stringify([target, memberId, placeId, stationSel, vetId,
    vetCreate, vetFields, handoverNote]);

  useEffect(() => {
    if (sheet) return;
    setTarget(assignmentTarget(assignment));
    setMemberId(assignment?.membershipId ? String(assignment.membershipId) : '');
    setPlaceId(assignment?.placeId ? String(assignment.placeId) : '');
    setStationSel(String(assignment?.stationId ?? stationId));
    setVetId(assignment?.veterinarianId ? String(assignment.veterinarianId) : '');
    setHandoverNote(assignment?.handoverNote ?? '');
    setDeclineReason('');
  }, [assignment?.id, assignment?.handoverNote, sheet, stationId]);

  async function post(payload: Record<string, unknown>, success: string) {
    setBusy(true); setError(''); setNotice('');
    const request = (token: string) => fetch('api/case-assignments.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-HogCare-Request': '1',
        'X-CSRF-Token': token },
      body: JSON.stringify({ tenantId, caseId, ...payload }),
    });
    try {
      let response = await request(csrfToken);
      let body = await response.json().catch(() => ({}));
      if (response.status === 403 && body.code === 'csrf_invalid') {
        const me = await fetch('api/me.php');
        const fresh = await me.json().catch(() => ({}));
        if (me.ok && fresh.csrfToken) {
          onCsrfToken(fresh.csrfToken);
          response = await request(fresh.csrfToken);
          body = await response.json().catch(() => ({}));
        }
      }
      if (!response.ok) {
        const failure = new Error(body.error || 'Die Aktion konnte nicht ausgeführt werden.') as
          Error & { duplicates?: NonNullable<Candidates>['veterinarians']; code?: string };
        failure.duplicates = body.duplicates;
        failure.code = body.code;
        throw failure;
      }
      if (success) setNotice(success);
      return body;
    } catch (postError) {
      setError(postError instanceof Error ? postError.message
        : 'Die Aktion konnte nicht ausgeführt werden.');
      const duplicates = (postError as { duplicates?: NonNullable<Candidates>['veterinarians'] })?.duplicates;
      if (duplicates) setVetDuplicates(duplicates);
      if (postError instanceof Error && postError.message.includes('inzwischen geändert')) {
        setSheet(null);
        onChanged();
      } else if ((postError as { code?: string })?.code?.startsWith('place_')) {
        // Platz inzwischen belegt/deaktiviert (#204): Liste mit
        // frischen freien Plaetzen laden, Entwurf im offenen
        // Formular bleibt erhalten.
        onChanged();
      }
      return null;
    } finally { setBusy(false); }
  }

  function openAssign() {
    const nextTarget = assignmentTarget(assignment);
    const member = assignment?.membershipId ? String(assignment.membershipId) : '';
    const place = nextTarget === 'station' && assignment?.placeId
      ? String(assignment.placeId) : '';
    const station = String(assignment?.stationId ?? stationId);
    const vet = assignment?.veterinarianId ? String(assignment.veterinarianId) : '';
    const note = assignment?.handoverNote ?? '';
    setTarget(nextTarget); setMemberId(member); setPlaceId(place);
    setStationSel(station); setVetId(vet); setSearch('');
    setTeamId(''); setShowFull(false); setInfoId(null);
    setPersonOpen(false); setPersonActive(-1);
    setVetCreate(false); setVetDuplicates([]);
    setVetFields({ name: '', contactPerson: '', phone: '', email: '',
      street: '', postalCode: '', city: '', note: '' });
    setHandoverNote(note);
    setInitialAssign(JSON.stringify([nextTarget, member, place, station, vet,
      false, { name: '', contactPerson: '', phone: '', email: '', street: '',
        postalCode: '', city: '', note: '' }, note]));
    setError(''); setNotice(''); setSheet('assign');
  }
  function openDecline() {
    setDeclineReason(''); setError(''); setNotice(''); setSheet('decline');
  }
  const cancelButton = <IconButton icon="close" label="Abbrechen"
    className="ghost form-sheet-cancel-action" mode={buttonDisplayMode}
    disabled={busy} onClick={event => {
      event.currentTarget.closest('.form-sheet')
        ?.querySelector<HTMLButtonElement>('.form-sheet-close')?.click();
    }} />;

  const personOptions = { teamId: teamId ? Number(teamId) : null,
    currentMembershipId: assignment?.membershipId ?? null };
  const persons = targetPersons(candidates, target, stationId, search,
    { ...personOptions, showFull });
  const fullCount = targetPersons(candidates, target, stationId, search,
    { ...personOptions, showFull: true })
    .filter(person => person.free === 0
      && person.membershipId !== assignment?.membershipId).length;
  const teamOptions = (candidates?.teams ?? []).filter(team =>
    targetPersons(candidates, target, stationId, '',
      { teamId: team.id, showFull: true }).length > 0);
  const stationPlaces = (candidates?.places ?? []).filter(place =>
    place.stationId === Number(stationSel) && place.ownerMembershipId === null
    && place.free > 0);
  const allVets = [...(candidates?.veterinarians ?? []), ...(extraVets ?? [])]
    .filter((vet, index, list) => list.findIndex(item => item.id === vet.id) === index);
  const vetQuery = search.trim().toLocaleLowerCase('de-DE');
  const vets = allVets.filter(vet => vetQuery === ''
    || [vet.name, vet.contactPerson, vet.city].some(value =>
      (value ?? '').toLocaleLowerCase('de-DE').includes(vetQuery)));
  const vetMembers = (candidates?.members ?? []).filter(member =>
    member.roles.includes('tierarzt')
    && (vetQuery === '' || member.displayName.toLocaleLowerCase('de-DE').includes(vetQuery)));
  const selectedPersonInfo = targetPersons(candidates, target, stationId, '',
      { showFull: true })
      .find(person => String(person.membershipId) === memberId);
  const selectedPerson = selectedPersonInfo
    ?? candidates?.members.find(member => String(member.membershipId) === memberId);
  const selectedPlace = stationPlaces
    .find(place => String(place.id) === placeId)
    ?? (assignment?.placeId && String(assignment.placeId) === placeId
      ? { id: assignment.placeId, name: assignment.placeName ?? 'Aktueller Platz' } as
        NonNullable<Candidates>['places'][number]
      : undefined);
  const selectedStation = (candidates?.stations ?? [])
    .find(station => String(station.id) === stationSel);
  const selectedVet = allVets.find(vet => String(vet.id) === vetId);
  const summary = target === 'station'
    ? `Station: ${selectedStation?.name ?? '—'}${selectedPlace ? ` · ${selectedPlace.name}` : ''}`
    : target === 'tierarzt'
      ? `Tierarzt: ${selectedVet?.name ?? selectedPerson?.displayName ?? '—'}`
      : `${TARGET_LABELS[target]}: ${selectedPerson?.displayName ?? '—'}`
        + `${selectedPerson && 'free' in selectedPerson && 'total' in selectedPerson
          ? ` · ${selectedPerson.free} frei von ${selectedPerson.total} Plätzen, 1 wird belegt`
          : ''}`;

  // Uebergabe-Info gehoert zum urspruenglichen Ziel: nur bei exakt
  // diesem Ziel (Typ + ID) wiederherstellen, sonst leeren, damit
  // sie nicht ans falsche Ziel geht oder still geloescht wird.
  function noteFor(nextTarget: TargetType, nextMember: string,
    nextStation: string, nextVet: string) {
    const original = assignmentTarget(assignment);
    const isOriginal = nextTarget === original && (
      (nextTarget === 'station'
        && nextStation === String(assignment?.stationId ?? stationId))
      || (nextTarget === 'tierarzt' && assignment?.veterinarianId
        ? nextVet === String(assignment.veterinarianId)
        : nextMember !== '' && nextMember === String(assignment?.membershipId ?? '')));
    setHandoverNote(isOriginal ? assignment?.handoverNote ?? '' : '');
  }
  function chooseTarget(next: TargetType) {
    setTarget(next); setSearch(''); setTeamId(''); setShowFull(false);
    setInfoId(null); setPersonOpen(false); setPersonActive(-1); setError('');
    setMemberId(''); setPlaceId(''); setVetId(''); setVetCreate(false);
    setVetDuplicates([]);
    noteFor(next, '', stationSel, '');
  }
  function choosePerson(id: string) {
    // Kein Platzwahl-Schritt bei Paepplern (#204): nur die Anzahl
    // zaehlt, der Server belegt einen freien Platz.
    setMemberId(id); setVetId(''); setPlaceId('');
    setPersonOpen(false); setPersonActive(-1); setSearch('');
    noteFor(target, id, stationSel, '');
  }
  // Personen-Dropdown mit Filter (#210): Eingabe filtert nach
  // Name/Team, Pfeiltasten + Eingabe waehlen, Escape schliesst
  // nur das Dropdown (nicht das FormSheet).
  function personKeyDown(event: React.KeyboardEvent<HTMLInputElement>) {
    const selectable = persons.map((person, index) => ({ person, index }))
      .filter(({ person }) => person.free > 0
        || person.membershipId === assignment?.membershipId);
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      event.preventDefault();
      if (!personOpen) { setPersonOpen(true); setSearch(''); }
      if (selectable.length === 0) return;
      const at = selectable.findIndex(({ index }) => index === personActive);
      const next = event.key === 'ArrowDown'
        ? selectable[(at + 1) % selectable.length]
        : selectable[at <= 0 ? selectable.length - 1 : at - 1];
      setPersonActive(next.index);
      document.getElementById(`assignment-person-${next.index}`)
        ?.scrollIntoView({ block: 'nearest' });
    } else if (event.key === 'Enter') {
      event.preventDefault();
      const person = persons[personActive];
      if (personOpen && person && (person.free > 0
        || person.membershipId === assignment?.membershipId)) {
        choosePerson(String(person.membershipId));
      }
    } else if (event.key === 'Escape' && personOpen) {
      event.preventDefault(); event.stopPropagation();
      setPersonOpen(false); setPersonActive(-1); setSearch('');
    }
  }
  function chooseStation(id: string) {
    setStationSel(id);
    setPlaceId(assignment?.stationId && String(assignment.stationId) === id
      && assignment.placeId ? String(assignment.placeId) : '');
    noteFor('station', '', id, '');
  }
  function chooseVet(id: string) {
    setVetId(id); setMemberId('');
    noteFor('tierarzt', '', stationSel, id);
  }
  function chooseVetMember(id: string) {
    setMemberId(id); setVetId('');
    noteFor('tierarzt', id, stationSel, '');
  }

  async function createVet(confirmDuplicate: boolean) {
    const body = await post({ action: 'createVeterinarian', ...vetFields,
      ...(confirmDuplicate ? { confirmDuplicate: true } : {}) }, '');
    if (body?.veterinarian) {
      setExtraVets(current => [...(current ?? []), body.veterinarian]);
      setVetId(String(body.veterinarian.id)); setMemberId('');
      setVetCreate(false); setVetDuplicates([]);
      setVetFields({ name: '', contactPerson: '', phone: '', email: '',
        street: '', postalCode: '', city: '', note: '' });
      noteFor('tierarzt', '', stationSel, String(body.veterinarian.id));
      setNotice('Tierarzt angelegt und ausgewählt.');
    }
  }

  const closed = status === 'abgeschlossen';
  // Öffnen per Schnellaktion (#209): nur für genau diesen Fall in
  // diesem Verein und nur, wenn der Zuweisungs-Button hier auch
  // sichtbar wäre (aktiv, canAssign, Kandidaten geladen). Ein
  // bereits offenes Formular wird nicht überschrieben.
  useEffect(() => {
    const onOpen = (event: Event) => {
      const target = (event as CustomEvent<{ tenantId: number; caseId: number }>).detail;
      if (target?.tenantId !== tenantId || target?.caseId !== caseId) return;
      if (closed || !canAssign || !candidates || sheet || busy) return;
      openAssign();
    };
    window.addEventListener(ASSIGNMENT_OPEN_EVENT, onOpen);
    return () => window.removeEventListener(ASSIGNMENT_OPEN_EVENT, onOpen);
    // openAssign liest die aktuelle Zuweisung: bei deren Wechsel
    // Listener mit frischem Stand neu registrieren.
  }, [tenantId, caseId, closed, canAssign, candidates, sheet, busy, assignment]);
  // Ablehnung per Schnellaktion (#168, Copilot #231): öffnet das
  // Ablehnungs-Formular direkt statt nur den Stammdaten-Tab zu
  // zeigen. Nur eigener Fall/Verein und nur, wenn der
  // Ablehnungs-Button hier auch sichtbar wäre (aktiv, mir
  // zugewiesen); ein offenes Formular wird nicht ersetzt. Der
  // Sender bekommt handled, sobald die Anfrage hier angekommen
  // ist, damit ein schnelles Abbrechen nicht erneut öffnet.
  useEffect(() => {
    const onDecline = (event: Event) => {
      const detail = (event as CustomEvent<{ tenantId: number; caseId: number;
        handled?: boolean }>).detail;
      if (detail?.tenantId !== tenantId || detail?.caseId !== caseId) return;
      detail.handled = true;
      if (sheet === 'decline' || busy) return;
      if (closed || !isAssignedToMe || !assignment || sheet) {
        setNotice('Eine Ablehnung ist nur für die Ihnen aktuell '
          + 'zugewiesene aktive Zuweisung möglich.');
        return;
      }
      openDecline();
    };
    window.addEventListener(ASSIGNMENT_DECLINE_OPEN_EVENT, onDecline);
    return () => window.removeEventListener(ASSIGNMENT_DECLINE_OPEN_EVENT, onDecline);
  }, [tenantId, caseId, closed, isAssignedToMe, assignment, sheet, busy]);
  return <section className="cases-assignment" aria-label="Zuweisung">
    <h3>Zuweisung</h3>
    {assignment
      ? <p><strong>{assignmentName(assignment)}</strong>
          {' · '}{assignment.phaseLabel}
          {assignment.placeName ? ` · ${assignment.placeName}` : ''}
          {isAssignedToMe ? ' · Ihnen zugewiesen' : ''}
          <br /><span className="muted">Seit {formatDateTime(assignment.assignedAt)}
          {assignment.assignedByName ? `, zugewiesen von ${assignment.assignedByName}` : ''}</span>
          {assignment.handoverNote && <><br />Übergabe-Info: {assignment.handoverNote}</>}
        </p>
      : <p>Nicht zugewiesen{closed ? ' (Fall abgeschlossen)' : ' – wartet auf Zuweisung durch die Station'}.</p>}
    {error && !sheet && <p className="error" role="alert">{error}</p>}
    {notice && <p role="status">{notice}</p>}

    {!closed && canAssign && candidates && <div className="cases-assignment-actions">
      <IconButton icon="edit" label={assignment ? 'Zuweisung ändern' : 'Zuweisen'}
        mode={buttonDisplayMode} disabled={busy} onClick={openAssign} />
    </div>}
    {!closed && canAssign && candidates && sheet === 'assign' &&
    <FormSheet open title={assignment ? 'Zuweisung ändern' : 'Fall zuweisen'}
      subtitle="Zuerst Zieltyp wählen, dann Ziel. Die Zuweisung gilt sofort."
      dirty={stateKey !== initialAssign}
      busy={busy} buttonDisplayMode={buttonDisplayMode} onClose={() => { setSheet(null); setError(''); }}>
    <form className="cases-assignment-form"
      onSubmit={event => {
        event.preventDefault();
        if ((target === 'innen' || target === 'aussen') && !memberId) {
          setError('Bitte eine Person mit freiem Platz auswählen.'); return;
        }
        if (target === 'tierarzt' && !vetId && !memberId) {
          setError('Bitte einen Tierarzt auswählen oder neu anlegen.'); return;
        }
        void post({
          action: 'assign', targetType: target,
          membershipId: target === 'station' || (target === 'tierarzt' && vetId)
            ? null : Number(memberId),
          stationId: target === 'station' ? Number(stationSel) : null,
          veterinarianId: target === 'tierarzt' && vetId ? Number(vetId) : null,
          // Paeppler: kein konkreter Platz, Server belegt einen
          // freien Platz (Anzahl). Nur Station optional konkret.
          placeId: target === 'station' && placeId ? Number(placeId) : null,
          expectedCurrentAssignmentId: assignment?.id ?? null,
          handoverNote: handoverNote.trim() || null,
          ...(assignment ? { expectedHandoverNote: assignment.handoverNote } : {}),
        }, 'Zuweisung gespeichert und sofort wirksam.')
          .then(saved => { if (saved) { setSheet(null); onChanged(); } });
      }}>
      <fieldset className="cases-assignment-targets">
        <legend>1. Zieltyp</legend>
        {(Object.keys(TARGET_LABELS) as TargetType[]).map(key =>
          <label key={key}>
            <input type="radio" name="assignment-target" value={key}
              checked={target === key} disabled={busy}
              onChange={() => chooseTarget(key)} /> {TARGET_LABELS[key]}
          </label>)}
      </fieldset>

      {(target === 'innen' || target === 'aussen') && <>
        <div className="cases-assignment-filters">
          <label>2. Person
            <span className="cases-assignment-combobox"
              onBlur={event => {
                if (!event.currentTarget.contains(event.relatedTarget)) {
                  setPersonOpen(false); setPersonActive(-1); setSearch('');
                }
              }}>
              <input type="text" disabled={busy} autoComplete="off"
                value={personOpen ? search : selectedPerson?.displayName ?? ''}
                placeholder="Person wählen – Name oder Team filtern"
                aria-label="Person wählen" role="combobox"
                aria-expanded={personOpen} aria-autocomplete="list"
                aria-controls={personOpen ? 'assignment-persons' : undefined}
                aria-activedescendant={personOpen && personActive >= 0
                  ? `assignment-person-${personActive}` : undefined}
                onFocus={() => { if (!personOpen) {
                  setPersonOpen(true); setSearch(''); setPersonActive(-1); } }}
                onClick={() => { if (!personOpen) {
                  setPersonOpen(true); setSearch(''); setPersonActive(-1); } }}
                onKeyDown={personKeyDown}
                onChange={event => { setSearch(event.target.value);
                  setPersonOpen(true); setPersonActive(-1); }} />
              <span className="cases-assignment-combobox-chevron"
                aria-hidden="true">▾</span>
              {personOpen && <ul id="assignment-persons" role="listbox"
                aria-label="Personen" className="cases-assignment-dropdown">
                {persons.map((person, index) => {
                  const isCurrent = person.membershipId === assignment?.membershipId;
                  const disabled = busy || (person.free === 0 && !isCurrent);
                  return <li key={person.membershipId}
                    id={`assignment-person-${index}`} role="option"
                    aria-selected={String(person.membershipId) === memberId}
                    aria-disabled={disabled || undefined}>
                    <button type="button" tabIndex={-1} disabled={disabled}
                      className={index === personActive ? 'active' : undefined}
                      onMouseEnter={() => setPersonActive(index)}
                      onClick={() => choosePerson(String(person.membershipId))}>
                      <span>{person.displayName}</span>
                      <span className="muted">{person.free > 0
                        ? `${person.free} frei von ${person.total}`
                        : isCurrent ? 'aktuell zugewiesen' : 'kein freier Platz'}</span>
                    </button>
                  </li>;
                })}
                {persons.length === 0 && <li className="muted">
                  Keine passende Person gefunden.
                  {fullCount > 0 && !showFull
                    ? ' Volle Personen sind ausgeblendet.' : ''}</li>}
              </ul>}
            </span></label>
          {teamOptions.length > 0 && <label>Team
            <select value={teamId} disabled={busy} aria-label="Team filtern"
              onChange={event => { setTeamId(event.target.value);
                setPersonActive(-1); }}>
              <option value="">Alle Teams</option>
              {teamOptions.map(team =>
                <option key={team.id} value={team.id}>{team.name}</option>)}
            </select></label>}
        </div>
        {fullCount > 0 && <label className="cases-assignment-showfull">
          <input type="checkbox" checked={showFull} disabled={busy}
            onChange={event => { setShowFull(event.target.checked);
              setPersonActive(-1); }} />
          <span>Volle anzeigen ({fullCount} ohne freien Platz)</span>
        </label>}
        {selectedPersonInfo && <>
          <div className="cases-assignment-actions cases-assignment-info-row">
            <button type="button" className="ghost cases-assignment-info-toggle"
              aria-expanded={infoId === selectedPersonInfo.membershipId} disabled={busy}
              aria-label={`Infos zu ${selectedPersonInfo.displayName}`}
              onClick={() => setInfoId(infoId === selectedPersonInfo.membershipId
                ? null : selectedPersonInfo.membershipId)}>
              {infoId === selectedPersonInfo.membershipId ? 'Infos ▴' : 'Infos ▾'}
            </button>
          </div>
          {infoId === selectedPersonInfo.membershipId &&
            <div className="cases-assignment-info">
              <span>Teams: {(selectedPersonInfo.teams ?? []).length > 0
                ? (selectedPersonInfo.teams ?? []).map(team => team.name).join(', ')
                : 'kein Team'}</span>
              <span>Rollen: {selectedPersonInfo.roles
                .map(role => ROLE_LABELS[role] ?? role).join(', ')}</span>
              <span>Plätze: {selectedPersonInfo.free} frei, {selectedPersonInfo.occupied} belegt
                von {selectedPersonInfo.total}
                {(() => { const purposes = [...new Set(targetPlaces(candidates,
                  target, stationId, selectedPersonInfo.membershipId)
                  .flatMap(place => place.purposeLabels ?? []))];
                  return purposes.length > 0 ? ` · ${purposes.join(', ')}` : ''; })()}</span>
            </div>}
        </>}
        <p className="muted">Ein freier Platz wird belegt; welcher konkrete
          Platz ist bei der Zuweisung egal – nur die Anzahl zählt.</p>
      </>}

      {target === 'station' && <>
        <label>2. Station
          <select required value={stationSel} disabled={busy}
            onChange={event => chooseStation(event.target.value)}>
            {(candidates.stations ?? []).map(station =>
              <option key={station.id} value={station.id}>
                {station.name}{station.code ? ` (${station.code})` : ''}</option>)}
          </select></label>
        <p className="muted">Ohne bestimmte Person – der Fall wird nur der Station zugeteilt.</p>
        <label>3. Stationsplatz (optional)
          <select value={placeId} disabled={busy}
            onChange={event => setPlaceId(event.target.value)}>
            <option value="">Kein Platz</option>
            {assignment?.placeId && String(assignment.stationId ?? stationId) === stationSel
              && !stationPlaces.some(place => place.id === assignment.placeId) &&
              <option value={assignment.placeId}>
                {assignment.placeName} (#{assignment.placeId}, aktuell)</option>}
            {stationPlaces.map(place =>
              <option key={place.id} value={place.id}>{placeOptionLabel(place)}</option>)}
          </select></label>
      </>}

      {target === 'tierarzt' && !vetCreate && <>
        <label>2. Tierarzt suchen
          <input type="search" value={search} disabled={busy}
            placeholder="Name, Praxis oder Ort" aria-label="Tierarzt suchen"
            onKeyDown={event => { if (event.key === 'Enter') event.preventDefault(); }}
            onChange={event => setSearch(event.target.value)} /></label>
        <div className="cases-assignment-list" role="group" aria-label="Tierärzte">
          {vets.map(vet =>
            <button key={`vet-${vet.id}`} type="button" aria-pressed={String(vet.id) === vetId}
              className={String(vet.id) === vetId ? 'selected' : 'ghost'}
              disabled={busy}
              onClick={() => chooseVet(String(vet.id))}>
              {vet.name}{vet.city ? ` · ${vet.city}` : ''}
              {vet.contactPerson ? ` · ${vet.contactPerson}` : ''}
            </button>)}
          {vetMembers.map(member =>
            <button key={`member-${member.membershipId}`} type="button" aria-pressed={String(member.membershipId) === memberId}
              className={String(member.membershipId) === memberId ? 'selected' : 'ghost'}
              disabled={busy}
              onClick={() => chooseVetMember(String(member.membershipId))}>
              {member.displayName} · Tierarzt (Benutzer)
            </button>)}
          {vets.length === 0 && vetMembers.length === 0 &&
            <p className="muted">Kein Tierarzt gefunden.</p>}
        </div>
        <div className="cases-assignment-actions">
          <IconButton icon="plus" label="Neuen Tierarzt anlegen" className="ghost"
            mode={buttonDisplayMode} disabled={busy}
            onClick={() => { setVetCreate(true); setVetDuplicates([]);
              setVetFields({ name: search.trim(), contactPerson: '', phone: '',
                email: '', street: '', postalCode: '', city: '', note: '' }); }} />
        </div>
      </>}

      {target === 'tierarzt' && vetCreate && <>
        <p><strong>Neuen Tierarzt anlegen</strong> (Kontakt, kein Benutzerkonto)</p>
        <div className="cases-assignment-fields">
          {([['name', 'Name/Praxis *'], ['contactPerson', 'Ansprechperson'],
            ['phone', 'Telefon'], ['email', 'E-Mail'], ['street', 'Adresse'],
            ['postalCode', 'PLZ'], ['city', 'Ort'], ['note', 'Notiz']] as const)
            .map(([key, label]) =>
              <label key={key}>{label}
                <input value={vetFields[key]} disabled={busy}
                  required={key === 'name'}
                  type="text" inputMode={key === 'email' ? 'email' : undefined}
                  onChange={event => { setVetDuplicates([]);
                    setVetFields(fields =>
                      ({ ...fields, [key]: event.target.value })); }} /></label>)}
        </div>
        {(vetDuplicates ?? []).length > 0 && <div>
          <p className="error" role="alert">Möglicher vorhandener Tierarzt:</p>
          <div className="cases-assignment-list">
            {(vetDuplicates ?? []).map(vet =>
              <button key={vet.id} type="button" className="ghost" disabled={busy}
                onClick={() => { setExtraVets(current => [...(current ?? []), vet]);
                  setVetCreate(false); setVetDuplicates([]);
                  setVetFields({ name: '', contactPerson: '', phone: '', email: '',
                    street: '', postalCode: '', city: '', note: '' });
                  chooseVet(String(vet.id)); }}>
                {vet.name}{vet.city ? ` · ${vet.city}` : ''} auswählen
              </button>)}
          </div>
        </div>}
        <div className="cases-assignment-actions">
          <IconButton icon="save" label={(vetDuplicates ?? []).length > 0 ? 'Trotzdem anlegen' : 'Tierarzt anlegen'} mode={buttonDisplayMode}
            disabled={busy || !vetFields.name.trim()}
            onClick={() => void createVet((vetDuplicates ?? []).length > 0)
              .catch(() => undefined)} />
          <IconButton icon="close" label="Zurück zur Suche"
            className="ghost cases-assignment-cancel" mode={buttonDisplayMode}
            disabled={busy} onClick={() => { setVetCreate(false); setVetDuplicates([]);
              setVetFields({ name: '', contactPerson: '', phone: '', email: '',
                street: '', postalCode: '', city: '', note: '' }); }} />
        </div>
      </>}

      <label className="wide">Übergabe-Info (optional)
        <textarea rows={2} maxLength={2000} value={handoverNote} disabled={busy}
          onChange={event => setHandoverNote(event.target.value)}
          placeholder="Wichtige Infos für das Zuweisungsziel" /></label>
      <p aria-live="polite"><strong>Zusammenfassung:</strong> {summary}</p>
      {error && <p className="error" role="alert">{error}</p>}
      <div className="cases-assignment-actions form-sheet-actions">
        <IconButton icon="save" type="submit" mode={buttonDisplayMode}
          label={assignment ? 'Übergabe speichern' : 'Zuweisen'}
          disabled={busy || vetCreate} />
        {cancelButton}
        {assignment && <IconButton icon="trash" label="Zuweisung entziehen"
          className="ghost" mode={buttonDisplayMode} disabled={busy}
          onClick={() => void post({ action: 'unassign',
            expectedCurrentAssignmentId: assignment.id },
            'Zuweisung entzogen. Der Fall ist wieder unzugeordnet.')
            .then(saved => { if (saved) { setSheet(null); onChanged(); } })} />}
      </div>
    </form></FormSheet>}
    {!closed && canAssign && !candidates &&
      <p className="muted">Zuweisungs-Kandidaten konnten nicht geladen werden.</p>}

    {!closed && isAssignedToMe && assignment && <div className="cases-assignment-actions">
      <IconButton icon="close" label="Zuweisung ablehnen" className="ghost"
        mode={buttonDisplayMode} disabled={busy} onClick={openDecline} />
    </div>}
    {!closed && isAssignedToMe && assignment && sheet === 'decline' &&
    <FormSheet open title="Zuweisung ablehnen"
      subtitle="Die Ablehnung geht an die zuweisende Gruppe zurück."
      dirty={declineReason !== ''} busy={busy}
      buttonDisplayMode={buttonDisplayMode} onClose={() => { setSheet(null); setError(''); }}>
    <form className="cases-assignment-form"
      onSubmit={event => {
        event.preventDefault();
        if (!declineReason.trim()) {
          setError('Ablehnungsgrund ist ein Pflichtfeld.'); return;
        }
        void post({ action: 'decline', expectedCurrentAssignmentId: assignment.id,
          reason: declineReason.trim() },
          'Ablehnung an die Station gemeldet. Der Fall bleibt erhalten und ist wieder unzugeordnet.')
          .then(saved => { if (saved) { setSheet(null); onChanged(); } });
      }}>
      <label>Zuweisung ablehnen – Grund (Pflichtfeld, geht an die Station)
        <textarea required rows={2} maxLength={1000} value={declineReason} disabled={busy}
          onChange={event => setDeclineReason(event.target.value)} /></label>
      {error && <p className="error" role="alert">{error}</p>}
      <div className="cases-assignment-actions form-sheet-actions">
        <IconButton icon="check" type="submit" label="Ablehnen"
          mode={buttonDisplayMode} disabled={busy} />
        {cancelButton}
      </div>
    </form></FormSheet>}

    {history.length > 0 && <>
      <h4>Zuweisungs-Historie</h4>
      <ul className="cases-assignment-history">
        {[...history].reverse().map(entry => <li key={entry.id}>
          <strong>{assignmentName(entry)}</strong>
          {' · '}{entry.phaseLabel}
          {entry.placeName ? ` · ${entry.placeName}` : ''}
          {' · '}{formatDateTime(entry.assignedAt)}
          {entry.isActive ? ' · aktiv'
            : ` · ${END_LABELS[entry.endReason ?? ''] ?? 'Beendet'}`}
          {entry.handoverNote && <><br />Übergabe-Info: {entry.handoverNote}</>}
          {entry.declineReason && <><br />Ablehnungsgrund: {entry.declineReason}</>}
        </li>)}
      </ul>
    </>}
  </section>;
}
