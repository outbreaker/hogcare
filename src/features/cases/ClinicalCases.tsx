import { useEffect, useRef, useState } from 'react';
import { berlinDateTimeInput, formatGermanDateTime } from '../../date-time';
import FormSheet from '../../FormSheet';
import IconButton, { type ButtonDisplayMode } from '../../IconButton';
import {
  ImagePicker, LinkedAttachments, linkedImagesError, uploadLinkedImages,
  type PendingImage,
} from '../attachments/CaseAttachments';

export type ClinicalListItem = {
  id: number; key: string; code: string; label: string;
  sortOrder: number; isActive: boolean;
};
export type ClinicalListsResponse = { items: ClinicalListItem[]; canManage: boolean };

export type ClinicalEntry = {
  id: number; entryType: string; entryKind: string; occurredAt: string;
  recordedAt: string; authorMembershipId: number; authorName: string;
  phase: string | null; canCorrect: boolean;
  listItemId: number | null; listKey: string | null; listLabel: string | null;
  freeText: string | null; correctsEntryId: number | null;
  correctionReason: string | null; canAttachImages?: boolean;
};

export const CLINICAL_TYPE_LABELS: Record<string, string> = {
  diagnosis: 'Diagnose', finding: 'Befund', treatment: 'Behandlung',
  woundcare: 'Wundversorgung', control: 'Kontrolle',
};

export function newClinicalKey(): string {
  if (typeof crypto !== 'undefined' && 'randomUUID' in crypto) return crypto.randomUUID();
  return `key-${Date.now()}-${Math.random().toString(36).slice(2)}-${Math.random().toString(36).slice(2)}`;
}

export function nowLocalInput(): string {
  return berlinDateTimeInput();
}

const formatDateTime = (value: string) => formatGermanDateTime(value, { fallback: value });

async function readJson(response: Response): Promise<Record<string, unknown>> {
  return await response.json().catch(() => ({})) as Record<string, unknown>;
}

export async function postJson(
  url: string, payload: unknown, csrfToken: string,
  onCsrfToken: (token: string) => void,
): Promise<Record<string, unknown>> {
  const request = (token: string) => fetch(url, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-HogCare-Request': '1', 'X-CSRF-Token': token },
    body: JSON.stringify(payload),
  });
  let response = await request(csrfToken);
  let body = await readJson(response);
  if (response.status === 403 && body.code === 'csrf_invalid') {
    const me = await fetch('api/me.php');
    const fresh = me.ok ? await readJson(me) : {};
    if (typeof fresh.csrfToken === 'string' && fresh.csrfToken) {
      onCsrfToken(fresh.csrfToken);
      response = await request(fresh.csrfToken);
      body = await readJson(response);
    }
  }
  if (!response.ok) {
    const fields = body.fields && typeof body.fields === 'object'
      ? Object.values(body.fields as Record<string, unknown>).filter(v => typeof v === 'string')
      : [];
    throw new Error(
      (typeof body.error === 'string' ? body.error : 'Speichern fehlgeschlagen. Bitte erneut versuchen.')
      + (fields.length ? ` ${fields.join(' ')}` : ''),
    );
  }
  return body;
}

export async function loadClinicalLists(tenantId: number): Promise<ClinicalListsResponse> {
  const response = await fetch(`api/clinical-lists.php?tenantId=${tenantId}`);
  const body = await readJson(response);
  if (!response.ok) {
    throw new Error(typeof body.error === 'string' ? body.error : 'Listen konnten nicht geladen werden.');
  }
  return body as unknown as ClinicalListsResponse;
}


type SectionProps = {
  tenantId: number; roles: string[]; csrfToken: string;
  onCsrfToken: (token: string) => void;
  caseId: number; status: string; isAssignedToMe: boolean;
  buttonDisplayMode?: ButtonDisplayMode;
};

// Diagnose/Behandlung als Abschnitt der bestehenden Fallakte
// (CasesView), damit Fallliste, Kontakt und Boxenetikett nicht
// doppelt gerendert werden. Rechte prueft das Backend; die
// Schreibsicht hier ist nur Komfort.
export function ClinicalSection({ tenantId, roles, csrfToken, onCsrfToken,
  caseId, status, isAssignedToMe, buttonDisplayMode }: SectionProps) {
  const [entries, setEntries] = useState<ClinicalEntry[]>([]);
  const [lists, setLists] = useState<ClinicalListItem[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [entryType, setEntryType] = useState('diagnosis');
  const [entryKind, setEntryKind] = useState<'normal' | 'correction' | 'void'>('normal');
  const [correctsId, setCorrectsId] = useState<number | null>(null);
  const [occurredAt, setOccurredAt] = useState(nowLocalInput);
  const [listItemId, setListItemId] = useState('');
  const [freeText, setFreeText] = useState('');
  const [reason, setReason] = useState('');
  const [saving, setSaving] = useState(false);
  const [formOpen, setFormOpen] = useState(false);
  const [formError, setFormError] = useState('');
  const [initialSnapshot, setInitialSnapshot] = useState('');
  const [images, setImages] = useState<PendingImage[]>([]);
  // Eintrag schon gespeichert, Bilder noch offen: Retry laedt nur
  // die restlichen Bilder, legt keinen zweiten Eintrag an.
  const [createdEntryId, setCreatedEntryId] = useState<number | null>(null);
  const idempotencyKey = useRef(newClinicalKey());
  const generationRef = useRef(0);

  const writerRole = roles.some(r => ['admin', 'stationsleitung', 'stationspersonal', 'tierarzt'].includes(r));
  const pureLabor = roles.includes('labor') && !writerRole
    && !roles.some(r => ['innenpaeppler', 'aussenpaeppler'].includes(r));
  const canWrite = status === 'aktiv' && !pureLabor && (writerRole || isAssignedToMe);
  const correctedIds = new Set(entries.map(e => e.correctsEntryId).filter((id): id is number => id !== null));
  const listOptions = lists.filter(item => item.key === entryType && item.isActive);
  const correcting = entries.find(e => e.id === correctsId) ?? null;

  function snapshot(type = entryType, kind = entryKind, occurred = occurredAt,
    item = listItemId, text = freeText, why = reason) {
    return JSON.stringify([type, kind, occurred, item, text, why]);
  }
  function openForm() {
    const now = nowLocalInput();
    resetForm(); setOccurredAt(now); setFormError(''); setNotice('');
    setInitialSnapshot(snapshot(entryType, 'normal', now, '', '', ''));
    setFormOpen(true);
  }
  function resetForm() {
    setEntryKind('normal'); setCorrectsId(null); setOccurredAt(nowLocalInput());
    setListItemId(''); setFreeText(''); setReason('');
    setImages([]); setCreatedEntryId(null);
    idempotencyKey.current = newClinicalKey();
  }
  function edited() { idempotencyKey.current = newClinicalKey(); }

  async function loadEntries() {
    const generation = ++generationRef.current;
    setLoading(true); setError('');
    try {
      const [entriesResponse, listsResponse] = await Promise.all([
        fetch(`api/case-clinical.php?tenantId=${tenantId}&caseId=${caseId}`),
        loadClinicalLists(tenantId).catch(() => null),
      ]);
      const entriesBody = await readJson(entriesResponse);
      if (generation !== generationRef.current) return;
      if (!entriesResponse.ok) {
        throw new Error(typeof entriesBody.error === 'string'
          ? entriesBody.error : 'Diagnose und Behandlung konnten nicht geladen werden.');
      }
      setEntries((entriesBody.entries as ClinicalEntry[] | undefined) ?? []);
      if (listsResponse) setLists(listsResponse.items);
    } catch (loadError) {
      if (generation !== generationRef.current) return;
      setEntries([]);
      setError(loadError instanceof Error ? loadError.message : 'Diagnose und Behandlung konnten nicht geladen werden.');
    } finally {
      if (generation === generationRef.current) setLoading(false);
    }
  }

  useEffect(() => { resetForm(); setNotice(''); void loadEntries(); }, [tenantId, caseId]);
  useEffect(() => () => { generationRef.current++; }, []);

  function startCorrection(entry: ClinicalEntry, kind: 'correction' | 'void') {
    setEntryType(entry.entryType); setEntryKind(kind); setCorrectsId(entry.id);
    setOccurredAt(entry.occurredAt.slice(0, 16));
    setListItemId(entry.listItemId ? String(entry.listItemId) : '');
    setFreeText(kind === 'void' ? '' : (entry.freeText ?? ''));
    setReason(''); setNotice(''); setError(''); setFormError('');
    setInitialSnapshot(snapshot(entry.entryType, kind, entry.occurredAt.slice(0, 16),
      entry.listItemId ? String(entry.listItemId) : '', kind === 'void' ? '' : (entry.freeText ?? ''), ''));
    setFormOpen(true);
    idempotencyKey.current = newClinicalKey();
  }

  async function saveEntry(event: React.FormEvent) {
    event.preventDefault();
    if (saving) return;
    const invalid = entryKind === 'void' ? '' : linkedImagesError(images);
    if (invalid) { setFormError(invalid); return; }
    setSaving(true); setFormError(''); setNotice('');
    try {
      let entryId = createdEntryId;
      if (entryId === null) {
        const result = await postJson('api/case-clinical.php', {
          tenantId, caseId, entryType, entryKind,
          occurredAt: entryKind === 'void' ? undefined : occurredAt,
          listItemId: entryKind !== 'void' && listItemId ? Number(listItemId) : undefined,
          listKey: entryKind !== 'void' && listItemId
            && (entryType === 'diagnosis' || entryType === 'finding' || entryType === 'treatment') ? entryType : undefined,
          freeText: entryKind === 'void' ? undefined : (freeText.trim() || undefined),
          correctsEntryId: correctsId ?? undefined,
          correctionReason: entryKind === 'normal' ? undefined : reason.trim(),
          idempotencyKey: idempotencyKey.current,
        }, csrfToken, onCsrfToken);
        const created = result.entry as { id?: unknown } | undefined;
        if (typeof created?.id !== 'number') {
          throw new Error('Eintrag konnte nicht gespeichert werden.');
        }
        entryId = created.id;
        setCreatedEntryId(entryId);
      }
      if (entryKind !== 'void' && images.length > 0) {
        try {
          await uploadLinkedImages({
            tenantId, caseId, link: { clinicalEntryId: entryId }, images,
            csrfToken, onCsrfToken,
            onUploaded: uploaded => setImages(previous =>
              previous.filter(item => item.key !== uploaded.key)),
          });
        } catch (uploadError) {
          setFormError('Der Eintrag ist gespeichert, aber nicht alle '
            + 'Bilder konnten hochgeladen werden. '
            + (uploadError instanceof Error ? uploadError.message : '')
            + ' Bitte erneut hochladen oder das Formular schließen; '
            + 'die Bilder lassen sich auch am Eintrag ergänzen.');
          await loadEntries();
          return;
        }
      }
      const kind = entryKind;
      resetForm();
      setFormOpen(false);
      await loadEntries();
      setNotice(kind === 'void' ? 'Eintrag storniert.' : 'Eintrag gespeichert.');
    } catch (saveError) {
      setFormError(saveError instanceof Error ? saveError.message : 'Eintrag konnte nicht gespeichert werden.');
    } finally {
      setSaving(false);
    }
  }

  return <>
      <h3>Diagnose und Behandlung</h3>
      {error && <p className="error" role="alert">{error}</p>}
      {notice && <p role="status">{notice}</p>}
      {loading ? <p>Diagnose und Behandlung werden geladen …</p>
        : entries.length === 0
        ? <p>Noch keine Diagnose, Befunde oder Behandlungen eingetragen.</p>
        : <ul className="rows">{entries.map(entry => {
            const isHead = !correctedIds.has(entry.id);
            return <li key={entry.id} className="clinical-entry">
              <span>
                <strong>{CLINICAL_TYPE_LABELS[entry.entryType] ?? entry.entryType}</strong>
                {entry.entryKind === 'correction' ? ' · Korrektur' : ''}
                {entry.entryKind === 'void' ? ' · Storno' : ''}
                {entry.listLabel ? ` · ${entry.listLabel}` : ''}
                <br />{formatDateTime(entry.occurredAt)} · {entry.authorName}
                {entry.phase ? ` · ${entry.phase}` : ''}
                {entry.freeText ? <><br />{entry.freeText}</> : null}
                {entry.correctionReason ? <><br />Grund: {entry.correctionReason}</> : null}
              </span>
              {canWrite && entry.canCorrect && isHead && entry.entryKind !== 'void' && <span className="clinical-entry-actions">
                <IconButton icon="edit" label="Korrigieren" mode={buttonDisplayMode}
                  className="ghost"
                  onClick={() => startCorrection(entry, 'correction')} />
                <IconButton icon="void" label="Stornieren" mode={buttonDisplayMode}
                  className="ghost"
                  onClick={() => startCorrection(entry, 'void')} />
              </span>}
              <LinkedAttachments tenantId={tenantId} caseId={caseId}
                link={{ clinicalEntryId: entry.id }}
                canAdd={canWrite && entry.canAttachImages === true}
                label={`${CLINICAL_TYPE_LABELS[entry.entryType] ?? entry.entryType} vom ${formatDateTime(entry.occurredAt)}`}
                csrfToken={csrfToken} onCsrfToken={onCsrfToken}
                buttonDisplayMode={buttonDisplayMode} />
            </li>;
          })}</ul>}

      {canWrite && <div className="history-actions">
        <button type="button" disabled={saving} onClick={openForm}>Neuer Eintrag</button>
      </div>}
      {canWrite && formOpen && <FormSheet open
        title={entryKind === 'correction' ? 'Eintrag korrigieren'
          : entryKind === 'void' ? 'Eintrag stornieren' : 'Neuer Eintrag'}
        subtitle={correcting ? `Bezieht sich auf: ${CLINICAL_TYPE_LABELS[correcting.entryType]}${correcting.listLabel ? ` · ${correcting.listLabel}` : ''}${correcting.freeText ? ` · ${correcting.freeText}` : ''}` : 'Diagnose, Befund, Behandlung, Wundversorgung oder Kontrolle erfassen.'}
        dirty={snapshot() !== initialSnapshot || images.length > 0} busy={saving}
        buttonDisplayMode={buttonDisplayMode}
        onClose={() => { setFormOpen(false); resetForm(); setFormError(''); }}>
      <form className="intake-form" onSubmit={saveEntry}>
        {formError && <p className="error wide" role="alert">{formError}</p>}
        <fieldset disabled={saving} className="wide" style={{display:'contents'}}>
        <label>Art
          <select value={entryType} disabled={entryKind !== 'normal' || createdEntryId !== null}
            onChange={e => {
              setEntryType(e.target.value); setListItemId('');
              edited();
            }}>
            {Object.entries(CLINICAL_TYPE_LABELS).map(([key, label]) =>
              <option key={key} value={key}>{label}</option>)}
          </select>
        </label>
        {entryKind !== 'void' && <label>Datum/Uhrzeit
          <input type="datetime-local" lang="de-DE" title="Format TT.MM.JJJJ und HH:MM" required value={occurredAt} disabled={createdEntryId !== null}
            onChange={e => { setOccurredAt(e.target.value); edited(); }} />
        </label>}
        {entryKind !== 'void' && (entryType === 'diagnosis' || entryType === 'finding' || entryType === 'treatment') &&
          <label>{entryType === 'diagnosis' ? 'Diagnose' : entryType === 'finding' ? 'Befund' : 'Behandlung'} aus Liste
            <select value={listItemId} disabled={createdEntryId !== null} onChange={e => { setListItemId(e.target.value); edited(); }}>
              <option value="">Keine Auswahl</option>
              {correcting?.listItemId && !listOptions.some(i => i.id === correcting.listItemId) &&
                <option value={correcting.listItemId}>{correcting.listLabel ?? 'Bisherige Auswahl'} (deaktiviert)</option>}
              {listOptions.map(item => <option key={item.id} value={item.id}>{item.label}</option>)}
            </select>
          </label>}
        {entryKind !== 'void' && <label className="wide">Freitext
          <textarea rows={3} maxLength={4000} value={freeText} disabled={createdEntryId !== null}
            onChange={e => { setFreeText(e.target.value); edited(); }}
            placeholder={entryType === 'treatment' || entryType === 'woundcare' || entryType === 'control'
              ? 'Behandlung, Wundversorgung oder Kontrolle beschreiben'
              : 'Optional ergänzen oder ohne Listenauswahl eintragen'} />
        </label>}
        {entryKind !== 'void' && <div className="wide">
          <ImagePicker images={images} disabled={saving} onChange={setImages}
            buttonDisplayMode={buttonDisplayMode} />
        </div>}
        {entryKind !== 'normal' && <label className="wide">Grund *
          <input required maxLength={500} value={reason} disabled={createdEntryId !== null}
            onChange={e => { setReason(e.target.value); edited(); }} />
        </label>}
        </fieldset>
        <div className="form-sheet-actions wide">
          <IconButton icon="save" type="submit" mode={buttonDisplayMode} disabled={saving}
            label={saving ? 'Speichert …' : createdEntryId !== null ? 'Bilder erneut hochladen' : entryKind === 'void' ? 'Storno speichern' : 'Eintrag speichern'} />
          <IconButton icon="close" label="Abbrechen" mode={buttonDisplayMode}
            className="ghost form-sheet-cancel-action" disabled={saving} onClick={event => {
              event.currentTarget.closest('.form-sheet')?.querySelector<HTMLButtonElement>('.form-sheet-close')?.click();
            }} />
        </div>
      </form></FormSheet>}
      {!canWrite && <p>{status !== 'aktiv'
        ? 'Der Fall ist abgeschlossen; Einträge sind nur noch lesbar.'
        : 'Sie dürfen diese Einträge lesen, aber nicht ändern.'}</p>}
  </>;
}
