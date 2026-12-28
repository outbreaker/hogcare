import type { ButtonHTMLAttributes, ReactNode } from 'react';
import './icon-button.css';

// Zentrale Icon-Buttons (Issue #180, Versuchsscheibe Fallakte/Listen).
// Eigene, schlichte SVG-Symbole (Strich, currentColor), keine Emoji
// und keine externe Icon-Bibliothek. Die persoenliche Einstellung
// entscheidet nur ueber die Darstellung; aria-label und Tooltip
// (title) tragen immer die volle deutsche Bezeichnung, damit die
// Aktion auch ohne sichtbaren Text eindeutig bleibt.
export type ButtonDisplayMode = 'icon' | 'icon-text' | 'text';
export const BUTTON_DISPLAY_MODES: ButtonDisplayMode[] = ['icon', 'icon-text', 'text'];
export const DEFAULT_BUTTON_DISPLAY_MODE: ButtonDisplayMode = 'icon';

export function normalizeButtonDisplayMode(value: unknown): ButtonDisplayMode {
  return value === 'icon-text' || value === 'text' ? value : DEFAULT_BUTTON_DISPLAY_MODE;
}

export type IconName =
  | 'plus' | 'reset' | 'open' | 'more' | 'back' | 'print' | 'retry'
  | 'weight' | 'feeding' | 'medication' | 'label';

// Pfade im 24x24-Raster, Strichstaerke ueber CSS. Bewusst generisch
// (Waage, Napf, Tablette, Etikett), keine Fachbedeutung ueber das
// Label hinaus.
const ICON_PATHS: Record<IconName, ReactNode> = {
  plus: <path d="M12 5v14M5 12h14" />,
  reset: <><path d="M4 5v5h5" /><path d="M4.5 10a8 8 0 1 1-1 6" /></>,
  open: <><path d="M4 5h6l2 2h8v12H4z" /><path d="M4 10h16" /></>,
  more: <path d="M6 9l6 6 6-6" />,
  back: <><path d="M15 5l-7 7 7 7" /></>,
  print: <><path d="M7 8V4h10v4" /><path d="M5 8h14v8h-3" /><path d="M7 13h10v7H7z" /></>,
  retry: <><path d="M20 5v5h-5" /><path d="M19.5 10a8 8 0 1 0 1 6" /></>,
  weight: <><path d="M5 8h14l-1.5 11h-11z" /><path d="M9 8a3 3 0 0 1 6 0" /><path d="M12 12v3" /></>,
  feeding: <><path d="M4 12h16a8 8 0 0 1-16 0z" /><path d="M8 8c1-2 3-2 4 0M13 8c1-2 3-2 4 0" /></>,
  medication: <><path d="M10.5 3.5a5 5 0 0 1 7 7l-7 7a5 5 0 0 1-7-7z" /><path d="M7 7l10 10" /></>,
  label: <><path d="M4 4h7l9 9-7 7-9-9z" /><circle cx="8.5" cy="8.5" r="1.6" /></>,
};

export function ButtonIcon({ name }: { name: IconName }) {
  return <svg className="icon-button-icon" viewBox="0 0 24 24" width="20" height="20"
    aria-hidden="true" focusable="false" fill="none" stroke="currentColor"
    strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round">
    {ICON_PATHS[name]}
  </svg>;
}

type Props = Omit<ButtonHTMLAttributes<HTMLButtonElement>, 'children' | 'title'> & {
  icon: IconName;
  label: string;
  mode?: ButtonDisplayMode;
  // Primaere/kritische Aktionen zeigen immer Text (Ausnahme, siehe
  // docs/funktionen.md): nie nur ein Symbol, wenn die Folge oder der
  // Hauptweg sonst missverstanden werden koennte.
  alwaysText?: boolean;
};

export default function IconButton({ icon, label, mode, alwaysText, className, type, ...rest }: Props) {
  const effective = normalizeButtonDisplayMode(mode);
  // alwaysText erzwingt nur den Text; im Nur-Text-Modus bleibt das
  // Symbol aus, sonst wuerde die Ausnahme die Einstellung brechen.
  const showIcon = effective !== 'text';
  const showText = alwaysText || effective !== 'icon';
  return <button type={type ?? 'button'}
    className={`icon-button icon-button--${alwaysText ? 'always-text' : effective}${className ? ` ${className}` : ''}`}
    aria-label={label} title={label} {...rest}>
    {showIcon && <ButtonIcon name={icon} />}
    {showText && <span className="icon-button-label">{label}</span>}
  </button>;
}
