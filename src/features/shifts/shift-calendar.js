// Reine Kalender-Logik des Schicht-Wochenkalenders (Issue #178):
// Wochenrechnung (Mo-So), Zeitintervalle inkl. Uebernacht, Filter,
// Konflikt-/Doppelbelegungs-Pruefung und Block-Layout. Ohne DOM und
// ohne Zeitzonen-Umrechnung: Daten sind Berliner Kalendertage
// (JJJJ-MM-TT), Zeiten Berliner Wandzeiten (HH:MM). Anzeige-Formate
// laufen zentral ueber src/date-time.ts (de-DE, Europe/Berlin).

const DAY_MS = 86400000;

function parseDate(value) {
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(value ?? ''));
  if (!match) return null;
  const time = Date.UTC(Number(match[1]), Number(match[2]) - 1, Number(match[3]));
  const date = new Date(time);
  // Ungueltige Komponenten (2026-02-31) normalisiert Date.UTC still.
  if (date.getUTCFullYear() !== Number(match[1])
    || date.getUTCMonth() !== Number(match[2]) - 1
    || date.getUTCDate() !== Number(match[3])) return null;
  return time;
}

function formatDate(time) {
  const date = new Date(time);
  const pad = (part) => String(part).padStart(2, '0');
  return `${date.getUTCFullYear()}-${pad(date.getUTCMonth() + 1)}-${pad(date.getUTCDate())}`;
}

export function isValidShiftDate(value) {
  return parseDate(value) !== null;
}

export function addDays(value, days) {
  const time = parseDate(value);
  return time === null ? value : formatDate(time + days * DAY_MS);
}

/** Montag der Woche, in der das Datum liegt (Woche Mo-So). */
export function mondayOf(value) {
  const time = parseDate(value);
  if (time === null) return value;
  const weekday = new Date(time).getUTCDay(); // 0 = Sonntag
  return formatDate(time - ((weekday + 6) % 7) * DAY_MS);
}

/** Die sieben Kalendertage ab Montag als JJJJ-MM-TT. */
export function weekDays(monday) {
  return Array.from({ length: 7 }, (_, index) => addDays(monday, index));
}

/** Minuten seit Mitternacht fuer HH:MM, sonst null. */
export function minutesOf(time) {
  const match = /^([01]\d|2[0-3]):([0-5]\d)$/.exec(String(time ?? ''));
  return match ? Number(match[1]) * 60 + Number(match[2]) : null;
}

/**
 * Absolutes Intervall in Minuten (Tag * 1440 + Wandzeit), damit
 * Uebernacht-Schichten (Ende <= Beginn endet am Folgetag, wie im
 * Backend) und Vergleiche ueber Tagesgrenzen stimmen. Beginn = Ende
 * ist ungueltig und liefert null.
 */
export function slotInterval(date, startsAt, endsAt) {
  const day = parseDate(date);
  const start = minutesOf(startsAt);
  const end = minutesOf(endsAt);
  if (day === null || start === null || end === null || start === end) return null;
  const base = (day / DAY_MS) * 1440;
  return { start: base + start, end: base + end + (end < start ? 1440 : 0) };
}

export function absMinutes(date, time) {
  const day = parseDate(date);
  const minutes = minutesOf(time);
  return day === null || minutes === null ? null : (day / DAY_MS) * 1440 + minutes;
}

export function intervalsOverlap(a, b) {
  return a !== null && b !== null && a.start < b.end && b.start < a.end;
}

/** Luecke: aktive, nicht beendete Schicht mit freien Plaetzen. */
export function isShiftGap(slot) {
  return Boolean(slot?.isActive && slot?.stationActive && !slot?.isPast && slot.free > 0);
}

/**
 * Eintraege eines Kalendertags: Schichten, die an diesem Tag
 * beginnen, plus die Fortsetzung einer Uebernacht-Schicht vom
 * Vortag (00:00 bis Ende). Ohne Fortsetzung wuerde eine
 * Nachtschicht am Folgetag unsichtbar, obwohl sie dort laeuft.
 */
export function shiftDayEntries(slots, date) {
  const entries = [];
  for (const slot of slots ?? []) {
    const start = minutesOf(slot.startsAt);
    const end = minutesOf(slot.endsAt);
    if (start === null || end === null || start === end) continue;
    if (slot.date === date) {
      entries.push({
        slot, continuation: false, topMin: start,
        endMin: end < start ? 1440 : end, overnight: end < start,
      });
    } else if (end > 0 && end < start && addDays(slot.date, 1) === date) {
      entries.push({
        slot, continuation: true, topMin: 0, endMin: end, overnight: false,
      });
    }
  }
  return entries;
}

/**
 * Luecken-Badge eines Tages aus den gefilterten Eintraegen: freie
 * Plaetze zaehlen nur fuer sichtbare (gefilterte) Schichten. Ein
 * Tag ohne aktive Schicht ist eine Luecke, ausser ein Personen-
 * Filter blendet sie nur aus oder "nur offene" blendet volle
 * Schichten aus - dann ist Abwesenheit keine Luecke.
 */
export function shiftGapBadge(allEntries, filteredEntries, filters = {}) {
  const gapEntries = (filteredEntries ?? []).filter((entry) => isShiftGap(entry.slot));
  if (gapEntries.length > 0) {
    return { type: 'free', free: gapEntries.reduce((sum, entry) => sum + entry.slot.free, 0) };
  }
  const hasActive = (entries) => (entries ?? []).some(
    (entry) => entry.slot.isActive && entry.slot.stationActive);
  if (hasActive(filteredEntries)) return { type: 'none', free: 0 };
  // Jede sichtbare Schicht (auch deaktiviert oder an deaktivierter
  // Station) ist vorhanden, aber keine offene Luecke - unabhaengig
  // davon, ob ein Filter aktiv ist.
  if ((filteredEntries ?? []).length > 0) {
    return { type: 'none', free: 0 };
  }
  if (filters.personId) return { type: 'none', free: 0 };
  if (filters.onlyOpen && hasActive(allEntries)) return { type: 'none', free: 0 };
  return { type: 'empty', free: 0 };
}

export function filterShiftSlots(slots, { stationId = '', personId = '', onlyOpen = false } = {}) {
  return (slots ?? []).filter((slot) => {
    if (stationId !== '' && slot.stationId !== Number(stationId)) return false;
    if (personId !== ''
      && !(slot.participants ?? []).some((person) => person.membershipId === Number(personId))) {
      return false;
    }
    if (onlyOpen && !isShiftGap(slot)) return false;
    return true;
  });
}

/**
 * Sichtbare Konflikte fuer das Anlegen/Bearbeiten: Doppelbelegung der
 * gewaehlten Person (ueberschneidende aktive Schicht, auch
 * Uebernacht vom Vortag) und doppelte Schicht (gleiche Station,
 * gleicher Tag/Zeitraum, gleiche Bezeichnung). Die bearbeitete
 * Schicht selbst zaehlt nicht als Konflikt. Rueckgabe strukturiert,
 * Texte baut die UI mit de-DE-Formaten.
 */
// Hinweis Mehrtages-Auswahl: Alle gewaehlten Tage teilen dieselbe
// Start-/Endzeit und ein Intervall ist kuerzer als 24 Stunden,
// daher koennen sich die gewaehlten Intervalle untereinander nie
// ueberschneiden (Uebernacht Mo 22-06 endet vor Di 22 Uhr).
export function findShiftConflicts({
  dates, startsAt, endsAt, stationId, label, personId, slots, editingId = null,
}) {
  const conflicts = [];
  const wantedLabel = String(label ?? '').trim().replace(/\s+/g, ' ').toLowerCase();
  for (const date of dates ?? []) {
    const interval = slotInterval(date, startsAt, endsAt);
    if (!interval) continue;
    for (const slot of slots ?? []) {
      if (!slot.isActive || slot.id === editingId) continue;
      const other = slotInterval(slot.date, slot.startsAt, slot.endsAt);
      if (!intervalsOverlap(interval, other)) continue;
      if (personId !== '' && personId !== null && personId !== undefined
        && (slot.participants ?? []).some((person) => person.membershipId === Number(personId))) {
        conflicts.push({ type: 'person', date, slotId: slot.id, slotDate: slot.date, label: slot.label });
      }
      if (slot.date === date && slot.stationId === Number(stationId)
        && slot.startsAt === startsAt && slot.endsAt === endsAt
        && wantedLabel !== ''
        && String(slot.label ?? '').trim().replace(/\s+/g, ' ').toLowerCase() === wantedLabel) {
        conflicts.push({ type: 'duplicate', date, slotId: slot.id, slotDate: slot.date, label: slot.label });
      }
    }
  }
  return conflicts;
}

/**
 * Sichtbarer Zeitachsen-Ausschnitt (Stunden) fuer die gezeigten
 * Schichten: mindestens 07-19 Uhr, erweitert um fruehere/spaetere
 * Schichten, Uebernacht bis 24 Uhr und Fortsetzungen ab 00:00 Uhr,
 * wenn die sichtbaren Tage angegeben sind.
 */
export function shiftTimeRange(slots, dates = null) {
  let fromHour = 7;
  let toHour = 19;
  if (dates) {
    for (const date of dates) {
      for (const entry of shiftDayEntries(slots, date)) {
        fromHour = Math.min(fromHour, Math.floor(entry.topMin / 60));
        toHour = Math.max(toHour, Math.ceil(entry.endMin / 60));
      }
    }
  } else {
    for (const slot of slots ?? []) {
      const start = minutesOf(slot.startsAt);
      const end = minutesOf(slot.endsAt);
      if (start === null || end === null) continue;
      fromHour = Math.min(fromHour, Math.floor(start / 60));
      toHour = Math.max(toHour, end <= start ? 24 : Math.ceil(end / 60));
    }
  }
  return { fromHour: Math.max(0, fromHour), toHour: Math.min(24, Math.max(toHour, fromHour + 1)) };
}

/**
 * Block-Layout der Eintraege eines Tages: ueberschneidende
 * Schichten stehen in Spalten nebeneinander statt uebereinander.
 * topMin/endMin sind Minuten ab Mitternacht des gezeigten Tags,
 * endMin bei Uebernacht auf 1440 gedeckelt (die Fortsetzung steht
 * als eigener Eintrag am Folgetag).
 */
export function layoutShiftEntries(entries) {
  const items = [...(entries ?? [])]
    .map((entry) => ({ ...entry, column: 0, columns: 1 }))
    .sort((a, b) => a.topMin - b.topMin || a.endMin - b.endMin || a.slot.id - b.slot.id);
  let cluster = [];
  let clusterEnd = -1;
  const finishCluster = () => {
    const columns = cluster.reduce((max, item) => Math.max(max, item.column + 1), 1);
    for (const item of cluster) item.columns = columns;
    cluster = [];
    clusterEnd = -1;
  };
  for (const item of items) {
    if (cluster.length && item.topMin >= clusterEnd) finishCluster();
    const used = new Set(cluster
      .filter((other) => other.endMin > item.topMin)
      .map((other) => other.column));
    let column = 0;
    while (used.has(column)) column += 1;
    item.column = column;
    cluster.push(item);
    clusterEnd = Math.max(clusterEnd, item.endMin);
  }
  finishCluster();
  return items;
}

export function layoutShiftDay(slots, date = null) {
  if (date) return layoutShiftEntries(shiftDayEntries(slots, date));
  const entries = [...(slots ?? [])].map((slot) => {
    const start = minutesOf(slot.startsAt) ?? 0;
    const end = minutesOf(slot.endsAt) ?? start;
    return {
      slot, continuation: false, topMin: start,
      endMin: end <= start ? 1440 : end, overnight: end < start,
    };
  });
  return layoutShiftEntries(entries);
}
