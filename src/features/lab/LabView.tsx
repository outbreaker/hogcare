import { useCallback, useEffect, useRef, useState } from 'react';
import QRCode from 'qrcode';
import { buildSampleQrUrl } from './sample-label-url.js';
import './lab.css';
import { formatGermanDateTimeMedium } from '../../date-time';
import { createLabelQr, isLabelSize, LABEL_SIZES, type LabelSize } from '../../label-print.js';

/**
 * Labor/Proben (Issues #19, #30), Strang C.
 * In App.tsx als Labor-Ansicht verdrahtet. Das DTO ist finderfrei;
 * diese Ansicht zeigt keine Finder-/Personendaten und keine
 * Medikamenten-/Dosierungsangaben. Die Fallauswahl kommt aus der
 * aktiven Fallliste (#97): Station sieht alle aktiven Faelle,
 * Paeppler nur aktuell zugewiesene.
 */
export type LabSample = {
  id: number;
  labelCode: string;
  caseId: number;
  caseNumber: string;
  stationId: number;
  sex: string | null;
  ageClass: string | null;
  targetKind: 'station' | 'labor';
  targetLabel: string;
  sampleType: string;
  sampleTypeLabel: string;
  status: 'erstellt' | 'angenommen' | 'befundet' | 'abgelehnt' | 'storniert';
  statusLabel: string;
  collectedAt: string | null;
  createdAt: string | null;
  receivedAt: string | null;
  findingAt: string | null;
  finding: string | null;
  recommendation: string | null;
  rejectedAt: string | null;
  rejectionReason: string | null;
  labVisibleUntil: string | null;
  canReceive: boolean;
  canFinding: boolean;
  canReject: boolean;
  canCancel: boolean;
  visibilityReasons: ('station' | 'labor' | 'eigene_einreichung')[];
};

const VISIBILITY_LABELS: Record<string, string> = {
  station: 'Station (alle Proben des Vereins)',
  labor: 'Labor (ausstehende Probe oder 14-Tage-Lesefenster)',
  eigene_einreichung: 'eigene Einreichung zum zugewiesenen Fall',
};

/** Erklaert Zusatzrollen-Kontext, ohne Finder-Daten oder neue Rechte. */
export function visibilityHint(sample: Pick<LabSample, 'visibilityReasons'>): string {
  const labels = (sample.visibilityReasons ?? [])
    .map(reason => VISIBILITY_LABELS[reason])
    .filter(Boolean);
  return labels.length ? `Sichtbar als: ${labels.join(' · ')}` : '';
}

/** Statusklasse fuer Badge/Kartenakzent; der Statustext bleibt immer sichtbar. */
/** Offen = erstellt/angenommen (noch kein Befund/Ablehnung/Storno). */
export function isOpenLabSample(sample: Pick<LabSample, 'status'>): boolean {
  return sample.status === 'erstellt' || sample.status === 'angenommen';
}

/** Split-Listen (#167): offene Proben zuerst, Rest bleibt erreichbar. */
export function splitLabSamples<T extends Pick<LabSample, 'status'>>(samples: T[]) {
  return {
    open: samples.filter(isOpenLabSample),
    other: samples.filter(sample => !isOpenLabSample(sample)),
  };
}

const ANIMAL_VALUE_LABELS: Record<string, string> = {
  adult: 'Ausgewachsen', juvenile: 'Jungtier', young: 'Jungtier', baby: 'Baby',
  male: 'Männlich', female: 'Weiblich', maennlich: 'Männlich',
  weiblich: 'Weiblich', unbekannt: 'Unbekannt',
};
/** Keine Roh-Codes (adult/male) in der Labor-UI (#167). */
export function labAnimalLabel(value: string | null): string | null {
  if (!value) return value;
  return ANIMAL_VALUE_LABELS[value.trim().toLowerCase()] ?? value;
}

export function labStatusClass(status: string): string {
  return ['erstellt', 'angenommen', 'befundet', 'abgelehnt', 'storniert'].includes(status)
    ? `lab-status-${status}` : 'lab-status-erstellt';
}

// Nur strukturierte Felder, keine Freitexte (PII-Schutz, #167).
export type LabCaseActivity = {
  id: number;
  typeLabel: string;
  occurredAt: string | null;
  phaseLabel: string | null;
  weightGrams: number | null;
  amountValue: string | null;
  amountUnitLabel: string | null;
  excretionLabel: string | null;
};

export type LabCaseFile = {
  caseNumber: string;
  animalName: string | null;
  stationName: string;
  statusLabel: string;
  phaseLabel: string | null;
  intakeAt: string | null;
  intakeWeightGrams: number | null;
  activities: LabCaseActivity[];
  hasMoreActivities: boolean;
  clinical: {
    id: number; typeLabel: string;
    occurredAt: string | null; label: string | null;
  }[];
  hasMoreClinical: boolean;
};

/** Pflegeaktivitaet als deutscher Text, Menge mit Dezimalkomma. */
export function labActivityText(activity: LabCaseActivity): string {
  const parts: string[] = [];
  if (activity.weightGrams !== null) parts.push(`${activity.weightGrams} g`);
  if (activity.amountValue) {
    parts.push(`${activity.amountValue.replace('.', ',')}${activity.amountUnitLabel ? ` ${activity.amountUnitLabel}` : ''}`);
  }
  if (activity.excretionLabel) parts.push(activity.excretionLabel);
  return parts.join(' · ');
}

type CaseOption = {
  id: number;
  caseNumber: string;
  phaseLabel: string | null;
  stationName: string;
  memberName: string | null;
};

type LabResponse = {
  samples: LabSample[];
  hasMore: boolean;
  limit: number;
  nextCursor: string | null;
  targets: { key: string; label: string }[];
  sampleTypes: { key: string; label: string }[];
};

type SampleLabel = {
  id: number;
  labelCode: string;
  caseNumber: string;
  sampleTypeLabel: string;
  collectedAt: string | null;
  receivedAt: string | null;
  stationName: string;
  tenantName: string;
};

function newIdempotencyKey(): string {
  // Wie App.tsx: crypto.randomUUID fehlt in unsicheren Kontexten
  // (z. B. LAN-Test per HTTP); Fallback statt App-Absturz.
  if (typeof crypto !== 'undefined' && 'randomUUID' in crypto) return crypto.randomUUID();
  if (typeof crypto !== 'undefined' && 'getRandomValues' in crypto) {
    const bytes = (crypto as Crypto).getRandomValues(new Uint8Array(16));
    return `key-${Array.from(bytes, (byte: number) => byte.toString(16).padStart(2, '0')).join('')}`;
  }
  return `key-${Date.now()}-${Math.random().toString(36).slice(2)}-${Math.random().toString(36).slice(2)}`;
}

const formatDateTime = (value: string | null) =>
  formatGermanDateTimeMedium(value, value ?? '–');

export function LabView({ tenantId, csrfToken, canManage, canSubmit, linkedSampleId, onTargetOpened, focusSampleId = null, onFocusOpened }: {
  tenantId: number;
  csrfToken: string;
  canManage: boolean;
  canSubmit: boolean;
  linkedSampleId: number | null;
  onTargetOpened: () => void;
  focusSampleId?: number | null;
  onFocusOpened?: () => void;
}) {
  const canCreate = canManage || canSubmit;
  const [data, setData] = useState<LabResponse | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [saving, setSaving] = useState(false);
  const [caseId, setCaseId] = useState('');
  const [cases, setCases] = useState<CaseOption[]>([]);
  const [casesLoading, setCasesLoading] = useState(false);
  const [casesError, setCasesError] = useState('');
  const [caseSearch, setCaseSearch] = useState('');
  const [targetKind, setTargetKind] = useState('labor');
  const [sampleType, setSampleType] = useState('kot');
  const [collectedAt, setCollectedAt] = useState('');
  const [findingFor, setFindingFor] = useState<number | null>(null);
  const [finding, setFinding] = useState('');
  const [recommendation, setRecommendation] = useState('');
  const [rejectFor, setRejectFor] = useState<number | null>(null);
  const [rejectReason, setRejectReason] = useState('');
  const [cancelFor, setCancelFor] = useState<number | null>(null);
  const [labelFor, setLabelFor] = useState<number | null>(null);
  const [label, setLabel] = useState<SampleLabel | null>(null);
  const [labelQr, setLabelQr] = useState('');
  const [labelQrError, setLabelQrError] = useState('');
  const [labelError, setLabelError] = useState('');
  const [labelCopies, setLabelCopies] = useState('1');
  const [labelSize, setLabelSize] = useState<LabelSize>('gross');
  const [labelQrAttempt, setLabelQrAttempt] = useState(0);
  const [selectedSampleId, setSelectedSampleId] = useState<number | null>(null);
  const [caseFile, setCaseFile] = useState<LabCaseFile | null>(null);
  const [caseFileFor, setCaseFileFor] = useState<number | null>(null);
  const [caseFileLoading, setCaseFileLoading] = useState(false);
  const [caseFileError, setCaseFileError] = useState('');
  const detailRef = useRef<HTMLElement | null>(null);
  // Idempotency-Key bleibt ueber einen fehlgeschlagenen Versuch hinweg
  // stabil (Retry = Replay statt Doppel-Probe); erst Erfolg oder eine
  // Aenderung der Anlage-Felder erzeugt einen neuen Key.
  const createKey = useRef(newIdempotencyKey());
  const generationRef = useRef(0);
  // Synchroner Doppel-Submit-Guard: Der saving-State greift erst
  // nach dem Re-Render, ein Doppelklick kaeme sonst doppelt durch
  // und der zweite 409 wuerde die Erfolgsmeldung ueberschreiben.
  const savingTokenRef = useRef(0);
  const saveSeqRef = useRef(0);
  const loadSeqRef = useRef(0);
  const labelSeqRef = useRef(0);
  const caseFileSeqRef = useRef(0);
  const caseFileForRef = useRef<number | null>(null);
  const renewCreateKey = () => { createKey.current = newIdempotencyKey(); };

  async function fetchPage(cursor: string | null): Promise<LabResponse> {
    const params = new URLSearchParams({ tenantId: String(tenantId), limit: '100' });
    // Stabiler Keyset-Cursor statt Offset: Statuswechsel zwischen
    // zwei Requests koennen keine Probe ueberspringen lassen.
    if (cursor) params.set('cursor', cursor);
    const response = await fetch(`api/lab.php?${params.toString()}`);
    const body = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(body.error || 'Proben konnten nicht geladen werden.');
    return body as LabResponse;
  }

  async function load(generation = generationRef.current) {
    // Nur die juengste Ladeanfrage darf den State setzen, sonst
    // koennte ein spaetes Nachladen einen frischen Reload (z. B.
    // nach einer Aktion) mit aelteren Seiten ueberschreiben.
    const seq = ++loadSeqRef.current;
    setLoading(true);
    setError('');
    try {
      const page = await fetchPage(null);
      if (generation !== generationRef.current || seq !== loadSeqRef.current) return;
      setData(page);
    } catch (loadError) {
      if (generation !== generationRef.current || seq !== loadSeqRef.current) return;
      // Fail-closed: keine veralteten Befunde stehen lassen, wenn
      // die aktuelle Sichtbarkeit nicht bestaetigt werden kann.
      setData(null);
      setError(loadError instanceof Error ? loadError.message : 'Proben konnten nicht geladen werden.');
    } finally {
      if (generation === generationRef.current && seq === loadSeqRef.current) setLoading(false);
    }
  }

  async function loadMore() {
    if (!data?.hasMore || loading || saving) return;
    const generation = generationRef.current;
    const seq = ++loadSeqRef.current;
    // Nicht an die alte Liste anhaengen: Eine Probe kann seit dem
    // ersten Laden unsichtbar geworden sein (14-Tage-Fenster abgelaufen,
    // Uebergabe/Entfernung). Deshalb ab der ersten Seite frisch laden
    // und die Liste vollstaendig ersetzen, bis mindestens eine Seite
    // mehr als bisher vorliegt oder keine weitere Seite existiert.
    const target = data.samples.length + data.limit;
    setLoading(true);
    setError('');
    try {
      const fresh = new Map<number, LabSample>();
      const seenCursors = new Set<string>();
      let cursor: string | null = null;
      let page: LabResponse;
      do {
        page = await fetchPage(cursor);
        if (generation !== generationRef.current || seq !== loadSeqRef.current) return;
        for (const sample of page.samples) fresh.set(sample.id, sample);
        cursor = page.nextCursor;
        if (cursor) {
          if (seenCursors.has(cursor)) throw new Error('Proben konnten nicht geladen werden.');
          seenCursors.add(cursor);
        }
      } while (cursor && fresh.size < target);
      const samples = [...fresh.values()];
      setData({ ...page, samples, hasMore: cursor !== null, nextCursor: cursor });
      // Offene Formulare zu inzwischen unsichtbaren Proben schliessen.
      if (findingFor !== null && !fresh.has(findingFor)) { setFindingFor(null); setFinding(''); setRecommendation(''); }
      if (rejectFor !== null && !fresh.has(rejectFor)) { setRejectFor(null); setRejectReason(''); }
      if (cancelFor !== null && !fresh.has(cancelFor)) setCancelFor(null);
    } catch (loadError) {
      if (generation !== generationRef.current || seq !== loadSeqRef.current) return;
      setData(null);
      setFindingFor(null); setRejectFor(null); setCancelFor(null);
      setError(loadError instanceof Error ? loadError.message : 'Proben konnten nicht geladen werden.');
    } finally {
      if (generation === generationRef.current && seq === loadSeqRef.current) setLoading(false);
    }
  }

  async function loadCases(generation: number, search = '') {
    if (!canCreate) return;
    setCasesLoading(true);
    setCasesError('');
    try {
      const params = new URLSearchParams({
        tenantId: String(tenantId), status: 'aktiv', limit: '200',
      });
      // Submit-only darf nur eigene Fälle sehen, auch wenn eine
      // Zusatzrolle (z. B. Tierarzt) cases.view_all verleiht.
      if (!canManage) params.set('assignment', 'mine');
      if (search.trim()) params.set('search', search.trim());
      const response = await fetch(`api/case-assignments.php?${params.toString()}`);
      const body = await response.json().catch(() => ({}));
      if (generation !== generationRef.current) return;
      if (!response.ok) throw new Error(body.error || 'Fälle konnten nicht geladen werden.');
      setCases(Array.isArray(body.cases) ? body.cases as CaseOption[] : []);
    } catch (loadError) {
      if (generation !== generationRef.current) return;
      setCases([]);
      setCasesError(loadError instanceof Error ? loadError.message : 'Fälle konnten nicht geladen werden.');
    } finally {
      if (generation === generationRef.current) setCasesLoading(false);
    }
  }

  async function showLabel(sampleId: number) {
    const seq = ++labelSeqRef.current;
    setLabelFor(sampleId);
    setLabel(null);
    setLabelQr('');
    setLabelQrError('');
    setLabelError('');
    setLabelCopies('1');
    setLabelSize('gross');
    try {
      const params = new URLSearchParams({
        tenantId: String(tenantId), sampleId: String(sampleId), label: '1',
      });
      const response = await fetch(`api/lab.php?${params.toString()}`);
      const body = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(body.error || 'Probe nicht gefunden oder keine Berechtigung.');
      if (seq === labelSeqRef.current) setLabel(body.sample as SampleLabel);
    } catch (requestError) {
      if (seq === labelSeqRef.current) {
        setLabelError(requestError instanceof Error
          ? requestError.message : 'Etikett konnte nicht geladen werden.');
      }
    }
  }

  const loadCaseFile = useCallback(async (sampleId: number) => {
    const seq = ++caseFileSeqRef.current;
    const generation = generationRef.current;
    // Nur bei Probenwechsel leeren (fail-closed); Reload derselben
    // Probe laesst die Akte stehen statt zu flackern.
    if (caseFileForRef.current !== sampleId) {
      caseFileForRef.current = sampleId;
      setCaseFileFor(sampleId);
      setCaseFile(null);
    }
    setCaseFileError('');
    setCaseFileLoading(true);
    try {
      const params = new URLSearchParams({
        tenantId: String(tenantId), sampleId: String(sampleId), caseFile: '1',
      });
      const response = await fetch(`api/lab.php?${params.toString()}`);
      const body = await response.json().catch(() => ({}));
      if (seq !== caseFileSeqRef.current || generation !== generationRef.current) return;
      if (!response.ok) throw new Error(body.error || 'Fallakte konnte nicht geladen werden.');
      setCaseFile(body.caseFile as LabCaseFile);
    } catch (requestError) {
      if (seq !== caseFileSeqRef.current || generation !== generationRef.current) return;
      // Fail-closed: keine Akte einer anderen Probe stehen lassen.
      setCaseFile(null);
      setCaseFileError(requestError instanceof Error
        ? requestError.message : 'Fallakte konnte nicht geladen werden.');
    } finally {
      if (seq === caseFileSeqRef.current && generation === generationRef.current) {
        setCaseFileLoading(false);
      }
    }
  }, [tenantId]);

  useEffect(() => {
    let cancelled = false;
    setLabelQr('');
    setLabelQrError('');
    if (!label) return () => { cancelled = true; };
    // Mit Zeitlimit und Retry (#164): kein endloses „wird erstellt“.
    createLabelQr(() => {
      const labelQrUrl = buildSampleQrUrl(label.id, tenantId, window.location.href);
      return QRCode.toDataURL(labelQrUrl,
        { errorCorrectionLevel: 'M', margin: 1, width: 240 });
    })
      .then(image => { if (!cancelled) setLabelQr(image); })
      .catch(() => {
        if (!cancelled) setLabelQrError('Der QR-Code konnte nicht erstellt werden.');
      });
    return () => { cancelled = true; };
  }, [label, tenantId, labelQrAttempt]);

  useEffect(() => {
    const generation = ++generationRef.current;
    setData(null);
    setCases([]); setCaseId(''); setCaseSearch('');
    setTargetKind(canManage ? 'labor' : 'station');
    setFindingFor(null); setRejectFor(null); setCancelFor(null); setSelectedSampleId(null);
    caseFileSeqRef.current += 1; caseFileForRef.current = null;
    setCaseFile(null); setCaseFileFor(null); setCaseFileLoading(false); setCaseFileError('');
    labelSeqRef.current += 1;
    setLabelFor(null); setLabel(null); setLabelQr(''); setLabelQrError(''); setLabelError('');
    setFinding(''); setRecommendation(''); setRejectReason('');
    setError(''); setNotice(''); setSaving(false);
    savingTokenRef.current = 0;
    renewCreateKey();
    void load(generation);
    void loadCases(generation);
    return () => {
      generationRef.current += 1;
      labelSeqRef.current += 1;
      caseFileSeqRef.current += 1;
    };
  }, [tenantId, canManage, canSubmit]);

  // Fall-oeffnen-Suche (#179): Probe in der Liste fokussieren statt
  // Etikett-Vorschau; bei Bedarf weitere Seiten nachladen.
  useEffect(() => {
    if (focusSampleId === null || !data) return;
    if (data.samples.some(sample => sample.id === focusSampleId)) {
      setSelectedSampleId(focusSampleId);
      requestAnimationFrame(() => detailRef.current?.scrollIntoView({ block: 'start' }));
      onFocusOpened?.();
    } else if (data.hasMore && !loading) {
      void loadMore();
    } else if (!data.hasMore) {
      onFocusOpened?.();
    }
    // loadMore liest aktuellen data-State; Effekt laeuft je Seite erneut.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [focusSampleId, data, loading]);

  useEffect(() => {
    if (linkedSampleId === null) return;
    void showLabel(linkedSampleId);
    onTargetOpened();
  }, [linkedSampleId, onTargetOpened]);

  async function post(payload: Record<string, unknown>, success: string): Promise<Record<string, any> | null> {
    if (savingTokenRef.current !== 0) return null;
    const saveToken = ++saveSeqRef.current;
    savingTokenRef.current = saveToken;
    const generation = generationRef.current;
    setSaving(true);
    setError('');
    setNotice('');
    try {
      const response = await fetch('api/lab.php', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-HogCare-Request': '1',
          'X-CSRF-Token': csrfToken,
        },
        body: JSON.stringify({ tenantId, ...payload }),
      });
      const body = await response.json().catch(() => ({}));
      if (generation !== generationRef.current) return null;
      if (!response.ok) throw new Error(body.error || 'Die Änderung konnte nicht gespeichert werden.');
      setNotice(success);
      setFindingFor(null);
      setRejectFor(null);
      setCancelFor(null);
      setFinding('');
      setRecommendation('');
      setRejectReason('');
      await load(generation);
      return generation === generationRef.current ? body : null;
    } catch (postError) {
if (generation !== generationRef.current) return null;
      setError(postError instanceof Error ? postError.message : 'Die Änderung konnte nicht gespeichert werden.');
      return null;
    } finally {
      // Nur den eigenen Token loesen: Nach Tenantwechsel darf ein
      // spaetes finally keinen neuen Speichervorgang freigeben.
      if (savingTokenRef.current === saveToken) savingTokenRef.current = 0;
      if (generation === generationRef.current) setSaving(false);
    }
  }

  async function create(event: React.FormEvent) {
    event.preventDefault();
    const result = await post({
      action: 'create',
      caseId: Number(caseId),
      targetKind,
      sampleType,
      collectedAt: collectedAt || null,
      idempotencyKey: createKey.current,
    }, 'Probe angelegt.');
    if (result) {
      const labelCode = result.sample?.labelCode;
      if (typeof labelCode === 'string' && labelCode) {
        setNotice(`Probe ${labelCode} angelegt. Bitte mit dieser Beschriftung versehen.`);
      }
      renewCreateKey();
      setCaseId('');
      setCollectedAt('');
    }
  }

  const { open: openSamples, other: otherSamples } = splitLabSamples(data?.samples ?? []);
  const selectedSample = (data?.samples ?? []).find(sample => sample.id === selectedSampleId)
    ?? openSamples[0] ?? otherSamples[0] ?? null;
  const selectedSampleIdForFile = selectedSample?.id ?? null;
  // data in den Dependencies: Nach Speichern/Listen-Reload wird die
  // Akte derselben Probe frisch geladen statt veraltet stehen zu
  // bleiben (loadCaseFile setzt data nicht, also kein Loop).
  useEffect(() => {
    if (selectedSampleIdForFile === null) return;
    void loadCaseFile(selectedSampleIdForFile);
  }, [selectedSampleIdForFile, data, loadCaseFile]);
  // Verschwindet die gewaehlte Probe aus der Liste, Auswahl auf den
  // Fallback synchronisieren statt spaeter ungefragt zurueckzuspringen.
  useEffect(() => {
    if (!data || selectedSampleId === null) return;
    if (!data.samples.some(sample => sample.id === selectedSampleId)) {
      setSelectedSampleId(null);
    }
  }, [data, selectedSampleId]);

  const selectSample = (sampleId: number) => {
    setSelectedSampleId(sampleId);
    // Mobil gestapelt: Auswahl fuehrt zur Akte darunter; Desktop bleibt stehen.
    if (typeof window !== 'undefined' && window.innerWidth < 900) {
      requestAnimationFrame(() => detailRef.current?.scrollIntoView({ block: 'start' }));
    }
  };
  const sampleListButton = (sample: LabSample) => (
    <button type="button" key={sample.id}
      className={`lab-sample-item ${labStatusClass(sample.status)}${selectedSample?.id === sample.id ? ' lab-sample-item--selected' : ''}`}
      aria-pressed={selectedSample?.id === sample.id}
      aria-label={`Probe ${sample.labelCode}, Fall ${sample.caseNumber}, Status ${sample.statusLabel} auswählen`}
      onClick={() => selectSample(sample.id)}>
      <span className="lab-sample-item-main">
        <strong>{sample.labelCode}</strong>
        <span>{sample.caseNumber} · {sample.sampleTypeLabel}</span>
      </span>
      <span className={`badge lab-status-badge ${labStatusClass(sample.status)}`}>
        <span className="lab-status-dot" aria-hidden="true" />{sample.statusLabel}
      </span>
    </button>
  );

  if (loading && !data) return <section className="card"><p>Proben werden geladen …</p></section>;

  return (
    <section className="lab-view lab-print-root">
      <h2>Labor und Proben</h2>
      <p className="muted">
        Ausstehende Proben mit Ziel Station oder Labor. Nach einem Befund bleibt die Probe
        für das Labor noch 14 Tage lesbar.
      </p>
      {error && <p className="error" role="alert">{error}</p>}
      {notice && <p className="ok" role="status">{notice}</p>}

      {canCreate && (
        <form className="card lab-create-form" onSubmit={create}>
          <h3>Probe anlegen</h3>
          <fieldset className="lab-form-group">
            <legend>Fall auswählen</legend>
            <div className="lab-case-search">
          <label>
            Fall suchen (Fallnummer, Person oder Platz)
            <input value={caseSearch} placeholder="Suche eingeben und „Fälle suchen“ wählen"
              onChange={event => setCaseSearch(event.target.value)} />
          </label>
          <button type="button" className="ghost" disabled={casesLoading}
            onClick={() => { setCaseId(''); renewCreateKey(); void loadCases(generationRef.current, caseSearch); }}>
            Fälle suchen
          </button>
            </div>
          <label>
            Fall
            <select required value={caseId} disabled={casesLoading || cases.length === 0}
              onChange={event => { setCaseId(event.target.value); renewCreateKey(); }}>
              <option value="">
                {casesLoading ? 'Fälle werden geladen …'
                  : cases.length === 0 ? 'Kein aktiver Fall verfügbar' : 'Bitte Fall auswählen'}
              </option>
              {cases.map(caseOption => (
                <option key={caseOption.id} value={caseOption.id}>
                  {caseOption.caseNumber}
                  {caseOption.phaseLabel ? ` · ${caseOption.phaseLabel}` : ''}
                  {caseOption.memberName ? ` · ${caseOption.memberName}` : ''}
                  {` · ${caseOption.stationName}`}
                </option>
              ))}
            </select>
          </label>
          {casesError && <p className="error" role="alert">{casesError}</p>}
          {cases.length === 200 && (
            <p className="muted">Nur die 200 neuesten Treffer werden angezeigt. Bitte die Suche eingrenzen.</p>
          )}
          {!casesLoading && !casesError && cases.length === 0 && (
            <p className="muted">
              {canManage
                ? 'Es gibt derzeit keinen aktiven Fall für eine Probe.'
                : 'Ihnen ist derzeit kein aktiver Fall zugewiesen.'}
            </p>
          )}
          </fieldset>
          <fieldset className="lab-form-group">
            <legend>Probendaten</legend>
            <div className="lab-sample-fields">
          <label>
            Ziel
            <select value={targetKind} disabled={!canManage}
              onChange={event => { setTargetKind(event.target.value); renewCreateKey(); }}>
              {(data?.targets ?? []).filter(target => canManage || target.key === 'station').map(target => (
                <option key={target.key} value={target.key}>{target.label}</option>
              ))}
            </select>
          </label>
          <label>
            Probenart
            <select value={sampleType} onChange={event => { setSampleType(event.target.value); renewCreateKey(); }}>
              {(data?.sampleTypes ?? []).map(type => (
                <option key={type.key} value={type.key}>{type.label}</option>
              ))}
            </select>
          </label>
          <label>
            Entnommen am (optional)
            <input type="datetime-local" lang="de-DE" title="Format TT.MM.JJJJ und HH:MM" value={collectedAt}
              onChange={event => { setCollectedAt(event.target.value); renewCreateKey(); }} />
          </label>
            </div>
          </fieldset>
          <div className="lab-form-actions">
            <button type="submit" disabled={saving || casesLoading || !caseId}>Probe anlegen</button>
          </div>
        </form>
      )}

      <div className="lab-split">
        <nav className="card lab-sample-list" aria-label="Probenauswahl">
          <h3>Offene Proben ({openSamples.length})</h3>
          {openSamples.length === 0
            ? <p className="muted">Keine offenen Proben.</p>
            : <div className="lab-sample-items">{openSamples.map(sampleListButton)}</div>}
          {otherSamples.length > 0 && <>
            <h3>Weitere sichtbare Proben ({otherSamples.length})</h3>
            <div className="lab-sample-items">{otherSamples.map(sampleListButton)}</div>
          </>}
          {(data?.samples.length ?? 0) === 0 && <p className="muted">Keine Proben sichtbar.</p>}
        </nav>
        <div className="lab-split-detail">
        {selectedSample && (() => { const sample = selectedSample; return (
          <article ref={detailRef} id={`lab-sample-${sample.id}`} className={`card lab-sample-card ${labStatusClass(sample.status)}`} key={sample.id} aria-label={`Akte und Befund zur Probe ${sample.labelCode}`}>
            <div className="lab-sample-head">
              <div>
                <p className="eyebrow">{sample.caseNumber}</p>
                <h3>{sample.labelCode}</h3>
              </div>
              <span className={`badge lab-status-badge ${labStatusClass(sample.status)}`}>
                <span className="lab-status-dot" aria-hidden="true" />
                Status: {sample.statusLabel}
              </span>
            </div>
            <p className="badges">
              <span className="badge">{sample.sampleTypeLabel}</span>
              <span className="badge">Ziel: {sample.targetLabel}</span>
            </p>
            <dl className="lab-sample-meta">
              <div><dt>Entnommen</dt><dd>{formatDateTime(sample.collectedAt)}</dd></div>
              <div><dt>Angenommen</dt><dd>{formatDateTime(sample.receivedAt)}</dd></div>
              {sample.sex && <div><dt>Geschlecht</dt><dd>{labAnimalLabel(sample.sex)}</dd></div>}
              {sample.ageClass && <div><dt>Alter</dt><dd>{labAnimalLabel(sample.ageClass)}</dd></div>}
            </dl>
            <h4>Fallakte</h4>
            {caseFileFor !== sample.id || caseFileLoading
              ? <p className="muted" role="status">Fallakte wird geladen …</p>
              : caseFileError
                ? <div>
                    <p className="error" role="alert">{caseFileError}</p>
                    <button type="button" className="ghost"
                      onClick={() => void loadCaseFile(sample.id)}>
                      Fallakte erneut laden
                    </button>
                  </div>
                : caseFile && <>
                    <dl className="lab-sample-meta">
                      {caseFile.animalName && <div><dt>Tiername</dt><dd>{caseFile.animalName}</dd></div>}
                      <div><dt>Station</dt><dd>{caseFile.stationName}</dd></div>
                      <div><dt>Fallstatus</dt><dd>{caseFile.statusLabel}</dd></div>
                      {caseFile.phaseLabel && <div><dt>Phase</dt><dd>{caseFile.phaseLabel}</dd></div>}
                      <div><dt>Aufnahme</dt><dd>{formatDateTime(caseFile.intakeAt)}</dd></div>
                      {caseFile.intakeWeightGrams !== null
                        && <div><dt>Aufnahmegewicht</dt><dd>{caseFile.intakeWeightGrams} g</dd></div>}
                    </dl>
                    <h5>Pflegeaktivitäten</h5>
                    <p className="muted">Freitext-Notizen werden aus Datenschutzgründen nicht angezeigt.</p>
                    {caseFile.activities.length === 0
                      ? <p className="muted">Keine Pflegeaktivitäten dokumentiert.</p>
                      : <ol className="lab-activities">
                          {caseFile.activities.map(activity => (
                            <li key={activity.id}>
                              <strong>{activity.typeLabel}</strong>
                              {' · '}{formatDateTime(activity.occurredAt)}
                              {activity.phaseLabel ? ` · ${activity.phaseLabel}` : ''}
                              {labActivityText(activity) && <span style={{ whiteSpace: 'pre-wrap' }}>
                                <br />{labActivityText(activity)}</span>}
                            </li>
                          ))}
                        </ol>}
                    {caseFile.hasMoreActivities
                      && <p className="muted">Nur die 50 neuesten Pflegeaktivitäten werden gezeigt.</p>}
                    {caseFile.clinical.length > 0 && <>
                      <h5>Diagnosen und Befunde</h5>
                      <ol className="lab-activities">
                        {caseFile.clinical.map(entry => (
                          <li key={entry.id}>
                            <strong>{entry.typeLabel}</strong>
                            {' · '}{formatDateTime(entry.occurredAt)}
                            {entry.label && <span><br />{entry.label}</span>}
                          </li>
                        ))}
                      </ol>
                      {caseFile.hasMoreClinical
                        && <p className="muted">Nur die 50 neuesten Diagnosen und Befunde werden gezeigt.</p>}
                    </>}
                  </>}
            <h4>Laborverlauf</h4>
            <ol className="lab-timeline">
              <li>Probe erstellt: {formatDateTime(sample.createdAt)}</li>
              {sample.collectedAt && <li>Entnommen: {formatDateTime(sample.collectedAt)}</li>}
              {sample.receivedAt && <li>Angenommen: {formatDateTime(sample.receivedAt)}</li>}
              {sample.findingAt && <li>Befundet: {formatDateTime(sample.findingAt)}</li>}
              {sample.rejectedAt && <li>Abgelehnt: {formatDateTime(sample.rejectedAt)}</li>}
            </ol>
            {sample.finding && (
              <p className="lab-result" style={{ whiteSpace: 'pre-wrap' }}><strong>Befund</strong> ({formatDateTime(sample.findingAt)}): {sample.finding}</p>
            )}
            {sample.recommendation && <p className="lab-result" style={{ whiteSpace: 'pre-wrap' }}><strong>Empfehlung:</strong> {sample.recommendation}</p>}
            {sample.rejectionReason && (
              <p className="lab-result lab-result-rejected" style={{ whiteSpace: 'pre-wrap' }}><strong>Abgelehnt</strong> ({formatDateTime(sample.rejectedAt)}): {sample.rejectionReason}</p>
            )}
            {sample.labVisibleUntil && (
              <p className="muted">Für das Labor lesbar bis {formatDateTime(sample.labVisibleUntil)}.</p>
            )}
            {visibilityHint(sample) && <p className="muted lab-visibility">{visibilityHint(sample)}</p>}

            <div className="place-actions lab-sample-actions">
              {sample.canReceive && (
                <button type="button" disabled={saving}
                  onClick={() => void post({ action: 'receive', sampleId: sample.id }, 'Probe angenommen.')}>
                  Annahme bestätigen
                </button>
              )}
              {sample.canFinding && (
                <button type="button" className="ghost" disabled={saving}
                  onClick={() => { setFindingFor(sample.id); setRejectFor(null); setFinding(''); setRecommendation(''); }}>
                  Befund eintragen
                </button>
              )}
              {sample.canReject && (
                <button type="button" className="ghost" disabled={saving}
                  onClick={() => { setRejectFor(sample.id); setFindingFor(null); setRejectReason(''); }}>
                  Probe ablehnen
                </button>
              )}
              {sample.canCancel && cancelFor !== sample.id && (
                <button type="button" className="ghost" disabled={saving}
                  onClick={() => setCancelFor(sample.id)}>
                  Stornieren
                </button>
              )}
              {!['abgelehnt', 'storniert'].includes(sample.status) && (
                <button type="button" className="ghost" onClick={() => void showLabel(sample.id)}>
                  Etikett drucken
                </button>
              )}
            </div>

            {cancelFor === sample.id && (
              <div className="confirm-actions">
                <p>Probe {sample.labelCode} wirklich stornieren?</p>
                <button type="button" disabled={saving}
                  onClick={() => void post({ action: 'cancel', sampleId: sample.id }, 'Probe storniert.')}>
                  Ja, stornieren
                </button>
                <button type="button" className="ghost" onClick={() => setCancelFor(null)}>Abbrechen</button>
              </div>
            )}

            {findingFor === sample.id && (
              <form className="form-grid lab-inline-form" onSubmit={event => {
                event.preventDefault();
                void post({ action: 'finding', sampleId: sample.id, finding, recommendation },
                  'Befund gespeichert.');
              }}>
                <label>
                  Befund
                  <textarea required maxLength={4000} value={finding}
                    onChange={event => setFinding(event.target.value)} />
                </label>
                <label>
                  Empfehlung (optional, ohne Medikamenten- oder Dosierungsangaben)
                  <textarea maxLength={2000} value={recommendation}
                    onChange={event => setRecommendation(event.target.value)} />
                </label>
                <button type="submit" disabled={saving}>Befund speichern</button>
              </form>
            )}

            {rejectFor === sample.id && (
              <form className="form-grid lab-inline-form" onSubmit={event => {
                event.preventDefault();
                void post({ action: 'reject', sampleId: sample.id, reason: rejectReason },
                  'Probe abgelehnt. Die Station sieht den Grund.');
              }}>
                <label>
                  Ablehnungsgrund (z. B. Probe ungenügend oder ausgelaufen)
                  <textarea required maxLength={1000} value={rejectReason}
                    onChange={event => setRejectReason(event.target.value)} />
                </label>
                <button type="submit" disabled={saving}>Ablehnung speichern</button>
              </form>
            )}
          </article>
        ); })()}
        {!selectedSample && <div className="card empty"><p>Keine Probe ausgewählt.</p></div>}
        </div>
      </div>
      {data?.hasMore && (
        <p>
          <button type="button" className="ghost" disabled={loading || saving}
            onClick={() => void loadMore()}>
            Weitere Proben laden
          </button>{' '}
          <span className="muted">
            Es gibt weitere (ältere) Proben; offene Proben stehen immer oben.
          </span>
        </p>
      )}
      {labelFor !== null && (
        <section className="lab-label-section" aria-live="polite">
          <div className="lab-label-heading">
            <h2>Probenetikett – Druckvorschau</h2>
            <button type="button" className="ghost"
              onClick={() => {
                labelSeqRef.current += 1;
                setLabelFor(null); setLabel(null); setLabelQrError('');
              }}>
              Vorschau schließen
            </button>
          </div>
          <p className="muted">
            Das Etikett enthält nur Proben- und Fallangaben. Der QR-Code verweist auf die Probe;
            Finder-, Kontakt- und Befunddaten werden nicht eingebettet. Die Größe wirkt auf Vorschau und Druck; ein Drucker wird nicht erkannt.
          </p>
          {labelError && <p className="error" role="alert">{labelError}</p>}
          {!label && !labelError && <p role="status">Etikett wird berechtigt geladen …</p>}
          {label && <>
            <div className="lab-label-fields">
              <label className="lab-label-count">Etikettengröße
                <select value={labelSize} onChange={event => {
                  if (isLabelSize(event.target.value)) setLabelSize(event.target.value);
                }}>
                  {LABEL_SIZES.map(size =>
                    <option key={size.key} value={size.key}>{size.label}</option>)}
                </select>
              </label>
              <label className="lab-label-count">Anzahl Etiketten
                <select value={labelCopies} onChange={event => setLabelCopies(event.target.value)}>
                  {Array.from({ length: 8 }, (_, index) => String(index + 1))
                    .map(count => <option key={count} value={count}>{count}</option>)}
                </select>
              </label>
            </div>
            <div className={`lab-label-preview lab-label-preview--${labelSize}`}
              aria-label="Druckvorschau Probenetikett">
              {Array.from({ length: Number(labelCopies) }, (_, index) => (
                <article className="lab-print-label" key={index}>
                  <div className="lab-print-details">
                    <strong>{label.labelCode}</strong>
                    <span>{label.caseNumber}</span>
                    <span>{label.sampleTypeLabel}</span>
                    <span>Station: {label.stationName}</span>
                    <span>{label.tenantName}</span>
                    {label.collectedAt && <span>Entnommen: {formatDateTime(label.collectedAt)}</span>}
                    {label.receivedAt && <span>Angenommen: {formatDateTime(label.receivedAt)}</span>}
                  </div>
                  {labelQr
                    ? <img className="lab-label-qr" src={labelQr} alt="QR-Code als Probenreferenz" />
                    : <span className="lab-label-qr-placeholder" role={labelQrError ? 'alert' : 'status'}>
                      {labelQrError || 'QR-Code wird erstellt …'}
                    </span>}
                </article>
              ))}
            </div>
            <div className="lab-label-actions">
              {labelQrError && <button type="button" className="ghost"
                onClick={() => setLabelQrAttempt(attempt => attempt + 1)}>
                QR-Code erneut erstellen</button>}
              <button type="button" disabled={!labelQr}
                onClick={() => window.print()}>Drucken</button>
              {!labelQr && <span className="muted" role="status">
                {labelQrError ? 'Druck erst nach erfolgreicher QR-Erstellung.'
                  : 'Druck wird nach der QR-Erstellung freigegeben.'}</span>}
            </div>
          </>}
        </section>
      )}
    </section>
  );
}
