import { formatGermanDate, formatGermanDateTime } from '../../date-time';
export type WeightPoint = {
  occurredAt: string; weightGrams: number; isIntake?: boolean;
};
export type IntakeWeight = { occurredAt: string; weightGrams: number } | null;

const minuteKey = (value: string) => value.replace('T', ' ').slice(0, 16);

/**
 * Aufnahmegewicht (#205) als erster, gekennzeichneter Datenpunkt
 * zu den wirksamen Wiegeeinträgen mischen. Existiert zum
 * Aufnahmezeitpunkt (Minuten-Genauigkeit, Format egal) bereits
 * ein wirksamer Wiegeeintrag mit gleichem Wert, wird dieser als
 * Aufnahmegewicht gekennzeichnet statt doppelt gezeichnet.
 * Ohne Aufnahmegewicht bleibt die Liste unverändert (kein
 * Platzhalter). Korrekturen wirken über die Quelle: Stammdaten
 * (Aufnahmegewicht) bzw. wirksame Verlaufseinträge.
 */
export function mergeIntakeWeight(
  points: WeightPoint[], intake: IntakeWeight,
): WeightPoint[] {
  if (!intake || !intake.occurredAt
    || !Number.isFinite(intake.weightGrams) || intake.weightGrams <= 0) {
    return points;
  }
  const duplicate = points.findIndex(point =>
    minuteKey(point.occurredAt) === minuteKey(intake.occurredAt)
    && point.weightGrams === intake.weightGrams);
  if (duplicate >= 0) {
    return points.map((point, index) => index === duplicate
      ? { ...point, isIntake: true } : point);
  }
  return [{ ...intake, isIntake: true }, ...points];
}

const WIDTH = 640;
const HEIGHT = 240;
const PAD = { left: 56, right: 16, top: 16, bottom: 36 };

export function formatWeightDate(value: string) {
  return formatGermanDate(value, value);
}

/** Punktangaben (Tooltip/Aria/Liste) mit Uhrzeit, damit Messungen
 * am selben Tag unterscheidbar bleiben (#205, Copilot #228). */
export function formatWeightDateTime(value: string) {
  return formatGermanDateTime(value, { fallback: value });
}

/** Reine Kurven-Geometrie, testbar ohne DOM. Keine Schwellen/Farblogik. */
export function weightChartGeometry(points: WeightPoint[]) {
  const sorted = [...points]
    .filter(point => Number.isFinite(point.weightGrams))
    // Chronologisch, Format (T/Leerzeichen) egal. Innerhalb
    // derselben Minute (wie bei der Duplikatprüfung) steht das
    // Aufnahmegewicht zuerst, danach die vollständige Uhrzeit
    // (#205, Copilot-Review #228).
    .sort((a, b) => minuteKey(a.occurredAt).localeCompare(minuteKey(b.occurredAt))
      || Number(b.isIntake ?? false) - Number(a.isIntake ?? false)
      || a.occurredAt.replace('T', ' ')
        .localeCompare(b.occurredAt.replace('T', ' ')));
  if (sorted.length === 0) return { points: [], polyline: '', min: 0, max: 0 };
  // Geometrie auf derselben Minutenbasis wie Sortierung und
  // Duplikatprüfung, sonst läuft die Polyline innerhalb einer
  // Minute rückwärts (#205, Copilot #228).
  const times = sorted.map(point =>
    Date.parse(`${minuteKey(point.occurredAt).replace(' ', 'T')}:00`));
  const weights = sorted.map(point => point.weightGrams);
  let min = Math.min(...weights);
  let max = Math.max(...weights);
  if (min === max) { min -= 10; max += 10; }
  const span = max - min;
  min = Math.max(0, Math.floor(min - span * 0.1));
  max = Math.ceil(max + span * 0.1);
  const tMin = Math.min(...times);
  const tMax = Math.max(...times);
  const innerW = WIDTH - PAD.left - PAD.right;
  const innerH = HEIGHT - PAD.top - PAD.bottom;
  const mapped = sorted.map((point, index) => ({
    ...point,
    x: tMax === tMin ? PAD.left + innerW / 2
      : PAD.left + ((times[index] - tMin) / (tMax - tMin)) * innerW,
    y: PAD.top + (1 - (point.weightGrams - min) / (max - min)) * innerH,
  }));
  return {
    points: mapped,
    polyline: mapped.map(point => `${point.x.toFixed(1)},${point.y.toFixed(1)}`).join(' '),
    min,
    max,
  };
}

export default function WeightChart({ points, loading }: {
  points: WeightPoint[]; loading: boolean;
}) {
  const chart = weightChartGeometry(points);
  const intakePoint = chart.points.find(point => point.isIntake);
  return <section className="history-chart" aria-label="Gewichtskurve">
    <h4>Gewichtskurve</h4>
    {loading && chart.points.length === 0
      ? <p role="status">Gewichtskurve wird geladen …</p>
      : chart.points.length === 0
        ? <p>Noch keine Gewichtseinträge vorhanden.</p>
        : <>
          <svg viewBox={`0 0 ${WIDTH} ${HEIGHT}`} role="img"
            aria-label={`Gewichtskurve mit ${chart.points.length} Werten, `
              + `von ${chart.points[0].weightGrams} Gramm am ${formatWeightDateTime(chart.points[0].occurredAt)} `
              + `bis ${chart.points[chart.points.length - 1].weightGrams} Gramm am `
              + `${formatWeightDateTime(chart.points[chart.points.length - 1].occurredAt)}`
              + (intakePoint
                ? `, darunter Aufnahmegewicht ${intakePoint.weightGrams} Gramm am `
                  + `${formatWeightDateTime(intakePoint.occurredAt)}`
                : '')}>
            <line x1={PAD.left} y1={PAD.top} x2={PAD.left} y2={HEIGHT - PAD.bottom}
              className="history-chart-axis" />
            <line x1={PAD.left} y1={HEIGHT - PAD.bottom} x2={WIDTH - PAD.right}
              y2={HEIGHT - PAD.bottom} className="history-chart-axis" />
            <text x={PAD.left - 8} y={PAD.top + 4} textAnchor="end">{chart.max} g</text>
            <text x={PAD.left - 8} y={HEIGHT - PAD.bottom} textAnchor="end">{chart.min} g</text>
            <text x={PAD.left} y={HEIGHT - 12}>{formatWeightDate(chart.points[0].occurredAt)}</text>
            <text x={WIDTH - PAD.right} y={HEIGHT - 12} textAnchor="end">
              {formatWeightDate(chart.points[chart.points.length - 1].occurredAt)}
            </text>
            {chart.points.length > 1
              && <polyline points={chart.polyline} className="history-chart-line" />}
            {chart.points.map((point, index) => <circle key={index} cx={point.x} cy={point.y}
              r={point.isIntake ? 5 : 4}
              className={point.isIntake
                ? 'history-chart-point history-chart-point--intake'
                : 'history-chart-point'}>
              <title>{`${formatWeightDateTime(point.occurredAt)}: ${point.weightGrams} g`
                + (point.isIntake ? ' (Aufnahmegewicht)' : '')}</title>
            </circle>)}
          </svg>
          <details>
            <summary>Gewichtswerte als Liste</summary>
            <ul>
              {chart.points.map((point, index) => <li key={index}>
                {formatWeightDateTime(point.occurredAt)}: {point.weightGrams} g
                {point.isIntake ? ' (Aufnahmegewicht)' : ''}
              </li>)}
            </ul>
          </details>
        </>}
  </section>;
}
