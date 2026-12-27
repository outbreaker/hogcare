// Falllisten-Filter (Issue #23): reine Helfer, damit Parameterbau,
// Seiten-Merge und Filterzustand ohne DOM testbar sind. Die
// eigentliche Filterung macht immer das Backend; hier wird nur die
// Anfrage zusammengestellt.

export type CaseListFilters = {
  search: string;
  status: '' | 'aktiv' | 'abgeschlossen';
  stationId: string;
  assignment: '' | 'mine' | 'unassigned' | 'assigned';
};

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
  if (cursor) {
    params.set('cursorIntakeAt', cursor.cursorIntakeAt);
    params.set('cursorCaseId', String(cursor.cursorCaseId));
  }
  return `api/case-assignments.php?${params.toString()}`;
}

export function hasActiveCaseFilters(filters: CaseListFilters): boolean {
  return filters.search.trim() !== '' || filters.status !== ''
    || filters.stationId !== '' || filters.assignment !== '';
}

// Keyset-Seiten koennen sich bei parallelen Aenderungen ueberlappen;
// Dedupe per Fall-ID, Reihenfolge der ersten Sichtung bleibt.
export function mergeCasePages<T extends { id: number }>(existing: T[], next: T[]): T[] {
  const seen = new Set(existing.map(item => item.id));
  return [...existing, ...next.filter(item => !seen.has(item.id))];
}
