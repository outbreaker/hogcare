import { useEffect, useRef, useState } from 'react';
import { formatGermanDateTimeMedium } from '../../date-time';
import { ContactEditor, emptyContactPerson, type ContactPerson } from './ContactEditor';
import IconButton, { type ButtonDisplayMode } from '../../IconButton';
import FormSheet from '../../FormSheet';
import { CASE_CLOSE_OPEN_EVENT, CASE_REOPEN_OPEN_EVENT } from './case-navigation.js';

export type CasePersonDetails = {
  name: string | null; street: string | null; postalCode: string | null;
  city: string | null; phone: string | null; mobile: string | null;
  email: string | null; relationship: string | null; note: string | null;
};
export type CaseFinder = {
  name: string; findLocation: string; contact: string | null; deliveredBy: string | null;
  contactDetails?: CasePersonDetails | null;
  deliveredByDetails?: CasePersonDetails | null;
};

function personLines(person: CasePersonDetails): string[] {
  return [person.name, person.relationship, person.street,
    [person.postalCode, person.city].filter(Boolean).join(' ') || null,
    person.phone, person.mobile, person.email, person.note]
    .filter((value): value is string => Boolean(value));
}

// Legacy-Freitext und strukturierte Angaben koennen nebeneinander
// bestehen (Alt-/Seed-Daten): beide anzeigen statt den Legacy-Wert
// hinter den strukturierten Angaben zu verstecken (Copilot #175).
// Exakt gleiche Zeile nur einmal zeigen.
function contactLines(legacy: string | null,
  details: CasePersonDetails | null | undefined): string[] {
  const lines = details ? personLines(details) : [];
  if (legacy && !lines.includes(legacy)) lines.push(legacy);
  return lines;
}
export type MasterDataValues = {
  animalName?: string | null;
  intakeReason: string | null; weightGrams: number | null;
  sex: string | null; ageClass: string | null;
  condition: string | null; notes: string | null;
};
export type MasterDataChange = {
  id: number | null; kind: string;
  changedFields: string[]; reason: string; actorName: string | null; createdAt: string;
  previousValues: MasterDataValues | null; newValues: MasterDataValues | null;
  resultVersion: number | null; rolledBackChangeId: number | null;
  canRollback: boolean;
};
export type ClosureType = { key: string; label: string };
export type CaseMasterData = {
  status: 'aktiv' | 'abgeschlossen';
  closureLabel: string | null; closedAt: string | null; closedByName: string | null;
  closureNote: string | null;
  releaseRequestedAt: string | null; releaseRequestedByName: string | null;
  animalName?: string | null;
  intakeReason: string | null; weightGrams: number | null;
  sex: string | null; ageClass: string | null;
  condition: string | null; notes: string | null;
  canClose: boolean; canReopen: boolean; canEditMasterData: boolean; canMarkRelease: boolean;
  masterDataVersion: number;
  finder?: CaseFinder;
  contactPerson?: (CasePersonDetails & { knownContactId?: number | null }) | null;
  masterDataChanges?: MasterDataChange[];
};

const FIELD_LABELS: Record<string, string> = {
  animalName: 'Tiername', intakeReason: 'Aufnahmegrund', weightGrams: 'Gewicht', sex: 'Geschlecht',
  ageClass: 'Alter', condition: 'Zustand', notes: 'Notizen',
};

const MASTER_VALUE_LABELS: Record<string, string> = {
  adult: 'Ausgewachsen', juvenile: 'Jungtier', young: 'Jungtier',
  baby: 'Baby', male: 'Männlich', female: 'Weiblich',
  maennlich: 'Männlich', weiblich: 'Weiblich', unbekannt: 'Unbekannt',
};
export function germanMasterDisplay(value: string | null) {
  if (!value) return value;
  return MASTER_VALUE_LABELS[value.trim().toLowerCase()] ?? value;
}
function formatMasterValue(field: string, value: string | number | null) {
  if (value === null || value === '') return '—';
  if (field === 'weightGrams') return `${value} g`;
  return (field === 'sex' || field === 'ageClass')
    ? germanMasterDisplay(String(value)) : String(value);
}

const formatDateTime = (value: string | null) =>
  formatGermanDateTimeMedium(value, value ?? '');

export function CaseMasterDataSection({ tenantId, caseId, detail, closureTypes,
  csrfToken, onCsrfToken, onChanged, buttonDisplayMode }: {
  tenantId: number; caseId: number; detail: CaseMasterData;
  closureTypes: ClosureType[]; csrfToken: string;
  buttonDisplayMode?: ButtonDisplayMode;
  onCsrfToken: (token: string) => void; onChanged: () => void;
}) {
  const [animalName, setAnimalName] = useState(detail.animalName ?? '');
  const [intakeReason, setIntakeReason] = useState(detail.intakeReason ?? '');
  const [weightGrams, setWeightGrams] = useState(
    detail.weightGrams === null ? '' : String(detail.weightGrams));
  const [sex, setSex] = useState(detail.sex ?? '');
  const [ageClass, setAgeClass] = useState(detail.ageClass ?? '');
  const [condition, setCondition] = useState(detail.condition ?? '');
  const [notes, setNotes] = useState(detail.notes ?? '');
  const [reason, setReason] = useState('');
  const [closureType, setClosureType] = useState('');
  const [closureNote, setClosureNote] = useState('');
  const [closureConfirmed, setClosureConfirmed] = useState(false);
  const [reopenConfirmed, setReopenConfirmed] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [rollbackChangeId, setRollbackChangeId] = useState<number | null>(null);
  const [contactEditorOpen, setContactEditorOpen] = useState(false);
  const [savedContact, setSavedContact] = useState<ContactPerson | null>(null);
  const contactPerson: ContactPerson | null = savedContact ?? (detail.contactPerson ? {
    ...emptyContactPerson(),
    ...Object.fromEntries(Object.entries(detail.contactPerson)
      .map(([k, v]) => [k, v ?? ''])),
    knownContactId: detail.contactPerson.knownContactId ?? null,
  } as ContactPerson : null);
  async function persistContactPerson(value: ContactPerson | null) {
    const method = value === null ? 'DELETE' : 'PUT';
    const url = method === 'DELETE'
      ? `api/case-contacts.php?tenantId=${tenantId}&caseId=${caseId}` : 'api/case-contacts.php';
    const request = (token: string) => fetch(url, {
      method,
      headers: { 'Content-Type': 'application/json', 'X-HogCare-Request': '1', 'X-CSRF-Token': token },
      ...(value === null ? {} : { body: JSON.stringify({ tenantId, caseId, contact: value }) }),
    });
    let response = await request(csrfToken);
    let data = await response.json().catch(() => ({}));
    if (response.status === 403 && data.code === 'csrf_invalid') {
      const me = await fetch('api/me.php');
      const fresh = me.ok ? await me.json().catch(() => null) : null;
      if (fresh?.csrfToken) { onCsrfToken(fresh.csrfToken); response = await request(fresh.csrfToken); data = await response.json().catch(() => ({})); }
    }
    if (!response.ok) throw new Error(data.error || 'Kontaktperson konnte nicht gespeichert werden.');
    setSavedContact(data.contactPerson ? {
      ...emptyContactPerson(),
      ...Object.fromEntries(Object.entries(data.contactPerson).map(([k, v]) => [k, v ?? ''])),
      knownContactId: data.contactPerson.knownContactId ?? null,
    } as ContactPerson : null);
    setNotice('Kontaktperson gespeichert.');
    onChanged();
  }
  const [rollbackReason, setRollbackReason] = useState('');
  const rollbackButtons = useRef(new Map<number, HTMLButtonElement>());
  // Bearbeiten/Erfassen im FormSheet-Overlay (#185, Muster #176)
  // statt dauerhafter Inline-Formulare. Der Kontaktperson-Editor
  // bleibt unveraendert.
  const [sheet, setSheet] = useState<'edit' | 'rollback' | 'close' | 'reopen' | 'release' | null>(null);
  const [initialEdit, setInitialEdit] = useState('');
  const pendingRollbackFocus = useRef<number | null>(null);

  // Nach Reload (Erfolg/409) steht die Historie neu im DOM; Fokus
  // dann auf den zugehoerigen Wiederherstellen-Button zurueckgeben
  // statt ihn auf <body> fallen zu lassen.
  useEffect(() => {
    if (pendingRollbackFocus.current !== null) {
      rollbackButtons.current.get(pendingRollbackFocus.current)?.focus();
      pendingRollbackFocus.current = null;
    }
  }, [detail.masterDataVersion, detail.masterDataChanges]);

  function closeRollback(changeId: number) {
    setRollbackChangeId(null); setRollbackReason('');
    setSheet(previous => previous === 'rollback' ? null : previous);
    pendingRollbackFocus.current = changeId;
    rollbackButtons.current.get(changeId)?.focus();
    // Ohne folgenden Reload (Abbrechen) darf der gemerkte Fokus
    // nicht spaeter unvermittelt zurueckspringen.
    setTimeout(() => {
      if (pendingRollbackFocus.current === changeId) pendingRollbackFocus.current = null;
    }, 3000);
  }

  useEffect(() => {
    // Offenes Formular nicht durch einen Reload mit dem neuen Stand
    // ueberschreiben (Entwurf erhalten); erneutes Oeffnen laedt frisch.
    if (sheet) return;
     setAnimalName(detail.animalName ?? '');
    setIntakeReason(detail.intakeReason ?? '');
    setWeightGrams(detail.weightGrams === null ? '' : String(detail.weightGrams));
    setSex(detail.sex ?? '');
    setAgeClass(detail.ageClass ?? '');
    setCondition(detail.condition ?? '');
    setNotes(detail.notes ?? '');
  }, [detail.masterDataVersion, detail.animalName, detail.intakeReason,
      detail.weightGrams,
    detail.sex, detail.ageClass, detail.condition, detail.notes, sheet]);

  async function post(payload: Record<string, unknown>, success: string,
    onConflict?: () => void) {
    setBusy(true); setError(''); setNotice('');
    const request = (token: string) => fetch('api/case-assignments.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-HogCare-Request': '1',
        'X-CSRF-Token': token },
      body: JSON.stringify({ tenantId, caseId, ...payload }),
    });
    try {
      let response = await request(csrfToken);
      let body = await response.json().catch(() => ({}));
      if (response.status === 403 && body.code === 'csrf_invalid') {
        const me = await fetch('api/me.php');
        const fresh = await me.json().catch(() => ({}));
        if (me.ok && fresh.csrfToken) {
          onCsrfToken(fresh.csrfToken);
          response = await request(fresh.csrfToken);
          body = await response.json().catch(() => ({}));
        }
      }
      if (!response.ok) {
        const failure = new Error(body.error || 'Die Aktion konnte nicht ausgeführt werden.');
        (failure as Error & { code?: string; status?: number }).code = body.code;
        (failure as Error & { code?: string; status?: number }).status = response.status;
        throw failure;
      }
      setNotice(success);
      onChanged();
      return true;
    } catch (postError) {
      setError(postError instanceof Error ? postError.message
        : 'Die Aktion konnte nicht ausgeführt werden.');
      const code = (postError as Error & { code?: string }).code;
      const status = (postError as Error & { status?: number }).status;
      // 409: Formularstand ist veraltet; Aufrufer schliesst sein
      // Formular, damit nicht gegen die neue Version weitergesendet
      // wird. Danach frischen Stand laden.
      if (status === 409) onConflict?.();
      if (code === 'master_data_changed' || code === 'case_closed' || code === 'case_active') onChanged();
      return false;
    } finally { setBusy(false); }
  }

  function openEdit() {
    const values = [detail.intakeReason ?? '',
      detail.weightGrams === null ? '' : String(detail.weightGrams),
      detail.sex ?? '', detail.ageClass ?? '', detail.condition ?? '',
      detail.notes ?? '', ''];
    setIntakeReason(values[0]); setWeightGrams(values[1]); setSex(values[2]);
    setAgeClass(values[3]); setCondition(values[4]); setNotes(values[5]);
    setReason('');
    setInitialEdit(JSON.stringify(values));
    setError(''); setNotice(''); setSheet('edit');
  }
  // Menüband „Fall abschließen“ im Kartenkopf (#162): öffnet
  // dasselbe Abschluss-Formular wie der Button unten, nur für
  // genau diesen Fall/Verein, nur aktiv mit serverseitigem
  // canClose und nie über ein offenes Formular hinweg (Entwurf
  // wird nicht ersetzt). Die API prüft den Abschluss erneut.
  useEffect(() => {
    const onOpen = (event: Event) => {
      const detailEvent = (event as CustomEvent<{ tenantId?: unknown; caseId?: unknown }>).detail;
      if (detailEvent?.tenantId !== tenantId || detailEvent?.caseId !== caseId) return;
      if (detail.status === 'abgeschlossen' || !detail.canClose || sheet || busy
        || contactEditorOpen) return;
      openSheet('close');
    };
    const onReopen = (event: Event) => {
      const detailEvent = (event as CustomEvent<{ tenantId?: unknown; caseId?: unknown }>).detail;
      if (detailEvent?.tenantId !== tenantId || detailEvent?.caseId !== caseId) return;
      if (detail.status !== 'abgeschlossen' || !detail.canReopen || sheet || busy
        || contactEditorOpen) return;
      openSheet('reopen');
    };
    window.addEventListener(CASE_CLOSE_OPEN_EVENT, onOpen);
    window.addEventListener(CASE_REOPEN_OPEN_EVENT, onReopen);
    return () => {
      window.removeEventListener(CASE_CLOSE_OPEN_EVENT, onOpen);
      window.removeEventListener(CASE_REOPEN_OPEN_EVENT, onReopen);
    };
    // openSheet liest nur Setter, kein eigener Trigger nötig.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [tenantId, caseId, detail.status, detail.canClose, detail.canReopen, sheet, busy,
    contactEditorOpen]);

  function openSheet(next: 'close' | 'reopen' | 'release') {
    if (next === 'close') {
      setClosureType(''); setClosureNote(''); setClosureConfirmed(false);
    }
    if (next === 'reopen') setReopenConfirmed(false);
    setError(''); setNotice(''); setSheet(next);
  }
  const cancelButton = <IconButton icon="close" label="Abbrechen"
    mode={buttonDisplayMode} className="ghost form-sheet-cancel-action"
    disabled={busy}
    onClick={event => {
      event.currentTarget.closest('.form-sheet')
        ?.querySelector<HTMLButtonElement>('.form-sheet-close')?.click();
    }} />;

  const closed = detail.status === 'abgeschlossen';
  // #261: Kontaktperson nur mit Stammdaten-Recht bearbeiten
  // (Admin/Stationsleitung/Stationspersonal, serverseitig geprueft).
  // Paeppler sehen eine vorhandene Kontaktperson nur lesend; ohne
  // Kontaktperson gibt es fuer sie keine Karte und keinen Leertext.
  const canEditContact = !closed && detail.canEditMasterData;
  const contact = detail.finder
    ? contactLines(detail.finder.contact, detail.finder.contactDetails) : [];
  const deliveredBy = detail.finder
    ? contactLines(detail.finder.deliveredBy, detail.finder.deliveredByDetails) : [];
  return <section className="cases-master-data" aria-label="Stammdaten und Abschluss">
    <h3>Stammdaten und Abschluss</h3>
    {error && !sheet && <p className="error" role="alert">{error}</p>}
    {notice && <p role="status">{notice}</p>}

    {detail.finder && <div className="cases-master-block">
      <h4>Aufnahme und Fundort</h4>
      <dl className="cases-detail">
        <div><dt>Finder</dt><dd>{detail.finder.name}</dd></div>
        <div><dt>Fundort</dt><dd>{detail.finder.findLocation}</dd></div>
        {contact.length > 0 && <div><dt>Kontakt</dt><dd>{contact.map(
          (line, index) => <span key={index}>{index > 0 && <br />}{line}</span>)}</dd></div>}
        {deliveredBy.length > 0 && <div><dt>Überbringer</dt><dd>{deliveredBy.map(
          (line, index) => <span key={index}>{index > 0 && <br />}{line}</span>)}</dd></div>}
      </dl>
    </div>}

    {detail.finder && (contactPerson || canEditContact) && <div className="cases-master-block">
      <h4>Kontaktperson</h4>
      {contactPerson
        ? <p>{[contactPerson.name, contactPerson.city, contactPerson.phone || contactPerson.mobile, contactPerson.email].filter(Boolean).join(' · ') || 'Kontaktperson gespeichert.'}</p>
        : <p>Keine Kontaktperson gespeichert.</p>}
      {canEditContact && <div className="cases-contact-actions">
        <IconButton icon={contactPerson ? 'edit' : 'person-plus'} className="ghost"
          label={contactPerson ? 'Kontaktperson bearbeiten' : 'Kontaktperson hinzufügen'}
          visibleLabel={contactPerson ? 'Bearbeiten' : 'Kontaktperson hinzufügen'}
          mode={buttonDisplayMode} disabled={busy}
          onClick={() => setContactEditorOpen(true)} />
        {contactPerson && <IconButton icon="trash" className="ghost"
          label="Kontaktperson entfernen" visibleLabel="Entfernen"
          mode={buttonDisplayMode} disabled={busy}
          onClick={() => { void persistContactPerson(null).catch(e => setError(e instanceof Error ? e.message : 'Entfernen fehlgeschlagen.')); }} />}
      </div>}
      {canEditContact && <ContactEditor open={contactEditorOpen} label="Kontaktperson"
        initialValue={contactPerson} tenantId={tenantId} caseId={caseId}
        csrfToken={csrfToken} onCsrfToken={onCsrfToken} buttonDisplayMode={buttonDisplayMode}
        onCancel={() => setContactEditorOpen(false)}
        onSave={persistContactPerson} />}
    </div>}

    <dl className="cases-detail">
      {detail.animalName && <div><dt>Tiername</dt><dd>{detail.animalName}</dd></div>}
      {detail.sex && <div><dt>Geschlecht</dt><dd>{germanMasterDisplay(detail.sex)}</dd></div>}
      {detail.ageClass && <div><dt>Alter</dt><dd>{germanMasterDisplay(detail.ageClass)}</dd></div>}
      {detail.releaseRequestedAt && <div><dt>Auswilderung markiert</dt>
        <dd>{formatDateTime(detail.releaseRequestedAt)}
          {detail.releaseRequestedByName ? ` · ${detail.releaseRequestedByName}` : ''}
          {!closed ? ' · wartet auf Abschluss durch die Station' : ''}</dd></div>}
      {closed && <div><dt>Abgeschlossen</dt>
        <dd>{detail.closureLabel ?? 'Abschluss'}
          {detail.closedAt ? ` · ${formatDateTime(detail.closedAt)}` : ''}
          {detail.closedByName ? ` · ${detail.closedByName}` : ''}</dd></div>}
      {closed && detail.closureNote && <div><dt>Abschlussnotiz</dt><dd>{detail.closureNote}</dd></div>}
    </dl>

    {!closed && detail.canMarkRelease && <div className="cases-assignment-actions">
      <button type="button" disabled={busy} onClick={() => openSheet('release')}>
        Auswilderung markieren</button>
    </div>}
    {!closed && detail.canMarkRelease && sheet === 'release' &&
    <FormSheet open title="Auswilderung markieren" dirty={false} busy={busy}
      buttonDisplayMode={buttonDisplayMode} onClose={() => { setSheet(null); setError(''); }}>
    <form className="cases-master-form"
      onSubmit={event => {
        event.preventDefault();
        // 409 (z. B. case_closed): Sheet-State zurücksetzen, damit
        // der Fehler außerhalb sichtbar wird statt hinter dem
        // durch den Reload geschlossenen Sheet zu verschwinden.
        void post({ action: 'markRelease' },
          'Auswilderung markiert. Der Fall bleibt aktiv, bis die Station ihn abschließt.',
          () => setSheet(null))
          .then(saved => { if (saved) setSheet(null); });
      }}>
      <p>Die Auswilderung wurde durchgeführt. Die Station schließt den Fall danach ab.</p>
      {error && <p className="error" role="alert">{error}</p>}
      <div className="form-sheet-actions">
        <IconButton icon="check" type="submit" mode={buttonDisplayMode} disabled={busy}
          label="Auswilderung durchgeführt markieren" />
        {cancelButton}
      </div>
    </form></FormSheet>}

    {!closed && detail.canEditMasterData && <div className="cases-assignment-actions">
      <button type="button" disabled={busy} onClick={openEdit}>
        Stammdaten bearbeiten</button>
    </div>}
    {!closed && detail.canEditMasterData && sheet === 'edit' &&
    <FormSheet open title="Stammdaten bearbeiten"
      subtitle="Fallnummer, Station, Aufnahmezeit und Finder-Angaben bleiben unverändert."
      dirty={JSON.stringify([intakeReason, weightGrams, sex, ageClass,
        condition, notes, reason]) !== initialEdit}
      busy={busy} buttonDisplayMode={buttonDisplayMode} onClose={() => { setSheet(null); setError(''); }}>
    <form className="cases-master-form"
      onSubmit={event => {
        event.preventDefault();
        const weight = weightGrams.trim();
        if (weight && !/^\d+$/.test(weight)) {
          setError('Gewicht muss eine ganze Zahl in Gramm sein.'); return;
        }
        if (!reason.trim()) { setError('Änderungsgrund ist ein Pflichtfeld.'); return; }
        const unchanged = (animalName.trim() || null) === (detail.animalName ?? null)
          && (intakeReason.trim() || null) === detail.intakeReason
          && (weight ? Number(weight) : null) === detail.weightGrams
          && (sex.trim() || null) === detail.sex
          && (ageClass.trim() || null) === detail.ageClass
          && (condition.trim() || null) === detail.condition
          && (notes.trim() || null) === detail.notes;
        if (unchanged) { setError('Es wurden keine Stammdaten geändert.'); return; }
        void post({
          action: 'updateMasterData',
          expectedVersion: detail.masterDataVersion,
          reason: reason.trim(),
          fields: {
            animalName: animalName.trim() || null,
            intakeReason: intakeReason.trim() || null,
            weightGrams: weight ? Number(weight) : null,
            sex: sex.trim() || null,
            ageClass: ageClass.trim() || null,
            condition: condition.trim() || null,
            notes: notes.trim() || null,
          },
        }, 'Stammdaten gespeichert.', () => setSheet(null))
          .then(saved => { if (saved) { setReason(''); setSheet(null); } });
      }}>
      <div className="cases-master-fields">
        <label>Tiername
          <input maxLength={190} value={animalName} disabled={busy}
            onChange={event => setAnimalName(event.target.value)} /></label>
        <label>Aufnahmegrund
          <input maxLength={255} value={intakeReason} disabled={busy}
            onChange={event => setIntakeReason(event.target.value)} /></label>
        <label>Gewicht bei Aufnahme (g)
          <input inputMode="numeric" pattern="[0-9]*" value={weightGrams} disabled={busy}
            onChange={event => setWeightGrams(event.target.value)} /></label>
        <label>Geschlecht
          <input maxLength={64} value={sex} disabled={busy}
            onChange={event => setSex(event.target.value)} /></label>
        <label>Alter
          <input maxLength={64} value={ageClass} disabled={busy}
            onChange={event => setAgeClass(event.target.value)} /></label>
        <label className="wide">Zustand
          <textarea rows={3} maxLength={2000} value={condition} disabled={busy}
            onChange={event => setCondition(event.target.value)} /></label>
        <label className="wide">Notizen
          <textarea rows={3} maxLength={2000} value={notes} disabled={busy}
            onChange={event => setNotes(event.target.value)} /></label>
        <label className="wide">Änderungsgrund (Pflichtfeld)
          <textarea required rows={2} maxLength={1000} value={reason} disabled={busy}
            onChange={event => setReason(event.target.value)}
            placeholder="Warum werden die Stammdaten korrigiert?" /></label>
      </div>
      {error && <p className="error" role="alert">{error}</p>}
      <div className="form-sheet-actions">
        <IconButton icon="save" type="submit" mode={buttonDisplayMode}
          disabled={busy || !reason.trim()} label="Stammdaten speichern" />
        {cancelButton}
      </div>
    </form></FormSheet>}

    {detail.masterDataChanges && <details className="cases-master-history">
      <summary>Stammdaten-Historie ({detail.masterDataChanges.length})</summary>
      {detail.masterDataChanges.length === 0
        && <p className="muted">Noch keine Stammdaten-Änderungen.</p>}
      <ul className="cases-assignment-history">
        {detail.masterDataChanges.map((change, index) => {
          const changeId = change.id;
          const context = `Änderung vom ${formatDateTime(change.createdAt)}`
            + ` (${change.changedFields.map(field => FIELD_LABELS[field] ?? field).join(', ')})`;
          return <li key={changeId ?? `${change.createdAt}-${index}`}>
          <strong>{change.kind === 'rollback' ? 'Wiederherstellung: ' : ''}
            {change.changedFields.map(field => FIELD_LABELS[field] ?? field).join(', ')}</strong>
          {' · '}{formatDateTime(change.createdAt)}
          {change.actorName ? ` · ${change.actorName}` : ''}
          {change.previousValues && change.newValues && change.changedFields.map(field =>
            <span key={field}><br />{FIELD_LABELS[field] ?? field}:{' '}
              {formatMasterValue(field,
                change.previousValues?.[field as keyof MasterDataValues] ?? null)}
              {' → '}
              {formatMasterValue(field,
                change.newValues?.[field as keyof MasterDataValues] ?? null)}</span>)}
          {!closed && detail.canEditMasterData && change.canRollback && changeId !== null
            && <><br />
              <button type="button" className="cases-rollback-button" disabled={busy}
                ref={node => {
                  if (node) rollbackButtons.current.set(changeId, node);
                  else rollbackButtons.current.delete(changeId);
                }}
                aria-haspopup="dialog"
                aria-label={`Stand vor ${context} wiederherstellen`}
                onClick={() => {
                  setRollbackChangeId(changeId); setRollbackReason('');
                  setError(''); setNotice(''); setSheet('rollback');
                }}>
                Stand vor dieser Änderung wiederherstellen</button></>}
          {!closed && detail.canEditMasterData && change.canRollback
            && changeId !== null && sheet === 'rollback'
            && rollbackChangeId === changeId &&
            <FormSheet open title="Stammdaten wiederherstellen"
              subtitle={`Stand vor ${context}`}
              dirty={rollbackReason !== ''} busy={busy}
              buttonDisplayMode={buttonDisplayMode} onClose={() => { setError(''); closeRollback(changeId); }}>
            <form id={`cases-rollback-form-${changeId}`}
              className="cases-master-form cases-rollback-form"
              aria-label={`Wiederherstellung: Stand vor ${context}`}
              onSubmit={event => {
                event.preventDefault();
                if (!rollbackReason.trim()) {
                  setError('Wiederherstellungsgrund ist ein Pflichtfeld.'); return;
                }
                void post({
                  action: 'rollbackMasterData', changeId,
                  expectedVersion: detail.masterDataVersion,
                  reason: rollbackReason.trim(),
                }, 'Früherer Stammdaten-Stand wiederhergestellt.',
                () => closeRollback(changeId))
                  .then(saved => { if (saved) closeRollback(changeId); });
              }}>
              <p>Die Stammdaten werden auf den Stand vor dieser Änderung zurückgesetzt.
                Das ist eine neue Änderung mit eigenem Grund; die Historie bleibt vollständig erhalten.</p>
              <label>Wiederherstellungsgrund (Pflichtfeld)
                <textarea required rows={2} maxLength={1000} value={rollbackReason}
                  disabled={busy}
                  aria-label={`Wiederherstellungsgrund für Stand vor ${context} (Pflichtfeld)`}
                  onChange={event => setRollbackReason(event.target.value)}
                  placeholder="Warum wird der frühere Stand wiederhergestellt?" /></label>
              {error && <p className="error" role="alert">{error}</p>}
              <div className="cases-rollback-actions form-sheet-actions">
                <IconButton icon="retry" type="submit" mode={buttonDisplayMode}
                  disabled={busy || !rollbackReason.trim()}
                  label={`Wiederherstellung ausführen: Stand vor ${context}`}
                  visibleLabel="Wiederherstellung ausführen" />
                <IconButton icon="close" label={`Wiederherstellung abbrechen: Stand vor ${context}`}
                  visibleLabel="Abbrechen" mode={buttonDisplayMode}
                  className="ghost form-sheet-cancel-action" disabled={busy}
                  onClick={event => {
                    event.currentTarget.closest('.form-sheet')
                      ?.querySelector<HTMLButtonElement>('.form-sheet-close')?.click();
                  }} />
              </div>
            </form></FormSheet>}
        </li>;
        })}
      </ul>
    </details>}

    {!closed && detail.canClose && <div className="cases-assignment-actions">
      <IconButton icon="check" label="Fall abschließen"
        mode={buttonDisplayMode} className="cases-close-action"
        disabled={busy} onClick={() => openSheet('close')} />
    </div>}
    {!closed && detail.canClose && sheet === 'close' &&
    <FormSheet open title="Fall abschließen"
      dirty={closureType !== '' || closureNote !== '' || closureConfirmed}
      busy={busy} buttonDisplayMode={buttonDisplayMode} onClose={() => { setSheet(null); setError(''); }}>
    <form className="cases-master-form cases-close-form"
      onSubmit={event => {
        event.preventDefault();
        if (!closureType) { setError('Bitte eine Abschlussart auswählen.'); return; }
        if (!closureConfirmed) {
          setError('Bitte bestätigen Sie die Folgen des Fallabschlusses.'); return;
        }
        void post({ action: 'close', closureType,
          note: closureNote.trim() || null }, 'Fall abgeschlossen.',
          () => setSheet(null))
          .then(saved => { if (saved) setSheet(null); });
      }}>
      <p>Mit dem Abschluss enden die aktuelle Zuweisung und die Platzbelegung.
        Offene Meldungen werden zurückgezogen. Der Fall kann danach nicht mehr bearbeitet werden.</p>
      <div className="cases-master-fields">
        <label>Abschlussart
          <select required value={closureType} disabled={busy}
            onChange={event => setClosureType(event.target.value)}>
            <option value="">Bitte auswählen</option>
            {closureTypes.map(type =>
              <option key={type.key} value={type.key}>{type.label}</option>)}
          </select></label>
        <label className="wide">Abschlussnotiz (optional)
          <textarea rows={2} maxLength={2000} value={closureNote} disabled={busy}
            onChange={event => setClosureNote(event.target.value)} /></label>
      </div>
      <label className="cases-close-confirm">
        <input type="checkbox" checked={closureConfirmed} disabled={busy}
          onChange={event => setClosureConfirmed(event.target.checked)} />
        <span>Ich verstehe, dass Zuweisung und Platzbelegung enden und der Fall danach
        nicht mehr bearbeitet werden kann.</span>
      </label>
      {error && <p className="error" role="alert">{error}</p>}
      <div className="form-sheet-actions">
        <IconButton icon="check" type="submit" mode={buttonDisplayMode}
          className="cases-close-submit"
          disabled={busy || !closureType || !closureConfirmed}
          label="Fall endgültig abschließen" />
        {cancelButton}
      </div>
    </form></FormSheet>}
    {closed && detail.canReopen && <div className="cases-assignment-actions">
      <IconButton icon="reset" label="Fall wieder öffnen"
        mode={buttonDisplayMode} className="cases-reopen-action"
        disabled={busy} onClick={() => openSheet('reopen')} />
    </div>}
    {closed && detail.canReopen && sheet === 'reopen' &&
    <FormSheet open title="Fall wieder öffnen"
      dirty={reopenConfirmed} busy={busy}
      buttonDisplayMode={buttonDisplayMode}
      onClose={() => { setSheet(null); setError(''); }}>
    <form className="cases-master-form cases-reopen-form"
      onSubmit={event => {
        event.preventDefault();
        if (!reopenConfirmed) {
          setError('Bitte bestätigen Sie das Wiederöffnen des Falls.'); return;
        }
        void post({ action: 'reopen' }, 'Fall wieder geöffnet.',
          () => setSheet(null))
          .then(saved => { if (saved) setSheet(null); });
      }}>
      <p>Der Fall wird wieder aktiv und kann erneut bearbeitet und zugewiesen werden.
        Die frühere Zuweisung, Platzbelegung und zurückgezogene Meldungen werden
        nicht wiederhergestellt.</p>
      <label className="cases-close-confirm">
        <input type="checkbox" checked={reopenConfirmed} disabled={busy}
          onChange={event => setReopenConfirmed(event.target.checked)} />
        <span>Ich verstehe, dass Zuweisung, Platzbelegung und zurückgezogene
        Meldungen nicht wiederhergestellt werden.</span>
      </label>
      {error && <p className="error" role="alert">{error}</p>}
      <div className="form-sheet-actions">
        <IconButton icon="reset" type="submit" mode={buttonDisplayMode}
          className="cases-reopen-submit"
          disabled={busy || !reopenConfirmed}
          label="Fall wieder öffnen" />
        {cancelButton}
      </div>
    </form></FormSheet>}
  </section>;
}
