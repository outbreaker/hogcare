import { useEffect, useRef, useState, type ReactNode } from 'react';
import QRCode from 'qrcode';
import { buildCaseQrUrl } from './label-url.js';
import { ClinicalSection } from './ClinicalCases';
import { MedicationSection } from './MedicationSection';
import './cases.css';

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
};
// Fallakte aus dem Detail-Endpunkt (serverseitig berechtigt). Finder-
// Daten werden hier bewusst nicht dargestellt, auch wenn die API sie
// Berechtigten liefert.
type CaseDetail = {
  id: number;
  caseNumber: string;
  status: 'aktiv' | 'abgeschlossen';
  closureLabel: string | null;
  closedAt: string | null;
  intakeAt: string;
  intakeReason: string | null;
  weightGrams: number | null;
  condition: string | null;
  notes: string | null;
  stationName: string | null;
  assignment: { membershipId: number; memberName: string | null; placeName: string | null;
    phaseLabel: string } | null;
  isAssignedToMe: boolean;
};
type Tenant = { id: number };

function formatDate(value: string) {
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? '' : date.toLocaleDateString('de-DE');
}

export default function CasesView({ tenant, roles, csrfToken, onCsrfToken,
  linkedCaseId, onTargetOpened, renderHistory }: {
  tenant: Tenant; roles: string[]; csrfToken: string;
  onCsrfToken: (token: string) => void;
  linkedCaseId: number | null; onTargetOpened: () => void;
  renderHistory: (caseId: number, closed: boolean) => ReactNode;
}) {
  const [cases, setCases] = useState<CaseSummary[]>([]);
  const [selectedId, setSelectedId] = useState<number | null>(linkedCaseId);
  const [detail, setDetail] = useState<CaseDetail | null>(null);
  const [qrImage, setQrImage] = useState('');
  const [labelName, setLabelName] = useState('Igel');
  const [labelHints, setLabelHints] = useState('');
  const [copies, setCopies] = useState('1');
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [detailError, setDetailError] = useState('');
  const [detailAttempt, setDetailAttempt] = useState(0);
  const [search, setSearch] = useState('');
  const generation = useRef(0);
  const lastLinkedCaseId = useRef<number | null>(null);

  useEffect(() => {
    if (linkedCaseId === null) { lastLinkedCaseId.current = null; return; }
    if (lastLinkedCaseId.current === linkedCaseId) return;
    lastLinkedCaseId.current = linkedCaseId;
    setSelectedId(linkedCaseId);
    onTargetOpened();
  }, [linkedCaseId, onTargetOpened]);

  useEffect(() => {
    let cancelled = false;
    setLoading(true);
    setError('');
    fetch(`api/case-assignments.php?tenantId=${tenant.id}&limit=200`)
      .then(async response => {
        const data = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(data.error || 'Fälle konnten nicht geladen werden.');
        return data.cases as CaseSummary[];
      })
      .then(rows => { if (!cancelled) setCases(rows); })
      .catch(loadError => {
        if (!cancelled) setError(loadError instanceof Error
          ? loadError.message : 'Fälle konnten nicht geladen werden.');
      })
      .finally(() => { if (!cancelled) setLoading(false); });
    return () => { cancelled = true; };
  }, [tenant.id]);

  useEffect(() => {
    const current = ++generation.current;
    setDetail(null);
    setQrImage('');
    setDetailError('');
    if (selectedId === null) return;
    fetch(`api/case-assignments.php?tenantId=${tenant.id}&caseId=${selectedId}`)
      .then(async response => {
        const data = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error('Fall nicht gefunden oder keine Berechtigung.');
        return data.case as CaseDetail;
      })
      .then(record => {
        if (generation.current === current) setDetail(record);
      })
      .catch(detailError => {
        if (generation.current === current) setDetailError(detailError instanceof Error
          ? detailError.message : 'Fall nicht gefunden oder keine Berechtigung.');
      });
    return () => { generation.current += 1; };
  }, [tenant.id, selectedId, detailAttempt]);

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

  const visibleCases = cases.filter(item =>
    `${item.caseNumber} ${item.stationName} ${item.placeName ?? ''}`
      .toLocaleLowerCase('de-DE').includes(search.trim().toLocaleLowerCase('de-DE')));

  useEffect(() => {
    setLabelName('Igel');
    setLabelHints('');
    setCopies('1');
  }, [tenant.id, selectedId]);

  return <section className="card cases-view cases-print-root">
    <h2>Fallübersicht</h2>
    {error && <p className="error" role="alert">{error}</p>}
    <label>Fälle suchen
      <input type="search" value={search} onChange={event => setSearch(event.target.value)}
        placeholder="Fallnummer, Station oder Platz" /></label>
    {loading ? <p role="status">Fälle werden geladen …</p>
      : cases.length === 0 ? <p>Noch keine Fälle vorhanden.</p>
      : <>
          <ul className="rows cases-list">
            {visibleCases.map(item => <li key={item.id}>
              <div><strong>{item.caseNumber}</strong>
                <span>{item.stationName} · {formatDate(item.intakeAt)}
                  {item.placeName ? ` · ${item.placeName}` : ''}</span></div>
              <button type="button" className="ghost"
                aria-label={`Fall ${item.caseNumber} öffnen`}
                onClick={() => { setError(''); setSelectedId(item.id); }}>
                Fall öffnen</button>
            </li>)}
          </ul>
          {cases.length === 200 && <p className="muted">Es werden höchstens 200 Fälle angezeigt.</p>}
          {visibleCases.length === 0 && <p>Keine passenden Fälle gefunden.</p>}
        </>}
    {selectedId !== null && <section className="cases-label-section" aria-live="polite">
      <h3>Fallakte</h3>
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
        <ClinicalSection key={`${tenant.id}-${detail.id}`} tenantId={tenant.id}
          roles={roles} csrfToken={csrfToken} onCsrfToken={onCsrfToken}
          caseId={detail.id} status={detail.status}
          isAssignedToMe={detail.isAssignedToMe} />
        <MedicationSection key={`${tenant.id}-${detail.id}`} tenantId={tenant.id}
          caseId={detail.id} roles={roles} csrfToken={csrfToken} onCsrfToken={onCsrfToken}
          status={detail.status} isAssignedToMe={detail.isAssignedToMe}
          assignment={detail.assignment} />
        {detail.id === selectedId && renderHistory(detail.id, detail.status === 'abgeschlossen')}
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
        <button type="button" onClick={() => window.print()} disabled={!qrImage}>
          Etiketten drucken</button>
      </>}
    </section>}
  </section>;
}
