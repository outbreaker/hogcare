export type CaseReturnView = 'faelle' | 'tagesliste' | 'uebersicht';
export type CaseTarget = { tenantId: number; caseId: number; returnTo: CaseReturnView };
export const CASE_RETURN_VIEWS: CaseReturnView[];
export function caseReturnLabel(returnTo: CaseReturnView): string;
export function caseListNeighbors<T extends { id: number }>(
  cases: readonly T[], caseId: number, returnTo?: CaseReturnView,
): { index: number; previous: T | null; next: T | null };
export function parseCaseHistoryState(state: unknown): CaseTarget | null;
export function caseHistoryState(tenantId: number, caseId: number, returnTo: CaseReturnView):
  { hogcareCase: CaseTarget };
export function isCurrentCaseHistoryEntry(state: unknown, target: CaseTarget | null): boolean;
export function resolveCasePopState(
  state: unknown, currentTarget: CaseTarget | null, currentTenantId: number | null):
  { action: 'open'; target: CaseTarget }
  | { action: 'close'; returnTo: CaseReturnView }
  | { action: 'none' };
export const SCROLL_RESTORE_TIMEOUT_MS: number;
export function scrollRestoreStep(input: {
  savedY: number; documentHeight: number; viewportHeight: number; elapsedMs: number;
}): 'scroll' | 'wait' | 'give-up';
export function scrollToSaveOnPopOpen(
  currentTarget: CaseTarget | null, target: CaseTarget, scrollY: number):
  { view: CaseReturnView; y: number } | null;
export type IntakeReturnView = 'faelle' | 'uebersicht';
export type IntakeTarget = { tenantId: number; returnTo: IntakeReturnView };
export const INTAKE_RETURN_VIEWS: IntakeReturnView[];
export function intakeReturnLabel(returnTo: IntakeReturnView): string;
export function parseIntakeHistoryState(state: unknown): IntakeTarget | null;
export function intakeHistoryState(tenantId: number, returnTo: IntakeReturnView):
  { hogcareIntake: IntakeTarget };
export function isCurrentIntakeHistoryEntry(state: unknown, target: IntakeTarget | null): boolean;
export function resolveIntakePopState(
  state: unknown, currentTarget: IntakeTarget | null, currentTenantId: number | null):
  { action: 'open'; target: IntakeTarget }
  | { action: 'close'; returnTo: IntakeReturnView }
  | { action: 'none' };
