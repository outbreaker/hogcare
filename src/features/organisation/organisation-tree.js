// Organisations-Baum (Issue #208): reine Baum-Logik ohne DOM, damit
// Aufbau, Suche und Tastatur-Navigation ausführbar getestet werden.
//
// Ehrliche Struktur: Stationen, Teams und Rollen sind parallele
// Zweige unter dem Verein. Teams sind stationsübergreifend und
// werden nie unter eine Station gehängt; Personen sind keiner
// Station fest zugeordnet, deshalb stehen unter Stationen keine
// Personen. Innerhalb eines Teams sind die Mitglieder zusaetzlich
// nach Rolle gruppiert (aufklappbar), und im Rollen-Zweig stehen
// alle Personen je Rolle. Personen erscheinen in jedem ihrer
// Teams, unter jeder ihrer Rollen und ggf. unter „Nicht
// zugeordnet“ (ohne Team), immer mit derselben membershipId.
// Teamleitung/Stellvertretung duerfen die Mitglieder ihres Teams
// pflegen (Backend teams-lib); die Teamleitung ist fett markiert.

export const TEAM_ROLE_LABELS = {
  leader: 'Teamleitung',
  deputy: 'Stellvertretung',
  member: 'Mitglied',
};

function personNode(person, contextId, teamRole) {
  const meta = [];
  if (teamRole) meta.push(TEAM_ROLE_LABELS[teamRole] ?? teamRole);
  meta.push(person.roleLabels?.length ? person.roleLabels.join(', ') : 'keine Rolle');
  if (!person.isActive) meta.push('inaktiv');
  return {
    id: `${contextId}:person:${person.membershipId}`,
    kind: 'person',
    label: person.displayName,
    // Suche nur Name/Rollen, nicht die Meta-Zeile (Zaehler/"inaktiv"
    // wuerden sonst ganze Teilbaeume als Treffer zeigen).
    searchText: [person.displayName, ...(person.roleLabels ?? []),
      ...(teamRole ? [TEAM_ROLE_LABELS[teamRole] ?? teamRole] : [])].join(' '),
    meta: meta.join(' · '),
    // Teamleitung wird in der Ansicht fett hervorgehoben; ausserhalb
    // eines Teams (Rollen-/Nicht-zugeordnet-Zweig) gibt es keine.
    isTeamLeader: teamRole === 'leader',
    membershipId: person.membershipId,
    isActive: person.isActive,
    children: [],
  };
}

function noteNode(contextId, label) {
  return {
    id: `${contextId}:note`, kind: 'note', label, meta: '', searchText: '',
    isTeamLeader: false, membershipId: null, isActive: true, children: [],
  };
}

// Reihenfolge wie HOGCARE_ROLES im Backend, unbekannte Rollen danach.
const ROLE_ORDER = ['admin', 'stationsleitung', 'stationspersonal',
  'innenpaeppler', 'aussenpaeppler', 'labor', 'tierarzt'];

/**
 * Gruppiert Personen nach Rolle: Mehrfachrollen erscheinen unter
 * jeder Rolle, Personen ohne Rolle ehrlich unter „Ohne Rolle“.
 * Liefert aufklappbare Rollen-Knoten unterhalb von contextId;
 * teamRoleOf liefert im Team-Kontext leader/deputy/member (fuer
 * fette Teamleitung), sonst null.
 */
function roleNodes(persons, contextId, teamRoleOf) {
  const byRole = new Map();
  const withoutRole = [];
  for (const person of persons) {
    const entries = (person.roles?.length ? person.roles : person.roleLabels ?? [])
      .map((role, index) => ({ key: role, label: person.roleLabels?.[index] ?? role }));
    if (entries.length === 0) { withoutRole.push(person); continue; }
    for (const entry of entries) {
      if (!byRole.has(entry.key)) byRole.set(entry.key, { ...entry, persons: [] });
      byRole.get(entry.key).persons.push(person);
    }
  }
  const nodes = [...byRole.values()]
    .sort((a, b) => {
      const rank = key => {
        const index = ROLE_ORDER.indexOf(key);
        return index === -1 ? ROLE_ORDER.length : index;
      };
      return rank(a.key) - rank(b.key) || a.label.localeCompare(b.label, 'de-DE');
    })
    .map(role => ({
      id: `${contextId}:rolle:${role.key}`, kind: 'role', label: role.label,
      searchText: role.label,
      meta: `${role.persons.length} ${role.persons.length === 1 ? 'Person' : 'Personen'}`,
      isTeamLeader: false, membershipId: null, isActive: true,
      children: role.persons.map(person =>
        personNode(person, `${contextId}:rolle:${role.key}`, teamRoleOf(person))),
    }));
  if (withoutRole.length) {
    nodes.push({
      id: `${contextId}:rolle:ohne`, kind: 'role', label: 'Ohne Rolle',
      searchText: 'Ohne Rolle',
      meta: `${withoutRole.length} ${withoutRole.length === 1 ? 'Person' : 'Personen'}`,
      isTeamLeader: false, membershipId: null, isActive: true,
      children: withoutRole.map(person =>
        personNode(person, `${contextId}:rolle:ohne`, teamRoleOf(person))),
    });
  }
  return nodes;
}

/**
 * Baut den Baum aus der API-Antwort von api/organisation.php.
 * Zweige, die der Akteur nicht sehen darf, fehlen in den Daten bzw.
 * im Scope und werden gar nicht erst erzeugt.
 */
export function buildOrganisationTree(data) {
  const branches = [];
  if (data.scope?.canViewStations) {
    branches.push({
      id: 'stationen', kind: 'branch', label: 'Stationen', searchText: 'Stationen',
      meta: `${data.stations.length} ${data.stations.length === 1 ? 'Station' : 'Stationen'}`,
      isTeamLeader: false, membershipId: null, isActive: true,
      children: data.stations.length === 0
        ? [noteNode('stationen', 'Noch keine Station angelegt.')]
        : data.stations.map(station => ({
          id: `station:${station.id}`, kind: 'station', label: station.name,
          searchText: `${station.name} ${station.code}`,
          // Keine Personen/Teams unter Stationen (keine belegte
          // Zuordnung) - als leer gekennzeichnet statt still ohne
          // Kinder, mit Hinweis als einzigem Kind.
          meta: `Kürzel ${station.code}${station.isActive ? '' : ' · inaktiv'}`
            + ' · leer (keine Personen/Teams zugeordnet)',
          isTeamLeader: false, membershipId: null, isActive: station.isActive,
          children: [noteNode(`station:${station.id}`,
            'Keine Personen oder Teams zugeordnet.')],
        })),
    });
  }
  const ownOnly = !data.scope?.canViewAllTeams;
  branches.push({
    id: 'teams', kind: 'branch', label: ownOnly ? 'Meine Teams' : 'Teams',
    searchText: ownOnly ? 'Meine Teams' : 'Teams',
    meta: `${data.teams.length} ${data.teams.length === 1 ? 'Team' : 'Teams'}`,
    isTeamLeader: false, membershipId: null, isActive: true,
    children: data.teams.length === 0
      ? [noteNode('teams', ownOnly
        ? 'Noch keinem Team zugeordnet.'
        : 'Noch keine Teams angelegt.')]
      : data.teams.map(team => {
        // Teamleitung schon in der Teamzeile nennen (auch
        // zugeklappt sichtbar); sie darf die Mitglieder des Teams
        // pflegen und ist im Baum fett hervorgehoben.
        const leaders = team.members
          .filter(member => member.teamRole === 'leader')
          .map(member => member.displayName);
        return {
          id: `team:${team.id}`, kind: 'team', label: team.name, searchText: team.name,
          meta: [
            team.members.length === 0
              ? 'leer'
              : `${team.members.length} ${team.members.length === 1 ? 'Mitglied' : 'Mitglieder'}`,
            ...(leaders.length ? [`Leitung: ${leaders.join(', ')}`] : []),
            ...(team.isActive ? [] : ['inaktiv']),
          ].join(' · '),
          isTeamLeader: false, membershipId: null, isActive: team.isActive,
          // Mitglieder nach Rolle gruppiert, jede Rolle aufklappbar.
          children: team.members.length === 0
            ? [noteNode(`team:${team.id}`, 'Noch keine Mitglieder.')]
            : roleNodes(team.members, `team:${team.id}`, member => member.teamRole),
        };
      }),
  });

  if (data.scope?.canViewAllPersons) {
    // Rollen-Zweig zwischen Teams und „Nicht zugeordnet“: jede
    // Rolle laesst sich aufklappen und zeigt ihre Personen.
    const nodes = roleNodes(data.persons, 'rollen', () => null);
    branches.push({
      id: 'rollen', kind: 'branch', label: 'Rollen', searchText: 'Rollen',
      meta: `${nodes.length} ${nodes.length === 1 ? 'Rolle' : 'Rollen'}`,
      isTeamLeader: false, membershipId: null, isActive: true,
      children: nodes.length === 0
        ? [noteNode('rollen', 'Noch keine Personen angelegt.')]
        : nodes,
    });
  }
  if (data.scope?.canViewAllPersons) {
    const unassigned = data.persons.filter(person => !person.teamCount);
    branches.push({
      id: 'nicht-zugeordnet', kind: 'branch', label: 'Nicht zugeordnet',
      searchText: 'Nicht zugeordnet',
      meta: `${unassigned.length} ${unassigned.length === 1 ? 'Person' : 'Personen'} ohne Team`,
      isTeamLeader: false, membershipId: null, isActive: true,
      children: unassigned.length === 0
        ? [noteNode('nicht-zugeordnet', 'Alle Personen sind einem Team zugeordnet.')]
        : unassigned.map(person => personNode(person, 'nicht-zugeordnet', null)),
    });
  }
  return {
    id: 'verein', kind: 'tenant', label: data.tenant.name, meta: 'Verein',
    searchText: `${data.tenant.name} Verein`,
    isTeamLeader: false, membershipId: null, isActive: true, children: branches,
  };
}

function normalize(text) {
  return text.toLocaleLowerCase('de-DE')
    .replaceAll('ä', 'ae').replaceAll('ö', 'oe')
    .replaceAll('ü', 'ue').replaceAll('ß', 'ss');
}

function nodeMatches(node, needle) {
  return normalize(node.searchText ?? node.label).includes(needle);
}

// Zaehler-Metas (z. B. "5 Personen ohne Team") stimmen nach dem
// Filtern nicht mehr; Trefferzahl statt Gesamtzahl zeigen.
function filteredMeta(node, children) {
  const hits = children.filter(child => child.kind !== 'note').length;
  if (node.kind === 'team') {
    // Kinder sind Rollen; Mitglieder zaehlen (Mehrfachrollen nur
    // einmal), nicht die Rollen-Knoten.
    const memberIds = new Set();
    const collect = child => {
      if (child.kind === 'person') memberIds.add(child.membershipId);
      child.children.forEach(collect);
    };
    children.forEach(collect);
    const members = memberIds.size;
    return `${members} ${members === 1 ? 'Mitglied' : 'Mitglieder'} (Treffer)`;
  }
  if (node.kind === 'role') {
    return `${hits} ${hits === 1 ? 'Person' : 'Personen'} (Treffer)`;
  }
  if (node.kind === 'branch') return `${hits} Treffer`;
  return node.meta;
}

/**
 * Suche: Treffer bleiben mit allen übergeordneten Knoten sichtbar.
 * Trifft ein Knoten selbst (z. B. ein Team), bleibt sein ganzer
 * Teilbaum stehen; trifft nur ein Kind, bleiben die Geschwister weg.
 * Leere Suche gibt den Baum unverändert zurück, ohne Treffer null.
 */
export function filterOrganisationTree(root, query) {
  const needle = normalize(query.trim());
  if (!needle) return root;
  if (nodeMatches(root, needle)) return root;
  const filter = node => {
    if (nodeMatches(node, needle)) return node;
    const children = node.children.map(filter).filter(Boolean);
    return children.length
      ? { ...node, meta: filteredMeta(node, children), children }
      : null;
  };
  // Die Wurzel (Verein) bleibt als Kontext immer stehen.
  const children = root.children.map(filter).filter(Boolean);
  return children.length ? { ...root, children } : null;
}

/** Alle aufklappbaren Knoten-IDs (für „Alle aufklappen“). */
export function expandableIds(root) {
  const ids = [];
  const walk = node => {
    if (node.children.length) ids.push(node.id);
    node.children.forEach(walk);
  };
  walk(root);
  return ids;
}

/** Standard-Aufklappzustand: Verein und Zweige offen, Teams/Rollen zu. */
export function defaultExpandedIds(root) {
  return [root.id, ...root.children.map(branch => branch.id)];
}

/**
 * Sichtbare Knoten in Anzeige-Reihenfolge für die Tastaturbedienung:
 * [{node, level, parentId, hasChildren, expanded}]. Ist expandedIds
 * null, gilt alles als aufgeklappt (Suche).
 */
export function flattenVisible(root, expandedIds) {
  const rows = [];
  const walk = (node, level, parentId) => {
    const hasChildren = node.children.length > 0;
    const expanded = hasChildren && (expandedIds === null || expandedIds.has(node.id));
    rows.push({ node, level, parentId, hasChildren, expanded });
    if (expanded) node.children.forEach(child => walk(child, level + 1, node.id));
  };
  walk(root, 1, null);
  return rows;
}
