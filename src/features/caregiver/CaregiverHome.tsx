import { useEffect, useState } from 'react';
import './caregiver.css';
import { formatGermanTime } from '../../date-time';
import IconButton, { type ButtonDisplayMode, type IconName } from '../../IconButton';
import {
  caregiverSections, collectCaregiverCases, nextTaskByCase, taskLabel,
  caregiverQuickActions,
} from './caregiver.js';

type OwnCase = {
  id: number; caseNumber: string; animalName: string | null;
  stationName: string; phaseLabel: string | null;
  placeName: string | null; placeCapacity: number | null;
  placeOccupied: number | null; openAlertCount?: number;
  hasActiveMedicationOrder?: boolean;
};
type OwnTask = {
  type: string; caseId: number; dueAt: string; overdue?: boolean;
  medication?: { name: string }; event: unknown;
};
export type CaregiverAction = 'weight' | 'feeding' | 'observation'
  | 'medication' | 'contact' | 'decline' | 'open';
const ACTION_ICONS: Record<string, IconName> = {
  weight: 'weight', feeding: 'feeding', observation: 'observation',
  medication: 'medication', contact: 'warning',
};

/**
 * Rollen-Startansichten (#168): Stationsrunde (Innen) und Meine
 * Pflegefälle (Außen) auf der Übersicht. Daten kommen aus der
 * serverseitig gescopten Fallliste (assignment=mine + Phase) und
 * der Tagesliste (scope=eigene); fremde Fälle kann die API hier
 * gar nicht liefern. Schnellaktionen öffnen die bestehenden
 * Formulare in der Fallakte, nichts wird hier direkt gespeichert.
 * Foto fehlt bewusst, solange #29 (Storage) nicht geklärt ist.
 */
export default function CaregiverHome({ tenantId, roles, onOpenCase,
  buttonDisplayMode }: {
  tenantId: number;
  roles: string[];
  buttonDisplayMode?: ButtonDisplayMode;
  onOpenCase: (caseId: number, tab: string, action: CaregiverAction) => void;
}) {
  const sections = caregiverSections(roles);
  const [casesByPhase, setCasesByPhase] = useState<Record<string, OwnCase[]>>({});
  const [tasks, setTasks] = useState<OwnTask[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [attempt, setAttempt] = useState(0);
  const rolesKey = roles.join(',');

  useEffect(() => {
    // Ohne Päppler-Rolle rendert die Komponente nichts; dann auch
    // keine Anfragen auslösen (Labor bekäme sonst bei jedem
    // Übersichtsbesuch einen 403 von tasks.php, Copilot #231).
    if (sections.length === 0) { setLoading(false); return; }
    let cancelled = false;
    setLoading(true); setError('');
    const loadJson = async (url: string) => {
      const response = await fetch(url);
      const data = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(data.error || 'Die eigenen Fälle konnten nicht geladen werden.');
      return data;
    };
    Promise.all([
      // Alle Seiten laden (Copilot #231): Die API deckelt auf
      // 200 Fälle je Seite, der Keyset-Cursor führt zu den
      // übrigen eigenen Fällen statt sie still wegzulassen.
      ...sections.map(section => collectCaregiverCases(cursor => loadJson(
        `api/case-assignments.php?tenantId=${tenantId}&assignment=mine&status=aktiv`
        + `&phase=${section.phase}&limit=200`
        + (cursor ? `&cursorIntakeAt=${encodeURIComponent(cursor.cursorIntakeAt)}`
          + `&cursorCaseId=${cursor.cursorCaseId}` : '')))
        .then(cases => [section.phase, cases] as const)),
      loadJson(`api/tasks.php?tenantId=${tenantId}&scope=eigene`)
        .then(data => ['__tasks', data.tasks ?? []] as const),
    ]).then(entries => {
      if (cancelled) return;
      const byPhase: Record<string, OwnCase[]> = {};
      for (const [key, value] of entries) {
        if (key === '__tasks') setTasks(value as OwnTask[]);
        else byPhase[key] = value as OwnCase[];
      }
      setCasesByPhase(byPhase);
    }).catch(loadError => {
      if (!cancelled) {
        setError(loadError instanceof Error ? loadError.message
          : 'Die eigenen Fälle konnten nicht geladen werden.');
      }
    }).finally(() => { if (!cancelled) setLoading(false); });
    return () => { cancelled = true; };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [tenantId, rolesKey, attempt]);

  if (sections.length === 0) return null;
  const nextTasks = nextTaskByCase(tasks);
  return <>
    {sections.map(section => {
      const cases = casesByPhase[section.phase] ?? [];
      return <section key={section.key} className="card caregiver-home"
        aria-label={section.title}>
        <h2>{section.title}</h2>
        <p className="caregiver-hint">{section.hint}</p>
        {loading ? <p role="status">Ihre Fälle werden geladen …</p>
          : error ? <div role="alert"><p className="error">{error}</p>
              <button type="button" onClick={() => setAttempt(value => value + 1)}>
                Erneut laden</button></div>
          : cases.length === 0
            ? <p>Ihnen ist aktuell kein Fall in dieser Pflegeart zugeteilt.</p>
            : <ul className="caregiver-cards">{cases.map(item => {
              const next = nextTasks.get(item.id);
              return <li key={item.id} className="caregiver-card">
                <div className="caregiver-card-head">
                  <strong>{item.animalName || item.caseNumber}</strong>
                  <span>{item.caseNumber} · {item.stationName}</span>
                  <span>{item.phaseLabel ?? 'Pflege'}
                    {item.placeName ? ` · ${item.placeName}` : ''}
                    {item.placeCapacity !== null && item.placeOccupied !== null
                      ? ` · belegt ${item.placeOccupied} von ${item.placeCapacity}` : ''}
                  </span>
                  <span className="caregiver-badge">Übergabe bestätigt · Ihnen zugewiesen</span>
                  {(item.openAlertCount ?? 0) > 0 &&
                    <span className="caregiver-badge caregiver-badge-alert">
                      Auffälligkeit offen{item.openAlertCount! > 1 ? ` (${item.openAlertCount})` : ''}
                    </span>}
                </div>
                <p className="caregiver-next">
                  Nächste Aufgabe: <strong>{taskLabel(next)}</strong>
                  {next ? ` · ${formatGermanTime(next.dueAt)} Uhr` : ''}
                  {next?.overdue ? ' · überfällig' : ''}
                </p>
                <div className="caregiver-actions">
                  {caregiverQuickActions(item).map(action =>
                    <IconButton key={action.key}
                      icon={ACTION_ICONS[action.key] ?? 'open'}
                      label={`${action.label} für ${item.caseNumber}`}
                      visibleLabel={action.label} mode={buttonDisplayMode}
                      onClick={() => onOpenCase(item.id, action.tab,
                        action.key as CaregiverAction)} />)}
                  <IconButton icon="open" className="ghost"
                    label={`Fallakte ${item.caseNumber} öffnen`}
                    visibleLabel="Fallakte öffnen" mode={buttonDisplayMode}
                    onClick={() => onOpenCase(item.id, 'uebersicht', 'open')} />
                  <IconButton icon="void" className="ghost caregiver-decline"
                    label={`Zuweisung von ${item.caseNumber} ablehnen`}
                    visibleLabel="Ablehnung melden" mode={buttonDisplayMode}
                    onClick={() => onOpenCase(item.id, 'stammdaten', 'decline')} />
                </div>
              </li>;
            })}</ul>}
        <p className="caregiver-hint">Fotos und Dokumente im Anhänge-Tab der Fallakte hochladen.</p>
      </section>;
    })}
  </>;
}
