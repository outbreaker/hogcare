import { useEffect, useRef, useState } from 'react';
import IconButton, { type ButtonDisplayMode } from '../../IconButton';
import './cases.css';

export type ContactPerson = {
  knownContactId?: number | null;
  name: string; street: string; postalCode: string; city: string;
  phone: string; mobile: string; email: string; relationship: string; note: string;
};

export const emptyContactPerson = (): ContactPerson => ({
  name: '', street: '', postalCode: '', city: '', phone: '', mobile: '',
  email: '', relationship: '', note: '',
});

const fields: { key: Exclude<keyof ContactPerson, 'knownContactId'>; label: string; type?: string; autoComplete?: string; wide?: boolean }[] = [
  { key: 'name', label: 'Name', autoComplete: 'name' },
  { key: 'street', label: 'Straße und Hausnummer', autoComplete: 'street-address' },
  { key: 'postalCode', label: 'PLZ', autoComplete: 'postal-code' },
  { key: 'city', label: 'Ort', autoComplete: 'address-level2' },
  { key: 'phone', label: 'Telefon', type: 'tel', autoComplete: 'tel' },
  { key: 'mobile', label: 'Mobiltelefon', type: 'tel', autoComplete: 'tel' },
  { key: 'email', label: 'E-Mail', type: 'email', autoComplete: 'email' },
  { key: 'relationship', label: 'Beziehung/Rolle', wide: true },
];

export function ContactEditor({ open, initialValue, externalErrors, onCancel, onSave,
  label = 'Kontaktperson', tenantId, caseId, csrfToken, onCsrfToken,
  buttonDisplayMode, initialQuery }: {
  open: boolean; tenantId?: number; caseId?: number; csrfToken?: string;
  // Persoenliche Button-Darstellung (#180) gilt auch im Kontakt-Dialog.
  buttonDisplayMode?: ButtonDisplayMode;
  // Such-Vorbelegung, z. B. Findername aus der Aufnahme: bekannte
  // Kontakte gleich gefiltert, Neuanlage mit dem Namen vorbelegt.
  initialQuery?: string;
  onCsrfToken?: (token: string) => void;
  label?: string;
  initialValue: ContactPerson | null;
  externalErrors?: Record<string, string>;
  onCancel: () => void;
  onSave: (contact: ContactPerson | null) => void | Promise<void>;
}) {
  const [draft, setDraft] = useState<ContactPerson>(emptyContactPerson);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [saveError, setSaveError] = useState('');
  const [saving, setSaving] = useState(false);
  const [mode, setMode] = useState<'search' | 'form'>('form');
  const [query, setQuery] = useState('');
  const [results, setResults] = useState<ContactPerson[]>([]);
  const [searchState, setSearchState] = useState<'idle'|'loading'|'error'>('idle');
  const [duplicates, setDuplicates] = useState<ContactPerson[]>([]);
  const [createdId, setCreatedId] = useState<number | null>(null);
  const searchSeq = useRef(0);
  const onCancelRef = useRef(onCancel);
  onCancelRef.current = onCancel;
  const savingRef = useRef(saving);
  savingRef.current = saving;
  const dialogRef = useRef<HTMLElement>(null);

  useEffect(() => {
    if (!open) return;
    const previouslyFocused = document.activeElement instanceof HTMLElement
      ? document.activeElement : null;
    const closeOnEscape = (event: KeyboardEvent) => {
      if (event.key === 'Escape' && !savingRef.current) {
        event.preventDefault();
        onCancelRef.current();
      } else if (event.key === 'Tab') {
        const controls = dialogRef.current?.querySelectorAll<HTMLElement>(
          'button:not([disabled]), input:not([disabled]), textarea:not([disabled])',
        );
        if (!controls?.length) return;
        const first = controls[0];
        const last = controls[controls.length - 1];
        if (event.shiftKey && document.activeElement === first) {
          event.preventDefault();
          last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
          event.preventDefault();
          first.focus();
        }
      }
    };
    document.addEventListener('keydown', closeOnEscape);
    return () => {
      document.removeEventListener('keydown', closeOnEscape);
      previouslyFocused?.focus();
    };
  }, [open]);

  useEffect(() => {
    if (open) {
      setMode(!initialValue && tenantId ? 'search' : 'form');
      searchSeq.current++; setQuery(initialQuery ?? ''); setResults([]); setDuplicates([]); setCreatedId(null); setSearchState('idle');
      setDraft(initialValue ? { ...initialValue } : emptyContactPerson());
      setErrors(externalErrors ?? {});
      setSaveError('');
    }
  }, [open, initialValue, externalErrors, initialQuery]);

  useEffect(() => {
    if (!open || mode !== 'search' || !tenantId) return;
    // Veraltete Treffer sofort verwerfen: Sie gehoeren zur alten
    // Eingabe und duerfen nicht mehr auswaehlbar sein.
    setResults([]);
    const timer = window.setTimeout(() => {
      const seq = ++searchSeq.current; setSearchState('loading');
      fetch(`api/known-contacts.php?tenantId=${tenantId}${caseId ? `&caseId=${caseId}` : ''}&q=${encodeURIComponent(query.trim())}`)
        .then(async response => {
          const data = await response.json().catch(() => ({}));
          if (seq !== searchSeq.current) return;
          if (!response.ok) throw new Error(data.error || 'Suche fehlgeschlagen.');
          setResults((data.contacts ?? []).map((c: Partial<ContactPerson>) => ({
            ...emptyContactPerson(), ...Object.fromEntries(Object.entries(c).map(([k,v]) => [k, v ?? ''])),
          })));
          setSearchState('idle');
        }).catch(() => { if (seq === searchSeq.current) setSearchState('error'); });
    }, 250);
    return () => { window.clearTimeout(timer); searchSeq.current++; };
  }, [open, mode, tenantId, caseId, query]);

  if (!open) return null;

  const set = (key: Exclude<keyof ContactPerson, 'knownContactId'>) => (
    event: React.ChangeEvent<HTMLInputElement | HTMLTextAreaElement>,
  ) => {
    const value = event.target.value;
    setDraft(current => ({ ...current, [key]: value }));
    setErrors(current => ({ ...current, [key]: '' })); setDuplicates([]); setCreatedId(null);
    setSaveError('');
  };

  async function submit(event: React.FormEvent) {
    event.preventDefault();
    const email = draft.email.trim();
    if (email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
      setErrors(current => ({ ...current, email: 'Bitte geben Sie eine gültige E-Mail-Adresse ein.' }));
      return;
    }
    setSaving(true);
    setSaveError('');
    try {
      const normalized = Object.fromEntries(
        Object.entries(draft).filter(([key]) => key !== 'knownContactId')
          .map(([key, value]) => [key, typeof value === 'string' ? value.trim() : value]),
      ) as ContactPerson;
      if (!Object.values(normalized).some(Boolean)) { await onSave(null); onCancel(); return; }
      if (!initialValue && tenantId && createdId === null) {
        const request = (token: string) => fetch('api/known-contacts.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'X-HogCare-Request': '1', 'X-CSRF-Token': token },
          body: JSON.stringify({ tenantId, contact: normalized, confirmDuplicate: duplicates.length > 0 }),
        });
        let response = await request(csrfToken ?? '');
        let data = await response.json().catch(() => ({}));
        if (response.status === 403 && data.code === 'csrf_invalid') {
          // Rotiertes/veraltetes Token ist kein Rechte-Fehler: frisches
          // Token holen und einmal wiederholen (Muster wie sonst im
          // Code), statt still auf den Snapshot zurueckzufallen.
          const me = await fetch('api/me.php');
          const fresh = me.ok ? await me.json().catch(() => null) : null;
          if (fresh?.csrfToken) {
            onCsrfToken?.(fresh.csrfToken);
            response = await request(fresh.csrfToken);
            data = await response.json().catch(() => ({}));
          }
        }
        if (response.status === 409 && Array.isArray(data.duplicates)) {
          setDuplicates(data.duplicates.map((c: Partial<ContactPerson>) => ({
            ...emptyContactPerson(), ...Object.fromEntries(Object.entries(c).map(([k,v]) => [k, v ?? ''])),
          })));
          setSaveError('Möglicher vorhandener Kontakt: Bitte auswählen oder ausdrücklich neu anlegen.');
          return;
        }
        if (!response.ok && response.status === 403 && data.code === 'csrf_invalid') {
          // Auch nach Refresh ungueltig: sichtbar fehlschlagen, nie
          // als Paeppler-Fallback einen Snapshot ohne Referenz speichern.
          throw new Error('Die Sitzung muss erneut angemeldet werden.');
        } else if (!response.ok && response.status === 403 && caseId) {
          // Echter Rechte-403: Paeppler im eigenen Fall, keine
          // Vereinsliste/Anlage, Kontakt wird als Fall-Snapshot
          // gespeichert (ohne Referenz).
          normalized.knownContactId = null;
        } else if (!response.ok) {
          // Server-Feldfehler (contact.<feld>) ans Formular uebernehmen
          // statt nur die allgemeine Meldung zu zeigen.
          if (data.fields && typeof data.fields === 'object') {
            const fieldErrors: Record<string, string> = {};
            for (const [key, message] of Object.entries(data.fields)) {
              const field = key.startsWith('contact.') ? key.slice('contact.'.length) : key;
              if (typeof message === 'string' && (field === 'note' || fields.some(f => f.key === field))) {
                fieldErrors[field] = message;
              }
            }
            if (Object.keys(fieldErrors).length > 0) setErrors(fieldErrors);
          }
          throw new Error(data.error || 'Kontakt konnte nicht angelegt werden.');
        }
        if (response.ok) {
          normalized.knownContactId = data.contact?.knownContactId ?? null;
          setCreatedId(normalized.knownContactId ?? null);
        }
      }
      // Bearbeiten im Fall aendert nur den Fall-Snapshot, nicht den
      // gemeinsamen Kontakt; Referenz daher loesen.
      if (createdId !== null) normalized.knownContactId = createdId;
      if (initialValue) {
        const unchanged = fields.every(f => (initialValue[f.key] ?? '') === normalized[f.key])
          && (initialValue.note ?? '') === normalized.note;
        normalized.knownContactId = unchanged ? (initialValue.knownContactId ?? null) : null;
      }
      await onSave(normalized);
      onCancel();
    } catch (error) {
      if (error instanceof Error && 'fieldErrors' in error
        && typeof error.fieldErrors === 'object' && error.fieldErrors !== null) {
        setErrors(error.fieldErrors as Record<string, string>);
      }
      setSaveError(error instanceof Error ? error.message : `${label} konnte nicht gespeichert werden.`);
    } finally {
      setSaving(false);
    }
  }

  return <div className="cases-contact-overlay" onMouseDown={event => {
    if (event.target === event.currentTarget && !saving) onCancel();
  }}>
    <section ref={dialogRef} className="cases-contact-dialog" role="dialog" aria-modal="true" aria-labelledby="contact-title">
      <header className="cases-contact-dialog-head">
        <div><h2 id="contact-title">{initialValue ? `${label} bearbeiten` : `${label} hinzufügen`}</h2>
          <p>Alle Angaben sind freiwillig.</p></div>
        <IconButton icon="close" label="Schließen" mode={buttonDisplayMode}
          className="ghost cases-contact-close" disabled={saving} onClick={onCancel} />
      </header>
      {mode === 'search' ? <div className="cases-contact-form cases-contact-search">
        <p>Bekannten Kontakt suchen und auswählen oder direkt neu anlegen.</p>
        <IconButton icon="person-plus" label="Neuen Kontakt anlegen" mode={buttonDisplayMode}
          className="cases-contact-create" disabled={saving}
          onClick={() => { searchSeq.current++; setResults([]);
            setDraft(d => d.name.trim() ? d : { ...d, name: (initialQuery ?? '').trim() });
            setMode('form'); }} />
        <label>Suche (Name, Telefon, E-Mail oder Ort)
          <input autoFocus value={query} onChange={event => { searchSeq.current++; setResults([]); setQuery(event.target.value); }} /></label>
        {searchState === 'loading' && <p>Suche läuft …</p>}
        {searchState === 'error' && <p className="error" role="alert">Suche fehlgeschlagen. Neuanlage ist möglich.</p>}
        {searchState === 'idle' && results.length === 0 && <p>Keine bekannten Kontakte gefunden.</p>}
        <ul className="cases-known-contacts">
          {results.map(contact => <li key={contact.knownContactId}>
            <span><strong>{contact.name || 'Ohne Namen'}</strong>{[contact.city, contact.phone || contact.mobile, contact.email].filter(Boolean).length ? ' · ' + [contact.city, contact.phone || contact.mobile, contact.email].filter(Boolean).join(' · ') : ''}</span>
            <IconButton icon="check" visibleLabel="Auswählen" mode={buttonDisplayMode}
              label={`Kontakt ${contact.name || 'ohne Namen'} auswählen`}
              disabled={saving} onClick={async () => {
              setSaving(true);
              try { await onSave(contact); onCancel(); }
              catch (error) { setSaveError(error instanceof Error ? error.message : 'Auswahl fehlgeschlagen.'); }
              finally { setSaving(false); }
            }} /></li>)}
        </ul>
        {saveError && <p className="error" role="alert">{saveError}</p>}
        <div className="cases-contact-actions">
          <IconButton icon="close" label="Abbrechen" mode={buttonDisplayMode}
            className="ghost cases-contact-cancel" onClick={onCancel} />
        </div>
      </div> : <form className="cases-contact-form" noValidate onSubmit={submit}>
        <div className="cases-contact-fields">
          {fields.map(field => <label key={field.key} className={field.wide ? 'wide' : ''}>
            {field.label}
            <input type={field.type ?? 'text'} autoComplete={field.autoComplete}
              autoFocus={field.key === 'name'} value={draft[field.key]}
              aria-invalid={Boolean(errors[field.key])}
              aria-describedby={errors[field.key] ? `contact-error-${field.key}` : undefined}
              onChange={set(field.key)} />
            {errors[field.key] && <span id={`contact-error-${field.key}`} className="field-error" role="alert">
              {errors[field.key]}</span>}
          </label>)}
          <label className="wide">Notiz
            <textarea rows={3} value={draft.note} onChange={set('note')}
              aria-invalid={Boolean(errors.note)}
              aria-describedby={errors.note ? 'contact-error-note' : undefined} />
            {errors.note && <span id="contact-error-note" className="field-error" role="alert">{errors.note}</span>}
          </label>
        </div>
        {duplicates.length > 0 && <div><p>Mögliche vorhandene Kontakte:</p>
          <ul className="cases-known-contacts">{duplicates.map(contact => <li key={contact.knownContactId}>
            <span><strong>{contact.name || 'Ohne Namen'}</strong>{[contact.city, contact.phone || contact.mobile, contact.email].filter(Boolean).length ? ' · ' + [contact.city, contact.phone || contact.mobile, contact.email].filter(Boolean).join(' · ') : ''}</span>
            <IconButton icon="check" visibleLabel="Diesen auswählen" mode={buttonDisplayMode}
              label={`Kontakt ${contact.name || 'ohne Namen'} auswählen`}
              onClick={async () => { setSaving(true); try { await onSave(contact); onCancel(); } catch (error) { setSaveError(error instanceof Error ? error.message : 'Auswahl fehlgeschlagen.'); } finally { setSaving(false); } }} />
          </li>)}</ul></div>}
        {initialValue && <p>Bearbeiten ändert nur die Angaben in diesem Fall, nicht den gemeinsamen bekannten Kontakt.</p>}
        {saveError && <p className="error" role="alert">{saveError}</p>}
        <div className="cases-contact-actions">
          {/* Speichern folgt der Button-Darstellung wie Abbrechen:
              Nur Symbol zeigt beide nur als Symbol. */}
          <IconButton icon="save" mode={buttonDisplayMode} type="submit" disabled={saving}
            label={saving ? 'Speichern läuft …' : duplicates.length > 0 ? 'Trotzdem neu anlegen' : 'Speichern'} />
          {/* Kein Zurueck zur Suche im Formular: Wer neu anlegt, legt
              neu an; Abbrechen schliesst, erneutes Oeffnen sucht. */}
          <IconButton icon="close" label="Abbrechen" mode={buttonDisplayMode}
            className="ghost cases-contact-cancel" disabled={saving} onClick={onCancel} />
        </div>
      </form>}
    </section>
  </div>;
}
