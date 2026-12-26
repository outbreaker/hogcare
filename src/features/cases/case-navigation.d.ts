export type CaseReturnView = 'faelle' | 'tagesliste';
export type CaseTarget = { tenantId: number; caseId: number; returnTo: CaseReturnView };
export const CASE_RETURN_VIEWS: CaseReturnView[];
export function caseReturnLabel(returnTo: CaseReturnView): string;
export function parseCaseHistoryState(state: unknown): CaseTarget | null;
export function caseHistoryState(tenantId: number, caseId: number, returnTo: CaseReturnView):
  { hogcareCase: CaseTarget };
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
