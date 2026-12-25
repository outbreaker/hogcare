import { useEffect, useRef, useState } from 'react';
import './shifts.css';

type Station = { id: number; name: string };
type Person = { membershipId: number; displayName: string };
type Shift = {
  id: number; stationId: number; stationName: string; date: string; label: string;
  startsAt: string; endsAt: string; capacity: number; occupied: number; free: number;
  isActive: boolean; stationActive: boolean; isPast: boolean; isJoined: boolean; canJoin: boolean; canLeave: boolean;
  participants: Person[];
};
type ShiftResponse = {
  viewerMembershipId: number; stations: Station[]; slots: Shift[]; members: Person[];
  canManage: boolean; canAssign: boolean;
};
type SlotForm = {
  stationId: number | ''; date: string; label: string; startsAt: string;
  endsAt: string; capacity: string;
};
type Confirmation = { title: string; description: string; action: () => Promise<void> };

const emptyForm = (): SlotForm => ({
  stationId: '', date: '', label: '', startsAt: '08:00', endsAt: '12:00', capacity: '1',
});

function formatDate(value: string) {
  const [year, month, day] = value.split('-').map(Number);
  return new Intl.DateTimeFormat('de-DE', {
    weekday: 'long', day: '2-digit', month: 'long', year: 'numeric',
  }).format(new Date(year, month - 1, day));
}

function formatTime(value: string) {
  return value.slice(0, 5);
}

function localDateString() {
  const parts = new Intl.DateTimeFormat('de-DE', {
    timeZone: 'Europe/Berlin', year: 'numeric', month: '2-digit', day: '2-digit',
  }).formatToParts(new Date());
  const value = (type: string) => parts.find(part => part.type === type)?.value ?? '';
  return `${value('year')}-${value('month')}-${value('day')}`;
}

export default function ShiftCalendar({ tenantId, csrfToken }: { tenantId: number; csrfToken: string }) {
  const [data, setData] = useState<ShiftResponse | null>(null);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [form, setForm] = useState<SlotForm>(emptyForm);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [assignments, setAssignments] = useState<Record<number, string>>({});
  const [replacements, setReplacements] = useState<Record<number, string>>({});
  const [replaceTargets, setReplaceTargets] = useState<Record<number, string>>({});
  const [confirmation, setConfirmation] = useState<Confirmation | null>(null);
  const savingRef = useRef(false);
  const dialogRef = useRef<HTMLElement | null>(null);
  const returnFocusRef = useRef<HTMLElement | null>(null);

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
  useEffect(() => {
    if (!confirmationOpen) return undefined;
    const dialog = dialogRef.current;
    if (!dialog) return undefined;
    // Eigene Konstante mit festem Typ: Die Null-Pruefung oben geht in
    // den Closures unten sonst fuer TypeScript verloren.
    const dialogElement: HTMLElement = dialog;
    const focusable = () => [...dialogElement.querySelectorAll<HTMLElement>(
      'button:not([disabled]), [href], input:not([disabled]), '
      + 'select:not([disabled]), textarea:not([disabled]), '
      + '[tabindex]:not([tabindex="-1"])',
    )].filter(element => element.getClientRects().length > 0);
    if (!dialogElement.contains(document.activeElement)) {
      // Sicherer Standard ist "Abbrechen" (letzter Button).
      (focusable().at(-1) ?? dialogElement).focus();
    }
    function onKeyDown(event: KeyboardEvent) {
      if (event.key === 'Escape') {
        // Modal: Escape gehoert dem Dialog, nicht Elementen dahinter.
        event.preventDefault();
        event.stopPropagation();
        if (!savingRef.current) closeConfirmation();
        return;
      }
      if (event.key !== 'Tab') return;
      const elements = focusable();
      if (elements.length === 0) {
        // Waehrend des Speicherns sind beide Buttons deaktiviert:
        // Fokus im Dialog halten statt auf die Seite dahinter zu lassen.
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
      // Ref nicht leeren: StrictMode kann den Effekt erneut ausfuehren,
      // der Ausloeser muss dann noch bekannt sein. openConfirmation
      // ueberschreibt ihn beim naechsten Oeffnen ohnehin.
      const opener = returnFocusRef.current;
      if (opener?.isConnected) opener.focus({ preventScroll: true });
    };
  }, [confirmationOpen]);

  async function load() {
    setLoading(true);
    setError('');
    try {
      const response = await fetch(`api/shifts.php?tenantId=${tenantId}`);
      const body = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(body.error || 'Der Schichtplan konnte nicht geladen werden.');
      setData(body as ShiftResponse);
      setForm(current => current.stationId === '' && body.stations?.length
        ? { ...current, stationId: body.stations[0].id } : current);
    } catch (loadError) {
      setError(loadError instanceof Error ? loadError.message : 'Der Schichtplan konnte nicht geladen werden.');
    } finally {
      setLoading(false);
    }
  }

  useEffect(() => { void load(); }, [tenantId]);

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
      // Dialog und Auswahl bleiben bei Fehlern bestehen, damit nichts
      // erneut eingegeben werden muss und der Fehler im Kontext steht.
      return false;
    } finally {
      savingRef.current = false;
      setSaving(false);
    }
  }

  function edit(slot: Shift) {
    setEditingId(slot.id);
    setForm({
      stationId: slot.stationId, date: slot.date, label: slot.label,
      startsAt: formatTime(slot.startsAt), endsAt: formatTime(slot.endsAt),
      capacity: String(slot.capacity),
    });
    setError('');
    setNotice('');
    document.getElementById('shift-slot-label')?.focus();
  }

  function resetForm() {
    setEditingId(null);
    setForm({ ...emptyForm(), stationId: data?.stations[0]?.id ?? '' });
  }

  async function saveSlot(event: React.FormEvent) {
    event.preventDefault();
    if (saving || !data) return;
    const payload = {
      action: editingId === null ? 'create' : 'update',
      ...(editingId === null ? {} : { slotId: editingId }),
      stationId: form.stationId === '' ? null : form.stationId,
      date: form.date,
      label: form.label,
      startsAt: form.startsAt,
      endsAt: form.endsAt,
      capacity: Number(form.capacity),
    };
    if (await mutate(payload, editingId === null ? 'Schicht wurde angelegt.' : 'Schicht wurde aktualisiert.')) {
      resetForm();
    }
  }

  const slotsByDate = new Map<string, Shift[]>();
  for (const slot of data?.slots ?? []) {
    const day = slotsByDate.get(slot.date) ?? [];
    day.push(slot);
    slotsByDate.set(slot.date, day);
  }

  return <div className="shifts-page">
    {error && <p className="error" role="alert">{error}</p>}
    {notice && <p className="ok shifts-notice" role="status">{notice}</p>}
    {data?.canManage && <section className="card">
      <h2>{editingId === null ? 'Schicht einrichten' : 'Schicht bearbeiten'}</h2>
      {data.stations.length === 0
        ? <p>Es gibt keine aktive Station, für die Schichten angelegt werden können.</p>
        : <form className="shifts-form" onSubmit={saveSlot}>
          <label>Station
            <select required value={form.stationId} onChange={e => setForm({ ...form, stationId: Number(e.target.value) })}>
              {data.stations.map(station => <option key={station.id} value={station.id}>{station.name}</option>)}
            </select>
          </label>
          <label>Datum
            {/* min nur beim Anlegen: eine laufende Uebernacht-Schicht hat
                ihr Startdatum gestern und muss editierbar bleiben; der
                Server lehnt bereits beendete Zeiten ohnehin ab. */}
            <input required type="date" min={editingId === null ? localDateString() : undefined} value={form.date}
              onChange={e => setForm({ ...form, date: e.target.value })} />
          </label>
          <label className="shifts-wide" htmlFor="shift-slot-label">Bezeichnung
            <input id="shift-slot-label" required maxLength={120} value={form.label}
              onChange={e => setForm({ ...form, label: e.target.value })} placeholder="z. B. Frühschicht" />
          </label>
          <label>Beginn
            <input required type="time" value={form.startsAt}
              onChange={e => setForm({ ...form, startsAt: e.target.value })} />
          </label>
          <label>Ende
            <input required type="time" value={form.endsAt}
              onChange={e => setForm({ ...form, endsAt: e.target.value })} />
          </label>
          <label>Plätze
            <input required type="number" min="1" max="500" step="1" value={form.capacity}
              onChange={e => setForm({ ...form, capacity: e.target.value })} />
          </label>
          <div className="shifts-form-actions shifts-wide">
            <button type="submit" disabled={saving}>{saving ? 'Wird gespeichert …' : editingId === null ? 'Schicht anlegen' : 'Änderungen speichern'}</button>
            {editingId !== null && <button type="button" className="ghost" onClick={resetForm}>Abbrechen</button>}
          </div>
        </form>}
    </section>}

    {error && <button type="button" className="ghost shifts-retry" onClick={() => void load()}>
      Schichtplan erneut laden
    </button>}
    {loading && !data && <section className="card empty"><p>Schichtplan wird geladen …</p></section>}
    {data && data.slots.length === 0 && <section className="card empty">
      <h2>Noch keine Schichten geplant</h2>
      <p>{data.canManage ? 'Legen Sie oben den ersten Schicht-Slot an.' : 'Für Ihre Station sind noch keine Schichten eingetragen.'}</p>
    </section>}
    {data && [...slotsByDate.entries()].map(([date, shifts]) =>
      <section className="shifts-day" key={date} aria-labelledby={`shifts-day-${date}`}>
        <h2 id={`shifts-day-${date}`}>{formatDate(date)}</h2>
        <div className="shifts-list">{shifts.map(slot => <article className="card shifts-card" key={slot.id}>
          <div className="shifts-card-heading">
            <div>
              <h3>{slot.label}</h3>
              <p>{slot.stationName} · {formatTime(slot.startsAt)}–{formatTime(slot.endsAt)}</p>
            </div>
            <span className={`badge ${slot.free === 0 ? 'shifts-full' : ''}`}>
              {!slot.isActive ? 'Deaktiviert' : !slot.stationActive
                ? 'Station deaktiviert' : `${slot.occupied} von ${slot.capacity} Plätzen · ${slot.free} frei`}
            </span>
          </div>
          {slot.isPast && <p className="shifts-state">Vergangene Schicht</p>}
          <h4>Eingetragen ({slot.occupied})</h4>
          {slot.participants.length === 0
            ? <p className="shifts-empty">Noch niemand eingetragen.</p>
            : <ul className="shifts-people">{slot.participants.map(person => <li key={person.membershipId}>
              <span>{person.displayName}{person.membershipId === data.viewerMembershipId ? ' (Sie)' : ''}</span>
              {data.canAssign && !slot.isPast && slot.isActive &&
                <button type="button" className="ghost shifts-small-action"
                  onClick={() => openConfirmation({
                    title: 'Eintrag entfernen?',
                    description: `${person.displayName} wird aus dieser Schicht ausgetragen.`,
                    action: async () => { await mutate({ action: 'remove', slotId: slot.id, membershipId: person.membershipId }, 'Eintrag wurde entfernt.'); },
                  })}>Entfernen</button>}
            </li>)}</ul>}
          <div className="shifts-actions">
            {slot.canJoin && <button type="button" disabled={saving}
              onClick={() => void mutate({ action: 'join', slotId: slot.id }, 'Sie sind für die Schicht eingetragen.')}>Selbst eintragen</button>}
            {slot.canLeave && <button type="button" className="ghost" disabled={saving}
              onClick={() => void mutate({ action: 'leave', slotId: slot.id }, 'Sie wurden aus der Schicht ausgetragen.')}>Selbst abmelden</button>}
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
              <button type="button" className="ghost" disabled={saving || !assignments[slot.id]}
                onClick={() => void mutate({
                  action: 'assign', slotId: slot.id, membershipId: Number(assignments[slot.id]),
                }, 'Person wurde zugeteilt.')}>Zuteilen</button>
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
              <button type="button" className="ghost" disabled={saving || !replaceTargets[slot.id] || !replacements[slot.id]}
                onClick={() => {
                  const replacementName = data.members.find(person =>
                    person.membershipId === Number(replacements[slot.id]))?.displayName ?? 'Die Vertretung';
                  void mutate({
                    action: 'substitute', slotId: slot.id, membershipId: Number(replaceTargets[slot.id]),
                    replacementMembershipId: Number(replacements[slot.id]), reason: 'vertretung',
                  }, `${replacementName} übernimmt die Vertretung.`);
                }}>Vertretung eintragen</button>
            </div>}
          {data.canManage && <div className="shifts-actions shifts-manage-actions">
            {slot.isActive && !slot.isPast && slot.stationActive &&
              <button type="button" className="ghost" onClick={() => edit(slot)}>Bearbeiten</button>}
            {slot.isActive && <button type="button" className="ghost"
              onClick={() => openConfirmation({
                title: 'Schicht deaktivieren?',
                description: 'Die Schicht bleibt in der Historie sichtbar; Ein- und Austragen ist danach nicht mehr möglich.',
                action: async () => { await mutate({ action: 'deactivate', slotId: slot.id }, 'Schicht wurde deaktiviert.'); },
              })}>Deaktivieren</button>}
          </div>}
        </article>)}</div>
      </section>)}
    {confirmation && <div className="shifts-dialog-backdrop">
      <section ref={dialogRef} tabIndex={-1} className="shifts-dialog" role="dialog" aria-modal="true"
        aria-labelledby="shifts-dialog-title" aria-describedby="shifts-dialog-description">
        <h2 id="shifts-dialog-title">{confirmation.title}</h2>
        <p id="shifts-dialog-description">{confirmation.description}</p>
        {error && <p className="error" role="alert">{error}</p>}
        <div className="shifts-actions">
          <button type="button" disabled={saving} onClick={() => void confirmation.action()}>
            {saving ? 'Wird gespeichert …' : 'Bestätigen'}
          </button>
          <button type="button" className="ghost" autoFocus disabled={saving} onClick={closeConfirmation}>Abbrechen</button>
        </div>
      </section>
    </div>}
  </div>;
}
