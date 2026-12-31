import { useCallback, useEffect, useRef, useState, type FormEvent } from 'react';
import './attachments.css';
import { formatGermanDateTime } from '../../date-time';
import FormSheet from '../../FormSheet';
import IconButton, { type ButtonDisplayMode } from '../../IconButton';

// Anhaenge der Fallakte (Issue #29): Fotos (Eingang/Verletzung/
// Verlauf/Auswilderung) und Dokumente (Labor/Roentgen/Tierarzt/
// Behoerde) mit Kategorie, Beschreibung und Zeitstempel. Dateien
// liefert nur der rechtegepruefte Endpunkt aus; Vorschau und
// Download laufen ueber dieselbe API, keine Direktlinks in den
// Storage. Labor allein sieht diesen Tab nie (kein Fallzugriff).
export type CaseAttachment = {
  id: number; caseId: number; category: string; categoryLabel: string;
  description: string | null; originalName: string; mimeType: string;
  isImage: boolean; sizeBytes: number; uploadedByName: string | null;
  createdAt: string;
};
type Category = { key: string; label: string };

function formatSize(bytes: number): string {
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`;
  return `${(bytes / (1024 * 1024)).toFixed(1).replace('.', ',')} MB`;
}
function newKey() {
  if (typeof crypto !== 'undefined' && 'randomUUID' in crypto) return crypto.randomUUID();
  return `attachment-${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

export default function CaseAttachments({ tenantId, caseId, closed, csrfToken, onCsrfToken, buttonDisplayMode }: {
  tenantId: number; caseId: number; closed: boolean;
  csrfToken: string; onCsrfToken: (token: string) => void;
  buttonDisplayMode?: ButtonDisplayMode;
}) {
  const [attachments, setAttachments] = useState<CaseAttachment[]>([]);
  const [categories, setCategories] = useState<Category[]>([]);
  const [canUpload, setCanUpload] = useState(false);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [formOpen, setFormOpen] = useState(false);
  const [category, setCategory] = useState('verlauf');
  const [description, setDescription] = useState('');
  const [file, setFile] = useState<File | null>(null);
  const [formError, setFormError] = useState('');
  const [saving, setSaving] = useState(false);
  const alive = useRef(true);
  const request = useRef(0);
  const savingRef = useRef(false);
  // Idempotenz: gleicher Entwurf behaelt seinen Schluessel, damit ein
  // Retry nach Netzabbruch kein Duplikat anlegt.
  const pendingKey = useRef<string | null>(null);

  useEffect(() => {
    alive.current = true;
    return () => { alive.current = false; };
  }, []);

  const load = useCallback(async () => {
    const current = ++request.current;
    setLoading(true);
    try {
      const response = await fetch(
        `api/case-attachments.php?tenantId=${tenantId}&caseId=${caseId}`);
      const body = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(body.error || 'Anhänge konnten nicht geladen werden.');
      if (!alive.current || current !== request.current) return;
      setAttachments(body.attachments ?? []);
      setCategories(body.categories ?? []);
      setCanUpload(body.canUpload === true);
      setError('');
    } catch (loadError) {
      if (!alive.current || current !== request.current) return;
      setError(loadError instanceof Error ? loadError.message : 'Anhänge konnten nicht geladen werden.');
    } finally {
      if (alive.current && current === request.current) setLoading(false);
    }
  }, [tenantId, caseId]);

  useEffect(() => { void load(); }, [load]);

  function fileUrl(attachment: CaseAttachment, inline: boolean) {
    return `api/case-attachments.php?tenantId=${tenantId}&caseId=${caseId}`
      + `&attachmentId=${attachment.id}${inline ? '&inline=1' : ''}`;
  }

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (savingRef.current) return;
    if (!file) {
      setFormError('Bitte eine Datei wählen (Foto oder PDF, max. 10 MB).');
      return;
    }
    if (file.size > 10 * 1024 * 1024) {
      setFormError('Die Datei ist zu groß. Erlaubt sind maximal 10 MB.');
      return;
    }
    savingRef.current = true;
    setSaving(true);
    setFormError('');
    pendingKey.current ??= newKey();
    const send = async (token: string) => {
      const data = new FormData();
      data.set('tenantId', String(tenantId));
      data.set('caseId', String(caseId));
      data.set('category', category);
      data.set('description', description.trim());
      data.set('file', file);
      return fetch('api/case-attachments.php', {
        method: 'POST',
        headers: {
          'X-HogCare-Request': '1', 'X-CSRF-Token': token,
          'Idempotency-Key': pendingKey.current ?? '',
        },
        body: data,
      });
    };
    try {
      let response = await send(csrfToken);
      let body = await response.json().catch(() => ({}));
      if (response.status === 403 && body.code === 'csrf_invalid') {
        const fresh = await fetch('api/me.php').then(r => r.json()).catch(() => null);
        if (fresh?.csrfToken && alive.current) {
          onCsrfToken(fresh.csrfToken);
          response = await send(fresh.csrfToken);
          body = await response.json().catch(() => ({}));
        }
      }
      if (!response.ok) throw new Error(body.error || 'Upload fehlgeschlagen.');
      if (!alive.current) return;
      setFormOpen(false);
      resetDraft();
      setNotice(body.replayed ? 'Anhang war bereits gespeichert.' : 'Anhang hochgeladen.');
      await load();
    } catch (saveError) {
      if (alive.current) {
        setFormError(saveError instanceof Error ? saveError.message : 'Upload fehlgeschlagen.');
      }
    } finally {
      savingRef.current = false;
      if (alive.current) setSaving(false);
    }
  }

  const dirty = file !== null || description.trim() !== '' || category !== 'verlauf';

  // Verwerfen setzt den Entwurf wirklich zurueck, sonst taucht die
  // verworfene Datei beim erneuten Oeffnen wieder auf.
  function resetDraft() {
    setFile(null);
    setDescription('');
    setCategory('verlauf');
    setFormError('');
    pendingKey.current = null;
  }

  return <section className="card attachments" aria-label="Anhänge">
    <div className="attachments-head">
      <h3>Anhänge</h3>
      {!closed && canUpload && <IconButton icon="upload"
        label="Foto oder Dokument hochladen" visibleLabel="Hochladen"
        mode={buttonDisplayMode} className="ghost"
        onClick={() => { setFormError(''); setFormOpen(true); }} />}
    </div>
    <p className="muted">Fotos und Dokumente zu dieser Akte, z. B. Eingang,
      Verletzung, Verlauf, Auswilderung, Labor-PDF, Röntgen, Tierarztbericht
      oder behördliche Unterlagen. Erlaubt sind JPG, PNG, WebP und PDF bis
      10 MB; Bild-Metadaten (z. B. GPS) werden entfernt.</p>
    {closed && <p>Dieser Fall ist abgeschlossen – Anhänge sind nur lesbar.</p>}
    {notice && <p role="status">{notice}</p>}
    {error && <p className="error" role="alert">{error}</p>}
    {loading ? <p role="status">Anhänge werden geladen …</p>
      : attachments.length === 0
        ? <p>Noch keine Anhänge zu dieser Akte.</p>
        : <ul className="attachments-list">
          {attachments.map(attachment => <li key={attachment.id} className="attachments-item">
            {attachment.isImage
              ? <a href={fileUrl(attachment, true)} target="_blank" rel="noreferrer"
                  aria-label={`${attachment.categoryLabel} groß ansehen: ${attachment.originalName}`}>
                  <img src={fileUrl(attachment, true)} alt={attachment.description
                    || `${attachment.categoryLabel}: ${attachment.originalName}`}
                    loading="lazy" /></a>
              : <span className="attachments-doc" aria-hidden="true">PDF</span>}
            <div className="attachments-meta">
              <strong>{attachment.categoryLabel}</strong>
              {attachment.description && <span>{attachment.description}</span>}
              <span>{attachment.originalName} · {formatSize(attachment.sizeBytes)}</span>
              <span>{formatGermanDateTime(attachment.createdAt, { fallback: attachment.createdAt })}
                {attachment.uploadedByName ? ` · ${attachment.uploadedByName}` : ''}</span>
            </div>
            <div className="attachments-actions">
              <a className="ghost attachments-download" href={fileUrl(attachment, true)}
                target="_blank" rel="noreferrer">
                {attachment.isImage ? 'Ansehen' : 'Öffnen'}</a>
              <a className="ghost attachments-download" href={fileUrl(attachment, false)}
                download={attachment.originalName}>Herunterladen</a>
            </div>
          </li>)}
        </ul>}
    {error && <button type="button" className="ghost" disabled={loading}
      onClick={() => void load()}>Anhänge neu laden</button>}
    {formOpen && !closed && <FormSheet open
      title="Foto oder Dokument hochladen"
      subtitle="Die Datei wird nur für Berechtigte dieser Akte ausgeliefert."
      dirty={dirty} busy={saving} buttonDisplayMode={buttonDisplayMode}
      onClose={() => { setFormOpen(false); resetDraft(); }}>
      <form className="attachments-form" onSubmit={submit}>
        <fieldset disabled={saving} className="attachments-fields">
          <label>Kategorie
            <select required value={category}
              onChange={event => { setCategory(event.target.value); pendingKey.current = null; }}>
              {categories.map(item =>
                <option key={item.key} value={item.key}>{item.label}</option>)}
            </select></label>
          <label>Beschreibung (optional)
            <textarea maxLength={500} rows={2} value={description}
              onChange={event => { setDescription(event.target.value); pendingKey.current = null; }} /></label>
          <label>Datei (Foto oder PDF, max. 10 MB)
            <input type="file" required
              accept="image/jpeg,image/png,image/webp,application/pdf,.jpg,.jpeg,.png,.webp,.pdf"
              onChange={event => {
                setFile(event.target.files?.[0] ?? null);
                pendingKey.current = null;
              }} /></label>
          {file && <p role="status">{file.name} · {formatSize(file.size)}</p>}
        </fieldset>
        {formError && <p className="error" role="alert">{formError}</p>}
        <div className="attachments-form-actions form-sheet-actions">
          <IconButton icon="upload" label="Anhang hochladen" visibleLabel="Hochladen"
            mode={buttonDisplayMode} type="submit" disabled={saving || !file} />
          <button disabled={saving} type="button" className="ghost attachments-cancel"
            onClick={event => {
              event.currentTarget.closest('.form-sheet')
                ?.querySelector<HTMLButtonElement>('.form-sheet-close')?.click();
            }}>Abbrechen</button>
        </div>
      </form>
    </FormSheet>}
  </section>;
}
