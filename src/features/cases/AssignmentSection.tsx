import { useEffect, useState } from 'react';
import { formatGermanDateTimeMedium } from '../../date-time';
import FormSheet from '../../FormSheet';

export type Assignment = {
  id: number; membershipId: number; memberName: string | null;
  placeId: number | null; placeName: string | null;
  phase: string; phaseLabel: string;
  assignedByName: string | null; assignedAt: string;
  handoverNote: string | null; endedAt: string | null;
  endReason: string | null; declineReason: string | null; isActive: boolean;
};
export type Candidates = {
  members: { membershipId: number; displayName: string; roles: string[] }[];
  places: { id: number; name: string; stationId: number;
    ownerMembershipId: number | null; locationKind: string;
    locationLabel?: string; purposes?: string[]; purposeLabels?: string[];
    capacity: number; occupied: number; free: number }[];
} | null;

const PHASE_LABELS: Record<string, string> = {
  station: 'Station', innen: 'Innenpflege', aussen: 'Außenpflege', tierarzt: 'Tierarzt',
};
const END_LABELS: Record<string, string> = {
  uebergabe: 'Übergabe', ablehnung: 'Abgelehnt', entzug: 'Zuweisung entzogen',
  abschluss: 'Fall abgeschlossen',
};

// Phasen, die zu den Rollen einer Person passen (wie Backend).
export function phaseGroups(roles: string[]): string[] {
  const groups: string[] = [];
  if (roles.includes('stationsleitung') || roles.includes('stationspersonal')) groups.push('station');
  if (roles.includes('innenpaeppler')) groups.push('innen');
  if (roles.includes('aussenpaeppler')) groups.push('aussen');
  if (roles.includes('tierarzt')) groups.push('tierarzt');
  return groups;
}

// Nur Plätze der Fall-Station: Stationsplätze oder eigene Plätze,
// deren Innen-/Außen-Art zur Rolle der Zielperson passt (Backend
// erzwingt dieselbe Regel); Tierarzt-Phase ist ohne Platz.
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

// Auswahltext mit Art/Zweck und interner Kennung (#184): Der
// persoenliche Name ist optional und nicht eindeutig, gleiche Namen
// derselben Person bleiben so sicher unterscheidbar.
export function placeOptionLabel(place: NonNullable<Candidates>['places'][number]): string {
  const kind = place.locationLabel ?? LOCATION_LABELS[place.locationKind] ?? place.locationKind;
  const purposes = (place.purposeLabels ?? []).join(', ');
  return `${place.name} · ${kind}${purposes ? ` · ${purposes}` : ''} (#${place.id})`
    + ` (${place.free} frei von ${place.capacity}, ${place.occupied} belegt)`;
}

const formatDateTime = (value: string | null) =>
  formatGermanDateTimeMedium(value, value ?? '');

// Schnellaktion „Zuweisung“ im Kartenkopf (#209): CasesView
// wechselt in den Stammdaten-Tab und meldet das Öffnen per Event
// mit Fall-/Vereinsreferenz (Muster Verlauf #207), das Formular
// selbst bleibt hier. Rechte prüft weiter die API beim Speichern.
export const ASSIGNMENT_OPEN_EVENT = 'hogcare:case-assignment-open';

export function AssignmentSection({ tenantId, caseId, stationId, status, assignment,
  history, candidates, canAssign, isAssignedToMe, csrfToken, onCsrfToken, onChanged }: {
  tenantId: number; caseId: number; stationId: number;
  status: 'aktiv' | 'abgeschlossen'; assignment: Assignment | null;
  history: Assignment[]; candidates: Candidates; canAssign: boolean;
  isAssignedToMe: boolean; csrfToken: string;
  onCsrfToken: (token: string) => void; onChanged: () => void;
}) {
  // Direkt aus der Zuweisung initialisieren (kein leerer Zwischenstand
  // vor dem Effekt unten, der spaetere Aenderungen nachzieht).
  const [memberId, setMemberId] = useState(assignment ? String(assignment.membershipId) : '');
  const [placeId, setPlaceId] = useState(assignment?.placeId ? String(assignment.placeId) : '');
  const [phase, setPhase] = useState(assignment && !assignment.placeId ? assignment.phase : '');
  const [handoverNote, setHandoverNote] = useState(assignment?.handoverNote ?? '');
  const [declineReason, setDeclineReason] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  // Bearbeiten/Erfassen im FormSheet-Overlay (#185, Muster #176)
  // statt dauerhafter Inline-Formulare.
  const [sheet, setSheet] = useState<'assign' | 'decline' | null>(null);
  const [initialAssign, setInitialAssign] = useState('');

  // Formular auf aktuelle Zuweisung vorbelegen, wenn sie sich ändert.
  // Die Übergabe-Info wird mit dem gespeicherten Stand vorbelegt:
  // Speichern ohne Änderung darf sie nicht löschen, Editieren/Leeren
  // bei gleicher Person/Platz aktualisiert sie (Backend), statt sie
  // als Replay still zu verwerfen.
  useEffect(() => {
    // Offenes Formular nicht durch einen Reload mit dem neuen Stand
    // ueberschreiben (Entwurf erhalten); nach Schliessen/erneutem
    // Oeffnen steht der frische Stand im Formular.
    if (sheet) return;
    setMemberId(assignment ? String(assignment.membershipId) : '');
    setPlaceId(assignment?.placeId ? String(assignment.placeId) : '');
    setPhase(assignment && !assignment.placeId ? assignment.phase : '');
    setHandoverNote(assignment?.handoverNote ?? '');
    setDeclineReason('');
  }, [assignment?.id, assignment?.handoverNote, sheet]);

  const member = candidates?.members.find(item => String(item.membershipId) === memberId);
  const groups = member ? phaseGroups(member.roles) : [];
  const places = eligiblePlaces(candidates, stationId,
    memberId ? Number(memberId) : null, member?.roles ?? []);
  // Aktueller Platz kann voll sein und fehlt dann in den Kandidaten.
  const currentPlaceMissing = assignment?.placeId
    && !places.some(place => place.id === assignment.placeId)
    && String(assignment.membershipId) === memberId;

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
        throw new Error(body.error || 'Die Aktion konnte nicht ausgeführt werden.');
      }
      setNotice(success);
      onChanged();
      return true;
    } catch (postError) {
      setError(postError instanceof Error ? postError.message
        : 'Die Aktion konnte nicht ausgeführt werden.');
      // Bei Konflikt (409) frischen Stand laden, nichts still
      // überschreiben und Formular schließen (wie Rollback/Fütterung):
      // Kein Weitersenden des Entwurfs gegen die neue Zuweisung.
      if (postError instanceof Error && postError.message.includes('inzwischen geändert')) {
        setSheet(null);
        onChanged();
      }
      return false;
    } finally { setBusy(false); }
  }

  function openAssign() {
    const member = assignment ? String(assignment.membershipId) : '';
    const place = assignment?.placeId ? String(assignment.placeId) : '';
    const initialPhase = assignment && !assignment.placeId ? assignment.phase : '';
    const note = assignment?.handoverNote ?? '';
    setMemberId(member); setPlaceId(place); setPhase(initialPhase);
    setHandoverNote(note);
    setInitialAssign(JSON.stringify([member, place, initialPhase, note]));
    setError(''); setNotice(''); setSheet('assign');
  }
  function openDecline() {
    setDeclineReason(''); setError(''); setNotice(''); setSheet('decline');
  }
  const cancelButton = <button type="button" className="ghost" disabled={busy}
    onClick={event => {
      event.currentTarget.closest('.form-sheet')
        ?.querySelector<HTMLButtonElement>('.form-sheet-close')?.click();
    }}>Abbrechen</button>;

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
  return <section className="cases-assignment" aria-label="Zuweisung">
    <h3>Zuweisung</h3>
    {assignment
      ? <p><strong>{assignment.memberName ?? 'Verantwortliche Person'}</strong>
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
      <button type="button" disabled={busy} onClick={openAssign}>
        {assignment ? 'Zuweisung ändern' : 'Zuweisen'}</button>
    </div>}
    {!closed && canAssign && candidates && sheet === 'assign' &&
    <FormSheet open title={assignment ? 'Zuweisung ändern' : 'Fall zuweisen'}
      subtitle="Die Zuweisung gilt sofort; eine Ablehnung geht an die zuweisende Gruppe zurück."
      dirty={JSON.stringify([memberId, placeId, phase, handoverNote]) !== initialAssign}
      busy={busy} onClose={() => { setSheet(null); setError(''); }}>
    <form className="cases-assignment-form"
      onSubmit={event => {
        event.preventDefault();
        if (!memberId) { setError('Bitte eine Person auswählen.'); return; }
        if (!placeId && groups.length > 1 && !phase) {
          setError('Bitte die Phase auswählen (die Person hat mehrere Rollen).'); return;
        }
        void post({
          action: 'assign', membershipId: Number(memberId),
          placeId: placeId ? Number(placeId) : null,
          ...(!placeId && phase ? { phase } : {}),
          expectedCurrentAssignmentId: assignment?.id ?? null,
          handoverNote: handoverNote.trim() || null,
          // Stand beim Laden: Backend meldet 409 statt eine inzwischen
          // geänderte Notiz still zu überschreiben.
          ...(assignment ? { expectedHandoverNote: assignment.handoverNote } : {}),
        }, 'Zuweisung gespeichert und sofort wirksam.')
          .then(saved => { if (saved) setSheet(null); });
      }}>
      <div className="cases-assignment-fields">
        <label>Verantwortliche Person
          <select required value={memberId} disabled={busy}
            onChange={event => { setMemberId(event.target.value); setPlaceId(''); setPhase('');
              // Notiz gehört zur aktuellen Zuweisung: bei Personenwechsel
              // nicht still zur neuen Person mitnehmen, bei Rückwechsel
              // den gespeicherten Stand wieder zeigen.
              setHandoverNote(assignment
                && Number(event.target.value) === assignment.membershipId
                ? assignment.handoverNote ?? '' : ''); }}>
            <option value="">Bitte auswählen</option>
            {candidates.members.map(item =>
              <option key={item.membershipId} value={item.membershipId}>{item.displayName}</option>)}
          </select></label>
        <label>Platz (optional)
          <select value={placeId} disabled={busy || !memberId}
            onChange={event => setPlaceId(event.target.value)}>
            <option value="">Kein Platz</option>
            {currentPlaceMissing && assignment?.placeId &&
              <option value={assignment.placeId}>
                {assignment.placeName} (#{assignment.placeId}, aktuell)</option>}
            {places.map(place =>
              <option key={place.id} value={place.id}>
                {placeOptionLabel(place)}</option>)}
          </select></label>
        {!placeId && groups.length > 1 && <label>Phase
          <select required value={phase} disabled={busy}
            onChange={event => setPhase(event.target.value)}>
            <option value="">Bitte auswählen</option>
            {groups.map(group =>
              <option key={group} value={group}>{PHASE_LABELS[group]}</option>)}
          </select></label>}
        <label className="wide">Übergabe-Info (optional)
          <textarea rows={2} maxLength={2000} value={handoverNote} disabled={busy}
            onChange={event => setHandoverNote(event.target.value)}
            placeholder="Wichtige Infos für die verantwortliche Person" /></label>
      </div>
      {candidates.members.length === 0 &&
        <p className="muted">Keine zuweisbaren Personen vorhanden.</p>}
      {error && <p className="error" role="alert">{error}</p>}
      <div className="cases-assignment-actions form-sheet-actions">
        <button type="submit" disabled={busy || !memberId}>
          {assignment ? 'Übergabe speichern' : 'Zuweisen'}</button>
        {cancelButton}
        {assignment && <button type="button" className="ghost" disabled={busy}
          onClick={() => void post({ action: 'unassign',
            expectedCurrentAssignmentId: assignment.id },
            'Zuweisung entzogen. Der Fall ist wieder unzugeordnet.')
            .then(saved => { if (saved) setSheet(null); })}>
          Zuweisung entziehen</button>}
      </div>
    </form></FormSheet>}
    {!closed && canAssign && !candidates &&
      <p className="muted">Zuweisungs-Kandidaten konnten nicht geladen werden.</p>}

    {!closed && isAssignedToMe && assignment && <div className="cases-assignment-actions">
      <button type="button" className="ghost" disabled={busy} onClick={openDecline}>
        Zuweisung ablehnen</button>
    </div>}
    {!closed && isAssignedToMe && assignment && sheet === 'decline' &&
    <FormSheet open title="Zuweisung ablehnen"
      subtitle="Die Ablehnung geht an die zuweisende Gruppe zurück."
      dirty={declineReason !== ''} busy={busy}
      onClose={() => { setSheet(null); setError(''); }}>
    <form className="cases-assignment-form"
      onSubmit={event => {
        event.preventDefault();
        if (!declineReason.trim()) {
          setError('Ablehnungsgrund ist ein Pflichtfeld.'); return;
        }
        void post({ action: 'decline', expectedCurrentAssignmentId: assignment.id,
          reason: declineReason.trim() },
          'Ablehnung an die Station gemeldet. Der Fall bleibt erhalten und ist wieder unzugeordnet.')
          .then(saved => { if (saved) setSheet(null); });
      }}>
      <label>Zuweisung ablehnen – Grund (Pflichtfeld, geht an die Station)
        <textarea required rows={2} maxLength={1000} value={declineReason} disabled={busy}
          onChange={event => setDeclineReason(event.target.value)} /></label>
      {error && <p className="error" role="alert">{error}</p>}
      <div className="cases-assignment-actions form-sheet-actions">
        <button type="submit" className="ghost" disabled={busy}>Ablehnen</button>
        {cancelButton}
      </div>
    </form></FormSheet>}

    {history.length > 0 && <>
      <h4>Zuweisungs-Historie</h4>
      <ul className="cases-assignment-history">
        {[...history].reverse().map(entry => <li key={entry.id}>
          <strong>{entry.memberName ?? 'Verantwortliche Person'}</strong>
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
