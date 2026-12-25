import { useEffect, useRef, useState } from 'react';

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
  correctionReason: string | null;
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
  const parts = new Intl.DateTimeFormat('de-DE', {
    timeZone: 'Europe/Berlin', year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
  }).formatToParts(new Date());
  const p = Object.fromEntries(parts.map(part => [part.type, part.value]));
  return `${p.year}-${p.month}-${p.day}T${p.hour}:${p.minute}`;
}

function formatDateTime(value: string): string {
  // Die API liefert naive Europe/Berlin-Wandzeiten ohne Offset. Diese
  // Komponenten duerfen nicht als Browser-lokale Zeit geparst werden,
  // sonst verschiebt ein Geraet ausserhalb Deutschlands die Anzeige.
  // Date.UTC + UTC-Formatierung erhaelt die Wandzeit exakt (wie
  // LabView). Werte mit Offset/Z werden als Zeitpunkt in Berlin
  // dargestellt.
  const naive = /^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?$/.exec(value);
  const date = naive
    ? new Date(Date.UTC(
      Number(naive[1]), Number(naive[2]) - 1, Number(naive[3]),
      Number(naive[4]), Number(naive[5]), Number(naive[6] ?? 0),
    ))
    : new Date(value);
  if (Number.isNaN(date.getTime())) return value;
  // Ungueltige Komponenten wie 2026-02-31 wuerde Date.UTC
  // normalisieren; dann lieber den Rohwert zeigen.
  if (naive && (
    date.getUTCFullYear() !== Number(naive[1])
    || date.getUTCMonth() !== Number(naive[2]) - 1
    || date.getUTCDate() !== Number(naive[3])
    || date.getUTCHours() !== Number(naive[4])
    || date.getUTCMinutes() !== Number(naive[5])
    || date.getUTCSeconds() !== Number(naive[6] ?? 0)
  )) return value;
  return date.toLocaleString('de-DE', {
    day: '2-digit', month: '2-digit', year: 'numeric',
    hour: '2-digit', minute: '2-digit',
    timeZone: naive ? 'UTC' : 'Europe/Berlin',
  });
}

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
};

// Diagnose/Behandlung als Abschnitt der bestehenden Fallakte
// (CasesView), damit Fallliste, Kontakt und Boxenetikett nicht
// doppelt gerendert werden. Rechte prueft das Backend; die
// Schreibsicht hier ist nur Komfort.
export function ClinicalSection({ tenantId, roles, csrfToken, onCsrfToken,
  caseId, status, isAssignedToMe }: SectionProps) {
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
  const idempotencyKey = useRef(newClinicalKey());
  const generationRef = useRef(0);

  const writerRole = roles.some(r => ['admin', 'stationsleitung', 'stationspersonal', 'tierarzt'].includes(r));
  const pureLabor = roles.includes('labor') && !writerRole
    && !roles.some(r => ['innenpaeppler', 'aussenpaeppler'].includes(r));
  const canWrite = status === 'aktiv' && !pureLabor && (writerRole || isAssignedToMe);
  const correctedIds = new Set(entries.map(e => e.correctsEntryId).filter((id): id is number => id !== null));
  const listOptions = lists.filter(item => item.key === entryType && item.isActive);
  const correcting = entries.find(e => e.id === correctsId) ?? null;

  function resetForm() {
    setEntryKind('normal'); setCorrectsId(null); setOccurredAt(nowLocalInput());
    setListItemId(''); setFreeText(''); setReason('');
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
    setReason(''); setNotice(''); setError('');
    idempotencyKey.current = newClinicalKey();
  }

  async function saveEntry(event: React.FormEvent) {
    event.preventDefault();
    if (saving) return;
    setSaving(true); setError(''); setNotice('');
    try {
      await postJson('api/case-clinical.php', {
        tenantId, caseId, entryType, entryKind,
        occurredAt: entryKind === 'void' ? undefined : occurredAt,
        listItemId: entryKind !== 'void' && listItemId ? Number(listItemId) : undefined,
        listKey: entryKind !== 'void' && listItemId
          && (entryType === 'diagnosis' || entryType === 'finding') ? entryType : undefined,
        freeText: entryKind === 'void' ? undefined : (freeText.trim() || undefined),
        correctsEntryId: correctsId ?? undefined,
        correctionReason: entryKind === 'normal' ? undefined : reason.trim(),
        idempotencyKey: idempotencyKey.current,
      }, csrfToken, onCsrfToken);
      resetForm();
      await loadEntries();
      setNotice(entryKind === 'void' ? 'Eintrag storniert.' : 'Eintrag gespeichert.');
    } catch (saveError) {
      setError(saveError instanceof Error ? saveError.message : 'Eintrag konnte nicht gespeichert werden.');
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
            return <li key={entry.id}>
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
              {canWrite && entry.canCorrect && isHead && entry.entryKind !== 'void' && <span>
                <button type="button" onClick={() => startCorrection(entry, 'correction')}>Korrigieren</button>
                {' '}
                <button type="button" onClick={() => startCorrection(entry, 'void')}>Stornieren</button>
              </span>}
            </li>;
          })}</ul>}

      {canWrite ? <form className="intake-form" onSubmit={saveEntry}>
        <h3 className="wide">{entryKind === 'correction' ? 'Eintrag korrigieren'
          : entryKind === 'void' ? 'Eintrag stornieren' : 'Neuer Eintrag'}</h3>
        {correcting && <p className="wide">Bezieht sich auf: {CLINICAL_TYPE_LABELS[correcting.entryType]}
          {correcting.listLabel ? ` · ${correcting.listLabel}` : ''}
          {correcting.freeText ? ` · ${correcting.freeText}` : ''}</p>}
        <label>Art
          <select value={entryType} disabled={entryKind !== 'normal'}
            onChange={e => { setEntryType(e.target.value); setListItemId(''); edited(); }}>
            {Object.entries(CLINICAL_TYPE_LABELS).map(([key, label]) =>
              <option key={key} value={key}>{label}</option>)}
          </select>
        </label>
        {entryKind !== 'void' && <label>Datum/Uhrzeit
          <input type="datetime-local" required value={occurredAt}
            onChange={e => { setOccurredAt(e.target.value); edited(); }} />
        </label>}
        {entryKind !== 'void' && (entryType === 'diagnosis' || entryType === 'finding') &&
          <label>{entryType === 'diagnosis' ? 'Diagnose' : 'Befund'} aus Liste
            <select value={listItemId} onChange={e => { setListItemId(e.target.value); edited(); }}>
              <option value="">Keine Auswahl</option>
              {correcting?.listItemId && !listOptions.some(i => i.id === correcting.listItemId) &&
                <option value={correcting.listItemId}>{correcting.listLabel ?? 'Bisherige Auswahl'} (deaktiviert)</option>}
              {listOptions.map(item => <option key={item.id} value={item.id}>{item.label}</option>)}
            </select>
          </label>}
        {entryKind !== 'void' && <label className="wide">Freitext
          <textarea rows={3} maxLength={4000} value={freeText}
            onChange={e => { setFreeText(e.target.value); edited(); }}
            placeholder={entryType === 'treatment' || entryType === 'woundcare' || entryType === 'control'
              ? 'Behandlung, Wundversorgung oder Kontrolle beschreiben'
              : 'Optional ergänzen oder ohne Listenauswahl eintragen'} />
        </label>}
        {entryKind !== 'normal' && <label className="wide">Grund *
          <input required maxLength={500} value={reason}
            onChange={e => { setReason(e.target.value); edited(); }} />
        </label>}
        <button type="submit" disabled={saving}>
          {saving ? 'Speichert …' : entryKind === 'void' ? 'Storno speichern' : 'Eintrag speichern'}
        </button>
        {entryKind !== 'normal' &&
          <button type="button" onClick={resetForm} disabled={saving}>Abbrechen</button>}
      </form> : <p>{status !== 'aktiv'
        ? 'Der Fall ist abgeschlossen; Einträge sind nur noch lesbar.'
        : 'Sie dürfen diese Einträge lesen, aber nicht ändern.'}</p>}
  </>;
}
