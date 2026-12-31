import { useCallback, useEffect, useRef, useState, type FormEvent, type ReactNode } from 'react';
import { berlinDateTimeInput, formatGermanDateTime, formatGermanNumberString } from '../../date-time';
import FormSheet from '../../FormSheet';
import IconButton, { type ButtonDisplayMode } from '../../IconButton';
import { MEDICATION_EVENT_OPEN_EVENT } from './case-navigation.js';

type Data = {
  name: string; dosage: string; unit: string; application: string; intervalMinutes: number;
  startsAt: string; endsAt: string; reason: string; weightGramsContext: number | null;
  status?: string; administeredAt?: string; kind?: string;
};
type RecordRow = { id: number; action: string; data: Data; authorName: string; authorMembershipId: number; recordedAt: string };
type Order = { id: number; versionId: number; stopped: boolean; nextDueAt: string | null; data: Data; history: RecordRow[] };
type DoseEvent = { id: number; orderId: number; versionId: number; dueAt: string; current: RecordRow; history: RecordRow[]; void: boolean };
type Due = { orderId: number; versionId: number; dueAt: string; eventId: number | null };
type ResponseData = { orders: Order[]; events: DoseEvent[]; grants: { personId: number; active: boolean; history: RecordRow[] }[];
  eligibleAssignee: { personId: number; displayName?: string; assignmentId: number } | null;
  due: Due[]; dueWindow: { truncated: boolean; nextCursor: { dueAt: string; orderId: number; versionId: number } | null } };
// Kompakte Übersicht für die Fallakten-Übersicht (#162): aktuell
// wirksame Anordnungen mit Dosierung aus derselben, serverseitig
// berechtigten Antwort wie der Medikation-Tab (kein zweiter
// Request, keine veraltete Dosierung nach einer Änderung dort).
// tenantId/caseId im Zustand verhindern, dass nach einem
// Fallwechsel kurz die Medikation des vorigen Falls sichtbar ist.
export type MedicationOverviewItem = { orderId: number; name: string;
  dosage: string; unit: string; application: string;
  intervalMinutes: number; nextDueAt: string | null };
export type MedicationOverviewState = { tenantId: number; caseId: number;
  state: 'loading' | 'error' | 'ready'; items: MedicationOverviewItem[] };
type Props = { tenantId: number; caseId: number; roles: string[]; csrfToken: string;
  onCsrfToken: (token: string) => void; status: string; isAssignedToMe: boolean;
  assignment: { membershipId: number | null; memberName: string | null } | null;
  initialData?: ResponseData; buttonDisplayMode?: ButtonDisplayMode;
  onOverviewChange?: (overview: MedicationOverviewState) => void };
type Mode = { kind: 'order' | 'revise' | 'stop' | 'grant' | 'revoke' | 'event' | 'correction' | 'void';
  order?: Order; due?: Due; event?: DoseEvent; version?: RecordRow };
type Warning = { eventId: number; medication: string; dueAt: string; administeredAt: string; status: string };
type Pending = { payload: Record<string, unknown>; warnings: Warning[]; uncertain: boolean };

const statuses: Record<string, string> = {
  gegeben: 'Gegeben', vergessen: 'Vergessen', verspaetet: 'Verspätet', abgelehnt: 'Abgelehnt',
};
export function medicationReasonRequired(kind: string, eventStatus: string) {
  return kind !== 'event' || ['vergessen', 'verspaetet', 'abgelehnt'].includes(eventStatus);
}
const emptyData = (): Data => ({ name: '', dosage: '', unit: '', application: '', intervalMinutes: 60,
  startsAt: '', endsAt: '', reason: '', weightGramsContext: null });
const display = (value: string) => formatGermanDateTime(value, { timeZoneName: true });
export function medicationFailure(status: number, body: { code?: string; warnings?: unknown },
  payload: Record<string, unknown>, previous: Warning[]): Pending | null {
  if (status === 409 && body.code === 'near_administration' && Array.isArray(body.warnings)
      && body.warnings.length > 0 && body.warnings.every((warning: Warning) =>
        Number.isSafeInteger(warning?.eventId) && warning.eventId > 0
        && typeof warning.medication === 'string' && typeof warning.status === 'string'
        && typeof warning.dueAt === 'string' && Number.isFinite(Date.parse(warning.dueAt))
        && typeof warning.administeredAt === 'string' && Number.isFinite(Date.parse(warning.administeredAt)))) {
    return { payload, warnings: body.warnings, uncertain: false };
  }
  return status >= 500 ? { payload, warnings: previous, uncertain: true } : null;
}
export function MedicationWarnings({ warnings }: { warnings: Warning[] }) {
  return <div role="alert"><p>Eine weitere Gabe liegt innerhalb des Intervalls. Bitte ausdrücklich prüfen und bestätigen:</p>
    <ul>{warnings.map(warning => <li key={warning.eventId}>{warning.medication} · fällig {display(warning.dueAt)}
      {' · '}{statuses[warning.status] ?? warning.status} · Zeitpunkt {display(warning.administeredAt)}</li>)}</ul>
  </div>;
}
export function MedicationSubmitFeedback({ error, pending, saving, retry, edit, cancel, buttonDisplayMode }: {
  error: string; pending: Pending | null; saving: boolean; retry: () => void; edit: () => void;
  cancel?: ReactNode; buttonDisplayMode?: ButtonDisplayMode;
}) {
  // Fehler/Warnungen über der Aktionsleiste; Speichern/Wiederholen
  // und Abbrechen sticky am Sheet-Fuß (form-sheet-actions, #185).
  return <>
    {error && <p role="alert" className="error">{error}</p>}
    {pending && pending.warnings.length > 0
      && <MedicationWarnings warnings={pending.warnings} />}
    {pending?.uncertain && <p role="alert">Die Antwort ist unsicher. Die Änderung könnte bereits gespeichert sein. Erneut versuchen oder mit diesem Hinweis abbrechen und neu laden.</p>}
    <div className="form-sheet-actions">
      {pending ? <>
        <IconButton icon="retry" mode={buttonDisplayMode} alwaysText disabled={saving} onClick={retry}
          label={pending.uncertain ? 'Unverändert erneut versuchen' : 'Geprüft und trotzdem speichern'} />
        {!pending.uncertain && <IconButton icon="edit" mode={buttonDisplayMode}
          className="ghost" disabled={saving} onClick={edit} label="Eingaben bearbeiten" />}
      </> : <IconButton type="submit" icon="save" mode={buttonDisplayMode} disabled={saving}
        label={saving ? 'Speichern läuft …' : 'Speichern'} />}
      {cancel}
    </div>
  </>;
}
function localInput(date: Date) {
  return berlinDateTimeInput(date);
}
export function medicationInstant(value: string, offset = '', shiftGap = false) {
  const match = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})$/.exec(value);
  if (!match || Number(match[1]) < 100) throw new Error('Bitte einen gültigen Berliner Zeitpunkt eingeben.');
  const [, year, month, day, hour, minute] = match;
  const wall = Date.UTC(Number(year), Number(month) - 1, Number(day), Number(hour), Number(minute));
  const wallDate = new Date(wall);
  if (wallDate.getUTCFullYear() !== Number(year) || wallDate.getUTCMonth() !== Number(month) - 1
      || wallDate.getUTCDate() !== Number(day) || wallDate.getUTCHours() !== Number(hour)
      || wallDate.getUTCMinutes() !== Number(minute)) {
    throw new Error('Bitte einen gültigen Berliner Zeitpunkt eingeben.');
  }
  const candidatesAt = (localValue: string, localWall: number) => [60, 120]
    .map(minutes => ({ minutes, date: new Date(localWall - minutes * 60000) }))
    .filter(candidate => localInput(candidate.date) === localValue);
  let candidates = candidatesAt(value, wall);
  if (!candidates.length && shiftGap) {
    for (let delta = 1; delta <= 180; delta++) {
      const nextWall = new Date(wall + delta * 60000);
      const nextValue = `${String(nextWall.getUTCFullYear()).padStart(4, '0')}-${String(nextWall.getUTCMonth() + 1).padStart(2, '0')}-${String(nextWall.getUTCDate()).padStart(2, '0')}T${String(nextWall.getUTCHours()).padStart(2, '0')}:${String(nextWall.getUTCMinutes()).padStart(2, '0')}`;
      candidates = candidatesAt(nextValue, wall + delta * 60000);
      if (candidates.length) return candidates[0].date.toISOString().replace('.000Z', 'Z');
    }
  }
  if (!candidates.length) throw new Error('Diesen Berliner Zeitpunkt gibt es wegen der Zeitumstellung nicht.');
  if (candidates.length > 1 && !offset) {
    throw new Error('Dieser Berliner Zeitpunkt kommt zweimal vor. Bitte Sommerzeit oder Winterzeit auswählen.');
  }
  const selected = candidates.length === 1 ? candidates[0] : candidates.find(candidate => String(candidate.minutes) === offset);
  if (!selected) throw new Error('Bitte Sommerzeit oder Winterzeit auswählen.');
  return selected.date.toISOString().replace('.000Z', 'Z');
}
export function medicationDefaultAdministrationTime(status: string, dueAt?: string, existingAt?: string, now = new Date()) {
  if (existingAt) return localInput(new Date(existingAt));
  if (status === 'gegeben' && dueAt) return localInput(new Date(dueAt));
  return localInput(now);
}
function newKey() {
  return typeof crypto !== 'undefined' && 'randomUUID' in crypto
    ? crypto.randomUUID() : `med-${Date.now()}-${Math.random().toString(36).slice(2)}`;
}
function initialWindow() {
  const today = localInput(new Date()).slice(0, 10);
  const midnight = new Date(`${today}T00:00:00Z`).getTime();
  return { from: `${new Date(midnight - 13 * 86400000).toISOString().slice(0, 10)}T00:00`,
    until: `${new Date(midnight + 86400000).toISOString().slice(0, 10)}T00:00` };
}
function summary(data: Data) {
  return `${data.name} · ${formatGermanNumberString(data.dosage)} ${data.unit} · ${data.application} · alle ${data.intervalMinutes} Minuten${data.weightGramsContext ? ` · Kontextgewicht ${data.weightGramsContext} g` : ''}`;
}
function currentVersion(order: Order, now: number) {
  if (order.history.some(row => row.action === 'stop' && new Date(row.recordedAt).getTime() <= now)) return null;
  const started = order.history.filter(row => row.action !== 'stop' && new Date(row.data.startsAt).getTime() <= now);
  const latest = started.at(-1);
  if (!latest) return null;
  const index = order.history.indexOf(latest);
  const boundaries = order.history.slice(index + 1).map(row => row.action === 'stop'
    ? new Date(row.recordedAt).getTime() : new Date(row.data.startsAt).getTime());
  const effectiveEndsAt = Math.min(new Date(latest.data.endsAt).getTime(), ...boundaries);
  return effectiveEndsAt > now ? { row: latest, effectiveEndsAt } : null;
}
export function medicationOverviewItems(data: Pick<ResponseData, 'orders'>,
  status: string, now = Date.now()): MedicationOverviewItem[] {
  return data.orders.flatMap(order => {
    const active = currentVersion(order, now);
    if (!active) return [];
    const { name, dosage, unit, application, intervalMinutes } = active.row.data;
    return [{ orderId: order.id, name, dosage, unit, application,
      intervalMinutes,
      // Abgeschlossen: keine Fälligkeit mehr behaupten (die API
      // liefert dann bereits null, hier zusätzlich abgesichert).
      // order.nextDueAt gilt serverseitig über alle Versionen:
      // Liegt sie am/nach dem effektiven Ende der aktuell
      // wirksamen Version, gehört sie zu einer späteren Revision
      // und darf nicht mit deren Dosierung vermischt werden
      // (Copilot #240) — dann lieber keine Fälligkeit zeigen.
      nextDueAt: status === 'aktiv' && order.nextDueAt
        && new Date(order.nextDueAt).getTime() < active.effectiveEndsAt
        ? order.nextDueAt : null }];
  });
}
export function MedicationOverviewSummary({ overview, tenantId, caseId }: {
  overview: MedicationOverviewState | null; tenantId: number; caseId: number;
}) {
  if (!overview || overview.tenantId !== tenantId || overview.caseId !== caseId
      || overview.state === 'loading') {
    return <p role="status">Medikation wird geladen …</p>;
  }
  if (overview.state === 'error') {
    return <p role="alert">Medikation konnte nicht geladen werden.</p>;
  }
  if (overview.items.length === 0) {
    return <p>Keine aktuell wirksame Anordnung.</p>;
  }
  return <ul className="cases-medication-overview">
    {overview.items.map(item => <li key={item.orderId}>
      <strong>{item.name}</strong>
      {` · ${formatGermanNumberString(item.dosage)} ${item.unit} · ${item.application}`}
      {` · alle ${item.intervalMinutes} Minuten`}
      {item.nextDueAt && <><br />Nächste Fälligkeit: {display(item.nextDueAt)}</>}
    </li>)}
  </ul>;
}
function previewTimes(form: Data, startsOffset: string, endsOffset: string) {
  try {
    const start = new Date(medicationInstant(form.startsAt, startsOffset, true)).getTime();
    const end = new Date(medicationInstant(form.endsAt, endsOffset, true)).getTime();
    if (form.intervalMinutes < 1) return [];
    return Array.from({ length: 3 }, (_, i) => start + i * form.intervalMinutes * 60000)
      .filter(time => time < end).map(time => display(new Date(time).toISOString()));
  } catch { return []; }
}
function OffsetChoice({ label, value, onChange }: { label: string; value: string; onChange: (value: string) => void }) {
  return <label>{label}: bei doppelter Uhrzeit
    <select value={value} onChange={event => onChange(event.target.value)}>
      <option value="">Bitte bei Bedarf wählen</option>
      <option value="120">Sommerzeit (UTC+02:00)</option>
      <option value="60">Winterzeit (UTC+01:00)</option>
    </select>
  </label>;
}

export function MedicationSection({ tenantId, caseId, roles, csrfToken, onCsrfToken,
  status, isAssignedToMe, assignment, initialData, onOverviewChange, buttonDisplayMode }: Props) {
  const [data, setData] = useState<ResponseData | null>(initialData ?? null);
  const [windowInput, setWindowInput] = useState(initialWindow);
  const [windowRange, setWindowRange] = useState(windowInput);
  const [offsets, setOffsets] = useState({ from: '', until: '', startsAt: '', endsAt: '', at: '' });
  const [rangeOffsets, setRangeOffsets] = useState({ from: '', until: '' });
  const [automaticWindow, setAutomaticWindow] = useState(true);
  const [error, setError] = useState('');
  const [formError, setFormError] = useState('');
  const [notice, setNotice] = useState('');
  const [loading, setLoading] = useState(false);
  const [mode, setMode] = useState<Mode | null>(null);
  const [form, setForm] = useState<Data>(emptyData);
  const [eventStatus, setEventStatus] = useState('gegeben');
  const [at, setAt] = useState('');
  const [pending, setPending] = useState<Pending | null>(null);
  const [saving, setSaving] = useState(false);
  const [initialForm, setInitialForm] = useState('');
  const generation = useRef(0);
  const pendingGabeOpenRef = useRef(false);
  const staff = roles.some(role => ['admin', 'stationsleitung', 'stationspersonal'].includes(role));
  const prescriber = staff || roles.includes('tierarzt');
  const writable = status === 'aktiv';
  const assignee = data?.eligibleAssignee;
  const grant = data?.grants.find(item => item.personId === assignee?.personId);
  const canDocument = staff || (isAssignedToMe && !!grant?.active
    && roles.some(role => ['innenpaeppler', 'aussenpaeppler'].includes(role)));
  // Übersichtskarte (#162) aus demselben Ladezustand speisen.
  // Fehler schlägt alte Daten: Eine möglicherweise veraltete
  // Dosierung wird nicht ohne Warnung weiter angezeigt. Beim
  // minütlichen Refresh mit vorhandenen Daten bleibt die Karte
  // stehen statt zu flackern.
  useEffect(() => {
    if (!onOverviewChange) return;
    onOverviewChange({ tenantId, caseId,
      state: error ? 'error' : data ? 'ready' : 'loading',
      items: data && !error ? medicationOverviewItems(data, status) : [] });
  }, [data, error, tenantId, caseId, status, onOverviewChange]);

  const load = useCallback(async () => {
    const id = ++generation.current;
    setLoading(true);
    try {
      const from = medicationInstant(windowRange.from, rangeOffsets.from);
      const until = medicationInstant(windowRange.until, rangeOffsets.until);
      if (new Date(until).getTime() <= new Date(from).getTime()
          || new Date(until).getTime() - new Date(from).getTime() > 14 * 86400000 + 3600000) {
        throw new Error('Bitte einen Zeitraum von höchstens 14 Tagen (plus Zeitumstellungsstunde) wählen.');
      }
      const query = new URLSearchParams({ tenantId: String(tenantId), caseId: String(caseId), from, until });
      let all: ResponseData | null = null;
      for (let page = 0; page < 100; page++) {
        const response = await fetch(`api/medication.php?${query}`);
        const body = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(body.error || 'Medikation konnte nicht geladen werden.');
        const next = body as ResponseData;
        if (!all) all = next; else { all.due.push(...next.due); all.dueWindow = next.dueWindow; }
        const cursor = next.dueWindow.nextCursor;
        if (!next.dueWindow.truncated || !cursor) break;
        query.set('afterDueAt', cursor.dueAt); query.set('afterOrderId', String(cursor.orderId));
        query.set('afterVersionId', String(cursor.versionId));
      }
      if (id === generation.current) { setData(all); setError(''); }
    } catch (e) {
      // Vorgemerktes Gabe-Öffnen bei Ladefehler verwerfen, sonst
      // öffnete ein späterer Reload das Formular unerwartet.
      pendingGabeOpenRef.current = false;
      if (id === generation.current) setError(e instanceof Error ? e.message : 'Medikation konnte nicht geladen werden.');
    } finally { if (id === generation.current) setLoading(false); }
  }, [tenantId, caseId, windowRange, rangeOffsets]);
  useEffect(() => {
    void load();
    const refresh = () => {
      if (automaticWindow) {
        const next = initialWindow(); setWindowInput(next); setWindowRange(next);
      } else void load();
    };
    const timer = window.setInterval(refresh, 60000);
    const focus = refresh;
    window.addEventListener('focus', focus);
    return () => { generation.current++; window.clearInterval(timer); window.removeEventListener('focus', focus); };
  }, [load, automaticWindow]);

  function open(next: Mode) {
    setMode(next); setPending(null); setFormError(''); setNotice('');
    const nextForm = next.order ? { ...next.order.data, startsAt: next.kind === 'revise' ? '' : localInput(new Date(next.order.data.startsAt)),
      endsAt: localInput(new Date(next.order.data.endsAt)),
      reason: '' } : emptyData();
    setForm(nextForm);
    setOffsets(previous => ({ ...previous, startsAt: '', endsAt: '', at: '' }));
    const nextStatus = next.event?.current.data.status ?? 'gegeben';
    setEventStatus(nextStatus);
    const nextAt = medicationDefaultAdministrationTime(nextStatus, next.due?.dueAt, next.event?.current.data.administeredAt);
    setAt(nextAt);
    // Ausgangsstand fuer die FormSheet-Dirty-Pruefung (#185).
    setInitialForm(JSON.stringify([nextForm, nextStatus, nextAt, '', '', '']));
  }
  function cancel() {
    const uncertain = pending?.uncertain;
    setMode(null); setPending(null); setFormError('');
    if (uncertain) {
      setNotice('Die abgebrochene Anfrage könnte gespeichert worden sein. Bitte den aktualisierten Verlauf prüfen, bevor Sie erneut dokumentieren.');
      void load();
    }
  }
  // Schnellaktion „Gabe dokumentieren“ (#168, Copilot #231):
  // öffnet das Gabe-Formular für die früheste offene, bereits
  // fällige Gabe statt nur den Medikation-Tab zu zeigen. Nur
  // eigener Fall/Verein, nur mit Dokumentationsrecht (Station
  // oder freigegebene zugewiesene Pflegeperson, serverseitig
  // erneut geprüft), ein offenes Formular wird nicht ersetzt.
  // Lädt die Medikation noch, wird das Öffnen vorgemerkt.
  const openGabeRef = useRef<() => void>(() => {});
  openGabeRef.current = () => {
    if (mode) return;
    if (!data) { pendingGabeOpenRef.current = true; return; }
    pendingGabeOpenRef.current = false;
    if (!writable) {
      setNotice('Der Fall ist abgeschlossen; eine Gabe kann nicht mehr dokumentiert werden.');
      return;
    }
    if (!canDocument) {
      setNotice('Die Gabe ist für Sie nicht freigegeben. Bitte die Station kontaktieren.');
      return;
    }
    const now = Date.now();
    const due = data.due
      .filter(item => !item.eventId && new Date(item.dueAt).getTime() <= now
        && !data.orders.find(order => order.id === item.orderId)?.stopped)
      .sort((a, b) => String(a.dueAt).localeCompare(String(b.dueAt)))[0];
    const order = due && data.orders.find(item => item.id === due.orderId);
    if (!due || !order) {
      setNotice('Keine offene Gabe ist aktuell fällig.');
      return;
    }
    open({ kind: 'event', order, due,
      version: order.history.find(item => item.id === due.versionId) });
  };
  useEffect(() => {
    const onOpen = (event: Event) => {
      const detail = (event as CustomEvent<{ tenantId: number; caseId: number;
        handled?: boolean }>).detail;
      if (detail?.tenantId === tenantId && detail?.caseId === caseId) {
        detail.handled = true;
        openGabeRef.current();
      }
    };
    window.addEventListener(MEDICATION_EVENT_OPEN_EVENT, onOpen);
    return () => window.removeEventListener(MEDICATION_EVENT_OPEN_EVENT, onOpen);
  }, [tenantId, caseId]);
  useEffect(() => {
    if (pendingGabeOpenRef.current && data) openGabeRef.current();
  }, [data]);
  async function send(payload: Record<string, unknown>, warnings: Warning[] = []) {
    setSaving(true); setFormError('');
    const request = (token: string) => fetch('api/medication.php', {
      method: 'POST', headers: { 'Content-Type': 'application/json', 'X-HogCare-Request': '1', 'X-CSRF-Token': token },
      body: JSON.stringify({ ...payload, ...(warnings.length ? { warningEventIds: warnings.map(warning => warning.eventId) } : {}) }),
    });
    try {
      let response = await request(csrfToken);
      let body = await response.json().catch(() => ({}));
      if (response.status === 403 && body.code === 'csrf_invalid') {
        const me = await fetch('api/me.php'); const fresh = await me.json().catch(() => ({}));
        if (me.ok && fresh.csrfToken) {
          onCsrfToken(fresh.csrfToken); response = await request(fresh.csrfToken);
          body = await response.json().catch(() => ({}));
        }
      }
      if (!response.ok) {
        setPending(medicationFailure(response.status, body, payload, warnings));
        const fields = body.fields && typeof body.fields === 'object' ? Object.values(body.fields).join(' ') : '';
        throw new Error(`${body.error || 'Speichern fehlgeschlagen.'} ${fields}`.trim());
      }
      setMode(null); setPending(null); setNotice('Änderung gespeichert.'); await load();
    } catch (e) {
      if (e instanceof TypeError) setPending({ payload, warnings, uncertain: true });
      setFormError(e instanceof Error ? e.message : 'Speichern fehlgeschlagen.');
    } finally { setSaving(false); }
  }
  function submit(e: FormEvent) {
    e.preventDefault();
    if (!mode || saving || pending) return;
    try {
      if (medicationReasonRequired(mode.kind, eventStatus) && !form.reason.trim()) {
        throw new Error('Bitte einen Grund angeben.');
      }
      const action = mode.kind === 'correction' || mode.kind === 'void' ? 'correct' : mode.kind;
      const payload: Record<string, unknown> = { tenantId, caseId, action, idempotencyKey: newKey() };
      if (mode.order) payload.orderId = mode.order.id;
      if (mode.kind === 'revise' || mode.kind === 'stop') payload.versionId = mode.order?.versionId;
      if (mode.kind === 'order' || mode.kind === 'revise') Object.assign(payload, {
        name: form.name, dosage: form.dosage, unit: form.unit, application: form.application, reason: form.reason,
        startsAt: medicationInstant(form.startsAt, offsets.startsAt, true), endsAt: medicationInstant(form.endsAt, offsets.endsAt, true),
        intervalMinutes: Number(form.intervalMinutes),
        weightGramsContext: form.weightGramsContext ? Number(form.weightGramsContext) : null,
      });
      if (['stop', 'grant', 'revoke', 'correction', 'void'].includes(mode.kind)) payload.reason = form.reason;
      if (mode.kind === 'grant' || mode.kind === 'revoke') payload.personId = assignee?.personId;
      if (mode.kind === 'event') Object.assign(payload, { versionId: mode.due?.versionId, dueAt: mode.due?.dueAt,
        administeredAt: medicationInstant(at, offsets.at), status: eventStatus, reason: form.reason || null });
      if (mode.kind === 'correction' || mode.kind === 'void') {
        Object.assign(payload, { eventId: mode.event?.id, eventVersionId: mode.event?.current.id, kind: mode.kind });
        if (mode.kind === 'correction') Object.assign(payload, { administeredAt: medicationInstant(at, offsets.at), status: eventStatus });
      }
      void send(payload);
    } catch (err) { setFormError(err instanceof Error ? err.message : 'Bitte Eingaben prüfen.'); }
  }

  return <section className="cases-medication" aria-labelledby="cases-medication-heading">
    <h3 id="cases-medication-heading">Medikation</h3>
    <p>Alle Zeiten gelten für Europe/Berlin (MEZ/MESZ). Bei doppelten Uhrzeiten bitte Sommer- oder Winterzeit wählen. Nicht existente Uhrzeiten bei einer Anordnung werden einmalig auf die erste gültige Minute danach verschoben; die Planvorschau zeigt die wirksamen Zeiten. Keine Dosisberechnung oder Therapieempfehlung.</p>
    {error && <p role="alert" className="error">{error}</p>}
    {notice && <p role="status">{notice}</p>}
    {loading && <p role="status">Medikation wird aktualisiert …</p>}
    {!data && !loading && <button type="button" onClick={() => void load()}>Erneut laden</button>}
    {data && <>
      {writable && prescriber && <IconButton icon="plus" mode={buttonDisplayMode} alwaysText
        disabled={!!mode} onClick={() => open({ kind: 'order' })} label="Medikation anordnen" />}
      <h4>Anordnungen und Versionen</h4>
      {data.orders.length === 0 && <p>Keine Anordnungen vorhanden.</p>}
      <ul className="cases-medication-list">{data.orders.map(order => {
        const active = currentVersion(order, Date.now());
        return <li key={order.id}>
        <strong>{summary(active?.row.data ?? order.data)}</strong> · {active ? 'Aktuell wirksam' : order.stopped ? 'Abgesetzt' : 'Zurzeit nicht wirksam'}
        {active && <p>Wirksam {display(active.row.data.startsAt)} bis {display(new Date(active.effectiveEndsAt).toISOString())}</p>}
        {writable && active && order.nextDueAt && <p>Nächste Fälligkeit: {display(order.nextDueAt)}</p>}
        {!order.stopped && active?.row.id !== order.versionId && <p>Zuletzt angeordnete Version: {summary(order.data)} ·
          Beginn {display(order.data.startsAt)} · Ende {display(order.data.endsAt)}</p>}
        <details><summary>Versionsverlauf für {order.data.name}</summary>
          <ul>{order.history.map(row => <li key={row.id}>
            {row.action === 'stop' ? 'Abgesetzt' : summary(row.data)}
            {row.action !== 'stop' && <> · {display(row.data.startsAt)} bis {display(row.data.endsAt)}</>}
            {' · '}{row.authorName} · {display(row.recordedAt)} · Grund: {row.data.reason}
          </li>)}</ul></details>
        {writable && prescriber && !order.stopped && <div className="cases-medication-actions">
          <IconButton icon="edit" mode={buttonDisplayMode} className="ghost" disabled={!!mode}
            label={`${order.data.name} ändern`} visibleLabel="Ändern"
            onClick={() => open({ kind: 'revise', order })} />
          <IconButton icon="void" mode={buttonDisplayMode} className="ghost" disabled={!!mode}
            label={`${order.data.name} absetzen`} visibleLabel="Absetzen"
            onClick={() => open({ kind: 'stop', order })} />
        </div>}
      </li>; })}</ul>
      {staff && assignee && <div><h4>Gabe durch zugewiesene Pflegeperson</h4>
        <p>{assignee.displayName || assignment?.memberName || 'Zugewiesene Person'}: {grant?.active ? 'Freigegeben' : 'Nicht freigegeben'}</p>
        {writable && <IconButton icon="check" mode={buttonDisplayMode} alwaysText disabled={!!mode}
          onClick={() => open({ kind: grant?.active ? 'revoke' : 'grant' })}
          label={grant?.active ? 'Freigabe entziehen' : 'Freigabe erteilen'} />}
      </div>}
      {data.grants.length > 0 && <details><summary>Freigabeverlauf</summary><ul>
        {data.grants.flatMap(item => item.history.map(row =>
          <li key={row.id}>Person {item.personId} · {row.action === 'grant' ? 'Freigabe erteilt' : 'Freigabe entzogen'}
            {' · '}{row.authorName} · {display(row.recordedAt)} · Grund: {row.data.reason}</li>))}</ul></details>}
      {writable && <h4>Fälligkeiten</h4>}
      {writable && <form className="cases-medication-window" onSubmit={e => { e.preventDefault(); setAutomaticWindow(false);
        setWindowRange(windowInput); setRangeOffsets({ from: offsets.from, until: offsets.until }); }}>
        <p>Zeitraum bis zu 14 Tage; bei der Zeitumstellung kann eine Stunde hinzukommen.</p>
        <label>Zeitraum von<input type="datetime-local" lang="de-DE" title="Format TT.MM.JJJJ und HH:MM" required value={windowInput.from}
          onChange={e => setWindowInput({ ...windowInput, from: e.target.value })} /></label>
        <OffsetChoice label="Zeitraum von" value={offsets.from}
          onChange={value => setOffsets({ ...offsets, from: value })} />
        <label>Zeitraum bis<input type="datetime-local" lang="de-DE" title="Format TT.MM.JJJJ und HH:MM" required value={windowInput.until}
          onChange={e => setWindowInput({ ...windowInput, until: e.target.value })} /></label>
        <OffsetChoice label="Zeitraum bis" value={offsets.until}
          onChange={value => setOffsets({ ...offsets, until: value })} />
        <button type="submit">Zeitraum laden</button>
      </form>}
      {writable && data.dueWindow.truncated && <p role="alert">Nicht alle Fälligkeiten geladen. Bitte Zeitraum verkürzen.</p>}
      {writable && data.due.filter(due => due.eventId || !data.orders.find(item => item.id === due.orderId)?.stopped).length === 0 && <p>Keine Fälligkeiten im gewählten Zeitraum.</p>}
      {writable && <ul className="cases-medication-list">{data.due.filter(due => due.eventId || !data.orders.find(item => item.id === due.orderId)?.stopped).map(due => {
        const order = data.orders.find(item => item.id === due.orderId);
        const version = order?.history.find(item => item.id === due.versionId);
        const name = version?.data.name ?? 'Medikation';
        return <li key={`${due.orderId}-${due.versionId}-${due.dueAt}`}>
          <span>{name} · {display(due.dueAt)}{due.eventId ? ' · dokumentiert' : ' · offen'}</span>
          {writable && canDocument && !due.eventId && new Date(due.dueAt).getTime() <= Date.now() && order &&
            <IconButton icon="medication" mode={buttonDisplayMode} disabled={!!mode}
              label={`${name}, fällig ${display(due.dueAt)}, dokumentieren`} visibleLabel="Dokumentieren"
              onClick={() => open({ kind: 'event', order, due, version })} />}
        </li>;
      })}</ul>}
      <h4>Gaben und Verlauf</h4>
      {data.events.length === 0 && <p>Keine Gaben dokumentiert.</p>}
      <ul className="cases-medication-list">{data.events.map(item => {
        const order = data.orders.find(o => o.id === item.orderId);
        const version = order?.history.find(row => row.id === item.versionId);
        const name = version?.data.name ?? 'Medikation';
        const canCorrect = staff;
        return <li key={item.id}><strong>{name} · fällig {display(item.dueAt)}</strong>
          {' · '}{item.void ? 'Storniert' : statuses[item.current.data.status ?? ''] ?? item.current.data.status}
          <details><summary>Verlauf für {name}, {display(item.dueAt)}</summary><ul>
            {item.history.map(row => <li key={row.id}>{row.action === 'correct' ? row.data.kind === 'void' ? 'Storno' : 'Korrektur' : 'Dokumentation'}
              {row.data.status && ` · ${statuses[row.data.status] ?? row.data.status}`}
              {row.data.administeredAt && ` · ${display(row.data.administeredAt)}`}
              {` · ${row.authorName} · ${display(row.recordedAt)}`}
              {row.data.reason && ` · Grund: ${row.data.reason}`}</li>)}</ul></details>
          {writable && canDocument && canCorrect && !item.void && order && <div className="cases-medication-actions">
            <IconButton icon="edit" mode={buttonDisplayMode} className="ghost" disabled={!!mode}
              label={`${name}, ${display(item.dueAt)} korrigieren`} visibleLabel="Korrigieren"
              onClick={() => open({ kind: 'correction', order, event: item, version })} />
            <IconButton icon="void" mode={buttonDisplayMode} className="ghost" disabled={!!mode}
              label={`${name}, ${display(item.dueAt)} stornieren`} visibleLabel="Stornieren"
              onClick={() => open({ kind: 'void', order, event: item, version })} /></div>}
        </li>;
      })}</ul>
    </>}
    {!writable && <p>Der Fall ist abgeschlossen; Medikation ist nur lesbar.</p>}
    {mode && <FormSheet open
      title={({ order: 'Medikation anordnen', revise: 'Anordnung ändern', stop: 'Anordnung absetzen',
        grant: 'Freigabe erteilen', revoke: 'Freigabe entziehen', event: 'Gabe dokumentieren',
        correction: 'Gabe korrigieren', void: 'Gabe stornieren' })[mode.kind]}
      dirty={JSON.stringify([form, eventStatus, at,
        offsets.startsAt, offsets.endsAt, offsets.at]) !== initialForm}
      busy={saving} buttonDisplayMode={buttonDisplayMode} onClose={cancel}>
    <form className="cases-medication-form" onSubmit={submit}>
      {mode.version ? <p>{summary(mode.version.data)} · fällig {display(mode.due?.dueAt ?? mode.event?.dueAt ?? '')}</p> : mode.order && <p>{mode.order.data.name}</p>}
      {(mode.kind === 'grant' || mode.kind === 'revoke') && <p>Person: {assignee?.displayName || assignment?.memberName || 'Zugewiesene Person'}</p>}
      <fieldset disabled={saving || !!pending} className="cases-medication-fields">
      {(mode.kind === 'order' || mode.kind === 'revise') && <>
        {mode.kind === 'revise' && <p>Letzte Version: {mode.order && summary(mode.order.data)}
          {mode.order && ` · ${display(mode.order.data.startsAt)} bis ${display(mode.order.data.endsAt)}`}.
          Der bisherige Plan gilt bis zum neuen Beginn. Der neue Beginn ist zugleich der Intervallanker; bitte bewusst wählen.</p>}
        <label>Medikament<input required maxLength={255} value={form.name} onChange={e => setForm({ ...form, name: e.target.value })} /></label>
        <label>Dosis<input required inputMode="decimal" value={form.dosage} onChange={e => setForm({ ...form, dosage: e.target.value })} /></label>
        <label>Einheit<input required maxLength={80} value={form.unit} onChange={e => setForm({ ...form, unit: e.target.value })} /></label>
        <label>Art der Anwendung<input required maxLength={255} value={form.application} onChange={e => setForm({ ...form, application: e.target.value })} /></label>
        <label>Intervall in Minuten<input type="number" min="1" max="525600" required value={form.intervalMinutes} onChange={e => setForm({ ...form, intervalMinutes: Number(e.target.value) })} /></label>
        <label>Beginn und Intervallanker<input type="datetime-local" lang="de-DE" title="Format TT.MM.JJJJ und HH:MM" required value={form.startsAt} onChange={e => setForm({ ...form, startsAt: e.target.value })} /></label>
        <OffsetChoice label="Beginn" value={offsets.startsAt}
          onChange={value => setOffsets({ ...offsets, startsAt: value })} />
        <label>Ende<input type="datetime-local" lang="de-DE" title="Format TT.MM.JJJJ und HH:MM" required value={form.endsAt} onChange={e => setForm({ ...form, endsAt: e.target.value })} /></label>
        <OffsetChoice label="Ende" value={offsets.endsAt}
          onChange={value => setOffsets({ ...offsets, endsAt: value })} />
        <label>Kontextgewicht in Gramm (optional)<input type="number" min="1" max="100000" value={form.weightGramsContext ?? ''} onChange={e => setForm({ ...form, weightGramsContext: e.target.value ? Number(e.target.value) : null })} /></label>
        <p>Planvorschau: {previewTimes(form, offsets.startsAt, offsets.endsAt).length
          ? `${previewTimes(form, offsets.startsAt, offsets.endsAt).join(' · ')} (erste bis zu drei Fälligkeiten)`
          : 'Gültigen Beginn, Ende und Intervall wählen'}.</p>
      </>}
      {(mode.kind === 'event' || mode.kind === 'correction') && <>
        <label>Status<select value={eventStatus} onChange={e => setEventStatus(e.target.value)}>
          {Object.entries(statuses).map(([key, label]) => <option key={key} value={key}>{label}</option>)}</select></label>
        <label>Zeitpunkt<input type="datetime-local" lang="de-DE" title="Format TT.MM.JJJJ und HH:MM" required value={at} onChange={e => setAt(e.target.value)} /></label>
        <OffsetChoice label="Zeitpunkt" value={offsets.at}
          onChange={value => setOffsets({ ...offsets, at: value })} />
      </>}
      <label>Grund{medicationReasonRequired(mode.kind, eventStatus) ? ' *' : ' (optional)'}
        <input required={medicationReasonRequired(mode.kind, eventStatus)} maxLength={500}
          value={form.reason} onChange={e => setForm({ ...form, reason: e.target.value })} /></label>
      </fieldset>
      <MedicationSubmitFeedback error={formError} pending={pending} saving={saving}
        buttonDisplayMode={buttonDisplayMode}
        retry={() => { if (pending) void send(pending.payload, pending.warnings); }} edit={() => setPending(null)}
        cancel={<IconButton icon="close" className="ghost form-sheet-cancel-action"
          mode={buttonDisplayMode} label="Abbrechen" disabled={saving} onClick={event => {
          event.currentTarget.closest('.form-sheet')
            ?.querySelector<HTMLButtonElement>('.form-sheet-close')?.click();
        }} />} />
    </form></FormSheet>}
  </section>;
}
