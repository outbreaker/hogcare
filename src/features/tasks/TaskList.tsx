import { useEffect, useRef, useState, type ReactNode } from 'react';
import './tasks.css';
import IconButton, { ButtonIcon, type ButtonDisplayMode, type IconName } from '../../IconButton';
import FormSheet from '../../FormSheet';
import { CasePhoto } from '../attachments/CaseAttachments';
import { CaseAlertHints } from '../alerts/CaseAlerts';
import {
  berlinDateTimeInput, formatGermanDateTime, formatGermanNumber,
  formatGermanNumberString, formatGermanTime, formatGermanWeekdayDate,
  formatGermanWeekdayShort, formatGermanDayMonth,
} from '../../date-time';

type TaskType = 'medication' | 'feeding' | 'weighing' | 'cleaning' | 'sample' | 'warning' | 'appointment';
type Task = {
  type: TaskType;
  caseId: number;
  caseNumber: string;
  animalName?: string | null;
  placeName?: string | null;
  stationName: string;
  phaseLabel: string;
  dueAt: string;
  overdue?: boolean;
  orderId?: number;
  sampleId?: number;
  alertId?: number;
  slotId?: number;
  versionId?: number;
  medication?: { name: string; dosage: string; unit: string; application: string };
  feeding?: {
    foodText: string; amountValue: string | null; amountUnit: string | null;
    scheduleText: string | null;
  };
  weighing?: { latestWeightGrams: number | null; latestWeightAt: string | null };
  sample?: { label: string; statusLabel: string };
  warning?: { label: string };
  appointment?: { label: string; endsAt: string; occupied: number; mine: boolean };
  event: { status: string; administeredAt: string } | null;
  canComplete?: boolean;
  handoverToStationLead: boolean;
};

const statusLabels: Record<string, string> = {
  gegeben: 'Gegeben',
  vergessen: 'Vergessen',
  verspaetet: 'Verspätet',
  abgelehnt: 'Abgelehnt',
  erledigt: 'Erledigt',
};
const typeLabels: Record<TaskType, string> = {
  medication: 'Medikation', feeding: 'Fütterung', weighing: 'Wiegen', cleaning: 'Säubern',
  sample: 'Probe', warning: 'Warnung', appointment: 'Termin',
};
/**
 * Verlauf links je Akte (#163, Nutzervorgabe 31.12.2026): passendes
 * Icon im Kreis, Eintraege einer Akte mit Linie verbunden. Klick
 * fuehrt an die passende Stelle der Akte; Saeubern hat keine
 * sinnvolle Aktenstelle und wird nur bestaetigt (kein Ziel),
 * Termine gehoeren zu keiner Akte.
 */
export function taskTimelineIcon(
  task: Pick<Task, 'type' | 'sample'>,
): IconName {
  switch (task.type) {
    case 'medication': return 'medication';
    case 'feeding': return 'feeding';
    case 'weighing': return 'weight';
    case 'cleaning': return 'cleaning';
    case 'warning': return 'warning';
    case 'appointment': return 'today';
    case 'sample': {
      const label = task.sample?.label ?? '';
      if (/kot/i.test(label)) return 'feces';
      if (/urin/i.test(label)) return 'urine';
      return 'observation';
    }
  }
}

export function taskTargetTab(task: Pick<Task, 'type'>): string | null {
  switch (task.type) {
    case 'medication': return 'medikation';
    case 'feeding': case 'weighing': return 'pflege';
    case 'sample': return 'behandlung';
    case 'warning': return 'uebersicht';
    case 'cleaning': case 'appointment': return null;
  }
}

const scopes = [
  ['alle', 'Alle'], ['eigene', 'Meine Fälle'], ['station', 'Station'],
  ['innen', 'Innenpflege'], ['aussen', 'Außenpflege'],
] as const;
const units: Record<string, string> = { g: 'g', ml: 'ml', stueck: 'Stück' };

export function displayTime(value: string) {
  return formatGermanTime(value, { fallback: 'Ungültige Uhrzeit', timeZoneName: true });
}

export function displayDosage(value: string) {
  return formatGermanNumberString(value);
}

function newKey() {
  if (typeof crypto !== 'undefined' && 'randomUUID' in crypto) return crypto.randomUUID();
  return `task-${Date.now()}-${Math.random().toString(36).slice(2)}-${Math.random().toString(36).slice(2)}`;
}

export type PendingCompletion = { key: string; occurredAt: string };

/** Tierarzt allein darf Fütterung/Wiegen nicht dokumentieren (Server prüft zusätzlich). */
export function canCompleteCareTask(roles: string[] = []) {
  const historyRoles = roles.filter(role => [
    'admin', 'stationsleitung', 'stationspersonal',
    'innenpaeppler', 'aussenpaeppler', 'tierarzt',
  ].includes(role));
  return !(historyRoles.length === 1 && historyRoles[0] === 'tierarzt');
}

/**
 * Fortschritt nur über Aufgaben, die der aktuelle Akteur selbst
 * abschließen kann (dieselben Bedingungen wie die Abhak-Buttons):
 * Medikation nur mit Freigabe (`canComplete`), Fütterung/Wiegen/
 * Säubern nur mit Care-Rolle und ohne `canComplete: false`.
 * Nur lesbare Aufgaben (z. B. Medikation für Tierarzt oder Päppler
 * ohne Freigabe) senken den Prozentsatz nicht; sie zählen weiter
 * in der getrennten Gesamtzahl offener Aufgaben.
 */
export function taskProgress(
  tasks: Task[], roles: string[], isCompleted: (task: Task) => boolean,
) {
  const completable = tasks.filter(task => (task.type === 'medication'
    ? task.canComplete === true
    : ['feeding', 'weighing', 'cleaning'].includes(task.type)
      && canCompleteCareTask(roles) && task.canComplete !== false));
  const done = completable.filter(task => isCompleted(task)).length;
  return {
    done,
    total: completable.length,
    percent: completable.length === 0 ? 100
      : Math.round((done / completable.length) * 100),
  };
}

/**
 * Ein Abhaken behält Schlüssel und Zeitpunkt, bis der Server den
 * Erfolg bestätigt. Geht die Antwort nach dem Speichern verloren,
 * wiederholt der nächste Versuch dieselbe Anfrage und erhält das
 * Replay statt einen zweiten Verlaufseintrag anzulegen.
 */
export function pendingCompletionAttempt(
  pending: Map<string, PendingCompletion>,
  taskKey: string,
  occurredAt: string,
  createKey: () => string = newKey,
): PendingCompletion {
  let attempt = pending.get(taskKey);
  if (!attempt) {
    attempt = { key: createKey(), occurredAt };
    pending.set(taskKey, attempt);
  }
  return attempt;
}

/**
 * Stabiler Schlüssel einer Aufgabe für Idempotenz und den
 * Erledigt-Zustand nach einem erfolgreichen Abhaken.
 */
export function taskCompletionKey(
  tenantId: number,
  task: Pick<Task, 'type' | 'caseId' | 'orderId' | 'versionId' | 'dueAt'>,
) {
  return `${tenantId}:${task.type}:${task.caseId}:${task.orderId ?? ''}`
    + `:${task.versionId ?? ''}:${task.dueAt}`;
}

/**
 * Nach bestätigtem Erfolg sofort als erledigt markieren, statt bis
 * zum asynchronen Reload den alten offenen Zustand (mit aktivem
 * Button und neuem Idempotenzschlüssel) stehen zu lassen: Ein
 * schneller zweiter Klick darf keinen zweiten Verlaufseintrag
 * anlegen.
 */
export function markTaskCompleted(
  tasks: Task[], completedKey: string, tenantId: number, administeredAt: string,
): Task[] {
  return tasks.map(task => (taskCompletionKey(tenantId, task) === completedKey
    ? {
      ...task,
      overdue: false,
      event: {
        status: task.type === 'medication' ? 'gegeben' : 'erledigt',
        administeredAt,
      },
    }
    : task));
}

/**
 * Lokale Erledigt-Sperren mit dem autoritativen Serverstand
 * abgleichen: Nur ein Reload, der nach dem bestätigten Erfolg
 * gestartet ist (höhere Lade-Generation als beim Abhaken), darf
 * eine Sperre aufheben. Bestätigt er das Ereignis, trägt ab dann
 * der Serverstand; meldet er die Aufgabe wieder offen (Eintrag in
 * der Fallakte korrigiert/ungültig), wird sie wieder abhakbar.
 * Ein älterer, noch laufender Reload hebt nichts auf.
 */
export function reconcileCompletedKeys(
  completed: Map<string, number>, tasks: Task[], tenantId: number,
  loadGeneration: number,
): Map<string, number> {
  const loadedKeys = new Set(tasks.map(task => taskCompletionKey(tenantId, task)));
  return new Map([...completed].filter(([key, completedGeneration]) =>
    completedGeneration >= loadGeneration || !loadedKeys.has(key)));
}

export function TaskList({ tenantId, roles = [], csrfToken, onCsrfToken, returnReloadCounter, onOpenCase, onOpenSample, caseId, buttonDisplayMode, belowWeek }: {
  tenantId: number;
  roles?: string[];
  csrfToken?: string;
  onCsrfToken?: (token: string) => void;
  returnReloadCounter: number;
  onOpenCase?: (caseId: number, tab?: string) => void;
  // Probe direkt an ihrer Stelle oeffnen (Labor-Detail), statt
  // erst die Fallakte zu oeffnen (#163, Christians Wunsch).
  onOpenSample?: (sampleId: number) => void;
  // Aufgaben-Tab der Fallakte: nur Aufgaben genau dieser Akte,
  // ohne Wochenleiste/Filter/Seitenpanels.
  caseId?: number;
  // Persoenliche Button-Darstellung (#180/#193) fuer alle
  // Aktions-Buttons; Filter-/Tagesauswahl bleibt Text (Auswahl,
  // keine Aktion), Falltitel bleibt Link-Text.
  buttonDisplayMode?: ButtonDisplayMode;
  // Offene/neue Auffaelligkeitsmeldungen direkt unter der
  // Datumsleiste (#163, Christians Wunsch 31.12.2026), nicht
  // ueber der Tagesliste. Nur Tagesliste, nie Aufgaben-Tab.
  belowWeek?: ReactNode;
}) {
  const [tasks, setTasks] = useState<Task[]>([]);
  const [date, setDate] = useState('');
  const [today, setToday] = useState('');
  const [selectedDate, setSelectedDate] = useState('');
  const [scope, setScope] = useState<string>('alle');
  const [loadedTenant, setLoadedTenant] = useState<number | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [attempt, setAttempt] = useState(0);
  // Wiegen ist die Schnellaktion mit Eingabe: Gewicht wird im
  // gemeinsamen FormSheet erfasst (#176 Scheibe 4), nicht inline
  // in der Liste. Abhaken ohne Eingabe bleibt direkte Aktion.
  const [weighTask, setWeighTask] = useState<Task | null>(null);
  const [weightInput, setWeightInput] = useState('');
  const [weighError, setWeighError] = useState('');
  // Nach Fehler/409/Stale ist der Entwurf gesperrt: nur unverändert
  // wiederholen oder abbrechen, nie geänderten Wert unter demselben
  // Idempotenzschlüssel senden (#176 Review Scheibe 4).
  const [weighLocked, setWeighLocked] = useState(false);
  const [weighConflict, setWeighConflict] = useState(false);
  // Fehlgeschlagener Wiege-Versuch je Aufgabe: Der Idempotenz-
  // schluessel in pendingCompletions bleibt bestehen, also muss
  // auch Wert + Fehler beim Wiederoeffnen gesperrt zurueckkommen,
  // statt einen korrigierten Wert unter dem alten Schluessel zu
  // senden (Copilot-Review #254).
  const failedWeighDrafts = useRef(new Map<string, { input: string; error: string }>());
  const [saving, setSaving] = useState('');
  const generation = useRef(0);
  const loadedTenantRef = useRef<number | null>(null);
  const loadedRequestRef = useRef<string | null>(null);
  const pendingCompletions = useRef(new Map<string, PendingCompletion>());
  const pendingWarnings = useRef(new Map<string, number[]>());
  // Bestätigt erledigte Aufgaben bleiben auch dann gesperrt, wenn
  // ein noch laufender Reload kurzzeitig den alten Stand liefert.
  const [completedKeys, setCompletedKeys] = useState<ReadonlySet<string>>(new Set());
  // Fallkarten einklappbar (#163); Standard aufgeklappt, Zustand
  // je Fall, bleibt bei stillem Reload erhalten.
  const [collapsedCases, setCollapsedCases] = useState<ReadonlySet<number>>(new Set());
  const completedKeysRef = useRef(new Map<string, number>());

  useEffect(() => {
    const current = ++generation.current;
    let cancelled = false;
    setError('');
    // Stiller Reload (Intervall/Fokus/Rückkehr aus der Akte): kein
    // sichtbarer Ladezustand, wenn dieselbe Auswahl (Verein, Scope,
    // Tag, Fall) bereits geladen ist; der Listenstand bleibt stehen.
    // Tag-/Scope-Wechsel dagegen zeigt den Ladezustand, damit die
    // alte Liste nicht weiter bedienbar ist und kein Abhaken auf
    // veralteten Zeilen landet (Copilot-Review #239).
    const requestKey = `${tenantId}:${scope}:${selectedDate}:${caseId ?? ''}`;
    if (loadedRequestRef.current !== requestKey) setLoading(true);
    fetch(`api/tasks.php?tenantId=${tenantId}&scope=${scope}`
      + (selectedDate ? `&date=${selectedDate}` : '')
      + (caseId ? `&caseId=${caseId}` : ''))
      .then(async response => {
        const body = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(body.error || 'Die Tagesliste konnte nicht geladen werden.');
        return body as { date: string; today?: string; tasks: Task[] };
      })
      .then(result => {
        if (!cancelled && generation.current === current) {
          const reconciled = reconcileCompletedKeys(
            completedKeysRef.current, result.tasks, tenantId, current);
          if (reconciled.size !== completedKeysRef.current.size) {
            completedKeysRef.current = reconciled;
            setCompletedKeys(new Set(reconciled.keys()));
          }
          setTasks(result.tasks);
          setDate(result.date);
          if (result.today) setToday(result.today);
          loadedTenantRef.current = tenantId;
          loadedRequestRef.current = requestKey;
          setLoadedTenant(tenantId);
        }
      })
      .catch(loadError => {
        if (!cancelled && generation.current === current) {
          setError(loadError instanceof Error ? loadError.message : 'Die Tagesliste konnte nicht geladen werden.');
          loadedTenantRef.current = tenantId;
          loadedRequestRef.current = requestKey;
          setLoadedTenant(tenantId);
        }
      })
      .finally(() => {
        if (!cancelled && generation.current === current) setLoading(false);
      });
    const refresh = () => setAttempt(value => value + 1);
    const timer = window.setInterval(refresh, 60000);
    window.addEventListener('focus', refresh);
    return () => {
      cancelled = true;
      window.clearInterval(timer);
      window.removeEventListener('focus', refresh);
    };
  }, [tenantId, scope, attempt, returnReloadCounter, selectedDate, caseId]);

  useEffect(() => { setSelectedDate(''); }, [tenantId, caseId]);

  async function complete(task: Task, weightGrams?: number, quiet = false): Promise<{ ok: boolean; error?: string; conflict?: boolean; notAttempted?: boolean }> {
    const key = `${task.type}:${task.caseId}:${task.orderId ?? ''}:${task.versionId ?? ''}`;
    const attemptKey = taskCompletionKey(tenantId, task);
    // Waehrend eines Tag-/Scope-Wechsels keine Aktion auf der
    // alten Liste (Anzeige zeigt dann ohnehin den Ladezustand).
    if (loading) return { ok: false, notAttempted: true, error: 'Die Tagesliste wird gerade geladen. Bitte kurz warten und erneut speichern.' };
    // Fehlgeschlagener Hintergrund-Reload: alte Liste ist nicht
    // verifiziert, kein Abhaken darauf (Copilot-Review #254).
    if (error) return { ok: false, notAttempted: true, error: 'Die Tagesliste konnte nicht aktualisiert werden. Bitte schließen, erneut laden und den aktuellen Stand prüfen.' };
    if (completedKeysRef.current.has(attemptKey)) return { ok: false, notAttempted: true, error: 'Diese Aufgabe ist bereits erledigt. Bitte schließen und den aktuellen Stand prüfen.' };
    const completionAttempt = pendingCompletionAttempt(
      pendingCompletions.current, attemptKey, berlinDateTimeInput());
    setSaving(key);
    setNotice('');
    let conflict = false;
    let endpoint = 'api/case-history.php';
    let payload: Record<string, unknown>;
    if (task.type === 'medication') {
      if (!task.orderId || !task.versionId) { setSaving(''); return { ok: false, notAttempted: true, error: 'Diese Aufgabe kann nicht abgehakt werden.' }; }
      endpoint = 'api/medication.php';
      payload = {
        tenantId, caseId: task.caseId, action: 'event',
        orderId: task.orderId, versionId: task.versionId, dueAt: task.dueAt,
        // „Gegeben“ gilt serverseitig nur zur Fälligkeit (wie in der
        // Fallakte); künftige Fälligkeiten bieten keinen Button an.
        administeredAt: task.dueAt, status: 'gegeben', reason: null,
        idempotencyKey: completionAttempt.key,
      };
      const warningIds = pendingWarnings.current.get(attemptKey);
      if (warningIds?.length) payload.warningEventIds = warningIds;
    } else {
      payload = {
        tenantId, caseId: task.caseId, entryKind: 'normal',
        occurredAt: completionAttempt.occurredAt, idempotencyKey: completionAttempt.key,
      };
      if (task.type === 'weighing') {
        payload.entryType = 'weight';
        payload.weightGrams = weightGrams;
      } else if (task.type === 'cleaning') {
        payload.entryType = 'cleaning';
      } else if (task.type === 'feeding' && task.feeding) {
        payload.entryType = 'feeding';
        payload.foodText = task.feeding.foodText;
        if (task.feeding.amountValue && task.feeding.amountUnit) {
          payload.amountValue = task.feeding.amountValue.replace('.', ',');
          payload.amountUnit = task.feeding.amountUnit;
        }
      } else { setSaving(''); return { ok: false, notAttempted: true, error: 'Diese Aufgabe kann nicht abgehakt werden.' }; }
    }
    try {
      const bodyText = JSON.stringify(payload);
      const send = (token: string) => fetch(endpoint, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json', 'X-HogCare-Request': '1',
          'X-CSRF-Token': token,
        },
        body: bodyText,
      });
      let response = await send(csrfToken ?? '');
      let body = await response.json().catch(() => ({}));
      if (response.status === 403 && body.code === 'csrf_invalid') {
        // Token-Rotation/Sitzungswechsel: frischen Token holen und
        // denselben idempotenten Versuch einmal wiederholen.
        const me = await fetch('api/me.php');
        const fresh = me.ok ? await me.json().catch(() => null) : null;
        if (fresh?.csrfToken) {
          onCsrfToken?.(fresh.csrfToken);
          response = await send(fresh.csrfToken);
          body = await response.json().catch(() => ({}));
        }
      }
      if (!response.ok) {
        if (response.status === 409 && body.code === 'near_administration'
            && Array.isArray(body.warnings) && body.warnings.length > 0) {
          pendingWarnings.current.set(attemptKey,
            body.warnings.map((warning: { eventId: number }) => warning.eventId));
          const details = body.warnings.map((warning: {
            medication: string; administeredAt: string;
          }) => `${warning.medication} um ${displayTime(warning.administeredAt)}`).join(', ');
          const message = `Weitere Gabe innerhalb des Intervalls: ${details}. `
            + 'Bitte prüfen und mit erneutem Klick ausdrücklich bestätigen.';
          setNotice(message);
          return { ok: false, error: message };
        }
        if (response.status === 409) {
          // Der Schlüssel gehört bereits zu einem gespeicherten
          // Eintrag mit anderen Angaben: Stand neu laden statt mit
          // demselben Schlüssel weiter zu versuchen.
          pendingCompletions.current.delete(attemptKey);
          pendingWarnings.current.delete(attemptKey);
          conflict = true;
          setAttempt(value => value + 1);
        }
        throw new Error(body.fields?.weightGrams || body.error
          || 'Die Aufgabe konnte nicht abgehakt werden.');
      }
      completedKeysRef.current.set(attemptKey, generation.current);
      setCompletedKeys(new Set(completedKeysRef.current.keys()));
      setTasks(current => markTaskCompleted(current, attemptKey, tenantId,
        task.type === 'medication' ? task.dueAt : completionAttempt.occurredAt));
      pendingCompletions.current.delete(attemptKey);
      pendingWarnings.current.delete(attemptKey);
      setNotice(task.type === 'medication'
        ? `Medikation für ${task.caseNumber} als gegeben dokumentiert.`
        : `${typeLabels[task.type]} für ${task.caseNumber} erledigt und im Verlauf dokumentiert.`);
      setAttempt(value => value + 1);
      return { ok: true };
    } catch (saveError) {
      const message = saveError instanceof Error ? saveError.message : 'Die Aufgabe konnte nicht abgehakt werden.';
      if (!quiet) setNotice(message);
      return { ok: false, error: message, conflict };
    } finally {
      setSaving('');
    }
  }

  const currentTenant = loadedTenant === tenantId;
  const isTaskCompleted = (task: Task) => Boolean(task.event)
    || completedKeys.has(taskCompletionKey(tenantId, task));
  // Warnungen stehen in der Tagesliste bereits als entscheidbare
  // Meldungen unter der Datumsleiste (AlertsOverview) und werden dort
  // nicht doppelt als Karte/Zahl gefuehrt; im Aufgaben-Tab der
  // Akte gibt es diese Liste nicht, dort bleibt das Hinweise-Panel.
  const countedTasks = caseId ? tasks : tasks.filter(task => task.type !== 'warning');
  const open = countedTasks.filter(task => !isTaskCompleted(task)).length;
  const overdue = countedTasks.filter(task => task.overdue && !isTaskCompleted(task)).length;
  const { done, total: completableTotal, percent } = taskProgress(tasks, roles, isTaskCompleted);
  const appointments = tasks.filter(task => task.type === 'appointment');
  const caseTasks = tasks.filter(task => task.type !== 'appointment' && task.type !== 'warning');
  const groups = [...caseTasks.reduce((map, task) => {
    const group = map.get(task.caseId) ?? [];
    group.push(task); map.set(task.caseId, group); return map;
  }, new Map<number, Task[]>()).values()];
  const todayDate = today ? new Date(`${today}T12:00:00`) : new Date();
  const isTodaySelected = !date || !today || date === today;
  const dayLabel = isTodaySelected ? 'heute' : 'an diesem Tag';
  const monday = new Date(todayDate);
  monday.setDate(todayDate.getDate() - ((todayDate.getDay() + 6) % 7));
  const week = Array.from({ length: 7 }, (_, index) => {
    const day = new Date(monday); day.setDate(monday.getDate() + index); return day;
  });
  const renderTask = (task: Task) => {
              const key = `${task.type}:${task.caseId}:${task.orderId ?? ''}:${task.versionId ?? ''}:${task.sampleId ?? task.alertId ?? task.slotId ?? ''}:${task.dueAt}`;
              const title = task.type === 'medication' ? task.medication?.name
                : task.type === 'feeding' ? task.feeding?.foodText
                : task.type === 'cleaning' ? 'Box säubern'
                : task.type === 'sample' ? task.sample?.label
                : task.type === 'warning' ? task.warning?.label
                : task.type === 'appointment' ? task.appointment?.label
                : 'Gewicht dokumentieren';
              const completed = isTaskCompleted(task);
              // Eintraege unter der Fallkarte: Igelname + Box statt
              // Station (Station steht schon im Kartenkopf, #163).
              const caseMeta = [task.animalName || task.caseNumber,
                task.placeName ?? null]
                .filter(Boolean).join(' · ');
              const targetTab = taskTargetTab(task);
              const openSampleDirect = task.type === 'sample' && task.sampleId
                && onOpenSample && !caseId;
              const timelineAction = openSampleDirect
                ? () => onOpenSample(task.sampleId!)
                : targetTab && task.caseId > 0 && onOpenCase && !caseId
                  ? () => onOpenCase(task.caseId, targetTab) : null;
              const timelineLabel = openSampleDirect
                ? `${task.sample?.label ?? 'Probe'} öffnen`
                : targetTab ? `${typeLabels[task.type]} in der Fallakte öffnen`
                : typeLabels[task.type];
              const timelineClass = 'tasks-timeline-icon'
                + (task.overdue && !completed ? ' tasks-timeline-overdue' : '')
                + (completed ? ' tasks-timeline-done' : '');
              return <li key={key} className={task.overdue && !completed ? 'tasks-overdue' : undefined}>
                <span className="tasks-rail">
                  {timelineAction
                    ? <button type="button" className={timelineClass}
                        aria-label={timelineLabel} title={timelineLabel}
                        onClick={timelineAction}>
                        <ButtonIcon name={taskTimelineIcon(task)} />
                      </button>
                    : <span aria-hidden="true" title={timelineLabel}
                        className={`${timelineClass} tasks-timeline-static`}>
                        <ButtonIcon name={taskTimelineIcon(task)} />
                      </span>}
                </span>
                <div className="tasks-entry">
                  <span className="tasks-chips">
                    <span className="tasks-chip">{typeLabels[task.type]}</span>
                    <span className="tasks-chip">{task.phaseLabel}</span>
                    {task.overdue && !completed && <span className="tasks-chip tasks-chip-overdue">Überfällig</span>}
                    {completed && <span className="tasks-chip">Erledigt</span>}
                  </span>
                  <strong>{title}</strong>
                  {task.handoverToStationLead && <span>Übernahme durch Stationsleitung</span>}
                  {task.type === 'medication' && task.medication && <>
                    <span>{displayDosage(task.medication.dosage)} {task.medication.unit} · {task.medication.application}</span>
                    <span>{displayTime(task.dueAt)} · {caseMeta}</span>
                  </>}
                  {task.type === 'feeding' && task.feeding && <span>
                    {[task.feeding.amountValue
                      ? `${displayDosage(task.feeding.amountValue)} ${units[task.feeding.amountUnit ?? ''] ?? ''}` : null,
                    task.feeding.scheduleText, caseMeta]
                      .filter(Boolean).join(' · ')}
                  </span>}
                  {task.type === 'weighing' && <span>
                    {task.weighing?.latestWeightGrams
                      ? `Letztes Gewicht ${formatGermanNumber(task.weighing.latestWeightGrams)} g`
                        + (task.weighing.latestWeightAt
                          ? ` · ${formatGermanDateTime(task.weighing.latestWeightAt)}` : '')
                      : 'Noch kein Gewicht dokumentiert'}
                    {' · '}{caseMeta}
                  </span>}
                  {task.type === 'cleaning' && <span>{caseMeta}</span>}
                  {task.type === 'sample' && task.sample && <span>
                    {task.sample.statusLabel} · offen seit {formatGermanDateTime(task.dueAt)}
                    {' · '}{caseMeta}</span>}
                  {task.type === 'warning' && <span>
                    Entscheidung offen seit {formatGermanDateTime(task.dueAt)}
                    {' · '}{caseMeta}</span>}
                  {task.type === 'appointment' && task.appointment && <span>
                    {displayTime(task.dueAt)}–{displayTime(task.appointment.endsAt)}
                    {' · '}{task.stationName}
                    {task.appointment.mine ? ' · Eigene Schicht'
                      : task.appointment.occupied === 0 ? ' · Noch unbesetzt' : ' · Besetzt'}</span>}
                  {completed && <span className="tasks-completed">
                    {task.event
                      ? `${statusLabels[task.event.status] ?? 'Erledigt'} · dokumentiert um ${displayTime(task.event.administeredAt)}`
                      : 'Erledigt'}
                  </span>}
                </div>
                <div className="tasks-actions">
                  {isTodaySelected && !completed && task.type === 'medication' && task.canComplete
                    && new Date(task.dueAt).getTime() <= Date.now() &&
                    <IconButton icon="medication" label="Medikation gegeben"
                      mode={buttonDisplayMode} disabled={saving !== ''}
                      onClick={() => complete(task)} />}
                  {isTodaySelected && !completed && task.type === 'weighing' && canCompleteCareTask(roles)
                    && task.canComplete !== false &&
                    <IconButton icon="weight" label="Gewicht erfassen" visibleLabel="Wiegen"
                      mode={buttonDisplayMode} disabled={saving !== ''}
                      onClick={() => {
                        const draft = failedWeighDrafts.current.get(taskCompletionKey(tenantId, task));
                        setWeighTask(task);
                        setWeightInput(draft?.input ?? '');
                        setWeighError(draft?.error ?? '');
                        setWeighLocked(Boolean(draft));
                        setWeighConflict(false);
                      }} />}
                  {isTodaySelected && !completed && task.type === 'feeding' && canCompleteCareTask(roles)
                    && task.canComplete !== false &&
                    <IconButton icon="feeding" label="Fütterung erledigt" visibleLabel="Erledigt"
                      mode={buttonDisplayMode} disabled={saving !== ''}
                      onClick={() => complete(task)} />}
                  {isTodaySelected && !completed && task.type === 'cleaning' && canCompleteCareTask(roles)
                    && task.canComplete !== false &&
                    <IconButton icon="check" label="Säubern erledigt" visibleLabel="Erledigt"
                      mode={buttonDisplayMode} disabled={saving !== ''}
                      onClick={() => complete(task)} />}
                  {task.type === 'sample' && task.sampleId && onOpenSample && !caseId &&
                    <IconButton icon="sample" mode={buttonDisplayMode}
                      label={`${task.sample?.label ?? 'Probe'} öffnen`}
                      visibleLabel="Probe öffnen"
                      onClick={() => onOpenSample(task.sampleId!)} />}
                  {task.caseId > 0 && onOpenCase && !caseId &&
                    <IconButton icon="open" className="ghost" mode={buttonDisplayMode}
                      label={completed ? 'Verlauf öffnen' : 'Fallakte öffnen'}
                      visibleLabel={completed ? 'Verlauf öffnen' : 'Fallakte'}
                      onClick={() => onOpenCase(task.caseId)} />}
                </div>
              </li>;
              };
  // Fortschritt oben rechts neben dem Titel (Tablet/Desktop);
  // mobil steht er im Aufgaben-Tab der Akte vor Hinweisen und
  // Aufgaben, in der Tagesliste unter der Liste (CSS-Ordnung
  // in tasks.css). Erst nach dem Laden, damit keine falschen
  // Zahlen aufblitzen.
  const progressPanel = !loading && !error && currentTenant
    ? <section className="tasks-panel tasks-progress-panel"
        aria-label={isTodaySelected ? 'Fortschritt heute' : 'Fortschritt an diesem Tag'}>
        <h3>{isTodaySelected ? 'Fortschritt heute' : 'Fortschritt an diesem Tag'}</h3>
        <p className="tasks-percent">{percent} %</p>
        <div className="tasks-progress" role="progressbar" aria-valuenow={percent}
          aria-valuemin={0} aria-valuemax={100} aria-label="Erledigte Aufgaben">
          <span style={{ width: `${percent}%` }} />
        </div>
        {/* Nenner erklaeren: Fortschritt zaehlt nur selbst
            abhakbare Aufgaben, die Gesamtzahl daneben alle
            gezaehlten (inkl. Probe/Termin) - sonst wirken
            z. B. 0/16 und 19 Aufgaben widerspruechlich. */}
        <p>{done} / {completableTotal} abhakbare Aufgaben erledigt
          {' · '}{open} von {countedTasks.length} Aufgaben offen
          {overdue > 0 ? ` · ${overdue} überfällig` : ''}</p>
      </section>
    : null;
  // Hinweise im Aufgaben-Tab der Akte links neben dem
  // Fortschritt in den freien Raum der Kopfzeile
  // (Tablet/Desktop); mobil steht das Panel per CSS-Ordnung
  // zwischen Fortschritt und Aufgaben.
  const hintsPanel = caseId && !loading && !error && currentTenant
    ? <section className="tasks-panel tasks-hints-panel"
        aria-label={isTodaySelected ? 'Hinweise für heute' : 'Hinweise für diesen Tag'}>
        <h3>{isTodaySelected ? 'Hinweise für heute' : 'Hinweise für diesen Tag'}</h3>
        {/* Echte Meldungsliste mit Bearbeiten/Entscheiden/
            Zurückziehen (Admin auch fremde) statt reiner
            Aufgaben-Zeilen ohne Buttons. */}
        <CaseAlertHints tenantId={tenantId} caseId={caseId}
          roles={roles} csrfToken={csrfToken ?? ''}
          onCsrfToken={token => onCsrfToken?.(token)}
          buttonDisplayMode={buttonDisplayMode}
          onChanged={() => setAttempt(value => value + 1)} />
      </section>
    : null;
  // Im Aufgaben-Tab der Akte kein sichtbarer Titel
  // "Aufgaben dieser Akte" (Christians Vorgabe): der Tab
  // sagt es schon, der Raum geht an die Hinweise. Als
  // aria-label bleibt die Bezeichnung fuer Screenreader.
  return <section className={caseId ? 'tasks-view tasks-view--case' : 'card tasks-view'}
    aria-label={caseId ? 'Aufgaben dieser Akte' : undefined}>
    <div className={caseId ? 'tasks-head tasks-head--case' : 'tasks-head'}>
      {!caseId && <h2 className="tasks-title">{isTodaySelected
        ? 'Heute – Tagesliste und Aufgaben' : 'Tagesliste und Aufgaben'}</h2>}
      {hintsPanel}
      {progressPanel}
    </div>
    {!caseId && <div className="tasks-week" aria-label="Woche – Tag wählen">
      {week.map(day => {
        const dayKey = `${day.getFullYear()}-${String(day.getMonth() + 1).padStart(2, '0')}-${String(day.getDate()).padStart(2, '0')}`;
        const isToday = dayKey === today;
        const isSelected = dayKey === (date || today);
        return <button key={dayKey} type="button"
          className={'tasks-day' + (isToday ? ' tasks-day-today' : '')
            + (isSelected ? ' tasks-day-selected' : '')}
          aria-current={isToday ? 'date' : undefined}
          aria-pressed={isSelected}
          aria-label={`${formatGermanWeekdayDate(dayKey)}${isToday ? ' (heute)' : ''} öffnen`}
          onClick={() => setSelectedDate(isToday ? '' : dayKey)}>
          <strong>{formatGermanWeekdayShort(dayKey)}</strong>
          <span>{formatGermanDayMonth(dayKey)}</span>
          {isSelected && <span className="tasks-day-count">{countedTasks.length}
            <span className="tasks-day-count-label"> Aufgaben</span></span>}
          {isToday && !isSelected && <span className="tasks-day-count">Heute</span>}
        </button>;
      })}
    </div>}
    {!caseId && belowWeek &&
      <div className="tasks-below-week">{belowWeek}</div>}
    {!caseId && <div className="tasks-filters" role="group" aria-label="Tagesliste filtern">
      {scopes.map(([value, label]) => <button key={value} type="button"
        className={scope === value ? 'tasks-filter-active' : 'ghost'}
        aria-pressed={scope === value} onClick={() => setScope(value)}>{label}</button>)}
    </div>}
    {notice && <p className="tasks-notice" role="status">{notice}</p>}
    {loading || !currentTenant ? <p className="tasks-state" role="status">Tagesliste wird geladen …</p>
      : error ? <div className="tasks-state" role="alert"><p className="error">{error}</p>
        <IconButton icon="retry" label="Erneut laden" mode={buttonDisplayMode}
          onClick={() => setAttempt(value => value + 1)} /></div>
        : <div className="tasks-layout">
          <div className="tasks-main">
          <p className="tasks-date">{date ? formatGermanWeekdayDate(date) : 'Heute'}
            {' · '}{open} offen{overdue > 0 ? ` · ${overdue} überfällig` : ''}</p>
          {groups.length === 0 ? <p>{tasks.length === 0 ? `Für ${dayLabel} sind keine Aufgaben in dieser Auswahl vorhanden.` : caseId ? 'Keine Fallaufgaben – Hinweise stehen oben.' : 'Keine Fallaufgaben in dieser Auswahl – Termine stehen rechts, Meldungen unter der Datumsleiste.'}</p>
            : groups.map(group => {
              const collapsed = collapsedCases.has(group[0].caseId);
              return <article key={group[0].caseId} className="tasks-case-card">
              <header>
                <CasePhoto tenantId={tenantId} caseId={group[0].caseId}
                  className="tasks-case-photo"
                  label={group[0].animalName || group[0].caseNumber}
                  onClick={onOpenCase && !caseId
                    ? () => onOpenCase(group[0].caseId) : undefined} />
                <h3>{onOpenCase && !caseId
                  ? <button type="button" className="tasks-case-title"
                      aria-label={`Fallakte ${group[0].animalName || group[0].caseNumber} öffnen`}
                      onClick={() => onOpenCase(group[0].caseId)}>
                      {group[0].animalName || group[0].caseNumber}</button>
                  : group[0].animalName || group[0].caseNumber}
                  {/* Ueberfaellig-Label direkt an der Ueberschrift
                      statt bei den Buttons (#163). */}
                  {group.some(task => task.overdue && !isTaskCompleted(task))
                    && <span className="tasks-chip tasks-chip-overdue">Überfällig</span>}</h3>
                <span className="tasks-case-meta">{group[0].caseNumber} · {group[0].phaseLabel} · {group[0].stationName}
                  {group[0].placeName ? ` · ${group[0].placeName}` : ''}</span>
                {/* Fallakte links mit Symbol und Text nebeneinander,
                    Einklappen immer als Symbol rechts daneben -
                    beides unabhaengig von der Button-Darstellung
                    (#163, Christians Vorgabe). */}
                <div className="tasks-case-actions">
                {onOpenCase && !caseId &&
                  <IconButton icon="open" className="ghost tasks-case-open"
                    mode="icon-text"
                    label={`Fallakte ${group[0].caseNumber} öffnen`}
                    visibleLabel="Fallakte"
                    onClick={() => onOpenCase(group[0].caseId)} />}
                <IconButton icon={collapsed ? 'more' : 'collapse'}
                  className="ghost tasks-case-toggle" mode="icon"
                  aria-expanded={!collapsed}
                  label={`Aufgaben von ${group[0].animalName || group[0].caseNumber} ${collapsed ? 'aufklappen' : 'einklappen'}`}
                  onClick={() => setCollapsedCases(current => {
                    const next = new Set(current);
                    if (next.has(group[0].caseId)) next.delete(group[0].caseId);
                    else next.add(group[0].caseId);
                    return next;
                  })} />
                </div>
              </header>
              {!collapsed && <ul className="tasks-list">{group.map(renderTask)}</ul>}
            </article>; })}
          </div>
          {!caseId && <aside className="tasks-aside">
            <section className="tasks-panel" aria-label="Nächste Termine">
              <h3>Nächste Termine</h3>
              {appointments.length === 0 ? <p>{isTodaySelected ? 'Heute keine Termine.' : 'An diesem Tag keine Termine.'}</p>
                : <ul className="tasks-list tasks-list--appointments">{appointments.map(renderTask)}</ul>}
            </section>
          </aside>}
        </div>}
    {weighTask && (() => {
      // Reload-Abgleich: Aufgabe inzwischen erledigt/entfernt/
      // nicht mehr abhakbar -> Sheet sperren statt Duplikat.
      const current = tasks.find(task => task.type === 'weighing'
        && task.caseId === weighTask.caseId && task.dueAt === weighTask.dueAt);
      // Ladefehler zaehlt als stale: Die alte Liste bleibt zwar
      // gemountet, ist aber nicht verifiziert (Copilot #254).
      const stale = Boolean(error) || (!loading && currentTenant
        && (!current || Boolean(current.event) || current.canComplete === false
          || completedKeys.has(taskCompletionKey(tenantId, weighTask))));
      return <FormSheet open title="Gewicht erfassen"
      subtitle={`${weighTask.animalName || weighTask.caseNumber} · ${weighTask.caseNumber}`}
      dirty={weightInput !== '' && !weighLocked} busy={saving !== ''}
      buttonDisplayMode={buttonDisplayMode}
      onClose={() => { setWeighTask(null); setWeightInput(''); setWeighError(''); setWeighLocked(false); setWeighConflict(false); }}>
      <form onSubmit={async event => {
        event.preventDefault();
        const grams = Number(weightInput);
        if (!Number.isInteger(grams) || grams < 1 || grams > 100000) {
          setWeighError('Bitte ein Gewicht zwischen 1 und 100000 Gramm eingeben.');
          return;
        }
        setWeighError('');
        const result = await complete(weighTask, grams, true);
        const draftKey = taskCompletionKey(tenantId, weighTask);
        if (result.ok) {
          failedWeighDrafts.current.delete(draftKey);
          setWeighTask(null); setWeightInput(''); setWeighLocked(false);
        } else if (result.notAttempted) {
          setWeighError(result.error || 'Das Gewicht wurde noch nicht gespeichert.');
        } else {
          setWeighLocked(true);
          const message = (result.error || 'Das Gewicht konnte nicht gespeichert werden.')
            + (result.conflict
              ? ' Bitte schließen und den aktuellen Stand prüfen.'
              : ' Der Speicherstand ist unklar: unverändert erneut versuchen oder abbrechen und den Verlauf prüfen. Beim erneuten Öffnen bleibt dieser Versuch gesperrt stehen.');
          if (result.conflict) {
            // Schluessel ist bereits verworfen (409): kein gesperrter
            // Entwurf fuer das Wiederoeffnen, Stand wird neu geladen.
            failedWeighDrafts.current.delete(draftKey);
            setWeighConflict(true);
          } else {
            failedWeighDrafts.current.set(draftKey, { input: weightInput, error: message });
          }
          setWeighError(message);
        }
      }}>
        {weighTask.weighing?.latestWeightGrams
          ? <p>Letztes Gewicht {formatGermanNumber(weighTask.weighing.latestWeightGrams)} g
            {weighTask.weighing.latestWeightAt
              ? ` · ${formatGermanDateTime(weighTask.weighing.latestWeightAt)}` : ''}</p>
          : <p>Noch kein Gewicht dokumentiert.</p>}
        {stale && <p className="error" role="alert">{error
          ? 'Die Tagesliste konnte nicht aktualisiert werden. Bitte schließen, erneut laden und den aktuellen Stand prüfen.'
          : 'Diese Aufgabe ist inzwischen erledigt oder nicht mehr abhakbar. Bitte schließen und den aktuellen Stand prüfen.'}</p>}
        <fieldset disabled={saving !== '' || weighLocked || stale}>
        <label>Gewicht in Gramm
          <input inputMode="numeric" pattern="[0-9]*" min="1" max="100000" required
            autoFocus value={weightInput}
            onChange={event => setWeightInput(event.target.value.replace(/\D/g, ''))} />
        </label>
        </fieldset>
        {weighError && <p className="error" role="alert">{weighError}</p>}
        <div className="form-sheet-actions">
          <IconButton type="submit" icon="weight"
            label={weighLocked ? 'Unverändert erneut versuchen' : 'Gewicht speichern'}
            alwaysText={weighLocked}
            mode={buttonDisplayMode} disabled={saving !== '' || !weightInput || stale || weighConflict} />
          <IconButton icon="close" label="Abbrechen" mode={buttonDisplayMode}
            className="ghost form-sheet-cancel-action" disabled={saving !== ''}
            onClick={event => {
              event.currentTarget.closest('.form-sheet')
                ?.querySelector<HTMLButtonElement>('.form-sheet-close')?.click();
            }} />
        </div>
      </form>
    </FormSheet>;
    })()}
  </section>;
}
