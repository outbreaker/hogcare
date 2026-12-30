// Reine Kalender-Logik des Schicht-Wochenkalenders (Issue #178):
// Wochenrechnung (Mo-So), Zeitintervalle inkl. Uebernacht, Filter,
// Bedarf (Template/Override, Deckung, Luecken nur unter Min-Bedarf),
// Konflikt-/Doppelbelegungs-Pruefung und Block-Layout. Ohne DOM:
// Daten sind Berliner Kalendertage (JJJJ-MM-TT), Zeiten Berliner
// Wandzeiten (HH:MM). Absolute Minuten sind echte Epoch-Minuten
// (Wandzeit in Europe/Berlin umgerechnet), damit Zeitumstellungs-
// tage 23/25 Stunden haben und Vergleiche mit dem Jetzt stimmen.
// Anzeige-Formate laufen zentral ueber src/date-time.ts.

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

const berlinFormat = new Intl.DateTimeFormat('de-DE', {
  timeZone: 'Europe/Berlin', year: 'numeric', month: '2-digit',
  day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
});

function berlinParts(utcMs) {
  const parts = Object.fromEntries(
    berlinFormat.formatToParts(new Date(utcMs))
      .map((part) => [part.type, part.value]));
  return {
    date: `${parts.year}-${parts.month}-${parts.day}`,
    time: `${parts.hour}:${parts.minute}`,
  };
}

/** Berlin-Offset in Minuten zum UTC-Zeitpunkt (60 oder 120). */
function berlinOffsetMinutes(utcMs) {
  const { date, time } = berlinParts(utcMs);
  const wallMs = parseDate(date) + minutesOf(time) * 60000;
  return Math.round((wallMs - utcMs) / 60000);
}

/**
 * Berliner Wandzeit als absolute Epoch-Minuten. Zeitumstellung:
 * doppelte Stunde (Herbst) zaehlt wie im Backend (PHP) als zweite
 * Stunde (Winterzeit), nicht existierende Stunde (Fruehjahr) wird
 * wie in PHP eine Stunde vorgeschoben (02:30 -> 03:30). So haben
 * Umstellungstage 23/25 Stunden statt stur 1440 Minuten.
 */
export function absMinutes(date, time) {
  const day = parseDate(date);
  const minutes = minutesOf(time);
  if (day === null || minutes === null) return null;
  const wallMs = day + minutes * 60000;
  // Kandidaten aus den Offsets vor/nach einer moeglichen
  // Umstellung: gueltig ist, wessen Offset am Kandidaten selbst
  // gilt. Doppelte Stunde: beide gueltig, spaeterer gewinnt
  // (Winterzeit, wie PHP). Nicht existierende Stunde: keiner
  // gueltig, spaeterer Kandidat ist die vorgeschobene Zeit.
  const offsets = new Set([
    berlinOffsetMinutes(wallMs - 12 * 3600000),
    berlinOffsetMinutes(wallMs + 12 * 3600000),
  ]);
  const candidates = [...offsets].map((offset) => wallMs - offset * 60000);
  const valid = candidates.filter(
    (candidate) => berlinOffsetMinutes(candidate) * 60000 === wallMs - candidate);
  return Math.round(Math.max(...(valid.length ? valid : candidates)) / 60000);
}

/** Absolute Epoch-Minuten zurueck als Berliner Datum/Wandzeit. */
export function berlinWallFromAbsMinutes(abs) {
  return berlinParts(abs * 60000);
}

/**
 * Absolutes Intervall in Epoch-Minuten, damit Uebernacht-
 * Schichten (Ende <= Beginn endet am Folgetag, wie im Backend),
 * Vergleiche ueber Tagesgrenzen und Zeitumstellungstage stimmen.
 * Beginn = Ende ist ungueltig und liefert null.
 */
export function slotInterval(date, startsAt, endsAt) {
  const start = minutesOf(startsAt);
  const end = minutesOf(endsAt);
  if (parseDate(date) === null || start === null || end === null
    || start === end) return null;
  return {
    start: absMinutes(date, startsAt),
    end: absMinutes(end < start ? addDays(date, 1) : date, endsAt),
  };
}

export function intervalsOverlap(a, b) {
  // Leer/negativ (Fruehjahrs-Umstellung, z. B. 02:30-03:00)
  // ist nicht wirksam und ueberschneidet nichts.
  return a !== null && b !== null
    && a.end > a.start && b.end > b.start
    && a.start < b.end && b.start < a.end;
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

// --- Bedarf (Issue #211): Wochen-Template + Tages-Override ---
// Template gilt jede Woche je Station/Wochentag (1 = Mo .. 7 = So),
// begrenzt durch seinen Geltungszeitraum startsOn/endsOn (null =
// ohne Begrenzung, Formular-Default Beginn und Ende heute).
// Ein Override-Marker (demandOverrideDays) ersetzt das Template fuer
// Station+Datum vollstaendig; ein Marker ohne Fenster ist angepasst
// ohne festgelegten Bedarf (neutral, keine Luecke). Kein Fenster =
// Bedarf nicht festgelegt (neutral). Min/Max 0/0 = Kein Bedarf, nie
// eine Luecke. Luecke nur bei Besetzung unter Min; ueber Max wird
// gekennzeichnet, aber nicht blockiert.

function isoWeekdayOf(date) {
  const time = parseDate(date);
  return time === null ? null : ((new Date(time).getUTCDay() + 6) % 7) + 1;
}

// Geltungszeitraeume zweier Template-Fenster ueberschneiden sich?
// Leerer Wert (''/null/undefined) = ohne Begrenzung, wie serverseitig.
export function demandTemplateDatesOverlap(a, b) {
  const aFrom = a?.startsOn || null;
  const aUntil = a?.endsOn || null;
  const bFrom = b?.startsOn || null;
  const bUntil = b?.endsOn || null;
  return (aUntil === null || bFrom === null || bFrom <= aUntil)
    && (bUntil === null || aFrom === null || aFrom <= bUntil);
}

// Template-Fenster an diesem Starttag wirksam (Geltungszeitraum)?
export function demandTemplateActiveOn(template, date) {
  const from = template?.startsOn || null;
  const until = template?.endsOn || null;
  return (from === null || date >= from) && (until === null || date <= until);
}

function demandLists(demand) {
  return {
    templates: demand?.demandTemplates ?? demand?.templates ?? [],
    overrides: demand?.demandOverrides ?? demand?.overrides ?? [],
    overrideDays: demand?.demandOverrideDays ?? demand?.overrideDays ?? [],
  };
}

/**
 * Effektive Bedarfsfenster fuer die angegebenen Tage materialisieren.
 * Wer eine Uebernacht-Fortsetzung am ersten sichtbaren Tag braucht,
 * gibt den Vortag mit an (dessen Fenster ueberlappen dann den
 * Folgetag). stationId filtert optional auf eine Station.
 */
export function effectiveDemandWindows(demand, dates, stationId = null) {
  const { templates, overrides, overrideDays } = demandLists(demand);
  const wantedStation = stationId === null || stationId === undefined || stationId === ''
    ? null : Number(stationId);
  const stationIds = new Set();
  for (const entry of [...templates, ...overrides, ...overrideDays]) {
    if (entry && entry.stationId !== null && entry.stationId !== undefined) {
      stationIds.add(Number(entry.stationId));
    }
  }
  const windows = [];
  for (const date of dates ?? []) {
    const weekday = isoWeekdayOf(date);
    if (weekday === null) continue;
    for (const currentStationId of stationIds) {
      if (wantedStation !== null && currentStationId !== wantedStation) continue;
      const marker = overrideDays.find((entry) =>
        Number(entry.stationId) === currentStationId && entry.date === date);
      const dayOverrides = overrides.filter((entry) =>
        Number(entry.stationId) === currentStationId && entry.date === date);
      // Marker (oder vorhandene Override-Fenster) ersetzt das
      // Template dieses Tages vollstaendig, auch ohne Fenster.
      const isOverride = Boolean(marker) || dayOverrides.length > 0;
      const sources = isOverride
        ? dayOverrides.map((entry) => ({ entry, source: 'override' }))
        : templates
          .filter((entry) => Number(entry.stationId) === currentStationId
            && Number(entry.weekday) === weekday
            && demandTemplateActiveOn(entry, date))
          .map((entry) => ({ entry, source: 'template' }));
      for (const { entry, source } of sources) {
        const interval = slotInterval(date, entry.startsAt, entry.endsAt);
        // Am Fruehjahrs-Umstellungstag kann ein Fenster durch die
        // vorgeschobene nicht existierende Stunde leer/negativ
        // werden (So 02:30-03:00): dann ist es an diesem Tag
        // nicht wirksam statt ein Segment rueckwaerts zu zeigen.
        if (!interval || interval.end <= interval.start) continue;
        windows.push({
          id: entry.id ?? null,
          source,
          stationId: currentStationId,
          stationName: entry.stationName ?? marker?.stationName ?? '',
          stationActive: entry.stationActive !== false,
          date,
          weekday,
          startsOn: entry.startsOn ?? null,
          endsOn: entry.endsOn ?? null,
          startsAt: entry.startsAt,
          endsAt: entry.endsAt,
          minPersons: Number(entry.minPersons) || 0,
          maxPersons: Number(entry.maxPersons) || 0,
          notes: entry.notes ?? null,
          templateId: source === 'template' ? (entry.id ?? null) : null,
          overrideId: source === 'override' ? (entry.id ?? null) : null,
          startAbs: interval.start,
          endAbs: interval.end,
        });
      }
    }
  }
  return windows.sort((a, b) => a.startAbs - b.startAbs
    || String(a.stationName).localeCompare(String(b.stationName), 'de-DE')
    || a.stationId - b.stationId || a.endAbs - b.endAbs);
}

/**
 * Kollidiert ein Template-Kandidat mit einem vorhandenen Fenster
 * derselben Station? Wie serverseitig als echte Epoch-Intervalle
 * in einer Normalwoche und je einer Fruehjahrs-/Herbst-
 * Umstellungswoche geprueft (Sonntag davor bis Montag danach):
 * Eine reine Wandzeit-Pruefung am selben Wochentag uebersieht
 * z. B. Sa 23:00-So 02:30 gegen So 03:00-04:00, weil das
 * Uebernacht-Ende im Fruehjahr wirksam 03:30 ist. Rueckgabe ist
 * das kollidierende Fenster oder null; templates enthaelt nur
 * die anderen Fenster der Station (ohne den bearbeiteten Eintrag).
 */
export function demandTemplateOverlap(candidate, templates) {
  const weekday = Number(candidate?.weekday);
  if (!Number.isInteger(weekday) || weekday < 1 || weekday > 7) return null;
  // Montage: Normalwoche, Fruehjahrs-Umstellung So 29.03.2026,
  // Herbst-Umstellung So 25.10.2026 (Europe/Berlin).
  for (const monday of ['2026-01-05', '2026-03-23', '2026-10-19']) {
    const candidateIntervals = [];
    const otherIntervals = [];
    for (let offset = -1; offset <= 7; offset += 1) {
      const date = addDays(monday, offset);
      const dayWeekday = isoWeekdayOf(date);
      if (dayWeekday === weekday) {
        const interval = slotInterval(date, candidate.startsAt, candidate.endsAt);
        if (interval && interval.end > interval.start) {
          candidateIntervals.push(interval);
        }
      }
      for (const entry of templates ?? []) {
        if (Number(entry.weekday) !== dayWeekday) continue;
        // Getrennte Geltungszeitraeume duerfen dieselbe Zeit
        // belegen (abgelaufen + Nachfolger), wie serverseitig.
        if (!demandTemplateDatesOverlap(candidate, entry)) continue;
        const interval = slotInterval(date, entry.startsAt, entry.endsAt);
        if (interval && interval.end > interval.start) {
          otherIntervals.push({ entry, interval });
        }
      }
    }
    for (const interval of candidateIntervals) {
      const hit = otherIntervals.find(
        (other) => intervalsOverlap(interval, other.interval));
      if (hit) return hit.entry;
    }
  }
  return null;
}

/**
 * Deckung je Bedarfsfenster, zeitsegmentweise ehrlich: Segment-
 * grenzen sind Fenster- und Schichtintervalle derselben Station.
 * Nur aktive Schichten an aktiver Station mit aktiven Personen
 * zaehlen (isActive !== false), Personen je Segment dedupliziert.
 * 0/0 ist ausdruecklich Kein Bedarf: weder Luecke noch Ueber-Max.
 * Fenster an inaktiver Station (stationActive === false) sind
 * ebenfalls keine Luecke: missing/over 0, Status 'none'.
 */
export function demandCoverage(windows, slots) {
  const countingSlots = (slots ?? []).filter((slot) =>
    slot?.isActive && slot?.stationActive);
  return (windows ?? []).map((window) => {
    const relevant = window.stationActive === false ? [] : countingSlots
      .filter((slot) => Number(slot.stationId) === Number(window.stationId))
      .map((slot) => ({ slot, interval: slotInterval(slot.date, slot.startsAt, slot.endsAt) }))
      .filter(({ interval }) => interval && interval.end > interval.start
        && interval.start < window.endAbs && window.startAbs < interval.end);
    const boundaries = new Set([window.startAbs, window.endAbs]);
    for (const { interval } of relevant) {
      boundaries.add(Math.max(window.startAbs, interval.start));
      boundaries.add(Math.min(window.endAbs, interval.end));
    }
    // Leer/negativ (Fruehjahrs-Umstellung) hat keine Segmente.
    const sorted = window.endAbs > window.startAbs
      ? [...boundaries].sort((a, b) => a - b) : [];
    const stationInactive = window.stationActive === false;
    const noDemand = stationInactive
      || (window.minPersons === 0 && window.maxPersons === 0);
    const segments = [];
    for (let index = 0; index + 1 < sorted.length; index += 1) {
      const startAbs = sorted[index];
      const endAbs = sorted[index + 1];
      if (endAbs <= startAbs) continue;
      const persons = new Set();
      for (const { slot, interval } of relevant) {
        if (interval.start >= endAbs || startAbs >= interval.end) continue;
        for (const person of slot.participants ?? []) {
          if (person.isActive !== false) persons.add(person.membershipId);
        }
      }
      const occupied = persons.size;
      segments.push({
        startAbs,
        endAbs,
        occupied,
        missing: stationInactive ? 0 : Math.max(0, window.minPersons - occupied),
        over: noDemand ? 0 : Math.max(0, occupied - window.maxPersons),
      });
    }
    const missingSegments = segments.filter((segment) => segment.missing > 0);
    const overSegments = segments.filter((segment) => segment.over > 0);
    const hasGap = missingSegments.length > 0;
    const hasOver = overSegments.length > 0;
    return {
      ...window,
      segments,
      missingSegments,
      overSegments,
      hasGap,
      hasOver,
      missingMax: missingSegments.reduce((max, segment) => Math.max(max, segment.missing), 0),
      occupiedMin: segments.length
        ? Math.min(...segments.map((segment) => segment.occupied)) : 0,
      occupiedMax: segments.length
        ? Math.max(...segments.map((segment) => segment.occupied)) : 0,
      status: hasGap ? 'gap' : hasOver ? 'over' : noDemand ? 'none' : 'fulfilled',
    };
  });
}

/**
 * Geladener Datenbereich einer Woche (Woche-1 bis Woche+7, wie der
 * Kalender laedt): Nur fuer diese Daten sind Overrides geladen.
 * Ein Override ausserhalb wuerde einen vorhandenen, aber nicht
 * geladenen Override beim Speichern still ersetzen (Datenverlust),
 * deshalb begrenzt das Formular das Datum auf diesen Bereich.
 */
export function loadedDemandDateRange(weekStart) {
  return { min: addDays(weekStart, -1), max: addDays(weekStart, 7) };
}

export function isLoadedDemandDate(date, weekStart) {
  if (!isValidShiftDate(date) || !isValidShiftDate(weekStart)) return false;
  const { min, max } = loadedDemandDateRange(weekStart);
  return date >= min && date <= max;
}

/**
 * Tagesausschnitt eines Bedarfsfensters: Segmente auf den
 * Kalendertag geclippt, damit eine Uebernacht-Luecke nur an dem
 * Tag zaehlt, an dem das fehlbesetzte Segment liegt (Person
 * Mo 22-Di 02 bei Fenster Mo 22-Di 06: Luecke nur Dienstag).
 */
export function demandWindowDaySlice(window, date) {
  const dayStart = absMinutes(date, '00:00');
  const empty = {
    segments: [], missingSegments: [], overSegments: [],
    hasGap: false, hasOver: false, occupiedMin: 0, occupiedMax: 0,
    status: 'none',
  };
  if (dayStart === null || !window) return empty;
  const dayEnd = absMinutes(addDays(date, 1), '00:00');
  // Inaktive Station: keine Luecke, auch wenn Segmente von aussen
  // missing/over tragen (Vertrag wie demandCoverage).
  const stationInactive = window.stationActive === false;
  const segments = (window.segments ?? [])
    .filter((segment) => segment.startAbs < dayEnd && dayStart < segment.endAbs)
    .map((segment) => ({
      ...segment,
      ...(stationInactive ? { missing: 0, over: 0 } : {}),
      startAbs: Math.max(segment.startAbs, dayStart),
      endAbs: Math.min(segment.endAbs, dayEnd),
    }));
  if (segments.length === 0) return empty;
  const missingSegments = segments.filter((segment) => segment.missing > 0);
  const overSegments = segments.filter((segment) => segment.over > 0);
  const noDemand = stationInactive
    || (window.minPersons === 0 && window.maxPersons === 0);
  return {
    segments,
    missingSegments,
    overSegments,
    hasGap: missingSegments.length > 0,
    hasOver: overSegments.length > 0,
    occupiedMin: Math.min(...segments.map((segment) => segment.occupied)),
    occupiedMax: Math.max(...segments.map((segment) => segment.occupied)),
    status: missingSegments.length > 0 ? 'gap'
      : overSegments.length > 0 ? 'over' : noDemand ? 'none' : 'fulfilled',
  };
}

/**
 * onlyOpen fuer eine Bedarfszeile: Luecke im Tagesausschnitt, deren
 * fehlbesetztes Segment noch nicht vorbei ist (Segmentende >
 * nowAbs, Berliner Wandzeit als absolute Minuten). Ohne nowAbs
 * zaehlt jede Luecke des Tages. Das Badge (demandDaySummary)
 * bleibt davon unberuehrt und zeigt auch historische Luecken.
 */
export function demandWindowHasOpenDayGap(window, date, nowAbs = null) {
  if (!window || window.stationActive === false) return false;
  return demandWindowDaySlice(window, date).missingSegments
    .some((segment) => nowAbs === null || nowAbs === undefined
      || segment.endAbs > nowAbs);
}

/**
 * Tages-Zusammenfassung ueber alle Fenster, die den Tag ueberlappen
 * (inkl. Uebernacht vom Vortag), Segmente auf den Tag geclippt.
 * Reihenfolge: Luecke vor Ueber-Max vor erfuellt vor Kein Bedarf
 * vor nicht festgelegt. Fenster an inaktiver Station zaehlen
 * nicht als Luecke; ist genau diese Station gefiltert und hat sie
 * Bedarf an dem Tag, ist der Typ 'inactive' statt 'unset'.
 * missing ist das Maximum der gleichzeitigen Fehlbesetzung am
 * Tag (Segment-Sweep ueber alle Fenster/Stationen), nicht die
 * Summe ueber nacheinander liegende Fenster.
 */
export function demandDaySummary(coverage, date, stationId = null) {
  const dayStart = absMinutes(date, '00:00');
  if (dayStart === null) return { type: 'unset', missing: 0 };
  // Folgetag-Mitternacht statt +1440: Umstellungstage sind
  // 23/25 Stunden lang.
  const dayEnd = absMinutes(addDays(date, 1), '00:00');
  const wantedStation = stationId === null || stationId === undefined || stationId === ''
    ? null : Number(stationId);
  const overlapping = (coverage ?? []).filter((window) =>
    (wantedStation === null || Number(window.stationId) === wantedStation)
    && window.startAbs < dayEnd && dayStart < window.endAbs);
  const relevant = overlapping.filter((window) => window.stationActive !== false);
  if (relevant.length === 0) {
    return wantedStation !== null && overlapping.length > 0
      ? { type: 'inactive', missing: 0 } : { type: 'unset', missing: 0 };
  }
  const slices = relevant.map((window) => demandWindowDaySlice(window, date));
  const events = [];
  for (const slice of slices) {
    for (const segment of slice.missingSegments) {
      events.push({ at: segment.startAbs, delta: segment.missing });
      events.push({ at: segment.endAbs, delta: -segment.missing });
    }
  }
  // Enden vor Beginnen am selben Zeitpunkt: angrenzende Fenster
  // sind nicht gleichzeitig fehlbesetzt.
  events.sort((a, b) => a.at - b.at || a.delta - b.delta);
  let current = 0;
  let missing = 0;
  for (const event of events) {
    current += event.delta;
    missing = Math.max(missing, current);
  }
  if (slices.some((slice) => slice.hasGap)) return { type: 'gap', missing };
  if (slices.some((slice) => slice.hasOver)) return { type: 'over', missing: 0 };
  if (slices.some((slice) => slice.status === 'fulfilled')) {
    return { type: 'fulfilled', missing: 0 };
  }
  return { type: 'none', missing: 0 };
}

/**
 * Filter Station/Person/Luecken. onlyOpen bedeutet echte Luecken
 * (#211): nur aktive Schichten an aktiver Station, die ein
 * fehlbesetztes Segment (missingSegment) derselben Station
 * ueberlappen. Mit nowAbs (Berliner Jetzt als absolute Minuten)
 * zaehlt nur der noch zukuenftige Teil eines Segments
 * (Segmentende > nowAbs): vergangene Luecken zeigt nur noch das
 * Badge, nicht der Filter. Ohne uebergebene Deckungsliste gibt es
 * bei onlyOpen keine Schichten: kein festgelegter Bedarf ist
 * keine Luecke.
 */
export function filterShiftSlots(slots, {
  stationId = '', personId = '', onlyOpen = false, nowAbs = null,
} = {}, coverage = null) {
  return (slots ?? []).filter((slot) => {
    if (stationId !== '' && slot.stationId !== Number(stationId)) return false;
    if (personId !== ''
      && !(slot.participants ?? []).some((person) => person.membershipId === Number(personId))) {
      return false;
    }
    if (onlyOpen) {
      if (!Array.isArray(coverage) || !slot.isActive || !slot.stationActive) return false;
      const interval = slotInterval(slot.date, slot.startsAt, slot.endsAt);
      if (!interval) return false;
      const inGap = coverage.some((window) => window.stationActive !== false
        && Number(window.stationId) === Number(slot.stationId)
        && (window.missingSegments ?? []).some((segment) => {
          const futureStart = nowAbs === null || nowAbs === undefined
            ? segment.startAbs : Math.max(segment.startAbs, nowAbs);
          return futureStart < segment.endAbs
            && interval.start < segment.endAbs && futureStart < interval.end;
        }));
      if (!inGap) return false;
    }
    return true;
  });
}

/**
 * Sichtbare Konflikte fuer das Anlegen/Bearbeiten: nur die
 * Doppelbelegung der gewaehlten Person (ueberschneidende aktive
 * Schicht, auch Uebernacht vom Vortag). Gleiche Zeit an derselben
 * Station ist kein Konflikt: jede Person bekommt einen eigenen
 * Eintrag. Die bearbeitete Schicht selbst zaehlt nicht.
 */
// Hinweis Mehrtages-Auswahl: Alle gewaehlten Tage teilen dieselbe
// Start-/Endzeit und ein Intervall ist kuerzer als 24 Stunden,
// daher koennen sich die gewaehlten Intervalle untereinander nie
// ueberschneiden (Uebernacht Mo 22-06 endet vor Di 22 Uhr).
export function findShiftConflicts({
  dates, startsAt, endsAt, personId, slots, editingId = null,
}) {
  const conflicts = [];
  if (personId === '' || personId === null || personId === undefined) return conflicts;
  for (const date of dates ?? []) {
    const interval = slotInterval(date, startsAt, endsAt);
    if (!interval) continue;
    for (const slot of slots ?? []) {
      if (!slot.isActive || slot.id === editingId) continue;
      const other = slotInterval(slot.date, slot.startsAt, slot.endsAt);
      if (!intervalsOverlap(interval, other)) continue;
      if ((slot.participants ?? []).some((person) => person.membershipId === Number(personId))) {
        conflicts.push({ type: 'person', date, slotId: slot.id, slotDate: slot.date, label: slot.label });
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
