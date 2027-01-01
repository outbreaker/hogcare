import { useEffect, useRef, useState, type FormEvent } from 'react';
import './history.css';
import WeightChart, {
  mergeIntakeWeight, type IntakeWeight, type WeightPoint,
} from './WeightChart';
import FormSheet from '../../FormSheet';
import IconButton, { type ButtonDisplayMode } from '../../IconButton';
import { berlinDateTimeInput, formatGermanDateTime } from '../../date-time';
import { HISTORY_OPEN_EVENT, HISTORY_PERIOD_EVENT } from '../cases/case-navigation.js';
import {
  ImagePicker, LinkedAttachments, linkedImagesError, uploadLinkedImages,
  type PendingImage,
} from '../attachments/CaseAttachments';

type EntryType = 'weight' | 'feeding' | 'observation' | 'urine' | 'feces' | 'cleaning';
type Kind = 'normal' | 'correction' | 'void';
type Entry = {
  id: number; entryType: EntryType; entryKind: Kind; occurredAt: string;
  recordedAt: string; authorDisplayName: string | null; phase: string | null;
  weightGrams: number | null; foodText: string | null; amountValue: string | null;
  amountUnit: string | null; excretionStatus: string | null; note: string | null;
  correctsEntryId: number | null; correctionReason: string | null;
  supersededById: number | null; supersededByKind?: string | null;
  supersededByAuthor?: string | null; supersededByRecordedAt?: string | null;
  supersededByReason?: string | null; isHead: boolean; isEffective: boolean;
  canAttachImages?: boolean;
};
type Cursor = { cursorOccurredAt: string; cursorId: number };
type Draft = {
  occurredAt: string; weightGrams: string; foodText: string; amountValue: string;
  amountUnit: string; excretionStatus: string; note: string; correctionReason: string;
};
const labels: Record<EntryType, string> = {
  weight: 'Gewicht', feeding: 'Fütterung', observation: 'Beobachtung', urine: 'Urin', feces: 'Kot', cleaning: 'Säubern',
};
const phases: Record<string, string> = {
  station: 'Station', innen: 'Innenpflege', aussen: 'Außenpflege',
  innenpflege: 'Innenpflege', aussenpflege: 'Außenpflege',
};
const statuses: Record<string, string> = { normal: 'Normal', auffaellig: 'Auffällig', keine: 'Keine' };
const units: Record<string, string> = { g: 'g', ml: 'ml', stueck: 'Stück' };

// Erlaubte Erfassungsarten je Rolle (Mehrfachrollen = Union):
// Station/Päppler alle, Tierarzt nur Beobachtung, Labor/ohne
// passende Rolle keine. Serverseitige Prüfung bleibt maßgeblich.
export function historyEntryTypes(roles: string[]): EntryType[] {
  const stationOrCarer = roles.some(role =>
    ['admin', 'stationsleitung', 'stationspersonal',
      'innenpaeppler', 'aussenpaeppler'].includes(role));
  return (Object.keys(labels) as EntryType[]).filter(type =>
    stationOrCarer || (roles.includes('tierarzt') && type === 'observation'));
}

function berlinNow() {
  return berlinDateTimeInput();
}

// Zeitraum nach dem Speichern: nur erweitern, wenn der aktive
// Zeitraum den Eintrag nicht abdeckt. „Alle Einträge“ ('') deckt
// alles ab und wird nie auf einen kleineren Zeitraum zurückgesetzt;
// ein größerer aktiver Zeitraum wird ebenfalls nicht verengt.
export function periodAfterSave(periodDays: string, covering: string): string {
  if (periodDays === '') return '';
  if (covering === '') return '';
  return Number(covering) > Number(periodDays) ? covering : periodDays;
}
// Neueste oben (#215): Ereigniszeit absteigend, bei gleicher Zeit
// später erfasst (höhere ID) zuerst. Der Server liefert bereits so
// (Cursor-Pagination); die Sortierung hier hält die Anzeige auch
// bei Filtern/Zeitraum konsistent, ohne die Reihenfolge zu ändern.
export function sortHistoryEntries<T extends { occurredAt: string; id: number }>(
  entries: T[],
): T[] {
  return [...entries].sort((a, b) =>
    b.occurredAt.localeCompare(a.occurredAt) || b.id - a.id);
}

// Ungültig/nicht aktuell = nicht wirksam: ersetzt (Korrektur oder
// Ungültig-Markierung) oder selbst eine Ungültig-Markierung.
// Solche Einträge sind eingeklappt und abgehoben (#215), bleiben
// aber auffindbar und (als Kettenkopf) wiederherstellbar.
export function isInvalidHistoryEntry(
  entry: { isEffective: boolean },
): boolean {
  return !entry.isEffective;
}

const formatTime = (value: string) => formatGermanDateTime(value, { fallback: value });
function newKey() {
  if (typeof crypto !== 'undefined' && 'randomUUID' in crypto) return crypto.randomUUID();
  if (typeof crypto !== 'undefined' && 'getRandomValues' in crypto) {
    return Array.from((crypto as Crypto).getRandomValues(new Uint8Array(16)), (b: number) => b.toString(16).padStart(2, '0')).join('');
  }
  return `history-${Date.now()}-${Math.random().toString(36).slice(2)}-${Math.random().toString(36).slice(2)}`;
}
function emptyDraft(entry?: Entry): Draft {
  return {
    occurredAt: entry?.occurredAt.slice(0, 16) ?? berlinNow(),
    weightGrams: entry?.weightGrams?.toString() ?? '', foodText: entry?.foodText ?? '',
    amountValue: entry?.amountValue?.replace('.', ',') ?? '', amountUnit: entry?.amountUnit ?? '',
    excretionStatus: entry?.excretionStatus ?? '', note: entry?.note ?? '', correctionReason: '',
  };
}
function valueText(entry: Entry) {
  if (entry.entryKind === 'void') return 'Als ungültig markiert';
  const value = entry.entryType === 'weight' ? `${entry.weightGrams} g`
    : entry.entryType === 'feeding' ? [entry.foodText, entry.amountValue && `${entry.amountValue.replace('.', ',')} ${units[entry.amountUnit ?? ''] ?? ''}`].filter(Boolean).join(' · ')
    : entry.entryType === 'urine' || entry.entryType === 'feces' ? statuses[entry.excretionStatus ?? ''] ?? '–'
    : '';
  return [value, entry.note].filter(Boolean).join(' · ');
}

// Gewichtskurve und Verlauf gehören in den Pflege-Tab (#207).
// Nach dem Speichern/Konflikt-Reload im Verlauf meldet HistoryView
// die Änderung, damit die Kurve ohne Seitenwechsel aktuell wird
// (alle Panels bleiben gemountet). Nur Fall-/Vereinsreferenz,
// keine Personendaten. Erfassungs-Buttons stehen in der
// Aktionsleiste (CasesView); sie öffnen das Formular hier über
// HISTORY_OPEN_EVENT (case-navigation.js).
const HISTORY_CHANGED_EVENT = 'hogcare:case-history-changed';
function notifyHistoryChanged(tenantId: number, caseId: number) {
  window.dispatchEvent(new CustomEvent(HISTORY_CHANGED_EVENT,
    { detail: { tenantId, caseId } }));
}

export function WeightCurveOverview({ tenantId, caseId, intakeWeight }: {
  tenantId: number; caseId: number;
  // Aufnahmegewicht aus den Fall-Stammdaten (#205): erster,
  // gekennzeichneter Punkt in Kurve und Liste. Korrektur der
  // Stammdaten lädt das Fall-Detail neu und damit diesen Wert;
  // Korrektur/Void von Wiegeeinträgen lädt die Kurve über
  // HISTORY_CHANGED_EVENT neu (nur wirksame Einträge).
  intakeWeight?: IntakeWeight;
}) {
  const [weights, setWeights] = useState<WeightPoint[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(false);
  const alive = useRef(true);
  const request = useRef(0);

  async function loadWeights() {
    // Alle Seiten wirksamer Gewichte (Cursor), gedeckelt bei 1000 Werten.
    const generation = ++request.current;
    setLoading(true);
    setError(false);
    const collected: WeightPoint[] = [];
    let next: Cursor | null = null;
    try {
      for (let page = 0; page < 10; page++) {
        const params = new URLSearchParams({
          tenantId: String(tenantId), caseId: String(caseId),
          type: 'weight', effectiveOnly: '1', sort: 'asc', limit: '100',
        });
        if (next) {
          params.set('cursorOccurredAt', next.cursorOccurredAt);
          params.set('cursorId', String(next.cursorId));
        }
        const response = await fetch(`api/case-history.php?${params}`);
        if (!response.ok) throw new Error('weights load failed');
        const data = await response.json().catch(() => ({}));
        for (const entry of data.entries ?? []) {
          if (entry.weightGrams !== null) {
            collected.push({ occurredAt: entry.occurredAt, weightGrams: entry.weightGrams });
          }
        }
        next = data.nextCursor;
        if (!next) break;
      }
      if (alive.current && generation === request.current) setWeights(collected);
    } catch {
      // Kein falscher Leerzustand: Fehler zeigen statt Teilkurve/„keine Einträge“.
      if (alive.current && generation === request.current) { setWeights([]); setError(true); }
    } finally {
      if (alive.current && generation === request.current) setLoading(false);
    }
  }
  const loadRef = useRef(loadWeights);
  loadRef.current = loadWeights;

  useEffect(() => {
    alive.current = true;
    void loadRef.current();
    const onChanged = (event: Event) => {
      const detail = (event as CustomEvent<{ tenantId: number; caseId: number }>).detail;
      if (detail?.tenantId === tenantId && detail?.caseId === caseId) {
        void loadRef.current();
      }
    };
    window.addEventListener(HISTORY_CHANGED_EVENT, onChanged);
    return () => {
      alive.current = false;
      request.current += 1;
      window.removeEventListener(HISTORY_CHANGED_EVENT, onChanged);
    };
  }, [tenantId, caseId]);

  if (error) {
    return <section className="history-chart" aria-label="Gewichtskurve">
      <h4>Gewichtskurve</h4>
      <p className="error" role="alert">Gewichtskurve konnte nicht geladen werden.</p>
      <button type="button" className="ghost"
        onClick={() => void loadWeights()}>Erneut laden</button>
    </section>;
  }
  return <WeightChart
    points={mergeIntakeWeight(weights, intakeWeight ?? null)}
    loading={loading} />;
}

export default function HistoryView({ tenantId, caseId, closed, roles, csrfToken, onCsrfToken, buttonDisplayMode }: {
  tenantId: number; caseId: number; closed: boolean; roles: string[]; csrfToken: string;
  onCsrfToken: (token: string) => void; buttonDisplayMode?: ButtonDisplayMode;
}) {
  const [entries, setEntries] = useState<Entry[]>([]);
  const [cursor, setCursor] = useState<Cursor | null>(null);
  const [filter, setFilter] = useState('');
  // Zeitraumfilter (#207): Default letzte 5 Tage, aktiver Zeitraum
  // sichtbar und änderbar (14/30 Tage, alle). Seiten werden
  // automatisch nachgeladen, bis der Zeitraum vollständig ist.
  const [periodDays, setPeriodDays] = useState('5');
  // Aktiven Zeitraum ans Menüband melden (#162), auch beim Mount
  // und nach Erweiterung durch Speichern.
  useEffect(() => {
    window.dispatchEvent(new CustomEvent(HISTORY_PERIOD_EVENT,
      { detail: { tenantId, caseId, periodDays } }));
  }, [tenantId, caseId, periodDays]);
  const [periodIncomplete, setPeriodIncomplete] = useState(false);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [form, setForm] = useState<{ type: EntryType; kind: Kind; target?: Entry } | null>(null);
  const [draft, setDraft] = useState<Draft>(() => emptyDraft());
  const [initialDraft, setInitialDraft] = useState<Draft>(() => emptyDraft());
  const [formError, setFormError] = useState('');
  // Bilder an Beobachtungen: Eintrag schon gespeichert, Bilder
  // noch offen -> Retry laedt nur den Rest, kein Duplikat.
  const [images, setImages] = useState<PendingImage[]>([]);
  const [createdEntryId, setCreatedEntryId] = useState<number | null>(null);
  const [fields, setFields] = useState<Record<string, string>>({});
  const [saving, setSaving] = useState(false);
  const [uncertain, setUncertain] = useState(false);
  // Aufgeklappte ungültige Einträge (#215); Standard eingeklappt.
  const [expandedInvalid, setExpandedInvalid] = useState<number[]>([]);
  // Ziel einer angeklickten Referenz (#215, z. B. „ersetzt durch
  // #…"): wird angesprungen, sobald der Eintrag sichtbar ist.
  const [jumpTargetId, setJumpTargetId] = useState<number | null>(null);
  // Spiegel als Ref: Der Filter-Effekt unten muss das Sprungziel
  // synchron kennen, wenn jumpToEntry den Art-Filter aufhebt,
  // damit sein Reload ebenfalls nur bis zum Ziel lädt
  // (stopAtEntryId) statt den ganzen Verlauf zu holen.
  const jumpTargetRef = useRef<number | null>(null);
  const setJumpTarget = (id: number | null) => {
    jumpTargetRef.current = id;
    setJumpTargetId(id);
  };
  const alive = useRef(true);
  const request = useRef(0);
  const savingRef = useRef(false);
  const pending = useRef<{ payload: string; key: string } | null>(null);
  const types = historyEntryTypes(roles);

  useEffect(() => {
    alive.current = true;
    return () => { alive.current = false; request.current += 1; };
  }, []);

  const entryTime = (entry: Entry) =>
    entry.occurredAt.replace('T', ' ').slice(0, 16);
  const cutoffFor = (days: string) => {
    if (!days) return '';
    const now = new Date(`${berlinNow()}:00Z`);
    now.setUTCDate(now.getUTCDate() - Number(days));
    return now.toISOString().slice(0, 16).replace('T', ' ');
  };
  // Zeitraum vollständig? Begrenzt: ältester Eintrag vor Cutoff
  // (weitere Seiten sind per Sortierung nur älter) oder kein
  // Cursor. „Alle“: erst ohne Cursor vollständig.
  const periodComplete = (list: Entry[], nextCursor: Cursor | null,
    days: string) => !nextCursor
    || (days !== '' && list.length > 0
      && entryTime(list[list.length - 1]) < cutoffFor(days));

  async function load(next: Cursor | null = null, days = periodDays,
    existing: Entry[] = [], typeFilter = filter,
    stopAtEntryId: number | null = null) {
    const generation = ++request.current;
    // Jeder Load ohne Sprungziel (Speichern-/Konflikt-Reload,
    // Retry, manueller Filterwechsel) verwirft ein ausstehendes
    // Sprungziel, statt es haengen oder spaet feuern zu lassen.
    if (stopAtEntryId === null) setJumpTarget(null);
    setLoading(true);
    setError('');
    let list = next ? existing : [];
    let pageCursor: Cursor | null = next;
    let pages = 0;
    try {
      do {
        const params = new URLSearchParams({
          tenantId: String(tenantId), caseId: String(caseId), limit: '100',
        });
        if (typeFilter) params.set('type', typeFilter);
        if (pageCursor) {
          params.set('cursorOccurredAt', pageCursor.cursorOccurredAt);
          params.set('cursorId', String(pageCursor.cursorId));
        }
        const response = await fetch(`api/case-history.php?${params}`);
        const data = await response.json().catch(() => ({}));
        if ((response.status === 403 || response.status === 404) && alive.current && generation === request.current) {
          setEntries([]); setCursor(null); setForm(null);
        }
        if (!response.ok) throw new Error(response.status === 404 || response.status === 403
          ? 'Verlauf nicht gefunden oder keine Berechtigung.' : data.error || 'Verlauf konnte nicht geladen werden.');
        if (!alive.current || generation !== request.current) return;
        list = [...list, ...data.entries];
        pageCursor = data.nextCursor;
        pages += 1;
      // Beim Referenz-Sprung nur Seiten laden, bis der
      // Zieleintrag da ist, statt den gesamten Verlauf zu holen.
      } while (!periodComplete(list, pageCursor, days) && pages < 100
        && !(stopAtEntryId !== null
          && list.some(entry => entry.id === stopAtEntryId)));
      setEntries(list);
      setCursor(pageCursor);
      setPeriodIncomplete(!periodComplete(list, pageCursor, days));
      // Sprungziel trotz Nachladen nicht gefunden (kein Cursor
      // mehr oder 100-Seiten-Deckel erreicht): Sprung verwerfen
      // und melden, statt ihn ausstehend zu lassen, bis ein
      // späteres Laden unerwartet scrollt.
      if (stopAtEntryId !== null
        && jumpTargetRef.current === stopAtEntryId
        && !list.some(entry => entry.id === stopAtEntryId)) {
        setJumpTarget(null);
        setNotice(pageCursor
          ? 'Der referenzierte Eintrag ist in den bisher geladenen Einträgen nicht enthalten. Bitte weitere Einträge laden und die Referenz erneut anklicken.'
          : 'Der referenzierte Eintrag wurde nicht gefunden.');
      }
    } catch (e) {
      if (alive.current && generation === request.current) {
        // Ladefehler beim Sprung-Nachladen: Sprung verwerfen,
        // der Fehler wird unten gemeldet; die Referenz kann
        // danach erneut angeklickt werden.
        if (stopAtEntryId !== null
          && jumpTargetRef.current === stopAtEntryId
          && !list.some(entry => entry.id === stopAtEntryId)) {
          setJumpTarget(null);
        }
        setError(e instanceof Error ? e.message : 'Verlauf konnte nicht geladen werden.');
        if (!next) { setEntries([]); setCursor(null); }
        else if (list.length > existing.length) {
          setEntries(list); setCursor(pageCursor);
          setPeriodIncomplete(!periodComplete(list, pageCursor, days));
        }
      }
    } finally {
      if (alive.current && generation === request.current) setLoading(false);
    }
  }
  // Filterwechsel lädt neu. Hebt ein Referenz-Sprung den
  // Art-Filter auf, trägt dieser Reload das Sprungziel als
  // stopAtEntryId und lädt nur Seiten bis zum Zieleintrag;
  // manueller Filterwechsel verwirft das Ziel vorher (Ref null).
  useEffect(() => {
    setEntries([]); setCursor(null);
    void load(null, periodDays, [], filter, jumpTargetRef.current);
    // periodDays nur als Ladeparameter des Filterwechsels;
    // Zeitraumwechsel lädt gesondert im Select-Handler.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [tenantId, caseId, filter]);

  // Öffnen aus der Pflege-Aktionsleiste (#207), nur eigene
  // Fall-/Vereinsreferenz und erlaubte Art.
  const openRef = useRef<(type: EntryType) => void>(() => {});
  useEffect(() => {
    const onOpen = (event: Event) => {
      const detail = (event as CustomEvent<{ tenantId: number; caseId: number; type: EntryType }>).detail;
      if (detail?.tenantId === tenantId && detail?.caseId === caseId
        && types.includes(detail.type)) openRef.current(detail.type);
    };
    window.addEventListener(HISTORY_OPEN_EVENT, onOpen);
    return () => window.removeEventListener(HISTORY_OPEN_EVENT, onOpen);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [tenantId, caseId, roles.join(',')]);

  function open(type: EntryType, kind: Kind = 'normal', target?: Entry) {
    setImages([]); setCreatedEntryId(null);
    setForm({ type, kind, target });
    const initial = emptyDraft(target);
    setDraft(initial);
    setInitialDraft(initial);
    setFormError('');
    setFields({});
    setError('');
    setNotice('');
    setUncertain(false);
    pending.current = null;
  }
  openRef.current = (type: EntryType) => { if (!closed) open(type); };
  function change(field: keyof Draft, value: string) {
    setDraft(previous => ({ ...previous, [field]: value }));
    setFields(previous => ({ ...previous, [field]: '' }));
    pending.current = null;
  }
  async function submit(event: FormEvent) {
    event.preventDefault();
    if (!form || savingRef.current) return;
    const withImages = form.type === 'observation' && form.kind !== 'void';
    if (withImages) {
      const invalid = linkedImagesError(images);
      if (invalid) { setFormError(invalid); return; }
    }
    if (createdEntryId !== null) {
      // Beobachtung ist gespeichert, nur Bilder erneut hochladen.
      savingRef.current = true; setSaving(true); setFormError('');
      try {
        await uploadLinkedImages({
          tenantId, caseId, link: { historyEntryId: createdEntryId },
          images, csrfToken, onCsrfToken,
          onUploaded: uploaded => setImages(previous =>
            previous.filter(item => item.key !== uploaded.key)),
        });
        if (!alive.current) return;
        setImages([]); setCreatedEntryId(null); setForm(null);
        setNotice('Eintrag gespeichert.');
        await load(); notifyHistoryChanged(tenantId, caseId);
      } catch (e) {
        if (alive.current) {
          setFormError('Die Beobachtung ist gespeichert, aber nicht alle '
            + 'Bilder konnten hochgeladen werden. '
            + (e instanceof Error ? e.message : '')
            + ' Bitte erneut hochladen oder das Formular schließen; '
            + 'die Bilder lassen sich auch an der Beobachtung ergänzen.');
        }
      } finally {
        savingRef.current = false;
        if (alive.current) setSaving(false);
      }
      return;
    }
    const payload: Record<string, string | number> = {
      tenantId, caseId, entryType: form.type, entryKind: form.kind,
    };
    if (form.kind !== 'void') payload.occurredAt = draft.occurredAt;
    if (form.target) {
      payload.correctsEntryId = form.target.id;
      payload.correctionReason = draft.correctionReason;
    }
    if (form.kind !== 'void') {
      if (form.type === 'weight') payload.weightGrams = draft.weightGrams;
      if (form.type === 'feeding') {
        payload.foodText = draft.foodText;
        if (draft.amountValue) payload.amountValue = draft.amountValue;
        if (draft.amountUnit) payload.amountUnit = draft.amountUnit;
      }
      if (form.type === 'urine' || form.type === 'feces') payload.excretionStatus = draft.excretionStatus;
      if (draft.note || form.type === 'observation') payload.note = draft.note;
    }
    const fingerprint = JSON.stringify(payload);
    if (!pending.current || pending.current.payload !== fingerprint) pending.current = { payload: fingerprint, key: newKey() };
    savingRef.current = true;
    setSaving(true);
    setFormError('');
    setFields({});
    try {
      const body = JSON.stringify({ ...payload, idempotencyKey: pending.current.key });
      const send = (token: string) => fetch('api/case-history.php', {
        method: 'POST', headers: { 'Content-Type': 'application/json', 'X-HogCare-Request': '1', 'X-CSRF-Token': token },
        body,
      });
      let response = await send(csrfToken);
      let data = await response.json().catch(() => ({}));
      if (response.status === 403 && data.code === 'csrf_invalid') {
        const me = await fetch('api/me.php');
        const fresh = me.ok ? await me.json().catch(() => null) : null;
        if (fresh?.csrfToken && alive.current) {
          onCsrfToken(fresh.csrfToken);
          response = await send(fresh.csrfToken);
          data = await response.json().catch(() => ({}));
        }
      }
      if (!response.ok) {
        if (!alive.current) return;
        if (response.status >= 500) setUncertain(true);
        if (response.status === 404) { setEntries([]); setCursor(null); }
        if (response.status === 409) {
          // Entwurf bleibt im Formular erhalten, kein stiller Verlust.
          pending.current = null;
          await load();
          notifyHistoryChanged(tenantId, caseId);
          if (alive.current) setFormError('Konflikt: Der Eintrag wurde möglicherweise bereits geändert. Der Verlauf wurde neu geladen, Ihr Entwurf bleibt erhalten.');
          return;
        }
        setFields(data.fields || {});
        throw new Error(data.code === 'csrf_invalid' ? 'Die Sitzung muss erneut angemeldet werden.'
          : response.status === 403 ? 'Keine Berechtigung für diese Aktion.'
          : response.status === 404 ? 'Fall oder Eintrag nicht gefunden oder keine Berechtigung.'
          : data.error || 'Eintrag konnte nicht gespeichert werden.');
      }
      if (!alive.current) return;
      pending.current = null;
      setUncertain(false);
      if (withImages && images.length > 0) {
        const entryId = Number(data.entry?.id);
        if (Number.isSafeInteger(entryId) && entryId > 0) {
          try {
            await uploadLinkedImages({
              tenantId, caseId, link: { historyEntryId: entryId },
              images, csrfToken, onCsrfToken,
              onUploaded: uploaded => setImages(previous =>
                previous.filter(item => item.key !== uploaded.key)),
            });
            setImages([]);
          } catch (uploadError) {
            if (!alive.current) return;
            setCreatedEntryId(entryId);
            setFormError('Die Beobachtung ist gespeichert, aber nicht alle '
              + 'Bilder konnten hochgeladen werden. '
              + (uploadError instanceof Error ? uploadError.message : '')
              + ' Bitte erneut hochladen oder das Formular schließen; '
              + 'die Bilder lassen sich auch an der Beobachtung ergänzen.');
            await load(); notifyHistoryChanged(tenantId, caseId);
            return;
          }
        }
      }
      setForm(null);
      // Rückdatierter Eintrag darf nicht unsichtbar verschwinden:
      // Zeitraum ggf. so erweitern, dass er enthalten ist.
      const savedAt = (form.kind === 'void'
        ? form.target?.occurredAt ?? '' : draft.occurredAt)
        .replace('T', ' ').slice(0, 16);
      const covering = ['5', '14', '30', ''].find(days =>
        !days || savedAt >= cutoffFor(days)) ?? '';
      const nextPeriod = periodAfterSave(periodDays, covering);
      const expanded = nextPeriod !== periodDays;
      if (expanded) setPeriodDays(nextPeriod);
      setNotice(expanded
        ? 'Eintrag gespeichert. Der Zeitraum wurde erweitert, damit der Eintrag sichtbar ist.'
        : 'Eintrag gespeichert.');
      await load(null, nextPeriod);
      notifyHistoryChanged(tenantId, caseId);
    } catch (e) {
      if (alive.current) {
        if (e instanceof TypeError) setUncertain(true);
        setFormError(e instanceof Error && !(e instanceof TypeError) ? e.message : 'Die Verbindung wurde unterbrochen. Der Eintrag könnte bereits gespeichert sein.');
      }
    } finally {
      savingRef.current = false;
      if (alive.current) setSaving(false);
    }
  }

  const periodCutoff = cutoffFor(periodDays);
  const visibleEntries = sortHistoryEntries(periodCutoff
    ? entries.filter(entry => entryTime(entry) >= periodCutoff)
    : entries);
  const invalidCount = visibleEntries.filter(isInvalidHistoryEntry).length;
  const entryById = new Map(entries.map(entry => [entry.id, entry]));

  // Klickbare Referenz (#215): zum referenzierten Eintrag
  // springen. Ist er durch Zeitraum/Art-Filter oder noch nicht
  // geladene Seiten verborgen, werden Filter/Zeitraum erweitert
  // bzw. Seiten nachgeladen, statt ins Leere zu zeigen; ein
  // ungültiges Ziel wird aufgeklappt. Der eigentliche Sprung
  // (Scrollen + Fokus) läuft im Effekt unten, sobald das Ziel
  // sichtbar gerendert ist.
  function jumpToEntry(id: number) {
    setJumpTarget(id);
    setNotice('');
    if (visibleEntries.some(entry => entry.id === id)) return;
    const loadedTarget = entryById.get(id);
    if (loadedTarget) {
      // Nur auf den kleinsten abdeckenden Zeitraum erweitern
      // statt immer auf „Alle“; „Alle“ bleibt „Alle“.
      const covering = ['5', '14', '30', ''].find(days =>
        !days || entryTime(loadedTarget) >= cutoffFor(days)) ?? '';
      if (periodDays !== '') setPeriodDays(periodAfterSave(periodDays, covering));
    } else {
      setPeriodDays('');
    }
    if (filter && (!loadedTarget || loadedTarget.entryType !== filter)) {
      // Ziel kann eine andere Eintragsart haben: Art-Filter
      // aufheben. Den Reload macht allein der Filter-Effekt,
      // der das Sprungziel per Ref als stopAtEntryId kennt und
      // nur Seiten bis zum Zieleintrag lädt; ein zweiter Load
      // hier würde per Generation verworfen bzw. den ganzen
      // Verlauf holen.
      setFilter('');
    } else if (!loadedTarget && cursor) {
      void load(cursor, '', entries, filter, id);
    }
  }
  useEffect(() => {
    if (jumpTargetId === null) return;
    const target = visibleEntries.find(entry => entry.id === jumpTargetId);
    if (!target) {
      // Ziel existiert nicht (mehr) in diesem Verlauf: Sprung
      // verwerfen, statt später unerwartet auszulösen.
      if (!loading && !cursor && periodDays === '' && filter === '') {
        setJumpTarget(null);
        setNotice('Der referenzierte Eintrag wurde nicht gefunden.');
      }
      return;
    }
    if (form !== null) {
      // Formular waehrend des Nachladens geoeffnet: nicht hinter
      // dem Overlay scrollen oder Fokus aus dem Formular stehlen.
      setJumpTarget(null);
      setNotice('Der Sprung zum referenzierten Eintrag wurde abgebrochen, weil ein Formular geöffnet wurde. Bitte die Referenz erneut anklicken.');
      return;
    }
    if (isInvalidHistoryEntry(target)
      && !expandedInvalid.includes(target.id)) {
      setExpandedInvalid(previous => previous.includes(target.id)
        ? previous : [...previous, target.id]);
      return;
    }
    const element = document.getElementById(`history-entry-${target.id}`);
    if (element && !element.checkVisibility()) {
      // Tab waehrend des Nachladens gewechselt: Sprung nicht
      // unsichtbar verbrauchen oder Fokus stehlen, sondern
      // abbrechen und melden; Referenz erneut anklickbar.
      setJumpTarget(null);
      setNotice('Der Sprung zum referenzierten Eintrag wurde abgebrochen, weil der Pflege-Tab verlassen wurde. Bitte die Referenz erneut anklicken.');
      return;
    }
    if (element) {
      const reducedMotion = window.matchMedia(
        '(prefers-reduced-motion: reduce)').matches;
      element.scrollIntoView({
        behavior: reducedMotion ? 'auto' : 'smooth', block: 'center',
      });
      element.focus({ preventScroll: true });
    }
    setJumpTarget(null);
    // visibleEntries wird je Render neu abgeleitet; die
    // Abhängigkeiten decken alle Änderungen ab, die ein Ziel
    // sichtbar machen oder aufklappen können.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [jumpTargetId, entries, periodDays, filter, expandedInvalid,
    loading, cursor, form]);
  // Waehrend Laden/Speichern/offenem Formular keine Spruenge:
  // verhindert Doppelklick-Pagination und Spruenge gegen einen
  // laufenden Zeitraum-Load mit veraltetem Abschlusszustand.
  const entryReference = (id: number) => <button type="button"
    className="history-entry-reference"
    disabled={loading || saving || uncertain || form !== null}
    aria-label={`Zu Eintrag #${id} springen`}
    onClick={() => jumpToEntry(id)}>#{id}</button>;

  return <section className="history-view" aria-label="Verlauf">
    <h3>Verlauf</h3>
    {closed ? <p>Der Fall ist abgeschlossen. Der Verlauf ist nur lesbar.</p>
      : <p>Erfassen über die Buttons oben in der Pflege-Aktionsleiste.
        Die Berechtigung zum Erfassen und Korrigieren wird beim
        Speichern geprüft.</p>}
    {form && !closed && <FormSheet open
      title={form.kind === 'normal' ? `${labels[form.type]} erfassen` : form.kind === 'void' ? 'Eintrag ungültig markieren' : 'Eintrag korrigieren'}
      subtitle={form.target ? `Eintrag #${form.target.id} · ${labels[form.type]}. Das Original bleibt erhalten.` : 'Nach dem Speichern geht es zurück in die Fallakte.'}
      dirty={JSON.stringify(draft) !== JSON.stringify(initialDraft)
        || images.length > 0}
      busy={saving || uncertain} buttonDisplayMode={buttonDisplayMode}
      onClose={() => {
        setForm(null); setFormError(''); setImages([]);
        setCreatedEntryId(null);
      }}>
    <form className="history-form" onSubmit={submit}
      data-history-entry-type={form.type} data-history-entry-kind={form.kind}>
      {/* Nach Teilfehler ist der Eintrag schon angelegt: Felder
          sperren, sonst wuerden Aenderungen beim Bilder-Retry
          still verworfen. Bild-Picker bleibt bedienbar. */}
      <fieldset disabled={saving || uncertain} className="history-fields">
      {form.kind !== 'void' && <label>Datum und Uhrzeit (Berlin)
        <input type="datetime-local" lang="de-DE" title="Format TT.MM.JJJJ und HH:MM" required disabled={createdEntryId !== null} value={draft.occurredAt} onChange={e => change('occurredAt', e.target.value)} />
      </label>}
      {form.kind !== 'void' && form.type === 'weight' && <label>Gewicht in Gramm
        <input inputMode="numeric" required disabled={createdEntryId !== null} value={draft.weightGrams} onChange={e => change('weightGrams', e.target.value)} /></label>}
      {form.kind !== 'void' && form.type === 'feeding' && <>
        <label>Was wurde gefüttert?
          <input required maxLength={255} disabled={createdEntryId !== null} value={draft.foodText} onChange={e => change('foodText', e.target.value)} /></label>
        <label>Menge (optional)
          <input inputMode="decimal" disabled={createdEntryId !== null} value={draft.amountValue} onChange={e => change('amountValue', e.target.value)} /></label>
        <label>Einheit
          <select disabled={createdEntryId !== null} value={draft.amountUnit} onChange={e => change('amountUnit', e.target.value)}>
            <option value="">Bitte wählen</option><option value="g">g</option>
            <option value="ml">ml</option><option value="stueck">Stück</option>
          </select></label>
      </>}
      {form.kind !== 'void' && (form.type === 'urine' || form.type === 'feces') && <label>Angabe
        <select required disabled={createdEntryId !== null} value={draft.excretionStatus} onChange={e => change('excretionStatus', e.target.value)}>
          <option value="">Bitte wählen</option><option value="normal">Normal</option>
          <option value="auffaellig">Auffällig</option><option value="keine">Keine</option>
        </select></label>}
      {form.kind !== 'void' && <label>{form.type === 'observation' ? 'Beobachtung' : 'Notiz (optional)'}
        <textarea required={form.type === 'observation'} maxLength={2000} disabled={createdEntryId !== null}
          value={draft.note} onChange={e => change('note', e.target.value)} /></label>}
      {form.kind !== 'normal' && <label>Grund
        <textarea required maxLength={500} disabled={createdEntryId !== null} value={draft.correctionReason} onChange={e => change('correctionReason', e.target.value)} /></label>}
      {form.kind !== 'void' && form.type === 'observation' &&
        <ImagePicker images={images} disabled={saving || uncertain}
          onChange={setImages} buttonDisplayMode={buttonDisplayMode} />}
      </fieldset>
      {formError && <p className="error" role="alert">{formError}</p>}
      {Object.values(fields).filter(Boolean).map((message, index) => <p className="error" role="alert" key={index}>{message}</p>)}
      {uncertain && <p role="alert">Der Speicherstand ist unklar. Wiederholen Sie die unveränderte Anfrage oder prüfen Sie den Verlauf, bevor Sie erneut erfassen.</p>}
      <div className="history-actions form-sheet-actions">
        <IconButton icon="save" type="submit" mode={buttonDisplayMode} disabled={saving}
          label={saving ? 'Speichern …' : createdEntryId !== null ? 'Bilder erneut hochladen' : 'Speichern'} />
        <IconButton icon="close" label="Abbrechen" mode={buttonDisplayMode}
          className="ghost form-sheet-cancel-action" disabled={saving || uncertain}
          onClick={event => {
            event.currentTarget.closest('.form-sheet')?.querySelector<HTMLButtonElement>('.form-sheet-close')?.click();
          }} />
        {uncertain && <IconButton icon="search" label="Verlauf prüfen" mode={buttonDisplayMode}
          alwaysText className="ghost" disabled={saving} onClick={() => {
            setForm(null); setUncertain(false); pending.current = null; void load();
          }} />}
      </div>
    </form></FormSheet>}
    {notice && <p role="status">{notice}</p>}
    {error && <p className="error" role="alert">{error}</p>}
    <label>Zeitraum
      <select id="history-period-filter" value={periodDays} disabled={loading || saving || uncertain}
        onChange={e => {
          const days = e.target.value;
          setJumpTarget(null);
          setPeriodDays(days);
          if (!periodComplete(entries, cursor, days)) {
            void load(cursor, days, entries);
          } else setPeriodIncomplete(false);
        }}>
        <option value="5">Letzte 5 Tage</option>
        <option value="14">Letzte 14 Tage</option>
        <option value="30">Letzte 30 Tage</option>
        <option value="">Alle Einträge</option>
      </select></label>
    <p role="status">Aktiver Zeitraum: {periodDays
      ? `letzte ${periodDays} Tage` : 'alle Einträge'}.
      {periodIncomplete && ' Weitere Einträge sind noch nicht geladen.'}</p>
    <label>Eintragsart filtern
      <select value={filter} disabled={loading || saving || uncertain} onChange={e => { setJumpTarget(null); setFilter(e.target.value); }}>
        <option value="">Alle Einträge</option>
        {(Object.keys(labels) as EntryType[]).map(type => <option value={type} key={type}>{labels[type]}</option>)}
      </select></label>
    {loading && <p role="status">Verlauf wird geladen …</p>}
    {!loading && !error && visibleEntries.length === 0 && <p>{entries.length === 0
      ? 'Noch keine Verlaufseinträge vorhanden.'
      : 'Keine Einträge im gewählten Zeitraum. Zeitraum erweitern.'}</p>}
    {invalidCount > 0 && <p role="status">Ungültige Einträge im gewählten Zeitraum: {invalidCount}
      {' '}(oben rechts per Symbol aufklappbar).</p>}
    <ol className="history-list">
      {visibleEntries.map(entry => {
        const invalid = isInvalidHistoryEntry(entry);
        const expanded = !invalid || expandedInvalid.includes(entry.id);
        const loaded = entry.supersededById
          ? entryById.get(entry.supersededById) : undefined;
        const superseding = entry.supersededById ? {
          entryKind: entry.supersededByKind ?? loaded?.entryKind,
          authorDisplayName: entry.supersededByAuthor ?? loaded?.authorDisplayName,
          recordedAt: entry.supersededByRecordedAt ?? loaded?.recordedAt,
          correctionReason: entry.supersededByReason ?? loaded?.correctionReason,
        } : undefined;
        // Kennzeichnung nicht nur über Farbe (#215): Ungültig bei
        // Ungültig-Markierung bzw. dadurch ersetztem Eintrag, sonst
        // Ersetzt (Korrektur) bzw. Nicht aktuell.
        const badge = entry.entryKind === 'void'
          || superseding?.entryKind === 'void' ? 'Ungültig'
          : superseding ? 'Ersetzt' : 'Nicht aktuell';
        const reason = superseding?.correctionReason ?? entry.correctionReason ?? null;
        const detailsId = `history-entry-${entry.id}-details`;
        return <li key={entry.id} id={`history-entry-${entry.id}`}
          tabIndex={-1}
          className={invalid ? 'history-entry history-entry--invalid'
            : 'history-entry history-entry--valid'}>
        <div className="history-entry-head">
          <strong>{labels[entry.entryType]} · {formatTime(entry.occurredAt)}</strong>
          {invalid && <span className="history-badge">{badge}</span>}
          {entry.isEffective && <span className="history-badge history-badge--current">Aktuell</span>}
          {/* Einklappen oben rechts in der Kopfzeile, immer Symbol;
              ungültige Einträge sind standardmäßig eingeklappt und
              zeigen dann nur Kopfzeile und Badge. */}
          {invalid && <IconButton icon={expanded ? 'collapse' : 'more'}
            label={expanded
              ? `Details zu Eintrag #${entry.id} ausblenden`
              : `Details zu Eintrag #${entry.id} anzeigen`}
            visibleLabel={expanded ? 'Details ausblenden' : 'Details anzeigen'}
            mode="icon" className="ghost history-entry-toggle"
            aria-expanded={expanded} aria-controls={detailsId}
            onClick={() => setExpandedInvalid(previous => expanded
              ? previous.filter(id => id !== entry.id)
              : [...previous, entry.id])} />}
        </div>
        {/* Details-Container wird immer gerendert, damit
            aria-controls auch eingeklappt auf ein vorhandenes
            Element zeigt; eingeklappt ist er per hidden
            versteckt (nicht fokussierbar, nicht vorgelesen). */}
        <div id={invalid ? detailsId : undefined}
          hidden={invalid && !expanded}>
        <p className={invalid ? 'history-entry-value--invalid' : undefined}>
          {invalid && entry.entryKind !== 'void'
            ? <s>{valueText(entry)}</s> : valueText(entry)}</p>
        {entry.entryType === 'observation' && entry.entryKind !== 'void' &&
          <LinkedAttachments tenantId={tenantId} caseId={caseId}
            link={{ historyEntryId: entry.id }}
            canAdd={!closed && entry.canAttachImages === true}
            label={`Beobachtung vom ${formatTime(entry.occurredAt)}`}
            csrfToken={csrfToken} onCsrfToken={onCsrfToken}
            buttonDisplayMode={buttonDisplayMode} />}
        <p>Von {entry.authorDisplayName || 'Unbekannt'} · erfasst {formatTime(entry.recordedAt)}
          {entry.phase ? ` · Phase: ${phases[entry.phase] ?? entry.phase}` : ''}</p>
        <p>{entry.entryKind === 'correction' && entry.correctsEntryId
            ? <>Korrektur von {entryReference(entry.correctsEntryId)}</>
            : entry.entryKind === 'void' && entry.correctsEntryId
            ? <>Ungültig-Markierung von {entryReference(entry.correctsEntryId)}</>
            : `Eintrag #${entry.id}`}
          {entry.supersededById
            ? <> · ersetzt durch {entryReference(entry.supersededById)}</> : ''}
          {entry.isEffective ? ' · aktuell' : ''}</p>
        {superseding && <p>{superseding.entryKind === 'void'
          ? 'Als ungültig markiert' : 'Ersetzt'} von
          {' '}{superseding.authorDisplayName || 'Unbekannt'}
          {superseding.recordedAt ? ` · erfasst ${formatTime(superseding.recordedAt)}` : ''}</p>}
        {reason && <p>Grund: {reason}</p>}
        {!closed && entry.isHead && types.includes(entry.entryType) && <div className="history-actions">
          <IconButton icon={entry.entryKind === 'void' ? 'retry' : 'edit'}
            label={entry.entryKind === 'void'
              ? `Eintrag #${entry.correctsEntryId} wiederherstellen`
              : `Eintrag #${entry.id} korrigieren`}
            visibleLabel={entry.entryKind === 'void' ? 'Wiederherstellen' : 'Korrigieren'}
            mode={buttonDisplayMode} className="ghost"
            alwaysText={entry.entryKind === 'void'}
            disabled={saving || uncertain}
            onClick={() => open(entry.entryType, 'correction', entry)} />
          {entry.entryKind !== 'void' && <IconButton icon="void"
            label={`Eintrag #${entry.id} ungültig markieren`}
            visibleLabel="Ungültig markieren"
            mode={buttonDisplayMode} className="ghost" alwaysText
            disabled={saving || uncertain}
            onClick={() => open(entry.entryType, 'void', entry)} />}
        </div>}
        </div>
      </li>;
      })}
    </ol>
    {error && !uncertain && <button type="button" className="ghost" disabled={loading || saving} onClick={() => void load()}>Verlauf neu laden</button>}
    {cursor && periodIncomplete && <button type="button" className="ghost" disabled={loading || saving || uncertain} onClick={() => void load(cursor, periodDays, entries)}>Weitere laden</button>}
  </section>;
}
