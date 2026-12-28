import { useEffect, useRef, useState } from 'react';
import './cases.css';

export type ContactPerson = {
  name: string; street: string; postalCode: string; city: string;
  phone: string; mobile: string; email: string; relationship: string; note: string;
};

export const emptyContactPerson = (): ContactPerson => ({
  name: '', street: '', postalCode: '', city: '', phone: '', mobile: '',
  email: '', relationship: '', note: '',
});

const fields: { key: keyof ContactPerson; label: string; type?: string; autoComplete?: string; wide?: boolean }[] = [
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
  label = 'Kontaktperson' }: {
  open: boolean;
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
      setDraft(initialValue ? { ...initialValue } : emptyContactPerson());
      setErrors(externalErrors ?? {});
      setSaveError('');
    }
  }, [open, initialValue, externalErrors]);

  if (!open) return null;

  const set = (key: keyof ContactPerson) => (
    event: React.ChangeEvent<HTMLInputElement | HTMLTextAreaElement>,
  ) => {
    const value = event.target.value;
    setDraft(current => ({ ...current, [key]: value }));
    setErrors(current => ({ ...current, [key]: '' }));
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
        Object.entries(draft).map(([key, value]) => [key, value.trim()]),
      ) as ContactPerson;
      await onSave(Object.values(normalized).some(Boolean) ? normalized : null);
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
        <button type="button" className="ghost cases-contact-close" aria-label="Schließen"
          disabled={saving} onClick={onCancel}>×</button>
      </header>
      <form className="cases-contact-form" noValidate onSubmit={submit}>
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
        {saveError && <p className="error" role="alert">{saveError}</p>}
        <div className="cases-contact-actions">
          <button type="submit" disabled={saving}>{saving ? 'Speichern läuft …' : 'Speichern'}</button>
          <button type="button" className="ghost" disabled={saving} onClick={onCancel}>Abbrechen</button>
        </div>
      </form>
    </section>
  </div>;
}
