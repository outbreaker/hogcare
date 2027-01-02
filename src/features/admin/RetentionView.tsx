import { useEffect, useState } from 'react';
import FormSheet from '../../FormSheet';
import IconButton, { type ButtonDisplayMode } from '../../IconButton';
import './admin.css';

// Datenschutz/Aufbewahrung (Issue #38) auf api/retention.php:
// nur mit privacy.retention sichtbar (Admin/Stationsleitung), der
// Server prueft erneut; Labor erhaelt 403 und nie Personendaten.
// Dry-Run zeigt nur Fallnummern/Zaehlwerte. Die echte Loeschung
// (action=delete_eligible) verarbeitet serverseitig unter Sperre nur
// Gruppen, deren Akten alle abgeschlossen und deren Fristen
// ueberschritten sind; sie braucht hier eine ausdrueckliche
// Bestaetigung mit Folgenhinweis im gemeinsamen FormSheet
// (#176 Scheibe 6, kein natives confirm()/dialog). Frist-Formular
// ebenfalls im FormSheet, Leseansicht zeigt die Ist-Frist.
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

export default function RetentionView({ tenantId, csrfToken, buttonDisplayMode }: {
  tenantId: number; csrfToken: string; buttonDisplayMode?: ButtonDisplayMode;
}) {
  const [data, setData] = useState<DryRun | null>(null);
  const [years, setYears] = useState('2');
  const [error, setError] = useState('');
  const [formError, setFormError] = useState('');
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState(false);
  const [editOpen, setEditOpen] = useState(false);
  const [deleteOpen, setDeleteOpen] = useState(false);

  async function load() {
    const r = await fetch(`api/retention.php?tenantId=${tenantId}`);
    const d = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(d.error || 'Aufbewahrung konnte nicht geladen werden.');
    setData(d); setYears(String(d.retentionYears));
  }
  useEffect(() => { load().catch(e => setError(e.message)); }, [tenantId]);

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

  function openEdit() {
    if (!data) return;
    setYears(String(data.retentionYears));
    setFormError(''); setNotice('');
    setEditOpen(true);
  }

  function closeEdit() {
    // Entwurf verwerfen: Leseansicht zeigt weiter die gespeicherte Frist.
    if (data) setYears(String(data.retentionYears));
    setFormError('');
    setEditOpen(false);
  }

  async function save(event: React.FormEvent) {
    event.preventDefault();
    if (busy) return;
    setBusy(true); setFormError(''); setNotice('');
    try {
      const d = await post({ retentionYears: Number(years) });
      setData(d); setYears(String(d.retentionYears));
      setEditOpen(false);
      setNotice('Frist wurde gespeichert.');
    } catch (e) { setFormError(e instanceof Error ? e.message : 'Speichern fehlgeschlagen.'); }
    finally { setBusy(false); }
  }

  async function deleteEligible() {
    if (busy) return;
    setBusy(true); setFormError(''); setNotice('');
    try {
      const d = await post({ action: 'delete_eligible' }) as Deletion;
      setData(d.summary); setYears(String(d.summary.retentionYears));
      setDeleteOpen(false);
      setNotice(retentionDeletionMessage(d));
    } catch (e) {
      // Fehler bleibt im Sheet sichtbar, damit die Bestätigung nicht
      // still auf der Seite dahinter landet.
      setFormError(e instanceof Error ? e.message : 'Löschen fehlgeschlagen.');
      // Stand ehrlich neu laden: bei einem Fehler wurde serverseitig
      // nichts teilweise geaendert, die Anzeige soll das zeigen.
      load().catch(() => {});
    } finally { setBusy(false); }
  }

  const eligibleKnown = data?.eligibleKnownContactCount ?? 0;
  const canDelete = !!data?.deletionEnabled
    && (data.eligibleGroupCount > 0 || eligibleKnown > 0);
  const editDirty = !!data
    && (years.trim() === '' || Number(years) !== data.retentionYears);

  // autoFocus: sichere Standardaktion im eingabefreien
  // Lösch-Sheet; im Frist-Sheet zieht das FormSheet den Fokus
  // danach ins Eingabefeld (#176 Scheibe 6 Review).
  const cancelButton = <IconButton icon="close"
    className="ghost form-sheet-cancel-action" mode={buttonDisplayMode}
    label="Abbrechen" autoFocus disabled={busy}
    onClick={event => {
      event.currentTarget.closest('.form-sheet')
        ?.querySelector<HTMLButtonElement>('.form-sheet-close')?.click();
    }} />;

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
    {data
      ? <div className="admin-actions">
          <span>Frist: <strong>{data.retentionYears} Jahre</strong> nach Abschlussjahr</span>
          <IconButton icon="edit" mode={buttonDisplayMode}
            label="Frist bearbeiten" onClick={openEdit} />
        </div>
      : (!error && <p>Aufbewahrung wird geladen …</p>)}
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
        <IconButton icon="trash" mode={buttonDisplayMode} disabled={busy}
          label="Löschfähige Personendaten endgültig löschen"
          visibleLabel="Personendaten löschen …"
          onClick={() => { setFormError(''); setNotice(''); setDeleteOpen(true); }} />
      </div>}
    </>}
    {editOpen && data && <FormSheet open title="Frist bearbeiten"
      dirty={editDirty} busy={busy} buttonDisplayMode={buttonDisplayMode}
      onClose={closeEdit}>
      <form onSubmit={save}>
        <label>Frist in Jahren nach Abschlussjahr
          <input type="number" min="0" max="30" value={years} disabled={busy}
            onChange={e => setYears(e.target.value)} required />
        </label>
        {formError && <p className="error" role="alert">{formError}</p>}
        <div className="form-sheet-actions">
          <IconButton type="submit" icon="save" mode={buttonDisplayMode}
            disabled={busy} label="Frist speichern" visibleLabel="Speichern" />
          {cancelButton}
        </div>
      </form>
    </FormSheet>}
    {deleteOpen && data && <FormSheet open
      title="Personendaten endgültig löschen?" dirty={false} busy={busy}
      buttonDisplayMode={buttonDisplayMode}
      onClose={() => { setFormError(''); setDeleteOpen(false); }}>
      <p>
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
      {formError && <p className="error" role="alert">{formError}</p>}
      <div className="form-sheet-actions">
        <IconButton icon="trash" mode={buttonDisplayMode} alwaysText
          disabled={busy} label="Endgültig löschen"
          visibleLabel="Endgültig löschen"
          onClick={() => void deleteEligible()} />
        {cancelButton}
      </div>
    </FormSheet>}
  </section>;
}
