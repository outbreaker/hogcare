export type WeightPoint = { occurredAt: string; weightGrams: number };

const WIDTH = 640;
const HEIGHT = 240;
const PAD = { left: 56, right: 16, top: 16, bottom: 36 };

export function formatWeightDate(value: string) {
  const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(value);
  return match ? `${match[3]}.${match[2]}.${match[1]}` : value;
}

/** Reine Kurven-Geometrie, testbar ohne DOM. Keine Schwellen/Farblogik. */
export function weightChartGeometry(points: WeightPoint[]) {
  const sorted = [...points]
    .filter(point => Number.isFinite(point.weightGrams))
    .sort((a, b) => a.occurredAt.localeCompare(b.occurredAt));
  if (sorted.length === 0) return { points: [], polyline: '', min: 0, max: 0 };
  const times = sorted.map(point => Date.parse(point.occurredAt.replace(' ', 'T')));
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
  return <section className="history-chart" aria-label="Gewichtskurve">
    <h4>Gewichtskurve</h4>
    {loading && chart.points.length === 0
      ? <p role="status">Gewichtskurve wird geladen …</p>
      : chart.points.length === 0
        ? <p>Noch keine Gewichtseinträge vorhanden.</p>
        : <>
          <svg viewBox={`0 0 ${WIDTH} ${HEIGHT}`} role="img"
            aria-label={`Gewichtskurve mit ${chart.points.length} Werten, `
              + `von ${chart.points[0].weightGrams} Gramm am ${formatWeightDate(chart.points[0].occurredAt)} `
              + `bis ${chart.points[chart.points.length - 1].weightGrams} Gramm am `
              + `${formatWeightDate(chart.points[chart.points.length - 1].occurredAt)}`}>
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
            {chart.points.map((point, index) => <circle key={index} cx={point.x} cy={point.y} r="4"
              className="history-chart-point">
              <title>{`${formatWeightDate(point.occurredAt)}: ${point.weightGrams} g`}</title>
            </circle>)}
          </svg>
          <details>
            <summary>Gewichtswerte als Liste</summary>
            <ul>
              {chart.points.map((point, index) => <li key={index}>
                {formatWeightDate(point.occurredAt)}: {point.weightGrams} g
              </li>)}
            </ul>
          </details>
        </>}
  </section>;
}
