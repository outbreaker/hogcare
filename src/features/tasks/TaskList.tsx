import { useEffect, useRef, useState } from 'react';
import './tasks.css';
import {
  berlinDateTimeInput, formatGermanDateTime, formatGermanNumber, formatGermanTime,
  formatGermanWeekdayDate,
} from '../../date-time';

type TaskType = 'medication' | 'feeding' | 'weighing';
type Task = {
  type: TaskType;
  caseId: number;
  caseNumber: string;
  stationName: string;
  phaseLabel: string;
  dueAt: string;
  overdue?: boolean;
  orderId?: number;
  versionId?: number;
  medication?: { name: string; dosage: string; unit: string; application: string };
  feeding?: {
    foodText: string; amountValue: string | null; amountUnit: string | null;
    scheduleText: string | null;
  };
  weighing?: { latestWeightGrams: number | null; latestWeightAt: string | null };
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
  medication: 'Medikation', feeding: 'Fütterung', weighing: 'Wiegen',
};
const scopes = [
  ['alle', 'Alle'], ['eigene', 'Meine Fälle'], ['station', 'Station'],
  ['innen', 'Innenpflege'], ['aussen', 'Außenpflege'],
] as const;
const units: Record<string, string> = { g: 'g', ml: 'ml', stueck: 'Stück' };

export function displayTime(value: string) {
  return formatGermanTime(value, { fallback: 'Ungültige Uhrzeit', timeZoneName: true });
}

export function displayDosage(value: string) {
  const dosage = Number(value);
  return Number.isFinite(dosage)
    ? formatGermanNumber(dosage, { maximumFractionDigits: 6 }) : value;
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

export function TaskList({ tenantId, roles = [], csrfToken, onCsrfToken, returnReloadCounter, onOpenCase }: {
  tenantId: number;
  roles?: string[];
  csrfToken?: string;
  onCsrfToken?: (token: string) => void;
  returnReloadCounter: number;
  onOpenCase: (caseId: number) => void;
}) {
  const [tasks, setTasks] = useState<Task[]>([]);
  const [date, setDate] = useState('');
  const [scope, setScope] = useState<string>('alle');
  const [loadedTenant, setLoadedTenant] = useState<number | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [attempt, setAttempt] = useState(0);
  const [weights, setWeights] = useState<Record<number, string>>({});
  const [saving, setSaving] = useState('');
  const generation = useRef(0);
  const loadedTenantRef = useRef<number | null>(null);
  const pendingCompletions = useRef(new Map<string, PendingCompletion>());
  const pendingWarnings = useRef(new Map<string, number[]>());
  // Bestätigt erledigte Aufgaben bleiben auch dann gesperrt, wenn
  // ein noch laufender Reload kurzzeitig den alten Stand liefert.
  const [completedKeys, setCompletedKeys] = useState<ReadonlySet<string>>(new Set());
  const completedKeysRef = useRef(new Map<string, number>());

  useEffect(() => {
    const current = ++generation.current;
    let cancelled = false;
    setError('');
    // Stiller Reload (Intervall/Fokus/Rückkehr aus der Akte): kein
    // sichtbarer Ladezustand, wenn die Liste für diesen Verein
    // bereits geladen ist; der Listenstand bleibt stehen.
    if (loadedTenantRef.current !== tenantId) setLoading(true);
    fetch(`api/tasks.php?tenantId=${tenantId}&scope=${scope}`)
      .then(async response => {
        const body = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(body.error || 'Die Tagesliste konnte nicht geladen werden.');
        return body as { date: string; tasks: Task[] };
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
          loadedTenantRef.current = tenantId;
          setLoadedTenant(tenantId);
        }
      })
      .catch(loadError => {
        if (!cancelled && generation.current === current) {
          setError(loadError instanceof Error ? loadError.message : 'Die Tagesliste konnte nicht geladen werden.');
          loadedTenantRef.current = tenantId;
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
  }, [tenantId, scope, attempt, returnReloadCounter]);

  async function complete(task: Task) {
    const key = `${task.type}:${task.caseId}:${task.orderId ?? ''}:${task.versionId ?? ''}`;
    const attemptKey = taskCompletionKey(tenantId, task);
    if (completedKeysRef.current.has(attemptKey)) return;
    const completionAttempt = pendingCompletionAttempt(
      pendingCompletions.current, attemptKey, berlinDateTimeInput());
    setSaving(key);
    setNotice('');
    let endpoint = 'api/case-history.php';
    let payload: Record<string, unknown>;
    if (task.type === 'medication') {
      if (!task.orderId || !task.versionId) { setSaving(''); return; }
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
        payload.weightGrams = Number(weights[task.caseId]);
      } else if (task.type === 'feeding' && task.feeding) {
        payload.entryType = 'feeding';
        payload.foodText = task.feeding.foodText;
        if (task.feeding.amountValue && task.feeding.amountUnit) {
          payload.amountValue = task.feeding.amountValue.replace('.', ',');
          payload.amountUnit = task.feeding.amountUnit;
        }
      } else { setSaving(''); return; }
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
          setNotice(`Weitere Gabe innerhalb des Intervalls: ${details}. `
            + 'Bitte prüfen und mit erneutem Klick ausdrücklich bestätigen.');
          return;
        }
        if (response.status === 409) {
          // Der Schlüssel gehört bereits zu einem gespeicherten
          // Eintrag mit anderen Angaben: Stand neu laden statt mit
          // demselben Schlüssel weiter zu versuchen.
          pendingCompletions.current.delete(attemptKey);
          pendingWarnings.current.delete(attemptKey);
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
    } catch (saveError) {
      setNotice(saveError instanceof Error ? saveError.message : 'Die Aufgabe konnte nicht abgehakt werden.');
    } finally {
      setSaving('');
    }
  }

  const currentTenant = loadedTenant === tenantId;
  const isTaskCompleted = (task: Task) => Boolean(task.event)
    || completedKeys.has(taskCompletionKey(tenantId, task));
  const open = tasks.filter(task => !isTaskCompleted(task)).length;
  const overdue = tasks.filter(task => task.overdue && !isTaskCompleted(task)).length;
  return <section className="card tasks-view">
    <h2>Heute: Tagesliste</h2>
    <div className="tasks-filters" role="group" aria-label="Tagesliste filtern">
      {scopes.map(([value, label]) => <button key={value} type="button"
        className={scope === value ? 'tasks-filter-active' : 'ghost'}
        aria-pressed={scope === value} onClick={() => setScope(value)}>{label}</button>)}
    </div>
    {notice && <p role="status">{notice}</p>}
    {loading || !currentTenant ? <p role="status">Tagesliste wird geladen …</p>
      : error ? <div role="alert"><p className="error">{error}</p>
        <button type="button" onClick={() => setAttempt(value => value + 1)}>Erneut laden</button></div>
        : <>
          <p className="tasks-date">{date ? formatGermanWeekdayDate(date) : 'Heute'}
            {' · '}{open} offen{overdue > 0 ? ` · ${overdue} überfällig` : ''}</p>
          {tasks.length === 0 ? <p>Heute sind keine Aufgaben in dieser Auswahl vorhanden.</p>
            : <ul className="tasks-list">{tasks.map(task => {
              const key = `${task.type}:${task.caseId}:${task.orderId ?? ''}:${task.versionId ?? ''}:${task.dueAt}`;
              const title = task.type === 'medication' ? task.medication?.name
                : task.type === 'feeding' ? task.feeding?.foodText : 'Gewicht dokumentieren';
              const completed = isTaskCompleted(task);
              return <li key={key} className={task.overdue && !completed ? 'tasks-overdue' : undefined}>
                <div>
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
                    <span>{displayTime(task.dueAt)} · {task.caseNumber} · {task.stationName}</span>
                  </>}
                  {task.type === 'feeding' && task.feeding && <span>
                    {[task.feeding.amountValue
                      ? `${displayDosage(task.feeding.amountValue)} ${units[task.feeding.amountUnit ?? ''] ?? ''}` : null,
                    task.feeding.scheduleText, task.caseNumber, task.stationName]
                      .filter(Boolean).join(' · ')}
                  </span>}
                  {task.type === 'weighing' && <span>
                    {task.weighing?.latestWeightGrams
                      ? `Letztes Gewicht ${formatGermanNumber(task.weighing.latestWeightGrams)} g`
                        + (task.weighing.latestWeightAt
                          ? ` · ${formatGermanDateTime(task.weighing.latestWeightAt)}` : '')
                      : 'Noch kein Gewicht dokumentiert'}
                    {' · '}{task.caseNumber} · {task.stationName}
                  </span>}
                  {completed && <span className="tasks-completed">
                    {task.event
                      ? `${statusLabels[task.event.status] ?? 'Erledigt'} · dokumentiert um ${displayTime(task.event.administeredAt)}`
                      : 'Erledigt'}
                  </span>}
                </div>
                <div className="tasks-actions">
                  {!completed && task.type === 'medication' && task.canComplete
                    && new Date(task.dueAt).getTime() <= Date.now() &&
                    <button type="button" disabled={saving !== ''}
                      onClick={() => complete(task)}>Medikation gegeben</button>}
                  {!completed && task.type === 'weighing' && canCompleteCareTask(roles)
                    && task.canComplete !== false && <>
                    <label>Gewicht in Gramm
                      <input inputMode="numeric" pattern="[0-9]*" min="1" max="100000"
                        value={weights[task.caseId] ?? ''}
                        onChange={event => setWeights(value => ({
                          ...value, [task.caseId]: event.target.value.replace(/\D/g, ''),
                        }))} />
                    </label>
                    <button type="button" disabled={!weights[task.caseId] || saving !== ''}
                      onClick={() => complete(task)}>Wiegen erledigt</button>
                  </>}
                  {!completed && task.type === 'feeding' && canCompleteCareTask(roles)
                    && task.canComplete !== false &&
                    <button type="button" disabled={saving !== ''}
                      onClick={() => complete(task)}>Fütterung erledigt</button>}
                  <button type="button" className="ghost" onClick={() => onOpenCase(task.caseId)}>
                    {completed ? 'Verlauf öffnen' : 'Fallakte öffnen'}
                  </button>
                </div>
              </li>;
            })}</ul>}
        </>}
  </section>;
}
