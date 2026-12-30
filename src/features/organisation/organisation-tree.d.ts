export type OrganisationPerson = {
  membershipId: number;
  displayName: string;
  isActive: boolean;
  roles: string[];
  roleLabels: string[];
};
export type OrganisationTeamMember = OrganisationPerson & {
  teamRole: 'leader' | 'deputy' | 'member';
};
export type OrganisationData = {
  tenant: { id: number; name: string };
  scope: {
    canViewStations: boolean;
    canViewAllTeams: boolean;
    canViewAllPersons: boolean;
    includesInactiveTeams: boolean;
    includesInactivePersons: boolean;
  };
  stations: { id: number; name: string; code: string; isActive: boolean }[];
  teams: {
    id: number; name: string; isActive: boolean;
    members: OrganisationTeamMember[];
  }[];
  persons: (OrganisationPerson & { teamCount: number })[];
};
export type OrganisationNode = {
  id: string;
  kind: 'tenant' | 'branch' | 'station' | 'team' | 'role' | 'person' | 'note';
  label: string;
  meta: string;
  searchText: string;
  isTeamLeader: boolean;
  membershipId: number | null;
  isActive: boolean;
  children: OrganisationNode[];
};
export type OrganisationRow = {
  node: OrganisationNode;
  level: number;
  parentId: string | null;
  hasChildren: boolean;
  expanded: boolean;
};
export const TEAM_ROLE_LABELS: Record<string, string>;
export function buildOrganisationTree(data: OrganisationData): OrganisationNode;
export function filterOrganisationTree(
  root: OrganisationNode, query: string,
): OrganisationNode | null;
export function expandableIds(root: OrganisationNode): string[];
export function defaultExpandedIds(root: OrganisationNode): string[];
export function flattenVisible(
  root: OrganisationNode, expandedIds: Set<string> | null,
): OrganisationRow[];
