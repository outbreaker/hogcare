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
  return {
    clubName: text(raw.clubName, DEFAULT_BRANDING.clubName, 80),
    productName: /hogcare/i.test(productName) ? productName : DEFAULT_BRANDING.productName,
    title: /hogcare/i.test(title) ? title : DEFAULT_BRANDING.title,
    tagline: text(raw.tagline, DEFAULT_BRANDING.tagline, 200),
    logo,
    colors: {
      primary: color('primary'), dark: color('dark'), accent: color('accent'),
      border: color('border'), background: color('background'),
    },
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
