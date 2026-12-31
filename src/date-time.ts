// Zentrale Datums-/Zeit-Formatierung (Issue #109): Alle sichtbaren
// Formate laufen über diese Datei, damit Locale und Zeitzone nicht je
// Feature auseinanderlaufen. Anzeige immer de-DE in Europe/Berlin.
//
// Semantik der API-Werte:
// - Naive Wandzeiten ("2026-12-27 14:30:00" oder mit "T", ohne Offset)
//   sind Europe/Berlin-Wandzeiten und werden exakt so angezeigt, ohne
//   Umrechnung über die Geräte-Zeitzone.
// - Werte mit Offset/Z sind Zeitpunkte und werden in Europe/Berlin
//   dargestellt.
// - Reine Daten ("2026-12-27") bleiben dieser Kalendertag.
// Ungültige Werte werden unverändert zurückgegeben (bzw. der Fallback),
// nie als erfundenes Datum.
//
// Native <input type="date|time|datetime-local"> rendert der Browser
// in seiner eigenen UI-Locale; das lässt sich per HTML nicht erzwingen.
// Die Felder tragen deshalb lang="de-DE" und deutschen Format-Hinweis
// Format-Hinweis (TT.MM.JJJJ bzw. HH:MM), die sichtbare Reihenfolge im
// Feld bleibt aber Browser-Locale.

export const GERMAN_LOCALE = 'de-DE';
export const BERLIN_TIME_ZONE = 'Europe/Berlin';

// Bruchteile von Sekunden (z. B. MySQL-TIMESTAMP "14:30:00.123456")
// gehoeren zur naiven Wandzeit und duerfen nicht in den lokalen
// Date-Parser fallen.
const NAIVE = /^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2})(?:[.,]\d{1,6})?)?)?$/;

// Zeitpunkt mit Offset/Z. Auch hier validieren: new Date() normalisiert
// ungültige Komponenten still (2026-02-31T…Z wird zum 03.03.).
const WITH_OFFSET = /^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2})(?:[.,]\d{1,9})?)?\s*(Z|[+-]\d{2}(?::?\d{2})?)$/i;

type Parsed = { date: Date; naive: boolean } | null;

// Ungültige Komponenten (2026-02-31, 24:00) normalisiert Date.UTC still;
// dann lieber kein Datum als ein erfundenes.
function componentsValid(parts: (string | undefined)[]): boolean {
  const [year, month, day, hour, minute, second] = parts.map(
    part => Number(part ?? 0),
  );
  const date = new Date(Date.UTC(year, month - 1, day, hour, minute, second));
  return date.getUTCFullYear() === year
    && date.getUTCMonth() === month - 1
    && date.getUTCDate() === day
    && date.getUTCHours() === hour
    && date.getUTCMinutes() === minute
    && date.getUTCSeconds() === second;
}

function offsetValid(offset: string): boolean {
  if (/^z$/i.test(offset)) return true;
  const digits = offset.slice(1).replace(':', '');
  const hours = Number(digits.slice(0, 2));
  const minutes = Number(digits.slice(2, 4) || 0);
  return hours <= 14 && minutes <= 59 && !(hours === 14 && minutes > 0);
}

function parseValue(value: string): Parsed {
  const trimmed = value.trim();
  const naive = NAIVE.exec(trimmed);
  if (naive) {
    if (!componentsValid(naive.slice(1, 7))) return null;
    return {
      date: new Date(Date.UTC(
        Number(naive[1]), Number(naive[2]) - 1, Number(naive[3]),
        Number(naive[4] ?? 0), Number(naive[5] ?? 0), Number(naive[6] ?? 0),
      )),
      naive: true,
    };
  }
  const withOffset = WITH_OFFSET.exec(trimmed);
  if (withOffset) {
    if (!componentsValid(withOffset.slice(1, 7))) return null;
    if (!offsetValid(withOffset[7])) return null;
    const date = new Date(trimmed.replace(',', '.'));
    return Number.isNaN(date.getTime()) ? null : { date, naive: false };
  }
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? null : { date, naive: false };
}

function format(
  value: string | Date,
  options: Intl.DateTimeFormatOptions,
  fallback: string,
): string {
  if (value instanceof Date) {
    return Number.isNaN(value.getTime()) ? fallback
      : new Intl.DateTimeFormat(GERMAN_LOCALE, {
        ...options, timeZone: BERLIN_TIME_ZONE,
      }).format(value);
  }
  const parsed = parseValue(value);
  if (!parsed) return fallback;
  // Naive Wandzeit exakt erhalten (intern als UTC formatieren), aber
  // nie ein UTC-Kuerzel anzeigen: der Wert ist keine UTC-Zeit, und ein
  // MEZ/MESZ-Kuerzel waere ohne Offset-Angabe geraten. Zeitpunkte mit
  // Offset/Z werden in Berlin dargestellt, inkl. Kuerzel.
  const { timeZoneName, ...withoutTimeZoneName } = options;
  return new Intl.DateTimeFormat(GERMAN_LOCALE, {
    ...(parsed.naive ? withoutTimeZoneName : options),
    timeZone: parsed.naive ? 'UTC' : BERLIN_TIME_ZONE,
  }).format(parsed.date);
}

/** TT.MM.JJJJ, z. B. 27.12.2026. */
export function formatGermanDate(
  value: string | Date | null | undefined,
  fallback = '',
): string {
  if (value === null || value === undefined || value === '') return fallback;
  return format(value, { day: '2-digit', month: '2-digit', year: 'numeric' }, fallback);
}

/** TT.MM.JJJJ, HH:MM (optional mit „Uhr“ bzw. Zeitzonen-Kürzel). */
export function formatGermanDateTime(
  value: string | Date | null | undefined,
  options: { fallback?: string; withUhr?: boolean; timeZoneName?: boolean } = {},
): string {
  const fallback = options.fallback ?? '';
  if (value === null || value === undefined || value === '') return fallback;
  const text = format(value, {
    day: '2-digit', month: '2-digit', year: 'numeric',
    hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
    ...(options.timeZoneName ? { timeZoneName: 'short' as const } : {}),
  }, fallback);
  return options.withUhr && text !== fallback ? `${text} Uhr` : text;
}

/** Mittleres deutsches Datum mit Uhrzeit, z. B. 27.12.2026, 14:30. */
export function formatGermanDateTimeMedium(
  value: string | Date | null | undefined,
  fallback = '',
): string {
  if (value === null || value === undefined || value === '') return fallback;
  return format(value, { dateStyle: 'medium', timeStyle: 'short' }, fallback);
}

/** HH:MM in Europe/Berlin (optional mit MEZ/MESZ-Kürzel). */
export function formatGermanTime(
  value: string | Date | null | undefined,
  options: { fallback?: string; timeZoneName?: boolean } = {},
): string {
  const fallback = options.fallback ?? '';
  if (value === null || value === undefined || value === '') return fallback;
  // Reine Uhrzeit (HH:MM[:SS], z. B. Schichtzeiten) zentral statt
  // per slice(0, 5) in Features; ohne Datum kein Zeitzonen-Kuerzel.
  if (typeof value === 'string') {
    const clock = /^(\d{2}):(\d{2})(?::(\d{2})(?:[.,]\d{1,6})?)?$/.exec(value.trim());
    if (clock) {
      return Number(clock[1]) <= 23 && Number(clock[2]) <= 59
        && Number(clock[3] ?? 0) <= 59 ? `${clock[1]}:${clock[2]}` : fallback;
    }
  }
  return format(value, {
    hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
    ...(options.timeZoneName ? { timeZoneName: 'short' as const } : {}),
  }, fallback);
}

/** „Dezember 2026“ aus JJJJ-MM; ungültig bleibt der Rohwert. */
export function formatGermanMonth(value: string): string {
  const match = /^(\d{4})-(\d{2})$/.exec(value);
  if (!match || Number(match[2]) < 1 || Number(match[2]) > 12) return value;
  return new Intl.DateTimeFormat(GERMAN_LOCALE, {
    month: 'long', year: 'numeric', timeZone: 'UTC',
  }).format(new Date(Date.UTC(Number(match[1]), Number(match[2]) - 1, 1)));
}

/** „Sonntag, 27. Dezember 2026“ aus JJJJ-MM-TT; ungültig bleibt Rohwert. */
export function formatGermanWeekdayDate(value: string): string {
  const parsed = parseValue(value);
  if (!parsed) return value;
  return new Intl.DateTimeFormat(GERMAN_LOCALE, {
    weekday: 'long', day: '2-digit', month: 'long', year: 'numeric',
    timeZone: parsed.naive ? 'UTC' : BERLIN_TIME_ZONE,
  }).format(parsed.date);
}

/** „Mo“ aus JJJJ-MM-TT (Wochenkalender); ungültig bleibt Rohwert. */
export function formatGermanWeekdayShort(value: string): string {
  const parsed = parseValue(value);
  if (!parsed) return value;
  return new Intl.DateTimeFormat(GERMAN_LOCALE, {
    weekday: 'short', timeZone: parsed.naive ? 'UTC' : BERLIN_TIME_ZONE,
  }).format(parsed.date);
}

/** „29.12.“ aus JJJJ-MM-TT (Kalenderkopf); ungültig bleibt Rohwert. */
export function formatGermanDayMonth(value: string): string {
  const parsed = parseValue(value);
  if (!parsed) return value;
  return new Intl.DateTimeFormat(GERMAN_LOCALE, {
    day: '2-digit', month: '2-digit',
    timeZone: parsed.naive ? 'UTC' : BERLIN_TIME_ZONE,
  }).format(parsed.date);
}

function berlinParts(date: Date): Record<string, string> {
  const parts = new Intl.DateTimeFormat(GERMAN_LOCALE, {
    timeZone: BERLIN_TIME_ZONE, year: 'numeric', month: '2-digit',
    day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
  }).formatToParts(date);
  return Object.fromEntries(parts.map(part => [part.type, part.value]));
}

/** Heutiges Datum als JJJJ-MM-TT in Europe/Berlin (API-/Input-Wert). */
export function berlinTodayInput(now = new Date()): string {
  const p = berlinParts(now);
  return `${p.year}-${p.month}-${p.day}`;
}

/**
 * Kalendertag (JJJJ-MM-TT) eines API-Werts in Europe/Berlin.
 * Zeitpunkte mit Z/Offset werden umgerechnet (23:30 UTC ist in
 * Berlin schon der Folgetag), naive Wandzeiten bleiben ihr Tag.
 * Ungültig ergibt null statt eines erfundenen Datums.
 */
export function berlinDateInput(value: string): string | null {
  const parsed = parseValue(value);
  if (!parsed) return null;
  if (parsed.naive) return parsed.date.toISOString().slice(0, 10);
  const p = berlinParts(parsed.date);
  return `${p.year}-${p.month}-${p.day}`;
}

/** Zeitpunkt als JJJJ-MM-TTTHH:MM in Europe/Berlin (Input-Wert). */
export function berlinDateTimeInput(date = new Date()): string {
  const p = berlinParts(date);
  return `${p.year}-${p.month}-${p.day}T${p.hour}:${p.minute}`;
}

/** Deutsche Zahl, z. B. 1.234 bzw. 12,5. */
export function formatGermanNumber(
  value: number,
  options: Intl.NumberFormatOptions = {},
): string {
  return new Intl.NumberFormat(GERMAN_LOCALE, options).format(value);
}

/**
 * Deutsche Zahl aus einem API-Wert mit Dezimalpunkt, z. B.
 * gespeicherte Dosierung "1.25" als "1,25". Nicht numerische
 * Werte unverändert zurückgeben.
 */
export function formatGermanNumberString(value: string): string {
  const number = Number(value);
  return Number.isFinite(number)
    ? formatGermanNumber(number, { maximumFractionDigits: 6 }) : value;
}

/** Deutscher Prozentwert aus 0..1, z. B. 62,5 %. */
export function formatGermanPercent(value: number): string {
  return formatGermanNumber(value, {
    style: 'percent', minimumFractionDigits: 0, maximumFractionDigits: 1,
  });
}
