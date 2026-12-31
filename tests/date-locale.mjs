import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { createServer } from 'vite';

// Deutsche Datums-/Zeit-Locale (#109): zentrale Formatter de-DE /
// Europe/Berlin, keine US-/englischen Formate, Drift-Schutz per Inventar.
const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
try {
  const {
    GERMAN_LOCALE, BERLIN_TIME_ZONE, formatGermanDate, formatGermanDateTime,
    formatGermanDateTimeMedium, formatGermanTime, formatGermanMonth,
    formatGermanWeekdayDate, berlinTodayInput, berlinDateTimeInput, berlinDateInput,
    formatGermanNumber, formatGermanPercent,
  } = await server.ssrLoadModule('/src/date-time.ts');

  assert.equal(GERMAN_LOCALE, 'de-DE');
  assert.equal(BERLIN_TIME_ZONE, 'Europe/Berlin');

  // Naive Berlin-Wandzeit bleibt exakt (keine Geräte-Zeitzone).
  assert.equal(formatGermanDate('2026-12-27'), '27.12.2026');
  assert.equal(formatGermanDate('2026-12-27 14:30:00'), '27.12.2026');
  assert.equal(formatGermanDateTime('2026-12-27 14:30:00'), '27.12.2026, 14:30');
  assert.equal(formatGermanDateTime('2026-12-27T14:30', { withUhr: true }),
    '27.12.2026, 14:30 Uhr');
  assert.equal(formatGermanTime('2026-12-27 09:05:00'), '09:05');
  // Zeitpunkt mit Z wird in Berlin dargestellt (Winter MEZ, Sommer MESZ).
  assert.equal(formatGermanDateTime('2026-12-27T13:30:00Z'), '27.12.2026, 14:30');
  assert.equal(formatGermanDateTime('2026-07-01T12:30:00Z'), '01.07.2026, 14:30');
  assert.match(formatGermanTime('2026-07-01T12:30:00Z', { timeZoneName: true }),
    /^14:30 MESZ$/);
  // Naive Wandzeit nie mit UTC-Kuerzel (internes Formatieren ist keine
  // UTC-Angabe); Kuerzel nur bei echtem Zeitpunkt mit Offset/Z.
  assert.equal(formatGermanDateTime('2026-12-27 14:30:00', { timeZoneName: true }),
    '27.12.2026, 14:30');
  assert.equal(formatGermanTime('2026-12-27 14:30:00', { timeZoneName: true }), '14:30');
  assert.doesNotMatch(formatGermanDateTime('2026-07-01 14:30:00', { timeZoneName: true }),
    /UTC|MEZ|MESZ/);
  // Naive Bruchteile von Sekunden bleiben Wandzeit (kein lokaler Parser).
  assert.equal(formatGermanDateTime('2026-12-27 14:30:00.123456'), '27.12.2026, 14:30');
  assert.equal(formatGermanDateTime('2026-12-27T14:30:05.5'), '27.12.2026, 14:30');
  assert.equal(formatGermanTime('2026-12-27 09:05:00.000001'), '09:05');
  assert.equal(formatGermanDateTime('2026-12-27 14:30:60.5', { fallback: 'x' }), 'x');
  // Reine Uhrzeit zentral (Schichtzeiten), kein slice(0, 5) im Feature.
  assert.equal(formatGermanTime('08:00:00'), '08:00');
  assert.equal(formatGermanTime('23:59:59.9'), '23:59');
  assert.equal(formatGermanTime('24:00', { fallback: 'x' }), 'x');
  assert.equal(formatGermanTime('08:60:00', { fallback: 'x' }), 'x');
  assert.match(formatGermanDateTimeMedium('2026-12-27 14:30:00'),
    /27\.12\.2026.*14:30/);
  // Deutsche Monats-/Wochentagsnamen, keine englischen.
  assert.equal(formatGermanMonth('2026-01'), 'Januar 2026');
  assert.equal(formatGermanMonth('2026-03'), 'März 2026');
  assert.equal(formatGermanMonth('2026-12'), 'Dezember 2026');
  assert.equal(formatGermanWeekdayDate('2026-12-27'), 'Sonntag, 27. Dezember 2026');
  // Ungültig wird nicht erfunden – auch nicht mit Z/Offset, wo
  // new Date() sonst still normalisiert (31.02. -> 03.03.).
  assert.equal(formatGermanDate('2026-02-31', '–'), '–');
  assert.equal(formatGermanDateTime('2026-02-31T10:00:00Z', { fallback: 'x' }), 'x');
  assert.equal(formatGermanDate('2026-04-31T10:00:00+02:00', '–'), '–');
  assert.equal(formatGermanDateTime('2026-13-01T10:00:00Z', { fallback: 'x' }), 'x');
  assert.equal(formatGermanDateTime('2026-12-27T24:00:00Z', { fallback: 'x' }), 'x');
  assert.equal(formatGermanTime('2026-02-29T10:00:00+05:00', { fallback: 'x' }), 'x');
  assert.equal(formatGermanDateTime('2026-12-27T10:00:00+15:00', { fallback: 'x' }), 'x');
  // Gültiger Offset wird weiter in Berlin dargestellt.
  assert.equal(formatGermanDateTime('2026-12-27T10:00:00+05:00'), '27.12.2026, 06:00');
  assert.equal(formatGermanDateTime('2028-02-29T10:00:00Z'), '29.02.2028, 11:00');
  // Audit-Zeit ist ein UTC-Instant (TIMESTAMP, API mit Z) und wird
  // in Berlin angezeigt; kein zweiter Stored-Formatter ohne Umrechnung.
  assert.equal(formatGermanDateTime('2026-12-27T10:18:05Z', { withUhr: true }), '27.12.2026, 11:18 Uhr');
  assert.equal(formatGermanDateTime('2026-12-27T10:18:05+15:00', { fallback: 'roh' }), 'roh');
  assert.equal(formatGermanDateTime('kaputt', { fallback: 'kaputt' }), 'kaputt');
  assert.equal(formatGermanDate(null, '–'), '–');
  assert.equal(formatGermanMonth('2026-13'), '2026-13');
  // Input-Werte in Berlin, unabhängig von Geräte-Zeitzone.
  assert.equal(berlinTodayInput(new Date('2026-12-27T23:30:00Z')), '2026-12-28');
  assert.equal(berlinDateTimeInput(new Date('2026-07-01T12:30:00Z')),
    '2026-07-01T14:30');
  // Kalendertag in Berlin: spaeter UTC-Abend ist schon Folgetag,
  // naive Wandzeit bleibt ihr Tag, ungueltig ergibt null (#239).
  assert.equal(berlinDateInput('2026-12-31T23:30:00Z'), '2027-01-01');
  assert.equal(berlinDateInput('2026-12-30T23:30:00Z'), '2026-12-31');
  assert.equal(berlinDateInput('2026-07-01T22:30:00Z'), '2026-07-02');
  assert.equal(berlinDateInput('2026-12-31T23:30:00'), '2026-12-31');
  assert.equal(berlinDateInput('kaputt'), null);
  // Deutsche Zahlen.
  assert.equal(formatGermanNumber(1234), '1.234');
  assert.equal(formatGermanNumber(12.5, { maximumFractionDigits: 2 }), '12,5');
  assert.equal(formatGermanPercent(0.625).replace(/\u00a0/g, ' '), '62,5 %');

  // Inventar/Drift-Schutz: Intl/toLocale nur in src/date-time.ts,
  // keine fremden Locales, keine manuellen Datums-Regex-Formatter,
  // native Datumsfelder mit lang="de-DE" + deutschem Format-Hinweis.
  const files = [];
  const walk = dir => {
    for (const entry of readdirSync(new URL(dir, import.meta.url),
      { withFileTypes: true })) {
      const path = `${dir}${entry.name}`;
      if (entry.isDirectory()) walk(`${path}/`);
      else if (/\.(ts|tsx)$/.test(entry.name)) files.push(path);
    }
  };
  walk('../src/');
  assert.ok(files.length > 20);
  // Input-Tags brace-/quote-sicher scannen (onChange-Pfeile enthalten >).
  const inputTags = source => {
    const tags = [];
    for (let i = source.indexOf('<input'); i !== -1;
      i = source.indexOf('<input', i + 1)) {
      let depth = 0; let quote = null;
      for (let j = i + 6; j < source.length; j += 1) {
        const ch = source[j];
        if (quote) { if (ch === quote) quote = null; continue; }
        if (ch === '"' || ch === "'" || ch === '`') quote = ch;
        else if (ch === '{') depth += 1;
        else if (ch === '}') depth -= 1;
        else if (ch === '>' && depth === 0) { tags.push(source.slice(i, j + 1)); break; }
      }
    }
    return tags;
  };
  const staticAttr = (tag, name) => {
    const match = new RegExp(
      `${name}\\s*=\\s*(?:"([^"]*)"|'([^']*)'|\\{\\s*(?:"([^"]*)"|'([^']*)'|` + '`([^`]*)`' +
      `)\\s*\\})`).exec(tag);
    return match ? match.slice(1).find(value => value !== undefined) : null;
  };
  let nativeInputs = 0;
  for (const file of files) {
    const source = readFileSync(new URL(file, import.meta.url), 'utf8');
    if (file.endsWith('src/date-time.ts')) {
      // Auch zentral keine fremde Locale: jeder Intl-Konstruktor nur
      // mit GERMAN_LOCALE, einziges Locale-Literal ist de-DE.
      const constructors = [...source.matchAll(
        /new Intl\.(?:DateTimeFormat|NumberFormat)\(\s*([^,)]+)/g)];
      assert.ok(constructors.length >= 5);
      for (const [, arg] of constructors) {
        assert.equal(arg.trim(), 'GERMAN_LOCALE',
          `${file}: Intl nur mit GERMAN_LOCALE, nicht ${arg.trim()}`);
      }
      assert.doesNotMatch(source, /toLocale(Date|Time|String)?\(/,
        `${file}: kein toLocale neben GERMAN_LOCALE`);
      for (const [, literal] of source.matchAll(
        /['"`]([a-z]{2,3}(?:[-_][A-Za-z]{2,4})?)['"`]/g)) {
        assert.equal(literal, 'de-DE', `${file}: fremde Locale ${literal}`);
      }
    } else {
      assert.doesNotMatch(source, /toLocale(Date|Time|String)?\(|Intl\./,
        `${file}: Formatter nur zentral in src/date-time.ts`);
      assert.doesNotMatch(source,
        /\$\{match\[3\]\}\.\$\{match\[2\]\}\.\$\{match\[1\]\}/,
        `${file}: kein manueller Datums-Formatter`);
      assert.doesNotMatch(source, /\.slice\(0,\s*5\)/,
        `${file}: Uhrzeit nicht per slice(0, 5), zentral formatGermanTime`);
    }
    assert.doesNotMatch(source,
      /['"`](?:(?:en|fr|sv|nl|es|it|pt|pl|cs|sk|da|nb|nn|fi|hu|ro|bg|hr|sl|et|lv|lt|el|tr|ru|uk|ja|zh|ko|ar|he)[-_][A-Za-z]{2,4}|de[-_](?!DE['"`])[A-Za-z]{2,4})['"`]/,
      `${file}: keine fremde Locale`);
    for (const [, lang] of source.matchAll(/lang\s*=\s*(?:"([^"]*)"|'([^']*)')/g)) {
      assert.match(lang, /^de(-DE)?$/, `${file}: lang=${lang}`);
    }
    for (const input of inputTags(source)) {
      const type = staticAttr(input, 'type');
      if (type === null && /type\s*=\s*\{/.test(input)) {
        // Einziger dynamischer Typ: ContactEditor, dort nur tel/email/text.
        assert.ok(file.endsWith('src/features/cases/ContactEditor.tsx')
          && input.includes('field.type'), `${file}: dynamischer Input-Typ ${input}`);
        for (const [, fieldType] of source.matchAll(/type:\s*'([^']+)'/g)) {
          assert.ok(['tel', 'email', 'text'].includes(fieldType),
            `${file}: Feldtyp ${fieldType} nicht inventarisiert`);
        }
        continue;
      }
      if (!['date', 'time', 'datetime-local', 'month', 'week'].includes(type)) continue;
      nativeInputs += 1;
      assert.equal(staticAttr(input, 'lang'), 'de-DE', `${file}: ${input}`);
      assert.match(staticAttr(input, 'title') ?? '',
        /^Format (TT\.MM\.JJJJ|HH:MM|MM\.JJJJ|JJJJ-KW)/, `${file}: ${input}`);
    }
  }
  // ShiftCalendar-Uhrzeit ist inventarisiert und zentral formatiert.
  const shiftCalendar = readFileSync(
    new URL('../src/features/shifts/ShiftCalendar.tsx', import.meta.url), 'utf8');
  assert.match(shiftCalendar, /formatGermanTime/);
  assert.doesNotMatch(shiftCalendar, /function formatTime|\.slice\(0,\s*5\)/);
  // 26 = 20 + Bedarfsformular (#211): Template-Beginn-Datum/Beginn,
  // Enddatum/Ende, Override-Fenster Beginn/Ende. Kein
  // Override-Datumsfeld: der anzupassende Tag wird im Kalender
  // gewaehlt.
  assert.equal(nativeInputs, 26);
  const index = readFileSync(new URL('../index.html', import.meta.url), 'utf8');
  assert.match(index, /<html lang="de">/);
  console.log('date locale tests ok');
} finally {
  await server.close();
}

// Preview-Neuanstoß nach Concurrency-Cancel.
