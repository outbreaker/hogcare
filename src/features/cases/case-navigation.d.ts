export type CaseReturnView = 'faelle' | 'tagesliste' | 'uebersicht';
export type CaseTarget = { tenantId: number; caseId: number; returnTo: CaseReturnView };
export const CASE_RETURN_VIEWS: CaseReturnView[];
export const HISTORY_OPEN_EVENT: string;
export const ALERT_REPORT_OPEN_EVENT: string;
export const MEDICATION_EVENT_OPEN_EVENT: string;
export const ASSIGNMENT_DECLINE_OPEN_EVENT: string;
export const CASE_CLOSE_OPEN_EVENT: string;
export const CASE_REOPEN_OPEN_EVENT: string;
export const HISTORY_PERIOD_EVENT: string;
export const CASE_LABEL_OPEN_EVENT: string;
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
export type CaseTabKey = 'uebersicht' | 'pflege' | 'aufgaben' | 'stammdaten' | 'medikation' | 'behandlung' | 'anhaenge';
export const CASE_TABS: { key: CaseTabKey; label: string }[];
export const CASE_TAB_KEYS: CaseTabKey[];
export const DEFAULT_CASE_TAB: CaseTabKey;
export function parseCaseTab(hash: string | null | undefined): CaseTabKey;
export function caseTabHash(hash: string | null | undefined, tab: string): string;
export function caseHash(tenantId: number, caseId: number, tab: string): string;
export function caseTabHashSuffix(hash: string | null | undefined): string;
export function deepLinkCaseTabHashSuffix(
  hash: string | null | undefined, tenantId: number, caseId: number): string;
export function nextCaseTabKey(current: string, key: string, keys?: readonly CaseTabKey[]): CaseTabKey | null;
