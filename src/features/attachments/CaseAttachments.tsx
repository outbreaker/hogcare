import { useCallback, useEffect, useRef, useState, type FormEvent } from 'react';
import './attachments.css';
import { formatGermanDateTime } from '../../date-time';
import FormSheet from '../../FormSheet';
import IconButton, {
  ButtonIcon, normalizeButtonDisplayMode,
  type ButtonDisplayMode, type IconName,
} from '../../IconButton';

// Anhaenge der Fallakte (Issue #29): Fotos (Eingang/Verletzung/
// Verlauf/Auswilderung) und Dokumente (Labor/Roentgen/Tierarzt/
// Behoerde) mit Kategorie, Beschreibung und Zeitstempel. Dateien
// liefert nur der rechtegepruefte Endpunkt aus; Vorschau und
// Download laufen ueber dieselbe API, keine Direktlinks in den
// Storage. Labor allein sieht diesen Tab nie (kein Fallzugriff).
export type CaseAttachment = {
  id: number; caseId: number;
  alertId: number | null; clinicalEntryId: number | null;
  historyEntryId: number | null;
  origin: 'allgemein' | 'auffaelligkeit' | 'behandlung' | 'beobachtung';
  originLabel: string; isCasePhoto: boolean; canDelete: boolean;
  category: string; categoryLabel: string;
  description: string | null; originalName: string; mimeType: string;
  isImage: boolean; sizeBytes: number; uploadedByName: string | null;
  createdAt: string;
};
type Category = { key: string; label: string };
export type AttachmentTypeFilter = 'alle' | 'foto' | 'dokument';
export type AttachmentOriginFilter = 'alle' | CaseAttachment['origin'];

/** Filter im Anhaenge-Tab: Typ (Foto/Dokument), Herkunft
 * (allgemein/Meldung/Behandlung/Beobachtung) und Kategorie.
 * Alle Fotos/Dokumente der Akte stehen in einer Liste, auch
 * verknuepfte Bilder von Meldung/Eintrag/Beobachtung. */
export function filterAttachments(
  attachments: CaseAttachment[], type: AttachmentTypeFilter,
  origin: AttachmentOriginFilter, category: string,
): CaseAttachment[] {
  return attachments.filter(attachment =>
    (type === 'alle' || (type === 'foto') === attachment.isImage)
    && (origin === 'alle' || attachment.origin === origin)
    && (category === 'alle' || attachment.category === category));
}

// Sichtbar nur Typ und Groesse statt Dateiname (Christians
// Vorgabe 01.01.2027, Hash-Namen sagen nichts aus).
export function attachmentTypeLabel(mimeType: string): string {
  switch (mimeType) {
    case 'image/jpeg': return 'JPG';
    case 'image/png': return 'PNG';
    case 'image/webp': return 'WebP';
    case 'application/pdf': return 'PDF';
    default: return 'Datei';
  }
}
function formatSize(bytes: number): string {
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`;
  return `${(bytes / (1024 * 1024)).toFixed(1).replace('.', ',')} MB`;
}
function newKey() {
  if (typeof crypto !== 'undefined' && 'randomUUID' in crypto) return crypto.randomUUID();
  return `attachment-${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

// Bilder an Auffaelligkeitsmeldung, klinischem Eintrag (alle
// Arten), Beobachtung und direkt bei der Fallaufnahme
// (Migration 048/049): Auswahl im jeweiligen Formular, Anzeige
// als Miniaturen am Eintrag, nachtraeglich hinzufuegbar. Upload
// laeuft ueber denselben rechtegeprueften Endpunkt; Kategorie
// bestimmt der Server aus der Verknuepfung, nur Bilder.
export type AttachmentLink = {
  alertId?: number; clinicalEntryId?: number; historyEntryId?: number;
};
export type PendingImage = { file: File; key: string };
export const MAX_LINKED_IMAGES = 10;

export function pendingImages(files: FileList | File[]): PendingImage[] {
  return Array.from(files).map(file => ({ file, key: newKey() }));
}

/** Clientseitige Vorpruefung; der Server prueft Inhalt erneut. */
export function linkedImagesError(images: PendingImage[]): string {
  if (images.length > MAX_LINKED_IMAGES) {
    return `Bitte höchstens ${MAX_LINKED_IMAGES} Bilder auf einmal wählen.`;
  }
  for (const { file } of images) {
    if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)
      && !/\.(jpe?g|png|webp)$/i.test(file.name)) {
      return `„${file.name}“ ist kein Bild. Erlaubt sind JPG, PNG und WebP.`;
    }
    if (file.size > 10 * 1024 * 1024) {
      return `„${file.name}“ ist zu groß. Erlaubt sind maximal 10 MB je Bild.`;
    }
    if (file.size < 1) return `„${file.name}“ ist leer.`;
  }
  return '';
}

export function ImagePicker({ images, disabled, onChange, label,
  buttonDisplayMode }: {
  images: PendingImage[]; disabled?: boolean;
  onChange: (images: PendingImage[]) => void; label?: string;
  buttonDisplayMode?: ButtonDisplayMode;
}) {
  const cameraInput = useRef<HTMLInputElement>(null);
  const fileInput = useRef<HTMLInputElement>(null);
  const pickerLabel = label ?? 'Bilder (optional)';
  const addImages = (files: FileList | null) => {
    if (files && files.length > 0) {
      onChange([...images, ...pendingImages(files)]);
    }
  };
  // Zwei ausdrueckliche Wege statt eines reinen Bild-Inputs: Ein
  // solches oeffnet auf Android direkt die Fotoauswahl, die Kamera
  // ist dann nicht erreichbar (Nutzerfund 01.01.2027). Kamera nimmt
  // je ein Foto auf (capture), Dateien duerfen mehrere sein; beide
  // haengen an die bisherige Auswahl an, statt sie zu ersetzen.
  return <div className="attachments-picker" role="group"
    aria-label={pickerLabel}>
    <span className="attachments-picker-label">{pickerLabel}</span>
    <div className="attachments-picker-actions">
      <IconButton icon="camera" label="Foto mit Kamera aufnehmen"
        visibleLabel="Foto" mode={buttonDisplayMode}
        className="ghost"
        disabled={disabled || images.length >= MAX_LINKED_IMAGES}
        onClick={() => cameraInput.current?.click()} />
      <IconButton icon="upload" label="Vorhandene Bilder als Dateien auswählen"
        visibleLabel="Datei" mode={buttonDisplayMode}
        className="ghost"
        disabled={disabled || images.length >= MAX_LINKED_IMAGES}
        onClick={() => fileInput.current?.click()} />
    </div>
    <input ref={cameraInput} className="attachments-file-input"
      type="file" disabled={disabled} tabIndex={-1} aria-hidden="true"
      accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp"
      capture="environment"
      onChange={event => {
        addImages(event.target.files);
        event.target.value = '';
      }} />
    <input ref={fileInput} className="attachments-file-input"
      type="file" multiple disabled={disabled} tabIndex={-1}
      aria-hidden="true"
      accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp"
      onChange={event => {
        addImages(event.target.files);
        event.target.value = '';
      }} />
    <p className="muted">JPG, PNG oder WebP, max. {MAX_LINKED_IMAGES} Bilder
      à 10 MB; Bild-Metadaten (z. B. GPS) werden entfernt.</p>
    {images.length > 0 && <p role="status">
      {images.length} von {MAX_LINKED_IMAGES} Bildern ausgewählt.</p>}
    {images.length > 0 && <ul className="attachments-picker-list">
      {images.map(image => <li key={image.key}>
        <span>{attachmentTypeLabel(image.file.type)} · {formatSize(image.file.size)}</span>
        <button type="button" className="ghost" disabled={disabled}
          aria-label={`Ausgewähltes ${attachmentTypeLabel(image.file.type)}-Bild entfernen`}
          onClick={() => onChange(images.filter(item => item.key !== image.key))}>
          Entfernen</button>
      </li>)}
    </ul>}
  </div>;
}

/**
 * Bilder nacheinander an Meldung/Eintrag hochladen. Jeder Entwurf
 * behaelt seinen Idempotenz-Key; bereits hochgeladene meldet
 * onUploaded, damit ein Retry nur den Rest sendet und weder
 * Meldung/Eintrag noch Bilder doppelt entstehen.
 */
export async function uploadLinkedImages(options: {
  tenantId: number; caseId: number; link: AttachmentLink;
  images: PendingImage[]; csrfToken: string;
  onCsrfToken: (token: string) => void;
  onUploaded?: (image: PendingImage) => void;
}): Promise<void> {
  let token = options.csrfToken;
  for (const image of options.images) {
    const send = (csrf: string) => {
      const data = new FormData();
      data.set('tenantId', String(options.tenantId));
      data.set('caseId', String(options.caseId));
      if (options.link.alertId) data.set('alertId', String(options.link.alertId));
      if (options.link.clinicalEntryId) {
        data.set('clinicalEntryId', String(options.link.clinicalEntryId));
      }
      if (options.link.historyEntryId) {
        data.set('historyEntryId', String(options.link.historyEntryId));
      }
      // Ohne Verknuepfung: Aufnahmefoto (Kategorie Eingang).
      data.set('category', options.link.alertId ? 'auffaelligkeit'
        : options.link.clinicalEntryId ? 'behandlung'
        : options.link.historyEntryId ? 'beobachtung' : 'eingang');
      data.set('file', image.file);
      return fetch('api/case-attachments.php', {
        method: 'POST',
        headers: {
          'X-HogCare-Request': '1', 'X-CSRF-Token': csrf,
          'Idempotency-Key': image.key,
        },
        body: data,
      });
    };
    let response = await send(token);
    let body = await response.json().catch(() => ({}));
    if (response.status === 403 && body.code === 'csrf_invalid') {
      const fresh = await fetch('api/me.php').then(r => r.json()).catch(() => null);
      if (fresh?.csrfToken) {
        token = fresh.csrfToken;
        options.onCsrfToken(token);
        response = await send(token);
        body = await response.json().catch(() => ({}));
      }
    }
    if (!response.ok) {
      throw new Error(body.error
        || `Bild „${image.file.name}“ konnte nicht hochgeladen werden.`);
    }
    options.onUploaded?.(image);
  }
}

/**
 * Verknuepfte Bilder aller Zeilen einer Liste in EINEM Request
 * laden (Batch-Endpunkt), statt je Meldung/Eintrag einen eigenen
 * (N+1, auch fuer leere/eingeklappte Zeilen). Gleichzeitige
 * Mounts werden gesammelt und gemeinsam abgeschickt.
 */
type LinkedWaiter = {
  resolve: (attachments: CaseAttachment[]) => void;
  reject: (error: Error) => void;
};
const linkedQueues = new Map<number, Map<string, LinkedWaiter[]>>();

function linkedKey(link: AttachmentLink): string {
  return link.alertId ? `alert:${link.alertId}`
    : link.clinicalEntryId ? `clinical:${link.clinicalEntryId}`
    : `history:${link.historyEntryId}`;
}

/**
 * Bildaenderung an einer Verknuepfung melden, damit alle
 * Anzeigen derselben Meldung/des Eintrags (Uebersichtskarte,
 * Fallakte) ohne Seiten-Reload neu laden (Nutzerfund
 * 01.01.2027: geloeschtes Bild blieb auf der Karte sichtbar,
 * erst Reload raeumte es weg). Gleiches Muster wie
 * hogcare-cover-changed beim Aktenfoto.
 */
function notifyLinkedAttachmentsChanged(
  tenantId: number, link: AttachmentLink, origin?: string,
) {
  window.dispatchEvent(new CustomEvent(
    'hogcare-linked-attachments-changed',
    { detail: { tenantId, key: linkedKey(link), origin } }));
}

export function loadLinkedAttachments(
  tenantId: number, link: AttachmentLink,
): Promise<CaseAttachment[]> {
  const key = linkedKey(link);
  return new Promise((resolve, reject) => {
    let queue = linkedQueues.get(tenantId);
    if (!queue) {
      queue = new Map();
      linkedQueues.set(tenantId, queue);
      const scheduled = queue;
      setTimeout(() => {
        linkedQueues.delete(tenantId);
        const entries = [...scheduled.entries()];
        for (let start = 0; start < entries.length; start += 200) {
          const chunk = entries.slice(start, start + 200);
          const batch = chunk.map(([chunkKey]) => chunkKey).join(',');
          fetch(`api/case-attachments.php?tenantId=${tenantId}&batch=${batch}`)
            .then(async response => {
              const body = await response.json().catch(() => ({}));
              if (!response.ok) {
                throw new Error(body.error || 'Bilder konnten nicht geladen werden.');
              }
              for (const [chunkKey, waiters] of chunk) {
                const attachments = body.linked?.[chunkKey] ?? [];
                waiters.forEach(waiter => waiter.resolve(attachments));
              }
            })
            .catch((error: unknown) => {
              const failure = error instanceof Error
                ? error : new Error('Bilder konnten nicht geladen werden.');
              chunk.forEach(([, waiters]) =>
                waiters.forEach(waiter => waiter.reject(failure)));
            });
        }
      }, 0);
    }
    const waiters = queue.get(key) ?? [];
    waiters.push({ resolve, reject });
    queue.set(key, waiters);
  });
}

// Aktenfoto (Igel-Foto im Kreis) fuer Fallliste-/Tagesliste-
// Karten und den Fallakte-Kopf: aeltestes Eingangsbild der Akte,
// sonst aeltestes unverknuepftes Bild, sonst Initiale. Karten
// einer Liste sammeln ihre Fall-IDs in einem Batch-Request
// (cover=...) statt N+1; Auslieferung rechtegeprueft wie oben.
// Ohne Foto Igel-Symbol statt Initiale/Zahl (Nutzerfund).
type CoverWaiter = {
  resolve: (cover: CaseAttachment | null) => void;
  reject: (error: Error) => void;
};
const coverQueues = new Map<number, Map<number, CoverWaiter[]>>();

export function loadCaseCover(
  tenantId: number, caseId: number,
): Promise<CaseAttachment | null> {
  return new Promise((resolve, reject) => {
    let queue = coverQueues.get(tenantId);
    if (!queue) {
      queue = new Map();
      coverQueues.set(tenantId, queue);
      const scheduled = queue;
      setTimeout(() => {
        coverQueues.delete(tenantId);
        const entries = [...scheduled.entries()];
        for (let start = 0; start < entries.length; start += 200) {
          const chunk = entries.slice(start, start + 200);
          const cover = chunk.map(([id]) => id).join(',');
          fetch(`api/case-attachments.php?tenantId=${tenantId}&cover=${cover}`)
            .then(async response => {
              const body = await response.json().catch(() => ({}));
              if (!response.ok) {
                throw new Error(body.error || 'Aktenfoto konnte nicht geladen werden.');
              }
              for (const [id, waiters] of chunk) {
                const found = body.covers?.[String(id)] ?? null;
                waiters.forEach(waiter => waiter.resolve(found));
              }
            })
            .catch((error: unknown) => {
              const failure = error instanceof Error
                ? error : new Error('Aktenfoto konnte nicht geladen werden.');
              chunk.forEach(([, waiters]) =>
                waiters.forEach(waiter => waiter.reject(failure)));
            });
        }
      }, 0);
    }
    const waiters = queue.get(caseId) ?? [];
    waiters.push({ resolve, reject });
    queue.set(caseId, waiters);
  });
}

export function CasePhoto({ tenantId, caseId, label, className, onClick }: {
  tenantId: number; caseId: number; label: string; className?: string;
  onClick?: () => void;
}) {
  const [cover, setCover] = useState<CaseAttachment | null>(null);
  const [failed, setFailed] = useState(false);
  useEffect(() => {
    let alive = true;
    setCover(null); setFailed(false);
    loadCaseCover(tenantId, caseId)
      .then(found => { if (alive) setCover(found); })
      .catch(() => { if (alive) setFailed(true); });
    const onCoverChanged = (event: Event) => {
      const detail = (event as CustomEvent).detail;
      if (detail?.tenantId !== tenantId || detail?.caseId !== caseId) return;
      loadCaseCover(tenantId, caseId)
        .then(found => { if (alive) { setCover(found); setFailed(false); } })
        .catch(() => { if (alive) setFailed(true); });
    };
    window.addEventListener('hogcare-cover-changed', onCoverChanged);
    return () => {
      alive = false;
      window.removeEventListener('hogcare-cover-changed', onCoverChanged);
    };
  }, [tenantId, caseId]);
  const content = cover && !failed
    ? <img src={`api/case-attachments.php?tenantId=${tenantId}&caseId=${caseId}`
          + `&attachmentId=${cover.id}&inline=1`}
        alt="" loading="lazy" onError={() => setFailed(true)} />
    : <span className="case-photo-hedgehog">🦔</span>;
  // Klick aufs Akten-Icon oeffnet die Akte (Fall-/Tagesliste);
  // im Fallakte-Kopf bleibt es reine Anzeige.
  if (onClick) {
    return <button type="button"
      className={`case-photo case-photo-button${className ? ` ${className}` : ''}`}
      aria-label={`Fallakte ${label} öffnen`} title={`Fallakte ${label} öffnen`}
      onClick={onClick}>{content}</button>;
  }
  return <span className={`case-photo${className ? ` ${className}` : ''}`}
    aria-hidden="true">{content}</span>;
}

/**
 * Großansicht in der App statt rohes Bild in neuem Tab
 * (Testfund #267): Overlay mit Schließen-Button, Escape und
 * Klick auf den Hintergrund schließen, Bild vollständig
 * sichtbar (contain, kein Beschnitt), Fokus kehrt zum
 * Auslöser zurück.
 */
export function ImageLightbox({ src, alt, label, buttonDisplayMode,
  onClose }: {
  src: string; alt: string; label: string;
  buttonDisplayMode?: ButtonDisplayMode; onClose: () => void;
}) {
  const closeRef = useRef<HTMLButtonElement>(null);
  const onCloseRef = useRef(onClose);
  onCloseRef.current = onClose;
  useEffect(() => {
    const trigger = document.activeElement as HTMLElement | null;
    closeRef.current?.focus();
    const onKey = (event: KeyboardEvent) => {
      if (event.key === 'Escape') {
        event.preventDefault();
        event.stopPropagation(); onCloseRef.current();
      }
      // Nur der Schließen-Button ist fokussierbar: Tab bleibt
      // in der Großansicht statt im verdeckten Hintergrund.
      if (event.key === 'Tab') {
        event.preventDefault(); closeRef.current?.focus();
      }
    };
    const previousOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    document.addEventListener('keydown', onKey, true);
    return () => {
      document.removeEventListener('keydown', onKey, true);
      document.body.style.overflow = previousOverflow;
      trigger?.focus?.();
    };
  }, []);
  return <div className="attachments-lightbox" role="dialog"
    aria-modal="true" aria-label={label}
    onClick={event => { if (event.target === event.currentTarget) onClose(); }}>
    <figure className="attachments-lightbox-figure">
      <img src={src} alt={alt} />
      <figcaption>{label}</figcaption>
    </figure>
    <IconButton ref={closeRef} icon="close" label="Großansicht schließen"
      visibleLabel="Schließen" mode={buttonDisplayMode} alwaysText
      className="ghost attachments-lightbox-close form-sheet-cancel-action"
      onClick={onClose} />
  </div>;
}

/** Miniaturen + optional „Bild hinzufügen“ an Meldung/Eintrag. */
export function LinkedAttachments({ tenantId, caseId, link, canAdd, label,
  csrfToken, onCsrfToken, buttonDisplayMode, reloadCounter = 0 }: {
  tenantId: number; caseId: number; link: AttachmentLink;
  canAdd: boolean; label: string; csrfToken: string;
  onCsrfToken: (token: string) => void;
  buttonDisplayMode?: ButtonDisplayMode; reloadCounter?: number;
}) {
  const [attachments, setAttachments] = useState<CaseAttachment[]>([]);
  const [error, setError] = useState('');
  const [formOpen, setFormOpen] = useState(false);
  const [images, setImages] = useState<PendingImage[]>([]);
  const [formError, setFormError] = useState('');
  const [saving, setSaving] = useState(false);
  const [lightbox, setLightbox] = useState<CaseAttachment | null>(null);
  const alive = useRef(true);
  const request = useRef(0);

  useEffect(() => {
    alive.current = true;
    return () => { alive.current = false; };
  }, []);

  const load = useCallback(async () => {
    const current = ++request.current;
    try {
      const loaded = await loadLinkedAttachments(tenantId, link);
      if (!alive.current || current !== request.current) return;
      setAttachments(loaded);
      setError('');
    } catch (loadError) {
      if (!alive.current || current !== request.current) return;
      setError(loadError instanceof Error
        ? loadError.message : 'Bilder konnten nicht geladen werden.');
    }
  }, [tenantId, link.alertId, link.clinicalEntryId, link.historyEntryId]);

  useEffect(() => { void load(); }, [load, reloadCounter]);

  // Aenderungen aus dem Bearbeiten-Formular (Hinzufuegen/
  // Entfernen) sofort uebernehmen statt erst nach Reload;
  // Fehler beim Neuladen zeigt load() wie beim Erstladen.
  useEffect(() => {
    const onChanged = (event: Event) => {
      const detail = (event as CustomEvent).detail;
      if (detail?.tenantId !== tenantId
        || detail?.key !== linkedKey(link)) return;
      void load();
    };
    window.addEventListener('hogcare-linked-attachments-changed',
      onChanged);
    return () => window.removeEventListener(
      'hogcare-linked-attachments-changed', onChanged);
  }, [tenantId, link.alertId, link.clinicalEntryId,
    link.historyEntryId, load]);

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (saving || images.length === 0) return;
    const invalid = linkedImagesError(images);
    if (invalid) { setFormError(invalid); return; }
    setSaving(true);
    setFormError('');
    let uploadedCount = 0;
    try {
      await uploadLinkedImages({
        tenantId, caseId, link, images, csrfToken, onCsrfToken,
        onUploaded: uploaded => {
          uploadedCount += 1;
          setImages(previous =>
            previous.filter(item => item.key !== uploaded.key));
        },
      });
      if (!alive.current) return;
      setImages([]);
      setFormOpen(false);
      // Eigene Anzeige laedt ueber den Listener neu, andere
      // Anzeigen derselben Verknuepfung gleich mit.
      notifyLinkedAttachmentsChanged(tenantId, link);
    } catch (saveError) {
      // Teilfehler: Bereits hochgeladene Bilder sofort anzeigen,
      // nur der Rest bleibt fuer den Retry ausgewaehlt.
      if (uploadedCount > 0) {
        notifyLinkedAttachmentsChanged(tenantId, link);
      }
      if (alive.current) {
        setFormError(saveError instanceof Error
          ? saveError.message : 'Bilder konnten nicht hochgeladen werden.');
      }
    } finally {
      if (alive.current) setSaving(false);
    }
  }

  if (attachments.length === 0 && !canAdd && !error) return null;
  return <div className="attachments-linked">
    {error && <p className="error" role="alert">{error}{' '}
      <button type="button" className="ghost" onClick={() => void load()}>
        Bilder neu laden</button></p>}
    {attachments.length > 0 && <ul className="attachments-thumbs">
      {attachments.map(attachment => <li key={attachment.id}>
        <button type="button" className="attachments-thumb-button"
          aria-label={`Bild groß ansehen (${attachmentTypeLabel(attachment.mimeType)})`}
          onClick={() => setLightbox(attachment)}>
          <img src={`api/case-attachments.php?tenantId=${tenantId}&caseId=${caseId}`
              + `&attachmentId=${attachment.id}&inline=1`}
            alt={attachment.description || `${attachmentTypeLabel(attachment.mimeType)}-Bild`}
            loading="lazy" /></button>
      </li>)}
    </ul>}
    {canAdd && <div className="attachments-linked-actions">
      <IconButton icon="upload" label={`Bild hinzufügen: ${label}`}
        visibleLabel="Bild hinzufügen" mode={buttonDisplayMode}
        className="ghost" disabled={saving}
        onClick={() => { setFormError(''); setFormOpen(true); }} />
    </div>}
    {lightbox && <ImageLightbox
      src={`api/case-attachments.php?tenantId=${tenantId}&caseId=${caseId}`
        + `&attachmentId=${lightbox.id}&inline=1`}
      alt={lightbox.description
        || `${attachmentTypeLabel(lightbox.mimeType)}-Bild`}
      label={label} buttonDisplayMode={buttonDisplayMode}
      onClose={() => setLightbox(null)} />}
    {formOpen && <FormSheet open title="Bilder hinzufügen" subtitle={label}
      dirty={images.length > 0} busy={saving}
      buttonDisplayMode={buttonDisplayMode}
      onClose={() => { setFormOpen(false); setImages([]); setFormError(''); }}>
      <form className="attachments-form" onSubmit={submit}>
        <fieldset disabled={saving} className="attachments-fields">
          <ImagePicker images={images} disabled={saving} onChange={setImages}
            buttonDisplayMode={buttonDisplayMode} />
        </fieldset>
        {formError && <p className="error" role="alert">{formError}</p>}
        <div className="attachments-form-actions form-sheet-actions">
          <IconButton icon="upload" label="Bilder hochladen"
            visibleLabel="Hochladen" mode={buttonDisplayMode}
            type="submit" disabled={saving || images.length === 0} />
          <IconButton icon="close" label="Abbrechen" mode={buttonDisplayMode}
            disabled={saving} className="ghost attachments-cancel"
            onClick={event => {
              event.currentTarget.closest('.form-sheet')
                ?.querySelector<HTMLButtonElement>('.form-sheet-close')?.click();
            }} />
        </div>
      </form>
    </FormSheet>}
  </div>;
}

/**
 * Bilder einer Meldung im Bearbeiten-Formular (Nutzerfund
 * 01.01.2027): Hinzufügen/Entfernen gehört unter „Bearbeiten“,
 * nicht als eigener Button auf die Meldungskarte (dort bleiben
 * nur die Miniaturen). Änderungen wirken sofort (wie bisher an
 * der Karte), Fehler stehen im Formular; Rechte prüft der
 * Server (Upload nur Melder, Löschen Uploader/Admin/
 * Stationsleitung, canDelete je Bild aus der Liste).
 */
export function LinkedImagesEditor({ tenantId, caseId, link, canAdd, label,
  csrfToken, onCsrfToken, buttonDisplayMode, disabled = false,
  onStateChange }: {
  tenantId: number; caseId: number; link: AttachmentLink;
  canAdd: boolean; label: string; csrfToken: string;
  onCsrfToken: (token: string) => void;
  buttonDisplayMode?: ButtonDisplayMode; disabled?: boolean;
  // Ausgewaehlte, noch nicht hochgeladene Bilder sind ein Entwurf
  // des Bearbeiten-Formulars (Dirty-Rueckfrage), laufende
  // Bildoperationen sperren Speichern/Schliessen des Formulars.
  onStateChange?: (state: { busy: boolean; dirty: boolean }) => void;
}) {
  const [attachments, setAttachments] = useState<CaseAttachment[]>([]);
  const [images, setImages] = useState<PendingImage[]>([]);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [confirmId, setConfirmId] = useState<number | null>(null);
  const [loading, setLoading] = useState(true);
  const [lightbox, setLightbox] = useState<CaseAttachment | null>(null);
  const alive = useRef(true);
  const request = useRef(0);
  // Eigene Aenderungen nicht doppelt laden: Der Editor laedt nach
  // Upload/Entfernen selbst, andere Anzeigen ueber das Event.
  const origin = useRef(
    `editor-${Math.random().toString(36).slice(2)}`).current;
  useEffect(() => {
    alive.current = true;
    return () => { alive.current = false; };
  }, []);
  useEffect(() => {
    onStateChange?.({ busy, dirty: images.length > 0 });
  }, [busy, images.length, onStateChange]);
  useEffect(() => () => {
    onStateChange?.({ busy: false, dirty: false });
  }, [onStateChange]);
  const load = useCallback(async () => {
    const current = ++request.current;
    if (alive.current) setLoading(true);
    const query = new URLSearchParams({
      tenantId: String(tenantId), caseId: String(caseId),
    });
    if (link.alertId) query.set('alertId', String(link.alertId));
    if (link.clinicalEntryId) {
      query.set('clinicalEntryId', String(link.clinicalEntryId));
    }
    if (link.historyEntryId) {
      query.set('historyEntryId', String(link.historyEntryId));
    }
    try {
      const response = await fetch(`api/case-attachments.php?${query}`);
      const body = await response.json().catch(() => ({}));
      if (!response.ok) {
        throw new Error(body.error || 'Bilder konnten nicht geladen werden.');
      }
      if (alive.current && current === request.current) {
        setAttachments(body.attachments ?? []);
        setError('');
      }
    } catch (loadError) {
      // Nur der jüngste Load schreibt Fehler/Ladezustand, ein
      // verspäteter Alt-Load überschreibt keine frischen Daten.
      if (alive.current && current === request.current) {
        setError(loadError instanceof Error
          ? loadError.message : 'Bilder konnten nicht geladen werden.');
        throw loadError;
      }
      // Verspäteter Alt-Load: kein Fehler nach oben, sonst
      // überschriebe ein Aufrufer den frischen Zustand des
      // jüngeren Loads (Event-/Refresh-Race, Review #269).
    } finally {
      if (alive.current && current === request.current) {
        setLoading(false);
      }
    }
  }, [tenantId, caseId, link.alertId, link.clinicalEntryId,
    link.historyEntryId]);
  useEffect(() => {
    load().catch(() => undefined);
  }, [load]);
  // Aenderungen aus anderen Anzeigen (Anhaenge-Tab, Karte)
  // uebernehmen; eigene Events ignorieren (siehe origin).
  useEffect(() => {
    const onChanged = (event: Event) => {
      const detail = (event as CustomEvent).detail;
      if (detail?.tenantId !== tenantId
        || detail?.key !== linkedKey(link)
        || detail?.origin === origin) return;
      // load() schreibt Fehler nur als jüngster Load selbst.
      load().catch(() => undefined);
    };
    window.addEventListener('hogcare-linked-attachments-changed',
      onChanged);
    return () => window.removeEventListener(
      'hogcare-linked-attachments-changed', onChanged);
  }, [tenantId, link.alertId, link.clinicalEntryId,
    link.historyEntryId, load, origin]);
  // Nach erfolgreicher Serveraenderung darf ein fehlgeschlagener
  // Reload den Erfolg nicht als Upload-/Loeschfehler ausgeben.
  async function refreshAfterChange(success: string) {
    try {
      await load();
    } catch {
      if (alive.current) {
        setError(`${success} Die Bilderliste konnte nicht `
          + 'aktualisiert werden; bitte erneut öffnen.');
      }
    }
  }

  async function upload() {
    if (busy || images.length === 0) return;
    const invalid = linkedImagesError(images);
    if (invalid) { setError(invalid); return; }
    setBusy(true); setError('');
    let uploadedCount = 0;
    try {
      await uploadLinkedImages({
        tenantId, caseId, link, images, csrfToken, onCsrfToken,
        onUploaded: uploaded => {
          uploadedCount += 1;
          setImages(previous =>
            previous.filter(item => item.key !== uploaded.key));
        },
      });
      // Auch nach Unmount melden, sonst bleibt die Karte stale.
      notifyLinkedAttachmentsChanged(tenantId, link, origin);
      if (!alive.current) return;
      setImages([]);
      await refreshAfterChange('Bilder wurden hochgeladen.');
    } catch (uploadError) {
      // Teilfehler: Hochgeladene Bilder sofort auf Karte und im
      // Editor zeigen, nur der Rest bleibt fuer den Retry.
      if (uploadedCount > 0) {
        notifyLinkedAttachmentsChanged(tenantId, link, origin);
        if (alive.current) {
          await load().catch(() => undefined);
        }
      }
      if (alive.current) {
        setError(uploadError instanceof Error
          ? uploadError.message : 'Bilder konnten nicht hochgeladen werden.');
      }
    } finally {
      if (alive.current) setBusy(false);
    }
  }

  async function remove(attachment: CaseAttachment) {
    if (busy) return;
    setBusy(true); setError('');
    const send = (token: string) => {
      const data = new FormData();
      data.set('tenantId', String(tenantId));
      data.set('caseId', String(caseId));
      data.set('action', 'delete');
      data.set('attachmentId', String(attachment.id));
      return fetch('api/case-attachments.php', {
        method: 'POST',
        headers: { 'X-HogCare-Request': '1', 'X-CSRF-Token': token },
        body: data,
      });
    };
    try {
      let response = await send(csrfToken);
      let body = await response.json().catch(() => ({}));
      if (response.status === 403 && body.code === 'csrf_invalid') {
        const fresh = await fetch('api/me.php')
          .then(r => r.json()).catch(() => null);
        if (fresh?.csrfToken && alive.current) {
          onCsrfToken(fresh.csrfToken);
          response = await send(fresh.csrfToken);
          body = await response.json().catch(() => ({}));
        }
      }
      if (!response.ok) {
        throw new Error(body.error || 'Bild konnte nicht entfernt werden.');
      }
      window.dispatchEvent(new CustomEvent('hogcare-cover-changed',
        { detail: { tenantId, caseId } }));
      notifyLinkedAttachmentsChanged(tenantId, link, origin);
      if (!alive.current) return;
      setConfirmId(null);
      // Geloeschtes Bild sofort aus dem Editor nehmen, auch wenn
      // der anschliessende Reload scheitert.
      setAttachments(previous =>
        previous.filter(item => item.id !== attachment.id));
      await refreshAfterChange('Bild wurde entfernt.');
    } catch (removeError) {
      if (alive.current) {
        setError(removeError instanceof Error
          ? removeError.message : 'Bild konnte nicht entfernt werden.');
      }
    } finally {
      if (alive.current) setBusy(false);
    }
  }

  const locked = disabled || busy;
  const confirmTarget = attachments.find(item => item.id === confirmId
    && item.canDelete) ?? null;
  return <div className="attachments-editor" role="group"
    aria-label={`Bilder: ${label}`}>
    <span className="attachments-picker-label">Bilder</span>
    {loading && attachments.length === 0 && !error
      && <p className="attachments-loading" role="status"
        aria-busy="true">Bilder werden geladen …</p>}
    {error && <p className="error" role="alert">{error}</p>}
    {lightbox && <ImageLightbox
      src={`api/case-attachments.php?tenantId=${tenantId}&caseId=${caseId}`
        + `&attachmentId=${lightbox.id}&inline=1`}
      alt={lightbox.description
        || `${attachmentTypeLabel(lightbox.mimeType)}-Bild`}
      label={label} buttonDisplayMode={buttonDisplayMode}
      onClose={() => setLightbox(null)} />}
    {attachments.length > 0 && <ul className="attachments-thumbs">
      {attachments.map(attachment => <li key={attachment.id}
        className="attachments-editor-item">
        <span className="attachments-editor-thumb">
          <button type="button" className="attachments-thumb-button"
            aria-label={`Bild groß ansehen (${attachmentTypeLabel(attachment.mimeType)})`}
            onClick={() => setLightbox(attachment)}>
            <img src={`api/case-attachments.php?tenantId=${tenantId}&caseId=${caseId}`
                + `&attachmentId=${attachment.id}&inline=1`}
              alt={attachment.description
                || `${attachmentTypeLabel(attachment.mimeType)}-Bild`}
              loading="lazy" /></button>
          {/* Entfernen als X oben rechts auf dem Bild statt Button
              darunter (Nutzerfund 01.01.2027). Die Rueckfrage
              steht als lesbare Zeile unter der Bilderliste, nicht
              als Overlay auf dem Bild (Nutzerfund 01.01.2027:
              schwer lesbar, Text lief ueber den Bildrand). */}
          {attachment.canDelete && <IconButton icon="close" mode="icon"
            label={`Bild entfernen: ${label}`}
            className="attachments-editor-remove" disabled={locked}
            onClick={() => setConfirmId(attachment.id)} />}
        </span>
      </li>)}
    </ul>}
    {confirmTarget && <div className="attachments-editor-confirm-bar"
      role="alertdialog" aria-label="Bild wirklich entfernen?">
      <p><strong>Bild wirklich entfernen?</strong>{' '}
        Das Bild wird endgültig gelöscht.</p>
      <div className="attachments-editor-confirm-actions">
        <IconButton icon="trash" alwaysText
          label="Bild wirklich entfernen"
          visibleLabel="Wirklich entfernen"
          mode={buttonDisplayMode} className="ghost"
          disabled={locked}
          onClick={() => void remove(confirmTarget)} />
        <IconButton icon="close" alwaysText
          label="Entfernen abbrechen"
          visibleLabel="Abbrechen" mode={buttonDisplayMode}
          className="ghost form-sheet-cancel-action" autoFocus
          disabled={locked} onClick={() => setConfirmId(null)} />
      </div>
    </div>}
    {canAdd && <>
      <ImagePicker images={images} disabled={locked} onChange={setImages}
        label="Bild hinzufügen" buttonDisplayMode={buttonDisplayMode} />
      {images.length > 0 && <div className="attachments-linked-actions">
        <IconButton icon="upload" label={`Bilder hinzufügen: ${label}`}
          visibleLabel="Bilder hochladen" mode={buttonDisplayMode}
          disabled={locked} onClick={() => void upload()} />
      </div>}
    </>}
    <p className="muted">Bildänderungen werden sofort übernommen,
      unabhängig vom Speichern der Meldung.</p>
  </div>;
}

// Ansehen/Herunterladen sind echte Links (neuer Tab bzw.
// Download), sehen aber aus wie die uebrigen Buttons und folgen
// der persoenlichen Button-Darstellung (Nutzerfund 01.01.2027:
// vorher nur blaue Textlinks, weil button.ghost keine <a> trifft).
function AttachmentActionLink({ icon, label, visibleLabel, mode, href,
  download }: {
  icon: IconName; label: string; visibleLabel: string;
  mode?: ButtonDisplayMode; href: string; download?: string;
}) {
  const effective = normalizeButtonDisplayMode(mode);
  return <a className={`icon-button icon-button--${effective} ghost attachments-action-link`}
    href={href} {...(download
      ? { download }
      : { target: '_blank', rel: 'noreferrer' })}
    aria-label={label} title={label}>
    {effective !== 'text' && <ButtonIcon name={icon} />}
    {effective !== 'icon'
      && <span className="icon-button-label">{visibleLabel}</span>}
  </a>;
}

export default function CaseAttachments({ tenantId, caseId, closed, csrfToken, onCsrfToken, buttonDisplayMode }: {
  tenantId: number; caseId: number; closed: boolean;
  csrfToken: string; onCsrfToken: (token: string) => void;
  buttonDisplayMode?: ButtonDisplayMode;
}) {
  const [attachments, setAttachments] = useState<CaseAttachment[]>([]);
  const [categories, setCategories] = useState<Category[]>([]);
  const [canUpload, setCanUpload] = useState(false);
  const [canSetCover, setCanSetCover] = useState(false);
  const [typeFilter, setTypeFilter] = useState<AttachmentTypeFilter>('alle');
  const [originFilter, setOriginFilter] =
    useState<AttachmentOriginFilter>('alle');
  const [categoryFilter, setCategoryFilter] = useState('alle');
  const [starringId, setStarringId] = useState<number | null>(null);
  const [lightbox, setLightbox] = useState<CaseAttachment | null>(null);
  const [deleteCandidate, setDeleteCandidate] =
    useState<CaseAttachment | null>(null);
  const [deleting, setDeleting] = useState(false);
  const [deleteError, setDeleteError] = useState('');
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
  const cameraInput = useRef<HTMLInputElement>(null);
  const fileInput = useRef<HTMLInputElement>(null);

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
      // Verknuepfte Kategorien nur ueber Meldung/Eintrag, nicht frei.
      setCategories((body.categories ?? []).filter((item: Category) =>
        item.key !== 'auffaelligkeit' && item.key !== 'behandlung'
        && item.key !== 'beobachtung'));
      setCanUpload(body.canUpload === true);
      setCanSetCover(body.canSetCover === true);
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

  async function toggleCover(attachment: CaseAttachment) {
    if (starringId !== null || closed || !canSetCover) return;
    setStarringId(attachment.id);
    setError('');
    const send = (token: string) => {
      const data = new FormData();
      data.set('tenantId', String(tenantId));
      data.set('caseId', String(caseId));
      data.set('action', 'setCover');
      data.set('attachmentId', String(attachment.id));
      data.set('isCasePhoto', attachment.isCasePhoto ? '0' : '1');
      return fetch('api/case-attachments.php', {
        method: 'POST',
        headers: { 'X-HogCare-Request': '1', 'X-CSRF-Token': token },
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
      if (!response.ok) {
        throw new Error(body.error || 'Aktenfoto konnte nicht gespeichert werden.');
      }
      if (!alive.current) return;
      setNotice(attachment.isCasePhoto
        ? 'Stern entfernt – Aktenfoto ist wieder das älteste Eingangsbild.'
        : 'Als Aktenfoto markiert.');
      window.dispatchEvent(new CustomEvent('hogcare-cover-changed',
        { detail: { tenantId, caseId } }));
      await load();
    } catch (starError) {
      if (alive.current) {
        setError(starError instanceof Error
          ? starError.message : 'Aktenfoto konnte nicht gespeichert werden.');
      }
    } finally {
      if (alive.current) setStarringId(null);
    }
  }

  // Loeschen nur nach Bestaetigung im Dialog (roter Muelleimer
  // neben Herunterladen); der Server prueft Rechte erneut
  // (Uploader oder Admin/Stationsleitung, aktive Akte).
  async function deleteAttachment() {
    if (!deleteCandidate || deleting || closed) return;
    setDeleting(true);
    setDeleteError('');
    const send = (token: string) => {
      const data = new FormData();
      data.set('tenantId', String(tenantId));
      data.set('caseId', String(caseId));
      data.set('action', 'delete');
      data.set('attachmentId', String(deleteCandidate.id));
      return fetch('api/case-attachments.php', {
        method: 'POST',
        headers: { 'X-HogCare-Request': '1', 'X-CSRF-Token': token },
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
      if (!response.ok) {
        throw new Error(body.error || 'Anhang konnte nicht gelöscht werden.');
      }
      if (!alive.current) return;
      setDeleteCandidate(null);
      setNotice('Anhang gelöscht.');
      window.dispatchEvent(new CustomEvent('hogcare-cover-changed',
        { detail: { tenantId, caseId } }));
      // Verknuepftes Bild auch von Meldung/Eintrag-Karte nehmen.
      if (deleteCandidate.alertId || deleteCandidate.clinicalEntryId
        || deleteCandidate.historyEntryId) {
        notifyLinkedAttachmentsChanged(tenantId, {
          alertId: deleteCandidate.alertId ?? undefined,
          clinicalEntryId: deleteCandidate.clinicalEntryId ?? undefined,
          historyEntryId: deleteCandidate.historyEntryId ?? undefined,
        });
      }
      await load();
    } catch (deleteFailure) {
      if (alive.current) {
        setDeleteError(deleteFailure instanceof Error
          ? deleteFailure.message : 'Anhang konnte nicht gelöscht werden.');
      }
    } finally {
      if (alive.current) setDeleting(false);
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

  const filtered = filterAttachments(
    attachments, typeFilter, originFilter, categoryFilter);
  const filterActive = typeFilter !== 'alle' || originFilter !== 'alle'
    || categoryFilter !== 'alle';
  const presentCategories = [...new Map(attachments.map(attachment =>
    [attachment.category, attachment.categoryLabel])).entries()]
    .map(([key, label]) => ({ key, label }));

  return <section className="card attachments" aria-label="Anhänge">
    <div className="attachments-head">
      <h3>Anhänge</h3>
      {!closed && canUpload && <IconButton icon="upload"
        label="Foto oder Dokument hochladen" visibleLabel="Hochladen"
        mode={buttonDisplayMode} className="ghost"
        onClick={() => { setFormError(''); setFormOpen(true); }} />}
    </div>
    <p className="muted">Alle Fotos und Dokumente zu dieser Akte in einer
      Liste – auch Bilder an Auffälligkeitsmeldungen, klinischen Einträgen
      (Behandlung) und Beobachtungen. Mit dem Stern wird ein Bild zum
      Aktenfoto im Kreis. Erlaubt sind JPG, PNG, WebP und PDF bis
      10 MB; Bild-Metadaten (z. B. GPS) werden entfernt.</p>
    {closed && <p>Dieser Fall ist abgeschlossen – Anhänge sind nur lesbar.</p>}
    {notice && <p role="status">{notice}</p>}
    {error && <p className="error" role="alert">{error}</p>}
    {!loading && attachments.length > 0 && <div className="attachments-filters">
      <label>Typ
        <select value={typeFilter} aria-label="Anhänge nach Typ filtern"
          onChange={event =>
            setTypeFilter(event.target.value as AttachmentTypeFilter)}>
          <option value="alle">Alle</option>
          <option value="foto">Fotos</option>
          <option value="dokument">Dokumente</option>
        </select></label>
      <label>Herkunft
        <select value={originFilter} aria-label="Anhänge nach Herkunft filtern"
          onChange={event =>
            setOriginFilter(event.target.value as AttachmentOriginFilter)}>
          <option value="alle">Alle</option>
          <option value="allgemein">Allgemeiner Anhang</option>
          <option value="auffaelligkeit">Auffälligkeitsmeldung</option>
          <option value="behandlung">Behandlung / klinischer Eintrag</option>
          <option value="beobachtung">Beobachtung</option>
        </select></label>
      <label>Kategorie
        <select value={categoryFilter}
          aria-label="Anhänge nach Kategorie filtern"
          onChange={event => setCategoryFilter(event.target.value)}>
          <option value="alle">Alle</option>
          {presentCategories.map(item =>
            <option key={item.key} value={item.key}>{item.label}</option>)}
        </select></label>
      <span role="status">{filtered.length} von {attachments.length}</span>
      {filterActive && <button type="button" className="ghost"
        onClick={() => {
          setTypeFilter('alle'); setOriginFilter('alle');
          setCategoryFilter('alle');
        }}>Filter zurücksetzen</button>}
    </div>}
    {loading ? <p role="status">Anhänge werden geladen …</p>
      : attachments.length === 0
        ? <p>Noch keine Anhänge zu dieser Akte.</p>
        : filtered.length === 0
          ? <p>Keine Anhänge für diesen Filter.</p>
          : <ul className="attachments-list">
          {filtered.map(attachment => <li key={attachment.id} className="attachments-item">
            {attachment.isImage
              ? <button type="button" className="attachments-thumb-button"
                  aria-label={`${attachment.categoryLabel} groß ansehen (${attachmentTypeLabel(attachment.mimeType)})`}
                  onClick={() => setLightbox(attachment)}>
                  <img src={fileUrl(attachment, true)} alt={attachment.description
                    || `${attachment.categoryLabel} (${attachmentTypeLabel(attachment.mimeType)})`}
                    loading="lazy" /></button>
              : <span className="attachments-doc" aria-hidden="true">PDF</span>}
            <div className="attachments-meta">
              <strong>{attachment.categoryLabel}</strong>
              <span>{attachment.originLabel}</span>
              {attachment.description && <span>{attachment.description}</span>}
              <span>{attachmentTypeLabel(attachment.mimeType)} · {formatSize(attachment.sizeBytes)}</span>
              <span>{formatGermanDateTime(attachment.createdAt, { fallback: attachment.createdAt })}
                {attachment.uploadedByName ? ` · ${attachment.uploadedByName}` : ''}</span>
            </div>
            <div className="attachments-actions">
              {attachment.isImage && !closed && canSetCover
                && <IconButton icon="star"
                  label={attachment.isCasePhoto
                    ? `Stern entfernen, nicht mehr Aktenfoto (${attachment.categoryLabel})`
                    : `Als Aktenfoto markieren (${attachment.categoryLabel})`}
                  mode="icon"
                  aria-pressed={attachment.isCasePhoto}
                  className={`ghost attachments-star${
                    attachment.isCasePhoto ? ' attachments-star--active' : ''}`}
                  disabled={starringId !== null}
                  onClick={() => void toggleCover(attachment)} />}
              {attachment.isImage
                ? <IconButton icon="observation"
                    label={`Ansehen (${attachment.categoryLabel}, ${attachmentTypeLabel(attachment.mimeType)})`}
                    visibleLabel="Ansehen" mode={buttonDisplayMode}
                    className="ghost"
                    onClick={() => setLightbox(attachment)} />
                : <AttachmentActionLink icon="open"
                    label={`Öffnen (${attachment.categoryLabel}, ${attachmentTypeLabel(attachment.mimeType)})`}
                    visibleLabel="Öffnen" mode={buttonDisplayMode}
                    href={fileUrl(attachment, true)} />}
              <AttachmentActionLink icon="download"
                label={`Herunterladen (${attachment.categoryLabel}, ${attachmentTypeLabel(attachment.mimeType)})`}
                visibleLabel="Herunterladen" mode={buttonDisplayMode}
                href={fileUrl(attachment, false)}
                download={attachment.originalName} />
              {!closed && attachment.canDelete
                && <IconButton icon="trash"
                  label={`Anhang löschen (${attachment.categoryLabel}, ${attachmentTypeLabel(attachment.mimeType)})`}
                  mode="icon"
                  className="ghost attachments-delete"
                  disabled={deleting || starringId !== null}
                  onClick={() => {
                    setDeleteError('');
                    setDeleteCandidate(attachment);
                  }} />}
            </div>
          </li>)}
        </ul>}
    {error && <button type="button" className="ghost" disabled={loading}
      onClick={() => void load()}>Anhänge neu laden</button>}
    {deleteCandidate && !closed && <FormSheet open
      title="Anhang löschen?"
      subtitle={`${deleteCandidate.categoryLabel} · ${deleteCandidate.originLabel} · `
        + `${attachmentTypeLabel(deleteCandidate.mimeType)} · `
        + formatSize(deleteCandidate.sizeBytes)}
      dirty={false} busy={deleting} buttonDisplayMode={buttonDisplayMode}
      onClose={() => { setDeleteCandidate(null); setDeleteError(''); }}>
      <p>Dieser Anhang wird endgültig gelöscht und kann nicht
        wiederhergestellt werden.
        {deleteCandidate.isCasePhoto
          && ' Er ist aktuell das Aktenfoto; danach gilt wieder das'
            + ' älteste Eingangsbild bzw. unverknüpfte Bild.'}</p>
      {deleteError && <p className="error" role="alert">{deleteError}</p>}
      <div className="attachments-form-actions form-sheet-actions">
        <IconButton icon="trash" label="Anhang endgültig löschen"
          visibleLabel="Löschen" mode={buttonDisplayMode} alwaysText
          className="attachments-delete-confirm" disabled={deleting}
          onClick={() => void deleteAttachment()} />
        <IconButton icon="close" label="Abbrechen" mode={buttonDisplayMode}
          disabled={deleting} className="ghost attachments-cancel"
          onClick={event => {
            event.currentTarget.closest('.form-sheet')
              ?.querySelector<HTMLButtonElement>('.form-sheet-close')?.click();
          }} />
      </div>
    </FormSheet>}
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
          <div className="attachments-picker" role="group"
            aria-label="Datei (Foto oder PDF, max. 10 MB)">
            <span className="attachments-picker-label">
              Datei (Foto oder PDF, max. 10 MB)</span>
            <div className="attachments-picker-actions">
              <IconButton icon="camera" label="Foto mit Kamera aufnehmen"
                visibleLabel="Foto" mode={buttonDisplayMode}
                className="ghost" disabled={saving}
                onClick={() => cameraInput.current?.click()} />
              <IconButton icon="upload"
                label="Vorhandene Datei auswählen (Foto oder PDF)"
                visibleLabel="Datei" mode={buttonDisplayMode}
                className="ghost" disabled={saving}
                onClick={() => fileInput.current?.click()} />
            </div>
            <input ref={cameraInput} className="attachments-file-input"
              type="file" disabled={saving} tabIndex={-1} aria-hidden="true"
              accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp"
              capture="environment"
              onChange={event => {
                setFile(event.target.files?.[0] ?? null);
                pendingKey.current = null;
                event.target.value = '';
              }} />
            <input ref={fileInput} className="attachments-file-input"
              type="file" disabled={saving} tabIndex={-1} aria-hidden="true"
              accept="image/jpeg,image/png,image/webp,application/pdf,.jpg,.jpeg,.png,.webp,.pdf"
              onChange={event => {
                setFile(event.target.files?.[0] ?? null);
                pendingKey.current = null;
                event.target.value = '';
              }} />
          </div>
          {file && <p role="status">{attachmentTypeLabel(file.type)} · {formatSize(file.size)}</p>}
        </fieldset>
        {formError && <p className="error" role="alert">{formError}</p>}
        <div className="attachments-form-actions form-sheet-actions">
          <IconButton icon="upload" label="Anhang hochladen" visibleLabel="Hochladen"
            mode={buttonDisplayMode} type="submit" disabled={saving || !file} />
          <IconButton icon="close" label="Abbrechen" mode={buttonDisplayMode}
            disabled={saving} className="ghost attachments-cancel"
            onClick={event => {
              event.currentTarget.closest('.form-sheet')
                ?.querySelector<HTMLButtonElement>('.form-sheet-close')?.click();
            }} />
        </div>
      </form>
    </FormSheet>}
    {lightbox && <ImageLightbox src={fileUrl(lightbox, true)}
      alt={lightbox.description
        || `${lightbox.categoryLabel} (${attachmentTypeLabel(lightbox.mimeType)})`}
      label={lightbox.categoryLabel}
      buttonDisplayMode={buttonDisplayMode}
      onClose={() => setLightbox(null)} />}
  </section>;
}
