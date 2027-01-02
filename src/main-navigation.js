// Hauptansichten stehen als #view=<key> im URL-Hash, damit ein
// Reload (z. B. in der Tagesliste) dieselbe Ansicht wieder öffnet
// statt auf die Übersicht zurückzufallen (#163). Fallakte und
// Fallaufnahme sind keine Hauptansichten: Sie besitzen eigene
// History-Einträge, die Akte zusätzlich #tab=<key> für ihre Tabs.
//
// Reine Logik ohne DOM, damit tests/main-navigation.mjs sie direkt
// prüfen kann. Deep-Links mit Token (invite/reset) oder Ziel
// (tenant/case/sample) haben Vorrang und werden hier nie als
// Hauptansicht gelesen oder wieder in die URL geschrieben.

export const MAIN_VIEWS = [
  'uebersicht', 'tagesliste', 'faelle', 'labor', 'plaetze',
  'teams-organisation', 'schichten', 'statistik', 'verwaltung',
  'einstellungen',
];
export const DEFAULT_MAIN_VIEW = 'uebersicht';

// Parameter, die einen eigenen Deep-Link-/Token-Flow besitzen.
// Sie dürfen beim Synchronisieren der Hauptansicht nicht stehen
// bleiben (Token) bzw. nicht als Hauptansicht missverstanden werden
// (Etikett-Link auf Akte/Probe). #tab gehört zur Fallakte und ist
// in einer Hauptansicht nur ein veralteter Rest.
const DEEP_LINK_PARAMS = ['invite', 'reset', 'tenant', 'case', 'sample'];
const STALE_PARAMS = [...DEEP_LINK_PARAMS, 'ansicht'];

export const ADMIN_TABS = [
  'mitglieder', 'einladungen', 'rechte', 'stationen', 'listen',
  'branding', 'audit', 'export', 'aufbewahrung',
];
const ADMIN_TAB_ALIASES = {
  statistik: 'rechte', 'statistik-sichtbarkeit': 'rechte',
  rollen: 'rechte', berechtigungen: 'rechte',
  'audit-log': 'audit', retention: 'aufbewahrung',
  datenschutz: 'aufbewahrung',
};
const ADMIN_ANCHORS = {
  'verwaltung-mitglieder': 'mitglieder',
  'verwaltung-einladungen': 'einladungen',
  'verwaltung-rechte': 'rechte',
  'verwaltung-statistik': 'rechte',
  'verwaltung-branding': 'branding',
  'verwaltung-audit': 'audit',
  'verwaltung-export': 'export',
  'verwaltung-aufbewahrung': 'aufbewahrung',
};

export function parseAdminTab(hash) {
  const raw = String(hash ?? '').replace(/^#/, '');
  if (ADMIN_ANCHORS[raw]) return ADMIN_ANCHORS[raw];
  const tab = new URLSearchParams(raw).get('tab');
  if (ADMIN_TABS.includes(tab)) return tab;
  return ADMIN_TAB_ALIASES[tab] ?? null;
}

export function adminTabHash(hash, tab) {
  const params = hashParams(hash);
  for (const param of STALE_PARAMS) params.delete(param);
  params.set('view', 'verwaltung');
  params.set('tab', ADMIN_TABS.includes(tab) ? tab : 'mitglieder');
  return `#${params.toString()}`;
}

function hashParams(hash) {
  return new URLSearchParams(String(hash ?? '').replace(/^#/, ''));
}

export function isMainView(view) {
  return MAIN_VIEWS.includes(view);
}

/**
 * Hauptansicht aus dem Hash lesen. Null bei fehlender/ungültiger
 * Ansicht oder wenn ein Deep-Link-Flow den Hash besitzt; der
 * Aufrufer entscheidet dann über Default bzw. Nichtstun.
 */
export function parseMainView(hash) {
  const params = hashParams(hash);
  const view = params.get('view');
  // Teams/Organisation (#237) traegt den Verein im eigenen
  // Deep-Link; Alt-Links #view=teams/#view=organisation bilden
  // auf den gemeinsamen Menuepunkt ab. Token-/Etikett-Links
  // (invite/reset/case/sample) besitzen den Hash weiterhin.
  const teamsLink = view === 'teams-organisation'
    || view === 'teams' || view === 'organisation';
  const blocking = DEEP_LINK_PARAMS.filter(param =>
    param !== 'tenant' || !teamsLink);
  if (blocking.some(param => params.has(param))) return null;
  if (teamsLink) return 'teams-organisation';
  return isMainView(view) ? view : null;
}

/**
 * Hash mit gesetzter Hauptansicht. Unbekannte Parameter bleiben
 * erhalten, Token-/Deep-Link-Parameter und der Fallakten-Tab
 * werden entfernt. Ungültige Ansicht gilt als Übersicht.
 */
export function mainViewHash(hash, view) {
  const params = hashParams(hash);
  for (const param of STALE_PARAMS) params.delete(param);
  const nextView = isMainView(view) ? view : DEFAULT_MAIN_VIEW;
  params.set('view', nextView);
  // #tab gehört in der Verwaltung zum Verwaltungs-Tab (#272),
  // sonst zur Fallakte und wird als Rest entfernt.
  if (nextView === 'verwaltung') {
    const tab = parseAdminTab(hash);
    if (tab) params.set('tab', tab); else params.delete('tab');
  } else {
    params.delete('tab');
  }
  return `#${params.toString()}`;
}
