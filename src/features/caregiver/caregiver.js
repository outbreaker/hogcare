// Päppler-Startansichten (#168): reine Helfer ohne DOM.
export function caregiverSections(roles = []) {
  const sections = [];
  if (roles.includes('innenpaeppler')) sections.push({
    key: 'innen', phase: 'innen', title: 'Stationsrunde',
    hint: 'Nur Ihre zugeteilten Innenpflege-Fälle mit Box und nächster Aufgabe.',
  });
  if (roles.includes('aussenpaeppler')) sections.push({
    key: 'aussen', phase: 'aussen', title: 'Meine Pflegefälle',
    hint: 'Nur Ihre zugeteilten Außenpflege-Fälle. Vorgeschichte lesen, neue Einträge ergänzen – alte Einträge bleiben unverändert.',
  });
  return sections;
}
const TASK_LABELS = { medication: 'Medikation geben', feeding: 'Fütterung', weighing: 'Wiegen' };
export function nextTaskByCase(tasks = []) {
  const next = new Map();
  for (const task of tasks) {
    if (task.event) continue;
    const current = next.get(task.caseId);
    if (!current || String(task.dueAt) < String(current.dueAt)) next.set(task.caseId, task);
  }
  return next;
}
export function taskLabel(task) {
  if (!task) return 'Keine Aufgabe heute';
  const base = TASK_LABELS[task.type] ?? 'Aufgabe';
  return task.type === 'medication' && task.medication?.name
    ? `${base}: ${task.medication.name}` : base;
}
export const CAREGIVER_QUICK_ACTIONS = [
  { key: 'weight', label: 'Gewicht', tab: 'pflege' },
  { key: 'feeding', label: 'Fütterung', tab: 'pflege' },
  { key: 'observation', label: 'Beobachtung', tab: 'pflege' },
  { key: 'medication', label: 'Gabe dokumentieren', tab: 'medikation' },
  { key: 'contact', label: 'Station kontaktieren', tab: 'uebersicht' },
];
