import { useEffect, useId, useRef, useState, type ReactNode } from 'react';
import './form-sheet.css';

// Gemeinsames Formularmuster (Issue #176): PC/Tablet fokussiertes
// Overlay, Smartphone eigene Formularseite (Vollbild). Der Ausgangs-
// kontext bleibt gemountet (Filter/Scroll erhalten), Fehler zeigt das
// Formular selbst, ungespeicherte Eingaben werden nicht still verworfen.
export default function FormSheet({ open, title, subtitle, dirty, busy, onClose, children }: {
  open: boolean; title: string; subtitle?: string; dirty: boolean; busy?: boolean;
  onClose: () => void; children: ReactNode;
}) {
  const [confirmDiscard, setConfirmDiscard] = useState(false);
  const dialogRef = useRef<HTMLElement>(null);
  const keepRef = useRef<HTMLButtonElement>(null);
  const titleId = useId();
  const stateRef = useRef({ dirty, busy, onClose });
  stateRef.current = { dirty, busy, onClose };
  const pushedRef = useRef(false);
  const closingRef = useRef(false);

  function requestClose() {
    if (stateRef.current.busy) return;
    if (stateRef.current.dirty) { setConfirmDiscard(true); return; }
    closeNow();
  }
  function closeNow() {
    if (closingRef.current) return;
    setConfirmDiscard(false);
    if (pushedRef.current) {
      // Eigenen History-Eintrag konsumieren; popstate schließt dann.
      closingRef.current = true;
      window.history.back();
    } else {
      stateRef.current.onClose();
    }
  }
  const requestCloseRef = useRef(requestClose);
  requestCloseRef.current = requestClose;

  useEffect(() => {
    if (!open) return;
    setConfirmDiscard(false);
    closingRef.current = false;
    const previouslyFocused = document.activeElement instanceof HTMLElement
      ? document.activeElement : null;
    const previousOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    // Eigener History-Eintrag: Browser-Zurück schließt das Formular
    // statt die Akte zu verlassen. Bestehender State bleibt erhalten.
    const marker = `form-sheet-${Date.now()}-${Math.random().toString(36).slice(2)}`;
    window.history.pushState({ ...(window.history.state ?? {}), hogcareFormSheet: marker }, '');
    pushedRef.current = true;
    const onPopState = () => {
      if (closingRef.current) {
        closingRef.current = false;
        pushedRef.current = false;
        stateRef.current.onClose();
        return;
      }
      if (stateRef.current.dirty && !stateRef.current.busy) {
        // Zurück bei Entwurf: Eintrag wiederherstellen und rückfragen.
        window.history.pushState({ ...(window.history.state ?? {}), hogcareFormSheet: marker }, '');
        setConfirmDiscard(true);
        return;
      }
      if (stateRef.current.busy) {
        window.history.pushState({ ...(window.history.state ?? {}), hogcareFormSheet: marker }, '');
        return;
      }
      pushedRef.current = false;
      stateRef.current.onClose();
    };
    const onKeyDown = (event: KeyboardEvent) => {
      if (event.key === 'Escape') {
        event.preventDefault();
        requestCloseRef.current();
      } else if (event.key === 'Tab') {
        const controls = dialogRef.current?.querySelectorAll<HTMLElement>(
          'button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), a[href]',
        );
        if (!controls?.length) return;
        const first = controls[0];
        const last = controls[controls.length - 1];
        if (!dialogRef.current?.contains(document.activeElement)) {
          event.preventDefault(); first.focus(); return;
        }
        if (event.shiftKey && document.activeElement === first) {
          event.preventDefault(); last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
          event.preventDefault(); first.focus();
        }
      }
    };
    window.addEventListener('popstate', onPopState);
    document.addEventListener('keydown', onKeyDown);
    const focusTimer = window.setTimeout(() => {
      dialogRef.current?.querySelector<HTMLElement>(
        'input:not([disabled]), select:not([disabled]), textarea:not([disabled])',
      )?.focus();
    }, 0);
    return () => {
      window.clearTimeout(focusTimer);
      window.removeEventListener('popstate', onPopState);
      document.removeEventListener('keydown', onKeyDown);
      document.body.style.overflow = previousOverflow;
      // Programmatisches Schließen (Speichern) konsumiert den eigenen
      // History-Eintrag, sonst schluckt er das nächste Browser-Zurück.
      if (pushedRef.current && !closingRef.current) {
        pushedRef.current = false;
        sessionStorage.setItem('hogcare-form-sheet-consume', '1');
        window.history.back();
      }
      previouslyFocused?.focus();
    };
  }, [open]);

  useEffect(() => {
    if (confirmDiscard) keepRef.current?.focus();
  }, [confirmDiscard]);

  if (!open) return null;
  return <div className="form-sheet-overlay" onMouseDown={event => {
    if (event.target === event.currentTarget) requestClose();
  }}>
    <section ref={dialogRef} className="form-sheet" role="dialog" aria-modal="true"
      aria-labelledby={titleId}>
      <header className="form-sheet-head">
        <div><h2 id={titleId}>{title}</h2>
          {subtitle && <p>{subtitle}</p>}</div>
        <button type="button" className="ghost form-sheet-close" aria-label="Schließen"
          title="Schließen" disabled={busy} onClick={requestClose}>×</button>
      </header>
      {confirmDiscard && <div className="form-sheet-discard" role="alertdialog"
        aria-label="Ungespeicherte Eingaben">
        <p>Es gibt ungespeicherte Eingaben. Beim Schließen gehen sie verloren.</p>
        <div className="form-sheet-discard-actions">
          <button ref={keepRef} type="button" onClick={() => setConfirmDiscard(false)}>
            Weiter bearbeiten</button>
          <button type="button" className="ghost" onClick={closeNow}>
            Entwurf verwerfen</button>
        </div>
      </div>}
      <div className="form-sheet-body">{children}</div>
    </section>
  </div>;
}
