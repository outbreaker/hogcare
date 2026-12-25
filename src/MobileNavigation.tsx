import { useEffect, useRef, useState } from 'react';

export type MobileNavItem = { view: string; label: string; icon: string };

type Props = {
  items: MobileNavItem[];
  activeView: string;
  onNavigate: (view: string) => void;
};

const PRIMARY_ITEM_COUNT = 4;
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
