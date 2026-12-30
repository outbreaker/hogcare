export type ShiftParticipant = { membershipId: number; isActive?: boolean };
export type ShiftSlotLike = {
  id: number; stationId: number; date: string; label: string;
  startsAt: string; endsAt: string; free: number;
  isActive: boolean; stationActive: boolean; isPast: boolean;
  participants: ShiftParticipant[];
};
export type ShiftInterval = { start: number; end: number };
export type ShiftConflict = {
  type: 'person'; date: string; slotId: number;
  slotDate: string; label: string;
};
export type ShiftDayEntry<T extends ShiftSlotLike> = {
  slot: T; topMin: number; endMin: number; overnight: boolean;
  continuation: boolean;
};
export type ShiftDayLayout<T extends ShiftSlotLike> = ShiftDayEntry<T> & {
  column: number; columns: number;
};
// Bedarf (#211): Wochen-Template je Station/Wochentag (1 = Mo),
// Tages-Override ersetzt das Template fuer Station+Datum vollstaendig.
export type DemandTemplateLike = {
  id: number; stationId: number; stationName: string; stationActive: boolean;
  weekday: number; startsOn?: string | null; endsOn?: string | null;
  startsAt: string; endsAt: string;
  minPersons: number; maxPersons: number; notes: string | null;
};
export type DemandOverrideLike = {
  id: number; stationId: number; stationName: string; stationActive: boolean;
  date: string; startsAt: string; endsAt: string;
  minPersons: number; maxPersons: number; notes: string | null;
};
export type DemandOverrideDayLike = {
  stationId: number; stationName: string; stationActive: boolean; date: string;
};
export type DemandInput = {
  demandTemplates?: readonly DemandTemplateLike[];
  demandOverrides?: readonly DemandOverrideLike[];
  demandOverrideDays?: readonly DemandOverrideDayLike[];
};
export type EffectiveDemandWindow = {
  id: number | null; source: 'template' | 'override';
  stationId: number; stationName: string; stationActive: boolean;
  date: string; weekday: number;
  startsOn: string | null; endsOn: string | null;
  startsAt: string; endsAt: string;
  minPersons: number; maxPersons: number; notes: string | null;
  templateId: number | null; overrideId: number | null;
  startAbs: number; endAbs: number;
};
export type DemandSegment = {
  startAbs: number; endAbs: number; occupied: number;
  missing: number; over: number;
};
export type DemandCoverage = EffectiveDemandWindow & {
  segments: DemandSegment[];
  missingSegments: DemandSegment[];
  overSegments: DemandSegment[];
  hasGap: boolean; hasOver: boolean; missingMax: number;
  occupiedMin: number; occupiedMax: number;
  status: 'gap' | 'fulfilled' | 'over' | 'none';
};
export type DemandDaySummary = {
  type: 'gap' | 'over' | 'fulfilled' | 'none' | 'unset' | 'inactive';
  missing: number;
};
export type DemandWindowDaySlice = {
  segments: DemandSegment[]; missingSegments: DemandSegment[];
  overSegments: DemandSegment[]; hasGap: boolean; hasOver: boolean;
  occupiedMin: number; occupiedMax: number;
  status: 'gap' | 'fulfilled' | 'over' | 'none';
};
export function isValidShiftDate(value: string): boolean;
export function addDays(value: string, days: number): string;
export function mondayOf(value: string): string;
export function weekDays(monday: string): string[];
export function minutesOf(time: string): number | null;
export function slotInterval(date: string, startsAt: string, endsAt: string): ShiftInterval | null;
export function absMinutes(date: string, time: string): number | null;
export function berlinWallFromAbsMinutes(abs: number): { date: string; time: string };
export function intervalsOverlap(a: ShiftInterval | null, b: ShiftInterval | null): boolean;
export function effectiveDemandWindows(
  demand: DemandInput, dates: readonly string[],
  stationId?: number | string | null): EffectiveDemandWindow[];
export function demandTemplateOccurrenceRange(
  template: {
    weekday: number;
    startsOn?: string | null; endsOn?: string | null;
  }): { first: string | null; last: string | null } | null;
export function demandTemplateHasOccurrence(
  template: {
    weekday: number; startsAt: string; endsAt: string;
    startsOn?: string | null; endsOn?: string | null;
  }): boolean;
export function demandTemplateMaxSimultaneous(
  candidate: {
    weekday: number; startsAt: string; endsAt: string;
    startsOn?: string | null; endsOn?: string | null;
  },
  templates: readonly {
    weekday: number; startsAt: string; endsAt: string;
    startsOn?: string | null; endsOn?: string | null;
  }[]): number;
export function demandTemplateActiveOn(
  template: { startsOn?: string | null; endsOn?: string | null },
  date: string): boolean;
export function demandTemplateOverlap<T extends {
  weekday: number; startsAt: string; endsAt: string;
  startsOn?: string | null; endsOn?: string | null;
}>(
  candidate: {
    weekday: number; startsAt: string; endsAt: string;
    startsOn?: string | null; endsOn?: string | null;
  },
  templates: readonly T[]): T | null;
export function demandCoverage(
  windows: readonly EffectiveDemandWindow[],
  slots: readonly ShiftSlotLike[]): DemandCoverage[];
export function loadedDemandDateRange(
  weekStart: string): { min: string; max: string };
export function isLoadedDemandDate(date: string, weekStart: string): boolean;
export function demandWindowDaySlice(
  window: DemandCoverage, date: string): DemandWindowDaySlice;
export function demandWindowHasOpenDayGap(
  window: DemandCoverage, date: string,
  nowAbs?: number | null): boolean;
export function demandDaySummary(
  coverage: readonly DemandCoverage[], date: string,
  stationId?: number | string | null): DemandDaySummary;
export function filterShiftSlots<T extends ShiftSlotLike>(slots: readonly T[], filters?: {
  stationId?: number | string; personId?: number | string; onlyOpen?: boolean;
  nowAbs?: number | null;
}, coverage?: readonly DemandCoverage[] | null): T[];
export function findShiftConflicts(input: {
  dates: readonly string[]; startsAt: string; endsAt: string;
  personId: number | string;
  slots: readonly ShiftSlotLike[]; editingId?: number | null;
}): ShiftConflict[];
export function shiftDayEntries<T extends ShiftSlotLike>(
  slots: readonly T[], date: string): ShiftDayEntry<T>[];
export function shiftTimeRange(slots: readonly ShiftSlotLike[],
  dates?: readonly string[] | null): { fromHour: number; toHour: number };
export function layoutShiftEntries<T extends ShiftSlotLike>(
  entries: readonly ShiftDayEntry<T>[]): ShiftDayLayout<T>[];
export function layoutShiftDay<T extends ShiftSlotLike>(slots: readonly T[],
  date?: string | null): ShiftDayLayout<T>[];
