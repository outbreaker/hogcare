import { useEffect, useRef, useState } from 'react';
import './admin.css';
import { formatGermanStoredDateTime } from '../../date-time';

// Audit-Lese-UI (Issue #20) auf der bestehenden API aus PR #137:
// GET api/audit.php?tenantId=&from=&to=&action=&entityType=&entityId=
//   &actorUserId=&limit=&cursor=
// Nur audit.view (Admin/Stationsleitung), serverseitig geprüft; Labor
// erhält 403. Kein Stationsfilter (API gibt keinen her), kein Rollback.
// Angezeigt werden nur DTO-Felder; Metadaten werden zusätzlich zur
// serverseitigen Allowlist hier defensiv gefiltert (keine PII/Secrets).
export type AuditEvent = {
  id: number;
  action: string;
  entityType: string;
  entityId: string | null;
  actorUserId: number | null;
  actorName: string | null;
  metadata: Record<string, unknown> | null;
  createdAt: string;
};
type AuditResponse = {
  events: AuditEvent[]; hasMore: boolean; limit: number; nextCursor: string | null;
};
export type AuditFilters = {
  from: string; to: string; action: string;
  entityType: string; entityId: string; actorUserId: string;
};
export const emptyAuditFilters: AuditFilters = {
  from: '', to: '', action: '', entityType: '', entityId: '', actorUserId: '',
};
export const AUDIT_PAGE_LIMIT = 50;

// Sequenzschutz: Nur die zuletzt gestartete Anfrage darf den Zustand
// setzen, eine langsame alte Antwort überschreibt keine neuere.
export function createLatestRequestGuard() {
  let current = 0;
  return {
    begin: () => ++current,
    isCurrent: (requestId: number) => requestId === current,
  };
}

export function buildAuditQuery(
  tenantId: number, filters: AuditFilters, cursor: string | null,
): string {
  const params = new URLSearchParams({ tenantId: String(tenantId) });
  for (const key of ['from', 'to', 'action', 'entityType', 'entityId', 'actorUserId'] as const) {
    const value = filters[key].trim();
    if (value) params.set(key, value);
  }
  params.set('limit', String(AUDIT_PAGE_LIMIT));
  if (cursor) params.set('cursor', cursor);
  return `api/audit.php?${params.toString()}`;
}

export function validateAuditFilters(filters: AuditFilters): string {
  if (filters.from && filters.to && filters.from > filters.to) {
    return 'Zeitraum ist ungültig (Beginn nach Ende).';
  }
  for (const key of ['action', 'entityType'] as const) {
    const value = filters[key].trim();
    if (value && !/^[a-z][a-z0-9_.-]{2,79}$/.test(value)) {
      return 'Aktion und Objekttyp bitte als Code eingeben (Kleinbuchstaben, Punkte, Striche).';
    }
  }
  const entityId = filters.entityId.trim();
  if (entityId && !/^[A-Za-z0-9_.:-]{1,64}$/.test(entityId)) {
    return 'Objekt-ID ist ungültig.';
  }
  const actor = filters.actorUserId.trim();
  if (actor && !/^[1-9]\d*$/.test(actor)) {
    return 'Akteur-ID bitte als positive Zahl eingeben.';
  }
  return '';
}

// Gleiche Allowlist wie serverseitig (hogcare_audit_sanitize_metadata),
// defensiv auch im Client: nur Code-Schlüssel, *_count/*_id und
// Rollen-/Feldlisten aus Codes werden angezeigt.
const CODE_KEYS = ['status', 'reason', 'role', 'source', 'channel', 'result', 'outcome', 'method', 'scope', 'kind', 'type'];
const NUMERIC_KEYS = ['retention_years', 'previous_retention_years'];
const LIST_KEYS = ['roles', 'previous_roles', 'changed_fields'];

export function auditMetadataEntries(
  metadata: Record<string, unknown> | null,
): [string, string][] {
  if (!metadata) return [];
  const entries: [string, string][] = [];
  for (const [key, value] of Object.entries(metadata)) {
    if (entries.length >= 20) break;
    if (!/^[a-z][a-z0-9_]{0,63}$/.test(key)) continue;
    if (typeof value === 'string') {
      if (CODE_KEYS.includes(key) && /^[a-z][a-z0-9_.-]{0,79}$/.test(value)) {
        entries.push([key, value]);
      }
    } else if (typeof value === 'boolean' || typeof value === 'number') {
      if (CODE_KEYS.includes(key) || NUMERIC_KEYS.includes(key)
        || /(^|_)(count|id)$/.test(key)) {
        entries.push([key, String(value)]);
      }
    } else if (Array.isArray(value) && LIST_KEYS.includes(key)) {
      const codes = value.filter(
        (item): item is string => typeof item === 'string' && /^[a-z][a-z0-9_]{0,49}$/.test(item),
      );
      if (codes.length) entries.push([key, codes.slice(0, 20).join(', ')]);
    }
  }
  return entries;
}

export function auditTimeLabel(createdAt: string): string {
  // Gespeicherte Zeit unverändert anzeigen (keine Zeitzonen-Zusage der API),
  // nur deutsches Format ohne Berlin-Umrechnung, auch bei Z/Offset-Suffix.
  return formatGermanStoredDateTime(createdAt, createdAt);
}

export function auditActorLabel(event: AuditEvent): string {
  if (event.actorName) return event.actorName;
  return event.actorUserId !== null ? `Nutzer-ID ${event.actorUserId}` : 'System';
}

export function AuditList({ events }: { events: AuditEvent[] }) {
  if (!events.length) {
    return <p>Keine Audit-Ereignisse für diese Filter gefunden.</p>;
  }
  return <ul className="admin-audit-list">{events.map(event => {
    const metadata = auditMetadataEntries(event.metadata);
    return <li className="admin-audit-event" key={event.id}>
      <div className="admin-audit-heading">
        <strong>{event.action || 'Unbekannte Aktion'}</strong>
        <span>{auditTimeLabel(event.createdAt)}</span>
      </div>
      <p>
        Objekt: {event.entityType || 'unbekannt'}
        {event.entityId !== null && <> · ID {event.entityId}</>}
        {' '}· Akteur: {auditActorLabel(event)}
      </p>
      {metadata.length > 0 && <dl className="admin-audit-meta">
        {metadata.map(([key, value]) => <div key={key}>
          <dt>{key}</dt><dd>{value}</dd>
        </div>)}
      </dl>}
    </li>;
  })}</ul>;
}

export default function AuditView({ tenantId }: { tenantId: number }) {
  const [filters, setFilters] = useState<AuditFilters>(emptyAuditFilters);
  const [applied, setApplied] = useState<AuditFilters>(emptyAuditFilters);
  const [events, setEvents] = useState<AuditEvent[] | null>(null);
  const [hasMore, setHasMore] = useState(false);
  const [nextCursor, setNextCursor] = useState<string | null>(null);
  // Cursor-Stapel für Zurück: Seite 1 hat keinen Cursor.
  const [cursors, setCursors] = useState<(string | null)[]>([null]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const requestGuard = useRef(createLatestRequestGuard());

  async function load(activeFilters: AuditFilters, cursor: string | null) {
    const requestId = requestGuard.current.begin();
    setLoading(true); setError('');
    try {
      const response = await fetch(buildAuditQuery(tenantId, activeFilters, cursor));
      const data = await response.json().catch(() => ({})) as Partial<AuditResponse> & { error?: string };
      if (!requestGuard.current.isCurrent(requestId)) return;
      if (!response.ok) {
        throw new Error(data.error || 'Audit-Log konnte nicht geladen werden.');
      }
      setEvents(Array.isArray(data.events) ? data.events : []);
      setHasMore(Boolean(data.hasMore));
      setNextCursor(data.nextCursor ?? null);
    } catch (e) {
      if (!requestGuard.current.isCurrent(requestId)) return;
      setEvents(null);
      setError(e instanceof Error ? e.message : 'Audit-Log konnte nicht geladen werden.');
    } finally {
      if (requestGuard.current.isCurrent(requestId)) setLoading(false);
    }
  }

  useEffect(() => {
    setFilters(emptyAuditFilters);
    setApplied(emptyAuditFilters);
    setCursors([null]);
    void load(emptyAuditFilters, null);
    // load hängt nur an tenantId; Filterwechsel laden über Aktionen.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [tenantId]);

  function applyFilters(event: React.FormEvent) {
    event.preventDefault();
    const problem = validateAuditFilters(filters);
    if (problem) { setError(problem); return; }
    setApplied(filters);
    setCursors([null]);
    void load(filters, null);
  }

  function resetFilters() {
    setFilters(emptyAuditFilters);
    setApplied(emptyAuditFilters);
    setCursors([null]);
    void load(emptyAuditFilters, null);
  }

  function nextPage() {
    if (loading || !hasMore || !nextCursor) return;
    setCursors(previous => [...previous, nextCursor]);
    void load(applied, nextCursor);
  }

  function previousPage() {
    if (loading || cursors.length <= 1) return;
    const stack = cursors.slice(0, -1);
    setCursors(stack);
    void load(applied, stack[stack.length - 1]);
  }

  const set = (key: keyof AuditFilters) => (event: React.ChangeEvent<HTMLInputElement>) =>
    setFilters(previous => ({ ...previous, [key]: event.target.value }));

  return <section className="card admin-audit">
    <h2>Audit-Log</h2>
    <p>Nachvollziehbare Änderungen im Verein, neueste zuerst. Nur lesend,
      ohne Finder-Personendaten und ohne Secrets. Zeitangaben sind die
      gespeicherte Zeit des Ereignisses.</p>
    <form className="admin-audit-filters" onSubmit={applyFilters}>
      <label>Von
        <input type="date" lang="de-DE" title="Format TT.MM.JJJJ" value={filters.from} onChange={set('from')} />
      </label>
      <label>Bis
        <input type="date" lang="de-DE" title="Format TT.MM.JJJJ" value={filters.to} onChange={set('to')} />
      </label>
      <label>Aktion (Code)
        <input type="text" value={filters.action} onChange={set('action')}
          placeholder="z. B. invite.created" autoComplete="off" />
      </label>
      <label>Objekttyp (Code)
        <input type="text" value={filters.entityType} onChange={set('entityType')}
          placeholder="z. B. invitation" autoComplete="off" />
      </label>
      <label>Objekt-ID
        <input type="text" value={filters.entityId} onChange={set('entityId')}
          autoComplete="off" />
      </label>
      <label>Akteur-ID
        <input type="number" min="1" step="1" value={filters.actorUserId}
          onChange={set('actorUserId')} />
      </label>
      <div className="admin-audit-filter-actions">
        <button type="submit" disabled={loading}>Filtern</button>
        <button type="button" onClick={resetFilters} disabled={loading}>
          Filter zurücksetzen
        </button>
      </div>
    </form>
    {error && <p role="alert">{error}</p>}
    {loading && <p role="status">Audit-Log wird geladen …</p>}
    {events !== null && <>
      <AuditList events={events} />
      <div className="admin-audit-pagination">
        <button type="button" onClick={previousPage}
          disabled={loading || cursors.length <= 1}>Zurück</button>
        <span>Seite {cursors.length} · {events.length} Ereignisse</span>
        <button type="button" onClick={nextPage} disabled={loading || !hasMore}>
          Weiter
        </button>
      </div>
    </>}
    {!loading && events === null && error && <button type="button"
      onClick={() => void load(applied, cursors[cursors.length - 1])}>
      Erneut laden
    </button>}
  </section>;
}
