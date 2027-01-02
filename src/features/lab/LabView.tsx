import { useCallback, useEffect, useRef, useState } from 'react';
import QRCode from 'qrcode';
import { buildSampleQrUrl } from './sample-label-url.js';
import './lab.css';
import { formatGermanDateTimeMedium } from '../../date-time';
import { createLabelQr, isLabelSize, LABEL_SIZES, type LabelSize } from '../../label-print.js';
import FormSheet from '../../FormSheet';
import IconButton, { type ButtonDisplayMode } from '../../IconButton';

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

// Abbrechen laeuft ueber den Schliessen-Button des FormSheets,
// damit Dirty-Rueckfrage und Busy-Sperre greifen (Scheibe 3/4).
function SheetCancel({ mode, disabled }: { mode?: ButtonDisplayMode; disabled?: boolean }) {
  return <IconButton icon="close" label="Abbrechen" mode={mode} disabled={disabled}
    className="ghost form-sheet-cancel-action"
    onClick={event => {
      event.currentTarget.closest('.form-sheet')
        ?.querySelector<HTMLButtonElement>('.form-sheet-close')?.click();
    }} />;
}

export function LabView({ tenantId, csrfToken, canManage, canSubmit, linkedSampleId, onTargetOpened, focusSampleId = null, onFocusOpened, buttonDisplayMode }: {
  tenantId: number;
  csrfToken: string;
  canManage: boolean;
  canSubmit: boolean;
  linkedSampleId: number | null;
  onTargetOpened: () => void;
  focusSampleId?: number | null;
  onFocusOpened?: () => void;
  buttonDisplayMode?: ButtonDisplayMode;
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
  const [createOpen, setCreateOpen] = useState(false);
  const [infoOpen, setInfoOpen] = useState(false);
  const [createSnapshot, setCreateSnapshot] = useState('');
  const [formError, setFormError] = useState('');
  const [receiveFor, setReceiveFor] = useState<LabSample | null>(null);
  const [findingFor, setFindingFor] = useState<LabSample | null>(null);
  const [finding, setFinding] = useState('');
  const [recommendation, setRecommendation] = useState('');
  const [rejectFor, setRejectFor] = useState<LabSample | null>(null);
  const [rejectReason, setRejectReason] = useState('');
  const [cancelFor, setCancelFor] = useState<LabSample | null>(null);
  const [labelFor, setLabelFor] = useState<number | null>(null);
  const [label, setLabel] = useState<SampleLabel | null>(null);
  const [labelQr, setLabelQr] = useState('');
  const [labelQrError, setLabelQrError] = useState('');
  const [labelError, setLabelError] = useState('');
  const [labelCopies, setLabelCopies] = useState('1');
  const [labelSize, setLabelSize] = useState<LabelSize>('gross');
  const [labelQrAttempt, setLabelQrAttempt] = useState(0);
  const [labelSnapshot, setLabelSnapshot] = useState('');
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
  const casesSeqRef = useRef(0);
  const labelSeqRef = useRef(0);
  const caseFileSeqRef = useRef(0);
  const caseFileForRef = useRef<number | null>(null);
  const samplesCountRef = useRef(0);
  const renewCreateKey = () => { createKey.current = newIdempotencyKey(); };
  // Fall-Suche gehoert nur zum offenen Anlage-Sheet: Schliessen/Oeffnen
  // verwirft Fehler, Treffer und Suchtext, eine noch laufende alte Suche
  // darf den frischen Zustand nicht wieder ueberschreiben.
  const resetCaseSearch = () => {
    casesSeqRef.current += 1;
    setCases([]); setCasesError(''); setCasesLoading(false); setCaseSearch('');
  };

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
      // Vorher geladene Tiefe (Weitere Proben laden) wiederherstellen,
      // damit Auswahl/Scroll nach einer Aktion nicht auf Seite 1 springen.
      const target = samplesCountRef.current;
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
      if (findingFor !== null && !fresh.has(findingFor.id)) { setFindingFor(null); setFinding(''); setRecommendation(''); }
      if (rejectFor !== null && !fresh.has(rejectFor.id)) { setRejectFor(null); setRejectReason(''); }
      if (cancelFor !== null && !fresh.has(cancelFor.id)) setCancelFor(null);
      if (receiveFor !== null && !fresh.has(receiveFor.id)) setReceiveFor(null);
    } catch (loadError) {
      if (generation !== generationRef.current || seq !== loadSeqRef.current) return;
      setData(null);
      setFindingFor(null); setRejectFor(null); setCancelFor(null); setReceiveFor(null);
      setError(loadError instanceof Error ? loadError.message : 'Proben konnten nicht geladen werden.');
    } finally {
      if (generation === generationRef.current && seq === loadSeqRef.current) setLoading(false);
    }
  }

  async function loadCases(generation: number, search = '') {
    if (!canCreate) return;
    const seq = ++casesSeqRef.current;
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
      if (generation !== generationRef.current || seq !== casesSeqRef.current) return;
      if (!response.ok) throw new Error(body.error || 'Fälle konnten nicht geladen werden.');
      setCases(Array.isArray(body.cases) ? body.cases as CaseOption[] : []);
    } catch (loadError) {
      if (generation !== generationRef.current || seq !== casesSeqRef.current) return;
      setCases([]);
      setCasesError(loadError instanceof Error ? loadError.message : 'Fälle konnten nicht geladen werden.');
    } finally {
      if (generation === generationRef.current && seq === casesSeqRef.current) setCasesLoading(false);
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
    setLabelSnapshot(JSON.stringify(['gross', '1']));
    setFormError('');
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
    casesSeqRef.current += 1;
    setCases([]); setCasesError(''); setCasesLoading(false); setCaseId(''); setCaseSearch('');
    setTargetKind(canManage ? 'labor' : 'station');
    setFindingFor(null); setRejectFor(null); setCancelFor(null); setReceiveFor(null); setSelectedSampleId(null);
    setCreateOpen(false); setCreateSnapshot(''); setFormError(''); setLabelSnapshot('');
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
    // Kein zweites Sheet über einem offenen Formular stapeln
    // (zwei History-Einträge/Fokus-Fallen); Entwurf bleibt Vorrang.
    if (!createOpen && !receiveFor && !findingFor && !rejectFor && !cancelFor
      && labelFor === null) {
      void showLabel(linkedSampleId);
    }
    onTargetOpened();
    // Nur auf den Deep-Link reagieren, nicht auf Sheet-Wechsel.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [linkedSampleId, onTargetOpened]);

  async function post(payload: Record<string, unknown>, success: string, inForm = false): Promise<Record<string, any> | null> {
    if (savingTokenRef.current !== 0) return null;
    const saveToken = ++saveSeqRef.current;
    savingTokenRef.current = saveToken;
    const generation = generationRef.current;
    setSaving(true);
    setError('');
    setFormError('');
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
      if (!response.ok) {
        const failure = new Error(body.error || 'Die Änderung konnte nicht gespeichert werden.') as Error & { status?: number };
        failure.status = response.status;
        throw failure;
      }
      setNotice(success);
      setFindingFor(null);
      setRejectFor(null);
      setCancelFor(null);
      setReceiveFor(null);
      setFinding('');
      setRecommendation('');
      setRejectReason('');
      await load(generation);
      return generation === generationRef.current ? body : null;
    } catch (postError) {
      if (generation !== generationRef.current) return null;
      // Fehler im Formular (Scheibe 5), Entwurf bleibt offen stehen;
      // nur Aktionen ohne Formular melden auf der Seite.
      const message = postError instanceof Error ? postError.message : 'Die Änderung konnte nicht gespeichert werden.';
      if (inForm) setFormError(message); else setError(message);
      // Statuskonflikt (409): Liste dahinter frisch laden, damit nach
      // dem Schließen kein veralteter Stand erneut in den 409 läuft.
      // Das Sheet selbst bleibt mit Entwurf offen (Snapshot oben).
      if ((postError as { status?: number }).status === 409) void load(generation);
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
    }, 'Probe angelegt.', true);
    if (result) {
      const labelCode = result.sample?.labelCode;
      if (typeof labelCode === 'string' && labelCode) {
        setNotice(`Probe ${labelCode} angelegt. Bitte mit dieser Beschriftung versehen.`);
      }
      renewCreateKey();
      setCaseId('');
      setCollectedAt('');
      resetCaseSearch();
      setCreateOpen(false);
    }
  }

  samplesCountRef.current = data?.samples.length ?? 0;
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

  const printLabel = () => {
    // Wie printWithMode (Boxenetikett): kein Timeout, Safari/iOS
    // druckt asynchron; Cleanup über afterprint + Media-Wechsel.
    document.body.classList.add('lab-printing-labels');
    const media = window.matchMedia('print');
    const cleanup = () => {
      document.body.classList.remove('lab-printing-labels');
      media.removeEventListener('change', onMediaChange);
    };
    const onMediaChange = (event: MediaQueryListEvent) => {
      if (!event.matches) cleanup();
    };
    window.addEventListener('afterprint', cleanup, { once: true });
    media.addEventListener('change', onMediaChange);
    window.print();
  };
  // Sheet-Proben sind Snapshots vom Öffnen: Ein Reload dahinter
  // (z. B. nach 409) darf Entwurf und Formular nicht still schließen.
  const receiveSample = receiveFor;
  const findingSample = findingFor;
  const rejectSample = rejectFor;
  const cancelSample = cancelFor;

  if (loading && !data) return <section className="card"><p>Proben werden geladen …</p></section>;

  return (
    <section className="lab-view lab-print-root" aria-label="Labor">
      {error && <p className="error" role="alert">{error}</p>}
      {notice && <p className="ok" role="status">{notice}</p>}

      <div className="lab-create-actions">
        <IconButton icon="help" className="ghost lab-info-button"
          label={infoOpen ? 'Hinweis zu Proben ausblenden' : 'Hinweis zu Proben anzeigen'}
          mode="icon"
          aria-expanded={infoOpen} aria-controls="lab-info"
          onClick={() => setInfoOpen((open) => !open)} />
        {canCreate && (
          <IconButton icon="sample" label="Probe anlegen" alwaysText mode={buttonDisplayMode}
            disabled={saving} onClick={() => {
              setFormError('');
              resetCaseSearch();
              setCreateSnapshot(JSON.stringify(
                [caseId, targetKind, sampleType, collectedAt]));
              setCreateOpen(true);
              void loadCases(generationRef.current);
            }} />
        )}
      </div>
      {infoOpen && (
        <p className="muted lab-info" id="lab-info">
          Ausstehende Proben mit Ziel Station oder Labor. Nach einem Befund bleibt die Probe
          für das Labor noch 14 Tage lesbar.
        </p>
      )}
      {canCreate && createOpen && (
        <FormSheet open title="Probe anlegen"
          subtitle="Nach dem Speichern geht es zurück in dieselbe Probenliste."
          dirty={createSnapshot !== '' && createSnapshot !== JSON.stringify(
            [caseId, targetKind, sampleType, collectedAt])}
          busy={saving} buttonDisplayMode={buttonDisplayMode}
          onClose={() => {
            setCreateOpen(false);
            resetCaseSearch();
            setCaseId(''); setCollectedAt('');
            setTargetKind(canManage ? 'labor' : 'station'); setSampleType('kot');
            renewCreateKey();
          }}>
        <form className="lab-create-form" onSubmit={create}>
          {formError && <p className="error" role="alert">{formError}</p>}
          <fieldset className="lab-form-group">
            <legend>Fall auswählen</legend>
            <div className="lab-case-search">
          <label>
            Fall suchen (Fallnummer, Person oder Platz)
            <input value={caseSearch} disabled={saving} placeholder="Suche eingeben und „Fälle suchen“ wählen"
              onKeyDown={event => {
                if (event.key !== 'Enter') return;
                event.preventDefault();
                setCaseId(''); renewCreateKey();
                void loadCases(generationRef.current, caseSearch);
              }}
              onChange={event => { setCaseSearch(event.target.value); setCaseId(''); renewCreateKey(); }} />
          </label>
          <IconButton icon="search" label="Fälle suchen" className="ghost"
            mode={buttonDisplayMode} disabled={casesLoading || saving}
            onClick={() => { setCaseId(''); renewCreateKey(); void loadCases(generationRef.current, caseSearch); }} />
            </div>
          <label>
            Fall
            <select required value={caseId} disabled={saving || casesLoading || cases.length === 0}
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
            <select value={targetKind} disabled={!canManage || saving}
              onChange={event => { setTargetKind(event.target.value); renewCreateKey(); }}>
              {(data?.targets ?? []).filter(target => canManage || target.key === 'station').map(target => (
                <option key={target.key} value={target.key}>{target.label}</option>
              ))}
            </select>
          </label>
          <label>
            Probenart
            <select value={sampleType} disabled={saving} onChange={event => { setSampleType(event.target.value); renewCreateKey(); }}>
              {(data?.sampleTypes ?? []).map(type => (
                <option key={type.key} value={type.key}>{type.label}</option>
              ))}
            </select>
          </label>
          <label>
            Entnommen am (optional)
            <input type="datetime-local" lang="de-DE" title="Format TT.MM.JJJJ und HH:MM" value={collectedAt} disabled={saving}
              onChange={event => { setCollectedAt(event.target.value); renewCreateKey(); }} />
          </label>
            </div>
          </fieldset>
          <div className="form-sheet-actions">
            <IconButton type="submit" icon="sample" alwaysText mode={buttonDisplayMode}
              disabled={saving || casesLoading || !caseId}
              label={saving ? 'Speichern läuft …' : 'Probe anlegen'} />
            <SheetCancel mode={buttonDisplayMode} disabled={saving} />
          </div>
        </form>
        </FormSheet>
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
                    <IconButton icon="retry" label="Fallakte erneut laden" className="ghost"
                      mode={buttonDisplayMode}
                      onClick={() => void loadCaseFile(sample.id)} />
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
                <IconButton icon="check" label="Annahme bestätigen" mode={buttonDisplayMode}
                  disabled={saving}
                  onClick={() => { setFormError(''); setReceiveFor(sample); }} />
              )}
              {sample.canFinding && (
                <IconButton icon="edit" label="Befund eintragen" className="ghost"
                  mode={buttonDisplayMode} disabled={saving}
                  onClick={() => { setFormError(''); setFindingFor(sample); setFinding(''); setRecommendation(''); }} />
              )}
              {sample.canReject && (
                <IconButton icon="close" label="Probe ablehnen" className="ghost"
                  mode={buttonDisplayMode} disabled={saving}
                  onClick={() => { setFormError(''); setRejectFor(sample); setRejectReason(''); }} />
              )}
              {sample.canCancel && (
                <IconButton icon="void" label="Stornieren" className="ghost"
                  mode={buttonDisplayMode} disabled={saving}
                  onClick={() => { setFormError(''); setCancelFor(sample); }} />
              )}
              {!['abgelehnt', 'storniert'].includes(sample.status) && (
                <IconButton icon="label" label="Etikett drucken" className="ghost"
                  mode={buttonDisplayMode} disabled={saving}
                  onClick={() => void showLabel(sample.id)} />
              )}
            </div>

          </article>
        ); })()}
        {!selectedSample && <div className="card empty"><p>Keine Probe ausgewählt.</p></div>}
        </div>
      </div>
      {data?.hasMore && (
        <p>
          <IconButton icon="expand-all" label="Weitere Proben laden" className="ghost"
            mode={buttonDisplayMode} disabled={loading || saving}
            onClick={() => void loadMore()} />{' '}
          <span className="muted">
            Es gibt weitere (ältere) Proben; offene Proben stehen immer oben.
          </span>
        </p>
      )}
      {receiveSample && (
        <FormSheet open title="Annahme bestätigen"
          subtitle={`Probe ${receiveSample.labelCode} · Fall ${receiveSample.caseNumber} · ${receiveSample.sampleTypeLabel}`}
          dirty={false} busy={saving} buttonDisplayMode={buttonDisplayMode}
          onClose={() => setReceiveFor(null)}>
          <form className="lab-sheet-form" onSubmit={event => {
            event.preventDefault();
            void post({ action: 'receive', sampleId: receiveSample.id }, 'Probe angenommen.', true);
          }}>
            {formError && <p className="error" role="alert">{formError}</p>}
            <p>Die Probe wird als angenommen markiert. Danach kann der Befund eingetragen werden.</p>
            <div className="form-sheet-actions">
              <IconButton type="submit" icon="check" mode={buttonDisplayMode} alwaysText
                disabled={saving}
                label={saving ? 'Speichern läuft …' : 'Annahme bestätigen'} />
              <SheetCancel mode={buttonDisplayMode} disabled={saving} />
            </div>
          </form>
        </FormSheet>
      )}
      {findingSample && (
        <FormSheet open title="Befund eintragen"
          subtitle={`Probe ${findingSample.labelCode} · Fall ${findingSample.caseNumber} · ${findingSample.sampleTypeLabel}`}
          dirty={finding !== '' || recommendation !== ''} busy={saving}
          buttonDisplayMode={buttonDisplayMode}
          onClose={() => { setFindingFor(null); setFinding(''); setRecommendation(''); }}>
          <form className="lab-sheet-form" onSubmit={event => {
            event.preventDefault();
            void post({ action: 'finding', sampleId: findingSample.id, finding, recommendation },
              'Befund gespeichert.', true);
          }}>
            {formError && <p className="error" role="alert">{formError}</p>}
            <label>
              Befund
              <textarea required maxLength={4000} value={finding} disabled={saving}
                onChange={event => setFinding(event.target.value)} />
            </label>
            <label>
              Empfehlung (optional, ohne Medikamenten- oder Dosierungsangaben)
              <textarea maxLength={2000} value={recommendation} disabled={saving}
                onChange={event => setRecommendation(event.target.value)} />
            </label>
            <div className="form-sheet-actions">
              <IconButton type="submit" icon="save" alwaysText mode={buttonDisplayMode}
                disabled={saving}
                label={saving ? 'Speichern läuft …' : 'Befund speichern'} />
              <SheetCancel mode={buttonDisplayMode} disabled={saving} />
            </div>
          </form>
        </FormSheet>
      )}
      {rejectSample && (
        <FormSheet open title="Probe ablehnen"
          subtitle={`Probe ${rejectSample.labelCode} · Fall ${rejectSample.caseNumber} · ${rejectSample.sampleTypeLabel}`}
          dirty={rejectReason !== ''} busy={saving}
          buttonDisplayMode={buttonDisplayMode}
          onClose={() => { setRejectFor(null); setRejectReason(''); }}>
          <form className="lab-sheet-form" onSubmit={event => {
            event.preventDefault();
            void post({ action: 'reject', sampleId: rejectSample.id, reason: rejectReason },
              'Probe abgelehnt. Die Station sieht den Grund.', true);
          }}>
            {formError && <p className="error" role="alert">{formError}</p>}
            <label>
              Ablehnungsgrund (z. B. Probe ungenügend oder ausgelaufen)
              <textarea required maxLength={1000} value={rejectReason} disabled={saving}
                onChange={event => setRejectReason(event.target.value)} />
            </label>
            <div className="form-sheet-actions">
              <IconButton type="submit" icon="close" mode={buttonDisplayMode} alwaysText
                disabled={saving}
                label={saving ? 'Speichern läuft …' : 'Ablehnung speichern'} />
              <SheetCancel mode={buttonDisplayMode} disabled={saving} />
            </div>
          </form>
        </FormSheet>
      )}
      {cancelSample && (
        <FormSheet open title="Probe stornieren"
          subtitle={`Probe ${cancelSample.labelCode} · Fall ${cancelSample.caseNumber} · ${cancelSample.sampleTypeLabel}`}
          dirty={false} busy={saving} buttonDisplayMode={buttonDisplayMode}
          onClose={() => setCancelFor(null)}>
          <form className="lab-sheet-form" onSubmit={event => {
            event.preventDefault();
            void post({ action: 'cancel', sampleId: cancelSample.id }, 'Probe storniert.', true);
          }}>
            {formError && <p className="error" role="alert">{formError}</p>}
            <p>Probe {cancelSample.labelCode} wirklich stornieren?</p>
            <div className="form-sheet-actions">
              <IconButton type="submit" icon="void" mode={buttonDisplayMode} alwaysText
                disabled={saving}
                label={saving ? 'Speichern läuft …' : 'Ja, stornieren'} />
              <SheetCancel mode={buttonDisplayMode} disabled={saving} />
            </div>
          </form>
        </FormSheet>
      )}
      {labelFor !== null && (
        <FormSheet open title="Probenetikett – Druckvorschau"
          subtitle="Das Etikett enthält nur Proben- und Fallangaben. Der QR-Code verweist auf die Probe; Finder-, Kontakt- und Befunddaten werden nicht eingebettet. Die Größe wirkt auf Vorschau und Druck; ein Drucker wird nicht erkannt."
          dirty={labelSnapshot !== '' && labelSnapshot !== JSON.stringify([labelSize, labelCopies])}
          buttonDisplayMode={buttonDisplayMode}
          onClose={() => {
            labelSeqRef.current += 1;
            setLabelFor(null); setLabel(null); setLabelQrError('');
          }}>
        <div className="lab-label-block" aria-live="polite">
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
            {!labelQr && <p className="muted" role="status">
              {labelQrError ? 'Druck erst nach erfolgreicher QR-Erstellung.'
                : 'Druck wird nach der QR-Erstellung freigegeben.'}</p>}
          </>}
          <div className="form-sheet-actions">
            {labelQrError && <IconButton icon="retry" label="QR-Code erneut erstellen"
              mode={buttonDisplayMode} className="ghost"
              onClick={() => setLabelQrAttempt(attempt => attempt + 1)} />}
            <IconButton icon="print" label="Etiketten drucken" alwaysText
              mode={buttonDisplayMode} disabled={!labelQr}
              onClick={printLabel} />
            <SheetCancel mode={buttonDisplayMode} />
          </div>
        </div>
        </FormSheet>
      )}
    </section>
  );
}
