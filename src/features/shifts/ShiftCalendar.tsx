import { useEffect, useRef, useState } from 'react';
import './shifts.css';
import FormSheet from '../../FormSheet';
import IconButton, { type ButtonDisplayMode } from '../../IconButton';
import {
  berlinDateTimeInput, berlinTodayInput, formatGermanDate, formatGermanDayMonth,
  formatGermanTime, formatGermanWeekdayDate, formatGermanWeekdayShort,
} from '../../date-time';
import {
  absMinutes, addDays, filterShiftSlots, findShiftConflicts, isShiftGap,
  layoutShiftEntries, minutesOf, mondayOf, shiftDayEntries, shiftGapBadge,
  shiftTimeRange, slotInterval, weekDays,
} from './shift-calendar.js';

// Wochenkalender (Issue #178): Default Woche Mo-So mit Zeitachse,
// optional Tag, Filter Station/Person/offen, Luecken erkennbar.
// Anlegen/Bearbeiten im FormSheet (#176), Ausgangswoche und Filter
// bleiben erhalten. Join/Leave/Assign/Substitute/Remove/Deaktivieren
// bleiben in den Karten unter dem Kalender der gezeigten Woche.
// Keine Wiederholung/Serien/Tausch/iCal; mehrere Tage beim Anlegen
// erzeugen unabhaengige Einzelschichten. Rechte unveraendert
// (canManage/canAssign kommen vom Server, Pruefung serverseitig).

type Station = { id: number; name: string; isActive?: boolean };
type Person = {
  membershipId: number; displayName: string;
  replacesMembershipId?: number | null; replacesDisplayName?: string | null;
};
type Shift = {
  id: number; stationId: number; stationName: string; date: string; label: string;
  startsAt: string; endsAt: string; notes: string | null; capacity: number; occupied: number; free: number;
  isActive: boolean; stationActive: boolean; isPast: boolean; isJoined: boolean; canJoin: boolean; canLeave: boolean;
  participants: Person[];
};
type ShiftResponse = {
  viewerMembershipId: number; stations: Station[]; slots: Shift[]; members: Person[];
  canManage: boolean; canAssign: boolean;
};
type SlotForm = {
  stationId: number | ''; date: string; dates: string[]; notes: string;
  startsAt: string; endsAt: string; capacity: string; personId: string;
};
type Confirmation = { title: string; description: string; danger?: boolean; action: () => Promise<void> };

const HOUR_HEIGHT = 48;

const emptyForm = (): SlotForm => ({
  stationId: '', date: '', dates: [], notes: '', startsAt: '08:00',
  endsAt: '12:00', capacity: '1', personId: '',
});

const formatDate = (value: string) => formatGermanWeekdayDate(value);
const formatTime = (value: string) => formatGermanTime(value, { fallback: value });

function localDateString() {
  return berlinTodayInput();
}

function timeFromMinutes(minutes: number) {
  const normalized = ((minutes % 1440) + 1440) % 1440;
  const pad = (part: number) => String(part).padStart(2, '0');
  return `${pad(Math.floor(normalized / 60))}:${pad(normalized % 60)}`;
}

export default function ShiftCalendar({ tenantId, csrfToken, buttonDisplayMode }: { tenantId: number; csrfToken: string; buttonDisplayMode?: ButtonDisplayMode }) {
  const today = localDateString();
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
  const [assignments, setAssignments] = useState<Record<number, string>>({});
  const [replacements, setReplacements] = useState<Record<number, string>>({});
  const [replaceTargets, setReplaceTargets] = useState<Record<number, string>>({});
  const [confirmation, setConfirmation] = useState<Confirmation | null>(null);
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
    setAssignments({});
    setReplacements({});
    setReplaceTargets({});
    setConfirmation(null);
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
      setAssignments({});
      setReplacements({});
      setReplaceTargets({});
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
      capacity: String(slot.capacity), personId: '',
    }, slot.id);
  }

  function closeForm() {
    setFormOpen(false);
    setEditingId(null);
    setFormError('');
    setSubmitAttempted(false);
  }

  const days = weekDays(weekStart);
  const visibleDays = viewMode === 'week' ? days : [selectedDate];
  const filtersActive = stationFilter !== '' || personFilter !== '' || onlyOpen;
  const shiftFilters = {
    stationId: stationFilter, personId: personFilter, onlyOpen,
  };
  const filteredAll = filterShiftSlots(data?.slots ?? [], shiftFilters);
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

  // --- Validierung im FormSheet (sichtbar, vor dem Speichern) ---
  const formDates = editingId === null ? [...form.dates].sort() : [form.date];
  const conflicts = data ? findShiftConflicts({
    dates: formDates, startsAt: form.startsAt, endsAt: form.endsAt,
    stationId: form.stationId, label: 'Schicht', personId: form.personId,
    slots: data.slots, editingId,
  }) : [];
  // Beim Bearbeiten duerfen auch die bereits eingetragenen Personen
  // durch die neue Zeit nicht doppelt belegt werden.
  const participantConflicts = data && editingSlot ? editingSlot.participants.flatMap(person =>
    findShiftConflicts({
      dates: formDates, startsAt: form.startsAt, endsAt: form.endsAt,
      stationId: form.stationId, label: 'Schicht', personId: person.membershipId,
      slots: data.slots, editingId,
    }).filter(conflict => conflict.type === 'person')
      .map(conflict => ({ ...conflict, personName: person.displayName }))) : [];
  const validation: string[] = [];
  if (formOpen && data) {
    if (form.stationId === '') validation.push('Bitte eine Station auswählen.');
    else if (!data.stations.some(station => station.id === form.stationId)) {
      validation.push('Die gewählte Station ist deaktiviert. Bitte eine aktive Station auswählen.');
    }
    if (form.notes.trim().length > 500) validation.push('Die Bemerkungen dürfen höchstens 500 Zeichen lang sein.');
    if (formDates.length === 0 || formDates.some(date => !date)) {
      validation.push('Bitte mindestens einen Tag auswählen.');
    }
    const start = minutesOf(form.startsAt);
    const end = minutesOf(form.endsAt);
    if (start === null || end === null) {
      validation.push('Bitte gültige Start- und Endzeiten angeben (HH:MM).');
    } else if (start === end) {
      validation.push('Start- und Endzeit dürfen nicht gleich sein. Das Ende muss nach dem Beginn liegen oder am Folgetag enden.');
    }
    const capacity = Number(form.capacity);
    if (!Number.isInteger(capacity) || capacity < 1 || capacity > 500) {
      validation.push('Die Plätze müssen eine ganze Zahl zwischen 1 und 500 sein.');
    } else if (editingSlot && capacity < editingSlot.occupied) {
      validation.push(`Die Plätze dürfen nicht unter der aktuellen Belegung (${editingSlot.occupied}) liegen.`);
    }
    const nowAbs = absMinutes(today, berlinDateTimeInput().split('T')[1] ?? '');
    for (const date of formDates) {
      const interval = slotInterval(date, form.startsAt, form.endsAt);
      if (interval && nowAbs !== null && interval.end <= nowAbs) {
        validation.push(`${formatGermanDate(date)}: Diese Schicht wäre bereits beendet (Europe/Berlin).`);
      }
    }
    if (editingSlot && form.personId !== ''
      && editingSlot.participants.some(person => String(person.membershipId) === form.personId)) {
      validation.push('Die gewählte Person ist in dieser Schicht bereits eingetragen.');
    }
    if (editingSlot && form.personId !== '' && Number.isInteger(capacity)
      && editingSlot.occupied >= capacity) {
      validation.push('Die Schicht ist voll: Für eine weitere Person zuerst die Plätze erhöhen.');
    }
    const personName = data.members.find(
      person => String(person.membershipId) === form.personId)?.displayName;
    for (const conflict of participantConflicts) {
      validation.push(`Doppelbelegung: ${conflict.personName} ist am ${formatGermanDate(conflict.slotDate)} bereits in „${conflict.label}“ eingetragen (überschneidende Zeit).`);
    }
    for (const conflict of conflicts) {
      validation.push(conflict.type === 'person'
        ? `Doppelbelegung: ${personName ?? 'Die gewählte Person'} ist am ${formatGermanDate(conflict.slotDate)} bereits in „${conflict.label}“ eingetragen (überschneidende Zeit).`
        : `Konflikt: Am ${formatGermanDate(conflict.date)} gibt es an dieser Station bereits „${conflict.label}“ zu genau dieser Zeit.`);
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
    // Schlaegt das Laden fehl, wird nichts gespeichert.
    try {
      const freshFrom = addDays(formDates[0], -1);
      const freshTo = addDays(formDates[formDates.length - 1], 1);
      const freshResponse = await fetch(
        `api/shifts.php?tenantId=${tenantId}&from=${freshFrom}&to=${freshTo}`);
      const freshBody = await freshResponse.json().catch(() => ({}));
      if (!freshResponse.ok) throw new Error(freshBody.error || 'Laden fehlgeschlagen.');
      const freshSlots = (freshBody.slots ?? []) as Shift[];
      const freshEditing = editingId === null ? null
        : freshSlots.find(slot => slot.id === editingId) ?? null;
      const freshParticipants = freshEditing?.participants
        ?? editingSlot?.participants ?? [];
      const freshConflicts = findShiftConflicts({
        dates: formDates, startsAt: form.startsAt, endsAt: form.endsAt,
        stationId: form.stationId, label: 'Schicht', personId: form.personId,
        slots: freshSlots, editingId,
      });
      const freshParticipantConflicts = freshParticipants.flatMap(person =>
        findShiftConflicts({
          dates: formDates, startsAt: form.startsAt, endsAt: form.endsAt,
          stationId: form.stationId, label: 'Schicht',
          personId: person.membershipId, slots: freshSlots, editingId,
        }).filter(conflict => conflict.type === 'person')
          .map(conflict => ({ ...conflict, personName: person.displayName })));
      const freshProblems: string[] = [];
      // Station kann seit dem Laden deaktiviert worden sein: dann
      // gar nicht erst schreiben, statt den Server-Fehler abzuwarten.
      const freshStations = (freshBody.stations ?? []) as Station[];
      if (!freshStations.some(station => station.id === form.stationId)) {
        freshProblems.push('Die gewählte Station ist deaktiviert. Bitte eine aktive Station auswählen.');
      }
      if (freshEditing && Number(form.capacity) < freshEditing.occupied) {
        freshProblems.push(`Die Plätze dürfen nicht unter der aktuellen Belegung (${freshEditing.occupied}) liegen.`);
      }
      if (freshEditing && form.personId !== ''
        && freshParticipants.some(person => String(person.membershipId) === form.personId)) {
        freshProblems.push('Die gewählte Person ist in dieser Schicht bereits eingetragen.');
      }
      const freshPersonName = data.members.find(
        person => String(person.membershipId) === form.personId)?.displayName;
      for (const conflict of freshParticipantConflicts) {
        freshProblems.push(`Doppelbelegung: ${conflict.personName} ist am ${formatGermanDate(conflict.slotDate)} bereits in „${conflict.label}“ eingetragen (überschneidende Zeit).`);
      }
      for (const conflict of freshConflicts) {
        freshProblems.push(conflict.type === 'person'
          ? `Doppelbelegung: ${freshPersonName ?? 'Die gewählte Person'} ist am ${formatGermanDate(conflict.slotDate)} bereits in „${conflict.label}“ eingetragen (überschneidende Zeit).`
          : `Konflikt: Am ${formatGermanDate(conflict.date)} gibt es an dieser Station bereits „${conflict.label}“ zu genau dieser Zeit.`);
      }
      if (freshProblems.length > 0) {
        setFormError(`Aktueller Stand: ${[...new Set(freshProblems)].join(' ')} Es wurde nichts gespeichert.`);
        await load();
        savingRef.current = false;
        setSaving(false);
        return;
      }
    } catch {
      setFormError('Die Konfliktprüfung war nicht möglich (Verbindung?). Es wurde nichts gespeichert. Bitte erneut versuchen.');
      savingRef.current = false;
      setSaving(false);
      return;
    }
    const problems: string[] = [];
    let saved = 0;
    try {
      if (editingId !== null) {
        await request({
          action: 'update', slotId: editingId, stationId: form.stationId,
          date: form.date, notes: form.notes, startsAt: form.startsAt,
          endsAt: form.endsAt, capacity: Number(form.capacity),
        });
        saved = 1;
        if (form.personId !== '') {
          try {
            await request({
              action: 'assign', slotId: editingId, membershipId: Number(form.personId),
            });
          } catch (assignError) {
            problems.push(`Schicht gespeichert, Person konnte nicht zugeteilt werden: ${
              assignError instanceof Error ? assignError.message : 'Unbekannter Fehler.'}`);
          }
        }
      } else {
        const remaining: string[] = [];
        for (const date of formDates) {
          try {
            const body = await request({
              action: 'create', stationId: form.stationId, date, notes: form.notes,
              startsAt: form.startsAt, endsAt: form.endsAt, capacity: Number(form.capacity),
            });
            saved += 1;
            if (form.personId !== '' && body.result?.slotId) {
              try {
                await request({
                  action: 'assign', slotId: body.result.slotId,
                  membershipId: Number(form.personId),
                });
              } catch (assignError) {
                problems.push(`${formatGermanDate(date)}: Schicht angelegt, Person konnte nicht zugeteilt werden: ${
                  assignError instanceof Error ? assignError.message : 'Unbekannter Fehler.'}`);
              }
            }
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
        ? (formDates.length > 1 ? `${formDates.length} Schichten wurden angelegt.` : 'Schicht wurde angelegt.')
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
          Nur offene Schichten (freie Plätze)
        </label>
        {filtersActive && <IconButton icon="reset" className="ghost"
          mode={buttonDisplayMode} label="Filter zurücksetzen" onClick={() => {
            setStationFilter(''); setPersonFilter(''); setOnlyOpen(false);
          }} />}
      </div>

      {viewMode === 'day' && <div className="shifts-day-chips" role="group" aria-label="Tag auswählen">
        {days.map(date => <button key={date} type="button"
          className={date === selectedDate ? '' : 'ghost'}
          aria-pressed={date === selectedDate}
          aria-label={formatDate(date)} onClick={() => setSelectedDate(date)}>
          <span>{formatGermanWeekdayShort(date)}</span>
          <span className="shifts-day-chip-date">{formatGermanDayMonth(date)}</span>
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
              const gapBadge = shiftGapBadge(dayEntriesAll, dayEntries, shiftFilters);
              return <section key={date}
                className={`shifts-cal-day ${date === today ? 'shifts-today' : ''} ${gapBadge.type === 'empty' ? 'shifts-day-gap' : ''}`}
                aria-label={formatDate(date)}>
                {viewMode === 'week' && <header className="shifts-cal-day-head">
                  <button type="button" className="ghost shifts-day-title"
                    aria-label={`${formatDate(date)} als Tag anzeigen`}
                    onClick={() => showDay(date)}>
                    <span>{formatGermanWeekdayShort(date)}</span>
                    <strong>{formatGermanDayMonth(date)}</strong>
                    {date === today && <span className="badge">Heute</span>}
                  </button>
                  {gapBadge.type === 'empty'
                    ? <span className="badge shifts-gap-badge">Lücke: keine Schicht</span>
                    : gapBadge.type === 'free' &&
                      <span className="badge shifts-gap-badge">Lücke · {gapBadge.free} frei</span>}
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
                      : 'Keine Schicht – Lücke'}
                  </p>}
                  {layoutShiftEntries(dayEntries).map(item => {
                    const slot = item.slot;
                    const gap = isShiftGap(slot);
                    const substitutes = slot.participants.filter(p => p.replacesDisplayName);
                    return <button key={`${slot.id}-${item.continuation ? 'fortsetzung' : 'start'}`} type="button"
                      className={`shifts-block ${item.continuation ? 'shifts-block-continuation' : ''} ${gap ? 'shifts-block-gap' : ''} ${!slot.isActive || !slot.stationActive ? 'shifts-block-inactive' : ''} ${slot.isPast ? 'shifts-block-past' : ''} ${selectedSlotId === slot.id ? 'shifts-block-selected' : ''}`}
                      style={{
                        top: ((item.topMin - fromHour * 60) / 60) * HOUR_HEIGHT,
                        height: Math.max(HOUR_HEIGHT,
                          ((item.endMin - item.topMin) / 60) * HOUR_HEIGHT - 2),
                        left: `calc(${(item.column / item.columns) * 100}% + 2px)`,
                        width: `calc(${100 / item.columns}% - 4px)`,
                      }}
                      aria-label={`${slot.label}, ${item.continuation ? `Fortsetzung vom Vortag, begonnen ${formatDate(slot.date)} ${formatTime(slot.startsAt)} Uhr, endet ${formatTime(slot.endsAt)} Uhr` : `${formatDate(slot.date)}, ${formatTime(slot.startsAt)} bis ${formatTime(slot.endsAt)}${item.overnight ? ' am Folgetag' : ''}`}, ${slot.stationName}, ${slot.occupied} von ${slot.capacity} Plätzen belegt${gap ? `, Lücke: ${slot.free} frei` : ''}. ${slot.participants.length > 0 ? `Eingetragen: ${slot.participants.map(p => p.replacesDisplayName ? `${p.displayName} (Vertretung für ${p.replacesDisplayName})` : p.displayName).join(', ')}.` : 'Noch niemand eingetragen.'} Anklicken oder Eingabe oeffnet die Details.`}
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
                        : 'Noch niemand – Lücke'}</span>
                      {substitutes.map(person => <span key={person.membershipId}>
                        Vertretung: {person.displayName} für {person.replacesDisplayName}
                      </span>)}
                      <span>{!slot.isActive ? 'Deaktiviert'
                        : !slot.stationActive ? 'Station deaktiviert'
                        : slot.isPast ? 'Vergangen'
                        : `${slot.occupied}/${slot.capacity} · ${slot.free} frei${gap ? ' · Lücke' : ''}`}</span>
                    </button>;
                  })}
                </div>
              </section>;
            })}
          </div>
          <p className="shifts-legend">
            <span className="shifts-legend-gap">Lücke</span> = keine Schicht oder freie Plätze.
            Übernacht-Schichten stehen am Folgetag als Fortsetzung.
            Schichtblock antippen (Tastatur: Eingabe) oeffnet die Details mit Eintragen, Zuteilen und Vertretung als Overlay.
            {data.canManage && data.stations.length > 0 ? ' Leere Zeit im Kalender antippen legt dort eine Schicht an. Mit der Tastatur: Zeitachse eines Tages fokussieren, Startzeit mit Pfeil auf/ab wählen, Eingabe legt die Schicht an.' : ''}
          </p>
        </>}
    </section>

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
          <span className={`badge ${slot.free === 0 ? 'shifts-full' : ''} ${isShiftGap(slot) ? 'shifts-gap-badge' : ''}`}>
            {!slot.isActive ? 'Deaktiviert' : !slot.stationActive
              ? 'Station deaktiviert' : `${slot.occupied} von ${slot.capacity} Plätzen · ${slot.free} frei${isShiftGap(slot) ? ' · Lücke' : ''}`}
          </span>
        </div>
        {slot.notes && <p className="shifts-state">Bemerkungen: {slot.notes}</p>}
        {slot.isPast && <p className="shifts-state">Vergangene Schicht</p>}
        <h4>Eingetragen ({slot.occupied})</h4>
        {slot.participants.length === 0
          ? <p className="shifts-empty">Noch niemand eingetragen – Lücke.</p>
          : <ul className="shifts-people">{slot.participants.map(person => <li key={person.membershipId}>
            <span>{person.displayName}{person.membershipId === data.viewerMembershipId ? ' (Sie)' : ''}
              {person.replacesDisplayName
                ? ` · Vertretung für ${person.replacesDisplayName}` : ''}</span>
            {data.canAssign && !slot.isPast && slot.isActive &&
              <IconButton icon="trash" className="ghost shifts-small-action shifts-danger-action"
                mode={buttonDisplayMode} label="Entfernen"
                onClick={() => openConfirmation({
                  title: 'Eintrag entfernen?', danger: true,
                  description: `${person.displayName} wird aus dieser Schicht ausgetragen.`,
                  action: async () => { await mutate({ action: 'remove', slotId: slot.id, membershipId: person.membershipId }, 'Eintrag wurde entfernt.'); },
                })} />}
          </li>)}</ul>}
        <div className="shifts-actions">
          {slot.canJoin && <IconButton icon="person-plus" mode={buttonDisplayMode}
            label="Selbst eintragen" disabled={saving}
            onClick={() => void mutate({ action: 'join', slotId: slot.id }, 'Sie sind für die Schicht eingetragen.')} />}
          {slot.canLeave && <IconButton icon="close" className="ghost shifts-cancel-action"
            mode={buttonDisplayMode} label="Selbst abmelden" disabled={saving}
            onClick={() => void mutate({ action: 'leave', slotId: slot.id }, 'Sie wurden aus der Schicht ausgetragen.')} />}
          {data.canAssign && !slot.isPast && slot.isActive && slot.stationActive && data.members.length > 0 && <>
            <label className="shifts-inline-label">Person zuteilen
              <select aria-label={`Person für ${slot.label} zuteilen`}
                value={assignments[slot.id] ?? ''}
                onChange={e => setAssignments({ ...assignments, [slot.id]: e.target.value })}>
                <option value="">Person auswählen</option>
                {data.members.filter(person => !slot.participants.some(p => p.membershipId === person.membershipId))
                  .map(person => <option key={person.membershipId} value={person.membershipId}>{person.displayName}</option>)}
              </select>
            </label>
            <IconButton icon="person-plus" className="ghost" mode={buttonDisplayMode}
              label="Zuteilen" disabled={saving || !assignments[slot.id]}
              onClick={() => void mutate({
                action: 'assign', slotId: slot.id, membershipId: Number(assignments[slot.id]),
              }, 'Person wurde zugeteilt.')} />
          </>}
        </div>
        {data.canAssign && !slot.isPast && slot.isActive && slot.stationActive && slot.participants.length > 0 && data.members.length > 0 &&
          <div className="shifts-substitute">
            <label className="shifts-inline-label">Zu ersetzende Person
              <select aria-label={`Zu ersetzende Person in ${slot.label}`}
                value={replaceTargets[slot.id] ?? ''}
                onChange={e => setReplaceTargets({ ...replaceTargets, [slot.id]: e.target.value })}>
                <option value="">Person auswählen</option>
                {slot.participants.map(person => <option key={person.membershipId} value={person.membershipId}>{person.displayName}</option>)}
              </select>
            </label>
            <label className="shifts-inline-label">Vertretung eintragen
              <select aria-label={`Vertretung für ${slot.label} auswählen`}
                value={replacements[slot.id] ?? ''}
                onChange={e => setReplacements({ ...replacements, [slot.id]: e.target.value })}>
                <option value="">Person auswählen</option>
                {data.members.filter(person => !slot.participants.some(p => p.membershipId === person.membershipId))
                  .map(person => <option key={person.membershipId} value={person.membershipId}>{person.displayName}</option>)}
              </select>
            </label>
            <IconButton icon="person-plus" className="ghost" mode={buttonDisplayMode}
              label="Vertretung eintragen"
              disabled={saving || !replaceTargets[slot.id] || !replacements[slot.id]}
              onClick={() => {
                const replacementName = data.members.find(person =>
                  person.membershipId === Number(replacements[slot.id]))?.displayName ?? 'Die Vertretung';
                void mutate({
                  action: 'substitute', slotId: slot.id, membershipId: Number(replaceTargets[slot.id]),
                  replacementMembershipId: Number(replacements[slot.id]), reason: 'vertretung',
                }, `${replacementName} übernimmt die Vertretung.`);
              }} />
          </div>}
        {data.canManage && <div className="shifts-actions shifts-manage-actions">
          {slot.isActive && !slot.isPast && slot.stationActive &&
            <IconButton icon="edit" className="ghost" mode={buttonDisplayMode}
              label="Bearbeiten" onClick={() => { closeDetail(); edit(slot); }} />}
          {slot.isActive && <IconButton icon="trash" className="ghost shifts-danger-action"
            mode={buttonDisplayMode} label="Deaktivieren"
            onClick={() => openConfirmation({
              title: 'Schicht deaktivieren?', danger: true,
              description: 'Die Schicht bleibt in der Historie sichtbar; Ein- und Austragen ist danach nicht mehr möglich.',
              action: async () => { await mutate({ action: 'deactivate', slotId: slot.id }, 'Schicht wurde deaktiviert.'); },
            })} />}
        </div>}
      </article>)}</div>
    </section></div>}

    {formOpen && data && <FormSheet open
      title={editingId === null ? 'Schicht anlegen' : 'Schicht bearbeiten'}
      subtitle={`Woche ${formatGermanDate(weekStart)} – ${formatGermanDate(addDays(weekStart, 6))} · Zeiten Europe/Berlin · Nach dem Speichern geht es zurück in dieselbe Woche.`}
      dirty={JSON.stringify(form) !== initialForm}
      busy={saving} onClose={closeForm}>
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
        {editingId === null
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
          : <label>Datum
            {/* min nur beim Anlegen: eine laufende Uebernacht-Schicht hat
                ihr Startdatum gestern und muss editierbar bleiben; der
                Server lehnt bereits beendete Zeiten ohnehin ab. */}
            <input required type="date" lang="de-DE" title="Format TT.MM.JJJJ" min={editingId === null ? localDateString() : undefined} value={form.date}
              onChange={e => setForm({ ...form, date: e.target.value, dates: [e.target.value] })} />
          </label>}
        <label>Beginn
          <input required type="time" lang="de-DE" title="Format HH:MM" value={form.startsAt}
            onChange={e => setForm({ ...form, startsAt: e.target.value })} />
        </label>
        <label>Ende
          <input required type="time" lang="de-DE" title="Format HH:MM" value={form.endsAt}
            onChange={e => setForm({ ...form, endsAt: e.target.value })} />
        </label>
        {/* Kapazitaet ist kein Eingabefeld mehr (29.12.): neue Schicht
            = 1 Person, bestehende Kapazitaet bleibt beim Bearbeiten. */}
        {data.canAssign && <label>Person (optional{editingId === null ? ', wird zugeteilt' : ', zusätzlich zuteilen'})
          <select value={form.personId}
            onChange={e => setForm({ ...form, personId: e.target.value })}>
            <option value="">Keine Person auswählen</option>
            {data.members.map(person =>
              <option key={person.membershipId} value={person.membershipId}>{person.displayName}</option>)}
          </select>
        </label>}
        {overnight && <p className="shifts-wide shifts-state">
          Ende liegt vor dem Beginn: Die Schicht endet am Folgetag um {formatTime(form.endsAt)} Uhr.
        </p>}
        {(submitAttempted || conflicts.length > 0 || participantConflicts.length > 0) && uniqueValidation.length > 0 &&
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
                ? (form.dates.length > 1 ? `${form.dates.length} Schichten anlegen` : 'Schicht anlegen')
                : 'Änderungen speichern'} />
          <IconButton icon="close" className="ghost shifts-cancel-action"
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
        {error && <p className="error" role="alert">{error}</p>}
        <div className="shifts-actions">
          <IconButton icon="check" mode={buttonDisplayMode}
            className={confirmation.danger ? 'shifts-danger-confirm' : undefined}
            label={saving ? 'Wird gespeichert …' : 'Bestätigen'}
            disabled={saving} onClick={() => void confirmation.action()} />
          <IconButton icon="close" className="ghost shifts-cancel-action"
            mode={buttonDisplayMode} label="Abbrechen" autoFocus
            disabled={saving} onClick={closeConfirmation} />
        </div>
      </section>
    </div>}
  </div>;
}
