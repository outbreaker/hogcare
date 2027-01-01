import { useEffect, useRef, useState, type FormEvent } from 'react';
import './feeding.css';
import { formatGermanDateTime } from '../../date-time';
import FormSheet from '../../FormSheet';
import IconButton, { type ButtonDisplayMode } from '../../IconButton';

export type FeedingPlanEntry = {
  id: number; entryKind: 'normal' | 'correction' | 'void';
  planKind: 'standard' | 'individual' | null; foodText: string | null;
  amountValue: string | null; amountUnit: string | null;
  waterText: string | null; scheduleText: string | null; note: string | null;
  correctsEntryId: number | null; correctionReason: string | null;
  authorDisplayName: string | null; recordedAt: string;
  supersededById: number | null; isHead: boolean; isEffective: boolean;
};
type OverviewCase = {
  caseId: number; caseNumber: string; stationName: string;
  effectivePlan: FeedingPlanEntry | null;
  latestWeight: { weightGrams: number; occurredAt: string } | null;
};
type Draft = {
  planKind: string; foodText: string; amountValue: string; amountUnit: string;
  waterText: string; scheduleText: string; note: string; correctionReason: string;
};

const planLabels: Record<string, string> = { standard: 'Standard', individual: 'Individuell' };
const units: Record<string, string> = { g: 'g', ml: 'ml', stueck: 'Stück' };

export function formatAmount(value: string | null, unit: string | null) {
  if (value === null) return '';
  // Nur Nullen nach dem Dezimaltrenner kürzen; ganze Mengen (120) bleiben.
  const trimmed = (value.includes('.') ? value.replace(/0+$/, '').replace(/\.$/, '') : value).replace('.', ',');
  return `${trimmed} ${units[unit ?? ''] ?? ''}`.trim();
}
export function formatPlanTime(value: string) {
  return formatGermanDateTime(value, { fallback: value });
}
function planText(entry: FeedingPlanEntry) {
  if (entry.entryKind === 'void') return 'Als ungültig markiert';
  return [
    planLabels[entry.planKind ?? ''] ?? '',
    entry.foodText,
    formatAmount(entry.amountValue, entry.amountUnit),
    entry.waterText ? `Wasser: ${entry.waterText}` : '',
    entry.scheduleText ? `Zeiten: ${entry.scheduleText}` : '',
    entry.note,
  ].filter(Boolean).join(' · ');
}
function newKey() {
  if (typeof crypto !== 'undefined' && 'randomUUID' in crypto) return crypto.randomUUID();
  return `feeding-${Date.now()}-${Math.random().toString(36).slice(2)}-${Math.random().toString(36).slice(2)}`;
}
function emptyDraft(entry?: FeedingPlanEntry | null): Draft {
  return {
    planKind: entry?.planKind ?? 'individual', foodText: entry?.foodText ?? '',
    amountValue: entry?.amountValue ? formatAmount(entry.amountValue, null) : '',
    amountUnit: entry?.amountUnit ?? '', waterText: entry?.waterText ?? '',
    scheduleText: entry?.scheduleText ?? '', note: entry?.note ?? '', correctionReason: '',
  };
}

export default function FeedingPlan({ tenantId, caseId, closed, roles, csrfToken, onCsrfToken, buttonDisplayMode }: {
  tenantId: number; caseId: number; closed: boolean; roles: string[];
  csrfToken: string; onCsrfToken: (token: string) => void;
  buttonDisplayMode?: ButtonDisplayMode;
}) {
  const [entries, setEntries] = useState<FeedingPlanEntry[]>([]);
  const [effective, setEffective] = useState<FeedingPlanEntry | null>(null);
  const [canWrite, setCanWrite] = useState(false);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [form, setForm] = useState<{ kind: 'normal' | 'correction' | 'void'; target?: FeedingPlanEntry } | null>(null);
  const [draft, setDraft] = useState<Draft>(() => emptyDraft());
  const [initialDraft, setInitialDraft] = useState<Draft>(() => emptyDraft());
  const [formError, setFormError] = useState('');
  const [fields, setFields] = useState<Record<string, string>>({});
  const [saving, setSaving] = useState(false);
  const [conflict, setConflict] = useState(false);
  const alive = useRef(true);
  const request = useRef(0);
  const savingRef = useRef(false);
  const pending = useRef<{ payload: string; key: string } | null>(null);
  const loadedKey = useRef<string | null>(null);
  const writeRole = roles.some(role =>
    ['admin', 'stationsleitung', 'stationspersonal'].includes(role));

  useEffect(() => {
    alive.current = true;
    return () => { alive.current = false; };
  }, []);

  async function load(): Promise<boolean> {
    const generation = ++request.current;
    const key = `${tenantId}:${caseId}`;
    setLoading(true);
    setError('');
    try {
      const response = await fetch(`api/feeding-plan.php?tenantId=${tenantId}&caseId=${caseId}`);
      const data = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(response.status === 404 || response.status === 403
        ? 'Fütterungsplan nicht gefunden oder keine Berechtigung.'
        : data.error || 'Fütterungsplan konnte nicht geladen werden.');
      if (!alive.current || generation !== request.current) return false;
      loadedKey.current = key;
      setEntries(data.entries ?? []);
      setEffective(data.effectivePlan ?? null);
      setCanWrite(Boolean(data.canWrite));
      return true;
    } catch (e) {
      if (alive.current && generation === request.current) {
        setError(e instanceof Error ? e.message : 'Fütterungsplan konnte nicht geladen werden.');
        // Fehlgeschlagener Reload beweist nicht, dass kein Plan
        // existiert (#176): letzten bekannten Stand desselben Falls
        // erhalten statt effective zu leeren, sonst böte die Liste
        // nach Schließen/Wiederöffnen "Fütterungsplan anlegen" an.
        // Aktionen bleiben bis zum erfolgreichen Reload gesperrt
        // (error-Gate unten). Nur bei Fallwechsel leeren.
        if (loadedKey.current !== key) { setEntries([]); setEffective(null); }
      }
      return false;
    } finally {
      if (alive.current && generation === request.current) setLoading(false);
    }
  }
  useEffect(() => { void load(); }, [tenantId, caseId]);

  function open(kind: 'normal' | 'correction' | 'void', target?: FeedingPlanEntry) {
    // Kein Öffnen mit ungeprüftem Stand nach fehlgeschlagenem Reload.
    if (loading || error) return;
    setForm({ kind, target });
    const initial = emptyDraft(kind === 'correction' ? target : null);
    setDraft(initial);
    setInitialDraft(initial);
    setFields({});
    setFormError('');
    setConflict(false);
    setError('');
    setNotice('');
    pending.current = null;
  }
  function change(field: keyof Draft, value: string) {
    setDraft(previous => ({ ...previous, [field]: value }));
    setFields(previous => ({ ...previous, [field]: '' }));
    pending.current = null;
  }

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (!form || savingRef.current) return;
    const payload: Record<string, string | number> = {
      tenantId, caseId, entryKind: form.kind,
    };
    if (form.target) {
      payload.correctsEntryId = form.target.id;
      payload.correctionReason = draft.correctionReason;
    }
    if (form.kind !== 'void') {
      payload.planKind = draft.planKind;
      payload.foodText = draft.foodText;
      if (draft.amountValue) payload.amountValue = draft.amountValue;
      if (draft.amountUnit) payload.amountUnit = draft.amountUnit;
      if (draft.waterText) payload.waterText = draft.waterText;
      if (draft.scheduleText) payload.scheduleText = draft.scheduleText;
      if (draft.note) payload.note = draft.note;
    }
    const fingerprint = JSON.stringify(payload);
    if (!pending.current || pending.current.payload !== fingerprint) {
      pending.current = { payload: fingerprint, key: newKey() };
    }
    savingRef.current = true;
    setSaving(true);
    setFormError('');
    setFields({});
    try {
      const body = JSON.stringify({ ...payload, idempotencyKey: pending.current.key });
      const send = (token: string) => fetch('api/feeding-plan.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-HogCare-Request': '1', 'X-CSRF-Token': token },
        body,
      });
      let response = await send(csrfToken);
      let data = await response.json().catch(() => ({}));
      if (response.status === 403 && data.code === 'csrf_invalid') {
        const me = await fetch('api/me.php');
        const fresh = me.ok ? await me.json().catch(() => null) : null;
        if (fresh?.csrfToken && alive.current) {
          onCsrfToken(fresh.csrfToken);
          response = await send(fresh.csrfToken);
          data = await response.json().catch(() => ({}));
        }
      }
      if (!response.ok) {
        if (!alive.current) return;
        if (response.status === 409) {
          // Entwurf nicht still verwerfen (#176): Formular bleibt
          // offen, Fehler steht im Formular, Liste dahinter lädt neu.
          pending.current = null;
          const refreshed = await load();
          if (alive.current) {
            // Jeder 409 ist fuer diesen Payload endgueltig: Submit
            // sperren statt Sackgasse, Entwurf bleibt sichtbar.
            setConflict(true);
            setFormError(`${data.error || 'Der Fütterungsplan wurde inzwischen geändert.'} `
              + (refreshed
                ? 'Der Entwurf kann so nicht mehr gesendet werden; bitte Formular schließen und mit dem neuen Stand erneut öffnen.'
                : 'Der aktuelle Stand konnte nicht geladen werden; bitte Formular schließen und den Fütterungsplan erst neu laden, bevor ein neuer Plan angelegt oder korrigiert wird.'));
          }
          return;
        }
        setFields(data.fields || {});
        throw new Error(data.code === 'csrf_invalid' ? 'Die Sitzung muss erneut angemeldet werden.'
          : response.status === 403 ? 'Keine Berechtigung für diese Aktion.'
          : response.status === 404 ? 'Fall oder Eintrag nicht gefunden oder keine Berechtigung.'
          : data.error || 'Fütterungsplan konnte nicht gespeichert werden.');
      }
      if (!alive.current) return;
      pending.current = null;
      setForm(null);
      setNotice(form.kind === 'void' ? 'Fütterungsplan als ungültig markiert.'
        : form.kind === 'correction' ? 'Fütterungsplan korrigiert.' : 'Fütterungsplan gespeichert.');
      await load();
    } catch (e) {
      if (alive.current) {
        // Fehler bleibt im offenen Formular (FormSheet), Entwurf erhalten.
        setFormError(e instanceof Error && !(e instanceof TypeError)
          ? e.message : 'Die Verbindung wurde unterbrochen. Der Eintrag könnte bereits gespeichert sein.');
      }
    } finally {
      savingRef.current = false;
      if (alive.current) setSaving(false);
    }
  }

  return <section className="feeding-view" aria-label="Fütterungsplan">
    <h3>Fütterungsplan</h3>
    {closed && <p>Der Fall ist abgeschlossen. Der Fütterungsplan ist nur lesbar.</p>}
    {loading ? <p role="status">Fütterungsplan wird geladen …</p>
      : effective
        ? <div className="feeding-current">
          <p><strong>Aktueller Plan:</strong> {planText(effective)}</p>
          <p>Von {effective.authorDisplayName || 'Unbekannt'} · erfasst {formatPlanTime(effective.recordedAt)}</p>
        </div>
        : !error && <p>Noch kein Fütterungsplan vorhanden.</p>}
    {!closed && writeRole && canWrite && !form && !loading && !error && <div className="feeding-actions">
      {!effective && <IconButton icon="plus" mode={buttonDisplayMode} alwaysText
        disabled={saving} onClick={() => open('normal')} label="Fütterungsplan anlegen" />}
      {effective && <>
        <IconButton icon="edit" mode={buttonDisplayMode} disabled={saving}
          onClick={() => open('correction', effective)} label="Plan korrigieren" />
        <IconButton icon="void" mode={buttonDisplayMode} className="ghost" disabled={saving}
          onClick={() => open('void', effective)} label="Plan ungültig markieren" />
      </>}
    </div>}
    {!closed && !writeRole && !loading && !error
      && <p>Den Fütterungsplan legt das Stationspersonal fest.</p>}
    {form && !closed && <FormSheet open
      title={form.kind === 'normal' ? 'Fütterungsplan anlegen'
        : form.kind === 'void' ? 'Plan ungültig markieren' : 'Plan korrigieren'}
      subtitle={form.target ? `Eintrag #${form.target.id}. Das Original bleibt erhalten.` : undefined}
      dirty={JSON.stringify(draft) !== JSON.stringify(initialDraft)}
      busy={saving} buttonDisplayMode={buttonDisplayMode}
      onClose={() => { setForm(null); setFormError(''); setFields({}); setConflict(false); }}>
    <form className="feeding-form" onSubmit={submit}>
      <fieldset disabled={saving || conflict} className="feeding-fields">
        {form.kind !== 'void' && <>
          <label>Art
            <select required value={draft.planKind} onChange={e => change('planKind', e.target.value)}>
              <option value="standard">Standard</option>
              <option value="individual">Individuell</option>
            </select></label>
          <label>Futterart
            <input required maxLength={255} value={draft.foodText}
              onChange={e => change('foodText', e.target.value)} /></label>
          <label>Menge (optional)
            <input inputMode="decimal" value={draft.amountValue}
              onChange={e => change('amountValue', e.target.value)} /></label>
          <label>Einheit
            <select value={draft.amountUnit} onChange={e => change('amountUnit', e.target.value)}>
              <option value="">Bitte wählen</option><option value="g">g</option>
              <option value="ml">ml</option><option value="stueck">Stück</option>
            </select></label>
          <label>Wasser (optional)
            <input maxLength={255} value={draft.waterText}
              onChange={e => change('waterText', e.target.value)} /></label>
          <label>Zeiten/Häufigkeit (optional)
            <input maxLength={255} value={draft.scheduleText}
              onChange={e => change('scheduleText', e.target.value)} /></label>
          <label>Notiz (optional)
            <textarea maxLength={2000} value={draft.note}
              onChange={e => change('note', e.target.value)} /></label>
        </>}
        {form.kind !== 'normal' && <label>Grund
          <textarea required maxLength={500} value={draft.correctionReason}
            onChange={e => change('correctionReason', e.target.value)} /></label>}
      </fieldset>
      {formError && <p className="error" role="alert">{formError}</p>}
      {Object.values(fields).filter(Boolean).map((message, index) =>
        <p className="error" role="alert" key={index}>{message}</p>)}
      <div className="feeding-actions form-sheet-actions">
        <IconButton type="submit" icon="save" mode={buttonDisplayMode} disabled={saving || conflict}
          label={saving ? 'Speichern läuft …' : 'Speichern'} />
        <IconButton icon="close" className="ghost form-sheet-cancel-action"
          mode={buttonDisplayMode} label="Abbrechen" disabled={saving} onClick={event => {
          event.currentTarget.closest('.form-sheet')
            ?.querySelector<HTMLButtonElement>('.form-sheet-close')?.click();
        }} />
      </div>
    </form></FormSheet>}
    {notice && <p role="status">{notice}</p>}
    {error && <p className="error" role="alert">{error}</p>}
    {entries.length > 0 && <>
      <h4>Planverlauf</h4>
      <ol className="feeding-list">
        {entries.map(entry => <li key={entry.id}>
          <p>{planText(entry)}</p>
          <p>Von {entry.authorDisplayName || 'Unbekannt'} · erfasst {formatPlanTime(entry.recordedAt)}
            {entry.entryKind === 'correction' ? ` · Korrektur von #${entry.correctsEntryId}` : ''}
            {entry.entryKind === 'void' ? ` · Ungültig-Markierung von #${entry.correctsEntryId}` : ''}
            {entry.supersededById ? ` · ersetzt durch #${entry.supersededById}` : ''}
            {entry.isEffective ? ' · aktuell' : ''}</p>
          {entry.correctionReason && <p>Grund: {entry.correctionReason}</p>}
        </li>)}
      </ol>
    </>}
    {error && <button type="button" className="ghost" disabled={loading || saving}
      onClick={() => void load()}>Fütterungsplan neu laden</button>}
  </section>;
}

/** Übersicht für die Tagesliste: Plan + letztes Gewicht je Fall. */
export function FeedingOverview({ tenantId, returnReloadCounter, onOpenCase }: {
  tenantId: number;
  returnReloadCounter: number;
  onOpenCase: (caseId: number) => void;
}) {
  const [cases, setCases] = useState<OverviewCase[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [attempt, setAttempt] = useState(0);
  const loadedTenantRef = useRef<number | null>(null);

  useEffect(() => {
    let cancelled = false;
    setError('');
    // Stiller Reload bei Rückkehr aus der Fallakte: kein sichtbarer
    // Ladezustand, wenn die Übersicht für diesen Verein bereits
    // geladen ist; der Stand bleibt bis zum Ergebnis stehen.
    if (loadedTenantRef.current !== tenantId) setLoading(true);
    fetch(`api/feeding-plan.php?tenantId=${tenantId}`)
      .then(async response => {
        const body = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(body.error || 'Die Fütterungsübersicht konnte nicht geladen werden.');
        return body as { cases: OverviewCase[] };
      })
      .then(result => { if (!cancelled) { loadedTenantRef.current = tenantId; setCases(result.cases ?? []); } })
      .catch(loadError => {
        if (!cancelled) {
          setError(loadError instanceof Error
            ? loadError.message : 'Die Fütterungsübersicht konnte nicht geladen werden.');
        }
      })
      .finally(() => { if (!cancelled) setLoading(false); });
    return () => { cancelled = true; };
  }, [tenantId, attempt, returnReloadCounter]);

  return <section className="card feeding-overview" aria-label="Fütterungspläne und Gewichte">
    <h2>Fütterungspläne und Gewichte</h2>
    {loading ? <p role="status">Fütterungsübersicht wird geladen …</p>
      : error ? <div role="alert"><p className="error">{error}</p>
        <button type="button" onClick={() => setAttempt(value => value + 1)}>Erneut laden</button></div>
        : cases.length === 0
          ? <p>Keine aktiven Fälle sichtbar.</p>
          : <ul className="feeding-overview-list">{cases.map(item => <li key={item.caseId}>
            <div>
              <strong>{item.caseNumber}</strong>
              <span>{item.stationName}</span>
              <span>{item.effectivePlan
                ? `Plan: ${planText(item.effectivePlan)}`
                : 'Noch kein Fütterungsplan'}</span>
              <span>{item.latestWeight
                ? `Letztes Gewicht: ${item.latestWeight.weightGrams} g · ${formatPlanTime(item.latestWeight.occurredAt)}`
                : 'Noch kein Gewichtseintrag'}</span>
            </div>
            <button type="button" className="ghost" onClick={() => onOpenCase(item.caseId)}>
              Fallakte öffnen</button>
          </li>)}</ul>}
  </section>;
}
