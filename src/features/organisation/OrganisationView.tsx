import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import IconButton, { type ButtonDisplayMode } from '../../IconButton';
import {
  buildOrganisationTree, defaultExpandedIds, expandableIds,
  filterOrganisationTree, flattenVisible,
  type OrganisationData, type OrganisationNode, type OrganisationRow,
} from './organisation-tree.js';
import './organisation.css';

/**
 * Organisations-Baum (Issue #208), reine Leseansicht auf
 * GET api/organisation.php. Stationen, Teams und Rollen sind
 * parallele Zweige unter dem Verein: Teams sind stationsübergreifend
 * und Personen keiner Station fest zugeordnet, deshalb hängt nichts
 * davon unter einer Station. Sichtbarkeit entscheidet das Backend
 * (Scope in der Antwort); hier wird nichts zusätzlich versteckt
 * oder erfunden. Keine Kontakt-/Finder-PII, keine Schreibaktionen.
 */

const KIND_ICON: Record<OrganisationNode['kind'], string> = {
  tenant: '⌂', branch: '▦', station: '▣', team: '👥', role: '🎭', person: '👤', note: 'ℹ',
};
const KIND_LABEL: Record<OrganisationNode['kind'], string> = {
  tenant: 'Verein', branch: 'Bereich', station: 'Station',
  team: 'Team', role: 'Rolle', person: 'Person', note: 'Hinweis',
};

// Je Verein UND Nutzer: auf geteilten Geraeten darf der naechste
// Nutzer weder den Zustand erben noch Team-IDs sehen, die er selbst
// nicht sehen darf.
function storageKey(tenantId: number, userId: number) {
  return `hogcare.organisation.expanded:${tenantId}:${userId}`;
}

function storedExpanded(tenantId: number, userId: number): string[] | null {
  try {
    const raw = window.sessionStorage.getItem(storageKey(tenantId, userId));
    if (!raw) return null;
    const parsed = JSON.parse(raw) as unknown;
    return Array.isArray(parsed)
      ? parsed.filter((id): id is string => typeof id === 'string')
      : null;
  } catch { return null; }
}

export default function OrganisationView({ tenantId, userId, buttonDisplayMode, reloadCounter = 0 }: {
  tenantId: number;
  userId: number;
  buttonDisplayMode?: ButtonDisplayMode;
  reloadCounter?: number;
}) {
  const [data, setData] = useState<OrganisationData | null>(null);
  const [error, setError] = useState('');
  const [search, setSearch] = useState('');
  const [expanded, setExpanded] = useState<Set<string>>(new Set());
  const [focusedId, setFocusedId] = useState<string>('verein');
  const rowRefs = useRef(new Map<string, HTMLLIElement>());
  // Generation guard wie TeamsView: späte Antworten für einen
  // früheren Verein dürfen nie unter dem neuen rendern.
  const generationRef = useRef(0);
  // Load-Sequenz je GET: ueberlappende Refreshes (wiederholtes
  // Umschalten, #237) duerfen nicht mit derselben Generation
  // laufen, sonst ersetzt eine spaete alte Antwort den aktuellen
  // Baum (Copilot-Fund PR #242).
  const loadSeqRef = useRef(0);
  // Reload-Zaehler beim Mount merken: der Erst-Load laeuft schon,
  // nur spaetere Aenderungen laden erneut (#237, kein Doppel-GET).
  const seenReloadCounterRef = useRef(reloadCounter);

  const load = useCallback(async (generation: number) => {
    const seq = ++loadSeqRef.current;
    try {
      const response = await fetch(`api/organisation.php?tenantId=${tenantId}`);
      const body = await response.json().catch(() => ({}));
      if (generation !== generationRef.current || seq !== loadSeqRef.current) return;
      if (!response.ok) throw new Error(body.error || 'Organisation konnte nicht geladen werden.');
      const loaded = body as OrganisationData;
      setData(loaded);
      setError('');
      const root = buildOrganisationTree(loaded);
      const valid = new Set(expandableIds(root));
      const stored = storedExpanded(tenantId, userId);
      // [] ist ein gueltiger Zustand (alles zugeklappt), kein
      // fehlender Eintrag; nur null faellt auf den Standard zurueck.
      setExpanded(new Set(stored === null
        ? defaultExpandedIds(root)
        : stored.filter(id => valid.has(id))));
      setFocusedId(root.id);
    } catch (e) {
      if (generation !== generationRef.current || seq !== loadSeqRef.current) return;
      setError(e instanceof Error ? e.message : 'Organisation konnte nicht geladen werden.');
    }
  }, [tenantId, userId]);

  useEffect(() => {
    const generation = ++generationRef.current;
    setData(null);
    setError('');
    setSearch('');
    void load(generation);
    return () => {
      if (generationRef.current === generation) generationRef.current += 1;
    };
  }, [load]);

  // Umschalten im gemeinsamen Bereich (#237) laedt frisch, ohne
  // Suche/Aufklappzustand zu verwerfen.
  useEffect(() => {
    if (reloadCounter === seenReloadCounterRef.current) return;
    seenReloadCounterRef.current = reloadCounter;
    if (reloadCounter > 0) void load(generationRef.current);
  }, [reloadCounter, load]);

  const root = useMemo(() => (data ? buildOrganisationTree(data) : null), [data]);
  const searching = search.trim() !== '';
  const visibleRoot = useMemo(
    () => (root ? filterOrganisationTree(root, search) : null),
    [root, search],
  );
  const rows = useMemo(
    () => (visibleRoot ? flattenVisible(visibleRoot, searching ? null : expanded) : []),
    [visibleRoot, searching, expanded],
  );

  const applyExpanded = useCallback((next: Set<string>) => {
    setExpanded(next);
    try {
      window.sessionStorage.setItem(storageKey(tenantId, userId), JSON.stringify([...next]));
    } catch { /* Storage nicht verfügbar: Zustand bleibt im State */ }
  }, [tenantId, userId]);

  const toggle = useCallback((id: string) => {
    const next = new Set(expanded);
    if (next.has(id)) next.delete(id); else next.add(id);
    applyExpanded(next);
  }, [expanded, applyExpanded]);

  const focusRow = useCallback((id: string) => {
    setFocusedId(id);
    rowRefs.current.get(id)?.focus();
  }, []);

  // Nach Suche/Zuklappen kann der fokussierte Knoten verschwunden
  // sein; dann ist die Wurzel der einzige Tab-Stopp im Baum.
  const effectiveFocusedId = rows.some(row => row.node.id === focusedId)
    ? focusedId : rows[0]?.node.id;

  function onTreeKeyDown(event: React.KeyboardEvent) {
    const index = rows.findIndex(row => row.node.id === effectiveFocusedId);
    if (index < 0) return;
    const row = rows[index];
    const move = (target: OrganisationRow | undefined) => {
      if (target) { event.preventDefault(); focusRow(target.node.id); }
    };
    switch (event.key) {
      case 'ArrowDown': move(rows[index + 1]); break;
      case 'ArrowUp': move(rows[index - 1]); break;
      case 'Home': move(rows[0]); break;
      case 'End': move(rows[rows.length - 1]); break;
      case 'ArrowRight':
        if (row.hasChildren && !row.expanded && !searching) {
          event.preventDefault(); toggle(row.node.id);
        } else if (row.hasChildren && row.expanded) {
          move(rows[index + 1]);
        }
        break;
      case 'ArrowLeft':
        if (row.hasChildren && row.expanded && !searching) {
          event.preventDefault(); toggle(row.node.id);
        } else if (row.parentId) {
          move(rows.find(candidate => candidate.node.id === row.parentId));
        }
        break;
      case 'Enter':
      case ' ':
        // Immer abfangen, sonst scrollt Space die Seite, waehrend
        // der Fokus im Baum steht (Blattknoten/Suche).
        event.preventDefault();
        if (row.hasChildren && !searching) toggle(row.node.id);
        break;
      default: break;
    }
  }

  if (!data || !root) {
    return <section className="card"><h2>Organisation</h2>
      {error ? <p className="error" role="alert">{error}</p>
        : <p>Organisation wird geladen …</p>}</section>;
  }

  const renderNode = (node: OrganisationNode, level: number): React.ReactNode => {
    const row = rows.find(candidate => candidate.node.id === node.id);
    const hasChildren = node.children.length > 0;
    const isExpanded = searching ? hasChildren : expanded.has(node.id);
    return <li key={node.id} role="treeitem" aria-level={level}
      ref={element => {
        if (element) rowRefs.current.set(node.id, element);
        else rowRefs.current.delete(node.id);
      }}
      tabIndex={effectiveFocusedId === node.id ? 0 : -1}
      onFocus={event => {
        // Fokus-Events blubbern durch die verschachtelten
        // treeitems bis zur Wurzel; ohne diese Pruefung wuerde
        // jeder Vorfahre den fokussierten Knoten ueberschreiben
        // (zuletzt die Wurzel) und Roving-Tabindex/aria-selected
        // sowie die Pfeiltasten-Navigation blieben an der
        // Wurzel haengen.
        if (event.target === event.currentTarget) setFocusedId(node.id);
      }}
      aria-expanded={hasChildren ? isExpanded : undefined}
      aria-selected={effectiveFocusedId === node.id}
      className={`organisation-item organisation-item--${node.kind}${node.isTeamLeader ? ' organisation-item--leader' : ''}${node.isActive ? '' : ' organisation-item--inactive'}`}>
      <div className="organisation-row"
        data-membership-id={node.membershipId ?? undefined}
        onClick={() => {
          // DOM-Fokus mitziehen: Die Zeile selbst ist nicht
          // fokussierbar, ein Klick wuerde den Fokus sonst auf
          // <body> fallen lassen und die Tastatursteuerung des
          // Baums (Pfeile/Home/End) liefe ins Leere, obwohl der
          // Roving-Tabindex schon auf diesem Knoten steht.
          focusRow(node.id);
          if (hasChildren && !searching) toggle(node.id);
        }}>
        <span className="organisation-toggle" aria-hidden="true">
          {hasChildren ? (isExpanded ? '▾' : '▸') : ''}
        </span>
        <span className="organisation-icon" aria-hidden="true">{KIND_ICON[node.kind]}</span>
        <span className="organisation-label">
          <span className="sr-only">{KIND_LABEL[node.kind]}: </span>
          <strong>{node.label}</strong>
          {node.meta && <span className="organisation-meta"> {node.meta}</span>}
        </span>
      </div>
      {hasChildren && isExpanded && row && (
        <ul role="group" className="organisation-group">
          {node.children.map(child => renderNode(child, level + 1))}
        </ul>
      )}
    </li>;
  };

  return <section className="card organisation">
    <h2>Organisation</h2>
    <p>Stationen, Teams und Rollen stehen nebeneinander: Teams sind
      stationsübergreifend, und Personen sind keiner Station fest
      zugeordnet (Stationsleitung und Stationspersonal wirken
      vereinsweit). Eine Person kann in mehreren Teams stehen und
      mehrere Rollen haben; sie erscheint dann in jedem davon.
      In einem Team sind die Mitglieder nach Rolle gruppiert.
      Teamleitungen sind fett hervorgehoben und dürfen die
      Mitglieder ihres Teams pflegen.</p>
    {error && <p className="error" role="alert">{error}</p>}
    <div className="organisation-tools">
      <label className="organisation-search">Suche
        <input type="search" value={search} placeholder="Station, Team, Rolle oder Person"
          onChange={event => setSearch(event.target.value)} />
      </label>
      <span className="organisation-actions">
        <IconButton icon="expand-all" label="Alle aufklappen" mode={buttonDisplayMode}
          disabled={searching}
          onClick={() => applyExpanded(new Set(expandableIds(root)))} />
        <IconButton icon="collapse-all" label="Alle zuklappen" mode={buttonDisplayMode}
          disabled={searching}
          onClick={() => applyExpanded(new Set([root.id]))} />
      </span>
    </div>
    {visibleRoot
      ? <ul role="tree" aria-label={`Organisation von ${root.label}`}
          className="organisation-tree" onKeyDown={onTreeKeyDown}>
          {renderNode(visibleRoot, 1)}
        </ul>
      : <p role="status">Keine Treffer für „{search.trim()}“.</p>}
  </section>;
}
