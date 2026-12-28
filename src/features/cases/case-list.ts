// Falllisten-Filter (Issue #23): reine Helfer, damit Parameterbau,
// Seiten-Merge und Filterzustand ohne DOM testbar sind. Die
// eigentliche Filterung macht immer das Backend; hier wird nur die
// Anfrage zusammengestellt.

export type CasePhaseFilter = '' | 'station' | 'innen' | 'aussen'
  | 'winterschlaf' | 'tierarzt' | 'unassigned';

export type CaseListFilters = {
  search: string;
  status: '' | 'aktiv' | 'abgeschlossen';
  stationId: string;
  assignment: '' | 'mine' | 'unassigned' | 'assigned';
  phase: CasePhaseFilter;
};

// Rollen-Default Ort/Phase (Issue #161): Stationsleitung und
// Stationspersonal starten mit den Stations-Igeln, alle anderen
// (Admin, Päppler, Tierarzt) mit „Alle Orte“. Mehrfachrollen als
// Union: enthält sie Leitung/Personal, gilt der Stations-Default.
export function defaultCasePhaseFilter(roles: string[]): CasePhaseFilter {
  return roles.includes('stationsleitung') || roles.includes('stationspersonal')
    ? 'station' : '';
}

export function defaultCaseListFilters(roles: string[]): CaseListFilters {
  return {
    search: '', status: '', stationId: '', assignment: '',
    phase: defaultCasePhaseFilter(roles),
  };
}

// Sichtbare Kennzeichnung des Stations-Defaults (#161): nur bei
// unberührtem Rollen-Default „Station“. Jede manuelle Änderung des
// Ort/Phase-Filters löscht den Marker dauerhaft, auch wenn danach
// wieder „Station“ gewählt wird; erst „Filter zurücksetzen“ stellt
// den unberührten Default wieder her.
export function isStationDefaultActive(
  filters: CaseListFilters, roles: string[], phaseDefaultUntouched: boolean,
): boolean {
  return phaseDefaultUntouched
    && defaultCasePhaseFilter(roles) === 'station'
    && filters.phase === 'station';
}

export type CaseListCursor = { cursorIntakeAt: string; cursorCaseId: number };

export const CASE_LIST_PAGE_SIZE = 50;

export function buildCaseListQuery(
  tenantId: number,
  filters: CaseListFilters,
  cursor: CaseListCursor | null,
  limit: number = CASE_LIST_PAGE_SIZE,
): string {
  const params = new URLSearchParams({
    tenantId: String(tenantId),
    limit: String(Math.max(1, Math.min(200, limit))),
  });
  const search = filters.search.trim();
  if (search) params.set('search', search);
  if (filters.status) params.set('status', filters.status);
  if (filters.stationId) params.set('stationId', filters.stationId);
  if (filters.assignment) params.set('assignment', filters.assignment);
  if (filters.phase) params.set('phase', filters.phase);
  if (cursor) {
    params.set('cursorIntakeAt', cursor.cursorIntakeAt);
    params.set('cursorCaseId', String(cursor.cursorCaseId));
  }
  return `api/case-assignments.php?${params.toString()}`;
}

// Aktiv = weicht vom Rollen-Default ab (für „Filter zurücksetzen“
// und den Leerzustand); der unberührte Stations-Default selbst ist
// sichtbar als gewählter Ort/Phase erkennbar, zählt aber nicht als
// Abweichung. Wurde Ort/Phase manuell geändert und danach wieder
// „Station“ gewählt, bleibt der Default-Marker gelöscht; dann muss
// „Filter zurücksetzen“ sichtbar bleiben, damit der unberührte
// Rollen-Default in diesem Listenkontext wiederherstellbar ist
// (#161, Copilot #172).
export function hasActiveCaseFilters(
  filters: CaseListFilters, roles: string[] = [],
  phaseDefaultUntouched: boolean = true,
): boolean {
  return filters.search.trim() !== '' || filters.status !== ''
    || filters.stationId !== '' || filters.assignment !== ''
    || filters.phase !== defaultCasePhaseFilter(roles)
    || (!phaseDefaultUntouched
      && defaultCasePhaseFilter(roles) === 'station');
}

// Keyset-Seiten koennen sich bei parallelen Aenderungen ueberlappen;
// Dedupe per Fall-ID, Reihenfolge der ersten Sichtung bleibt.
export function mergeCasePages<T extends { id: number }>(existing: T[], next: T[]): T[] {
  const seen = new Set(existing.map(item => item.id));
  return [...existing, ...next.filter(item => !seen.has(item.id))];
}

// Stiller Reload nach Rueckkehr aus der Akte: alle bereits
// sichtbaren Seiten per Cursor erneut laden, auch ueber die
// API-Obergrenze von 200 Zeilen hinaus, damit keine Faelle und
// kein Listen-/Scrollkontext verloren gehen. loadPage liefert
// eine Seite; gestoppt wird bei erreichter Zielmenge oder wenn
// kein weiterer Cursor existiert (Bestand geschrumpft).
export async function reloadCaseListPages<T extends { id: number }>(
  targetCount: number,
  loadPage: (cursor: CaseListCursor | null, limit: number) =>
    Promise<{ cases: T[]; nextCursor: CaseListCursor | null }>,
): Promise<{ cases: T[]; nextCursor: CaseListCursor | null }> {
  const target = Math.max(CASE_LIST_PAGE_SIZE, targetCount);
  let collected: T[] = [];
  let cursor: CaseListCursor | null = null;
  do {
    const page = await loadPage(cursor, Math.min(200, target - collected.length));
    collected = mergeCasePages(collected, page.cases);
    cursor = page.nextCursor;
  } while (collected.length < target && cursor !== null);
  return { cases: collected, nextCursor: cursor };
}
