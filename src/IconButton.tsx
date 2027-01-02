import type { ButtonHTMLAttributes, ReactNode, Ref } from 'react';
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
  | 'plus' | 'reset' | 'open' | 'more' | 'list' | 'previous' | 'next'
  | 'print' | 'retry' | 'weight' | 'feeding' | 'medication' | 'label'
  | 'observation' | 'urine' | 'feces'
  | 'check' | 'close' | 'search' | 'save' | 'person-plus' | 'edit' | 'trash'
  | 'assign' | 'collapse' | 'void'
  | 'today' | 'week' | 'day'
  | 'expand-all' | 'collapse-all' | 'cleaning' | 'warning' | 'sample'
  | 'hierarchy' | 'upload' | 'download' | 'camera' | 'star' | 'help';

// Pfade im 24x24-Raster, Strichstaerke ueber CSS. Bewusst generisch
// (Waage, Napf, Tablette, Etikett), keine Fachbedeutung ueber das
// Label hinaus.
const ICON_PATHS: Record<IconName, ReactNode> = {
  plus: <path d="M12 5v14M5 12h14" />,
  reset: <><path d="M4 5v5h5" /><path d="M4.5 10a8 8 0 1 1-1 6" /></>,
  open: <><path d="M4 5h6l2 2h8v12H4z" /><path d="M4 10h16" /></>,
  more: <path d="M6 9l6 6 6-6" />,
  collapse: <path d="M6 15l6-6 6 6" />,
  // Durchgestrichener Kreis: Eintrag ungültig markieren (#215).
  void: <><circle cx="12" cy="12" r="8.5" /><path d="M6 6l12 12" /></>,
  // Liste: Punkte mit Zeilen, Rückkehr zur Fall-/Tagesliste.
  list: <><path d="M9 6h11M9 12h11M9 18h11" /><circle cx="4.5" cy="6" r="1.1" fill="currentColor" stroke="none" /><circle cx="4.5" cy="12" r="1.1" fill="currentColor" stroke="none" /><circle cx="4.5" cy="18" r="1.1" fill="currentColor" stroke="none" /></>,
  previous: <path d="M15 5l-7 7 7 7" />,
  next: <path d="M9 5l7 7-7 7" />,
  print: <><path d="M7 8V4h10v4" /><path d="M5 8h14v8h-3" /><path d="M7 13h10v7H7z" /></>,
  retry: <><path d="M20 5v5h-5" /><path d="M19.5 10a8 8 0 1 0 1 6" /></>,
  // Balkenwaage: Mittelständer, Querbalken, zwei Waagschalen, Fuß.
  weight: <><path d="M12 3v13M5 6h14" /><circle cx="12" cy="5" r="1.4" /><path d="M5 6l-2.5 5h5zM19 6l-2.5 5h5z" /><path d="M2.5 11a2.8 2.8 0 0 0 5 0M16.5 11a2.8 2.8 0 0 0 5 0" /><path d="M8 20h8M12 16v4" /></>,
  // Futternapf mit Futterhügel und Löffel.
  feeding: <><path d="M3 13h18a9 9 0 0 1-18 0z" /><path d="M7 13a5 4 0 0 1 10 0" /><circle cx="10" cy="10.5" r=".6" fill="currentColor" /><circle cx="13.5" cy="9.5" r=".6" fill="currentColor" /><path d="M16 4l3.5 6" /><ellipse cx="15" cy="4" rx="2.2" ry="1.4" transform="rotate(-35 15 4)" /></>,
  medication: <><path d="M10.5 3.5a5 5 0 0 1 7 7l-7 7a5 5 0 0 1-7-7z" /><path d="M7 7l10 10" /></>,
  // Auge (Beobachtung), Tropfen (Urin), Häufchen (Kot): Pflege-
  // Aktionsleiste (#207), Bedeutung trägt immer auch das Label.
  observation: <><path d="M2.5 12S6 5.5 12 5.5 21.5 12 21.5 12 18 18.5 12 18.5 2.5 12 2.5 12z" /><circle cx="12" cy="12" r="3" /></>,
  urine: <path d="M12 3.5c2.8 3.6 5.5 7.1 5.5 10.2a5.5 5.5 0 1 1-11 0C6.5 10.6 9.2 7.1 12 3.5z" />,
  feces: <><path d="M12 4.5c.8 1.6 2.4 2.3 3.8 3.1 1.7 1 2.7 2.3 2.7 4.1H5.5c0-1.8 1-3.1 2.7-4.1 1.4-.8 3-1.5 3.8-3.1z" /><path d="M4 16.5c0-1.5 3.6-2.5 8-2.5s8 1 8 2.5-3.6 2.5-8 2.5-8-1-8-2.5z" /></>,
  label: <><path d="M4 4h7l9 9-7 7-9-9z" /><circle cx="8.5" cy="8.5" r="1.6" /></>,
  check: <path d="M5 12.5l4.5 4.5L19 7.5" />,
  close: <path d="M6 6l12 12M18 6L6 18" />,
  search: <><circle cx="11" cy="11" r="7" /><path d="M20 20l-3.8-3.8" /></>,
  save: <><path d="M5 4h11l3 3v13H5z" /><path d="M8 4v5h8V4M8 20v-6h8v6" /></>,
  // Person mit Plus: neuen Kontakt anlegen, im Nur-Symbol-Modus
  // aussagekraeftiger als ein blosses Plus.
  'person-plus': <><circle cx="10" cy="8" r="3.2" /><path d="M3.5 20c.8-3.6 3.4-5.4 6.5-5.4 1.6 0 3 .5 4.1 1.4" /><path d="M18 14v7M14.5 17.5h7" /></>,
  // Stift (Bearbeiten) und Papierkorb (Entfernen).
  edit: <><path d="M4 20l1-4L16.5 4.5a2.1 2.1 0 0 1 3 3L8 19z" /><path d="M14.5 6.5l3 3" /></>,
  trash: <><path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13M10 11v6M14 11v6" /></>,
  // Person mit Pfeil: Fall einer Person zuweisen (#209).
  assign: <><circle cx="9" cy="8" r="3.2" /><path d="M3 20c.7-3.5 3-5.2 6-5.2 1.4 0 2.7.4 3.7 1.1" /><path d="M14.5 12h6.5M18 8.5l3.5 3.5L18 15.5" /></>,
  // Kalender: Heute mit Punkt, Woche mit Spalten, Tag mit Sonne.
  today: <><path d="M4 6h16v14H4zM4 10h16M8 3v4M16 3v4" /><circle cx="12" cy="15" r="1.6" fill="currentColor" stroke="none" /></>,
  week: <><path d="M4 6h16v14H4zM4 10h16M8 3v4M16 3v4M9.3 10v10M14.7 10v10" /></>,
  day: <><path d="M4 6h16v14H4zM4 10h16M8 3v4M16 3v4" /><circle cx="12" cy="15" r="2.4" /><path d="M12 11.4v.01M12 18.6v.01M8.4 15h.01M15.6 15h.01" /></>,
  // Doppel-Chevrons: Baum komplett auf-/zuklappen (#208).
  'expand-all': <path d="M6 5l6 6 6-6M6 12l6 6 6-6" />,
  'collapse-all': <path d="M6 12l6-6 6 6M6 19l6-6 6 6" />,
  // Wischmopp: diagonaler Stiel mit Fransen-Kopf, Box saeubern (#163).
  cleaning: <><path d="M19 3l-7.5 9" /><path d="M11.5 12c-2 .5-4 2.5-5 7l1.8-1.2L10 20l1.8-2.2L13.5 20l1.7-2.2L17 19c-1-4.5-3-6.5-5.5-7z" /><path d="M9 14.5L8 18M12 14v4M15 14.5l1 3.5" /></>,
  // Warndreieck: offene Auffaelligkeit/Entscheidung (Tagesliste #163).
  warning: <><path d="M12 4 21 20H3z" /><path d="M12 10v4.5M12 17.2h.01" /></>,
  // Probengefaess mit Deckel und Etikett: Probe direkt im Labor
  // oeffnen, bewusst anders als das allgemeine Akte-Oeffnen (#163).
  sample: <><path d="M7 3.5h10M8.5 3.5v3h7v-3" /><path d="M6.5 6.5h11v11a3 3 0 0 1-3 3h-5a3 3 0 0 1-3-3z" /><path d="M9.5 11h5v4.5h-5z" /></>,
  // Hierarchie (Organisation, #237): Person oben, Linien zu drei
  // Personen darunter, davon zu je zwei kleineren Personen.
  // currentColor, damit aktiv hell auf dunklem Grund funktioniert.
  // Hochladen/Herunterladen/Kamera: Anhaenge der Fallakte (#29).
  upload: <><path d="M12 16V4M6.5 9.5 12 4l5.5 5.5" /><path d="M4 16v4h16v-4" /></>,
  download: <><path d="M12 4v12M6.5 10.5 12 16l5.5-5.5" /><path d="M4 16v4h16v-4" /></>,
  camera: <><path d="M4 8h3l2-2.5h6L17 8h3v11H4z" /><circle cx="12" cy="13.5" r="3.5" /></>,
  // Stern: Aktenfoto im Anhaenge-Tab (#29).
  // Fragezeichen im Kreis: Hinweis bei Bedarf aufklappen.
  help: <><circle cx="12" cy="12" r="8.5" /><path d="M9.5 9.2A2.6 2.6 0 1 1 12 11.8v1.7M12 16.8h.01" /></>,
  star: <path d="m12 3.5 2.6 5.3 5.9.9-4.3 4.1 1 5.8-5.2-2.7-5.2 2.7 1-5.8L3.5 9.7l5.9-.9z" />,
  hierarchy: <g strokeWidth="1.15">
    <path d="M12 6.6v2.2M4 8.8h16M4 8.8v1.3M12 8.8v1.3M20 8.8v1.3" />
    <path d="M4 15.5v1.8M1.9 17.3h4.2M1.9 17.3v1.6M6.1 17.3v1.6" />
    <path d="M12 15.5v1.8M9.9 17.3h4.2M9.9 17.3v1.6M14.1 17.3v1.6" />
    <path d="M20 15.5v1.8M17.9 17.3h4.2M17.9 17.3v1.6M22.1 17.3v1.6" />
    <circle cx="12" cy="3.6" r="3" />
    <circle cx="4" cy="12.8" r="2.7" /><circle cx="12" cy="12.8" r="2.7" />
    <circle cx="20" cy="12.8" r="2.7" />
    <circle cx="1.9" cy="20.6" r="1.7" /><circle cx="6.1" cy="20.6" r="1.7" />
    <circle cx="9.9" cy="20.6" r="1.7" /><circle cx="14.1" cy="20.6" r="1.7" />
    <circle cx="17.9" cy="20.6" r="1.7" /><circle cx="22.1" cy="20.6" r="1.7" />
    <g fill="currentColor" stroke="none">
      <circle cx="12" cy="2.9" r=".95" />
      <path d="M10.1 5.9c.35-1.25 1.05-1.9 1.9-1.9s1.55.65 1.9 1.9z" />
      <circle cx="4" cy="12.2" r=".8" /><circle cx="12" cy="12.2" r=".8" />
      <circle cx="20" cy="12.2" r=".8" />
      <path d="M2.5 15c.3-1 .85-1.5 1.5-1.5s1.2.5 1.5 1.5z" />
      <path d="M10.5 15c.3-1 .85-1.5 1.5-1.5s1.2.5 1.5 1.5z" />
      <path d="M18.5 15c.3-1 .85-1.5 1.5-1.5s1.2.5 1.5 1.5z" />
      <circle cx="1.9" cy="20.1" r=".55" /><circle cx="6.1" cy="20.1" r=".55" />
      <circle cx="9.9" cy="20.1" r=".55" /><circle cx="14.1" cy="20.1" r=".55" />
      <circle cx="17.9" cy="20.1" r=".55" /><circle cx="22.1" cy="20.1" r=".55" />
      <path d="M.9 22c.2-.7.55-1 1-1s.8.3 1 1z" />
      <path d="M5.1 22c.2-.7.55-1 1-1s.8.3 1 1z" />
      <path d="M8.9 22c.2-.7.55-1 1-1s.8.3 1 1z" />
      <path d="M13.1 22c.2-.7.55-1 1-1s.8.3 1 1z" />
      <path d="M16.9 22c.2-.7.55-1 1-1s.8.3 1 1z" />
      <path d="M21.1 22c.2-.7.55-1 1-1s.8.3 1 1z" />
    </g>
  </g>,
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
  // Kürzerer sichtbarer Text, wenn das volle Label (aria-label/Tooltip)
  // Details trägt, die auf dem Button nur Platz kosten, z. B. die
  // Fallnummer der Nachbar-Akte.
  visibleLabel?: string;
  mode?: ButtonDisplayMode;
  // Primaere/kritische Aktionen zeigen immer Text (Ausnahme, siehe
  // docs/funktionen.md): nie nur ein Symbol, wenn die Folge oder der
  // Hauptweg sonst missverstanden werden koennte.
  alwaysText?: boolean;
  ref?: Ref<HTMLButtonElement>;
};

export default function IconButton({ icon, label, visibleLabel, mode, alwaysText, className, type, ref, ...rest }: Props) {
  const effective = normalizeButtonDisplayMode(mode);
  // alwaysText erzwingt nur den Text; im Nur-Text-Modus bleibt das
  // Symbol aus, sonst wuerde die Ausnahme die Einstellung brechen.
  const showIcon = effective !== 'text';
  const showText = alwaysText || effective !== 'icon';
  return <button ref={ref} type={type ?? 'button'}
    className={`icon-button icon-button--${alwaysText ? 'always-text' : effective}${className ? ` ${className}` : ''}`}
    aria-label={label} title={label} {...rest}>
    {showIcon && <ButtonIcon name={icon} />}
    {showText && <span className="icon-button-label">{visibleLabel ?? label}</span>}
  </button>;
}
