export type TeamsOrganisationSubView = 'teams' | 'organisation';
export const TEAMS_ORGANISATION_VIEW: 'teams-organisation';
export function normalizeNavView(view: string): string;
export function normalizeMobileNavOrder(
  order: string[] | null | undefined,
): string[] | null;
export function allowedTeamsOrganisationViews(
  permissions: string[] | null | undefined,
  hasOwnTeams: boolean,
): TeamsOrganisationSubView[];
export function parseTeamsOrganisationHash(
  hash: string,
): TeamsOrganisationSubView | null;
export function teamsOrganisationHash(
  subView: TeamsOrganisationSubView,
  tenantId?: number,
): string;
export function parseTeamsOrganisationTenant(hash: string): number | null;
