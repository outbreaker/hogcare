import { useEffect, useRef, useState } from 'react';
import './admin.css';

// Datenschutz/Aufbewahrung (Issue #38) auf api/retention.php:
// nur mit privacy.retention sichtbar (Admin/Stationsleitung), der
// Server prueft erneut; Labor erhaelt 403 und nie Personendaten.
// Dry-Run zeigt nur Fallnummern/Zaehlwerte. Die echte Loeschung
// (action=delete_eligible) verarbeitet serverseitig unter Sperre nur
// Gruppen, deren Akten alle abgeschlossen und deren Fristen
// ueberschritten sind; sie braucht hier eine ausdrueckliche
// Bestaetigung mit Folgenhinweis (kein natives confirm()).
type DryRun = {
  retentionYears: number; deletionEnabled: boolean;
  groupCount: number; caseCount: number;
  eligibleGroupCount: number; eligibleCaseCount: number;
  blockedOpenGroupCount: number; blockedRetentionGroupCount: number;
  ambiguousNameGroupCount: number; blockedAmbiguousGroupCount: number;
  // Verwaiste bekannte Kontakte (#177) ohne Fall-Referenz, fristfaehig.
  eligibleKnownContactCount?: number;
  eligible: { type: 'finder' | 'contact' | 'finder_contact' | 'delivered_by'; caseNumbers: string[]; caseCount: number }[];
};
type Deletion = {
  deletedGroupCount: number; deletedCaseCount: number;
  finderGroupCount: number; contactGroupCount: number;
  finderContactGroupCount: number; deliveredByGroupCount: number;
  knownContactDeletedCount?: number;
  summary: DryRun;
};

export function retentionDeletionMessage(result: Deletion): string {
  const known = result.knownContactDeletedCount ?? 0;
  if (result.deletedGroupCount === 0 && known === 0) {
    return 'Es gab keine löschfähigen Gruppen mehr; es wurde nichts verändert.';
  }
  const knownText = known === 1
    ? '1 verwaister bekannter Kontakt gelöscht'
    : `${known} verwaiste bekannte Kontakte gelöscht`;
  if (result.deletedGroupCount === 0) {
    return `${knownText}. Die Akten selbst bleiben bestehen.`;
  }
  const groups = result.deletedGroupCount === 1
    ? '1 Personen-Gruppe' : `${result.deletedGroupCount} Personen-Gruppen`;
  const cases = result.deletedCaseCount === 1
    ? '1 Akte' : `${result.deletedCaseCount} Akten`;
  return `${groups} in ${cases} gelöscht bzw. anonymisiert `
    + `(${result.finderGroupCount} Finder, ${result.contactGroupCount} Kontaktperson, `
    + `${result.finderContactGroupCount} Kontakt, ${result.deliveredByGroupCount} Überbringer)`
    + (known > 0 ? `, ${knownText}` : '')
    + '. Die Akten selbst bleiben bestehen.';
}

export default function RetentionView({ tenantId, csrfToken }: { tenantId: number; csrfToken: string }) {
  const [data, setData] = useState<DryRun | null>(null);
  const [years, setYears] = useState('2');
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState(false);
  const [confirmDelete, setConfirmDelete] = useState(false);
  const dialogRef = useRef<HTMLDialogElement>(null);
  const cancelButtonRef = useRef<HTMLButtonElement>(null);

  async function load() {
    const r = await fetch(`api/retention.php?tenantId=${tenantId}`);
    const d = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(d.error || 'Aufbewahrung konnte nicht geladen werden.');
    setData(d); setYears(String(d.retentionYears));
  }
  useEffect(() => { load().catch(e => setError(e.message)); }, [tenantId]);

  useEffect(() => {
    if (confirmDelete) {
      dialogRef.current?.showModal();
      // Sichere Standardaktion fokussieren, damit Enter/Space nicht
      // versehentlich die endgueltige Loeschung ausloest.
      cancelButtonRef.current?.focus();
    } else if (dialogRef.current?.open) {
      dialogRef.current.close();
    }
  }, [confirmDelete]);

  async function post(body: Record<string, unknown>) {
    const r = await fetch('api/retention.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-HogCare-Request': '1', 'X-CSRF-Token': csrfToken },
      body: JSON.stringify({ tenantId, ...body }),
    });
    const d = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(d.error || 'Speichern fehlgeschlagen.');
    return d;
  }

  async function save(event: React.FormEvent) {
    event.preventDefault(); setBusy(true); setError(''); setNotice('');
    try {
      const d = await post({ retentionYears: Number(years) });
      setData(d);
    } catch (e) { setError(e instanceof Error ? e.message : 'Speichern fehlgeschlagen.'); }
    finally { setBusy(false); }
  }

  async function deleteEligible() {
    setConfirmDelete(false); setBusy(true); setError(''); setNotice('');
    try {
      const d = await post({ action: 'delete_eligible' }) as Deletion;
      setData(d.summary); setYears(String(d.summary.retentionYears));
      setNotice(retentionDeletionMessage(d));
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Löschen fehlgeschlagen.');
      // Stand ehrlich neu laden: bei einem Fehler wurde serverseitig
      // nichts teilweise geaendert, die Anzeige soll das zeigen.
      load().catch(() => {});
    } finally { setBusy(false); }
  }

  const eligibleKnown = data?.eligibleKnownContactCount ?? 0;
  const canDelete = !!data?.deletionEnabled
    && (data.eligibleGroupCount > 0 || eligibleKnown > 0);

  return <section className="card admin-retention">
    <h2>Datenschutz / Aufbewahrung</h2>
    <p>Finder- und Kontaktdaten werden aktenübergreifend betrachtet. Löschfähig ist eine
      Person erst, wenn alle verknüpften Akten abgeschlossen sind und die Frist nach dem
      Abschlussjahr überschritten ist. Offene Akten und mehrdeutige Gruppen ohne eindeutige
      E-Mail/Telefonnummer werden nie automatisch gelöscht; Ausnahme sind strukturierte
      Kontakt-/Überbringer-Angaben ohne starken Schlüssel an einer abgelaufenen Akte, die
      unabhängig von der Finder-Gruppe bereinigt werden. Die Vorschau (Dry-Run) löscht
      nichts; erst die bestätigte Löschung entfernt die Personendaten der löschfähigen
      Gruppen endgültig. Die Akten selbst bleiben bestehen.</p>
    {error && <p role="alert">{error}</p>}
    {notice && <p role="status">{notice}</p>}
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
        {data.blockedAmbiguousGroupCount} mehrdeutig/manuelle Prüfung ({data.ambiguousNameGroupCount} ohne starke Identität) ·{' '}
        {eligibleKnown} verwaiste bekannte Kontakte löschfähig</p>
      {data.eligible.length > 0 && <ul className="rows">
        {data.eligible.map((g, i) => <li key={i}>
          <strong>{g.caseNumbers.join(', ')}</strong>
          <span>{{ finder: 'Finder', contact: 'Kontaktperson',
            finder_contact: 'Kontakt', delivered_by: 'Überbringer' }[g.type]} · löschfähig</span>
        </li>)}
      </ul>}
      {canDelete && <div className="admin-retention-actions">
        <button type="button" disabled={busy}
          onClick={() => { setError(''); setNotice(''); setConfirmDelete(true); }}>
          Löschfähige Personendaten endgültig löschen …
        </button>
      </div>}
    </>}
    {confirmDelete && data && <dialog ref={dialogRef} className="admin-dialog"
      aria-labelledby="admin-retention-dialog-title"
      aria-describedby="admin-retention-dialog-description"
      onCancel={event => { event.preventDefault(); setConfirmDelete(false); }}
      onClose={() => setConfirmDelete(false)}>
      <h2 id="admin-retention-dialog-title">Personendaten endgültig löschen?</h2>
      <p id="admin-retention-dialog-description">
        Alle aktuell löschfähigen Personen-Gruppen werden endgültig gelöscht
        bzw. anonymisiert: Kontaktpersonen werden entfernt, Finder-Name,
        Fundort, Kontakt und Überbringer werden anonymisiert. Auch
        fristfähige verwaiste bekannte Kontakte ohne Fall-Referenz werden
        endgültig gelöscht.
        Das lässt sich nicht rückgängig machen. Die Akten, ihr Verlauf und das
        Audit-Log bleiben bestehen; im Audit stehen nur Zählwerte, keine
        Personendaten. Gruppen mit offenen Akten, laufender Frist oder
        mehrdeutiger Identität bleiben unverändert, außer strukturierten
        Kontakt-/Überbringer-Angaben ohne starken Schlüssel an einer
        abgelaufenen Akte. Der Server prüft die
        Löschfähigkeit beim Lauf erneut; die Anzahl kann sich seit der
        Vorschau geändert haben.
      </p>
      <div className="admin-actions">
        <button type="button" ref={cancelButtonRef}
          onClick={() => setConfirmDelete(false)}>
          Abbrechen
        </button>
        <button type="button" disabled={busy} onClick={() => void deleteEligible()}>
          Endgültig löschen
        </button>
      </div>
    </dialog>}
  </section>;
}
