import { useCallback, useEffect, useRef, useState, type FormEvent } from 'react';
import './alerts.css';
import { berlinDateInput, berlinTodayInput, formatGermanDateTime } from '../../date-time';
import FormSheet from '../../FormSheet';
import IconButton, { type ButtonDisplayMode } from '../../IconButton';
import { ALERT_REPORT_OPEN_EVENT } from '../cases/case-navigation.js';
import {
  ImagePicker, LinkedAttachments, LinkedImagesEditor, linkedImagesError,
  uploadLinkedImages,
  type PendingImage,
} from '../attachments/CaseAttachments';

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
  status: 'offen' | 'dokumentiert' | 'entschieden' | 'zurueckgezogen';
  decisionRequested: boolean; decisionNeeded: boolean; createdAt: string;
  decision: string | null; decisionLabel: string | null;
  decisionNote: string | null; decidedByName: string | null;
  decidedAt: string | null; resultingAssignmentId: number | null; version: number;
  edited: boolean; editedAt: string | null; editedByName: string | null;
  // Eigener Gelesen-Stand (#255), nur in der Übersicht ausgeblendet.
  read: boolean; readAt: string | null;
  readForAll: boolean; readForAllByName: string | null;
  readForAllAt: string | null;
};
type Candidate = { membershipId: number; displayName: string; roles: string[] };
type Place = {
  id: number; name: string; stationId: number; ownerMembershipId: number | null;
  locationKind: string; capacity: number; occupied: number; free: number;
};
type Props = {
  tenantId: number; roles: string[]; csrfToken: string;
  onCsrfToken: (token: string) => void;
  buttonDisplayMode?: ButtonDisplayMode;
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
  offen: 'Offen', dokumentiert: 'Dokumentiert',
  entschieden: 'Entschieden', zurueckgezogen: 'Zurückgezogen',
};

// Statusanzeige (#215): dokumentierte Beobachtungen sind nicht
// „Offen“, entscheidungsbedürftige Meldungen sind als solche
// gekennzeichnet (Text, nicht nur Farbe).
export function alertStatusLabel(alert: Pick<CaseAlert,
  'status' | 'decisionNeeded'>): string {
  if (alert.status === 'dokumentiert') return 'Dokumentiert · Keine Entscheidung nötig';
  if (alert.status === 'offen' && alert.decisionNeeded) {
    return 'Offen · Entscheidung nötig';
  }
  return STATUS_LABELS[alert.status] ?? alert.status;
}

// Neueste Meldung oben in der Fallakte (#215), bei Gleichstand
// später erfasst zuerst; Status ändert die Reihenfolge nicht.
export function sortCaseAlerts<T extends { createdAt: string; id: number }>(
  alerts: T[],
): T[] {
  return [...alerts].sort((a, b) =>
    b.createdAt.localeCompare(a.createdAt) || b.id - a.id);
}

// Filter der Meldungsliste: Zurückgezogene sind standardmäßig
// ausgeblendet (sie sind erledigt und heben sich sonst kaum von
// dokumentierten Beobachtungen ab), offene Entscheidungen lassen
// sich allein anzeigen.
export function filterCaseAlerts<T extends Pick<CaseAlert,
  'status' | 'decisionNeeded' | 'read'>>(
  alerts: T[],
  options: { showWithdrawn: boolean; onlyOpenDecisions: boolean;
    showRead?: boolean },
): T[] {
  return alerts.filter(alert =>
    (options.showWithdrawn || alert.status !== 'zurueckgezogen')
    // Gelesene (#255) sind in der Übersicht standardmäßig
    // ausgeblendet; ohne showRead-Angabe (Fallakte) bleibt alles
    // sichtbar, die Akte ist die vollständige Historie.
    && (options.showRead !== false || !alert.read)
    && (!options.onlyOpenDecisions
      || (alert.status === 'offen' && alert.decisionNeeded)));
}

// Gelesen markieren (#255) nur, wo keine Entscheidung nötig ist:
// dokumentierte Beobachtungen. Bei offener Entscheidung gibt es
// bewusst keinen Gelesen-Button (Server prüft erneut, 409).
export function canMarkAlertRead(alert: Pick<CaseAlert,
  'status' | 'decisionNeeded'>): boolean {
  return alert.status === 'dokumentiert' && !alert.decisionNeeded;
}

/**
 * Tagesliste (#163): Meldungsliste nur zeigen, wenn es offene
 * oder heute neue Meldungen gibt; alte entschiedene/zurueck-
 * gezogene eigene Meldungen bleiben in der Fallakte erreichbar.
 * createdAt kommt als UTC-Zeitpunkt (Z), der Tag wird deshalb in
 * Europe/Berlin bestimmt, nicht aus den ersten 10 Zeichen
 * (Copilot-Review #239).
 */
export function alertsOverviewRelevant<T extends Pick<CaseAlert,
  'status' | 'createdAt'>>(alerts: T[], today: string): T[] {
  return alerts.filter(alert => alert.status === 'offen'
    || berlinDateInput(alert.createdAt) === today);
}

// Bearbeiten darf der Melder die eigene offene/dokumentierte
// Meldung bei aktivem Fall (#215), ein Admin auch fremde
// (Christians Vorgabe 01.01.2027); der Server prüft erneut.
export function canEditAlert(
  alert: Pick<CaseAlert, 'status' | 'caseStatus' | 'reporterMembershipId'>,
  viewerMembershipId: number | null,
  viewerIsAdmin = false,
): boolean {
  return viewerMembershipId !== null
    && (alert.reporterMembershipId === viewerMembershipId || viewerIsAdmin)
    && alert.caseStatus === 'aktiv'
    && (alert.status === 'offen' || alert.status === 'dokumentiert');
}

export function formatAlertTime(value: string) {
  return formatGermanDateTime(value, { fallback: value });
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
  const [canEdit, setCanEdit] = useState(false);
  const [canMarkReadForAll, setCanMarkReadForAll] = useState(false);
  const [viewerMembershipId, setViewerMembershipId] = useState<number | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [formError, setFormError] = useState('');
  const [notice, setNotice] = useState('');
  const [saving, setSaving] = useState(false);
  // 409-Reload fehlgeschlagen: betroffenes Formular fail-closed
  // sperren. Pro Meldung und Formular (edit/decide) getrennt, damit
  // ein zweiter Konflikt den ersten nicht ueberschreibt. Die Sperre
  // loest nur ein erfolgreiches Neuladen der Liste, nie das
  // Schliessen/Wiedereroeffnen aus dem veralteten Stand heraus.
  const [unresolvedConflicts, setUnresolvedConflicts] =
    useState<ReadonlySet<string>>(new Set());
  const clearConflict = (key: string) => setUnresolvedConflicts(prev => {
    if (!prev.has(key)) return prev;
    const next = new Set(prev); next.delete(key); return next;
  });
  const alive = useRef(true);
  const request = useRef(0);
  const savingRef = useRef(false);
  const pending = useRef<{ payload: string; key: string } | null>(null);
  // Erstes Laden je Verein/Fall zeigt den Ladezustand; Reloads
  // (u. a. nach 409) lassen die Liste gemountet, damit ein offenes
  // Entscheidungs-FormSheet mit Entwurf/Fehler nicht still
  // verschwindet (Übersicht wie Fallakte).
  const loadedKeyRef = useRef<string | null>(null);

  useEffect(() => {
    alive.current = true;
    return () => { alive.current = false; };
  }, []);

  async function load(): Promise<CaseAlert[] | null> {
    const generation = ++request.current;
    const loadKey = `${props.tenantId}:${caseId}`;
    if (loadedKeyRef.current !== loadKey) setLoading(true);
    try {
      const query = caseId === null
        ? `api/case-alerts.php?tenantId=${props.tenantId}`
        : `api/case-alerts.php?tenantId=${props.tenantId}&caseId=${caseId}`;
      const response = await fetch(query);
      const data = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(response.status === 404 || response.status === 403
        ? 'Meldungen nicht gefunden oder keine Berechtigung.'
        : data.error || 'Meldungen konnten nicht geladen werden.');
      if (!alive.current || generation !== request.current) return null;
      const freshAlerts: CaseAlert[] = data.alerts ?? [];
      setAlerts(freshAlerts);
      // Frische Liste belegt den aktuellen Stand: alle
      // 409-Sperren aus fehlgeschlagenen Reloads sind damit gelöst.
      setUnresolvedConflicts(new Set());
      setCanReport(Boolean(data.canReport));
      setCanDecide(Boolean(data.canDecide));
      setCanWithdraw(Boolean(data.canWithdraw));
      setCanEdit(Boolean(data.canEdit));
      setCanMarkReadForAll(Boolean(data.canMarkReadForAll));
      setViewerMembershipId(typeof data.viewerMembershipId === 'number' ? data.viewerMembershipId : null);
      setError('');
      return freshAlerts;
    } catch (e) {
      if (alive.current && generation === request.current) {
        setError(e instanceof Error ? e.message : 'Meldungen konnten nicht geladen werden.');
      }
      return null;
    } finally {
      if (generation === request.current) loadedKeyRef.current = loadKey;
      if (alive.current && generation === request.current) setLoading(false);
    }
  }
  useEffect(() => { void load(); }, [props.tenantId, caseId, reloadCounter]);

  // inForm: Fehler im offenen FormSheet zeigen statt in der Liste
  // dahinter; das Formular bleibt offen, der Entwurf erhalten.
  async function post(payload: Record<string, unknown>,
    inForm = false): Promise<Record<string, unknown> | null> {
    if (savingRef.current) return null;
    savingRef.current = true;
    setSaving(true);
    setError('');
    setFormError('');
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
          const reloaded = await load() !== null;
          if (alive.current
            && (payload.action === 'edit' || payload.action === 'decide')
            && typeof payload.alertId === 'number') {
            const key = `${payload.action}:${payload.alertId}`;
            if (reloaded) clearConflict(key);
            else setUnresolvedConflicts(prev => new Set(prev).add(key));
          }
          if (alive.current) {
            const message = data.error || 'Die Meldung wurde inzwischen geändert. Sie wurde neu geladen.';
            if (inForm) setFormError(message); else setError(message);
          }
          return null;
        }
        throw new Error(data.code === 'csrf_invalid' ? 'Die Sitzung muss erneut angemeldet werden.'
          : response.status === 403 ? 'Keine Berechtigung für diese Aktion.'
          : response.status === 404 ? 'Fall oder Meldung nicht gefunden oder keine Berechtigung.'
          : data.error || 'Die Meldung konnte nicht gespeichert werden.');
      }
      pending.current = null;
      await load();
      return data;
    } catch (e) {
      if (alive.current) {
        const message = e instanceof Error && !(e instanceof TypeError)
          ? e.message : 'Die Verbindung wurde unterbrochen. Die Meldung könnte bereits gespeichert sein.';
        if (inForm) setFormError(message); else setError(message);
      }
      return null;
    } finally {
      savingRef.current = false;
      if (alive.current) setSaving(false);
    }
  }

  return { alerts, canReport, canDecide, canWithdraw, canEdit, canMarkReadForAll, viewerMembershipId, loading, error, formError, setFormError, notice, setNotice, saving, unresolvedConflicts, clearConflict, post, pending, load };
}

type StaleReason = 'closed' | 'changed' | 'reload-failed' | null;

function DecisionForm({ alert, stale, staleReason, tenantId, saving, error, onSubmit, onCancel, buttonDisplayMode }: {
  alert: CaseAlert; stale: boolean; staleReason: StaleReason; tenantId: number; saving: boolean; error: string;
  buttonDisplayMode?: ButtonDisplayMode;
  onSubmit: (payload: Record<string, unknown>) => Promise<unknown>;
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
    if (stale) return;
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

  return <FormSheet open title={`Entscheidung zu ${alert.caseNumber}`}
    subtitle={`${alert.categoryLabel} · gemeldet ${formatAlertTime(alert.createdAt)}`}
    dirty={decision !== 'rueckkehr' || membershipId !== '' || placeId !== ''
      || phase !== '' || decisionNote !== ''}
    busy={saving} buttonDisplayMode={buttonDisplayMode} onClose={onCancel}>
  <form className="alerts-form" onSubmit={submit}>
    {loadError && <p role="alert">{loadError}</p>}
    {error && <p className="error" role="alert">{error}</p>}
    {stale && <p className="error" role="alert">
      {staleReason === 'reload-failed'
        ? 'Die Meldung wurde inzwischen geändert, der aktuelle Stand konnte aber nicht geladen werden. Der Entwurf kann nicht mehr gesendet werden; bitte das Formular schließen.'
        : staleReason === 'changed'
          ? 'Diese Meldung wurde inzwischen geändert. Der Entwurf basiert auf einem alten Stand und kann nicht mehr gesendet werden; bitte das Formular schließen und mit dem aktuellen Stand erneut öffnen.'
          : 'Diese Meldung ist nicht mehr offen (inzwischen entschieden oder zurückgezogen). Der Entwurf kann nicht mehr gesendet werden; bitte das Formular schließen.'}</p>}
    <label>Entscheidung
      <select value={decision} disabled={saving || stale} onChange={e => {
        setDecision(e.target.value); setMembershipId(''); setPlaceId(''); setPhase('');
      }} required>
        {ALERT_DECISIONS.map(([value, label]) =>
          <option key={value} value={value}>{label}</option>)}
      </select>
    </label>
    {decision !== 'keine_aenderung' && <>
      <label>Verantwortliche Person
        <select value={membershipId} disabled={saving || stale} onChange={e => { setMembershipId(e.target.value); setPlaceId(''); }} required>
          <option value="">Bitte auswählen</option>
          {eligible.map(member =>
            <option key={member.membershipId} value={member.membershipId}>{member.displayName}</option>)}
        </select>
      </label>
      {decision !== 'tierarzt' && <label>Platz (optional)
        <select value={placeId} disabled={saving || stale} onChange={e => setPlaceId(e.target.value)}>
          <option value="">Kein Platz</option>
          {eligiblePlaces.map(place =>
            <option key={place.id} value={place.id}>
              {place.name} ({place.free} von {place.capacity} frei)
            </option>)}
        </select>
      </label>}
      {decision === 'weiterleitung' && phaseOptions.length > 1 && !placeId &&
        <label>Phase
          <select value={phase} disabled={saving || stale} onChange={e => setPhase(e.target.value)} required>
            <option value="">Bitte auswählen</option>
            {phaseOptions.map(([value, label]) =>
              <option key={value} value={value}>{label}</option>)}
          </select>
        </label>}
    </>}
    <label>Rückmeldung{decision === 'keine_aenderung' ? ' (Pflicht)' : ' (optional)'}
      <textarea value={decisionNote} disabled={saving || stale} onChange={e => setDecisionNote(e.target.value)}
        rows={3} maxLength={2000} required={decision === 'keine_aenderung'} />
    </label>
    <div className="alerts-actions form-sheet-actions">
      <IconButton type="submit" icon="check" mode={buttonDisplayMode} disabled={saving || stale} label="Entscheidung speichern" />
      <IconButton icon="close" className="ghost form-sheet-cancel-action"
        mode={buttonDisplayMode} label="Abbrechen" disabled={saving} onClick={event => {
        event.currentTarget.closest('.form-sheet')
          ?.querySelector<HTMLButtonElement>('.form-sheet-close')?.click();
      }} />
    </div>
  </form></FormSheet>;
}


function EditForm({ alert, stale, staleReason, saving, error, onSubmit, onCancel, buttonDisplayMode, tenantId, csrfToken, onCsrfToken, viewerMembershipId }: {
  alert: CaseAlert; stale: boolean; staleReason: StaleReason; saving: boolean; error: string;
  tenantId: number; csrfToken: string;
  onCsrfToken: (token: string) => void;
  viewerMembershipId: number | null;
  buttonDisplayMode?: ButtonDisplayMode;
  onSubmit: (payload: Record<string, unknown>) => Promise<unknown>;
  onCancel: () => void;
}) {
  const [category, setCategory] = useState(alert.category);
  const [note, setNote] = useState(alert.note ?? '');
  const [decisionRequested, setDecisionRequested] = useState(alert.decisionRequested);
  const [imagesBusy, setImagesBusy] = useState(false);
  const [imagesDirty, setImagesDirty] = useState(false);
  const onImagesStateChange = useCallback(
    (state: { busy: boolean; dirty: boolean }) => {
      setImagesBusy(state.busy);
      setImagesDirty(state.dirty);
    }, []);
  const decisionNeeded = category === 'verschlechterung' || decisionRequested;

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (stale || imagesBusy) return;
    if (await onSubmit({
      action: 'edit', alertId: alert.id, category,
      note: note.trim() || undefined, decisionRequested: decisionNeeded,
      expectedVersion: alert.version,
    })) onCancel();
  }

  return <FormSheet open title={`Meldung zu ${alert.caseNumber} bearbeiten`}
    subtitle="Die Meldung wird danach als „Bearbeitet“ gekennzeichnet."
    dirty={category !== alert.category || note !== (alert.note ?? '')
      || decisionRequested !== alert.decisionRequested || imagesDirty}
    busy={saving || imagesBusy} buttonDisplayMode={buttonDisplayMode}
    onClose={onCancel}>
  <form className="alerts-form" onSubmit={submit}>
    {error && <p className="error" role="alert">{error}</p>}
    {stale && <p className="error" role="alert">
      {staleReason === 'reload-failed'
        ? 'Die Meldung wurde inzwischen geändert, der aktuelle Stand konnte aber nicht geladen werden. Der Entwurf kann nicht mehr gesendet werden; bitte das Formular schließen.'
        : staleReason === 'changed'
          ? 'Diese Meldung wurde inzwischen geändert. Der Entwurf basiert auf einem alten Stand und kann nicht mehr gesendet werden; bitte das Formular schließen und mit dem aktuellen Stand erneut öffnen.'
          : 'Diese Meldung kann nicht mehr bearbeitet werden (inzwischen entschieden, zurückgezogen oder Fall abgeschlossen). Der Entwurf kann nicht mehr gesendet werden; bitte das Formular schließen.'}</p>}
    <label>Kategorie
      <select value={category} disabled={saving || stale} onChange={e => setCategory(e.target.value)} required>
        {ALERT_CATEGORIES.map(([value, label]) =>
          <option key={value} value={value}>{label}</option>)}
      </select>
    </label>
    <label>Notiz (optional)
      <textarea value={note} disabled={saving || stale} onChange={e => setNote(e.target.value)} rows={4} maxLength={2000} />
    </label>
    <label className="alerts-decision-request">
      <input type="checkbox"
        checked={decisionNeeded}
        disabled={saving || stale || category === 'verschlechterung'}
        onChange={e => setDecisionRequested(e.target.checked)} />
      <span>Entscheidung der Station anfordern
        {category === 'verschlechterung'
          ? ' (bei Verschlechterung immer erforderlich)' : ''}</span>
    </label>
    {!decisionNeeded && <p>Ohne Anfrage wird die Meldung nur
      dokumentiert („Keine Entscheidung nötig“) und löst keine
      Hervorhebung in der Fallliste aus.</p>}
    {/* Bilder unter Bearbeiten (Nutzerfund 01.01.2027), nicht
        auf der Karte; Upload nur Melder wie bisher, Entfernen
        nach canDelete des Servers. */}
    <LinkedImagesEditor tenantId={tenantId} caseId={alert.caseId}
      link={{ alertId: alert.id }}
      canAdd={alert.reporterMembershipId === viewerMembershipId
        && alert.caseStatus === 'aktiv'
        && (alert.status === 'offen' || alert.status === 'dokumentiert')}
      label={`Auffälligkeit ${alert.categoryLabel} zu ${alert.caseNumber}`}
      csrfToken={csrfToken} onCsrfToken={onCsrfToken}
      buttonDisplayMode={buttonDisplayMode}
      disabled={saving || stale}
      onStateChange={onImagesStateChange} />
    <div className="alerts-actions form-sheet-actions">
      <IconButton type="submit" icon="save" mode={buttonDisplayMode} disabled={saving || stale || imagesBusy} label="Änderungen speichern" />
      <IconButton icon="close" className="ghost form-sheet-cancel-action"
        mode={buttonDisplayMode} label="Abbrechen" disabled={saving || imagesBusy} onClick={event => {
        event.currentTarget.closest('.form-sheet')
          ?.querySelector<HTMLButtonElement>('.form-sheet-close')?.click();
      }} />
    </div>
  </form></FormSheet>;
}

function AlertList({ alerts, canDecide, canWithdraw, canEdit, viewerMembershipId, viewerIsAdmin = false, hideFilters = false, tenantId, csrfToken, onCsrfToken, saving, unresolvedConflicts, reloadAlerts, formError, setFormError, post, onOpenCase, ownOnly, enableRead = false, canMarkReadForAll = false, buttonDisplayMode, emptyText }: {
  alerts: CaseAlert[]; canDecide: boolean; canWithdraw: boolean; canEdit: boolean;
  viewerMembershipId: number | null; viewerIsAdmin?: boolean;
  hideFilters?: boolean; tenantId: number;
  csrfToken: string; onCsrfToken: (token: string) => void; saving: boolean;
  unresolvedConflicts: ReadonlySet<string>;
  reloadAlerts: () => Promise<CaseAlert[] | null>;
  formError: string; setFormError: (message: string) => void;
  post: (payload: Record<string, unknown>, inForm?: boolean) => Promise<unknown>;
  onOpenCase?: (caseId: number) => void; ownOnly?: boolean;
  // Gelesen-Filter/-Buttons nur in der Übersicht (#255).
  enableRead?: boolean;
  canMarkReadForAll?: boolean;
  buttonDisplayMode?: ButtonDisplayMode; emptyText?: string;
}) {
  // Snapshot der Meldung im Entscheidungs-Sheet: Verschwindet sie
  // beim 409-Reload aus der Liste (Übersicht: inzwischen
  // entschieden/zurückgezogen), bleiben Sheet, Entwurf und Fehler
  // sichtbar statt still verloren zu gehen.
  const [decidingAlert, setDecidingAlert] = useState<CaseAlert | null>(null);
  // Nach einem 409-Reload den aktuellen Stand derselben Meldung
  // verwenden (neue Version), damit ein erneutes Senden nicht
  // garantiert wieder an der alten Version scheitert. Der Entwurf
  // bleibt erhalten (Formular bleibt per id gemountet). Ist die
  // Meldung nicht mehr offen, wird das Formular gesperrt statt
  // eine veraltete Entscheidung zu senden.
  const currentDeciding = decidingAlert
    ? alerts.find(alert => alert.id === decidingAlert.id) ?? null : null;
  const decidingStaleReason: StaleReason = decidingAlert === null ? null
    : unresolvedConflicts.has(`decide:${decidingAlert.id}`) ? 'reload-failed'
    : currentDeciding === null || currentDeciding.status !== 'offen' ? 'closed'
    : currentDeciding.version !== decidingAlert.version ? 'changed' : null;
  const decidingStale = decidingStaleReason !== null;
  // Wie beim Entscheiden: Snapshot + aktueller Stand nach
  // 409-Reload, Entwurf bleibt, nicht mehr bearbeitbar = gesperrt.
  const [editingAlert, setEditingAlert] = useState<CaseAlert | null>(null);
  const currentEditing = editingAlert
    ? alerts.find(alert => alert.id === editingAlert.id) ?? null : null;
  const editingStaleReason: StaleReason = editingAlert === null ? null
    : unresolvedConflicts.has(`edit:${editingAlert.id}`) ? 'reload-failed'
    : currentEditing === null
      || !canEditAlert(currentEditing, viewerMembershipId, viewerIsAdmin) ? 'closed'
    : currentEditing.version !== editingAlert.version ? 'changed' : null;
  const editingStale = editingStaleReason !== null;
  // Wiederöffnen nach fehlgeschlagenem 409-Reload: erst frisch
  // laden und mit dem aktuellen Stand öffnen. Schlägt das Laden
  // erneut fehl, öffnet das Formular gesperrt (reload-failed)
  // statt die alte expectedVersion wieder freizugeben.
  async function openEdit(alert: CaseAlert) {
    setFormError('');
    if (!unresolvedConflicts.has(`edit:${alert.id}`)) {
      setEditingAlert(alert); return;
    }
    const fresh = await reloadAlerts();
    const current = fresh?.find(item => item.id === alert.id);
    if (fresh && !current) return;
    setEditingAlert(current ?? alert);
  }
  async function openDecide(alert: CaseAlert) {
    setFormError('');
    if (!unresolvedConflicts.has(`decide:${alert.id}`)) {
      setDecidingAlert(alert); return;
    }
    const fresh = await reloadAlerts();
    const current = fresh?.find(item => item.id === alert.id);
    if (fresh && (!current || current.status !== 'offen'
      || !current.decisionNeeded)) return;
    setDecidingAlert(current ?? alert);
  }
  const [showWithdrawn, setShowWithdrawn] = useState(false);
  const [onlyOpenDecisions, setOnlyOpenDecisions] = useState(false);
  const [showRead, setShowRead] = useState(false);
  const withdrawnCount = alerts.filter(
    alert => alert.status === 'zurueckgezogen').length;
  const openDecisionCount = alerts.filter(
    alert => alert.status === 'offen' && alert.decisionNeeded).length;
  const readCount = alerts.filter(alert => alert.read).length;
  const visible = filterCaseAlerts(alerts, { showWithdrawn, onlyOpenDecisions,
    showRead: enableRead ? showRead : undefined });
  return <>
  {!hideFilters && alerts.length > 0 && <div className="alerts-filters">
    <label className="alerts-filter">
      <input type="checkbox" checked={onlyOpenDecisions}
        onChange={e => setOnlyOpenDecisions(e.target.checked)} />
      <span>Nur offene Entscheidungen ({openDecisionCount})</span>
    </label>
    <label className="alerts-filter">
      <input type="checkbox" checked={showWithdrawn}
        onChange={e => setShowWithdrawn(e.target.checked)} />
      <span>Zurückgezogene anzeigen ({withdrawnCount})</span>
    </label>
    {enableRead && <label className="alerts-filter">
      <input type="checkbox" checked={showRead}
        onChange={e => setShowRead(e.target.checked)} />
      <span>Gelesene anzeigen ({readCount})</span>
    </label>}
  </div>}
  {visible.length === 0
    ? <p>{alerts.length === 0
      ? emptyText ?? (ownOnly ? 'Keine eigenen Meldungen.'
        : 'Keine offenen entscheidungsbedürftigen Meldungen.')
      : 'Keine Meldungen für diese Auswahl.'}</p>
    : <ul className="alerts-list">
    {visible.map(alert => <li key={alert.id}
      className={`alerts-item alerts-item--${alert.status}` +
        (alert.decisionNeeded ? ' alerts-item--decision' : '')}>
      <p><strong>{alert.categoryLabel}</strong>{' '}
        <span className={`alerts-status alerts-status--${alert.status}`}>
          {alertStatusLabel(alert)}</span>
        {alert.edited && <>{' '}<span className="alerts-status alerts-status--edited"
          title={alert.editedAt
            ? `Bearbeitet${alert.editedByName ? ` von ${alert.editedByName}` : ''} am ${formatAlertTime(alert.editedAt)}`
            : 'Bearbeitet'}>Bearbeitet</span></>}
        {enableRead && alert.read && <>{' '}<span className="alerts-status alerts-status--read"
          title={alert.readForAll
            ? `Für alle gelesen${alert.readForAllByName ? ` von ${alert.readForAllByName}` : ''}${alert.readForAllAt ? ` am ${formatAlertTime(alert.readForAllAt)}` : ''}`
            : alert.readAt ? `Gelesen am ${formatAlertTime(alert.readAt)}` : 'Gelesen'}>
          {alert.readForAll ? 'Für alle gelesen' : 'Gelesen'}</span></>}
        {' '}· {alert.caseNumber} · {formatAlertTime(alert.createdAt)}
        {alert.reporterName ? ` · gemeldet von ${alert.reporterName}` : ''}</p>
      {alert.note && <p>{alert.note}</p>}
      {alert.edited && alert.editedAt && <p className="alerts-edited-note">
        Bearbeitet{alert.editedByName ? ` von ${alert.editedByName}` : ''}
        {' '}am {formatAlertTime(alert.editedAt)}</p>}
      {alert.decisionLabel && <p>Entscheidung: {alert.decisionLabel}
        {alert.decidedByName ? ` durch ${alert.decidedByName}` : ''}
        {alert.decidedAt ? ` am ${formatAlertTime(alert.decidedAt)}` : ''}</p>}
      {alert.decisionNote && <p>Rückmeldung: {alert.decisionNote}</p>}
      {/* Bildvorschau vor den Aktionen, nicht darunter
          (Testfund #267, mobil). */}
      <LinkedAttachments tenantId={tenantId} caseId={alert.caseId}
        link={{ alertId: alert.id }}
        canAdd={false}
        label={`Auffälligkeit ${alert.categoryLabel} zu ${alert.caseNumber}`}
        csrfToken={csrfToken} onCsrfToken={onCsrfToken}
        buttonDisplayMode={buttonDisplayMode} />
      <div className="alerts-card-actions">
      <div className="alerts-actions">
        {onOpenCase && <IconButton icon="open"
          label={`Fallakte ${alert.caseNumber} öffnen`}
          visibleLabel="Fallakte öffnen" mode={buttonDisplayMode}
          className="ghost" onClick={() => onOpenCase(alert.caseId)} />}
        {canEdit && canEditAlert(alert, viewerMembershipId, viewerIsAdmin)
          && editingAlert?.id !== alert.id &&
          <IconButton icon="edit" label={`Meldung zu ${alert.caseNumber} bearbeiten`}
            visibleLabel="Bearbeiten"
            mode={buttonDisplayMode} className="ghost" disabled={saving}
            onClick={() => void openEdit(alert)} />}
        {canDecide && alert.decisionNeeded && decidingAlert?.id !== alert.id &&
          <IconButton icon="check" label={`Entscheiden zu ${alert.caseNumber}`} visibleLabel="Entscheiden"
            mode={buttonDisplayMode} disabled={saving}
            onClick={() => void openDecide(alert)} />}
        {enableRead && canMarkAlertRead(alert) && !alert.read &&
          <IconButton icon="check" label={`Meldung zu ${alert.caseNumber} als gelesen markieren`}
            visibleLabel="Gelesen markieren" alwaysText
            mode={buttonDisplayMode} className="ghost" disabled={saving}
            onClick={() => void post({
              action: 'markRead', alertId: alert.id, expectedVersion: alert.version,
            })} />}
        {enableRead && canMarkReadForAll && canMarkAlertRead(alert) && !alert.readForAll &&
          <IconButton icon="check" label={`Meldung zu ${alert.caseNumber} für alle als gelesen markieren`}
            visibleLabel="Für alle gelesen" alwaysText
            mode={buttonDisplayMode} className="ghost" disabled={saving}
            onClick={() => void post({
              action: 'markReadForAll', alertId: alert.id, expectedVersion: alert.version,
            })} />}
        {enableRead && alert.read && !alert.readForAll &&
          <IconButton icon="observation" label={`Meldung zu ${alert.caseNumber} als ungelesen markieren`}
            visibleLabel="Ungelesen markieren" alwaysText
            mode={buttonDisplayMode} className="ghost" disabled={saving}
            onClick={() => void post({
              action: 'markUnread', alertId: alert.id,
            })} />}
        {canWithdraw && ((alert.caseStatus === 'aktiv'
            && (alert.status === 'offen' || alert.status === 'dokumentiert'))
          // Offene Altmeldung an abgeschlossenem Fall: bereinigbar.
          || (alert.caseStatus !== 'aktiv' && alert.status === 'offen'))
          && (alert.reporterMembershipId === viewerMembershipId || viewerIsAdmin) &&
          <IconButton icon="reset" label={`Meldung zu ${alert.caseNumber} zurückziehen`} visibleLabel="Meldung zurückziehen"
            mode={buttonDisplayMode} className="ghost" disabled={saving}
            onClick={() => void post({
              action: 'withdraw', alertId: alert.id, expectedVersion: alert.version,
            })} />}
      </div>
      </div>
    </li>)}
  </ul>}
  {editingAlert &&
    <EditForm key={editingAlert.id}
      alert={currentEditing ?? editingAlert} stale={editingStale} staleReason={editingStaleReason}
      saving={saving} error={formError}
      buttonDisplayMode={buttonDisplayMode}
      tenantId={tenantId} csrfToken={csrfToken}
      onCsrfToken={onCsrfToken}
      viewerMembershipId={viewerMembershipId}
      onSubmit={payload => post(payload, true)}
      onCancel={() => { setEditingAlert(null); setFormError(''); }} />}
  {decidingAlert &&
    <DecisionForm key={decidingAlert.id}
      alert={currentDeciding ?? decidingAlert} stale={decidingStale} staleReason={decidingStaleReason}
      tenantId={tenantId} saving={saving} buttonDisplayMode={buttonDisplayMode}
      error={formError}
      onSubmit={payload => post(payload, true)}
      onCancel={() => { setDecidingAlert(null); setFormError(''); }} />}
  </>;
}

/** Fallakte: melden, eigene Meldungen, Station entscheidet. */
export default function CaseAlerts(props: Props & { caseId: number; closed: boolean }) {
  const state = useAlerts(props, props.caseId);
  const [showForm, setShowForm] = useState(false);
  const [category, setCategory] = useState('verschlechterung');
  const [note, setNote] = useState('');
  // Entscheidung nur auf Anfrage (#215), Standard aus;
  // Verschlechterung ist immer entscheidungsbedürftig.
  const [decisionRequested, setDecisionRequested] = useState(false);
  const decisionNeeded = category === 'verschlechterung' || decisionRequested;
  const [images, setImages] = useState<PendingImage[]>([]);
  // Meldung schon gespeichert, Bilder noch offen: Retry laedt nur
  // die restlichen Bilder, legt keine zweite Meldung an.
  const [createdAlertId, setCreatedAlertId] = useState<number | null>(null);
  const [uploadingImages, setUploadingImages] = useState(false);

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (uploadingImages) return;
    const invalid = linkedImagesError(images);
    if (invalid) { state.setFormError(invalid); return; }
    let alertId = createdAlertId;
    if (alertId === null) {
      const payload = { action: 'create', caseId: props.caseId, category,
        note: note.trim() || undefined, decisionRequested: decisionNeeded };
      const fingerprint = JSON.stringify(payload);
      if (!state.pending.current || state.pending.current.payload !== fingerprint) {
        state.pending.current = { payload: fingerprint, key: newKey() };
      }
      const result = await state.post(
        { ...payload, idempotencyKey: state.pending.current.key }, true);
      const created = result?.alert as { id?: unknown } | undefined;
      if (!result || typeof created?.id !== 'number') return;
      alertId = created.id;
      setCreatedAlertId(alertId);
    }
    if (images.length > 0) {
      setUploadingImages(true);
      try {
        await uploadLinkedImages({
          tenantId: props.tenantId, caseId: props.caseId,
          link: { alertId }, images,
          csrfToken: props.csrfToken, onCsrfToken: props.onCsrfToken,
          onUploaded: uploaded => setImages(previous =>
            previous.filter(item => item.key !== uploaded.key)),
        });
      } catch (uploadError) {
        state.setFormError('Die Meldung ist gespeichert, aber nicht alle '
          + 'Bilder konnten hochgeladen werden. '
          + (uploadError instanceof Error ? uploadError.message : '')
          + ' Bitte erneut hochladen oder das Formular schließen; '
          + 'die Bilder lassen sich auch unter „Bearbeiten“ an der Meldung ergänzen.');
        return;
      } finally {
        setUploadingImages(false);
      }
    }
    setShowForm(false);
    setCategory('verschlechterung');
    setNote('');
    setDecisionRequested(false);
    setImages([]);
    setCreatedAlertId(null);
    await state.load();
    state.setNotice(decisionNeeded
      ? 'Auffälligkeit gemeldet. Die Station entscheidet über das weitere Vorgehen.'
      : 'Beobachtung dokumentiert. Keine Entscheidung nötig.');
  }

  const openReport = () => {
    setCategory('verschlechterung'); setNote('');
    setDecisionRequested(false);
    setImages([]); setCreatedAlertId(null);
    state.setFormError(''); setShowForm(true);
  };
  // Öffnen per Schnellaktion im Kartenkopf: nur für genau diesen
  // Fall in diesem Verein und nur mit canReport wie der Button
  // oben; ein offenes Formular (Entwurf) wird nicht zurückgesetzt.
  // Lädt die Meldungsliste noch, wird das Öffnen vorgemerkt statt
  // ins Leere zu laufen.
  const pendingOpenRef = useRef(false);
  useEffect(() => {
    const onOpen = (event: Event) => {
      const target = (event as CustomEvent<{ tenantId: number; caseId: number }>).detail;
      if (target?.tenantId !== props.tenantId || target?.caseId !== props.caseId) return;
      if (props.closed || showForm || state.saving) return;
      if (state.loading) { pendingOpenRef.current = true; return; }
      if (!state.canReport) return;
      openReport();
    };
    window.addEventListener(ALERT_REPORT_OPEN_EVENT, onOpen);
    return () => window.removeEventListener(ALERT_REPORT_OPEN_EVENT, onOpen);
  }, [props.tenantId, props.caseId, props.closed, showForm, state.saving,
    state.loading, state.canReport]);
  useEffect(() => {
    if (!pendingOpenRef.current || state.loading) return;
    pendingOpenRef.current = false;
    if (state.canReport && !props.closed && !showForm && !state.saving) {
      openReport();
    }
  }, [state.loading, state.canReport, props.closed, showForm, state.saving]);

  return <section className="alerts-view" id="fall-auffaelligkeiten"
    aria-label="Auffälligkeitsmeldungen">
    <div className="alerts-head">
      <h3>Auffälligkeitsmeldungen</h3>
      {state.canReport && !props.closed && !showForm &&
        <IconButton icon="observation" label="Auffälligkeit melden" alwaysText
          mode={props.buttonDisplayMode} disabled={state.saving}
          onClick={openReport} />}
    </div>
    {state.loading && <p>Meldungen werden geladen …</p>}
    {state.error && <p role="alert">{state.error}</p>}
    {state.notice && <p role="status">{state.notice}</p>}
    {!state.loading && <AlertList alerts={sortCaseAlerts(state.alerts)}
      canDecide={state.canDecide}
      canWithdraw={state.canWithdraw} canEdit={state.canEdit}
      viewerMembershipId={state.viewerMembershipId}
      viewerIsAdmin={props.roles.includes('admin')}
      tenantId={props.tenantId} csrfToken={props.csrfToken}
      onCsrfToken={props.onCsrfToken} saving={state.saving}
      unresolvedConflicts={state.unresolvedConflicts}
      reloadAlerts={state.load} formError={state.formError}
      setFormError={state.setFormError} post={state.post}
      buttonDisplayMode={props.buttonDisplayMode}
      emptyText={state.canDecide ? 'Keine Meldungen.' : undefined}
      ownOnly={!state.canDecide} />}
    {showForm && <FormSheet open title="Auffälligkeit melden"
      subtitle={decisionNeeded
        ? 'Die Station entscheidet über das weitere Vorgehen.'
        : 'Wird als Beobachtung dokumentiert, ohne Entscheidung der Station.'}
      dirty={category !== 'verschlechterung' || note !== ''
        || decisionRequested || images.length > 0}
      busy={state.saving || uploadingImages}
      buttonDisplayMode={props.buttonDisplayMode}
      onClose={() => {
        setShowForm(false); setImages([]); setCreatedAlertId(null);
        state.setFormError('');
      }}>
    <form className="alerts-form" onSubmit={submit}>
      {state.formError && <p className="error" role="alert">{state.formError}</p>}
      <label>Kategorie
        <select value={category} disabled={state.saving || createdAlertId !== null} onChange={e => setCategory(e.target.value)} required>
          {ALERT_CATEGORIES.map(([value, label]) =>
            <option key={value} value={value}>{label}</option>)}
        </select>
      </label>
      <label>Notiz (optional)
        <textarea value={note} disabled={state.saving || createdAlertId !== null} onChange={e => setNote(e.target.value)} rows={4} maxLength={2000} />
      </label>
      <ImagePicker images={images} disabled={state.saving || uploadingImages}
        onChange={setImages} buttonDisplayMode={props.buttonDisplayMode} />
      <label className="alerts-decision-request">
        <input type="checkbox"
          checked={decisionNeeded}
          disabled={state.saving || createdAlertId !== null || category === 'verschlechterung'}
          onChange={e => setDecisionRequested(e.target.checked)} />
        <span>Entscheidung der Station anfordern
          {category === 'verschlechterung'
            ? ' (bei Verschlechterung immer erforderlich)' : ''}</span>
      </label>
      {!decisionNeeded && <p>Ohne Anfrage wird die Meldung nur
        dokumentiert („Keine Entscheidung nötig“) und löst keine
        Hervorhebung in der Fallliste aus.</p>}
      <div className="alerts-actions form-sheet-actions">
        <IconButton type="submit" icon="check" mode={props.buttonDisplayMode}
          disabled={state.saving || uploadingImages}
          label={uploadingImages ? 'Bilder werden hochgeladen …'
            : createdAlertId !== null ? 'Bilder erneut hochladen'
            : 'Meldung senden'} />
        <IconButton icon="close" className="ghost form-sheet-cancel-action"
          mode={props.buttonDisplayMode} label="Abbrechen"
          disabled={state.saving || uploadingImages} onClick={event => {
          event.currentTarget.closest('.form-sheet')
            ?.querySelector<HTMLButtonElement>('.form-sheet-close')?.click();
        }} />
      </div>
    </form></FormSheet>}
    {props.closed && <p>Der Fall ist abgeschlossen. Es kann keine Auffälligkeit gemeldet werden.</p>}
  </section>;
}

/** Tagesliste: offene Meldungen für die Station, eigene für Melder. */
export function AlertsOverview(props: Props & {
  onOpenCase: (caseId: number) => void; returnReloadCounter?: number;
}) {
  const state = useAlerts(props, null, props.returnReloadCounter ?? 0);
  const [collapsed, setCollapsed] = useState(false);
  const staff = props.roles.some(role =>
    ['admin', 'stationsleitung', 'stationspersonal'].includes(role));
  if (!staff && !props.roles.some(role =>
    ['innenpaeppler', 'aussenpaeppler'].includes(role))) return null;
  // Nur bei offenen oder heute neuen Meldungen direkt unter der
  // Datumsleiste der Tagesliste stehen (#163); ohne solche
  // Meldungen kein leerer Kasten, Ladefehler bleibt sichtbar.
  const relevant = alertsOverviewRelevant(state.alerts, berlinTodayInput());
  // Überschrift zählt nur die nicht ausgeblendeten (ungelesenen)
  // Einträge (#255); der Abschnitt bleibt auch bei nur gelesenen
  // Einträgen stehen, damit der Gelesene-Filter erreichbar bleibt.
  const unreadRelevant = filterCaseAlerts(relevant,
    { showWithdrawn: false, onlyOpenDecisions: false, showRead: false }).length;
  // Beim ersten Laden gibt es noch keine relevanten Meldungen:
  // Ladehinweis statt leerem Block oder gar keiner Rueckmeldung
  // (Copilot-Review #239); ohne Meldungen danach kein Kasten.
  if (!state.error && relevant.length === 0) {
    return state.loading
      ? <p role="status">Meldungen werden geladen …</p> : null;
  }
  const heading = staff ? 'Offene und heute neue Auffälligkeitsmeldungen'
    : 'Meine Auffälligkeitsmeldungen';
  return <section className={collapsed
      ? 'alerts-view alerts-view--collapsed' : 'alerts-view'}
    aria-label="Auffälligkeitsmeldungen">
    <div className="alerts-head">
      <h2>{heading}{relevant.length > 0 ? ` (${unreadRelevant})` : ''}</h2>
      {/* Auffaelligkeiten-Toggle immer nur Pfeil ohne Wort,
          unabhaengig von der Button-Darstellung (#163). */}
      <IconButton icon={collapsed ? 'more' : 'collapse'}
        className="ghost alerts-toggle" mode="icon"
        aria-expanded={!collapsed}
        label={`${heading} ${collapsed ? 'aufklappen' : 'einklappen'}`}
        onClick={() => setCollapsed(value => !value)} />
    </div>
    {state.error && <p role="alert">{state.error}</p>}
    {state.loading && <p role="status">Meldungen werden geladen …</p>}
    {!state.loading && <div hidden={collapsed}><AlertList alerts={relevant} canDecide={state.canDecide}
      canWithdraw={state.canWithdraw} canEdit={state.canEdit}
      viewerMembershipId={state.viewerMembershipId}
      viewerIsAdmin={props.roles.includes('admin')}
      tenantId={props.tenantId} csrfToken={props.csrfToken}
      onCsrfToken={props.onCsrfToken} saving={state.saving}
      unresolvedConflicts={state.unresolvedConflicts}
      reloadAlerts={state.load} formError={state.formError}
      setFormError={state.setFormError} post={state.post}
      buttonDisplayMode={props.buttonDisplayMode}
      onOpenCase={props.onOpenCase} ownOnly={!staff} enableRead
      canMarkReadForAll={state.canMarkReadForAll} /></div>}
  </section>;
}

/** Hinweise-Panel im Aufgaben-Tab der Akte: offene Meldungen
 * mit denselben Aktionen wie in der Übersicht (Bearbeiten/
 * Entscheiden/Zurückziehen, Admin auch fremde), statt einer
 * reinen Aufgaben-Zeile ohne Buttons. */
export function CaseAlertHints(props: Props & {
  caseId: number; onChanged?: () => void;
}) {
  const state = useAlerts(props, props.caseId);
  const open = sortCaseAlerts(state.alerts)
    .filter(alert => alert.status === 'offen');
  if (state.loading) return <p>Meldungen werden geladen …</p>;
  return <>
    {state.error && <p role="alert">{state.error}</p>}
    <AlertList alerts={open} canDecide={state.canDecide}
      canWithdraw={state.canWithdraw} canEdit={state.canEdit}
      viewerMembershipId={state.viewerMembershipId}
      viewerIsAdmin={props.roles.includes('admin')} hideFilters
      tenantId={props.tenantId} csrfToken={props.csrfToken}
      onCsrfToken={props.onCsrfToken} saving={state.saving}
      unresolvedConflicts={state.unresolvedConflicts}
      reloadAlerts={state.load}
      formError={state.formError} setFormError={state.setFormError}
      post={async (payload, inForm) => {
        const result = await state.post(payload, inForm);
        if (result) props.onChanged?.();
        return result;
      }}
      buttonDisplayMode={props.buttonDisplayMode}
      emptyText="Keine offenen Warnungen." />
  </>;
}
