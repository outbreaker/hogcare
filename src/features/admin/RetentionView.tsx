import { useEffect, useState } from 'react';

type DryRun = {
  retentionYears: number; groupCount: number; caseCount: number;
  eligibleGroupCount: number; eligibleCaseCount: number;
  blockedOpenGroupCount: number; blockedRetentionGroupCount: number;
  ambiguousNameGroupCount: number; blockedAmbiguousGroupCount: number;
  eligible: { caseNumbers: string[]; caseCount: number }[];
};

export default function RetentionView({ tenantId, csrfToken }: { tenantId: number; csrfToken: string }) {
  const [data, setData] = useState<DryRun | null>(null);
  const [years, setYears] = useState('2');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  async function load() {
    const r = await fetch(`api/retention.php?tenantId=${tenantId}`);
    const d = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(d.error || 'Retention konnte nicht geladen werden.');
    setData(d); setYears(String(d.retentionYears));
  }
  useEffect(() => { load().catch(e => setError(e.message)); }, [tenantId]);

  async function save(event: React.FormEvent) {
    event.preventDefault(); setBusy(true); setError('');
    try {
      const r = await fetch('api/retention.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-HogCare-Request': '1', 'X-CSRF-Token': csrfToken },
        body: JSON.stringify({ tenantId, retentionYears: Number(years) }),
      });
      const d = await r.json().catch(() => ({}));
      if (!r.ok) throw new Error(d.error || 'Speichern fehlgeschlagen.');
      setData(d);
    } catch (e) { setError(e instanceof Error ? e.message : 'Speichern fehlgeschlagen.'); }
    finally { setBusy(false); }
  }

  return <section className="card">
    <h2>Datenschutz / Aufbewahrung</h2>
    <p>Finder- und Kontaktdaten werden aktenübergreifend betrachtet. Löschfähig ist eine
      Person erst, wenn alle verknüpften Akten abgeschlossen sind und die Frist nach dem
      Abschlussjahr überschritten ist. Dies ist nur ein Dry-Run, es wird nichts gelöscht.</p>
    {error && <p role="alert">{error}</p>}
    <form onSubmit={save}>
      <label>Frist in Jahren nach Abschlussjahr
        <input type="number" min="0" max="30" value={years}
          onChange={e => setYears(e.target.value)} required />
      </label>
      <button type="submit" disabled={busy}>Frist speichern</button>
    </form>
    {data && <>
      <p>{data.groupCount} Personen-Gruppen in {data.caseCount} Akten ·{' '}
        {data.eligibleGroupCount} löschfähig ({data.eligibleCaseCount} Akten) ·{' '}
        {data.blockedOpenGroupCount} durch offene Akten blockiert ·{' '}
        {data.blockedRetentionGroupCount} noch in Frist ·{' '}
        {data.blockedAmbiguousGroupCount} mehrdeutig/manuelle Prüfung ({data.ambiguousNameGroupCount} ohne starke Identität)</p>
      {data.eligible.length > 0 && <ul className="rows">
        {data.eligible.map((g, i) => <li key={i}>
          <strong>{g.caseNumbers.join(', ')}</strong><span>löschfähig (Dry-Run)</span>
        </li>)}
      </ul>}
    </>}
  </section>;
}
