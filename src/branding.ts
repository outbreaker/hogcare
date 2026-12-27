// Zentrales Vereinsbranding (Issue #37): Werte kommen zur Laufzeit aus
// public/branding/branding.json, damit ein Fork/Verein Name, Logo und
// Farben ohne Codeeingriff ändern kann. Ungültige Werte fallen auf die
// Demo-Werte zurück, damit die App nie ohne Branding dasteht.
export type BrandingColors = {
  primary: string; dark: string; accent: string; border: string; background: string;
};
export type Branding = {
  clubName: string; productName: string; title: string; tagline: string;
  logo: string; colors: BrandingColors;
};

export const DEFAULT_BRANDING: Branding = {
  clubName: 'Demo e.V.',
  productName: 'HogCare',
  title: 'HogCare – Demo e.V.',
  tagline: 'Die Igelstations-Verwaltung für Station, Innen- und Außenpäppler, Labor und Tierarzt.',
  logo: 'branding/logo.svg',
  colors: { primary: '#364a36', dark: '#2f3d2f', accent: '#98d01a', border: '#ced6ce', background: '#fff5f0' },
};

const HEX = /^#[0-9a-f]{6}$/i;
// Nur Dateien im Branding-Ordner: keine externen URLs, kein .., kein Schema.
const LOGO = /^branding\/[A-Za-z0-9][A-Za-z0-9._-]*\.(svg|png|jpg|jpeg|webp)$/i;

function text(value: unknown, fallback: string, max: number): string {
  if (typeof value !== 'string') return fallback;
  const clean = value.replace(/[\u0000-\u001f\u007f]/g, ' ').trim().slice(0, max);
  return clean || fallback;
}

// Kontrast nach WCAG 2.x (relative Luminanz), damit eine Fork-Palette
// keinen unlesbaren Text erzeugt (z. B. Weiß auf primary #ffffff).
function luminance(hex: string): number {
  const channel = (index: number) => {
    const value = parseInt(hex.slice(index, index + 2), 16) / 255;
    return value <= 0.03928 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4;
  };
  return 0.2126 * channel(1) + 0.7152 * channel(3) + 0.0722 * channel(5);
}

function contrast(first: string, second: string): number {
  const [lighter, darker] = [luminance(first), luminance(second)]
    .sort((a, b) => b - a);
  return (lighter + 0.05) / (darker + 0.05);
}

// Entspricht color-mix(in srgb, first weight%, second) in styles.css.
function mix(first: string, second: string, weight: number): string {
  const channel = (index: number) => Math.round(
    parseInt(first.slice(index, index + 2), 16) * weight
    + parseInt(second.slice(index, index + 2), 16) * (1 - weight),
  ).toString(16).padStart(2, '0');
  return `#${channel(1)}${channel(3)}${channel(5)}`;
}

// Alle Farbpaare, die styles.css fuer Text (4.5:1) bzw. den Fokus-Ring
// (3:1, Nicht-Text) tatsaechlich kombiniert, inkl. abgeleiteter Mischungen.
function readableColors(colors: BrandingColors): boolean {
  const pairs: Array<[string, string, number]> = [
    ['#ffffff', colors.primary, 4.5],
    ['#ffffff', colors.dark, 4.5],
    // Sidebar: Nebentext opacity .85, Nav-Hover rgba(255,255,255,.12).
    [mix('#ffffff', colors.dark, 0.85), colors.dark, 4.5],
    ['#ffffff', mix('#ffffff', colors.dark, 0.12), 4.5],
    [colors.dark, colors.background, 4.5],
    [colors.primary, colors.background, 4.5],
    [colors.dark, colors.accent, 4.5],
    [colors.dark, colors.border, 4.5],
    [mix(colors.accent, '#ffffff', 0.25), colors.primary, 4.5],
    [colors.dark, mix(colors.border, '#ffffff', 0.35), 4.5],
    [mix(colors.accent, '#000000', 0.68), colors.background, 3],
    [mix(colors.accent, '#000000', 0.68), '#ffffff', 3],
  ];
  return pairs.every(([first, second, minimum]) => contrast(first, second) >= minimum);
}

export function normalizeBranding(input: unknown): Branding {
  const raw = (input && typeof input === 'object' ? input : {}) as Record<string, unknown>;
  const colors = (raw.colors && typeof raw.colors === 'object' ? raw.colors : {}) as Record<string, unknown>;
  const color = (key: keyof BrandingColors) =>
    typeof colors[key] === 'string' && HEX.test(colors[key] as string)
      ? (colors[key] as string).toLowerCase() : DEFAULT_BRANDING.colors[key];
  const logo = typeof raw.logo === 'string' && LOGO.test(raw.logo.trim())
    ? raw.logo.trim() : DEFAULT_BRANDING.logo;
  // Produktname/Titel bleiben erkennbar HogCare (Issue #37): Werte ohne
  // HogCare fallen auf die Demo-Werte zurueck statt die Marke zu ersetzen.
  const productName = text(raw.productName, DEFAULT_BRANDING.productName, 40);
  const title = text(raw.title, DEFAULT_BRANDING.title, 120);
  const parsedColors: BrandingColors = {
    primary: color('primary'), dark: color('dark'), accent: color('accent'),
    border: color('border'), background: color('background'),
  };
  return {
    // Laenge wie tenants.name (160), sonst wuerde ein langer Vereinsname
    // aus der DB in der Anzeige gekuerzt.
    clubName: text(raw.clubName, DEFAULT_BRANDING.clubName, 160),
    productName: /hogcare/i.test(productName) ? productName : DEFAULT_BRANDING.productName,
    title: /hogcare/i.test(title) ? title : DEFAULT_BRANDING.title,
    // Leerer Untertitel ist ein gueltiger Wert (Admin-UI/Server lassen
    // ihn zu) und darf nicht auf den Demo-Text zurueckfallen; nur ein
    // fehlender/ungueltiger Wert nutzt den Standard.
    tagline: typeof raw.tagline === 'string'
      ? raw.tagline.replace(/[\u0000-\u001f\u007f]/g, ' ').trim().slice(0, 200)
      : DEFAULT_BRANDING.tagline,
    logo,
    // Palette nur als Ganzes uebernehmen, wenn alle Textpaare lesbar
    // bleiben; sonst Demo-Palette statt einzelner unlesbarer Flaechen.
    colors: readableColors(parsedColors) ? parsedColors : { ...DEFAULT_BRANDING.colors },
  };
}

export function applyBranding(branding: Branding): void {
  const root = document.documentElement.style;
  root.setProperty('--brand-primary', branding.colors.primary);
  root.setProperty('--brand-dark', branding.colors.dark);
  root.setProperty('--brand-accent', branding.colors.accent);
  root.setProperty('--brand-border', branding.colors.border);
  root.setProperty('--brand-background', branding.colors.background);
  document.title = branding.title;
}

// Fehler (offline, 404, kaputtes JSON) sind kein App-Fehler: Demo-Branding.
export async function loadBranding(): Promise<Branding> {
  try {
    const response = await fetch('branding/branding.json', { headers: { Accept: 'application/json' } });
    if (!response.ok) return DEFAULT_BRANDING;
    return normalizeBranding(await response.json());
  } catch {
    return DEFAULT_BRANDING;
  }
}
