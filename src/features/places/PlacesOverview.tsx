import { useEffect, useState } from 'react';
import './places.css';
import IconButton, { type ButtonDisplayMode } from '../../IconButton';

type PlaceCounts = { places: number; capacity: number; occupied: number; free: number };
type PlacesOverviewSummary = { innen: PlaceCounts; aussen: PlaceCounts; station: PlaceCounts };

/**
 * Einfache Platz-Info auf der Uebersicht (#243): nur Aggregate je
 * Kategorie, keine Personenliste. Sichtbar nur mit
 * places.view_summary (Admin/Stationsleitung/Stationspersonal,
 * Gate in App.tsx); das Backend prueft erneut und liefert
 * Paepplern (nur places.view_own) und Labor/Tierarzt keine
 * Aggregate. Persoenliche Plaetze zaehlen serverseitig nur mit
 * passender Paeppler-Rolle der Person.
 */
export default function PlacesOverview({ tenantId, buttonDisplayMode, onOpenPlaces }: {
  tenantId: number; buttonDisplayMode?: ButtonDisplayMode; onOpenPlaces: () => void;
}) {
  const [summary, setSummary] = useState<PlacesOverviewSummary | null>(null);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(true);
  async function load() {
    setLoading(true); setError('');
    try {
      const response = await fetch(`api/places.php?tenantId=${tenantId}&overview=1`);
      const body = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(body.error || 'Plätze konnten nicht geladen werden.');
      setSummary(body.overviewSummary as PlacesOverviewSummary);
    } catch (loadError) {
      setError(loadError instanceof Error ? loadError.message : 'Plätze konnten nicht geladen werden.');
    } finally { setLoading(false); }
  }
  useEffect(() => { void load(); }, [tenantId]);
  const categories = [
    { key: 'innen', label: 'Innenpäppler-Plätze' },
    { key: 'aussen', label: 'Außenpäppler-Plätze' },
    { key: 'station', label: 'Stationsplätze' },
  ] as const;
  return <section className="card places-overview" aria-labelledby="places-overview-title">
    <div className="places-overview-head">
      <h2 id="places-overview-title">Plätze frei / belegt</h2>
      <IconButton icon="open" label="Plätze ansehen" mode={buttonDisplayMode}
        onClick={onOpenPlaces} />
    </div>
    {loading && !summary && <p aria-live="polite">Plätze werden geladen …</p>}
    {error && <><p className="error" role="alert">{error}</p>
      <div className="places-overview-actions">
        <IconButton icon="retry" label="Erneut versuchen" mode={buttonDisplayMode}
          disabled={loading} onClick={() => void load()} />
      </div></>}
    {summary && <div className="places-overview-grid">
      {categories.map(({ key, label }) => {
        const counts = summary[key];
        return <article key={key} className="places-overview-card">
          <h3>{label}</h3>
          <p className="places-overview-counts">{counts.free} frei · {counts.occupied} belegt</p>
          <p>{counts.places} {counts.places === 1 ? 'Platz' : 'Plätze'} ·
            Kapazität {counts.capacity} gesamt
            {counts.capacity === 0 ? ' · Keine aktiven Plätze' : ''}</p>
          {counts.capacity > 0 && <span className="places-overview-bar" aria-hidden="true">
            <span className="places-overview-fill"
              style={{ width: `${Math.min(100, Math.round((counts.occupied / counts.capacity) * 100))}%` }} />
          </span>}
        </article>;
      })}
    </div>}
  </section>;
}
