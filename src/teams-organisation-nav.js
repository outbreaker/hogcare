// Gemeinsamer Menuepunkt Teams/Organisation (#237): reine
// Navigationslogik, damit Deep-Links, Alt-Links, Rechte-Sichtbarkeit
// und die Migration der gespeicherten Mobil-Reihenfolge testbar sind.
// Die Rechte selbst prueft weiterhin das Backend (teams.php /
// organisation.php); hier wird nur entschieden, welche View die
// Navigation ueberhaupt anbietet.

export const TEAMS_ORGANISATION_VIEW = 'teams-organisation';

/** Alt-Schluessel der getrennten Menuepunkte -> gemeinsamer Punkt. */
export function normalizeNavView(view) {
  return view === 'teams' || view === 'organisation'
    ? TEAMS_ORGANISATION_VIEW : view;
}

/**
 * Gespeicherte Mobil-Reihenfolge migrieren: 'teams'/'organisation'
 * werden auf den gemeinsamen Punkt abgebildet und dedupliziert,
 * die frueheste Position gewinnt.
 */
export function normalizeMobileNavOrder(order) {
  if (!Array.isArray(order)) return order ?? null;
  const normalized = [];
  for (const view of order) {
    const mapped = normalizeNavView(view);
    if (typeof mapped === 'string' && !normalized.includes(mapped)) {
      normalized.push(mapped);
    }
  }
  return normalized;
}

/**
 * Sichtbare Unteransichten aus den Berechtigungen des Vereins.
 * Teams: teams.view_own/view/manage oder eigene Teammitgliedschaft
 * (z. B. Labor als Teammitglied). Organisation zusaetzlich mit
 * stations.view (Stationen-Zweig), wie organisation.php es erlaubt.
 * Wer keine der beiden sehen darf, bekommt [] (kein Menuepunkt).
 */
export function allowedTeamsOrganisationViews(permissions, hasOwnTeams) {
  const granted = new Set(permissions ?? []);
  const canTeams = granted.has('*') || granted.has('teams.view_own')
    || granted.has('teams.view') || granted.has('teams.manage')
    || hasOwnTeams === true;
  const canOrganisation = canTeams || granted.has('stations.view');
  return [
    ...(canTeams ? ['teams'] : []),
    ...(canOrganisation ? ['organisation'] : []),
  ];
}

/**
 * Deep-Link lesen: neu #view=teams-organisation&ansicht=teams|organisation,
 * alt #view=teams bzw. #view=organisation. Ohne passenden Parameter
 * null (andere Hash-Flows wie Einladung/Fallakte bleiben unberuehrt).
 */
export function parseTeamsOrganisationHash(hash) {
  const params = new URLSearchParams(String(hash ?? '').replace(/^#/, ''));
  // Token-/Etikett-Deep-Links besitzen den Hash (#163/#237).
  if (['invite', 'reset', 'case', 'sample'].some(param => params.has(param))) {
    return null;
  }
  const view = params.get('view');
  if (view === 'teams' || view === 'organisation') return view;
  if (view !== TEAMS_ORGANISATION_VIEW) return null;
  return params.get('ansicht') === 'organisation' ? 'organisation' : 'teams';
}

export function teamsOrganisationHash(subView, tenantId) {
  const tenant = Number.isSafeInteger(tenantId) && tenantId > 0
    ? `&tenant=${tenantId}` : '';
  return `#view=${TEAMS_ORGANISATION_VIEW}&ansicht=${
    subView === 'organisation' ? 'organisation' : 'teams'}${tenant}`;
}

/** Verein aus dem Deep-Link (Mehr-Vereins-Nutzer), sonst null. */
export function parseTeamsOrganisationTenant(hash) {
  if (!parseTeamsOrganisationHash(hash)) return null;
  const tenantId = Number(new URLSearchParams(
    String(hash ?? '').replace(/^#/, '')).get('tenant'));
  return Number.isSafeInteger(tenantId) && tenantId > 0 ? tenantId : null;
}
