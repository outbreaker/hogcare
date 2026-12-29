export type ShiftParticipant = { membershipId: number };
export type ShiftSlotLike = {
  id: number; stationId: number; date: string; label: string;
  startsAt: string; endsAt: string; free: number;
  isActive: boolean; stationActive: boolean; isPast: boolean;
  participants: ShiftParticipant[];
};
export type ShiftInterval = { start: number; end: number };
export type ShiftConflict = {
  type: 'person' | 'duplicate'; date: string; slotId: number;
  slotDate: string; label: string;
};
export type ShiftDayLayout<T extends ShiftSlotLike> = {
  slot: T; topMin: number; endMin: number; overnight: boolean;
  column: number; columns: number;
};
export function isValidShiftDate(value: string): boolean;
export function addDays(value: string, days: number): string;
export function mondayOf(value: string): string;
export function weekDays(monday: string): string[];
export function minutesOf(time: string): number | null;
export function slotInterval(date: string, startsAt: string, endsAt: string): ShiftInterval | null;
export function absMinutes(date: string, time: string): number | null;
export function intervalsOverlap(a: ShiftInterval | null, b: ShiftInterval | null): boolean;
export function isShiftGap(slot: ShiftSlotLike): boolean;
export function filterShiftSlots<T extends ShiftSlotLike>(slots: readonly T[], filters?: {
  stationId?: number | string; personId?: number | string; onlyOpen?: boolean;
}): T[];
export function findShiftConflicts(input: {
  dates: readonly string[]; startsAt: string; endsAt: string;
  stationId: number | string; label: string; personId: number | string;
  slots: readonly ShiftSlotLike[]; editingId?: number | null;
}): ShiftConflict[];
export function shiftTimeRange(slots: readonly ShiftSlotLike[]):
  { fromHour: number; toHour: number };
export function layoutShiftDay<T extends ShiftSlotLike>(slots: readonly T[]):
  ShiftDayLayout<T>[];
