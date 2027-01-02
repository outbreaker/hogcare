// Päppler-Startansichten (#168): reine Helfer ohne DOM.
export function caregiverSections(roles = []) {
  const sections = [];
  if (roles.includes('innenpaeppler')) sections.push({
    key: 'innen', phase: 'innen', title: 'Stationsrunde',
    hint: 'Nur Ihre zugeteilten Innenpflege-Fälle mit Box und nächster Aufgabe.',
  });
  if (roles.includes('aussenpaeppler')) sections.push({
    key: 'aussen', phase: 'aussen', title: 'Meine Pflegefälle',
    hint: 'Nur Ihre zugeteilten Außenpflege-Fälle. Neue Einträge ergänzen – alte Einträge bleiben unverändert.',
  });
  return sections;
}
const TASK_LABELS = { medication: 'Medikation geben', feeding: 'Fütterung', weighing: 'Wiegen', cleaning: 'Säubern', sample: 'Probe', warning: 'Warnung', appointment: 'Termin' };
export function nextTaskByCase(tasks = []) {
  const next = new Map();
  for (const task of tasks) {
    // Nur abhakbare Pflegeaufgaben sind die naechste Aufgabe;
    // Probe-/Warnungs-/Termin-Karten sind Hinweise ohne Abhaken
    // und wuerden sonst eine faellige Medikation verdraengen.
    if (task.event || !['medication', 'feeding', 'weighing', 'cleaning'].includes(task.type)) continue;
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
/**
 * Alle eigenen Fälle einer Pflegeart laden (Copilot #231): Die
 * Fallliste deckelt eine Seite auf 200 Zeilen und liefert einen
 * Keyset-Cursor (nextCursor); ohne Nachladen verschwänden Fälle
 * ab 201 still aus Stationsrunde/Meine Pflegefälle. loadPage
 * liefert eine Seite zum Cursor (null = erste Seite); gestoppt
 * wird erst ohne weiteren Cursor. Überlappende Seiten werden per
 * Fall-ID dedupliziert, ein nicht fortschreitender Cursor ist
 * ein Fehler statt einer Endlosschleife.
 */
export async function collectCaregiverCases(loadPage) {
  const cases = [];
  const seenIds = new Set();
  const seenCursors = new Set();
  let cursor = null;
  do {
    const page = await loadPage(cursor);
    for (const item of page?.cases ?? []) {
      if (!seenIds.has(item.id)) { seenIds.add(item.id); cases.push(item); }
    }
    cursor = page?.nextCursor ?? null;
    if (cursor) {
      const key = `${cursor.cursorIntakeAt}|${cursor.cursorCaseId}`;
      if (seenCursors.has(key)) {
        throw new Error('Die eigenen Fälle konnten nicht vollständig geladen werden.');
      }
      seenCursors.add(key);
    }
  } while (cursor);
  return cases;
}
export const CAREGIVER_QUICK_ACTIONS = [
  { key: 'weight', label: 'Gewicht', tab: 'pflege' },
  { key: 'feeding', label: 'Fütterung', tab: 'pflege' },
  { key: 'observation', label: 'Beobachtung', tab: 'pflege' },
  { key: 'medication', label: 'Gabe dokumentieren', tab: 'medikation' },
  { key: 'contact', label: 'Station kontaktieren', tab: 'uebersicht' },
];

/**
 * Schnellaktionen einer Karte (#262): „Gabe dokumentieren“ nur,
 * wenn das Backend eine offene fällige Gabe
 * und Dokumentationsrecht meldet (hasDueMedicationDose). Ohne Kennzeichen kein Button,
 * nicht nur deaktiviert; das Frontend raet nicht.
 */
export function caregiverQuickActions(item) {
  return CAREGIVER_QUICK_ACTIONS.filter(action =>
    action.key !== 'medication'
    || item?.hasDueMedicationDose === true);
}
