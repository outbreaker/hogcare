import { useEffect, useState } from 'react';
type Health = { status: string; app: string; tenant: string };
export default function App() {
  const [health, setHealth] = useState<Health | null>(null);
  const [error, setError] = useState('');
  useEffect(() => {
    fetch('api/health.php').then(r => { if (!r.ok) throw new Error('API nicht erreichbar'); return r.json(); })
      .then(setHealth).catch(() => setError('Die Demo-API ist gerade nicht erreichbar.'));
  }, []);
  return <main>
    <header><p className="eyebrow">HogCare</p><h1>Demo e.V.</h1><p>Grundgerüst für die Igelstations-Verwaltung. Fachfunktionen folgen in den nächsten Issues.</p></header>
    <section aria-live="polite">
      <h2>Systemstatus</h2>
      {health ? <p className="ok">Bereit: {health.app} für {health.tenant} ({health.status})</p> : error ? <p className="error">{error}</p> : <p>Prüfe Verbindung …</p>}
    </section>
    <section><h2>Nächste Schritte</h2><ul><li>Auth und Rollen</li><li>Teams und Zuweisungen</li><li>Fallakte und Tagesliste</li></ul></section>
  </main>;
}
