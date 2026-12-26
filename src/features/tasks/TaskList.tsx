import { useEffect, useRef, useState } from 'react';
import './tasks.css';

type Task = {
  caseId: number;
  caseNumber: string;
  stationName: string;
  orderId: number;
  versionId: number;
  dueAt: string;
  medication: { name: string; dosage: string; unit: string; application: string };
  event: { status: string; administeredAt: string } | null;
  handoverToStationLead: boolean;
};

const statusLabels: Record<string, string> = {
  gegeben: 'Gegeben',
  vergessen: 'Vergessen',
  verspaetet: 'Verspätet',
  abgelehnt: 'Abgelehnt',
};

export function displayTime(value: string) {
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? 'Ungültige Uhrzeit'
    : new Intl.DateTimeFormat('de-DE', {
      hour: '2-digit', minute: '2-digit', timeZone: 'Europe/Berlin', timeZoneName: 'short',
    }).format(date);
}

export function displayDosage(value: string) {
  const dosage = Number(value);
  return Number.isFinite(dosage)
    ? new Intl.NumberFormat('de-DE', { maximumFractionDigits: 6 }).format(dosage) : value;
}

export function TaskList({ tenantId, returnReloadCounter, onOpenCase }: {
  tenantId: number;
  returnReloadCounter: number;
  onOpenCase: (caseId: number) => void;
}) {
  const [tasks, setTasks] = useState<Task[]>([]);
  const [date, setDate] = useState('');
  const [loadedTenant, setLoadedTenant] = useState<number | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [attempt, setAttempt] = useState(0);
  const generation = useRef(0);
  const loadedTenantRef = useRef<number | null>(null);

  useEffect(() => {
    const current = ++generation.current;
    let cancelled = false;
    setError('');
    // Stiller Reload (Intervall/Fokus/Rückkehr aus der Akte): kein
    // sichtbarer Ladezustand, wenn die Liste für diesen Verein
    // bereits geladen ist; der Listenstand bleibt stehen.
    if (loadedTenantRef.current !== tenantId) setLoading(true);
    fetch(`api/tasks.php?tenantId=${tenantId}`)
      .then(async response => {
        const body = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(body.error || 'Die Tagesliste konnte nicht geladen werden.');
        return body as { date: string; tasks: Task[] };
      })
      .then(result => {
        if (!cancelled && generation.current === current) {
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
  }, [tenantId, attempt, returnReloadCounter]);

  const currentTenant = loadedTenant === tenantId;
  return <section className="card tasks-view">
    <h2>Tagesliste</h2>
    {loading || !currentTenant ? <p role="status">Tagesliste wird geladen …</p>
      : error ? <div role="alert"><p className="error">{error}</p>
        <button type="button" onClick={() => setAttempt(value => value + 1)}>Erneut laden</button></div>
        : <>
          <p className="tasks-date">{date ? new Intl.DateTimeFormat('de-DE', {
            weekday: 'long', day: '2-digit', month: 'long', year: 'numeric', timeZone: 'Europe/Berlin',
          }).format(new Date(`${date}T12:00:00Z`)) : 'Heute'}</p>
          {tasks.length === 0 ? <p>Heute sind keine Medikationsfälligkeiten vorhanden.</p>
            : <ul className="tasks-list">{tasks.map(task => <li
              key={`${task.caseId}:${task.orderId}:${task.versionId}:${task.dueAt}`}>
              <div>
                <strong>{task.medication.name}</strong>
                {task.handoverToStationLead && <span>Übernahme durch Stationsleitung</span>}
                <span>{displayDosage(task.medication.dosage)} {task.medication.unit} · {task.medication.application}</span>
                <span>{displayTime(task.dueAt)} · {task.caseNumber} · {task.stationName}</span>
                {task.event && <span className="tasks-completed">
                  {statusLabels[task.event.status] ?? task.event.status} · dokumentiert um {displayTime(task.event.administeredAt)}
                </span>}
              </div>
              <button type="button" className="ghost" onClick={() => onOpenCase(task.caseId)}>
                {task.event ? 'Verlauf öffnen' : 'Fallakte öffnen'}
              </button>
            </li>)}</ul>}
        </>}
  </section>;
}
