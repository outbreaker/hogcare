import { useEffect, useRef, useState } from 'react';
import './statistics.css';

/**
 * Statistik-UI (Issue #39) auf der bestehenden API aus PR #126
 * (GET api/statistics.php). Keine neue API, keine Rechteänderung:
 * Sichtbar nur mit statistics.view (Admin/Stationsleitung/
 * Stationspersonal), das Backend prüft zusätzlich serverseitig
 * (Labor/Päppler 403, fremder Verein/fremde Station 404).
 * Das DTO enthält keine Finder-Personendaten.
 *
 * Fehlende Datenbasis (value/status null bzw. not_captured) wird als
 * „keine Daten/unbekannt“ gezeigt, nie als echte 0. Gezählte Nullen
 * (z. B. 0 Aufnahmen im Zeitraum) bleiben dagegen 0.
 */
export type StatisticsStation = {
  id: number; name: string; code: string; isActive?: boolean;
};

export type StatisticsData = {
  tenantId: number;
  stationId: number | null;
  station: { id: number; name: string; code: string } | null;
  period: { from: string; to: string; timezone: string };
  admissions: {
    cohort: string; total: number;
    byMonth: { month: string; count: number }[];
    byStation: { stationId: number; stationName: string; stationCode: string; count: number }[];
  };
  closures: {
    cohort: string; total: number;
    byType: Record<string, number>; unknown: number;
    releaseRate: { numerator: number; denominator: number; value: number | null };
  };
  lengthOfStayDays: {
    cohort: string; closedCases: number; calculable: number; notCalculable: number;
    mean: number | null; median: number | null; min: number | null; max: number | null;
  };
  diagnoses: {
    cohort: string; status: string; casesWithDiagnosis: number;
    byDiagnosis: { label: string; caseCount: number; entryCount: number }[];
    byMonthCounting: string; byMonthNote: string;
    byMonth: { month: string; byDiagnosis: { label: string; caseCount: number }[] }[];
    freeTextOnlyEntries: number; unknownEntries: number;
  };
  medications: {
    cohort: string; status: string; ordersCreatedInPeriod: number;
    administrations: {
      total: number; byStatus: Record<string, number>;
      byMedication: { name: string; eventCount: number; givenCount: number }[];
      unknownStatus: number; unknownMedication: number; unknownAdministeredAt: number;
    };
  };
  costs: { status: string; value: number | null; currency: string | null; note: string };
};

export type StatisticsPreset = 'laufendes-jahr' | 'letztes-jahr' | 'letzte-30-tage';

const CLOSURE_LABELS: Record<string, string> = {
  auswilderung: 'Auswilderung',
  euthanasie: 'Euthanasie',
  rueckgabe_finder: 'Rückgabe an Finder',
  tod: 'Tod',
  // Historischer Altbestand: Tierarzt ist Phase, keine Abschlussart.
  tierarzt: 'Übergabe an Tierarzt (historisch)',
  verlegung: 'Verlegung',
};
const MEDICATION_STATUS_LABELS: Record<string, string> = {
  gegeben: 'Gegeben', verspaetet: 'Verspätet',
  vergessen: 'Vergessen', abgelehnt: 'Abgelehnt',
};

export function closureLabel(type: string): string {
  return CLOSURE_LABELS[type] ?? 'Unbekannt';
}

const numberFormat = new Intl.NumberFormat('de-DE');
const decimalFormat = new Intl.NumberFormat('de-DE', { maximumFractionDigits: 2 });

/** Gezählte Werte inkl. echter 0; null bleibt „keine Daten“. */
export function formatCount(value: number | null | undefined): string {
  return value === null || value === undefined ? 'keine Daten' : numberFormat.format(value);
}

export function formatDays(value: number | null | undefined): string {
  return value === null || value === undefined
    ? 'keine Daten'
    : `${decimalFormat.format(value)} ${value === 1 ? 'Tag' : 'Tage'}`;
}

/** Deutscher Singular nur bei genau 1, sonst Plural (auch bei 0). */
export function pluralize(count: number, singular: string, plural: string): string {
  return count === 1 ? singular : plural;
}

/** Quote 0..1 als Prozent; null (Nenner 0) ist unbekannt, nie 0 %. */
export function formatPercent(value: number | null | undefined): string {
  return value === null || value === undefined
    ? 'keine Daten'
    : new Intl.NumberFormat('de-DE', {
      style: 'percent', minimumFractionDigits: 0, maximumFractionDigits: 1,
    }).format(value);
}

export function monthLabel(month: string): string {
  const match = /^(\d{4})-(\d{2})$/.exec(month);
  if (!match) return month;
  const date = new Date(Date.UTC(Number(match[1]), Number(match[2]) - 1, 1));
  return new Intl.DateTimeFormat('de-DE', {
    month: 'long', year: 'numeric', timeZone: 'UTC',
  }).format(date);
}

export function formatPeriodDate(value: string): string {
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value);
  return match ? `${match[3]}.${match[2]}.${match[1]}` : value;
}

/** Heutiges Datum als JJJJ-MM-TT in Europe/Berlin (API-Zeitzone). */
export function berlinToday(now = new Date()): string {
  const parts = new Intl.DateTimeFormat('de-DE', {
    timeZone: 'Europe/Berlin', year: 'numeric', month: '2-digit', day: '2-digit',
  }).formatToParts(now);
  const get = (type: string) => parts.find(part => part.type === type)?.value ?? '';
  return `${get('year')}-${get('month')}-${get('day')}`;
}

export function presetRange(preset: StatisticsPreset, today: string): { from: string; to: string } {
  const year = Number(today.slice(0, 4));
  if (preset === 'letztes-jahr') {
    return { from: `${year - 1}-01-01`, to: `${year - 1}-12-31` };
  }
  if (preset === 'letzte-30-tage') {
    const end = new Date(`${today}T00:00:00Z`);
    end.setUTCDate(end.getUTCDate() - 29);
    return { from: end.toISOString().slice(0, 10), to: today };
  }
  return { from: `${year}-01-01`, to: today };
}

export function statisticsUrl(
  tenantId: number, from: string, to: string, stationId: number | null,
): string {
  const params = new URLSearchParams({
    tenantId: String(tenantId), from, to,
  });
  if (stationId !== null) params.set('stationId', String(stationId));
  return `api/statistics.php?${params.toString()}`;
}

/** Leer = im Zeitraum wurde nichts gezählt (Kosten zählen nie mit). */
export function isEmptyStatistics(data: StatisticsData): boolean {
  return data.admissions.total === 0
    && data.closures.total === 0
    && data.diagnoses.casesWithDiagnosis === 0
    && data.medications.administrations.total === 0
    && data.medications.ordersCreatedInPeriod === 0;
}

/**
 * Text zum Leer-Banner. Gaben ohne Zeitpunkt sind keinem Zeitraum
 * zugeordnet und stehen trotzdem in der Medikamenten-Sektion; das
 * Banner benennt sie ausdrücklich, statt „keine Medikamente“ zu sagen.
 */
export function emptyStatisticsNote(data: StatisticsData): string {
  const base = 'Für diesen Zeitraum und diese Auswahl wurden keine Aufnahmen, '
    + 'Abschlüsse, Diagnosen oder dem Zeitraum zugeordnete Medikamente gezählt.';
  const unknown = data.medications.administrations.unknownAdministeredAt;
  if (unknown === 0) return base;
  return unknown === 1
    ? `${base} 1 Medikamentengabe ohne Zeitpunkt ist keinem Zeitraum `
      + 'zugeordnet und steht unten bei „Medikamente“.'
    : `${base} ${formatCount(unknown)} Medikamentengaben ohne Zeitpunkt sind `
      + 'keinem Zeitraum zugeordnet und stehen unten bei „Medikamente“.';
}

/** Client-Validierung des Zeitraums; leerer String = gültig.
 *  Spiegelt die API (statistics-lib.php): höchstens fünf Kalenderjahre,
 *  also Ende spätestens Beginn + 5 Jahre − 1 Tag. Zu lange Zeiträume sind
 *  damit Formularfehler (Validierungs-Banner), kein Ladefehler mit Retry. */
export function validateStatisticsRange(from: string, to: string): string {
  if (!from || !to) return 'Bitte Beginn und Ende des Zeitraums angeben.';
  if (from > to) return 'Der Beginn darf nicht nach dem Ende liegen.';
  const [year, month, day] = from.split('-').map(Number);
  // UTC-Rechnung ohne Zeitzonen-Verschiebung; Überlauf wie in PHP
  // (29.02. + 5 Jahre = 01.03.), danach −1 Tag wie in der API.
  const maxTo = new Date(Date.UTC(year + 5, month - 1, day));
  maxTo.setUTCDate(maxTo.getUTCDate() - 1);
  if (to > maxTo.toISOString().slice(0, 10)) {
    return 'Der Zeitraum ist zu lang (höchstens 5 Jahre).';
  }
  return '';
}

function BarRow({ label, count, max }: { label: string; count: number; max: number }) {
  const width = max > 0 ? Math.round((count / max) * 100) : 0;
  return <li className="statistics-bar-row">
    <span className="statistics-bar-label">{label}</span>
    <span className="statistics-bar-track" aria-hidden="true">
      <span className="statistics-bar-fill" style={{ width: `${width}%` }} />
    </span>
    <strong className="statistics-bar-count">{formatCount(count)}</strong>
  </li>;
}

export function StatisticsView({ tenantId, stations }: {
  tenantId: number;
  stations: StatisticsStation[];
}) {
  const today = berlinToday();
  const initial = presetRange('laufendes-jahr', today);
  const [from, setFrom] = useState(initial.from);
  const [to, setTo] = useState(initial.to);
  const [stationId, setStationId] = useState('');
  const [applied, setApplied] = useState<{
    from: string; to: string; stationId: number | null;
  }>(() => ({ ...initial, stationId: null }));
  const [data, setData] = useState<StatisticsData | null>(null);
  const [loading, setLoading] = useState(true);
  // Ladefehler (mit Retry auf die angewandte Auswahl) und
  // Validierungsfehler des Filterformulars (ohne Retry) getrennt halten.
  const [error, setError] = useState('');
  const [validationError, setValidationError] = useState('');
  const [attempt, setAttempt] = useState(0);
  const generation = useRef(0);

  useEffect(() => {
    const current = ++generation.current;
    setLoading(true);
    setError('');
    fetch(statisticsUrl(tenantId, applied.from, applied.to, applied.stationId))
      .then(async response => {
        const body = await response.json().catch(() => ({}));
        if (!response.ok) {
          throw new Error(typeof body.error === 'string' && body.error
            ? body.error
            : response.status === 403
              ? 'Dafür fehlt die Berechtigung.'
              : 'Die Statistik konnte nicht geladen werden.');
        }
        return body as StatisticsData;
      })
      .then(body => {
        if (generation.current !== current) return;
        setData(body);
      })
      .catch(loadError => {
        if (generation.current !== current) return;
        setData(null);
        setError(loadError instanceof Error
          ? loadError.message : 'Die Statistik konnte nicht geladen werden.');
      })
      .finally(() => {
        if (generation.current === current) setLoading(false);
      });
  }, [tenantId, applied, attempt]);

  function apply(nextFrom: string, nextTo: string, nextStationId: string) {
    const invalid = validateStatisticsRange(nextFrom, nextTo);
    if (invalid) {
      // Kein Ladeversuch und kein Retry: erst Zeitraum korrigieren.
      // Bereits gezeigte Daten gehören zur zuletzt geladenen Auswahl.
      // Ein alter Ladefehler darf nicht mit Retry daneben stehen bleiben.
      setError('');
      setValidationError(invalid);
      return;
    }
    setValidationError('');
    setError('');
    setApplied({
      from: nextFrom, to: nextTo,
      stationId: nextStationId === '' ? null : Number(nextStationId),
    });
  }

  function applyPreset(preset: StatisticsPreset) {
    const range = presetRange(preset, berlinToday());
    setFrom(range.from);
    setTo(range.to);
    apply(range.from, range.to, stationId);
  }

  const monthMax = data ? Math.max(0, ...data.admissions.byMonth.map(row => row.count)) : 0;
  const diagnosisMax = data
    ? Math.max(0, ...data.diagnoses.byDiagnosis.map(row => row.caseCount)) : 0;
  const diagnosisMonthMax = data
    ? Math.max(0, ...data.diagnoses.byMonth.flatMap(month =>
      month.byDiagnosis.map(row => row.caseCount))) : 0;
  const medicationMax = data
    ? Math.max(0, ...data.medications.administrations.byMedication.map(row => row.eventCount)) : 0;

  return <section className="statistics-view" aria-label="Statistik">
    <div className="section-heading">
      <div>
        <p className="eyebrow">Auswertung</p>
        <h2>Statistik</h2>
        <p>Aggregate je Zeitraum und Station. Fehlende Datenbasis wird als
          „keine Daten/unbekannt“ gezeigt, nie als 0.</p>
      </div>
    </div>

    <form className="card statistics-filter" onSubmit={event => {
      event.preventDefault();
      apply(from, to, stationId);
    }}>
      <div className="statistics-presets" role="group" aria-label="Zeitraum-Vorauswahl">
        <button type="button" className="ghost" onClick={() => applyPreset('laufendes-jahr')}>
          Laufendes Jahr
        </button>
        <button type="button" className="ghost" onClick={() => applyPreset('letztes-jahr')}>
          Letztes Jahr
        </button>
        <button type="button" className="ghost" onClick={() => applyPreset('letzte-30-tage')}>
          Letzte 30 Tage
        </button>
      </div>
      <div className="statistics-filter-fields">
        <label>Von
          <input type="date" value={from} max={to || undefined}
            onChange={event => setFrom(event.target.value)} required />
        </label>
        <label>Bis
          <input type="date" value={to} min={from || undefined}
            onChange={event => setTo(event.target.value)} required />
        </label>
        <label>Station
          <select value={stationId} onChange={event => setStationId(event.target.value)}>
            <option value="">Alle Stationen</option>
            {stations.map(station => <option key={station.id} value={station.id}>
              {station.name} ({station.code}){station.isActive === false ? ' · deaktiviert' : ''}
            </option>)}
          </select>
        </label>
        <button type="submit" disabled={loading}>
          {loading ? 'Lädt …' : 'Anzeigen'}
        </button>
      </div>
      <p className="statistics-hint">Zeitraum höchstens 5 Jahre, beide Daten
        einschließlich (Europe/Berlin).</p>
    </form>

    {validationError && <section className="card statistics-state" role="alert">
      <h3>Zeitraum prüfen</h3>
      <p className="error">{validationError}</p>
      <p>Bitte den Zeitraum korrigieren und „Anzeigen“ wählen.
        {data ? ' Die unten gezeigten Daten stammen noch von der zuletzt '
          + 'geladenen Auswahl.' : ''}</p>
    </section>}

    {error && <section className="card statistics-state" role="alert">
      <h3>Statistik nicht verfügbar</h3>
      <p className="error">{error}</p>
      <button type="button" className="ghost" onClick={() => setAttempt(value => value + 1)}>
        Erneut versuchen
      </button>
    </section>}

    {loading && !data && !error && !validationError
      && <section className="card statistics-state" role="status">
      <p>Statistik wird geladen …</p>
    </section>}

    {data && <>
      <p className="statistics-scope" role="status">
        {validationError ? 'Zuletzt geladene Auswahl: ' : ''}
        Zeitraum {formatPeriodDate(data.period.from)} bis {formatPeriodDate(data.period.to)}
        {' · '}{data.station
          ? `Station ${data.station.name} (${data.station.code})`
          : 'Alle Stationen'}
        {loading ? ' · wird aktualisiert …' : ''}
      </p>

      {isEmptyStatistics(data) && <section className="card statistics-state">
        <h3>Keine Daten im gewählten Zeitraum</h3>
        <p>{emptyStatisticsNote(data)}</p>
      </section>}

      <div className="cards statistics-cards">
        <section className="card">
          <h3>Aufnahmen</h3>
          <p className="big">{formatCount(data.admissions.total)}</p>
          <p>{pluralize(data.admissions.total, 'Aufnahme', 'Aufnahmen')} im Zeitraum</p>
        </section>
        <section className="card">
          <h3>Abschlüsse</h3>
          <p className="big">{formatCount(data.closures.total)}</p>
          <p>{pluralize(data.closures.total, 'Abschluss', 'Abschlüsse')} im Zeitraum</p>
        </section>
        <section className="card">
          <h3>Auswilderungsquote</h3>
          <p className="big">{formatPercent(data.closures.releaseRate.value)}</p>
          <p>{data.closures.releaseRate.denominator === 0
            ? 'unbekannt: keine Abschlüsse mit bekannter Art im Zeitraum'
            : `${formatCount(data.closures.releaseRate.numerator)} von `
              + `${formatCount(data.closures.releaseRate.denominator)} `
              + 'Abschlüssen mit bekannter Art'}</p>
        </section>
        <section className="card">
          <h3>Verweildauer (Median)</h3>
          <p className="big">{formatDays(data.lengthOfStayDays.median)}</p>
          <p>{data.lengthOfStayDays.calculable === 0
            ? 'unbekannt: keine berechenbaren abgeschlossenen Fälle'
            : `aus ${formatCount(data.lengthOfStayDays.calculable)} `
              + `abgeschlossenen ${pluralize(data.lengthOfStayDays.calculable, 'Fall', 'Fällen')}`}</p>
        </section>
        <section className="card">
          <h3>Kosten</h3>
          <p className="big">{data.costs.value === null
            ? 'keine Daten' : formatCount(data.costs.value)}</p>
          <p>{data.costs.note || 'unbekannt'}</p>
        </section>
      </div>

      <section className="card statistics-section">
        <h3>Aufnahmen je Monat</h3>
        {data.admissions.byMonth.length === 0
          ? <p>Keine Aufnahmen im Zeitraum gezählt.</p>
          : <ul className="statistics-bars">
            {data.admissions.byMonth.map(row => <BarRow key={row.month}
              label={monthLabel(row.month)} count={row.count} max={monthMax} />)}
          </ul>}
        {data.admissions.byStation.length > 0 && <>
          <h4>Aufnahmen je Station</h4>
          <ul className="rows">
            {data.admissions.byStation.map(row => <li key={row.stationId}>
              <span>{row.stationName} ({row.stationCode})</span>
              <strong>{formatCount(row.count)}</strong>
            </li>)}
          </ul>
        </>}
      </section>

      <section className="card statistics-section">
        <h3>Abschlüsse nach Art</h3>
        <ul className="rows">
          {Object.entries(data.closures.byType).map(([type, count]) => <li key={type}>
            <span>{closureLabel(type)}</span>
            <strong>{formatCount(count)}</strong>
          </li>)}
          <li>
            <span>Unbekannt</span>
            <strong>{formatCount(data.closures.unknown)}</strong>
          </li>
        </ul>
        <h4>Verweildauer abgeschlossener Fälle</h4>
        <ul className="rows">
          <li><span>Median</span><strong>{formatDays(data.lengthOfStayDays.median)}</strong></li>
          <li><span>Mittelwert</span><strong>{formatDays(data.lengthOfStayDays.mean)}</strong></li>
          <li><span>Kürzeste</span><strong>{formatDays(data.lengthOfStayDays.min)}</strong></li>
          <li><span>Längste</span><strong>{formatDays(data.lengthOfStayDays.max)}</strong></li>
          <li>
            <span>Berechenbar / nicht berechenbar</span>
            <strong>{formatCount(data.lengthOfStayDays.calculable)} /{' '}
              {formatCount(data.lengthOfStayDays.notCalculable)}</strong>
          </li>
        </ul>
      </section>

      <section className="card statistics-section">
        <h3>Diagnosen</h3>
        <p>{data.diagnoses.casesWithDiagnosis === 0
          ? 'Keine Diagnosen im Zeitraum erfasst.'
          : `Fälle mit Diagnose: ${formatCount(data.diagnoses.casesWithDiagnosis)}`}</p>
        {data.diagnoses.byDiagnosis.length > 0 && <ul className="statistics-bars">
          {data.diagnoses.byDiagnosis.map(row => <BarRow key={row.label}
            label={`${row.label} (${formatCount(row.entryCount)} `
              + `${pluralize(row.entryCount, 'Eintrag', 'Einträge')})`}
            count={row.caseCount} max={diagnosisMax} />)}
        </ul>}
        <h4>Diagnosen je Monat</h4>
        <p className="statistics-hint">Gezählt werden unterschiedliche Fälle je
          Monat und Diagnose (wirksame Diagnose im Zeitraum). Derselbe Fall zählt
          je Monat und Diagnose nur einmal und kann in mehreren Monaten oder
          Diagnosen vorkommen. Monate ohne Katalog-Diagnose werden nicht als
          0 gezeigt.</p>
        {data.diagnoses.byMonth.length === 0
          ? <p>Keine Daten: keine Katalog-Diagnosen im Zeitraum gezählt.</p>
          : data.diagnoses.byMonth.map(month => <div key={month.month}>
            <h5>{monthLabel(month.month)}</h5>
            <ul className="statistics-bars">
              {month.byDiagnosis.map(row => <BarRow
                key={`${month.month}-${row.label}`}
                label={`${row.label} (${formatCount(row.caseCount)} `
                  + `${pluralize(row.caseCount, 'Fall', 'Fälle')})`}
                count={row.caseCount} max={diagnosisMonthMax} />)}
            </ul>
          </div>)}
        {(data.diagnoses.freeTextOnlyEntries > 0 || data.diagnoses.unknownEntries > 0) &&
          <p className="statistics-hint">
            Ohne Katalog-Diagnose: {formatCount(data.diagnoses.freeTextOnlyEntries)} nur
            Freitext, {formatCount(data.diagnoses.unknownEntries)} unbekannt.
            Freitext wird hier nicht angezeigt.
          </p>}
      </section>

      <section className="card statistics-section">
        <h3>Medikamente</h3>
        <ul className="rows">
          <li>
            <span>Angeordnete Medikamente im Zeitraum</span>
            <strong>{formatCount(data.medications.ordersCreatedInPeriod)}</strong>
          </li>
          <li>
            <span>Gaben im Zeitraum</span>
            <strong>{formatCount(data.medications.administrations.total)}</strong>
          </li>
          {Object.entries(data.medications.administrations.byStatus)
            .map(([status, count]) => <li key={status}>
              <span>{MEDICATION_STATUS_LABELS[status] ?? 'Unbekannt'}</span>
              <strong>{formatCount(count)}</strong>
            </li>)}
          <li>
            <span>Status unbekannt</span>
            <strong>{formatCount(data.medications.administrations.unknownStatus)}</strong>
          </li>
          <li>
            <span>Medikament unbekannt</span>
            <strong>{formatCount(data.medications.administrations.unknownMedication)}</strong>
          </li>
          <li>
            <span>Zeitpunkt unbekannt (nicht im Zeitraum zugeordnet)</span>
            <strong>{formatCount(data.medications.administrations.unknownAdministeredAt)}</strong>
          </li>
        </ul>
        {data.medications.administrations.byMedication.length > 0 && <>
          <h4>Gaben je Medikament</h4>
          <ul className="statistics-bars">
            {data.medications.administrations.byMedication.map(row => <BarRow key={row.name}
              label={`${row.name} (davon gegeben inkl. verspätet: ${formatCount(row.givenCount)})`}
              count={row.eventCount} max={medicationMax} />)}
          </ul>
        </>}
      </section>
    </>}
  </section>;
}
