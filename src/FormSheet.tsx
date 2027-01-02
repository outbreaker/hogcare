import { useEffect, useId, useRef, useState, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { isOwnFormSheetEntry } from './form-sheet-history.js';
import IconButton, { type ButtonDisplayMode } from './IconButton';
import './form-sheet.css';

// Gemeinsames Formularmuster (Issue #176): PC/Tablet fokussiertes
// Overlay, Smartphone eigene Formularseite (Vollbild). Der Ausgangs-
// kontext bleibt gemountet (Filter/Scroll erhalten), Fehler zeigt das
// Formular selbst, ungespeicherte Eingaben werden nicht still verworfen.
export default function FormSheet({ open, title, subtitle, dirty, busy, buttonDisplayMode, variant = 'sheet', onClose, children }: {
  open: boolean; title: string; subtitle?: string; dirty: boolean; busy?: boolean;
  buttonDisplayMode?: ButtonDisplayMode;
  // 'confirm' ist eine kurze Rueckfrage statt eines Formulars: natives
  // <dialog showModal> im Browser-Top-Layer, mobil Bottom-Sheet ueber
  // abgedunkeltem Hintergrund statt weisser Vollbildseite (#271).
  variant?: 'sheet' | 'confirm';
  onClose: () => void; children: ReactNode;
}) {
  const [confirmDiscard, setConfirmDiscard] = useState(false);
  const dialogRef = useRef<HTMLElement>(null);
  const confirmDialogRef = useRef<HTMLDialogElement>(null);
  const discardRef = useRef<HTMLElement>(null);
  const discardReturnRef = useRef<HTMLElement | null>(null);
  const titleId = useId();
  const discardTitleId = useId();
  const discardDescId = useId();
  const stateRef = useRef({ dirty, busy, onClose });
  stateRef.current = { dirty, busy, onClose };
  const pushedRef = useRef(false);
  const closingRef = useRef(false);
  const markerRef = useRef<string | null>(null);
  const consumeTimerRef = useRef<number | null>(null);

  function openDiscard() {
    // Fokus-Rueckgabeziel merken, bevor das Popup den Fokus uebernimmt.
    // Bei schon offenem Popup nicht ueberschreiben, sonst zeigt es
    // auf einen Popup-Button, der beim Schliessen verschwindet.
    if (!confirmDiscard) {
      discardReturnRef.current = document.activeElement instanceof HTMLElement
        ? document.activeElement : null;
    }
    setConfirmDiscard(true);
  }
  function closeDiscard() {
    setConfirmDiscard(false);
    discardReturnRef.current?.focus();
  }
  function requestClose() {
    if (stateRef.current.busy) return;
    if (stateRef.current.dirty) { openDiscard(); return; }
    closeNow();
  }
  function closeNow() {
    // Laufendes Speichern nie durch Verwerfen ueberholen: Sonst
    // schließt das Formular, waehrend der Schreibvorgang noch
    // laeuft, und Ergebnis/Fehler bleiben unsichtbar (Copilot #190).
    if (closingRef.current || stateRef.current.busy) return;
    setConfirmDiscard(false);
    if (pushedRef.current && isOwnFormSheetEntry(window.history.state, markerRef.current)) {
      // Eigenen History-Eintrag konsumieren; popstate schließt dann.
      // Liegt er nicht mehr oben (Parent-Navigation hat ihn ersetzt),
      // wuerde back() eine fremde Navigation ausloesen.
      closingRef.current = true;
      window.history.back();
    } else {
      pushedRef.current = false;
      stateRef.current.onClose();
    }
  }
  const requestCloseRef = useRef(requestClose);
  requestCloseRef.current = requestClose;
  const confirmDiscardRef = useRef(confirmDiscard);
  confirmDiscardRef.current = confirmDiscard;
  const closeDiscardRef = useRef(closeDiscard);
  closeDiscardRef.current = closeDiscard;

  useEffect(() => {
    if (!open) return;
    setConfirmDiscard(false);
    closingRef.current = false;
    const previouslyFocused = document.activeElement instanceof HTMLElement
      ? document.activeElement : null;
    const previousOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    // StrictMode fuehrt den Effekt in der Entwicklung doppelt aus
    // (Mount, Cleanup, Remount). Das verzögerte Konsumieren aus dem
    // Cleanup hier abbrechen und den eigenen Eintrag wiederverwenden,
    // statt ihn per back() zu poppen und erneut zu pushen.
    if (consumeTimerRef.current !== null) {
      window.clearTimeout(consumeTimerRef.current);
      consumeTimerRef.current = null;
      sessionStorage.removeItem('hogcare-form-sheet-consume');
    }
    // Eigener History-Eintrag: Browser-Zurück schließt das Formular
    // statt die Akte zu verlassen. Bestehender State bleibt erhalten.
    if (!(pushedRef.current && isOwnFormSheetEntry(window.history.state, markerRef.current))) {
      markerRef.current = `form-sheet-${Date.now()}-${Math.random().toString(36).slice(2)}`;
      window.history.pushState(
        { ...(window.history.state ?? {}), hogcareFormSheet: markerRef.current }, '');
      pushedRef.current = true;
    }
    const marker = markerRef.current;
    const onPopState = (event: PopStateEvent) => {
      // Browser-Vorwaerts auf den eigenen Eintrag: Formular ist schon
      // offen, nichts schließen oder erneut pushen.
      if (isOwnFormSheetEntry(event.state, marker)) return;
      if (closingRef.current) {
        closingRef.current = false;
        pushedRef.current = false;
        stateRef.current.onClose();
        return;
      }
      if (stateRef.current.dirty && !stateRef.current.busy) {
        // Zurück bei Entwurf: Eintrag wiederherstellen und rückfragen.
        window.history.pushState({ ...(window.history.state ?? {}), hogcareFormSheet: marker }, '');
        if (!confirmDiscardRef.current) {
          discardReturnRef.current = document.activeElement instanceof HTMLElement
            ? document.activeElement : null;
        }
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
        // Confirm-Variante: natives cancel-Event des <dialog> unten
        // behandelt Escape, sonst doppelt (requestClose + cancel).
        if (variant === 'confirm') return;
        event.preventDefault();
        // Escape schliesst zuerst nur das Abbrechen-Popup (weiter
        // bearbeiten), nicht gleich das ganze Formular.
        if (confirmDiscardRef.current) closeDiscardRef.current();
        else requestCloseRef.current();
      } else if (event.key === 'Tab') {
        // Fokus-Falle im obersten Dialog: Popup vor Formular.
        const container = confirmDiscardRef.current ? discardRef.current : dialogRef.current;
        const controls = container?.querySelectorAll<HTMLElement>(
          'button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), a[href]',
        );
        if (!controls?.length) return;
        const first = controls[0];
        const last = controls[controls.length - 1];
        if (!container?.contains(document.activeElement)) {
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
      // Verzoegert, damit ein StrictMode-Remount es abbrechen kann,
      // und nur, wenn der eigene Marker dann noch oben liegt: Hat die
      // Parent-Navigation den Eintrag ersetzt, darf hier kein back()
      // eine fremde Navigation ausloesen.
      if (pushedRef.current && !closingRef.current) {
        consumeTimerRef.current = window.setTimeout(() => {
          consumeTimerRef.current = null;
          if (!isOwnFormSheetEntry(window.history.state, marker)) {
            pushedRef.current = false;
            return;
          }
          pushedRef.current = false;
          sessionStorage.setItem('hogcare-form-sheet-consume', '1');
          window.history.back();
        }, 0);
      }
      previouslyFocused?.focus();
    };
  }, [open, variant]);

  // Confirm-Variante in den Browser-Top-Layer heben: showModal haengt
  // den Dialog an den visuellen Viewport, unabhaengig von Scroll-
  // Position, Stacking-Kontexten und Vorfahren der Shell. Das
  // fixierte Portal-Overlay blieb mobil trotz Portal unsichtbar
  // (weisse Flaeche, Buttons nur im DOM, #271).
  useEffect(() => {
    if (!open || variant !== 'confirm') return;
    const dialog = confirmDialogRef.current;
    if (!dialog) return;
    if (!dialog.open) dialog.showModal();
    // Sicherer Default zuerst fokussieren (Weiter bearbeiten steht
    // vor Entwurf verwerfen), nicht das Schliessen-X im Kopf.
    const focusTimer = window.setTimeout(() => {
      dialog.querySelector<HTMLElement>(
        '.form-sheet-body button:not([disabled])',
      )?.focus({ preventScroll: true });
    }, 0);
    return () => {
      window.clearTimeout(focusTimer);
      if (dialog.open) dialog.close();
    };
  }, [open, variant]);

  // Sicherer Default im Popup: "Weiter bearbeiten" bekommt den Fokus,
  // nicht die destruktive Aktion.
  useEffect(() => {
    if (confirmDiscard) {
      discardRef.current?.querySelector<HTMLElement>('button:not([disabled])')?.focus();
    }
  }, [confirmDiscard]);

  // Reload/Tab-Schließen darf einen Entwurf nicht still verwerfen
  // (Copilot #190): Browser zeigt dann seine Verlassen-Rückfrage.
  // Navigation in der App ist durch das Overlay blockiert bzw. läuft
  // über requestClose/popstate mit derselben Rückfrage.
  useEffect(() => {
    if (!open || !dirty) return;
    const onBeforeUnload = (event: BeforeUnloadEvent) => {
      event.preventDefault();
      event.returnValue = '';
    };
    window.addEventListener('beforeunload', onBeforeUnload);
    return () => window.removeEventListener('beforeunload', onBeforeUnload);
  }, [open, dirty]);

  if (!open) return null;
  // Portal an document.body: Das Overlay muss am Viewport haengen,
  // nicht an einem tief gescrollten Dokumentbereich. Als Kind der
  // Shell landete die Rueckfrage mobil am Dokumentanfang und der
  // sichtbare Bereich blieb leer (#271).
  const sheetSection = (
    <section ref={dialogRef} className="form-sheet" role="dialog" aria-modal="true"
      aria-labelledby={titleId}>
      <header className="form-sheet-head">
        <div><h2 id={titleId}>{title}</h2>
          {subtitle && <p>{subtitle}</p>}</div>
        <button type="button" className="ghost form-sheet-close" aria-label="Schließen"
          title="Schließen" disabled={busy} onClick={requestClose}>×</button>
      </header>
      <div className="form-sheet-body">{children}</div>
    </section>
  );
  const discardOverlay = confirmDiscard && <div className="form-sheet-discard-overlay" onMouseDown={event => {
    if (event.target === event.currentTarget) closeDiscard();
  }}>
    <section ref={discardRef} className="form-sheet-discard" role="alertdialog"
      aria-modal="true" aria-labelledby={discardTitleId} aria-describedby={discardDescId}>
      <h2 id={discardTitleId}>Ungespeicherte Eingaben</h2>
      <p id={discardDescId}>Es gibt ungespeicherte Eingaben. Beim Schließen gehen sie verloren.</p>
      <div className="form-sheet-discard-actions">
        <IconButton icon="edit" mode={buttonDisplayMode} alwaysText
          label="Weiter bearbeiten" onClick={closeDiscard} />
        <IconButton icon="trash" mode={buttonDisplayMode} alwaysText
          className="form-sheet-discard-danger" label="Entwurf verwerfen"
          disabled={busy} onClick={closeNow} />
      </div>
    </section>
  </div>;
  const content = variant === 'confirm' ? <>
    <dialog ref={confirmDialogRef} className="form-sheet-confirm"
      aria-labelledby={titleId}
      onCancel={event => {
        // Escape nie nativ schliessen: erst Abbrechen-Popup, dann
        // dieselbe Rueckfrage wie beim Schliessen-X.
        event.preventDefault();
        if (confirmDiscardRef.current) closeDiscardRef.current();
        else requestCloseRef.current();
      }}
      onMouseDown={event => {
        // Klick auf das Backdrop (Ziel ist der Dialog selbst, nicht
        // die Karte darin) bedeutet weiter bearbeiten.
        if (event.target === event.currentTarget) requestClose();
      }}>
      {sheetSection}
      {discardOverlay}
    </dialog>
  </> : <>
  <div className="form-sheet-overlay" onMouseDown={event => {
    if (event.target === event.currentTarget) requestClose();
  }}>
    {sheetSection}
  </div>
  {/* Abbrechen-Rueckfrage als eigenes Popup ueber dem abgedunkelten
      Formular (Issue #206), kein Banner im Formular. Klick daneben
      bedeutet weiter bearbeiten, nie verwerfen. */}
  {discardOverlay}
  </>;
  return typeof document === 'undefined'
    ? content : createPortal(content, document.body);
}
