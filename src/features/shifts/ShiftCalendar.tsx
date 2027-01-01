import { useEffect, useRef, useState } from 'react';
import './shifts.css';
import FormSheet from '../../FormSheet';
import IconButton, { type ButtonDisplayMode } from '../../IconButton';
import {
  berlinTodayInput, formatGermanDate, formatGermanDayMonth,
  formatGermanTime, formatGermanWeekdayDate, formatGermanWeekdayShort,
} from '../../date-time';
import {
  absMinutes, addDays, berlinWallFromAbsMinutes, demandCoverage,
  demandDaySummary, demandTemplateActiveOn, demandTemplateHasOccurrence,
  demandTemplateMaxSimultaneous, demandTemplateOverlap,
  demandWindowDaySlice, demandWindowHasOpenDayGap, effectiveDemandWindows,
  filterShiftSlots, findShiftConflicts, intervalsOverlap, isLoadedDemandDate,
  isValidShiftDate, layoutShiftEntries, minutesOf,
  mondayOf, shiftDayEntries, shiftTimeRange, slotInterval, weekDays,
  type DemandCoverage, type DemandDaySummary, type DemandWindowDaySlice,
} from './shift-calendar.js';

// Wochenkalender (Issue #178): Default Woche Mo-So mit Zeitachse,
// optional Tag, Filter Station/Person/Luecken. Bedarf (#211):
// Wochen-Template (Wochentage frei waehlbar, auch mehrere) je
// Station mit Geltungszeitraum (Beginn-Datum/Enddatum, Enddatum
// standardmaessig heute, leer = ohne Begrenzung); einen einzelnen
// Tag abweichend festlegen geht nur im
// Kalender an der Bedarfszeile des Tages (kein Modus im Formular).
// Luecke nur bei
// Besetzung unter Min-Bedarf; nicht festgelegter Bedarf und 0/0
// (Kein Bedarf) sind neutral, ueber Max wird nur gekennzeichnet.
// Anlegen/Bearbeiten im FormSheet (#176), Ausgangswoche und Filter
// bleiben erhalten. Genau eine Person je Eintrag (weitere Personen
// bekommen einen eigenen Eintrag, auch zur gleichen Zeit); keine
// Das Detail ist nur Ansicht, geaendert wird im Formular.
// Serientermine (#212): taeglich/woechentlich bis Enddatum, Termine
// teilen eine seriesId; Bearbeiten/Loeschen einzeln, alle oder ab
// angeklicktem Tag. Mehrere Tage ohne Wiederholung erzeugen weiter
// unabhaengige Einzelschichten. Kein Tausch/iCal. Rechte unveraendert
// (canManage/canAssign kommen vom Server, Pruefung serverseitig).

type Station = { id: number; name: string; isActive?: boolean };
type Person = { membershipId: number; displayName: string; isActive?: boolean };
type DemandTemplate = {
  id: number; stationId: number; stationName: string; stationActive: boolean;
  weekday: number; startsOn: string | null; endsOn: string | null;
  startsAt: string; endsAt: string;
  minPersons: number; maxPersons: number; notes: string | null;
};
type DemandOverride = {
  id: number; stationId: number; stationName: string; stationActive: boolean;
  date: string; startsAt: string; endsAt: string;
  minPersons: number; maxPersons: number; notes: string | null;
};
type DemandOverrideDay = {
  stationId: number; stationName: string; stationActive: boolean; date: string;
};
type Shift = {
  id: number; seriesId: number | null; stationId: number; stationName: string; date: string; label: string;
  startsAt: string; endsAt: string; notes: string | null; capacity: number; occupied: number; free: number;
  isActive: boolean; stationActive: boolean; isPast: boolean; isJoined: boolean; canJoin: boolean; canLeave: boolean;
  participants: Person[];
};
type ShiftResponse = {
  viewerMembershipId: number; stations: Station[]; slots: Shift[]; members: Person[];
  canManage: boolean; canAssign: boolean; canDemand: boolean;
  demandTemplates: DemandTemplate[]; demandOverrides: DemandOverride[];
  demandOverrideDays: DemandOverrideDay[];
};
type DemandWindowDraft = {
  key: string; startsAt: string; endsAt: string;
  minPersons: string; maxPersons: string; notes: string;
};
type DemandForm = {
  mode: 'template' | 'override'; stationId: number | '';
  weekdays: number[]; date: string; editingTemplateId: number | null;
  startsOn: string; endsOn: string;
  startsAt: string; endsAt: string; minPersons: string; maxPersons: string;
  notes: string; windows: DemandWindowDraft[];
};
type ShiftScope = 'single' | 'all' | 'following';
type SlotForm = {
  stationId: number | ''; date: string; dates: string[]; notes: string;
  startsAt: string; endsAt: string; personId: string;
  repeat: 'none' | 'daily' | 'weekly'; seriesUntil: string; weekdays: number[];
  scope: ShiftScope;
};
type Confirmation = {
  title: string; description: string; danger?: boolean; series?: boolean;
  action: (scope: ShiftScope) => Promise<void>;
};
const WEEKDAY_LABELS = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
const WEEKDAY_NAMES = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'];
const isoWeekday = (date: string) => ((new Date(`${date}T12:00:00Z`).getUTCDay() + 6) % 7) + 1;
// Serientermine wie serverseitig (#212): Start bis Enddatum
// einschliesslich, woechentlich nur gewaehlte Wochentage.
function seriesDatesFor(form: SlotForm): string[] {
  if (form.repeat === 'none' || !form.date || !form.seriesUntil
    || form.seriesUntil < form.date) return [];
  const dates: string[] = [];
  for (let date = form.date; date <= form.seriesUntil; date = addDays(date, 1)) {
    if (form.repeat === 'daily' || form.weekdays.includes(isoWeekday(date))) {
      dates.push(date);
      if (dates.length > 366) break;
    }
  }
  return dates;
}

const HOUR_HEIGHT = 48;

const emptyForm = (): SlotForm => ({
  stationId: '', date: '', dates: [], notes: '', startsAt: '08:00',
  endsAt: '12:00', personId: '', repeat: 'none', seriesUntil: '',
  weekdays: [], scope: 'single',
});

// Geltungszeitraum eines neuen Fensters: Beginn und Ende heute
// (Enddatum standardmaessig heute, damit ein Template nicht
// versehentlich endlos gilt; weiter setzen oder leeren geht im
// Formular, leer = ohne Begrenzung).
const emptyDemandForm = (): DemandForm => ({
  mode: 'template', stationId: '', weekdays: [1], date: '',
  editingTemplateId: null,
  startsOn: berlinTodayInput(), endsOn: berlinTodayInput(),
  startsAt: '08:00', endsAt: '12:00',
  minPersons: '1', maxPersons: '1', notes: '', windows: [],
});

// Geltungszeitraum eines vorhandenen Fensters fuer die Liste;
// ohne Begrenzung steht nichts da (Bestand gilt fuer alle Wochen).
function demandValidityLabel(entry: {
  startsOn: string | null; endsOn: string | null;
}): string {
  if (entry.startsOn && entry.endsOn) {
    return entry.startsOn === entry.endsOn
      ? `nur ${formatGermanDate(entry.startsOn)}`
      : `gültig ${formatGermanDate(entry.startsOn)}–${formatGermanDate(entry.endsOn)}`;
  }
  if (entry.startsOn) return `gültig ab ${formatGermanDate(entry.startsOn)}`;
  if (entry.endsOn) return `gültig bis ${formatGermanDate(entry.endsOn)}`;
  return '';
}

let demandDraftSeq = 0;
function demandDraft(window: {
  startsAt: string; endsAt: string; minPersons: number; maxPersons: number;
  notes: string | null;
}): DemandWindowDraft {
  demandDraftSeq += 1;
  return {
    key: `demand-${demandDraftSeq}`,
    startsAt: window.startsAt, endsAt: window.endsAt,
    minPersons: String(window.minPersons), maxPersons: String(window.maxPersons),
    notes: window.notes ?? '',
  };
}

const formatDate = (value: string) => formatGermanWeekdayDate(value);
const formatTime = (value: string) => formatGermanTime(value, { fallback: value });

function demandSummaryLabel(summary: DemandDaySummary): string {
  switch (summary.type) {
    case 'gap': return `Lücke · fehlt ${summary.missing}`;
    case 'over': return 'Über Max';
    case 'fulfilled': return 'Bedarf erfüllt';
    case 'none': return 'Kein Bedarf';
    case 'inactive': return 'Station deaktiviert';
    default: return 'Bedarf nicht festgelegt';
  }
}

function demandSegmentLabel(segment: { startAbs: number; endAbs: number }): string {
  // Absolute Minuten sind Epoch-Minuten: Berliner Wandzeit erst
  // zurueckrechnen (Zeitumstellungstage sind 23/25 Stunden).
  const start = berlinWallFromAbsMinutes(segment.startAbs);
  const end = berlinWallFromAbsMinutes(segment.endAbs);
  const nextDay = berlinWallFromAbsMinutes(segment.endAbs - 1).date > start.date;
  return `${formatTime(start.time)}–`
    + `${formatTime(end.time)}${nextDay ? ' Folgetag' : ''}`;
}

// Tagesausschnitt (slice) statt Gesamtfenster: Eine Uebernacht-
// Luecke steht nur an dem Tag, an dem das Segment liegt.
function demandCoverageLabel(
  coverage: DemandCoverage, slice: DemandWindowDaySlice,
): string {
  if (!coverage.stationActive) return 'Station deaktiviert';
  const parts: string[] = [];
  for (const segment of slice.missingSegments) {
    parts.push(`fehlt ${segment.missing} (${demandSegmentLabel(segment)})`);
  }
  for (const segment of slice.overSegments) {
    parts.push(`über Max (${demandSegmentLabel(segment)})`);
  }
  if (parts.length > 0) return parts.join(', ');
  return slice.status === 'none' ? 'Kein Bedarf' : 'erfüllt';
}

function localDateString() {
  return berlinTodayInput();
}

function timeFromMinutes(minutes: number) {
  const normalized = ((minutes % 1440) + 1440) % 1440;
  const pad = (part: number) => String(part).padStart(2, '0');
  return `${pad(Math.floor(normalized / 60))}:${pad(normalized % 60)}`;
}

export default function ShiftCalendar({ tenantId, csrfToken, buttonDisplayMode }: { tenantId: number; csrfToken: string; buttonDisplayMode?: ButtonDisplayMode }) {
  // Uhr-Timer: nowAbs (onlyOpen) und today (Heute-Markierung,
  // Vergangenheit) duerfen bei offener Seite nicht veralten,
  // sonst bleibt eine abgelaufene Luecke als offen stehen.
  const [nowMs, setNowMs] = useState(() => Date.now());
  useEffect(() => {
    const timer = window.setInterval(() => setNowMs(Date.now()), 30000);
    return () => window.clearInterval(timer);
  }, []);
  const today = berlinTodayInput(new Date(nowMs));
  const [data, setData] = useState<ShiftResponse | null>(null);
  const [loadedWeek, setLoadedWeek] = useState<string | null>(null);
  const [loadedTenantId, setLoadedTenantId] = useState<number | null>(null);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [viewMode, setViewMode] = useState<'week' | 'day'>('week');
  const [weekStart, setWeekStart] = useState(() => mondayOf(today));
  const [selectedDate, setSelectedDate] = useState(today);
  const [stationFilter, setStationFilter] = useState('');
  const [personFilter, setPersonFilter] = useState('');
  const [onlyOpen, setOnlyOpen] = useState(false);
  const [selectedSlotId, setSelectedSlotId] = useState<number | null>(null);
  const [detailOpen, setDetailOpen] = useState(false);
  // Tastatur-Cursor auf der Zeitachse (Tag + Startzeit in Minuten).
  const [axisCursor, setAxisCursor] = useState<{ date: string; minutes: number } | null>(null);
  const [form, setForm] = useState<SlotForm>(emptyForm);
  const [initialForm, setInitialForm] = useState('');
  const [formOpen, setFormOpen] = useState(false);
  const [formError, setFormError] = useState('');
  const [submitAttempted, setSubmitAttempted] = useState(false);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [demandForm, setDemandForm] = useState<DemandForm>(emptyDemandForm);
  const [initialDemandForm, setInitialDemandForm] = useState('');
  const [demandFormOpen, setDemandFormOpen] = useState(false);
  const [demandFormError, setDemandFormError] = useState('');
  const [demandSubmitAttempted, setDemandSubmitAttempted] = useState(false);
  // Aktueller Entwurf fuer den Dirty-Guard: Die Bestaetigung laeuft
  // asynchron, der Wechsel muss vom dann aktuellen Stand ausgehen.
  const demandFormRef = useRef(demandForm);
  demandFormRef.current = demandForm;
  const [confirmation, setConfirmation] = useState<Confirmation | null>(null);
  const [confirmationScope, setConfirmationScope] = useState<ShiftScope>('single');
  // Mobil (<=760px) Kalender-Leiste immer reine Icons, unabhaengig von
  // der persoenlichen Button-Darstellung: mit Text (auch "Neue
  // Schicht") laeuft die Zeile ueber die Kartenbreite und muesste
  // horizontal scrollen (Fund 29.12.). aria-label/Tooltip bleiben.
  const [compactNav, setCompactNav] = useState(() =>
    typeof window !== 'undefined' && window.matchMedia('(max-width: 760px)').matches);
  useEffect(() => {
    const media = window.matchMedia('(max-width: 760px)');
    const update = () => setCompactNav(media.matches);
    update();
    media.addEventListener('change', update);
    return () => media.removeEventListener('change', update);
  }, []);
  const navButtonMode: ButtonDisplayMode = compactNav ? 'icon' : (buttonDisplayMode ?? 'icon');
  const savingRef = useRef(false);
  const loadSeqRef = useRef(0);
  // Aktuelle Woche/Verein fuer Reloads aus asynchronen Aktionen:
  // mutate/saveSlot laufen in der Closure der Startwoche weiter.
  // Navigiert der Nutzer waehrenddessen in eine andere Woche (oder
  // wechselt den Verein), wuerde ein Reload der alten Woche die
  // neue Ansicht ueberschreiben und als stale stehen bleiben.
  const weekStartRef = useRef(weekStart);
  const tenantIdRef = useRef(tenantId);
  useEffect(() => {
    weekStartRef.current = weekStart;
    tenantIdRef.current = tenantId;
  }, [tenantId, weekStart]);
  const dialogRef = useRef<HTMLElement | null>(null);
  const returnFocusRef = useRef<HTMLElement | null>(null);
  const detailDialogRef = useRef<HTMLElement | null>(null);
  const detailReturnFocusRef = useRef<HTMLElement | null>(null);
  // Bestaetigungsdialog liegt ueber dem Detail-Overlay: solange er
  // offen ist, gehoeren Escape/Tab ihm, nicht dem Detail-Dialog.
  const confirmationOpenRef = useRef(false);

  function openDetail(slotId: number) {
    detailReturnFocusRef.current = document.activeElement instanceof HTMLElement
      ? document.activeElement : null;
    setSelectedSlotId(slotId);
    setDetailOpen(true);
  }

  function closeDetail() {
    setDetailOpen(false);
  }

  function openConfirmation(next: Confirmation) {
    // Ausloeser merken, bevor autoFocus den Fokus in den Dialog zieht;
    // beim Schliessen geht der Fokus dorthin zurueck.
    returnFocusRef.current = document.activeElement instanceof HTMLElement
      ? document.activeElement : null;
    // Kein alter Seitenfehler im Dialog: dort steht nur, was die
    // bestaetigte Aktion selbst zurueckmeldet.
    setError('');
    setConfirmationScope('single');
    setConfirmation(next);
  }

  function closeConfirmation() {
    // Abbruch verwirft auch die Fehlermeldung der Aktion, statt sie
    // als ueberholtes Banner auf der Seite stehen zu lassen.
    setError('');
    setConfirmation(null);
  }

  const confirmationOpen = confirmation !== null;
  confirmationOpenRef.current = confirmationOpen;

  // Detail-Overlay wie Bestaetigungsdialog: Initialfokus, Escape,
  // Fokus-Falle und Fokus-Rueckgabe an den Schichtblock.
  useEffect(() => {
    if (!detailOpen) return undefined;
    const dialog = detailDialogRef.current;
    if (!dialog) return undefined;
    const dialogElement: HTMLElement = dialog;
    const focusable = () => [...dialogElement.querySelectorAll<HTMLElement>(
      'button:not([disabled]), [href], input:not([disabled]), '
      + 'select:not([disabled]), textarea:not([disabled]), '
      + '[tabindex]:not([tabindex="-1"])',
    )].filter(element => element.getClientRects().length > 0);
    if (!dialogElement.contains(document.activeElement)) {
      (focusable()[0] ?? dialogElement).focus();
    }
    function onKeyDown(event: KeyboardEvent) {
      if (confirmationOpenRef.current) return;
      if (event.key === 'Escape') {
        event.preventDefault();
        event.stopPropagation();
        if (!savingRef.current) closeDetail();
        return;
      }
      if (event.key !== 'Tab') return;
      const elements = focusable();
      if (elements.length === 0) {
        event.preventDefault();
        dialogElement.focus();
        return;
      }
      const first = elements[0];
      const last = elements[elements.length - 1];
      if (!dialogElement.contains(document.activeElement)) {
        event.preventDefault();
        (event.shiftKey ? last : first).focus();
      } else if (event.shiftKey && document.activeElement === first) {
        event.preventDefault();
        last.focus();
      } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first.focus();
      }
    }
    document.addEventListener('keydown', onKeyDown, true);
    return () => {
      document.removeEventListener('keydown', onKeyDown, true);
      const opener = detailReturnFocusRef.current;
      if (opener?.isConnected) opener.focus({ preventScroll: true });
    };
  }, [detailOpen]);
  useEffect(() => {
    if (!confirmationOpen) return undefined;
    const dialog = dialogRef.current;
    if (!dialog) return undefined;
    const dialogElement: HTMLElement = dialog;
    const focusable = () => [...dialogElement.querySelectorAll<HTMLElement>(
      'button:not([disabled]), [href], input:not([disabled]), '
      + 'select:not([disabled]), textarea:not([disabled]), '
      + '[tabindex]:not([tabindex="-1"])',
    )].filter(element => element.getClientRects().length > 0);
    if (!dialogElement.contains(document.activeElement)) {
      (focusable().at(-1) ?? dialogElement).focus();
    }
    function onKeyDown(event: KeyboardEvent) {
      if (event.key === 'Escape') {
        event.preventDefault();
        event.stopPropagation();
        if (!savingRef.current) closeConfirmation();
        return;
      }
      if (event.key !== 'Tab') return;
      // Bestaetigung kann ueber dem Bedarfs-FormSheet liegen: Tab
      // gehoert dann nur ihr, nicht der Fokus-Falle des Formulars.
      event.stopPropagation();
      const elements = focusable();
      if (elements.length === 0) {
        event.preventDefault();
        dialogElement.focus();
        return;
      }
      const first = elements[0];
      const last = elements[elements.length - 1];
      if (!dialogElement.contains(document.activeElement)) {
        event.preventDefault();
        (event.shiftKey ? last : first).focus();
      } else if (event.shiftKey && document.activeElement === first) {
        event.preventDefault();
        last.focus();
      } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first.focus();
      }
    }
    document.addEventListener('keydown', onKeyDown, true);
    return () => {
      document.removeEventListener('keydown', onKeyDown, true);
      const opener = returnFocusRef.current;
      if (opener?.isConnected) opener.focus({ preventScroll: true });
    };
  }, [confirmationOpen]);

  async function load(week = weekStartRef.current) {
    const seq = ++loadSeqRef.current;
    const loadTenantId = tenantIdRef.current;
    setLoading(true);
    setError('');
    try {
      // Sichtbare Woche plus beide Randtage: eine Uebernacht-Schicht
      // vom Sonntag davor kollidiert ggf. am Montag, eine am Sonntag
      // der Woche ggf. mit einer Schicht am Folgemontag.
      const from = addDays(week, -1);
      const to = addDays(week, 7);
      const response = await fetch(
        `api/shifts.php?tenantId=${loadTenantId}&from=${from}&to=${to}`);
      const body = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(body.error || 'Der Schichtplan konnte nicht geladen werden.');
      // Veraltete Antwort: neuerer Load laeuft oder Woche/Verein
      // haben sich seit dem Start geaendert (deren Load folgt per
      // Effekt) – alte Daten duerfen die neue Ansicht nicht ersetzen.
      if (seq !== loadSeqRef.current
        || week !== weekStartRef.current
        || loadTenantId !== tenantIdRef.current) return;
      setData(body as ShiftResponse);
      setLoadedWeek(week);
      setLoadedTenantId(loadTenantId);
    } catch (loadError) {
      if (seq !== loadSeqRef.current
        || week !== weekStartRef.current
        || loadTenantId !== tenantIdRef.current) return;
      setError(loadError instanceof Error ? loadError.message : 'Der Schichtplan konnte nicht geladen werden.');
    } finally {
      if (seq === loadSeqRef.current) setLoading(false);
    }
  }

  useEffect(() => { void load(weekStart); }, [tenantId, weekStart]);

  // Vereinswechsel: Filter, Auswahl und offene Formulare gehoeren
  // zum alten Verein (IDs/Namen) und duerfen nicht mit der neuen
  // tenantId weiterwirken. Die alten Daten selbst blendet
  // dataStale aus, bis die Antwort des neuen Vereins da ist.
  const previousTenantRef = useRef(tenantId);
  useEffect(() => {
    if (previousTenantRef.current === tenantId) return;
    previousTenantRef.current = tenantId;
    setStationFilter('');
    setPersonFilter('');
    setOnlyOpen(false);
    setSelectedSlotId(null);
    setDetailOpen(false);
    setAxisCursor(null);
    setConfirmation(null);
    setDemandFormOpen(false);
    setDemandForm(emptyDemandForm());
    setInitialDemandForm('');
    setDemandFormError('');
    setDemandSubmitAttempted(false);
    setFormOpen(false);
    setEditingId(null);
    setNotice('');
  }, [tenantId]);

  async function request(payload: Record<string, unknown>) {
    const response = await fetch('api/shifts.php', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-HogCare-Request': '1',
        'X-CSRF-Token': csrfToken,
      },
      body: JSON.stringify({ tenantId, ...payload }),
    });
    const body = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(body.error || 'Die Änderung konnte nicht gespeichert werden.');
    return body;
  }

  async function mutate(payload: Record<string, unknown>, successText: string): Promise<boolean> {
    if (savingRef.current) return false;
    savingRef.current = true;
    setSaving(true);
    setError('');
    setNotice('');
    try {
      await request(payload);
      setNotice(successText);
      setConfirmation(null);
      await load();
      return true;
    } catch (saveError) {
      setError(saveError instanceof Error ? saveError.message : 'Die Änderung konnte nicht gespeichert werden.');
      return false;
    } finally {
      savingRef.current = false;
      setSaving(false);
    }
  }

  function move(delta: number) {
    setSelectedSlotId(null);
    if (viewMode === 'day') {
      const next = addDays(selectedDate, delta);
      setSelectedDate(next);
      setWeekStart(mondayOf(next));
    } else {
      setWeekStart(addDays(weekStart, delta * 7));
      setSelectedDate(addDays(selectedDate, delta * 7));
    }
  }

  function goToday() {
    setSelectedSlotId(null);
    setSelectedDate(today);
    setWeekStart(mondayOf(today));
  }

  function showDay(date: string) {
    setSelectedDate(date);
    setWeekStart(mondayOf(date));
    setViewMode('day');
  }

  function openForm(next: SlotForm, slotId: number | null) {
    setForm(next);
    setInitialForm(JSON.stringify(next));
    setEditingId(slotId);
    setFormError('');
    setSubmitAttempted(false);
    setError('');
    setNotice('');
    setFormOpen(true);
  }

  function openCreate(date = selectedDate, startsAt = '08:00') {
    // data.stations enthaelt nur aktive Stationen: ohne aktive
    // Station gibt es kein Anlageziel, auch nicht ueber die
    // Zeitachse. Ein Filter auf eine deaktivierte Station (nur
    // ueber vorhandene Schichten waehlbar) darf nicht als Ziel
    // vorbelegt werden, sonst lehnt der Server erst beim
    // Speichern mit "Station nicht gefunden" ab.
    if (!data?.canManage || dataStale || data.stations.length === 0) return;
    const targetDate = date < today ? today : date;
    if (mondayOf(targetDate) !== weekStart) {
      setWeekStart(mondayOf(targetDate));
      setSelectedDate(targetDate);
    }
    const start = minutesOf(startsAt) ?? 480;
    openForm({
      ...emptyForm(),
      stationId: data.stations.some(station => String(station.id) === stationFilter)
        ? Number(stationFilter) : data.stations[0].id,
      date: targetDate,
      dates: [targetDate],
      seriesUntil: addDays(targetDate, 28),
      weekdays: [isoWeekday(targetDate)],
      startsAt: timeFromMinutes(start),
      endsAt: timeFromMinutes(start + 240),
      // Default: Filterperson, sonst man selbst. Nur mit shifts.assign
      // (canAssign) und wenn die Person in der Mitgliederliste steht;
      // serverseitig wird shifts.assign ohnehin geprueft.
      personId: !data.canAssign ? ''
        : data.members.some(person => String(person.membershipId) === personFilter)
          ? personFilter
          : data.members.some(person => person.membershipId === data.viewerMembershipId)
            ? String(data.viewerMembershipId) : '',
    }, null);
  }

  function edit(slot: Shift) {
    openForm({
      stationId: slot.stationId, date: slot.date, dates: [slot.date], notes: slot.notes ?? '',
      startsAt: formatTime(slot.startsAt), endsAt: formatTime(slot.endsAt),
      // Die eine Person des Eintrags; Aendern/Leeren im Formular
      // ersetzt bzw. entfernt sie beim Speichern.
      personId: slot.participants[0] ? String(slot.participants[0].membershipId) : '',
      repeat: 'none', seriesUntil: slot.date, weekdays: [isoWeekday(slot.date)],
      scope: 'single',
    }, slot.id);
  }

  function closeForm() {
    setFormOpen(false);
    setEditingId(null);
    setFormError('');
    setSubmitAttempted(false);
  }

  // --- Bedarf (#211): Template/Override-Formular ---
  const demandTemplates = data?.demandTemplates ?? [];
  const demandOverrides = data?.demandOverrides ?? [];
  const demandOverrideDays = data?.demandOverrideDays ?? [];

  function demandOverrideMarker(stationId: number | '', date: string) {
    return demandOverrideDays.find(entry =>
      entry.stationId === stationId && entry.date === date) ?? null;
  }

  // Fensterliste eines Override-Tags: vorhandener Override, sonst
  // Kopie des Templates dieses Wochentags als Ausgangspunkt (erst
  // Speichern ersetzt das Template fuer diesen Tag).
  function overrideDraftsFor(stationId: number | '', date: string): DemandWindowDraft[] {
    if (stationId === '' || !isValidShiftDate(date)) return [];
    const existing = demandOverrides.filter(entry =>
      entry.stationId === stationId && entry.date === date);
    if (existing.length > 0 || demandOverrideMarker(stationId, date)) {
      return existing
        .sort((a, b) => a.startsAt.localeCompare(b.startsAt))
        .map(entry => demandDraft(entry));
    }
    return demandTemplates
      .filter(entry => entry.stationId === stationId
        && entry.weekday === isoWeekday(date)
        && demandTemplateActiveOn(entry, date))
      .sort((a, b) => a.startsAt.localeCompare(b.startsAt))
      .map(entry => demandDraft(entry));
  }

  function openDemandForm(next: DemandForm) {
    setDemandForm(next);
    setInitialDemandForm(JSON.stringify(next));
    setDemandFormError('');
    setDemandSubmitAttempted(false);
    setError('');
    setNotice('');
    setDemandFormOpen(true);
  }

  function closeDemandForm() {
    setDemandFormOpen(false);
    setDemandFormError('');
    setDemandSubmitAttempted(false);
  }

  function demandStationDefault(): number | '' {
    if (!data) return '';
    return data.stations.find(station => String(station.id) === stationFilter)?.id
      ?? data.stations[0]?.id ?? '';
  }

  function openDemand() {
    if (!data?.canDemand || dataStale || data.stations.length === 0) return;
    openDemandForm({
      ...emptyDemandForm(), mode: 'template',
      stationId: demandStationDefault(),
      weekdays: [isoWeekday(selectedDate)], date: selectedDate,
      // Enddatum standardmaessig heute (Beginn ebenfalls heute).
      startsOn: today, endsOn: today,
    });
  }

  function openDemandTemplateWindow(window: DemandCoverage) {
    openDemandForm({
      ...emptyDemandForm(), mode: 'template', stationId: window.stationId,
      weekdays: [window.weekday], date: window.date,
      editingTemplateId: window.templateId,
      startsOn: window.startsOn ?? '', endsOn: window.endsOn ?? '',
      startsAt: window.startsAt, endsAt: window.endsAt,
      minPersons: String(window.minPersons), maxPersons: String(window.maxPersons),
      notes: window.notes ?? '',
    });
  }

  function openDemandOverride(stationId: number, date: string) {
    openDemandForm({
      ...emptyDemandForm(), mode: 'override', stationId,
      weekdays: [isoWeekday(date)], date,
      windows: overrideDraftsFor(stationId, date),
    });
  }

  function resetDemandTemplateFields(form: DemandForm): DemandForm {
    return {
      ...form, editingTemplateId: null,
      startsOn: today, endsOn: today,
      startsAt: '08:00', endsAt: '12:00',
      minPersons: '1', maxPersons: '1', notes: '',
    };
  }

  // Der anzupassende Tag kommt aus dem Kalender (sichtbare Woche),
  // sein Override-Stand ist damit geladen; ausserhalb des geladenen
  // Bereichs (Woche-1 bis Woche+7) darf nichts gespeichert werden,
  // sonst ersetzt der Entwurf einen nicht geladenen Override.
  const demandDateLoaded = (date: string) =>
    isLoadedDemandDate(date, loadedWeek ?? weekStart);
  // Fensterliste nur aus geladenen Daten; ausserhalb des Bereichs
  // leer statt Template-Kopie, die wie ein geladener Stand aussähe.
  // Alle Stationen sind geladen, ein Stationswechsel im
  // Override-Modus ist deshalb datenseitig unkritisch.
  const loadedOverrideDrafts = (stationId: number | '', date: string) =>
    demandDateLoaded(date) ? overrideDraftsFor(stationId, date) : [];

  // Stationswechsel laedt einen anderen
  // Entwurf und wuerde Eingaben verwerfen: bei dirty erst nach
  // Bestaetigung, sonst bleibt der Entwurf stehen (die Felder sind
  // kontrolliert und zeigen dann wieder den alten Wert). Nach dem
  // Wechsel ist der geladene Entwurf die neue Ausgangsbasis.
  function guardDemandChange(next: (form: DemandForm) => DemandForm) {
    const apply = () => {
      const nextForm = next(demandFormRef.current);
      setDemandForm(nextForm);
      setInitialDemandForm(JSON.stringify(nextForm));
      setDemandFormError('');
      setDemandSubmitAttempted(false);
    };
    if (JSON.stringify(demandFormRef.current) === initialDemandForm) {
      apply();
      return;
    }
    openConfirmation({
      title: 'Ungespeicherte Eingaben verwerfen?',
      danger: true,
      description: 'Die Eingaben im Bedarfsformular wurden noch nicht '
        + 'gespeichert und gehen beim Wechsel verloren.',
      action: async () => {
        setConfirmation(null);
        apply();
      },
    });
  }

  function changeDemandStation(stationId: number | '') {
    if (stationId === demandForm.stationId) return;
    guardDemandChange(form => (form.mode === 'override'
      ? { ...form, stationId, windows: loadedOverrideDrafts(stationId, form.date) }
      : resetDemandTemplateFields({ ...form, stationId })));
  }

  // Wochentage des Templates frei waehlbar (auch mehrere): ein
  // Fenster wird fuer alle gewaehlten Tage angelegt. Toggling
  // verwirft keine Eingaben, deshalb kein Dirty-Guard.
  function toggleDemandWeekday(weekday: number, checked: boolean) {
    setDemandForm(form => ({
      ...form,
      weekdays: checked
        ? [...form.weekdays, weekday].sort((a, b) => a - b)
        : form.weekdays.filter(day => day !== weekday),
    }));
  }

  // Client-Validierung deutsch; Serverfehler kommen zusaetzlich
  // ins Formular, der Entwurf bleibt dann stehen.
  function validateDemandWindow(window: {
    startsAt: string; endsAt: string; minPersons: string;
    maxPersons: string; notes: string;
  }, prefix: string): string[] {
    const messages: string[] = [];
    const start = minutesOf(window.startsAt);
    const end = minutesOf(window.endsAt);
    if (start === null || end === null) {
      messages.push(`${prefix}Bitte gültige Beginn- und Endzeiten angeben (HH:MM).`);
    } else if (start === end) {
      messages.push(`${prefix}Beginn und Ende dürfen nicht gleich sein. Das Ende muss nach dem Beginn liegen oder am Folgetag enden.`);
    }
    const persons = (value: string) => (/^\d+$/.test(value.trim())
      && Number(value) >= 0 && Number(value) <= 100 ? Number(value) : null);
    const min = persons(window.minPersons);
    const max = persons(window.maxPersons);
    if (min === null || max === null) {
      messages.push(`${prefix}Min. und Max. Personen müssen ganze Zahlen von 0 bis 100 sein.`);
    } else if (min > max) {
      messages.push(`${prefix}Min. Personen darf nicht größer als Max. Personen sein.`);
    }
    if (window.notes.trim().length > 500) {
      messages.push(`${prefix}Die Bemerkung darf höchstens 500 Zeichen lang sein.`);
    }
    return messages;
  }

  // Hoechstens 12 Fenster (wie serverseitig): Override-Liste und
  // Template je Station/Wochentag. Vorschlag zaehlt je gewaehltem
  // Wochentag die vorhandenen Fenster (ohne das bearbeitete) plus
  // das neue; Bearbeiten in derselben vollen Gruppe bleibt moeglich.
  const demandFullWeekdays = demandForm.weekdays.filter(weekday =>
    // Nur gleichzeitig wirksame Fenster zaehlen (echte gemeinsame
    // Starttage): nacheinander abgelaufene Fenster blockieren
    // keinen langen Nachfolger, wie serverseitig.
    demandTemplateMaxSimultaneous(
      { ...demandForm, weekday },
      demandTemplates.filter(entry =>
        entry.stationId === demandForm.stationId
        && entry.id !== demandForm.editingTemplateId)) > 12);
  const demandTemplateLimitReached = demandForm.mode === 'template'
    && demandFullWeekdays.length > 0;
  const demandOverrideLimitReached = demandForm.mode === 'override'
    && demandForm.windows.length >= 12;
  const demandValidation: string[] = [];
  if (demandFormOpen && data) {
    if (demandForm.stationId === ''
      || !data.stations.some(station => station.id === demandForm.stationId)) {
      demandValidation.push('Bitte eine aktive Station auswählen.');
    }
    if (demandForm.mode === 'template') {
      if (demandForm.weekdays.length === 0) {
        demandValidation.push('Bitte mindestens einen Wochentag auswählen.');
      }
      for (const weekday of demandFullWeekdays) {
        demandValidation.push(`Am ${WEEKDAY_NAMES[weekday - 1]} gibt es bereits 12 Template-Fenster. `
          + 'Bitte ein vorhandenes Fenster bearbeiten oder löschen, statt ein neues anzulegen.');
      }
      demandValidation.push(...validateDemandWindow(demandForm, ''));
      const demandDateInRange = (value: string) => value === ''
        || (isValidShiftDate(value)
          && Number(value.slice(0, 4)) >= 2000
          && Number(value.slice(0, 4)) <= 2100);
      if (!demandDateInRange(demandForm.startsOn)
        || !demandDateInRange(demandForm.endsOn)) {
        demandValidation.push('Bitte gültige Daten für Beginn und Ende angeben '
          + '(Jahr 2000 bis 2100, leer bedeutet ohne Begrenzung).');
      } else if (demandForm.startsOn !== '' && demandForm.endsOn !== ''
        && demandForm.endsOn < demandForm.startsOn) {
        demandValidation.push('Das Enddatum darf nicht vor dem Beginn-Datum liegen.');
      } else {
        // Nie wirksame Fenster nicht still speichern (Wochentag
        // kommt im Geltungszeitraum nicht vor, z. B. Freitag bei
        // Beginn=Ende=Mittwoch), wie serverseitig.
        for (const weekday of demandForm.weekdays) {
          if (!demandTemplateHasOccurrence({ ...demandForm, weekday })) {
            demandValidation.push(
              `Das Fenster wäre am ${WEEKDAY_NAMES[weekday - 1]} nie wirksam: `
              + 'Dieser Wochentag kommt im Geltungszeitraum nicht vor oder '
              + 'hat dort keine wirksame Dauer (Zeitumstellung). Bitte '
              + 'Enddatum verlängern oder Wochentag abwählen.');
          }
        }
      }
      if (demandForm.stationId !== '') {
        // Wie serverseitig als echte Zeitpunkte inkl.
        // Umstellungswochen und Uebernacht-Spill der Nachbartage,
        // nicht nur Wandzeiten am selben Wochentag; je gewaehltem
        // Wochentag pruefen, alle Tage werden atomar gespeichert.
        const existing = demandTemplates.filter(template =>
          template.stationId === demandForm.stationId
          && template.id !== demandForm.editingTemplateId);
        for (const weekday of demandForm.weekdays) {
          const entry = demandTemplateOverlap({ ...demandForm, weekday }, existing);
          if (entry) {
            demandValidation.push(
              `Das Fenster überschneidet sich mit einem vorhandenen Template-Fenster (${WEEKDAY_NAMES[entry.weekday - 1]} ${formatTime(entry.startsAt)}–${formatTime(entry.endsAt)} Uhr${demandValidityLabel(entry) ? `, ${demandValidityLabel(entry)}` : ''}).`);
            break;
          }
        }
      }
    } else {
      if (!isValidShiftDate(demandForm.date)) {
        demandValidation.push('Bitte den Tag im Kalender auswählen.');
      } else if (!demandDateLoaded(demandForm.date)) {
        demandValidation.push('Bitte zuerst in die Woche dieses Tages wechseln, '
          + 'damit ein vorhandener Override geladen ist.');
      }
      if (demandForm.windows.length > 12) {
        demandValidation.push('Ein Tag darf höchstens 12 Bedarfsfenster haben. '
          + 'Bitte Fenster entfernen.');
      }
      demandForm.windows.forEach((window, index) => {
        demandValidation.push(...validateDemandWindow(window, `Fenster ${index + 1}: `));
      });
      if (isValidShiftDate(demandForm.date)) {
        demandForm.windows.forEach((window, index) => {
          const interval = slotInterval(demandForm.date, window.startsAt, window.endsAt);
          if (!interval) return;
          // Fruehjahrs-Umstellung: 02:30-03:00 hat an diesem Tag
          // keine wirksame Dauer (nicht existierende Stunde wird
          // vorgeschoben) und wuerde wirkungslos gespeichert;
          // serverseitig ebenfalls abgelehnt.
          if (interval.end <= interval.start) {
            demandValidation.push(
              `Fenster ${index + 1} hat an diesem Tag keine wirksame Dauer `
              + '(Zeitumstellung). Bitte Zeiten außerhalb der nicht '
              + 'existierenden Stunde wählen.');
            return;
          }
          demandForm.windows.forEach((otherWindow, otherIndex) => {
            if (otherIndex <= index) return;
            const other = slotInterval(
              demandForm.date, otherWindow.startsAt, otherWindow.endsAt);
            if (intervalsOverlap(interval, other)) {
              demandValidation.push(
                `Fenster ${index + 1} und Fenster ${otherIndex + 1} überschneiden sich.`);
            }
          });
        });
      }
    }
  }
  const uniqueDemandValidation = [...new Set(demandValidation)];

  async function saveDemand(event: React.FormEvent) {
    event.preventDefault();
    if (saving || savingRef.current || !data) return;
    setDemandSubmitAttempted(true);
    if (demandForm.mode === 'override' && !demandDateLoaded(demandForm.date)) {
      setDemandFormError('Bitte zuerst in die Woche dieses Tages wechseln, '
        + 'damit ein vorhandener Override geladen ist.');
      return;
    }
    if (uniqueDemandValidation.length > 0) {
      setDemandFormError('Bitte die markierten Punkte prüfen. Es wurde nichts gespeichert.');
      return;
    }
    savingRef.current = true;
    setSaving(true);
    setDemandFormError('');
    try {
      if (demandForm.mode === 'template') {
        await request({
          action: 'demandTemplateSave',
          id: demandForm.editingTemplateId ?? undefined,
          stationId: demandForm.stationId, weekdays: demandForm.weekdays,
          startsOn: demandForm.startsOn || null,
          endsOn: demandForm.endsOn || null,
          startsAt: demandForm.startsAt, endsAt: demandForm.endsAt,
          minPersons: Number(demandForm.minPersons),
          maxPersons: Number(demandForm.maxPersons),
          notes: demandForm.notes.trim(),
        });
      } else {
        await request({
          action: 'demandOverrideSave',
          stationId: demandForm.stationId, date: demandForm.date,
          windows: demandForm.windows.map(window => ({
            startsAt: window.startsAt, endsAt: window.endsAt,
            minPersons: Number(window.minPersons),
            maxPersons: Number(window.maxPersons),
            notes: window.notes.trim(),
          })),
        });
      }
      closeDemandForm();
      // Gleiche Woche, gleiche Filter: nur neu laden.
      await load();
      setNotice('Bedarf wurde gespeichert.');
    } catch (saveError) {
      setDemandFormError(saveError instanceof Error
        ? saveError.message : 'Der Bedarf konnte nicht gespeichert werden.');
    } finally {
      savingRef.current = false;
      setSaving(false);
    }
  }

  // fromForm=false: Loeschen aus der Bedarfszeile (auch an
  // deaktivierter Station zum Aufraeumen), Fehler/Erfolg dann als
  // Seitenmeldung statt im geschlossenen Formular.
  function confirmDeleteDemandTemplate(
    template: DemandTemplate, fromForm = true,
  ) {
    openConfirmation({
      title: 'Template-Fenster löschen?',
      danger: true,
      description: `Das Template-Fenster ${formatTime(template.startsAt)}–${formatTime(template.endsAt)} Uhr `
        + `(${WEEKDAY_NAMES[template.weekday - 1]}) wird für alle Wochen entfernt. `
        + 'Angepasste Tage (Tages-Override) bleiben unverändert.',
      action: async () => {
        if (!fromForm) {
          await mutate(
            { action: 'demandTemplateDelete', id: template.id },
            'Template-Fenster wurde gelöscht.');
          return;
        }
        if (savingRef.current) return;
        savingRef.current = true;
        setSaving(true);
        try {
          await request({ action: 'demandTemplateDelete', id: template.id });
          const editingDeleted = demandForm.editingTemplateId === template.id;
          const next = editingDeleted
            ? resetDemandTemplateFields(demandForm) : demandForm;
          setDemandForm(next);
          // Zurueckgesetztes Formular ist die neue Ausgangsbasis,
          // auch wenn das geloeschte Fenster dirty bearbeitet war
          // (sonst Phantom-Dirty). Ein dirty Entwurf fuer ein
          // anderes Fenster bleibt dagegen dirty.
          if (editingDeleted) setInitialDemandForm(JSON.stringify(next));
          setDemandFormError('');
          setConfirmation(null);
          await load();
        } catch (deleteError) {
          setConfirmation(null);
          setDemandFormError(deleteError instanceof Error
            ? deleteError.message : 'Das Template-Fenster konnte nicht gelöscht werden.');
        } finally {
          savingRef.current = false;
          setSaving(false);
        }
      },
    });
  }

  function confirmResetDemand(
    stationId: number, stationName: string, date: string, fromForm: boolean,
  ) {
    // Reset aus dem Formular schliesst es: ein dirty Entwurf geht
    // verloren, das muss in der Bestaetigung stehen.
    const dirtyDraft = fromForm
      && JSON.stringify(demandForm) !== initialDemandForm;
    openConfirmation({
      title: 'Auf Template zurücksetzen?',
      description: `Die Anpassung für ${stationName} am ${formatDate(date)} wird entfernt. `
        + 'Für diesen Tag gilt dann wieder das Wochen-Template.'
        + (dirtyDraft
          ? ' Ungespeicherte Eingaben im Bedarfsformular gehen dabei verloren.'
          : ''),
      action: async () => {
        if (!fromForm) {
          await mutate(
            { action: 'demandOverrideReset', stationId, date },
            'Bedarf wurde auf das Template zurückgesetzt.');
          return;
        }
        if (savingRef.current) return;
        savingRef.current = true;
        setSaving(true);
        try {
          await request({ action: 'demandOverrideReset', stationId, date });
          setConfirmation(null);
          closeDemandForm();
          await load();
          setNotice('Bedarf wurde auf das Template zurückgesetzt.');
        } catch (resetError) {
          setConfirmation(null);
          setDemandFormError(resetError instanceof Error
            ? resetError.message : 'Der Bedarf konnte nicht zurückgesetzt werden.');
        } finally {
          savingRef.current = false;
          setSaving(false);
        }
      },
    });
  }

  const days = weekDays(weekStart);
  const visibleDays = viewMode === 'week' ? days : [selectedDate];
  const filtersActive = stationFilter !== '' || personFilter !== '' || onlyOpen;
  // onlyOpen zeigt nur Luecken mit fehlendem Segment in der
  // Zukunft (Europe/Berlin); das Badge zeigt Historie weiter.
  // Echte Epoch-Minuten (wie absMinutes), keine Wandzeit: in der
  // doppelten Stunde der Zeitumstellung liefe Wandzeit rueckwaerts.
  const nowAbs = Math.floor(nowMs / 60000);
  const shiftFilters = {
    stationId: stationFilter, personId: personFilter, onlyOpen, nowAbs,
  };
  // Deckung immer aus allen Schichten (Personenfilter darf keine
  // Luecke erzeugen); Vortag mit materialisieren, damit ein
  // Uebernacht-Bedarfsfenster am ersten sichtbaren Tag zaehlt.
  const demandWindowList = effectiveDemandWindows(
    {
      demandTemplates: data?.demandTemplates ?? [],
      demandOverrides: data?.demandOverrides ?? [],
      demandOverrideDays: data?.demandOverrideDays ?? [],
    },
    [addDays(visibleDays[0], -1), ...visibleDays]);
  const demandCoverageList = demandCoverage(demandWindowList, data?.slots ?? []);
  const filteredAll = filterShiftSlots(data?.slots ?? [], shiftFilters, demandCoverageList);
  // Karten auch fuer die Fortsetzung einer Uebernacht-Schicht vom
  // Vortag (z. B. Sonntag vor der Woche -> Montag), damit der
  // Fortsetzungs-Block seine Karte findet.
  const visibleSlotIds = new Set(visibleDays.flatMap(date =>
    shiftDayEntries(data?.slots ?? [], date).map(entry => entry.slot.id)));
  // Keine Liste unter dem Kalender (29.12.): nur die im Kalender
  // angeklickte Schicht als Detailkarte mit ihren Aktionen.
  const cardSlots = filteredAll.filter(slot =>
    slot.id === selectedSlotId && visibleSlotIds.has(slot.id));
  const { fromHour, toHour } = shiftTimeRange(filteredAll, visibleDays);
  const hours = Array.from({ length: toHour - fromHour }, (_, i) => fromHour + i);
  const editingSlot = editingId === null
    ? null : (data?.slots ?? []).find(slot => slot.id === editingId) ?? null;
  // Daten einer anderen Woche (Navigation laedt noch oder ist
  // fehlgeschlagen) nie als leere Woche mit Luecken zeigen und
  // nicht dagegen anlegen: Konfliktpruefung waere falsch.
  const dataStale = data !== null
    && (loadedWeek !== weekStart || loadedTenantId !== tenantId);

  const stationOptions = [...(dataStale ? [] : data?.stations ?? [])];
  for (const slot of (dataStale ? [] : data?.slots ?? []).filter(slot => visibleSlotIds.has(slot.id))) {
    if (!stationOptions.some(station => station.id === slot.stationId)) {
      stationOptions.push({
        id: slot.stationId, name: slot.stationName, isActive: slot.stationActive,
      });
    }
  }
  for (const entry of (dataStale ? [] : [
    ...(data?.demandTemplates ?? []), ...(data?.demandOverrides ?? []),
    ...(data?.demandOverrideDays ?? []),
  ])) {
    if (!stationOptions.some(station => station.id === entry.stationId)) {
      stationOptions.push({
        id: entry.stationId, name: entry.stationName, isActive: entry.stationActive,
      });
    }
  }
  const personOptions = new Map<number, string>();
  for (const person of dataStale ? [] : data?.members ?? []) personOptions.set(person.membershipId, person.displayName);
  for (const slot of (dataStale ? [] : data?.slots ?? []).filter(slot => visibleSlotIds.has(slot.id))) {
    for (const person of slot.participants) {
      if (!personOptions.has(person.membershipId)) {
        personOptions.set(person.membershipId, person.displayName);
      }
    }
  }
  const sortedPersons = [...personOptions.entries()]
    .map(([membershipId, displayName]) => ({ membershipId, displayName }))
    .sort((a, b) => a.displayName.localeCompare(b.displayName, 'de-DE'));

  // Bedarfszeilen je sichtbarem Tag: Fenster, die den Tag
  // ueberlappen (inkl. Uebernacht vom Vortag), Station-Filter
  // beachten; ohne Fenster eine neutrale Zeile je Station.
  type DemandRow = {
    key: string; stationId: number; stationName: string;
    stationActive: boolean; marker: boolean; coverage: DemandCoverage | null;
    slice: DemandWindowDaySlice | null;
  };
  const demandDays = visibleDays.map(date => {
    const dayStart = absMinutes(date, '00:00') ?? 0;
    // Folgetag-Mitternacht statt +1440 (Zeitumstellung 23/25 Std.).
    const dayEnd = absMinutes(addDays(date, 1), '00:00') ?? dayStart;
    const windows = demandCoverageList.filter(window =>
      (stationFilter === '' || window.stationId === Number(stationFilter))
      && window.startAbs < dayEnd && dayStart < window.endAbs);
    // onlyOpen: Luecke im Tagesausschnitt (geclippt) und noch in
    // der Zukunft, nicht irgendeine Luecke des Gesamtfensters.
    const rows: DemandRow[] = windows
      .filter(window => !onlyOpen
        || demandWindowHasOpenDayGap(window, date, nowAbs))
      .map(window => ({
        key: `${window.source}-${window.id ?? 'x'}-${window.date}-${window.stationId}`,
        stationId: window.stationId, stationName: window.stationName,
        stationActive: window.stationActive,
        marker: window.source === 'override', coverage: window,
        slice: demandWindowDaySlice(window, date),
      }));
    if (!onlyOpen && data && !dataStale) {
      const universe = stationFilter !== ''
        ? stationOptions.filter(station => String(station.id) === stationFilter)
        : [...data.stations, ...stationOptions.filter(station =>
          station.isActive === false
          && (windows.some(window => window.stationId === station.id)
            || demandOverrideMarker(station.id, date) !== null))];
      for (const station of universe) {
        const marker = demandOverrideMarker(station.id, date) !== null;
        // Leerer Override-Marker bleibt als eigene Zeile sichtbar,
        // auch wenn ein Uebernacht-Fenster des Vortags in den Tag
        // spillt: sonst waere der Reset nicht erreichbar. Startet
        // dagegen ein Override-Fenster an dem Tag, traegt dessen
        // Zeile den Marker schon.
        const overrideStartsToday = windows.some(window =>
          window.stationId === station.id
          && window.source === 'override' && window.date === date);
        if (windows.some(window => window.stationId === station.id)
          && !(marker && !overrideStartsToday)) continue;
        rows.push({
          key: `unset-${station.id}-${date}`,
          stationId: station.id, stationName: station.name,
          stationActive: station.isActive !== false,
          marker,
          coverage: null, slice: null,
        });
      }
    }
    return {
      date,
      summary: demandDaySummary(demandCoverageList, date, stationFilter || null),
      rows: onlyOpen ? rows : rows.sort((a, b) =>
        a.stationName.localeCompare(b.stationName, 'de-DE')
        || (a.coverage?.startAbs ?? 0) - (b.coverage?.startAbs ?? 0)),
    };
  }).filter(day => !onlyOpen || day.rows.length > 0);

  // --- Validierung im FormSheet (sichtbar, vor dem Speichern) ---
  const formDates = editingId !== null ? [form.date]
    : form.repeat === 'none' ? [...form.dates].sort() : seriesDatesFor(form);
  const conflicts = data ? findShiftConflicts({
    dates: formDates, startsAt: form.startsAt, endsAt: form.endsAt,
    personId: form.personId, slots: data.slots, editingId,
  }) : [];
  const validation: string[] = [];
  if (formOpen && data) {
    if (form.stationId === '') validation.push('Bitte eine Station auswählen.');
    else if (!data.stations.some(station => station.id === form.stationId)) {
      validation.push('Die gewählte Station ist deaktiviert. Bitte eine aktive Station auswählen.');
    }
    if (form.notes.trim().length > 500) validation.push('Die Bemerkungen dürfen höchstens 500 Zeichen lang sein.');
    if (editingId === null && form.repeat !== 'none') {
      if (!form.date) validation.push('Bitte ein Startdatum für die Serie angeben.');
      if (!form.seriesUntil || form.seriesUntil < form.date) {
        validation.push('Bitte ein Enddatum für die Serie angeben, das nicht vor dem Startdatum liegt.');
      }
      if (form.repeat === 'weekly' && form.weekdays.length === 0) {
        validation.push('Bitte mindestens einen Wochentag für die Serie auswählen.');
      }
      if (formDates.length > 366) {
        validation.push('Eine Serie darf höchstens 366 Termine haben. Bitte ein früheres Enddatum wählen.');
      }
    }
    if (formDates.length === 0 || formDates.some(date => !date)) {
      validation.push(editingId === null && form.repeat !== 'none'
        ? 'Die Serie enthält keinen Termin. Bitte Wochentage und Enddatum prüfen.'
        : 'Bitte mindestens einen Tag auswählen.');
    }
    const start = minutesOf(form.startsAt);
    const end = minutesOf(form.endsAt);
    if (start === null || end === null) {
      validation.push('Bitte gültige Start- und Endzeiten angeben (HH:MM).');
    } else if (start === end) {
      validation.push('Start- und Endzeit dürfen nicht gleich sein. Das Ende muss nach dem Beginn liegen oder am Folgetag enden.');
    }
    for (const date of formDates) {
      const interval = slotInterval(date, form.startsAt, form.endsAt);
      if (interval && nowAbs !== null && interval.end <= nowAbs) {
        validation.push(`${formatGermanDate(date)}: Diese Schicht wäre bereits beendet (Europe/Berlin).`);
      }
    }
    const personName = data.members.find(
      person => String(person.membershipId) === form.personId)?.displayName;
    for (const conflict of conflicts) {
      validation.push(`Doppelbelegung: ${personName ?? 'Die gewählte Person'} ist am ${formatGermanDate(conflict.slotDate)} bereits in einer anderen Schicht eingetragen (überschneidende Zeit).`);
    }
  }
  const uniqueValidation = [...new Set(validation)];
  const overnight = minutesOf(form.startsAt) !== null && minutesOf(form.endsAt) !== null
    && (minutesOf(form.endsAt) ?? 0) < (minutesOf(form.startsAt) ?? 0);

  async function saveSlot(event: React.FormEvent) {
    event.preventDefault();
    if (saving || savingRef.current || !data) return;
    setSubmitAttempted(true);
    if (uniqueValidation.length > 0) {
      setFormError('Bitte die markierten Punkte prüfen. Es wurde nichts gespeichert.');
      return;
    }
    savingRef.current = true;
    setSaving(true);
    setFormError('');
    // Konfliktpruefung gegen frischen Stand im Fenster um die
    // Zieltage: deckt auch ein Bearbeitungs-Datum ausserhalb der
    // gezeigten Woche und seit dem Laden angelegte Schichten ab.
    // Schlaegt das Laden fehl, wird nichts gespeichert. Lange
    // Serien sprengen das Ladefenster der API; dort prueft der
    // Server atomar alle Termine und lehnt komplett ab (#212).
    const freshSpanDays = formDates.length > 0
      ? Math.round((Date.parse(formDates[formDates.length - 1])
        - Date.parse(formDates[0])) / 86400000) : 0;
    try {
      if (freshSpanDays > 60) throw new Error('skip-fresh-check');
      const freshFrom = addDays(formDates[0], -1);
      const freshTo = addDays(formDates[formDates.length - 1], 1);
      const freshResponse = await fetch(
        `api/shifts.php?tenantId=${tenantId}&from=${freshFrom}&to=${freshTo}`);
      const freshBody = await freshResponse.json().catch(() => ({}));
      if (!freshResponse.ok) throw new Error(freshBody.error || 'Laden fehlgeschlagen.');
      const freshSlots = (freshBody.slots ?? []) as Shift[];
      const freshConflicts = findShiftConflicts({
        dates: formDates, startsAt: form.startsAt, endsAt: form.endsAt,
        personId: form.personId, slots: freshSlots, editingId,
      });
      const freshProblems: string[] = [];
      // Station kann seit dem Laden deaktiviert worden sein: dann
      // gar nicht erst schreiben, statt den Server-Fehler abzuwarten.
      const freshStations = (freshBody.stations ?? []) as Station[];
      if (!freshStations.some(station => station.id === form.stationId)) {
        freshProblems.push('Die gewählte Station ist deaktiviert. Bitte eine aktive Station auswählen.');
      }
      const freshPersonName = data.members.find(
        person => String(person.membershipId) === form.personId)?.displayName;
      for (const conflict of freshConflicts) {
        freshProblems.push(`Doppelbelegung: ${freshPersonName ?? 'Die gewählte Person'} ist am ${formatGermanDate(conflict.slotDate)} bereits in einer anderen Schicht eingetragen (überschneidende Zeit).`);
      }
      if (freshProblems.length > 0) {
        setFormError(`Aktueller Stand: ${[...new Set(freshProblems)].join(' ')} Es wurde nichts gespeichert.`);
        await load();
        savingRef.current = false;
        setSaving(false);
        return;
      }
    } catch (freshError) {
      if (!(freshError instanceof Error) || freshError.message !== 'skip-fresh-check') {
        setFormError('Die Konfliktprüfung war nicht möglich (Verbindung?). Es wurde nichts gespeichert. Bitte erneut versuchen.');
        savingRef.current = false;
        setSaving(false);
        return;
      }
    }
    const problems: string[] = [];
    let saved = 0;
    try {
      if (editingId !== null) {
        await request({
          action: 'update', slotId: editingId, stationId: form.stationId,
          date: form.date, notes: form.notes, startsAt: form.startsAt,
          endsAt: form.endsAt, capacity: 1, scope: form.scope,
          // Person-Sync atomar im Backend (auch Altbestand > 1).
          membershipId: data.canAssign
            ? (form.personId === '' ? null : Number(form.personId)) : undefined,
        });
        saved = 1;
      } else if (form.repeat !== 'none') {
        // Serie als ein atomarer Request: Konflikt an einem Termin
        // lehnt alle ab, der Server nennt den Tag (#212).
        await request({
          action: 'create', stationId: form.stationId, date: form.date,
          notes: form.notes, startsAt: form.startsAt, endsAt: form.endsAt,
          capacity: 1,
          series: {
            frequency: form.repeat, until: form.seriesUntil,
            weekdays: form.repeat === 'weekly' ? form.weekdays : undefined,
          },
          membershipId: data.canAssign
            ? (form.personId === '' ? null : Number(form.personId)) : undefined,
        });
        saved = formDates.length;
      } else {
        const remaining: string[] = [];
        for (const date of formDates) {
          try {
            await request({
              action: 'create', stationId: form.stationId, date, notes: form.notes,
              startsAt: form.startsAt, endsAt: form.endsAt, capacity: 1,
              membershipId: data.canAssign
                ? (form.personId === '' ? null : Number(form.personId)) : undefined,
            });
            saved += 1;
          } catch (createError) {
            remaining.push(date);
            problems.push(`${formatGermanDate(date)}: ${
              createError instanceof Error ? createError.message : 'Anlegen fehlgeschlagen.'}`);
          }
        }
        if (remaining.length > 0) {
          // Nur nicht angelegte Tage bleiben ausgewaehlt: erneutes
          // Speichern legt nichts doppelt an.
          setForm(current => ({ ...current, dates: remaining }));
        }
      }
      await load();
      if (problems.length > 0) {
        setFormError(`${saved > 0 ? `${saved} Schicht(en) gespeichert. ` : ''}${problems.join(' ')}`);
        return;
      }
      // Rueckkehr in dieselbe Woche mit gleichen Filtern: weekStart,
      // selectedDate und Filter bleiben unveraendert.
      closeForm();
      setNotice(editingId === null
        ? (form.repeat !== 'none'
          ? `Serie mit ${formDates.length} Terminen wurde angelegt.`
          : formDates.length > 1 ? `${formDates.length} Schichten wurden angelegt.` : 'Schicht wurde angelegt.')
        : form.scope === 'all' ? 'Alle Termine der Serie wurden aktualisiert.'
        : form.scope === 'following' ? 'Dieser und alle folgenden Termine wurden aktualisiert.'
        : 'Schicht wurde aktualisiert.');
    } catch (saveError) {
      setFormError(saveError instanceof Error ? saveError.message : 'Die Änderung konnte nicht gespeichert werden.');
      await load();
    } finally {
      savingRef.current = false;
      setSaving(false);
    }
  }


  function createAt(date: string, event: React.MouseEvent<HTMLDivElement>) {
    if (!data?.canManage || date < today) return;
    // Kompakte Wochenliste (Smartphone): keine Zeitachse, also keine
    // aus der Klickposition geratene Startzeit.
    if (viewMode === 'week' && window.matchMedia('(max-width: 760px)').matches) {
      openCreate(date);
      return;
    }
    const rect = event.currentTarget.getBoundingClientRect();
    const minutes = fromHour * 60 + ((event.clientY - rect.top) / HOUR_HEIGHT) * 60;
    const snapped = Math.max(0, Math.min(23 * 60 + 30, Math.floor(minutes / 30) * 30));
    openCreate(date, timeFromMinutes(snapped));
  }

  // Zeitachse ohne Maus: Spur fokussieren, mit Pfeil auf/ab die
  // Startzeit in 30-Minuten-Schritten waehlen (Bild auf/ab: Stunde,
  // Pos1/Ende: Anfang/Ende der Achse), Eingabe/Leertaste legt dort
  // eine Schicht an – gleiches Ziel wie der Klick in createAt.
  function clampAxisMinutes(minutes: number) {
    return Math.max(fromHour * 60,
      Math.min(toHour * 60 - 30, 23 * 60 + 30, minutes));
  }

  function axisMinutesFor(date: string) {
    return axisCursor?.date === date
      ? clampAxisMinutes(axisCursor.minutes)
      : clampAxisMinutes(8 * 60);
  }

  function onAxisFocus(date: string, event: React.FocusEvent<HTMLDivElement>) {
    if (event.target !== event.currentTarget) return;
    setAxisCursor({ date, minutes: axisMinutesFor(date) });
  }

  function onAxisBlur(event: React.FocusEvent<HTMLDivElement>) {
    if (event.target !== event.currentTarget) return;
    setAxisCursor(null);
  }

  function onAxisKeyDown(date: string, event: React.KeyboardEvent<HTMLDivElement>) {
    // Tasten auf Schichtbloecken (Kinder der Spur) nicht abfangen.
    if (event.target !== event.currentTarget) return;
    if (!data?.canManage || date < today) return;
    const current = axisMinutesFor(date);
    const step: Record<string, number> = {
      ArrowDown: 30, ArrowUp: -30, PageDown: 60, PageUp: -60,
    };
    if (event.key in step) {
      event.preventDefault();
      setAxisCursor({ date, minutes: clampAxisMinutes(current + step[event.key]) });
    } else if (event.key === 'Home' || event.key === 'End') {
      event.preventDefault();
      setAxisCursor({
        date,
        minutes: clampAxisMinutes(event.key === 'Home' ? fromHour * 60 : toHour * 60),
      });
    } else if (event.key === 'Enter' || event.key === ' ') {
      event.preventDefault();
      if (viewMode === 'week' && window.matchMedia('(max-width: 760px)').matches) {
        openCreate(date);
        return;
      }
      openCreate(date, timeFromMinutes(current));
    }
  }

  const rangeLabel = viewMode === 'week'
    ? `${formatGermanDate(weekStart)} – ${formatGermanDate(addDays(weekStart, 6))}`
    : formatDate(selectedDate);

  return <div className="shifts-page">
    {error && <p className="error" role="alert">{error}</p>}
    {notice && <p className="ok shifts-notice" role="status">{notice}</p>}

    <section className="card shifts-calendar" aria-label="Schichtkalender">
      <div className="shifts-cal-head">
        <div>
          <h2>Schichtkalender</h2>
          <p className="shifts-cal-range">{rangeLabel} · Alle Zeiten Europe/Berlin</p>
        </div>
        <div className="shifts-cal-nav">
          <IconButton icon="previous" className="ghost" mode={navButtonMode}
            label={viewMode === 'week' ? 'Vorherige Woche' : 'Vorheriger Tag'}
            visibleLabel="Zurück" onClick={() => move(-1)} />
          <IconButton icon="today" className="ghost" mode={navButtonMode}
            label="Heute" onClick={goToday} />
          <IconButton icon="next" className="ghost" mode={navButtonMode}
            label={viewMode === 'week' ? 'Nächste Woche' : 'Nächster Tag'}
            visibleLabel="Weiter" onClick={() => move(1)} />
          <div className="shifts-view-toggle" role="group" aria-label="Ansicht">
            <IconButton icon="week" className={viewMode === 'week' ? '' : 'ghost'}
              mode={navButtonMode} label="Woche"
              aria-pressed={viewMode === 'week'} onClick={() => setViewMode('week')} />
            <IconButton icon="day" className={viewMode === 'day' ? '' : 'ghost'}
              mode={navButtonMode} label="Tag"
              aria-pressed={viewMode === 'day'} onClick={() => {
                if (!days.includes(selectedDate)) {
                  setSelectedDate(days.includes(today) ? today : weekStart);
                }
                setViewMode('day');
              }} />
          </div>
          {data?.canManage && !dataStale && <IconButton icon="plus" alwaysText={!compactNav}
            mode={navButtonMode} label="Neue Schicht"
            disabled={data.stations.length === 0 || dataStale || loading}
            onClick={() => openCreate()} />}
        </div>
      </div>
      {data?.canManage && !dataStale && data.stations.length === 0 &&
        <p>Es gibt keine aktive Station, für die Schichten angelegt werden können.</p>}

      <div className="shifts-filters">
        <label>Station
          <select value={stationFilter} onChange={e => setStationFilter(e.target.value)}>
            <option value="">Alle Stationen</option>
            {stationOptions.map(station =>
              <option key={station.id} value={station.id}>
                {station.name}{station.isActive === false ? ' (deaktiviert)' : ''}
              </option>)}
            {stationFilter !== '' && !stationOptions.some(
              station => String(station.id) === stationFilter) &&
              <option value={stationFilter}>Station (Filter aktiv)</option>}
          </select>
        </label>
        <label>Person
          <select value={personFilter} onChange={e => setPersonFilter(e.target.value)}>
            <option value="">Alle Personen</option>
            {sortedPersons.map(person =>
              <option key={person.membershipId} value={person.membershipId}>{person.displayName}</option>)}
            {personFilter !== '' && !sortedPersons.some(
              person => String(person.membershipId) === personFilter) &&
              <option value={personFilter}>Person (Filter aktiv)</option>}
          </select>
        </label>
        <label className="shifts-open-filter">
          <input type="checkbox" checked={onlyOpen}
            onChange={e => setOnlyOpen(e.target.checked)} />
          Nur Lücken (Bedarf nicht gedeckt)
        </label>
        {data?.canDemand && !dataStale && <IconButton icon="list"
          alwaysText={!compactNav} mode={compactNav ? 'icon' : buttonDisplayMode}
          label="Wochen-Template festlegen"
          disabled={data.stations.length === 0 || loading}
          onClick={openDemand} />}
        {filtersActive && <IconButton icon="reset" className="ghost"
          mode={buttonDisplayMode} label="Filter zurücksetzen" onClick={() => {
            setStationFilter(''); setPersonFilter(''); setOnlyOpen(false);
          }} />}
      </div>

      {viewMode === 'day' && <div className="shifts-day-chips" role="group" aria-label="Tag auswählen">
        {days.map(date => <button key={date} type="button"
          className={`${date === selectedDate ? '' : 'ghost'}${date === today ? ' shifts-day-chip-today' : ''}`}
          aria-pressed={date === selectedDate}
          aria-label={`${formatDate(date)}${date === today ? ', heute' : ''}`}
          onClick={() => setSelectedDate(date)}>
          <span>{formatGermanWeekdayShort(date)}</span>
          <span className="shifts-day-chip-date">{formatGermanDayMonth(date)}</span>
          {/* Mobil passt nur die Tageszahl in den Chip (sieben Chips
              nebeneinander), das volle Datum steht im aria-label. */}
          <span className="shifts-day-chip-day" aria-hidden="true">{Number(date.slice(8, 10))}.</span>
        </button>)}
      </div>}

      {loading && !data
        ? <p>Schichtplan wird geladen …</p>
        : dataStale
          ? <p className="shifts-state" role="status">
            {loading ? 'Schichtplan wird geladen …'
              : 'Der Schichtplan konnte nicht geladen werden. Bitte erneut laden.'}
          </p>
          : data && <>
          {loading && <p className="shifts-state" role="status">Wird aktualisiert …</p>}
          <div className={`shifts-week ${viewMode === 'day' ? 'shifts-week-day' : ''}`}
            tabIndex={0} role="region"
            aria-label={viewMode === 'week'
              ? 'Kalenderwoche mit Zeitachse, bei Bedarf horizontal scrollbar'
              : 'Kalendertag mit Zeitachse, bei Bedarf horizontal scrollbar'}>
            <div className="shifts-time-axis" aria-hidden="true">
              <div className="shifts-axis-spacer" />
              {hours.map(hour => <div key={hour} className="shifts-axis-hour"
                style={{ height: HOUR_HEIGHT }}>{formatTime(timeFromMinutes(hour * 60))}</div>)}
            </div>
            {visibleDays.map(date => {
              const dayEntriesAll = shiftDayEntries(data.slots, date);
              const dayEntries = shiftDayEntries(filteredAll, date);
              const summary = demandDaySummary(
                demandCoverageList, date, stationFilter || null);
              return <section key={date}
                className={`shifts-cal-day ${date === today ? 'shifts-today' : ''} ${summary.type === 'gap' ? 'shifts-day-gap' : ''}`}
                aria-label={`${formatDate(date)}${date === today ? ', heute' : ''}`}>
                {viewMode === 'week' && <header className="shifts-cal-day-head">
                  <button type="button" className="ghost shifts-day-title"
                    aria-label={`${formatDate(date)}${date === today ? ', heute' : ''} als Tag anzeigen`}
                    onClick={() => showDay(date)}>
                    <span>{formatGermanWeekdayShort(date)}</span>
                    <strong>{formatGermanDayMonth(date)}</strong>
                  </button>
                  <span className={`badge shifts-demand-badge shifts-demand-badge--${summary.type}`}>
                    {demandSummaryLabel(summary)}
                  </span>
                  {data.canManage && date >= today && data.stations.length > 0 &&
                    <IconButton icon="plus" className="ghost shifts-day-add"
                      mode={compactNav ? 'icon' : buttonDisplayMode}
                      label={`Schicht am ${formatDate(date)} anlegen`}
                      visibleLabel="Schicht"
                      onClick={() => openCreate(date)} />}
                </header>}
                <div className="shifts-cal-track"
                  style={{ height: (toHour - fromHour) * HOUR_HEIGHT }}
                  title={data.canManage && date >= today && data.stations.length > 0
                    ? 'Klicken, um hier eine Schicht anzulegen' : undefined}
                  tabIndex={data.canManage && date >= today && data.stations.length > 0 ? 0 : undefined}
                  role={data.canManage && date >= today && data.stations.length > 0 ? 'group' : undefined}
                  aria-label={data.canManage && date >= today && data.stations.length > 0
                    ? `Zeitachse ${formatDate(date)}: Startzeit ${formatTime(timeFromMinutes(axisMinutesFor(date)))} Uhr. Pfeil auf und ab wählt die Startzeit, Eingabe legt dort eine Schicht an.`
                    : undefined}
                  onFocus={event => onAxisFocus(date, event)}
                  onBlur={onAxisBlur}
                  onKeyDown={event => onAxisKeyDown(date, event)}
                  onClick={event => createAt(date, event)}>
                  {axisCursor?.date === date && data.canManage && date >= today && data.stations.length > 0 &&
                    <div className="shifts-axis-cursor"
                      style={{ top: ((axisMinutesFor(date) - fromHour * 60) / 60) * HOUR_HEIGHT }}>
                      <span aria-live="polite">
                        {formatTime(timeFromMinutes(axisMinutesFor(date)))} Uhr
                      </span>
                    </div>}
                  {dayEntries.length === 0 && <p className="shifts-cal-empty">
                    {filtersActive && dayEntriesAll.length > 0
                      ? 'Keine Schicht (Filter aktiv)'
                      : 'Keine Schicht'}
                  </p>}
                  {layoutShiftEntries(dayEntries).map(item => {
                    const slot = item.slot;
                    return <button key={`${slot.id}-${item.continuation ? 'fortsetzung' : 'start'}`} type="button"
                      className={`shifts-block ${item.continuation ? 'shifts-block-continuation' : ''} ${!slot.isActive || !slot.stationActive ? 'shifts-block-inactive' : ''} ${slot.isPast ? 'shifts-block-past' : ''} ${selectedSlotId === slot.id ? 'shifts-block-selected' : ''}`}
                      style={{
                        top: ((item.topMin - fromHour * 60) / 60) * HOUR_HEIGHT,
                        height: Math.max(HOUR_HEIGHT,
                          ((item.endMin - item.topMin) / 60) * HOUR_HEIGHT - 2),
                        left: `calc(${(item.column / item.columns) * 100}% + 2px)`,
                        width: `calc(${100 / item.columns}% - 4px)`,
                      }}
                      aria-label={`${slot.label}, ${item.continuation ? `Fortsetzung vom Vortag, begonnen ${formatDate(slot.date)} ${formatTime(slot.startsAt)} Uhr, endet ${formatTime(slot.endsAt)} Uhr` : `${formatDate(slot.date)}, ${formatTime(slot.startsAt)} bis ${formatTime(slot.endsAt)}${item.overnight ? ' am Folgetag' : ''}`}, ${slot.stationName}. ${slot.participants.length > 0 ? `Person: ${slot.participants.map(p => p.displayName).join(', ')}.` : 'Noch keine Person eingetragen.'} Anklicken oder Eingabe öffnet die Details.`}
                      onClick={event => {
                        event.stopPropagation();
                        openDetail(slot.id);
                      }}>
                      <span className="shifts-block-time">
                        {item.continuation
                          ? `00:00–${formatTime(slot.endsAt)} · Fortsetzung`
                          : `${formatTime(slot.startsAt)}–${formatTime(slot.endsAt)}${item.overnight ? ' Folgetag' : ''}`}
                      </span>
                      <strong>{slot.label}</strong>
                      <span>{slot.stationName}</span>
                      <span>{slot.participants.length > 0
                        ? slot.participants.map(p => p.displayName).join(', ')
                        : 'Noch niemand'}</span>
                      <span>{!slot.isActive ? 'Deaktiviert'
                        : !slot.stationActive ? 'Station deaktiviert'
                        : slot.isPast ? 'Vergangen'
                        : slot.participants.length > 0 ? 'Besetzt' : 'Frei'}</span>
                    </button>;
                  })}
                </div>
              </section>;
            })}
          </div>
          <p className="shifts-legend">
            <span className="shifts-legend-gap">Lücke</span> = Besetzung unter Min-Bedarf.
            Bedarf nicht festgelegt ist neutral (keine Lücke), 0 = keiner gebraucht.
            Übernacht-Schichten stehen am Folgetag als Fortsetzung.
            Schichtblock antippen (Tastatur: Eingabe) öffnet die Details als Ansicht; geändert wird über Bearbeiten im Formular.
            {data.canManage && data.stations.length > 0 ? ' Leere Zeit im Kalender antippen legt dort eine Schicht an. Mit der Tastatur: Zeitachse eines Tages fokussieren, Startzeit mit Pfeil auf/ab wählen, Eingabe legt die Schicht an.' : ''}
          </p>
        </>}
    </section>

    {data && !dataStale && <section className="card shifts-demand" aria-label="Bedarf">
      <h2>Bedarf</h2>
      {demandDays.every(day => day.rows.length === 0)
        ? <p className="shifts-state">{onlyOpen
          ? 'Keine Lücken im sichtbaren Zeitraum.'
          : 'Keine Bedarfszeilen für die Auswahl.'}</p>
        : demandDays.map(day => <div key={day.date} className="shifts-demand-day">
          <h3>{formatDate(day.date)}
            {viewMode === 'day' && <span className={`badge shifts-demand-badge shifts-demand-badge--${day.summary.type}`}>
              {demandSummaryLabel(day.summary)}
            </span>}
          </h3>
          <ul className="shifts-demand-rows">
            {day.rows.map(row => row.coverage
              ? <li key={row.key}
                className={`shifts-demand-row shifts-demand-row--${row.coverage.stationActive ? row.slice!.status : 'unset'}`}>
                <div className="shifts-demand-row-main">
                  <strong>{formatTime(row.coverage.startsAt)}–{formatTime(row.coverage.endsAt)}
                    {(minutesOf(row.coverage.endsAt) ?? 0) < (minutesOf(row.coverage.startsAt) ?? 0)
                      ? ' Folgetag' : ''}</strong>
                  <span>{row.coverage.stationName}
                    {row.coverage.stationActive ? '' : ' (deaktiviert)'}
                    {row.coverage.date < day.date ? ' · begonnen am Vortag' : ''}</span>
                  <span>Bedarf {row.coverage.minPersons}–{row.coverage.maxPersons}
                    {row.coverage.stationActive
                      ? ` · besetzt ${row.slice!.occupiedMin === row.slice!.occupiedMax
                        ? row.slice!.occupiedMin
                        : `${row.slice!.occupiedMin}–${row.slice!.occupiedMax}`}`
                      : ''}
                    {' · '}{demandCoverageLabel(row.coverage, row.slice!)}
                    {' · '}{row.coverage.source === 'template'
                      ? `Template${demandValidityLabel(row.coverage)
                        ? `, ${demandValidityLabel(row.coverage)}` : ''}`
                      : 'angepasst für diesen Tag'}</span>
                  {row.coverage.notes && <span className="shifts-state">
                    Bemerkung: {row.coverage.notes}</span>}
                </div>
                {/* Deaktivierte Station: kein Bearbeiten/Speichern,
                    aber Aufraeumen (Template loeschen bzw. Override
                    zuruecksetzen) mit Bestaetigung wie sonst. */}
                {data.canDemand &&
                <div className="shifts-demand-row-actions">
                  {row.coverage.stationActive &&
                  <IconButton icon="edit" className="ghost" mode={buttonDisplayMode}
                    label={`Bedarf bearbeiten: ${row.coverage.stationName}, ${formatDate(row.coverage.date)}, ${formatTime(row.coverage.startsAt)} bis ${formatTime(row.coverage.endsAt)} Uhr`}
                    visibleLabel="Bearbeiten"
                    onClick={() => row.coverage!.source === 'template'
                      ? openDemandTemplateWindow(row.coverage!)
                      : openDemandOverride(row.coverage!.stationId, row.coverage!.date)} />}
                  {row.coverage.stationActive && row.coverage.source === 'template' &&
                  <IconButton icon="day" className="ghost" mode={buttonDisplayMode}
                    label={`Bedarf nur für diesen Tag anpassen: ${row.coverage.stationName}, ${formatDate(row.coverage.date)}`}
                    visibleLabel="Tag anpassen"
                    onClick={() => openDemandOverride(
                      row.coverage!.stationId, row.coverage!.date)} />}
                  {!row.coverage.stationActive
                    && row.coverage.source === 'template'
                    && row.coverage.templateId !== null &&
                  <IconButton icon="trash" className="ghost shifts-danger-action"
                    mode={buttonDisplayMode}
                    label={`Template-Fenster löschen: ${row.coverage.stationName}, ${formatTime(row.coverage.startsAt)} bis ${formatTime(row.coverage.endsAt)} Uhr`}
                    visibleLabel="Löschen"
                    onClick={() => confirmDeleteDemandTemplate({
                      id: row.coverage!.templateId!,
                      stationId: row.coverage!.stationId,
                      stationName: row.coverage!.stationName,
                      stationActive: false, weekday: row.coverage!.weekday,
                      startsOn: row.coverage!.startsOn,
                      endsOn: row.coverage!.endsOn,
                      startsAt: row.coverage!.startsAt,
                      endsAt: row.coverage!.endsAt,
                      minPersons: row.coverage!.minPersons,
                      maxPersons: row.coverage!.maxPersons,
                      notes: row.coverage!.notes,
                    }, false)} />}
                  {row.coverage.source === 'override' &&
                  <IconButton icon="reset" className="ghost" mode={buttonDisplayMode}
                    label={`Auf Template zurücksetzen: ${row.coverage.stationName}, ${formatDate(row.coverage.date)}`}
                    visibleLabel="Auf Template zurücksetzen"
                    onClick={() => confirmResetDemand(
                      row.coverage!.stationId, row.coverage!.stationName,
                      row.coverage!.date, false)} />}
                </div>}
              </li>
              : <li key={row.key} className="shifts-demand-row shifts-demand-row--unset">
                <div className="shifts-demand-row-main">
                  <strong>{row.stationName}{row.stationActive ? '' : ' (deaktiviert)'}</strong>
                  <span>{row.marker
                    ? 'angepasst: kein Bedarf festgelegt'
                    : 'Bedarf nicht festgelegt'}</span>
                </div>
                {data.canDemand && (row.stationActive || row.marker) &&
                <div className="shifts-demand-row-actions">
                  {row.stationActive &&
                  <IconButton icon="day" className="ghost" mode={buttonDisplayMode}
                    label={`Bedarf nur für diesen Tag anpassen: ${row.stationName}, ${formatDate(day.date)}`}
                    visibleLabel="Tag anpassen"
                    onClick={() => openDemandOverride(row.stationId, day.date)} />}
                  {row.marker &&
                  <IconButton icon="reset" className="ghost" mode={buttonDisplayMode}
                    label={`Auf Template zurücksetzen: ${row.stationName}, ${formatDate(day.date)}`}
                    visibleLabel="Auf Template zurücksetzen"
                    onClick={() => confirmResetDemand(
                      row.stationId, row.stationName, day.date, false)} />}
                </div>}
              </li>)}
          </ul>
        </div>)}
    </section>}

    {error && <IconButton icon="retry" className="ghost shifts-retry"
      mode={buttonDisplayMode} label="Schichtplan erneut laden"
      onClick={() => void load()} />}

    {data && !dataStale && detailOpen && cardSlots.length > 0 &&
    <div className="shifts-dialog-backdrop" onClick={closeDetail}>
    <section ref={detailDialogRef} tabIndex={-1} aria-label="Ausgewählte Schicht" role="dialog" aria-modal="true"
      className="shifts-detail-overlay" onClick={event => event.stopPropagation()}>
      <div className="shifts-detail-head">
        <h2 className="shifts-cards-title">Ausgewählte Schicht</h2>
        <IconButton icon="close" className="ghost" mode={buttonDisplayMode}
          label="Details schließen" onClick={closeDetail} />
      </div>
      <div className="shifts-list">{cardSlots.map(slot => <article
        className={`card shifts-card ${selectedSlotId === slot.id ? 'shifts-card-selected' : ''}`}
        key={slot.id} id={`shift-card-${slot.id}`} tabIndex={-1}>
        <div className="shifts-card-heading">
          <div>
            <h3>{slot.label}</h3>
            <p>{formatDate(slot.date)} · {slot.stationName} · {formatTime(slot.startsAt)}–{formatTime(slot.endsAt)}
              {(minutesOf(slot.endsAt) ?? 0) < (minutesOf(slot.startsAt) ?? 0) ? ' (Folgetag)' : ''}</p>
          </div>
          <span className="badge">
            {!slot.isActive ? 'Deaktiviert' : !slot.stationActive
              ? 'Station deaktiviert'
              : slot.participants.length > 0 ? 'Besetzt' : 'Frei'}
          </span>
        </div>
        {slot.seriesId && <p className="shifts-state">
          Serientermin – Bearbeiten und Löschen können für diesen Termin,
          alle Termine oder ab diesem Termin gelten.
        </p>}
        {slot.notes && <p className="shifts-state">Bemerkungen: {slot.notes}</p>}
        {slot.isPast && <p className="shifts-state">Vergangene Schicht</p>}
        <h4>Person</h4>
        {slot.participants.length === 0
          ? <p className="shifts-empty">Noch keine Person eingetragen.</p>
          : <ul className="shifts-people">{slot.participants.map(person => <li key={person.membershipId}>
            <span>{person.displayName}{person.membershipId === data.viewerMembershipId ? ' (Sie)' : ''}</span>
          </li>)}</ul>}
        {data.canManage && !slot.isActive && !slot.isPast && slot.stationActive &&
        <div className="shifts-actions shifts-manage-actions">
          <IconButton icon="retry" className="ghost" mode={buttonDisplayMode}
            label="Aktivieren" disabled={saving}
            onClick={() => void mutate(
              { action: 'reactivate', slotId: slot.id },
              'Schicht wurde aktiviert.')} />
        </div>}
        {data.canManage && slot.isActive &&
        <div className="shifts-actions shifts-manage-actions">
          {!slot.isPast && slot.stationActive &&
          <IconButton icon="edit" className="ghost" mode={buttonDisplayMode}
            label="Bearbeiten" onClick={() => { closeDetail(); edit(slot); }} />}
          <IconButton icon="trash" className="ghost shifts-danger-action"
            mode={buttonDisplayMode} label="Löschen"
            onClick={() => openConfirmation({
              title: slot.seriesId ? 'Serientermin löschen?' : 'Schicht löschen?',
              danger: true, series: Boolean(slot.seriesId),
              description: slot.seriesId
                ? 'Die ausgewählten Termine werden deaktiviert und bleiben in der Historie sichtbar; Eintragen ist danach nicht mehr möglich. Vergangene Termine bleiben unverändert.'
                : 'Die Schicht wird deaktiviert und bleibt in der Historie sichtbar; Eintragen ist danach nicht mehr möglich.',
              action: async (scope) => {
                const ok = await mutate(
                  { action: 'deactivate', slotId: slot.id, scope },
                  scope === 'all' ? 'Alle Termine der Serie wurden gelöscht.'
                    : scope === 'following'
                      ? 'Dieser und alle folgenden Termine wurden gelöscht.'
                      : 'Schicht wurde gelöscht.');
                if (ok) closeDetail();
              },
            })} />
        </div>}
      </article>)}</div>
    </section></div>}

    {formOpen && data && <FormSheet open
      title={editingId === null ? 'Schicht anlegen' : 'Schicht bearbeiten'}
      subtitle={`Woche ${formatGermanDate(weekStart)} – ${formatGermanDate(addDays(weekStart, 6))} · Zeiten Europe/Berlin · Nach dem Speichern geht es zurück in dieselbe Woche.`}
      dirty={JSON.stringify(form) !== initialForm}
      busy={saving} buttonDisplayMode={buttonDisplayMode} onClose={closeForm}>
      <form className="shifts-form" onSubmit={saveSlot} noValidate>
        <label>Station
          <select required value={form.stationId}
            onChange={e => setForm({
              ...form,
              stationId: e.target.value === '' ? '' : Number(e.target.value),
            })}>
            <option value="">Station auswählen</option>
            {data.stations.map(station =>
              <option key={station.id} value={station.id}>{station.name}</option>)}
            {form.stationId !== '' && !data.stations.some(s => s.id === form.stationId) &&
              <option disabled value={form.stationId}>
                {editingSlot?.stationName ?? 'Station'} (deaktiviert)
              </option>}
          </select>
        </label>
        <label className="shifts-wide" htmlFor="shift-slot-notes">Bemerkungen (optional)
          <textarea id="shift-slot-notes" maxLength={500} rows={3} value={form.notes}
            onChange={e => setForm({ ...form, notes: e.target.value })}
            placeholder="z. B. Übergabe, Besonderheiten" />
        </label>
        {editingId === null && <label>Wiederholung
          <select value={form.repeat}
            onChange={e => setForm({
              ...form, repeat: e.target.value as SlotForm['repeat'],
            })}>
            <option value="none">Keine Serie (einzelne Tage)</option>
            <option value="daily">Täglich (Serie)</option>
            <option value="weekly">Wöchentlich (Serie)</option>
          </select>
        </label>}
        {editingId === null && form.repeat !== 'none' && <>
          <label>Serie ab
            <input required type="date" lang="de-DE" title="Format TT.MM.JJJJ"
              min={localDateString()} value={form.date}
              onChange={e => setForm({
                ...form, date: e.target.value, dates: [e.target.value],
                weekdays: form.weekdays.length > 0 ? form.weekdays
                  : [isoWeekday(e.target.value)],
                seriesUntil: form.seriesUntil >= e.target.value
                  ? form.seriesUntil : addDays(e.target.value, 28),
              })} />
          </label>
          <label>Serie bis (einschließlich)
            <input required type="date" lang="de-DE" title="Format TT.MM.JJJJ"
              min={form.date || localDateString()} value={form.seriesUntil}
              onChange={e => setForm({ ...form, seriesUntil: e.target.value })} />
          </label>
          {form.repeat === 'weekly' &&
          <fieldset className="shifts-wide shifts-days-field">
            <legend>Wochentage der Serie</legend>
            <div className="shifts-day-checks">
              {WEEKDAY_LABELS.map((label, index) => {
                const weekday = index + 1;
                return <label key={weekday} className="shifts-day-check">
                  <input type="checkbox" checked={form.weekdays.includes(weekday)}
                    onChange={e => setForm({
                      ...form,
                      weekdays: e.target.checked
                        ? [...form.weekdays, weekday].sort()
                        : form.weekdays.filter(day => day !== weekday),
                    })} />
                  {label}
                </label>;
              })}
            </div>
          </fieldset>}
          <p className="shifts-wide shifts-state" role="status">
            {formDates.length > 0
              ? `Serie: ${formDates.length} Termin${formDates.length === 1 ? '' : 'e'}`
                + ` (${formatGermanDate(formDates[0])} bis ${formatGermanDate(formDates[formDates.length - 1])}).`
                + ' Einzelne Termine können später geändert oder gelöscht werden.'
              : 'Serie: noch kein Termin – bitte Wochentage und Enddatum prüfen.'}
          </p>
        </>}
        {editingId === null && form.repeat === 'none'
          ? <fieldset className="shifts-wide shifts-days-field">
            <legend>Tage in dieser Woche (mehrere möglich, keine Serie)</legend>
            <div className="shifts-day-checks">
              {days.map(date => <label key={date} className="shifts-day-check">
                <input type="checkbox" disabled={date < today}
                  checked={form.dates.includes(date)}
                  onChange={e => setForm({
                    ...form,
                    dates: e.target.checked
                      ? [...form.dates, date]
                      : form.dates.filter(day => day !== date),
                  })} />
                {formatGermanWeekdayShort(date)} {formatGermanDayMonth(date)}
              </label>)}
            </div>
          </fieldset>
          : editingId !== null && <label>Datum
            {/* min nur beim Anlegen: eine laufende Uebernacht-Schicht hat
                ihr Startdatum gestern und muss editierbar bleiben; der
                Server lehnt bereits beendete Zeiten ohnehin ab. */}
            <input required type="date" lang="de-DE" title="Format TT.MM.JJJJ" min={editingId === null ? localDateString() : undefined} value={form.date}
              onChange={e => setForm({ ...form, date: e.target.value, dates: [e.target.value] })} />
          </label>}
        {editingId !== null && editingSlot?.seriesId &&
        <fieldset className="shifts-wide shifts-days-field">
          <legend>Änderung gilt für</legend>
          <div className="shifts-day-checks">
            {([
              ['single', 'Nur dieser Termin'],
              ['following', 'Dieser und alle folgenden'],
              ['all', 'Alle Termine der Serie'],
            ] as [ShiftScope, string][]).map(([scope, label]) =>
              <label key={scope} className="shifts-day-check">
                <input type="radio" name="shift-scope" value={scope}
                  checked={form.scope === scope}
                  onChange={() => setForm({ ...form, scope })} />
                {label}
              </label>)}
          </div>
          <p className="shifts-state">
            Vergangene und gelöschte Termine bleiben unverändert.
            „Nur dieser Termin“ löst ihn aus der Serie.
          </p>
        </fieldset>}
        <label>Beginn
          <input required type="time" lang="de-DE" title="Format HH:MM" value={form.startsAt}
            onChange={e => setForm({ ...form, startsAt: e.target.value })} />
        </label>
        <label>Ende
          <input required type="time" lang="de-DE" title="Format HH:MM" value={form.endsAt}
            onChange={e => setForm({ ...form, endsAt: e.target.value })} />
        </label>
        {/* Genau eine Person je Eintrag; weitere Personen bekommen
            einen eigenen Eintrag zur gleichen Zeit. */}
        {data.canAssign && <label>Person (optional)
          <select value={form.personId}
            onChange={e => setForm({ ...form, personId: e.target.value })}>
            <option value="">Keine Person</option>
            {data.members.map(person =>
              <option key={person.membershipId} value={person.membershipId}>{person.displayName}</option>)}
            {form.personId !== '' && !data.members.some(
              person => String(person.membershipId) === form.personId) &&
              <option value={form.personId}>
                {editingSlot?.participants.find(
                  person => String(person.membershipId) === form.personId)?.displayName
                  ?? 'Person'} (nicht mehr auswählbar)
              </option>}
          </select>
        </label>}
        {overnight && <p className="shifts-wide shifts-state">
          Ende liegt vor dem Beginn: Die Schicht endet am Folgetag um {formatTime(form.endsAt)} Uhr.
        </p>}
        {(submitAttempted || conflicts.length > 0) && uniqueValidation.length > 0 &&
          <div className="shifts-wide shifts-validation" role="alert">
            <strong>Bitte prüfen:</strong>
            <ul>{uniqueValidation.map(message => <li key={message}>{message}</li>)}</ul>
          </div>}
        {formError && <p className="error shifts-wide" role="alert">{formError}</p>}
        <div className="form-sheet-actions shifts-wide">
          <IconButton type="submit" icon="save" mode={buttonDisplayMode}
            disabled={saving || loading}
            label={saving ? 'Wird gespeichert …'
              : editingId === null
                ? (form.repeat !== 'none'
                  ? `Serie anlegen (${formDates.length} Termine)`
                  : form.dates.length > 1 ? `${form.dates.length} Schichten anlegen` : 'Schicht anlegen')
                : 'Änderungen speichern'} />
          <IconButton icon="close" className="ghost form-sheet-cancel-action"
            mode={buttonDisplayMode} label="Abbrechen" disabled={saving}
            onClick={event => {
              event.currentTarget.closest('.form-sheet')
                ?.querySelector<HTMLButtonElement>('.form-sheet-close')?.click();
            }} />
        </div>
      </form>
    </FormSheet>}

    {demandFormOpen && data && <FormSheet open
      title={demandForm.mode === 'template'
        ? 'Wochen-Template festlegen' : 'Bedarf für einen Tag anpassen'}
      subtitle={demandForm.mode === 'template'
        ? 'Das Fenster gilt an den gewählten Wochentagen im Geltungszeitraum (Beginn-Datum bis Enddatum, Enddatum standardmäßig heute). Einen einzelnen Tag abweichend festlegen geht im Kalender über „Tag anpassen“ bei der Bedarfszeile des Tages. Nach dem Speichern geht es zurück in dieselbe Woche.'
        : 'Ersetzt das Wochen-Template nur an diesem Tag vollständig. Eine leere Fensterliste bedeutet: angepasst, aber kein Bedarf festgelegt (neutral). Nach dem Speichern geht es zurück in dieselbe Woche.'}
      dirty={JSON.stringify(demandForm) !== initialDemandForm}
      busy={saving} buttonDisplayMode={buttonDisplayMode} onClose={closeDemandForm}>
      <form className="shifts-form shifts-demand-form" onSubmit={saveDemand} noValidate>
        <label>Station
          <select required value={demandForm.stationId}
            onChange={e => changeDemandStation(
              e.target.value === '' ? '' : Number(e.target.value))}>
            <option value="">Station auswählen</option>
            {data.stations.map(station =>
              <option key={station.id} value={station.id}>{station.name}</option>)}
          </select>
        </label>
        {demandForm.mode === 'template' ? <>
          <fieldset className="shifts-wide shifts-days-field">
            <legend>Wochentage (mehrere möglich)</legend>
            <div className="shifts-day-checks">
              {WEEKDAY_LABELS.map((label, index) => {
                const weekday = index + 1;
                return <label key={weekday} className="shifts-day-check">
                  <input type="checkbox" aria-label={WEEKDAY_NAMES[index]}
                    checked={demandForm.weekdays.includes(weekday)}
                    onChange={e => toggleDemandWeekday(weekday, e.target.checked)} />
                  {label}
                </label>;
              })}
            </div>
            <p className="shifts-state" role="status">
              {demandForm.weekdays.length === 0
                ? 'Bitte mindestens einen Wochentag auswählen.'
                : `Das Fenster wird für ${demandForm.weekdays
                  .map(weekday => WEEKDAY_NAMES[weekday - 1]).join(', ')} angelegt.`}
            </p>
          </fieldset>
          <div className="shifts-wide shifts-demand-existing">
            <strong>Vorhandene Fenster an den gewählten Wochentagen</strong>
            {demandTemplates.filter(entry =>
              entry.stationId === demandForm.stationId
              && demandForm.weekdays.includes(entry.weekday)).length === 0
              ? <p className="shifts-state">Keine Fenster an den gewählten Wochentagen.</p>
              : <ul className="shifts-demand-rows">
                {demandTemplates
                  .filter(entry => entry.stationId === demandForm.stationId
                    && demandForm.weekdays.includes(entry.weekday))
                  .sort((a, b) => a.weekday - b.weekday
                    || a.startsAt.localeCompare(b.startsAt))
                  .map(entry => <li key={entry.id} className="shifts-demand-row">
                    <div className="shifts-demand-row-main">
                      <strong>{WEEKDAY_NAMES[entry.weekday - 1]} {formatTime(entry.startsAt)}–{formatTime(entry.endsAt)}
                        {(minutesOf(entry.endsAt) ?? 0) < (minutesOf(entry.startsAt) ?? 0)
                          ? ' Folgetag' : ''}</strong>
                      <span>Bedarf {entry.minPersons}–{entry.maxPersons}
                        {demandValidityLabel(entry)
                          ? ` · ${demandValidityLabel(entry)}` : ''}
                        {entry.notes ? ` · ${entry.notes}` : ''}</span>
                    </div>
                    <div className="shifts-demand-row-actions">
                      <IconButton icon="edit" className="ghost" mode={buttonDisplayMode}
                        label={`Template-Fenster bearbeiten: ${formatTime(entry.startsAt)} bis ${formatTime(entry.endsAt)} Uhr`}
                        visibleLabel="Bearbeiten"
                        onClick={() => guardDemandChange(form => ({
                          ...form, editingTemplateId: entry.id,
                          weekdays: [entry.weekday],
                          startsOn: entry.startsOn ?? '',
                          endsOn: entry.endsOn ?? '',
                          startsAt: entry.startsAt, endsAt: entry.endsAt,
                          minPersons: String(entry.minPersons),
                          maxPersons: String(entry.maxPersons),
                          notes: entry.notes ?? '',
                        }))} />
                      <IconButton icon="trash" className="ghost shifts-danger-action"
                        mode={buttonDisplayMode}
                        label={`Template-Fenster löschen: ${formatTime(entry.startsAt)} bis ${formatTime(entry.endsAt)} Uhr`}
                        visibleLabel="Löschen"
                        onClick={() => confirmDeleteDemandTemplate(entry)} />
                    </div>
                  </li>)}
              </ul>}
          </div>
          {demandFullWeekdays.length > 0 &&
          <p className="shifts-wide shifts-state" role="status">
            Höchstens 12 Fenster pro Wochentag: {demandFullWeekdays
              .map(weekday => WEEKDAY_NAMES[weekday - 1]).join(', ')} hat bereits
            12 Template-Fenster. Ein neues Fenster ist dort nicht möglich;
            vorhandene Fenster können bearbeitet oder gelöscht werden.
          </p>}
          {demandForm.editingTemplateId !== null &&
          <div className="shifts-wide shifts-demand-editing">
            <span className="shifts-state">Vorhandenes Fenster wird bearbeitet.</span>
            <IconButton icon="plus" className="ghost" mode={buttonDisplayMode}
              label="Neues Fenster" disabled={demandFullWeekdays.length > 0}
              onClick={() => guardDemandChange(
                form => resetDemandTemplateFields(form))} />
          </div>}
          <label>Beginn-Datum
            <input type="date" lang="de-DE" title="Format TT.MM.JJJJ"
              min="2000-01-01" max="2100-12-31"
              value={demandForm.startsOn}
              onChange={e => setDemandForm({ ...demandForm, startsOn: e.target.value })} />
          </label>
          <label>Beginn
            <input required type="time" lang="de-DE" title="Format HH:MM"
              value={demandForm.startsAt}
              onChange={e => setDemandForm({ ...demandForm, startsAt: e.target.value })} />
          </label>
          <label>Enddatum
            <input type="date" lang="de-DE" title="Format TT.MM.JJJJ"
              min="2000-01-01" max="2100-12-31"
              value={demandForm.endsOn}
              onChange={e => setDemandForm({ ...demandForm, endsOn: e.target.value })} />
          </label>
          <label>Ende
            <input required type="time" lang="de-DE" title="Format HH:MM"
              value={demandForm.endsAt}
              onChange={e => setDemandForm({ ...demandForm, endsAt: e.target.value })} />
          </label>
          <p className="shifts-wide shifts-state">
            Geltungszeitraum: Das Fenster gilt an den gewählten
            Wochentagen von Beginn-Datum bis Enddatum (Enddatum ist
            standardmäßig heute – für längere Geltung weiter setzen).
            Leeres Datum bedeutet ohne Begrenzung.
          </p>
          <label>Min. Personen
            <input required type="number" min={0} max={100} step={1} inputMode="numeric"
              value={demandForm.minPersons}
              onChange={e => setDemandForm({ ...demandForm, minPersons: e.target.value })} />
          </label>
          <label>Max. Personen
            <input required type="number" min={0} max={100} step={1} inputMode="numeric"
              value={demandForm.maxPersons}
              onChange={e => setDemandForm({ ...demandForm, maxPersons: e.target.value })} />
          </label>
          <label className="shifts-wide">Bemerkung (optional)
            <textarea rows={2} value={demandForm.notes}
              onChange={e => setDemandForm({ ...demandForm, notes: e.target.value })}
              placeholder="z. B. Übergabe, Besonderheiten" />
            <span className="shifts-state">
              Die Bemerkung ist für alle Rollen sichtbar – keine Personendaten.
            </span>
          </label>
          {minutesOf(demandForm.startsAt) !== null
            && minutesOf(demandForm.endsAt) !== null
            && (minutesOf(demandForm.endsAt) ?? 0) < (minutesOf(demandForm.startsAt) ?? 0) &&
          <p className="shifts-wide shifts-state">
            Ende liegt vor dem Beginn: Das Bedarfsfenster endet am Folgetag um {formatTime(demandForm.endsAt)} Uhr.
          </p>}
        </> : <>
          <p className="shifts-wide">
            <strong>Tag: {formatDate(demandForm.date)}</strong>{' '}
            <span className="shifts-state">(im Kalender gewählt)</span>
          </p>
          <p className="shifts-wide shifts-state" role="status">
            {!demandDateLoaded(demandForm.date)
              ? 'Bitte zuerst in die Woche dieses Tages wechseln, '
                + 'damit ein vorhandener Override geladen ist.'
              : demandOverrideMarker(demandForm.stationId, demandForm.date)
                ? 'Für diesen Tag ist der Bedarf angepasst; das Wochen-Template gilt nicht.'
                : 'Noch kein Override für diesen Tag: Es gilt das Wochen-Template. Die Liste startet als Kopie des Templates; Speichern ersetzt es für diesen Tag vollständig.'}
          </p>
          {demandForm.windows.length === 0 &&
          <p className="shifts-wide shifts-state">
            Keine Fenster: angepasst, aber kein Bedarf festgelegt (neutral, keine Lücke).
          </p>}
          {demandForm.windows.map((window, index) =>
          <fieldset key={window.key} className="shifts-wide shifts-days-field shifts-demand-window">
            <legend>Fenster {index + 1}</legend>
            <div className="shifts-demand-window-fields">
              <label>Beginn
                <input required type="time" lang="de-DE" title="Format HH:MM"
                  aria-label={`Fenster ${index + 1}: Beginn`}
                  value={window.startsAt}
                  onChange={e => setDemandForm({
                    ...demandForm,
                    windows: demandForm.windows.map(item => item.key === window.key
                      ? { ...item, startsAt: e.target.value } : item),
                  })} />
              </label>
              <label>Ende
                <input required type="time" lang="de-DE" title="Format HH:MM"
                  aria-label={`Fenster ${index + 1}: Ende`}
                  value={window.endsAt}
                  onChange={e => setDemandForm({
                    ...demandForm,
                    windows: demandForm.windows.map(item => item.key === window.key
                      ? { ...item, endsAt: e.target.value } : item),
                  })} />
              </label>
              <label>Min. Personen
                <input required type="number" min={0} max={100} step={1} inputMode="numeric"
                  aria-label={`Fenster ${index + 1}: Min. Personen`}
                  value={window.minPersons}
                  onChange={e => setDemandForm({
                    ...demandForm,
                    windows: demandForm.windows.map(item => item.key === window.key
                      ? { ...item, minPersons: e.target.value } : item),
                  })} />
              </label>
              <label>Max. Personen
                <input required type="number" min={0} max={100} step={1} inputMode="numeric"
                  aria-label={`Fenster ${index + 1}: Max. Personen`}
                  value={window.maxPersons}
                  onChange={e => setDemandForm({
                    ...demandForm,
                    windows: demandForm.windows.map(item => item.key === window.key
                      ? { ...item, maxPersons: e.target.value } : item),
                  })} />
              </label>
              <label className="shifts-demand-window-notes">Bemerkung (optional)
                <textarea rows={2} value={window.notes}
                  aria-label={`Fenster ${index + 1}: Bemerkung (optional)`}
                  onChange={e => setDemandForm({
                    ...demandForm,
                    windows: demandForm.windows.map(item => item.key === window.key
                      ? { ...item, notes: e.target.value } : item),
                  })} />
                <span className="shifts-state">
                  Die Bemerkung ist für alle Rollen sichtbar – keine Personendaten.
                </span>
              </label>
            </div>
            {minutesOf(window.startsAt) !== null && minutesOf(window.endsAt) !== null
              && (minutesOf(window.endsAt) ?? 0) < (minutesOf(window.startsAt) ?? 0) &&
            <p className="shifts-state">
              Ende am Folgetag um {formatTime(window.endsAt)} Uhr.
            </p>}
            <div className="shifts-demand-row-actions">
              <IconButton icon="trash" className="ghost shifts-danger-action"
                mode={buttonDisplayMode}
                label={`Fenster ${index + 1} entfernen`}
                visibleLabel="Fenster entfernen"
                onClick={() => setDemandForm({
                  ...demandForm,
                  windows: demandForm.windows.filter(item => item.key !== window.key),
                })} />
            </div>
          </fieldset>)}
          {demandOverrideLimitReached &&
          <p className="shifts-wide shifts-state" role="status">
            Höchstens 12 Fenster pro Tag: Weitere Fenster sind nicht möglich.
            Vorhandene Fenster können bearbeitet oder entfernt werden.
          </p>}
          <div className="shifts-wide shifts-demand-form-actions">
            <IconButton icon="plus" className="ghost" mode={buttonDisplayMode}
              label="Fenster hinzufügen" disabled={demandOverrideLimitReached}
              onClick={() => {
                const last = demandForm.windows[demandForm.windows.length - 1];
                const lastEnd = last ? minutesOf(last.endsAt) : null;
                const start = lastEnd === null ? '08:00' : timeFromMinutes(lastEnd);
                setDemandForm({
                  ...demandForm,
                  windows: [...demandForm.windows, {
                    key: `demand-new-${++demandDraftSeq}`,
                    startsAt: start,
                    endsAt: timeFromMinutes((minutesOf(start) ?? 480) + 240),
                    minPersons: '1', maxPersons: '1', notes: '',
                  }],
                });
              }} />
            {demandForm.stationId !== ''
              && demandOverrideMarker(demandForm.stationId, demandForm.date) &&
            <IconButton icon="reset" className="ghost" mode={buttonDisplayMode}
              label="Auf Template zurücksetzen"
              onClick={() => confirmResetDemand(
                demandForm.stationId as number,
                data.stations.find(station => station.id === demandForm.stationId)?.name
                  ?? 'Station',
                demandForm.date, true)} />}
          </div>
        </>}
        {demandSubmitAttempted && uniqueDemandValidation.length > 0 &&
          <div className="shifts-wide shifts-validation" role="alert">
            <strong>Bitte prüfen:</strong>
            <ul>{uniqueDemandValidation.map(message =>
              <li key={message}>{message}</li>)}</ul>
          </div>}
        {demandFormError && <p className="error shifts-wide" role="alert">{demandFormError}</p>}
        <div className="form-sheet-actions shifts-wide">
          <IconButton type="submit" icon="save" mode={buttonDisplayMode}
            disabled={saving || loading || demandTemplateLimitReached}
            label={saving ? 'Wird gespeichert …'
              : demandForm.mode === 'template'
                ? demandForm.editingTemplateId !== null
                  ? 'Template-Fenster speichern'
                  : demandForm.weekdays.length > 1
                    ? `Template-Fenster anlegen (${demandForm.weekdays.length} Wochentage)`
                    : 'Template-Fenster anlegen'
                : 'Bedarf für diesen Tag speichern'} />
          <IconButton icon="close" className="ghost form-sheet-cancel-action"
            mode={buttonDisplayMode} label="Abbrechen" disabled={saving}
            onClick={event => {
              event.currentTarget.closest('.form-sheet')
                ?.querySelector<HTMLButtonElement>('.form-sheet-close')?.click();
            }} />
        </div>
      </form>
    </FormSheet>}

    {confirmation && <div className="shifts-dialog-backdrop">
      <section ref={dialogRef} tabIndex={-1} className="shifts-dialog" role="dialog" aria-modal="true"
        aria-labelledby="shifts-dialog-title" aria-describedby="shifts-dialog-description">
        <h2 id="shifts-dialog-title">{confirmation.title}</h2>
        <p id="shifts-dialog-description">{confirmation.description}</p>
        {confirmation.series && <fieldset className="shifts-days-field">
          <legend>Löschen gilt für</legend>
          <div className="shifts-day-checks">
            {([
              ['single', 'Nur dieser Termin'],
              ['following', 'Dieser und alle folgenden'],
              ['all', 'Alle Termine der Serie'],
            ] as [ShiftScope, string][]).map(([scope, label]) =>
              <label key={scope} className="shifts-day-check">
                <input type="radio" name="shift-delete-scope" value={scope}
                  checked={confirmationScope === scope}
                  onChange={() => setConfirmationScope(scope)} />
                {label}
              </label>)}
          </div>
        </fieldset>}
        {error && <p className="error" role="alert">{error}</p>}
        <div className="shifts-actions">
          <IconButton icon="check" mode={buttonDisplayMode}
            className={confirmation.danger ? 'shifts-danger-confirm' : undefined}
            label={saving ? 'Wird gespeichert …' : 'Bestätigen'}
            disabled={saving} onClick={() => void confirmation.action(confirmationScope)} />
          <IconButton icon="close" className="ghost form-sheet-cancel-action"
            mode={buttonDisplayMode} label="Abbrechen" autoFocus
            disabled={saving} onClick={closeConfirmation} />
        </div>
      </section>
    </div>}
  </div>;
}
