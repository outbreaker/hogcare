export type CaregiverSection = { key: string; phase: string; title: string; hint: string };
export function caregiverSections(roles?: string[]): CaregiverSection[];
export function nextTaskByCase<T extends { caseId: number; dueAt: string; event: unknown }>(tasks?: T[]): Map<number, T>;
export function taskLabel(task: { type: string; medication?: { name: string } } | null | undefined): string;
export type CaregiverCaseCursor = { cursorIntakeAt: string; cursorCaseId: number };
export function collectCaregiverCases<T extends { id: number }>(
  loadPage: (cursor: CaregiverCaseCursor | null) =>
    Promise<{ cases?: T[]; nextCursor?: CaregiverCaseCursor | null }>,
): Promise<T[]>;
export const CAREGIVER_QUICK_ACTIONS: { key: string; label: string; tab: string }[];
export function caregiverQuickActions<T extends { hasActiveMedicationOrder?: boolean }>(
  item: T): { key: string; label: string; tab: string }[];
