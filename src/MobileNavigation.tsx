import { useEffect, useRef, useState } from 'react';
import { normalizeMobileNavOrder } from './teams-organisation-nav.js';

export type MobileNavItem = { view: string; label: string; icon: string };

type Props = {
  items: MobileNavItem[];
  activeView: string;
  onNavigate: (view: string) => void;
};

const PRIMARY_ITEM_COUNT = 4;

/**
 * Berechtigte Bereiche in persoenlicher Reihenfolge (#121): gespeicherte
 * Schluessel zuerst (unbekannte/nicht berechtigte werden ignoriert),
 * fehlende/neue Bereiche in Standardreihenfolge angehaengt. Die
 * Berechtigungsfilterung passiert vorher in App; hier wird nie ein
 * Bereich sichtbar, der nicht in items steht.
 */
export function orderMobileNavItems<T extends MobileNavItem>(items: T[], order: string[] | null | undefined): T[] {
  if (!order || order.length === 0) return items;
  const byView = new Map(items.map(item => [item.view, item]));
  const ranked: T[] = [];
  for (const view of normalizeMobileNavOrder(order) ?? []) {
    const item = byView.get(view);
    if (item && !ranked.includes(item)) ranked.push(item);
  }
  return [...ranked, ...items.filter(item => !ranked.includes(item))];
}

type EditorProps = {
  items: MobileNavItem[];
  hasCustomOrder: boolean;
  saving: boolean;
  notice: string;
  error: string;
  onMove: (view: string, direction: -1 | 1) => void;
  onReset: () => void;
};

/** Sortier-Editor auf der Einstellungsseite: ohne Drag-Zwang, tastaturtauglich. */
export function MobileNavOrderEditor({ items, hasCustomOrder, saving, notice, error, onMove, onReset }: EditorProps) {
  return <section className="mobile-nav-order" aria-labelledby="mobile-nav-order-title">
    <p id="mobile-nav-order-title" className="mobile-nav-order-title">Mobile Menüleiste sortieren</p>
    <p className="mobile-nav-order-hint">Die ersten vier Bereiche stehen unten, alle weiteren unter „Mehr“.</p>
    <ol className="mobile-nav-order-list">
      {items.map((item, index) => <li key={item.view}>
        <span className="mobile-nav-order-label">
          <span aria-hidden="true">{item.icon}</span> {item.label}
          <small>{index < PRIMARY_ITEM_COUNT ? 'Unten' : 'Mehr'}</small>
        </span>
        <span className="mobile-nav-order-actions">
          <button type="button" disabled={saving || index === 0}
            aria-label={`${item.label} nach oben`} onClick={() => onMove(item.view, -1)}>↑</button>
          <button type="button" disabled={saving || index === items.length - 1}
            aria-label={`${item.label} nach unten`} onClick={() => onMove(item.view, 1)}>↓</button>
        </span>
      </li>)}
    </ol>
    <button type="button" className="mobile-nav-order-reset" disabled={saving || !hasCustomOrder} onClick={onReset}>
      Standardreihenfolge wiederherstellen</button>
    {saving && <p role="status">Reihenfolge wird gespeichert …</p>}
    {!saving && notice && <p className="ok" role="status">{notice}</p>}
    {error && <p className="error" role="alert">{error}</p>}
  </section>;
}
const MORE_MENU_ID = 'mobile-nav-more-menu';

export function MobileNavigation({ items, activeView, onNavigate }: Props) {
  const [moreOpen, setMoreOpen] = useState(false);
  const itemsSignature = items.map(item => item.view).join('\u0000');
  const [previousItemsSignature, setPreviousItemsSignature] = useState(itemsSignature);
  if (itemsSignature !== previousItemsSignature) {
    // Vereinswechsel kann die sichtbaren Bereiche ändern: „Mehr“ darf dann
    // nicht mit altem Offen-Zustand wieder erscheinen.
    setPreviousItemsSignature(itemsSignature);
    setMoreOpen(false);
  }
  const moreButtonRef = useRef<HTMLButtonElement>(null);
  const firstMoreItemRef = useRef<HTMLButtonElement>(null);
  const primaryItems = items.slice(0, PRIMARY_ITEM_COUNT);
  const moreItems = items.slice(PRIMARY_ITEM_COUNT);
  const activeMoreItem = moreItems.find(item => item.view === activeView);

  useEffect(() => {
    if (!moreOpen) return;
    firstMoreItemRef.current?.focus();

    function closeOnEscape(event: KeyboardEvent) {
      if (event.key !== 'Escape') return;
      event.preventDefault();
      setMoreOpen(false);
      moreButtonRef.current?.focus();
    }

    document.addEventListener('keydown', closeOnEscape);
    return () => document.removeEventListener('keydown', closeOnEscape);
  }, [moreOpen]);

  function navigate(item: MobileNavItem, fromMoreMenu = false) {
    onNavigate(item.view);
    setMoreOpen(false);
    if (fromMoreMenu) moreButtonRef.current?.focus();
  }

  return <nav className={`bottom-nav${moreItems.length > 0 ? ' has-more' : ''}`}
    aria-label="Hauptnavigation mobil">
    {primaryItems.map(item => <button key={item.view} type="button"
      className={activeView === item.view ? 'active' : ''}
      aria-current={activeView === item.view ? 'page' : undefined}
      onClick={() => navigate(item)}>
      <span aria-hidden="true">{item.icon}</span>{item.label}</button>)}
    {moreItems.length > 0 && <>
      <button ref={moreButtonRef} type="button"
        className={activeMoreItem ? 'active' : ''}
        aria-label={activeMoreItem ? `Mehr, aktueller Bereich: ${activeMoreItem.label}` : 'Mehr Bereiche'}
        aria-expanded={moreOpen} aria-controls={MORE_MENU_ID}
        aria-current={activeMoreItem && !moreOpen ? 'page' : undefined}
        onClick={() => setMoreOpen(open => !open)}>
        <span aria-hidden="true">⋯</span>Mehr</button>
      <div id={MORE_MENU_ID} className="mobile-nav-more-menu" aria-label="Weitere Bereiche"
        hidden={!moreOpen}>
        {moreItems.map((item, index) => <button key={item.view} type="button"
          ref={index === 0 ? firstMoreItemRef : undefined}
          className={activeView === item.view ? 'active' : ''}
          aria-current={moreOpen && activeView === item.view ? 'page' : undefined}
          onClick={() => navigate(item, true)}>
          <span aria-hidden="true">{item.icon}</span>{item.label}</button>)}
      </div>
    </>}
  </nav>;
}
