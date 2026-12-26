import { useEffect, useRef, useState, type FormEvent } from 'react';
import './alerts.css';

/**
 * Auffälligkeitsmeldungen (Issue #34): Melden in der Fallakte,
 * offene Meldungen + Entscheidung für die Station, eigene Meldungen
 * mit Rückmeldung für Melder. Rechte prüft das Backend; die UI
 * zeigt Aktionen nur nach canReport/canDecide der API.
 * Keine Diagnose-/Therapieempfehlung, keine Dringlichkeiten.
 */
export type CaseAlert = {
  id: number; caseId: number; caseNumber: string; stationId: number;
  caseStatus: string; reporterMembershipId: number; reporterName: string | null;
  category: string; categoryLabel: string; note: string | null;
  status: 'offen' | 'entschieden' | 'zurueckgezogen'; createdAt: string;
  decision: string | null; decisionLabel: string | null;
  decisionNote: string | null; decidedByName: string | null;
  decidedAt: string | null; resultingAssignmentId: number | null; version: number;
};
type Candidate = { membershipId: number; displayName: string; roles: string[] };
type Place = {
  id: number; name: string; stationId: number; ownerMembershipId: number | null;
  locationKind: string; capacity: number; occupied: number; free: number;
};
type Props = {
  tenantId: number; roles: string[]; csrfToken: string;
  onCsrfToken: (token: string) => void;
};

export const ALERT_CATEGORIES = [
  ['verschlechterung', 'Verschlechterung'],
  ['futterverweigerung', 'Futterverweigerung'],
  ['verletzt', 'Verletzt'],
  ['rueckkehrbedarf', 'Rückkehrbedarf'],
  ['sonstige', 'Sonstige Auffälligkeit'],
] as const;
export const ALERT_DECISIONS = [
  ['rueckkehr', 'Rückkehr auf Station'],
  ['tierarzt', 'Tierarzt'],
  ['weiterleitung', 'Weiterleitung'],
  ['keine_aenderung', 'Keine Änderung'],
] as const;
const STATUS_LABELS: Record<string, string> = {
  offen: 'Offen', entschieden: 'Entschieden', zurueckgezogen: 'Zurückgezogen',
};

export function formatAlertTime(value: string) {
  const match = /^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})/.exec(value);
  return match ? `${match[3]}.${match[2]}.${match[1]}, ${match[4]}:${match[5]}` : value;
}
function newKey() {
  if (typeof crypto !== 'undefined' && 'randomUUID' in crypto) return crypto.randomUUID();
  return `alert-${Date.now()}-${Math.random().toString(36).slice(2)}-${Math.random().toString(36).slice(2)}`;
}

function useAlerts(props: Props, caseId: number | null, reloadCounter = 0) {
  const [alerts, setAlerts] = useState<CaseAlert[]>([]);
  const [canReport, setCanReport] = useState(false);
  const [canDecide, setCanDecide] = useState(false);
  const [canWithdraw, setCanWithdraw] = useState(false);
  const [viewerMembershipId, setViewerMembershipId] = useState<number | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [saving, setSaving] = useState(false);
  const alive = useRef(true);
  const request = useRef(0);
  const savingRef = useRef(false);
  const pending = useRef<{ payload: string; key: string } | null>(null);

  useEffect(() => {
    alive.current = true;
    return () => { alive.current = false; };
  }, []);

  async function load() {
    const generation = ++request.current;
    setLoading(true);
    try {
      const query = caseId === null
        ? `api/case-alerts.php?tenantId=${props.tenantId}`
        : `api/case-alerts.php?tenantId=${props.tenantId}&caseId=${caseId}`;
      const response = await fetch(query);
      const data = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(response.status === 404 || response.status === 403
        ? 'Meldungen nicht gefunden oder keine Berechtigung.'
        : data.error || 'Meldungen konnten nicht geladen werden.');
      if (!alive.current || generation !== request.current) return;
      setAlerts(data.alerts ?? []);
      setCanReport(Boolean(data.canReport));
      setCanDecide(Boolean(data.canDecide));
      setCanWithdraw(Boolean(data.canWithdraw));
      setViewerMembershipId(typeof data.viewerMembershipId === 'number' ? data.viewerMembershipId : null);
      setError('');
    } catch (e) {
      if (alive.current && generation === request.current) {
        setError(e instanceof Error ? e.message : 'Meldungen konnten nicht geladen werden.');
      }
    } finally {
      if (alive.current && generation === request.current) setLoading(false);
    }
  }
  useEffect(() => { void load(); }, [props.tenantId, caseId, reloadCounter]);

  async function post(payload: Record<string, unknown>): Promise<boolean> {
    if (savingRef.current) return false;
    savingRef.current = true;
    setSaving(true);
    setError('');
    setNotice('');
    try {
      const body = JSON.stringify({ tenantId: props.tenantId, ...payload });
      const send = (token: string) => fetch('api/case-alerts.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-HogCare-Request': '1', 'X-CSRF-Token': token },
        body,
      });
      let response = await send(props.csrfToken);
      let data = await response.json().catch(() => ({}));
      if (response.status === 403 && data.code === 'csrf_invalid') {
        const me = await fetch('api/me.php');
        const fresh = me.ok ? await me.json().catch(() => null) : null;
        if (fresh?.csrfToken && alive.current) {
          props.onCsrfToken(fresh.csrfToken);
          response = await send(fresh.csrfToken);
          data = await response.json().catch(() => ({}));
        }
      }
      if (!response.ok) {
        if (response.status === 409) {
          pending.current = null;
          await load();
          if (alive.current) setError(data.error || 'Die Meldung wurde inzwischen geändert. Sie wurde neu geladen.');
          return false;
        }
        throw new Error(data.code === 'csrf_invalid' ? 'Die Sitzung muss erneut angemeldet werden.'
          : response.status === 403 ? 'Keine Berechtigung für diese Aktion.'
          : response.status === 404 ? 'Fall oder Meldung nicht gefunden oder keine Berechtigung.'
          : data.error || 'Die Meldung konnte nicht gespeichert werden.');
      }
      pending.current = null;
      await load();
      return true;
    } catch (e) {
      if (alive.current) {
        setError(e instanceof Error && !(e instanceof TypeError)
          ? e.message : 'Die Verbindung wurde unterbrochen. Die Meldung könnte bereits gespeichert sein.');
      }
      return false;
    } finally {
      savingRef.current = false;
      if (alive.current) setSaving(false);
    }
  }

  return { alerts, canReport, canDecide, canWithdraw, viewerMembershipId, loading, error, notice, setNotice, saving, post, pending, load };
}

function DecisionForm({ alert, tenantId, saving, onSubmit, onCancel }: {
  alert: CaseAlert; tenantId: number; saving: boolean;
  onSubmit: (payload: Record<string, unknown>) => Promise<boolean>;
  onCancel: () => void;
}) {
  const [decision, setDecision] = useState('rueckkehr');
  const [membershipId, setMembershipId] = useState('');
  const [placeId, setPlaceId] = useState('');
  const [phase, setPhase] = useState('');
  const [decisionNote, setDecisionNote] = useState('');
  const [members, setMembers] = useState<Candidate[]>([]);
  const [places, setPlaces] = useState<Place[]>([]);
  const [loadError, setLoadError] = useState('');

  useEffect(() => {
    let alive = true;
    fetch(`api/case-assignments.php?tenantId=${tenantId}&limit=1`)
      .then(async response => {
        const data = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(data.error || 'Personen und Plätze konnten nicht geladen werden.');
        if (!alive) return;
        setMembers(data.candidates?.members ?? []);
        setPlaces(data.candidates?.places ?? []);
      })
      .catch(e => { if (alive) setLoadError(e instanceof Error ? e.message : 'Personen und Plätze konnten nicht geladen werden.'); });
    return () => { alive = false; };
  }, [tenantId]);

  const eligible = members.filter(member => decision === 'rueckkehr'
    ? member.roles.some(role => ['stationsleitung', 'stationspersonal'].includes(role))
    : decision === 'tierarzt'
      ? member.roles.includes('tierarzt')
      : true);
  const target = members.find(member => String(member.membershipId) === membershipId);
  const phaseOptions: Array<[string, string]> = target ? [
    ...(target.roles.some(role => ['stationsleitung', 'stationspersonal'].includes(role))
      ? [['station', 'Station']] as Array<[string, string]> : []),
    ...(target.roles.includes('innenpaeppler')
      ? [['innen', 'Innenpflege']] as Array<[string, string]> : []),
    ...(target.roles.includes('aussenpaeppler')
      ? [['aussen', 'Außenpflege']] as Array<[string, string]> : []),
    ...(target.roles.includes('tierarzt')
      ? [['tierarzt', 'Tierarzt']] as Array<[string, string]> : []),
  ] : [];
  const eligiblePlaces = places.filter(place => place.stationId === alert.stationId
    && (decision === 'rueckkehr'
      ? place.ownerMembershipId === null
      : place.ownerMembershipId === null || String(place.ownerMembershipId) === membershipId));

  async function submit(event: FormEvent) {
    event.preventDefault();
    const payload: Record<string, unknown> = {
      action: 'decide', alertId: alert.id, decision,
      expectedVersion: alert.version,
    };
    if (decisionNote.trim()) payload.decisionNote = decisionNote.trim();
    if (decision !== 'keine_aenderung') {
      payload.membershipId = Number(membershipId);
      if (placeId) payload.placeId = Number(placeId);
      if (decision === 'weiterleitung' && phase) payload.phase = phase;
    }
    if (await onSubmit(payload)) onCancel();
  }

  return <form className="alerts-form" onSubmit={submit}>
    <h4>Entscheidung zu {alert.caseNumber}</h4>
    {loadError && <p role="alert">{loadError}</p>}
    <label>Entscheidung
      <select value={decision} onChange={e => {
        setDecision(e.target.value); setMembershipId(''); setPlaceId(''); setPhase('');
      }} required>
        {ALERT_DECISIONS.map(([value, label]) =>
          <option key={value} value={value}>{label}</option>)}
      </select>
    </label>
    {decision !== 'keine_aenderung' && <>
      <label>Verantwortliche Person
        <select value={membershipId} onChange={e => { setMembershipId(e.target.value); setPlaceId(''); }} required>
          <option value="">Bitte auswählen</option>
          {eligible.map(member =>
            <option key={member.membershipId} value={member.membershipId}>{member.displayName}</option>)}
        </select>
      </label>
      {decision !== 'tierarzt' && <label>Platz (optional)
        <select value={placeId} onChange={e => setPlaceId(e.target.value)}>
          <option value="">Kein Platz</option>
          {eligiblePlaces.map(place =>
            <option key={place.id} value={place.id}>
              {place.name} ({place.free} von {place.capacity} frei)
            </option>)}
        </select>
      </label>}
      {decision === 'weiterleitung' && phaseOptions.length > 1 && !placeId &&
        <label>Phase
          <select value={phase} onChange={e => setPhase(e.target.value)} required>
            <option value="">Bitte auswählen</option>
            {phaseOptions.map(([value, label]) =>
              <option key={value} value={value}>{label}</option>)}
          </select>
        </label>}
    </>}
    <label>Rückmeldung{decision === 'keine_aenderung' ? ' (Pflicht)' : ' (optional)'}
      <textarea value={decisionNote} onChange={e => setDecisionNote(e.target.value)}
        rows={3} maxLength={2000} required={decision === 'keine_aenderung'} />
    </label>
    <div className="alerts-actions">
      <button type="submit" disabled={saving}>Entscheidung speichern</button>
      <button type="button" onClick={onCancel} disabled={saving}>Abbrechen</button>
    </div>
  </form>;
}

function AlertList({ alerts, canDecide, canWithdraw, viewerMembershipId, tenantId, saving, post, onOpenCase, ownOnly }: {
  alerts: CaseAlert[]; canDecide: boolean; canWithdraw: boolean;
  viewerMembershipId: number | null; tenantId: number; saving: boolean;
  post: (payload: Record<string, unknown>) => Promise<boolean>;
  onOpenCase?: (caseId: number) => void; ownOnly?: boolean;
}) {
  const [deciding, setDeciding] = useState<number | null>(null);
  if (alerts.length === 0) {
    return <p>{ownOnly ? 'Keine eigenen Meldungen.' : 'Keine offenen Meldungen.'}</p>;
  }
  return <ul className="alerts-list">
    {alerts.map(alert => <li key={alert.id}>
      <p><strong>{alert.categoryLabel}</strong> · {STATUS_LABELS[alert.status] ?? alert.status}
        {' '}· {alert.caseNumber} · {formatAlertTime(alert.createdAt)}
        {alert.reporterName ? ` · gemeldet von ${alert.reporterName}` : ''}</p>
      {alert.note && <p>{alert.note}</p>}
      {alert.decisionLabel && <p>Entscheidung: {alert.decisionLabel}
        {alert.decidedByName ? ` durch ${alert.decidedByName}` : ''}
        {alert.decidedAt ? ` am ${formatAlertTime(alert.decidedAt)}` : ''}</p>}
      {alert.decisionNote && <p>Rückmeldung: {alert.decisionNote}</p>}
      <div className="alerts-actions">
        {onOpenCase && <button type="button" onClick={() => onOpenCase(alert.caseId)}>
          Fallakte öffnen</button>}
        {canDecide && alert.status === 'offen' && deciding !== alert.id &&
          <button type="button" onClick={() => setDeciding(alert.id)} disabled={saving}>
            Entscheiden</button>}
        {canWithdraw && alert.status === 'offen'
          && alert.reporterMembershipId === viewerMembershipId &&
          <button type="button" disabled={saving} onClick={() => void post({
            action: 'withdraw', alertId: alert.id, expectedVersion: alert.version,
          })}>Meldung zurückziehen</button>}
      </div>
      {deciding === alert.id &&
        <DecisionForm alert={alert} tenantId={tenantId} saving={saving}
          onSubmit={post} onCancel={() => setDeciding(null)} />}
    </li>)}
  </ul>;
}

/** Fallakte: melden, eigene Meldungen, Station entscheidet. */
export default function CaseAlerts(props: Props & { caseId: number; closed: boolean }) {
  const state = useAlerts(props, props.caseId);
  const [showForm, setShowForm] = useState(false);
  const [category, setCategory] = useState('verschlechterung');
  const [note, setNote] = useState('');

  async function submit(event: FormEvent) {
    event.preventDefault();
    const payload = { action: 'create', caseId: props.caseId, category, note: note.trim() || undefined };
    const fingerprint = JSON.stringify(payload);
    if (!state.pending.current || state.pending.current.payload !== fingerprint) {
      state.pending.current = { payload: fingerprint, key: newKey() };
    }
    if (await state.post({ ...payload, idempotencyKey: state.pending.current.key })) {
      setShowForm(false);
      setNote('');
      state.setNotice('Auffälligkeit gemeldet. Die Station entscheidet über das weitere Vorgehen.');
    }
  }

  return <section className="alerts-view" aria-label="Auffälligkeitsmeldungen">
    <h3>Auffälligkeitsmeldungen</h3>
    {state.loading && <p>Meldungen werden geladen …</p>}
    {state.error && <p role="alert">{state.error}</p>}
    {state.notice && <p role="status">{state.notice}</p>}
    {!state.loading && <AlertList alerts={state.alerts} canDecide={state.canDecide}
      canWithdraw={state.canWithdraw} viewerMembershipId={state.viewerMembershipId}
      tenantId={props.tenantId} saving={state.saving} post={state.post}
      ownOnly={!state.canDecide} />}
    {state.canReport && !props.closed && !showForm &&
      <div className="alerts-actions">
        <button type="button" onClick={() => setShowForm(true)}>Auffälligkeit melden</button>
      </div>}
    {showForm && <form className="alerts-form" onSubmit={submit}>
      <h4>Auffälligkeit melden</h4>
      <label>Kategorie
        <select value={category} onChange={e => setCategory(e.target.value)} required>
          {ALERT_CATEGORIES.map(([value, label]) =>
            <option key={value} value={value}>{label}</option>)}
        </select>
      </label>
      <label>Notiz (optional)
        <textarea value={note} onChange={e => setNote(e.target.value)} rows={4} maxLength={2000} />
      </label>
      <div className="alerts-actions">
        <button type="submit" disabled={state.saving}>Meldung senden</button>
        <button type="button" onClick={() => setShowForm(false)} disabled={state.saving}>Abbrechen</button>
      </div>
    </form>}
    {props.closed && <p>Der Fall ist abgeschlossen. Es kann keine Auffälligkeit gemeldet werden.</p>}
  </section>;
}

/** Tagesliste: offene Meldungen für die Station, eigene für Melder. */
export function AlertsOverview(props: Props & {
  onOpenCase: (caseId: number) => void; returnReloadCounter?: number;
}) {
  const state = useAlerts(props, null, props.returnReloadCounter ?? 0);
  const staff = props.roles.some(role =>
    ['admin', 'stationsleitung', 'stationspersonal'].includes(role));
  if (!staff && !props.roles.some(role =>
    ['innenpaeppler', 'aussenpaeppler'].includes(role))) return null;
  return <section className="alerts-view" aria-label="Auffälligkeitsmeldungen">
    <h2>{staff ? 'Offene Auffälligkeitsmeldungen' : 'Meine Auffälligkeitsmeldungen'}</h2>
    {state.loading && <p>Meldungen werden geladen …</p>}
    {state.error && <p role="alert">{state.error}</p>}
    {!state.loading && <AlertList alerts={state.alerts} canDecide={state.canDecide}
      canWithdraw={state.canWithdraw} viewerMembershipId={state.viewerMembershipId}
      tenantId={props.tenantId} saving={state.saving} post={state.post}
      onOpenCase={props.onOpenCase} ownOnly={!staff} />}
  </section>;
}
