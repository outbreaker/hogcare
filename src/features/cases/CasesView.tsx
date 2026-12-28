import { useEffect, useRef, useState, type ReactNode } from 'react';
import QRCode from 'qrcode';
import { buildCaseQrUrl } from './label-url.js';
import { caseReturnLabel, type CaseReturnView } from './case-navigation.js';
import { ClinicalSection } from './ClinicalCases';
import { MedicationSection } from './MedicationSection';
import { AssignmentSection, type Assignment, type Candidates } from './AssignmentSection';
import { CaseMasterDataSection, type CaseMasterData, type ClosureType } from './CaseMasterDataSection';
import {
  buildCaseListQuery, defaultCaseListFilters, hasActiveCaseFilters,
  isStationDefaultActive,
  mergeCasePages, reloadCaseListPages,
  CASE_LIST_PAGE_SIZE, type CaseListCursor, type CaseListFilters,
} from './case-list.js';
import './cases.css';
import { formatGermanDate } from '../../date-time';

type CaseSummary = {
  id: number;
  caseNumber: string;
  status: 'aktiv' | 'abgeschlossen';
  closureType: string | null;
  intakeAt: string;
  stationName: string;
  phaseLabel: string | null;
  memberName: string | null;
  placeName: string | null;
  placeCapacity: number | null;
  placeOccupied: number | null;
  lastDecline: { memberName: string | null; reason: string | null; endedAt: string } | null;
};
// Fallakte aus dem Detail-Endpunkt (serverseitig berechtigt). Finder-
// Daten liefert die API nur nach Zugriffspraedikat (Labor/Tierarzt nie)
// und werden dann in der Stammdaten-Sektion dargestellt.
type CaseDetail = CaseMasterData & {
  id: number;
  caseNumber: string;
  intakeAt: string;
  stationId: number;
  stationName: string | null;
  assignment: Assignment | null;
  history: Assignment[];
  canAssign: boolean;
  isAssignedToMe: boolean;
};
type Tenant = { id: number; permissions: string[] };
type CaseListSummary = {
  total: number; active: number; unassignedActive: number;
  placeCapacity: number; placeOccupied: number; placeFree: number;
};
type CaseListStation = { id: number; name: string; code: string; isActive: boolean };
type CaseListResponse = {
  cases: CaseSummary[]; nextCursor: CaseListCursor | null;
  summary: CaseListSummary | null; canViewAll: boolean;
  stations: CaseListStation[];
};

const formatDate = (value: string) => formatGermanDate(value);

// Druckmodus am body, damit Fallakte und Boxenetikett nicht
// gegenseitig ihre Druckansicht verdrängen (beide window.print).
// Ohne Modus (Strg+P in der Akte) gilt die Fallakte.
export function printWithMode(mode: 'cases-printing-file' | 'cases-printing-labels') {
  document.body.classList.remove('cases-printing-file', 'cases-printing-labels');
  document.body.classList.add(mode);
  const media = window.matchMedia('print');
  const cleanup = () => {
    document.body.classList.remove(mode);
    media.removeEventListener('change', onMediaChange);
  };
  const onMediaChange = (event: MediaQueryListEvent) => {
    if (!event.matches) cleanup();
  };
  window.addEventListener('afterprint', cleanup, { once: true });
  media.addEventListener('change', onMediaChange);
  window.print();
}

export function formatPrintDate(date = new Date()) {
  return formatGermanDate(date);
}

export default function CasesView({ tenant, roles, csrfToken, onCsrfToken,
  detailCaseId, returnTo, canCreate, onCreateCase, returnReloadCounter, onOpenCase, onCloseCase, renderHistory }: {
  tenant: Tenant; roles: string[]; csrfToken: string;
  onCsrfToken: (token: string) => void;
  // Fallakte ist eine eigene Ansicht (Issue #130): detailCaseId gesetzt
  // = nur Akte, sonst nur Liste. Die Komponente bleibt dabei gemountet,
  // damit Suche/Listenstand für die Rückkehr erhalten bleiben.
  detailCaseId: number | null; returnTo: CaseReturnView;
  canCreate: boolean; onCreateCase: () => void; returnReloadCounter: number;
  onOpenCase: (caseId: number) => void; onCloseCase: () => void;
  renderHistory: (caseId: number, closed: boolean) => ReactNode;
}) {
  const [cases, setCases] = useState<CaseSummary[]>([]);
  const [detail, setDetail] = useState<CaseDetail | null>(null);
  const [candidates, setCandidates] = useState<Candidates>(null);
  const [closureTypes, setClosureTypes] = useState<ClosureType[]>([]);
  const [qrImage, setQrImage] = useState('');
  const [labelName, setLabelName] = useState('Igel');
  const [labelHints, setLabelHints] = useState('');
  const [copies, setCopies] = useState('1');
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [detailError, setDetailError] = useState('');
  const [detailAttempt, setDetailAttempt] = useState(0);
  const [search, setSearch] = useState('');
  // Rollen-Default Ort/Phase (#161): Leitung/Personal starten mit
  // Station, Admin/Päppler/Tierarzt mit Alle Orte. Komponente wird
  // je Verein neu gemountet (key=tenant.id), der Listenkontext
  // bleibt beim Öffnen/Zurück aus der Akte erhalten.
  const [filters, setFilters] = useState<CaseListFilters>(
    () => defaultCaseListFilters(roles));
  // Marker „Standard: Stations-Igel“ nur für den unberührten
  // Rollen-Default; manuelles Ändern von Ort/Phase löscht ihn,
  // auch bei Rückkehr zu „Station“ (#161, Copilot #172).
  const [phaseDefaultUntouched, setPhaseDefaultUntouched] = useState(true);
  const [summary, setSummary] = useState<CaseListSummary | null>(null);
  const [stations, setStations] = useState<CaseListStation[]>([]);
  const [nextCursor, setNextCursor] = useState<CaseListCursor | null>(null);
  const [loadingMore, setLoadingMore] = useState(false);
  const listGeneration = useRef(0);
  const generation = useRef(0);
  const detailHeadingRef = useRef<HTMLHeadingElement>(null);

  useEffect(() => {
    if (detailCaseId !== null) detailHeadingRef.current?.focus();
  }, [detailCaseId]);

  // Suche serverseitig mit Debounce; Filterwechsel setzt die
  // Pagination zurueck (erster Seitenlauf unten).
  useEffect(() => {
    const timer = window.setTimeout(() => {
      setFilters(previous => previous.search === search.trim()
        ? previous : { ...previous, search: search.trim() });
    }, 300);
    return () => window.clearTimeout(timer);
  }, [search]);

  const [listReload, setListReload] = useState(0);
  const initialReturnReloadRef = useRef(returnReloadCounter);
  const previousDetailRef = useRef<number | null>(null);
  useEffect(() => {
    // Rückkehr aus der Fallakte: Liste still aktualisieren (Änderungen
    // aus der Akte sichtbar), Suche und Scrollposition bleiben, weil
    // die Komponente gemountet bleibt und kein Ladezustand gezeigt wird.
    if (previousDetailRef.current !== null && detailCaseId === null) {
      setListReload(value => value + 1);
    }
    previousDetailRef.current = detailCaseId;
  }, [detailCaseId]);

  useEffect(() => {
    const current = ++listGeneration.current;
    const silent = listReload > 0 || returnReloadCounter !== initialReturnReloadRef.current;
    // Fehler immer zurücksetzen: Ein stiller Reload nach einer
    // fehlgeschlagenen Initialanfrage darf deren Meldung nicht
    // stehen lassen, wenn er erfolgreich war.
    setError('');
    if (!silent) setLoading(true);
    // Stiller Reload nach Rückkehr aus der Akte lädt die bereits
    // sichtbare Menge seitenweise per Cursor neu (auch ueber 200
    // Faelle hinaus), damit Suche, Filter und Scrollposition
    // erhalten bleiben und keine Faelle wegfallen.
    const loadPage = async (cursor: CaseListCursor | null, limit: number) => {
      const response = await fetch(buildCaseListQuery(tenant.id, filters, cursor, limit));
      const data = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(data.error || 'Fälle konnten nicht geladen werden.');
      return data as CaseListResponse;
    };
    let lastPage: CaseListResponse | null = null;
    const load = silent
      ? reloadCaseListPages(cases.length, async (cursor, limit) => {
          lastPage = await loadPage(cursor, limit);
          return { cases: lastPage.cases ?? [], nextCursor: lastPage.nextCursor ?? null };
        }).then(({ cases: reloaded, nextCursor: cursor }) => ({
          ...(lastPage as CaseListResponse), cases: reloaded, nextCursor: cursor,
        }))
      : loadPage(null, CASE_LIST_PAGE_SIZE);
    load
      .then(data => {
        if (listGeneration.current !== current) return;
        setCases(data.cases ?? []);
        setNextCursor(data.nextCursor ?? null);
        setSummary(data.summary ?? null);
        setStations(data.stations ?? []);
      })
      .catch(loadError => {
        if (listGeneration.current === current) setError(loadError instanceof Error
          ? loadError.message : 'Fälle konnten nicht geladen werden.');
      })
      // Auch stiller Reload beendet den Ladezustand: Läuft die
      // initiale Anfrage noch, wird sie durch den Reload abgebrochen
      // und würde loading sonst nie zurücksetzen.
      .finally(() => { if (listGeneration.current === current) setLoading(false); });
    // cases.length nur fuer die Reload-Menge, kein eigener Trigger.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [tenant.id, listReload, returnReloadCounter, filters]);

  async function loadMoreCases() {
    if (!nextCursor || loadingMore) return;
    const current = listGeneration.current;
    setLoadingMore(true);
    setError('');
    try {
      const response = await fetch(buildCaseListQuery(tenant.id, filters, nextCursor));
      const data = await response.json().catch(() => ({})) as Partial<CaseListResponse>
        & { error?: string };
      if (!response.ok) throw new Error(data.error || 'Weitere Fälle konnten nicht geladen werden.');
      if (listGeneration.current !== current) return;
      setCases(previous => mergeCasePages(previous, data.cases ?? []));
      setNextCursor(data.nextCursor ?? null);
      if (data.summary !== undefined) setSummary(data.summary);
      if (data.stations) setStations(data.stations);
    } catch (loadError) {
      if (listGeneration.current === current) setError(loadError instanceof Error
        ? loadError.message : 'Weitere Fälle konnten nicht geladen werden.');
    } finally {
      // Immer zuruecksetzen: Bei Filterwechsel waehrend des Ladens
      // wuerde der Generation-Guard den Button sonst dauerhaft
      // deaktiviert lassen.
      setLoadingMore(false);
    }
  }

  useEffect(() => {
    const current = ++generation.current;
    // Reload desselben Falls (z. B. nach Zuweisung) ohne Leerzustand,
    // damit Erfolgsmeldung und Scrollposition erhalten bleiben.
    setDetail(previous => previous?.id === detailCaseId ? previous : null);
    setQrImage('');
    setDetailError('');
    if (detailCaseId === null) return;
    fetch(`api/case-assignments.php?tenantId=${tenant.id}&caseId=${detailCaseId}`)
      .then(async response => {
        const data = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error('Fall nicht gefunden oder keine Berechtigung.');
        return data as { case: CaseDetail; candidates: Candidates; closureTypes?: ClosureType[] };
      })
      .then(record => {
        if (generation.current === current) {
          setDetail(record.case); setCandidates(record.candidates ?? null);
          setClosureTypes(record.closureTypes ?? []);
        }
      })
      .catch(detailError => {
        if (generation.current === current) setDetailError(detailError instanceof Error
          ? detailError.message : 'Fall nicht gefunden oder keine Berechtigung.');
      });
    return () => { generation.current += 1; };
  }, [tenant.id, detailCaseId, detailAttempt]);

  const qrUrl = detail ? buildCaseQrUrl(detail.id, tenant.id, window.location.href) : '';
  useEffect(() => {
    let cancelled = false;
    setQrImage('');
    if (!qrUrl) return () => { cancelled = true; };
    QRCode.toDataURL(qrUrl, { errorCorrectionLevel: 'M', margin: 1, width: 240 })
      .then(image => { if (!cancelled) setQrImage(image); })
      .catch(() => { if (!cancelled) setError('Der QR-Code konnte nicht erstellt werden.'); });
    return () => { cancelled = true; };
  }, [qrUrl]);

  const filtersActive = hasActiveCaseFilters(filters, roles);
  // Zuweisungsfilter nur mit cases.view_all aus tenant.permissions
  // (UI-Quelle der Wahrheit wie App.can), keine hartkodierte
  // Rollenliste; Paeppler sehen serverseitig nur eigene Faelle.
  const canViewAll = tenant.permissions.includes('*')
    || tenant.permissions.includes('cases.view_all');

  useEffect(() => {
    setLabelName('Igel');
    setLabelHints('');
    setCopies('1');
  }, [tenant.id, detailCaseId]);

  if (detailCaseId === null) return <section className="card cases-view">
    <div className="cases-list-head"><h2>Fallübersicht</h2>
      {canCreate && <button type="button" onClick={onCreateCase}>Neuen Fall aufnehmen</button>}
    </div>
    {summary && <dl className="cases-detail cases-summary" aria-label="Bestand und Kapazität im Verein">
      <div><dt>Aktive Fälle</dt><dd>{summary.active}</dd></div>
      <div><dt>Nicht zugewiesen</dt><dd>{summary.unassignedActive}</dd></div>
      <div><dt>Fälle gesamt</dt><dd>{summary.total}</dd></div>
      <div><dt>Plätze frei</dt><dd>{summary.placeFree} von {summary.placeCapacity}</dd></div>
      <div><dt>Bezug</dt><dd>Gesamter Verein, unabhängig vom Filter</dd></div>
    </dl>}
    {error && <p className="error" role="alert">{error}</p>}
    <div className="cases-filters">
      <label>Fälle suchen
        <input type="search" value={search} onChange={event => setSearch(event.target.value)}
          placeholder="Fallnummer, Person, Platz, Status oder Phase" /></label>
      <label>Status
        <select value={filters.status}
          onChange={event => setFilters(previous => ({
            ...previous, status: event.target.value as CaseListFilters['status'],
          }))}>
          <option value="">Alle</option>
          <option value="aktiv">Aktiv</option>
          <option value="abgeschlossen">Abgeschlossen</option>
        </select></label>
      <label>Station
        <select value={filters.stationId}
          onChange={event => setFilters(previous => ({
            ...previous, stationId: event.target.value,
          }))}>
          <option value="">Alle Stationen</option>
          {filters.stationId && !stations.some(station => String(station.id) === filters.stationId)
            && <option value={filters.stationId}>Gewählte Station</option>}
          {stations.map(station => <option key={station.id} value={station.id}>
            {station.name}{station.isActive ? '' : ' (deaktiviert)'}</option>)}
        </select></label>
      <label>Ort/Phase
        <select value={filters.phase}
          onChange={event => {
            setPhaseDefaultUntouched(false);
            setFilters(previous => ({
              ...previous, phase: event.target.value as CaseListFilters['phase'],
            }));
          }}>
          <option value="">Alle Orte</option>
          <option value="station">Station</option>
          <option value="innen">Innenpflege</option>
          <option value="aussen">Außenpflege</option>
          <option value="winterschlaf">Winterschlaf</option>
          <option value="tierarzt">Tierarzt</option>
          <option value="unassigned">Nicht zugewiesen</option>
        </select>
        {isStationDefaultActive(filters, roles, phaseDefaultUntouched)
          && <span className="muted cases-phase-default-hint">
            Standard: Stations-Igel (aktiv)</span>}</label>
      {canViewAll && <label>Zuweisung
        <select value={filters.assignment}
          onChange={event => setFilters(previous => ({
            ...previous, assignment: event.target.value as CaseListFilters['assignment'],
          }))}>
          <option value="">Alle</option>
          <option value="mine">Mir zugewiesen</option>
          <option value="unassigned">Nicht zugewiesen</option>
          <option value="assigned">Zugewiesen</option>
        </select></label>}
      {filtersActive && <button type="button" className="ghost"
        onClick={() => {
          setSearch('');
          setFilters(defaultCaseListFilters(roles));
          setPhaseDefaultUntouched(true);
        }}>Filter zurücksetzen</button>}
    </div>
    {loading ? <p role="status">Fälle werden geladen …</p>
      : cases.length === 0 ? <p>{filtersActive || filters.phase !== ''
          ? 'Keine passenden Fälle gefunden.'
          : 'Noch keine Fälle vorhanden.'}</p>
      : <>
          <ul className="rows cases-list">
            {cases.map(item => <li key={item.id}>
              <div><strong>{item.caseNumber}</strong>
                <span>{item.stationName} · {formatDate(item.intakeAt)}
                  {item.placeName ? ` · ${item.placeName}` : ''}
                  {item.placeName && item.placeCapacity !== null
                    ? ` (${item.placeOccupied ?? 0}/${item.placeCapacity} belegt)` : ''}</span>
                <span>{item.memberName
                  ? `${item.phaseLabel ?? 'Zugewiesen'}: ${item.memberName}`
                  : 'Nicht zugewiesen'}
                  {item.status === 'abgeschlossen' ? ' · Abgeschlossen' : ''}</span>
                {item.lastDecline && <span className="cases-decline-note">
                  Abgelehnt{item.lastDecline.memberName ? ` von ${item.lastDecline.memberName}` : ''}
                  {item.lastDecline.reason ? `: ${item.lastDecline.reason}` : ''}</span>}</div>
              <button type="button" className="ghost"
                aria-label={`Fall ${item.caseNumber} öffnen`}
                onClick={() => { setError(''); onOpenCase(item.id); }}>
                Fall öffnen</button>
            </li>)}
          </ul>
          {nextCursor && <button type="button" className="ghost"
            disabled={loadingMore} onClick={() => void loadMoreCases()}>
            {loadingMore ? 'Weitere Fälle werden geladen …' : 'Weitere Fälle laden'}</button>}
        </>}
  </section>;

  return <section className="card cases-view cases-print-root">
    <div className="cases-detail-head">
      <button type="button" className="ghost" onClick={onCloseCase}>
        ← {caseReturnLabel(returnTo)}</button>
      <h2 ref={detailHeadingRef} tabIndex={-1}>Fallakte{detail ? ` ${detail.caseNumber}` : ''}</h2>
      {detail && <button type="button" className="ghost cases-print-button"
        onClick={() => printWithMode('cases-printing-file')}>
        Fallakte drucken</button>}
    </div>
    {detail && <header className="cases-print-header" aria-hidden="true">
      <strong>Fallakte {detail.caseNumber}</strong>
      <span>{detail.stationName ? `Station: ${detail.stationName} · ` : ''}
        Druckdatum: {formatPrintDate()}</span>
    </header>}
    <section className="cases-label-section" aria-live="polite">
      {detailError ? <>
        <p className="error" role="alert">{detailError}</p>
        <button type="button" className="ghost"
          onClick={() => setDetailAttempt(attempt => attempt + 1)}>Fall erneut laden</button>
      </>
        : !detail ? <p>Fallakte wird geprüft …</p> : <>
        <dl className="cases-detail">
          <div><dt>Fallnummer</dt><dd>{detail.caseNumber}</dd></div>
          <div><dt>Status</dt><dd>{detail.status === 'abgeschlossen'
            ? `Abgeschlossen${detail.closureLabel ? ` · ${detail.closureLabel}` : ''}`
            : 'Aktiv'}</dd></div>
          <div><dt>Aufnahme</dt><dd>{formatDate(detail.intakeAt)}</dd></div>
          {detail.stationName && <div><dt>Station</dt><dd>{detail.stationName}</dd></div>}
          {detail.assignment && <div><dt>Phase</dt><dd>{detail.assignment.phaseLabel}</dd></div>}
          {detail.assignment?.memberName && <div><dt>Verantwortlich</dt>
            <dd>{detail.assignment.memberName}
              {detail.assignment.placeName ? ` · ${detail.assignment.placeName}` : ''}</dd></div>}
          {detail.intakeReason && <div><dt>Aufnahmegrund</dt><dd>{detail.intakeReason}</dd></div>}
          {detail.weightGrams !== null && <div><dt>Gewicht</dt><dd>{detail.weightGrams} g</dd></div>}
          {detail.condition && <div><dt>Zustand</dt><dd>{detail.condition}</dd></div>}
          {detail.notes && <div><dt>Notizen</dt><dd>{detail.notes}</dd></div>}
        </dl>
        <AssignmentSection key={`assign-${tenant.id}-${detail.id}`} tenantId={tenant.id}
          caseId={detail.id} stationId={detail.stationId} status={detail.status}
          assignment={detail.assignment} history={detail.history ?? []}
          candidates={candidates} canAssign={detail.canAssign}
          isAssignedToMe={detail.isAssignedToMe} csrfToken={csrfToken}
          onCsrfToken={onCsrfToken}
          onChanged={() => setDetailAttempt(attempt => attempt + 1)} />
        <CaseMasterDataSection key={`master-${tenant.id}-${detail.id}`} tenantId={tenant.id}
          caseId={detail.id} detail={detail} closureTypes={closureTypes}
          csrfToken={csrfToken} onCsrfToken={onCsrfToken}
          onChanged={() => setDetailAttempt(attempt => attempt + 1)} />
        <ClinicalSection key={`${tenant.id}-${detail.id}`} tenantId={tenant.id}
          roles={roles} csrfToken={csrfToken} onCsrfToken={onCsrfToken}
          caseId={detail.id} status={detail.status}
          isAssignedToMe={detail.isAssignedToMe} />
        <MedicationSection key={`${tenant.id}-${detail.id}`} tenantId={tenant.id}
          caseId={detail.id} roles={roles} csrfToken={csrfToken} onCsrfToken={onCsrfToken}
          status={detail.status} isAssignedToMe={detail.isAssignedToMe}
          assignment={detail.assignment} />
        {detail.id === detailCaseId && renderHistory(detail.id, detail.status === 'abgeschlossen')}
        <div className="cases-label-block">
        <h3>Boxenetikett</h3>
        <p>Das Etikett enthält nur die Angaben unten und den QR-Code. Name und Hinweise
          werden nicht gespeichert.</p>
        <div className="cases-label-fields">
          <label htmlFor="cases-label-name">Name des Igels
            <input id="cases-label-name" maxLength={80} value={labelName}
              onChange={event => setLabelName(event.target.value)} /></label>
          <label htmlFor="cases-label-hints">Hinweise (optional)
            <textarea id="cases-label-hints" rows={2} maxLength={120} value={labelHints}
              onChange={event => setLabelHints(event.target.value)} /></label>
          <label htmlFor="cases-label-copies">Anzahl Etiketten
            <select id="cases-label-copies" value={copies}
              onChange={event => setCopies(event.target.value)}>
              {Array.from({ length: 8 }, (_, index) => String(index + 1))
                .map(count => <option key={count} value={count}>{count}</option>)}
            </select></label>
        </div>
        <div className="cases-label-preview" aria-label="Druckvorschau Boxenetikett">
          {Array.from({ length: Number(copies) }, (_, index) =>
            <article className="cases-print-label" key={index}>
              <div className="cases-print-details">
                <strong>{detail.caseNumber}</strong>
                <span className="cases-label-name">{labelName || 'Igel'}</span>
                {labelHints.trim() && <span className="cases-label-hints">{labelHints.trim()}</span>}
              </div>
              {qrImage
                ? <img className="cases-label-qr" src={qrImage} alt="QR-Code zur Fallakte" />
                : <span className="cases-label-qr-placeholder" role="status">QR-Code wird erstellt …</span>}
            </article>)}
        </div>
        <button type="button" onClick={() => printWithMode('cases-printing-labels')}
          disabled={!qrImage}>
          Etiketten drucken</button>
        </div>
      </>}
    </section>
    <div className="cases-detail-head">
      <button type="button" className="ghost" onClick={onCloseCase}>
        ← {caseReturnLabel(returnTo)}</button>
    </div>
  </section>;
}
