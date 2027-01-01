import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react';
import QRCode from 'qrcode';
import { buildCaseQrUrl } from './label-url.js';
import {
  caseHash, caseListNeighbors, caseReturnLabel, parseCaseTab, nextCaseTabKey,
  CASE_TABS, DEFAULT_CASE_TAB, HISTORY_OPEN_EVENT, ALERT_REPORT_OPEN_EVENT,
  CASE_CLOSE_OPEN_EVENT, HISTORY_PERIOD_EVENT,
  CASE_LABEL_OPEN_EVENT,
  type CaseReturnView, type CaseTabKey,
} from './case-navigation.js';
import { ClinicalSection } from './ClinicalCases';
import { CasePhoto } from '../attachments/CaseAttachments';
import {
  MedicationSection, MedicationOverviewSummary,
  type MedicationOverviewState,
} from './MedicationSection';
import {
  AssignmentSection, ASSIGNMENT_OPEN_EVENT, type Assignment, type Candidates,
} from './AssignmentSection';
import { CaseMasterDataSection, type CaseMasterData, type ClosureType } from './CaseMasterDataSection';
import {
  buildCaseListQuery, defaultCaseListFilters, hasActiveCaseFilters,
  isStationDefaultActive,
  mergeCasePages, reloadCaseListPages,
  CASE_LIST_PAGE_SIZE, type CaseListCursor, type CaseListFilters,
} from './case-list.js';
import './cases.css';
import { formatGermanDate } from '../../date-time';
import IconButton, { type ButtonDisplayMode, type IconName } from '../../IconButton';
import FormSheet from '../../FormSheet';
import { createLabelQr, isLabelSize, LABEL_SIZES, type LabelSize } from '../../label-print.js';

type CaseSummary = {
  id: number;
  caseNumber: string;
  animalName?: string | null;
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
  openAlertCount?: number;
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
  latestWeightGrams?: number | null;
  latestWeightAt?: string | null;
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

// Offenes FormSheet (Overlay/Vollbild, #176) blockiert jede
// Navigation aus der Akte heraus (Tab, Zurück, Vorherige/Nächste):
// Ein Wechsel würde das Sheet unmounten bzw. per hidden
// unsichtbar machen und einen Entwurf still verwerfen, während
// Fokusfalle/Scrollsperre/History-Marker aktiv blieben. Maus ist
// durchs Overlay blockiert, Tastatur/Screenreader/programmatische
// Aktivierung sind es nicht (Copilot #200).
// Auch der Kontakt-Dialog (eigenes aria-modal, kein FormSheet)
// blockiert Navigation/Aktionen aus dem Menüband (Review #162).
const formSheetOpen = () => document.querySelector(
  '.form-sheet, .cases-contact-overlay') !== null;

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


// Kartenkopf (#162): deutsche Labels statt Roh-Codes, Phasenleiste
// aus Zuweisung/Historie, Schnellaktionen nur auf bestehende
// Abschnitte/Formulare (keine Fake-Funktionen, keine neue API).
export const CASE_PHASE_STEPS = [
  { key: 'aufnahme', label: 'Aufnahme' },
  { key: 'station', label: 'Station' },
  { key: 'innen', label: 'Innenpflege' },
  { key: 'aussen', label: 'Außenpflege' },
  { key: 'tierarzt', label: 'Tierarzt' },
  { key: 'abschluss', label: 'Abschluss' },
] as const;
const PHASE_LABELS: Record<string, string> = {
  station: 'Station', innen: 'Innenpflege', aussen: 'Außenpflege',
  tierarzt: 'Tierarzt', innenpflege: 'Innenpflege',
  aussenpflege: 'Außenpflege',
};
export function germanPhaseLabel(phase: string | null | undefined,
  fallback?: string | null): string | null {
  if (phase && PHASE_LABELS[phase]) return PHASE_LABELS[phase];
  // phaseLabel vom Server nur, wenn es kein bekannter Roh-Code ist.
  if (fallback && !PHASE_LABELS[fallback] && fallback !== phase) return fallback;
  return phase ? 'Phase unbekannt' : null;
}
// Erreichte Phasen: Aufnahme immer, jede Phase aus Historie/aktueller
// Zuweisung, Abschluss nur bei abgeschlossenem Fall. Reihenfolge
// ist Anzeige, kein behaupteter linearer Verlauf.
// Legacy-Codes (innenpflege/aussenpflege) auf die Schritte der
// Phasenleiste abbilden; unbekannt bleibt null. Winterschlaf ist
// keine Backend-Phase und daher kein Schritt der Leiste.
export function normalizeCasePhase(phase: string | null | undefined): string | null {
  if (!phase) return null;
  if (phase === 'innenpflege') return 'innen';
  if (phase === 'aussenpflege') return 'aussen';
  return CASE_PHASE_STEPS.some(step => step.key === phase) ? phase : null;
}
export function reachedCasePhases(status: string,
  assignment: Assignment | null, history: Assignment[]): Set<string> {
  const reached = new Set<string>(['aufnahme']);
  for (const entry of [...history, ...(assignment ? [assignment] : [])]) {
    const phase = normalizeCasePhase(entry.phase);
    if (phase) reached.add(phase);
  }
  if (status === 'abgeschlossen') reached.add('abschluss');
  return reached;
}
// Genau ein aktueller Schritt (aria-current): Abschluss schlägt eine
// noch gespeicherte Zuweisung, ohne Zuweisung ist es die Aufnahme.
export function currentCasePhase(status: string,
  assignment: Assignment | null): string | null {
  if (status === 'abgeschlossen') return 'abschluss';
  if (!assignment) return 'aufnahme';
  return normalizeCasePhase(assignment.phase);
}
export function caseQuickActions(roles: string[], status: string,
  isAssignedToMe: boolean, canAssign = false,
  hasCandidates = false): string[] {
  const actions: string[] = [];
  if (status === 'aktiv') {
    // Gewicht/Fütterung stehen im Menüband unter „Neuer Eintrag“
    // (alle Erfassungsarten), nicht doppelt als Schnellbuttons.
    const medication = roles.some(role => ['admin', 'stationsleitung',
      'stationspersonal', 'tierarzt'].includes(role)) || isAssignedToMe;
    if (medication) actions.push('medikation');
  }
  actions.push('etikett', 'druck');
  // Zuweisung direkt aus dem Kartenkopf (#209): Sichtbarkeit
  // spiegelt den Zuweisungs-Button in den Stammdaten, also das
  // serverseitige canAssign (cases.assign: Stationsleitung,
  // Stationspersonal und Admin) statt einer zweiten Rollenliste,
  // die von der API abweichen könnte – und wie dort nur mit
  // geladenen Kandidaten, sonst öffnete der Klick kein Formular,
  // sondern nur den Hinweis im Abschnitt. Abgeschlossen: keine
  // Zuweisung mehr, wie in der AssignmentSection.
  if (status === 'aktiv' && canAssign && hasCandidates) {
    actions.push('zuweisung');
  }
  // Auffälligkeit melden auch als Schnellaktion: Sichtbarkeit
  // spiegelt canReport der Meldungs-API (Station immer,
  // Innen-/Außenpäppler nur bei eigener Zuweisung, Labor/Tierarzt
  // nie, abgeschlossen nie); die API prüft beim Speichern erneut.
  const canReport = roles.some(role => ['admin', 'stationsleitung',
    'stationspersonal'].includes(role))
    || (isAssignedToMe && roles.some(role =>
      ['innenpaeppler', 'aussenpaeppler'].includes(role)));
  if (status === 'aktiv' && canReport) actions.push('auffaelligkeit');
  return actions;
}
// Medikations-Übersichtskarte (#162) nur für Rollen, denen die
// Medikations-API Daten liefert (serverseitig erneut geprüft):
// reines Labor bekommt keine Medikation und keine Finder-Daten,
// Mehrfachrollen mit einer dieser Rollen schon.
export function canViewMedicationOverview(roles: string[]): boolean {
  return roles.some(role => ['admin', 'stationsleitung',
    'stationspersonal', 'tierarzt', 'innenpaeppler',
    'aussenpaeppler'].includes(role));
}
export type HistoryQuickActionTarget =
  'weight' | 'feeding' | 'observation' | 'urine' | 'feces';
// Pflege-Aktionsleiste (#207): wichtige Erfassungs-Buttons direkt
// unter der Tab-Leiste. Nur rechteabhängig sinnvolle Arten:
// Station/Päppler alle, Tierarzt nur Beobachtung, Labor keine
// (Labor braucht den Pflege-Tab nicht und sieht nie Finder-PII;
// die API prüft jeden Zugriff serverseitig). Abgeschlossen:
// keine Erfassung, Verlauf nur lesbar.
export function careEntryActions(roles: string[], status: string):
  HistoryQuickActionTarget[] {
  if (status !== 'aktiv') return [];
  if (roles.some(role => ['admin', 'stationsleitung',
    'stationspersonal', 'innenpaeppler', 'aussenpaeppler'].includes(role))) {
    return ['weight', 'feeding', 'observation', 'urine', 'feces'];
  }
  return roles.includes('tierarzt') ? ['observation'] : [];
}
const CARE_ACTION_CONFIG: Record<HistoryQuickActionTarget,
  { label: string; icon: IconName }> = {
  weight: { label: 'Gewicht', icon: 'weight' },
  feeding: { label: 'Fütterung', icon: 'feeding' },
  observation: { label: 'Beobachtung', icon: 'observation' },
  urine: { label: 'Urin', icon: 'urine' },
  feces: { label: 'Kot', icon: 'feces' },
};
const HISTORY_ENTRY_LABELS: Record<string, string> = {
  weight: 'Gewicht', feeding: 'Fütterung', observation: 'Beobachtung',
  urine: 'Urin', feces: 'Kot',
};
export function historyFormLabel(type: string, kind: string): string {
  const label = HISTORY_ENTRY_LABELS[type] ?? 'Verlaufseintrag';
  if (kind === 'correction') return `Korrektur: ${label}`;
  if (kind === 'void') return `Ungültig-Markierung: ${label}`;
  return label;
}
// Nur dasselbe neue Formular darf direkt fokussiert werden. Ein
// anderes Ziel (oder eine Korrektur/Ungültig-Markierung) würde beim
// Öffnen den offenen Entwurf verwerfen und braucht eine Bestätigung.
export function historyQuickActionDecision(
  openType: string | null, openKind: string | null,
  targetType: HistoryQuickActionTarget,
): 'open' | 'focus' | 'confirm-switch' {
  if (!openType) return 'open';
  return openType === targetType && openKind === 'normal'
    ? 'focus' : 'confirm-switch';
}
type PendingHistorySwitch = {
  targetType: HistoryQuickActionTarget; targetLabel: string;
  tenantId: number; caseId: number;
  openType: string; openKind: string;
  openLabel: string; canSwitch: boolean;
};
function focusHistoryForm(form: Element) {
  form.scrollIntoView({ behavior: 'smooth', block: 'start' });
  form.querySelector<HTMLElement>('input, textarea, select, button')
    ?.focus({ preventScroll: true });
}
// Formular im Verlauf öffnen: Die Buttons stehen in der
// Aktionsleiste (CasesView), das Formular gehört HistoryView;
// geöffnet wird per Event mit Fall-/Vereinsreferenz (#207).
function dispatchHistoryOpen(tenantId: number, caseId: number,
  targetType: HistoryQuickActionTarget) {
  window.dispatchEvent(new CustomEvent(HISTORY_OPEN_EVENT,
    { detail: { tenantId, caseId, type: targetType } }));
  window.requestAnimationFrame(() => {
    const form = document.querySelector('form.history-form');
    if (form) focusHistoryForm(form);
  });
}
function historyFormBusy(section: HTMLElement) {
  // Speichern/Unklar: Feldset ist deaktiviert, ein Wechsel würde
  // den laufenden Vorgang abbrechen statt nur den Entwurf.
  return Boolean(section.querySelector('form.history-form fieldset')?.hasAttribute('disabled'));
}
function scrollToCaseSection(id: string) {
  const section = document.getElementById(id);
  if (!section) return;
  section.scrollIntoView({ behavior: 'smooth', block: 'start' });
  const heading = section.querySelector<HTMLElement>('h3');
  if (heading) {
    heading.tabIndex = -1;
    heading.focus({ preventScroll: true });
  }
}
function requestHistoryQuickAction(
  tenantId: number, caseId: number,
  targetType: HistoryQuickActionTarget,
  onDecision: (pending: PendingHistorySwitch | null) => void,
) {
  const section = document.getElementById('fall-verlauf');
  if (!section) return;
  const openForm = section.querySelector<HTMLElement>('form.history-form');
  const openType = openForm?.dataset.historyEntryType ?? null;
  const openKind = openForm?.dataset.historyEntryKind ?? null;
  const decision = historyQuickActionDecision(openType, openKind, targetType);
  if (decision === 'focus' && openForm) {
    onDecision(null);
    focusHistoryForm(openForm);
    return;
  }
  if (decision === 'confirm-switch' && openType && openKind) {
    onDecision({
      targetType, targetLabel: HISTORY_ENTRY_LABELS[targetType],
      tenantId, caseId,
      openType, openKind, openLabel: historyFormLabel(openType, openKind),
      canSwitch: !historyFormBusy(section),
    });
    return;
  }
  onDecision(null);
  dispatchHistoryOpen(tenantId, caseId, targetType);
}
function confirmHistorySwitch(
  pending: PendingHistorySwitch,
): PendingHistorySwitch | null {
  const section = document.getElementById('fall-verlauf');
  if (!section) return null;
  const openForm = section.querySelector<HTMLElement>('form.history-form');
  const openType = openForm?.dataset.historyEntryType ?? null;
  const openKind = openForm?.dataset.historyEntryKind ?? null;
  // Hat sich das offene Formular seit dem Hinweis geändert, gilt die
  // Bestätigung nicht für den neuen Entwurf: Hinweis aktualisieren
  // statt ungeprüft zu verwerfen.
  if (openForm && openType && openKind
    && (openType !== pending.openType || openKind !== pending.openKind)) {
    if (historyQuickActionDecision(openType, openKind, pending.targetType) === 'focus') {
      focusHistoryForm(openForm);
      return null;
    }
    return {
      ...pending, openType, openKind,
      openLabel: historyFormLabel(openType, openKind),
      canSwitch: !historyFormBusy(section),
    };
  }
  if (historyFormBusy(section)) return { ...pending, canSwitch: false };
  dispatchHistoryOpen(pending.tenantId, pending.caseId, pending.targetType);
  return null;
}
function cancelHistorySwitch() {
  const form = document.querySelector('#fall-verlauf form.history-form');
  if (form) focusHistoryForm(form);
}

export function formatPrintDate(date = new Date()) {
  return formatGermanDate(date);
}

export default function CasesView({ tenant, roles, csrfToken, onCsrfToken, buttonDisplayMode,
  detailCaseId, returnTo, canCreate, onCreateCase, returnReloadCounter, onOpenCase, onNavigateCase, onCloseCase, renderHistory, renderCaseTasks, renderAttachments }: {
  tenant: Tenant; roles: string[]; csrfToken: string;
  // Persoenliche Button-Darstellung (#180), Default Icon.
  buttonDisplayMode?: ButtonDisplayMode;
  onCsrfToken: (token: string) => void;
  // Fallakte ist eine eigene Ansicht (Issue #130): detailCaseId gesetzt
  // = nur Akte, sonst nur Liste. Die Komponente bleibt dabei gemountet,
  // damit Suche/Listenstand für die Rückkehr erhalten bleiben.
  detailCaseId: number | null; returnTo: CaseReturnView;
  canCreate: boolean; onCreateCase: () => void; returnReloadCounter: number;
  onOpenCase: (caseId: number) => void;
  // Vorherige/nächste Akte aus der offenen Akte heraus: Rückkehrziel
  // und gesicherte Listenposition bleiben erhalten (kein neues
  // Öffnen aus der Liste).
  onNavigateCase: (caseId: number) => void; onCloseCase: () => void;
  // Verlauf-Teile je Tab (#185/#207): Übersicht =
  // Auffälligkeiten, Pflege = Fütterungsplan + Gewichtskurve +
  // Verlauf. Alle Panels bleiben gemountet (hidden),
  // Entwürfe/Kontext gehen nicht verloren.
  // Aufnahmegewicht (#205) aus dem Fall-Detail für die
  // Gewichtskurve im Pflege-Tab; null ohne erfasstes Gewicht.
  renderHistory: (caseId: number, closed: boolean,
    part: 'uebersicht' | 'pflege',
    intakeWeight: { occurredAt: string; weightGrams: number } | null,
  ) => ReactNode;
  // Aufgaben-Tab: Tageslisten-Aufgaben genau dieser Akte (#163),
  // von App gerendert (Features importieren nicht gegenseitig).
  renderCaseTasks?: (caseId: number) => ReactNode;
  // Anhaenge-Tab (#29), von App gerendert wie Aufgaben.
  renderAttachments?: (caseId: number, closed: boolean) => ReactNode;
}) {
  const [cases, setCases] = useState<CaseSummary[]>([]);
  const [detail, setDetail] = useState<CaseDetail | null>(null);
  const [candidates, setCandidates] = useState<Candidates>(null);
  const [closureTypes, setClosureTypes] = useState<ClosureType[]>([]);
  const [qrImage, setQrImage] = useState('');
  const [qrError, setQrError] = useState('');
  const [qrAttempt, setQrAttempt] = useState(0);
  const [labelName, setLabelName] = useState('Igel');
  const [labelHints, setLabelHints] = useState('');
  const [labelSize, setLabelSize] = useState<LabelSize>('gross');
  const [copies, setCopies] = useState('1');
  const [labelOpen, setLabelOpen] = useState(false);
  // Ausgangsstand beim Öffnen für die Dirty-Rückfrage (#176
  // Scheibe 4): Name/Hinweise werden nicht gespeichert, ein
  // versehentliches Schließen darf Eingaben nicht still verwerfen.
  const [labelSnapshot, setLabelSnapshot] = useState('');
  useEffect(() => {
    if (labelOpen) setLabelSnapshot(JSON.stringify(
      [labelName, labelHints, labelSize, copies]));
    // Nur beim Öffnen festhalten, nicht bei jeder Eingabe.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [labelOpen]);
  // Medikations-Zusammenfassung der Übersicht (#162), gespeist
  // aus dem Ladezustand des Medikation-Tabs (gleiche API-Antwort).
  const [medicationOverview, setMedicationOverview] =
    useState<MedicationOverviewState | null>(null);
  const handleMedicationOverview = useCallback(
    (next: MedicationOverviewState) => setMedicationOverview(previous =>
      JSON.stringify(previous) === JSON.stringify(next) ? previous : next), []);
  // Menüband „Neuer Eintrag“ (#162): Auswahl der Erfassungsart.
  const [entryMenuOpen, setEntryMenuOpen] = useState(false);
  // Aktiver Verlauf-Zeitraum fürs Menüband (#162); Default wie
  // HistoryView, danach per Event synchron gehalten.
  const [historyPeriodDays, setHistoryPeriodDays] = useState('5');
  useEffect(() => {
    const onPeriod = (event: Event) => {
      const d = (event as CustomEvent<{ tenantId?: unknown; caseId?: unknown; periodDays?: unknown }>).detail;
      if (d?.tenantId !== tenant.id || d?.caseId !== detailCaseId) return;
      if (typeof d.periodDays === 'string') setHistoryPeriodDays(d.periodDays);
    };
    window.addEventListener(HISTORY_PERIOD_EVENT, onPeriod);
    return () => window.removeEventListener(HISTORY_PERIOD_EVENT, onPeriod);
  }, [tenant.id, detailCaseId]);
  useEffect(() => { setHistoryPeriodDays('5'); }, [tenant.id, detailCaseId]);
  const entryMenuRef = useRef<HTMLSpanElement>(null);
  const entryMenuButtonRef = useRef<HTMLButtonElement>(null);
  useEffect(() => {
    if (!entryMenuOpen) return undefined;
    const onPointerDown = (event: PointerEvent) => {
      if (!entryMenuRef.current?.contains(event.target as Node)) {
        setEntryMenuOpen(false);
      }
    };
    document.addEventListener('pointerdown', onPointerDown);
    return () => document.removeEventListener('pointerdown', onPointerDown);
  }, [entryMenuOpen]);
  // Von der Aufnahme-Erfolgsseite vorgemerktes Etikett (#169):
  // erst öffnen, wenn genau diese Akte geladen ist.
  const [pendingLabelCaseId, setPendingLabelCaseId] = useState<number | null>(null);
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
  const [pendingHistorySwitch, setPendingHistorySwitch] =
    useState<PendingHistorySwitch | null>(null);
  const historySwitchKeepRef = useRef<HTMLButtonElement>(null);
  // Aktiver Fallakten-Tab (#185): kanonischer Hash
  // #tenant=<id>&case=<id>&tab=<key>, ungültiger Tab gilt als
  // Übersicht. Beim Öffnen/Reload und bei Nachbar-Akten aus dem
  // Hash gelesen; Tabwechsel ersetzt nur den Hash im bestehenden
  // History-Eintrag (State der Akte bleibt erhalten, Browser-
  // Zurück führt weiter zur Ausgangsansicht, Reload öffnet
  // dieselbe Akte im selben Tab).
  // Aufgaben-Tab nur mit Aufgaben-Rolle: reines Labor sieht ihn
  // nicht (API wuerde 403 liefern, nie Finder-PII); Labor mit
  // Zusatzrolle Pflege/Station sieht ihn ueber diese Rolle.
  const canSeeCaseTasks = roles.some(role => ['admin', 'stationsleitung',
    'stationspersonal', 'tierarzt', 'innenpaeppler', 'aussenpaeppler'].includes(role));
  const visibleCaseTabs = CASE_TABS.filter(tab => tab.key !== 'aufgaben' || canSeeCaseTasks);
  const visibleCaseTabKeys = visibleCaseTabs.map(tab => tab.key);
  const [activeTab, setActiveTabState] = useState<CaseTabKey>(DEFAULT_CASE_TAB);
  // Aufgaben-Tab lazy (#163): Die Tagesliste dieser Akte laedt
  // (und aktualisiert sich periodisch) erst, wenn der Tab fuer
  // diese Akte einmal geoeffnet wurde; danach bleibt sie wie die
  // anderen Panels gemountet, damit Stand/Eingaben erhalten bleiben.
  const [caseTasksVisitedFor, setCaseTasksVisitedFor] = useState<number | null>(null);
  useEffect(() => {
    if (activeTab === 'aufgaben' && detailCaseId !== null) {
      setCaseTasksVisitedFor(detailCaseId);
    }
  }, [activeTab, detailCaseId]);
  const activeTabRef = useRef(activeTab);
  const setActiveTab = (tab: CaseTabKey) => {
    activeTabRef.current = tab;
    setActiveTabState(tab);
  };
  // Aktiven Tab in der mobil scrollbaren Leiste sichtbar machen
  // (Aktivierung/Deep-Link); erst konsumieren, wenn die Tab-Buttons
  // mit den Detaildaten im DOM stehen.
  const pendingTabScrollRef = useRef(false);
  const previousTabCaseRef = useRef<number | null>(null);
  const scrollActiveTabIntoView = (tab: CaseTabKey) => {
    const button = document.getElementById(`fall-tab-${tab}`);
    if (!button) return false;
    button.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    return true;
  };
  const activateTab = (tab: CaseTabKey, scrollTab = true) => {
    // Bei offenem FormSheet keinen Tabwechsel zulassen: Das Sheet
    // liegt im aktiven Panel, ein Wechsel würde es per hidden
    // unsichtbar machen, während Fokusfalle/Scrollsperre weiter
    // aktiv blieben. Gilt für Klick, Tastatur und Schnellaktionen
    // (Hashwechsel ist unten ebenso blockiert). Ohne offene Akte
    // gibt es keinen Tab (und keinen kanonischen Hash) zu setzen.
    if (detailCaseId === null) return false;
    if (formSheetOpen()) return false;
    setEntryMenuOpen(false);
    pendingTabScrollRef.current = scrollTab;
    setActiveTab(tab);
    window.history.replaceState(window.history.state, '',
      window.location.pathname + window.location.search
      + caseHash(tenant.id, detailCaseId, tab));
    if (scrollTab && scrollActiveTabIntoView(tab)) {
      pendingTabScrollRef.current = false;
    }
    return true;
  };
  useEffect(() => {
    if (detailCaseId === null) {
      previousTabCaseRef.current = null;
      pendingTabScrollRef.current = false;
      return;
    }
    const openedFromList = previousTabCaseRef.current === null;
    previousTabCaseRef.current = detailCaseId;
    const parsedTab = parseCaseTab(window.location.hash);
    const tab = visibleCaseTabKeys.includes(parsedTab) ? parsedTab : DEFAULT_CASE_TAB;
    setActiveTab(tab);
    // Deep-Link auf einen Nicht-Übersicht-Tab: Button mobil in der
    // Leiste sichtbar machen. Nachbar-Akten (vorherige Akte offen)
    // und Übersicht (erster Tab) scrollen die Seite nicht weg.
    if (openedFromList) {
      pendingTabScrollRef.current = tab !== DEFAULT_CASE_TAB;
    }
    // Hash kanonisch normalisieren (Verein/Akte immer dabei,
    // fehlender/ungültiger Tab -> Übersicht); der History-State
    // bleibt unangetastet.
    window.history.replaceState(window.history.state, '',
      window.location.pathname + window.location.search
      + caseHash(tenant.id, detailCaseId, tab));
  }, [detailCaseId]);
  useEffect(() => {
    if (!pendingTabScrollRef.current) return;
    if (scrollActiveTabIntoView(activeTab)) {
      pendingTabScrollRef.current = false;
    }
  }, [activeTab, detail?.id]);
  useEffect(() => {
    if (detailCaseId === null) return undefined;
    // Manuell geänderter/eingefügter #tab=…-Hash bei offener Akte.
    // Bei offenem FormSheet ignorieren und Hash auf den aktiven
    // Tab zurücksetzen: Ein Panelwechsel würde das Overlay im
    // hidden-Panel unsichtbar machen (Fokusfalle/Scrollsperre
    // blieben aktiv).
    const onHashChange = () => {
      if (formSheetOpen()) {
        window.history.replaceState(window.history.state, '',
          window.location.pathname + window.location.search
          + caseHash(tenant.id, detailCaseId, activeTabRef.current));
        return;
      }
      const parsedTab = parseCaseTab(window.location.hash);
      const tab = visibleCaseTabKeys.includes(parsedTab) ? parsedTab : DEFAULT_CASE_TAB;
      if (tab !== activeTabRef.current) pendingTabScrollRef.current = true;
      setActiveTab(tab);
    };
    window.addEventListener('hashchange', onHashChange);
    return () => window.removeEventListener('hashchange', onHashChange);
  }, [detailCaseId]);
  // Schnellaktion in einen anderen Tab: erst Panel sichtbar
  // machen, dann im nächsten Frame scrollen/fokussieren/öffnen.
  // Kein Tab-Scroll, der das Abschnitts-Scrollen überholen würde.
  const goToTabSection = (tab: CaseTabKey, run: () => void) => {
    // Blockierter Tabwechsel (offenes FormSheet) darf auch die
    // Schnellaktion nicht ausführen.
    if (!activateTab(tab, false)) return;
    window.requestAnimationFrame(run);
  };

  useEffect(() => {
    setPendingHistorySwitch(null);
    setEntryMenuOpen(false);
    if (detailCaseId !== null) detailHeadingRef.current?.focus();
  }, [detailCaseId]);
  useEffect(() => {
    // Sichere Vorauswahl: Entwurf behalten, nicht verwerfen.
    if (pendingHistorySwitch) historySwitchKeepRef.current?.focus();
  }, [pendingHistorySwitch]);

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

  async function loadMoreCases(): Promise<CaseSummary[] | null> {
    if (!nextCursor || loadingMore) return null;
    const current = listGeneration.current;
    setLoadingMore(true);
    setError('');
    try {
      const response = await fetch(buildCaseListQuery(tenant.id, filters, nextCursor));
      const data = await response.json().catch(() => ({})) as Partial<CaseListResponse>
        & { error?: string };
      if (!response.ok) throw new Error(data.error || 'Weitere Fälle konnten nicht geladen werden.');
      if (listGeneration.current !== current) return null;
      const merged = mergeCasePages(cases, data.cases ?? []);
      setCases(merged);
      setNextCursor(data.nextCursor ?? null);
      if (data.summary !== undefined) setSummary(data.summary);
      if (data.stations) setStations(data.stations);
      return merged;
    } catch (loadError) {
      if (listGeneration.current === current) setError(loadError instanceof Error
        ? loadError.message : 'Weitere Fälle konnten nicht geladen werden.');
      return null;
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
    setQrError('');
    if (!qrUrl) return () => { cancelled = true; };
    // Mit Zeitlimit und Retry (#164): kein endloses „wird erstellt“,
    // der Fehler steht an der Vorschau statt in der Fallliste.
    createLabelQr(() => QRCode.toDataURL(qrUrl,
      { errorCorrectionLevel: 'M', margin: 1, width: 240 }))
      .then(image => { if (!cancelled) setQrImage(image); })
      .catch(() => {
        if (!cancelled) setQrError('Der QR-Code konnte nicht erstellt werden.');
      });
    return () => { cancelled = true; };
  }, [qrUrl, qrAttempt]);

  const filtersActive = hasActiveCaseFilters(filters, roles, phaseDefaultUntouched);
  // Zuweisungsfilter nur mit cases.view_all aus tenant.permissions
  // (UI-Quelle der Wahrheit wie App.can), keine hartkodierte
  // Rollenliste; Paeppler sehen serverseitig nur eigene Faelle.
  const canViewAll = tenant.permissions.includes('*')
    || tenant.permissions.includes('cases.view_all');

  useEffect(() => {
    setLabelName('Igel');
    setLabelHints('');
    setLabelSize('gross');
    setCopies('1');
    setLabelOpen(false);
    setPendingLabelCaseId(current => current === detailCaseId ? current : null);
  }, [tenant.id, detailCaseId]);
  // Aufnahme-Erfolgsseite (#169): bestehende Druckvorschau öffnen,
  // sobald die neu angelegte Akte geladen ist. Nur für die gerade
  // geöffnete Akte und nie über einem anderen FormSheet; der
  // Tiername ist Vorauswahl und bleibt in der Vorschau änderbar.
  useEffect(() => {
    const onLabelOpen = (event: Event) => {
      const detailEvent = (event as CustomEvent<{
        tenantId?: number; caseId?: number; handled?: boolean;
      }>).detail;
      if (!detailEvent || detailEvent.tenantId !== tenant.id
        || detailEvent.caseId !== detailCaseId || detailCaseId === null
        || formSheetOpen()) return;
      if (!activateTab('uebersicht', false)) return;
      detailEvent.handled = true;
      setPendingLabelCaseId(detailCaseId);
    };
    window.addEventListener(CASE_LABEL_OPEN_EVENT, onLabelOpen);
    return () => window.removeEventListener(CASE_LABEL_OPEN_EVENT, onLabelOpen);
    // activateTab ist stabil genug für diesen Listener; maßgeblich
    // sind Verein und geöffnete Akte.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [tenant.id, detailCaseId]);
  useEffect(() => {
    if (pendingLabelCaseId === null) return;
    // Vormerkung verfällt statt später unerwartet aufzugehen:
    // Ladefehler, Tabwechsel weg von der Übersicht oder ein
    // anderes Ziel löschen sie; ein späterer Reload öffnet dann
    // kein Etikett mehr von selbst.
    if (detailError || activeTab !== 'uebersicht'
      || detailCaseId !== pendingLabelCaseId) {
      setPendingLabelCaseId(null); return;
    }
    if (detail?.id !== pendingLabelCaseId) return;
    setLabelName(detail.animalName?.trim() || 'Igel');
    setLabelOpen(true);
    setPendingLabelCaseId(null);
  }, [pendingLabelCaseId, detail, detailCaseId, detailError, activeTab]);
  useEffect(() => {
    if (pendingLabelCaseId === null) return undefined;
    // Zeitablauf wie der Sende-Takt der Erfolgsseite: Lädt die
    // Akte nicht zeitnah, verfällt die Vormerkung.
    const timer = window.setTimeout(
      () => setPendingLabelCaseId(null), 10000);
    return () => window.clearTimeout(timer);
  }, [pendingLabelCaseId]);

  // Vorherige/nächste Akte nur in der aktuellen Falllistenreihenfolge.
  // Die Liste ist serverseitig gefiltert/berechtigt, es werden also nur
  // sichtbare Fälle angesteuert; die Detail-API prüft den Zugriff
  // beim Öffnen erneut (keine Rechteänderung). Aus der Tagesliste
  // geöffnet gibt es keine gemeinsame Aktenreihenfolge ihrer Bereiche,
  // daher liefert caseListNeighbors dann bewusst keine Nachbarn.
  const neighbors = detailCaseId === null
    ? { index: -1, previous: null, next: null }
    : caseListNeighbors(cases, detailCaseId, returnTo);
  // Am Ende der geladenen Seite ist noch nicht Schluss, solange der
  // Server eine weitere Seite anbietet: erst laden, dann öffnen.
  const canLoadNextCase = neighbors.index >= 0 && !neighbors.next
    && nextCursor !== null;
  async function openNextCase() {
    if (formSheetOpen()) return;
    if (neighbors.next) { onNavigateCase(neighbors.next.id); return; }
    if (!canLoadNextCase || loadingMore) return;
    const merged = await loadMoreCases();
    // Wurde während des Nachladens ein FormSheet geöffnet, darf
    // die Akte nicht mehr unter dem Overlay wechseln.
    if (formSheetOpen()) return;
    const target = merged?.[neighbors.index + 1];
    if (target) onNavigateCase(target.id);
  }
  const closeCase = () => { if (!formSheetOpen()) onCloseCase(); };

  if (detailCaseId === null) return <section className="card cases-view">
    <div className="cases-list-head"><h2>Fallübersicht</h2>
      {canCreate && <IconButton icon="plus" label="Neuen Fall aufnehmen" mode={buttonDisplayMode} alwaysText onClick={onCreateCase} />}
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
          placeholder="Fallnummer, Tiername, Person, Platz, Status oder Phase" /></label>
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
      {filtersActive && <IconButton icon="reset" label="Filter zurücksetzen"
        mode={buttonDisplayMode} className="ghost"
        onClick={() => {
          setSearch('');
          setFilters(defaultCaseListFilters(roles));
          setPhaseDefaultUntouched(true);
        }} />}
    </div>
    {loading ? <p role="status">Fälle werden geladen …</p>
      : cases.length === 0 ? <p>{filtersActive || filters.phase !== ''
          ? 'Keine passenden Fälle gefunden.'
          : 'Noch keine Fälle vorhanden.'}</p>
      : <>
          <ul className="rows cases-list">
            {cases.map(item => <li key={item.id}>
              <CasePhoto tenantId={tenant.id} caseId={item.id}
                label={item.animalName || item.caseNumber}
                onClick={() => { setError(''); onOpenCase(item.id); }} />
              <div><strong>{item.caseNumber}</strong>
                {item.animalName?.trim()
                  && <span className="cases-animal-name">{item.animalName}</span>}
                <span>{item.stationName} · {formatDate(item.intakeAt)}
                  {item.placeName ? ` · ${item.placeName}` : ''}
                  {item.placeName && item.placeCapacity !== null
                    ? ` (${item.placeOccupied ?? 0}/${item.placeCapacity} belegt)` : ''}</span>
                <span>{item.memberName
                  ? `${item.phaseLabel ?? 'Zugewiesen'}: ${item.memberName}`
                  : 'Nicht zugewiesen'}
                  {item.status === 'abgeschlossen' ? ' · Abgeschlossen' : ''}</span>
                {(item.openAlertCount ?? 0) > 0 && <span
                  className="cases-alert-badge">
                  Auffälligkeit offen{item.openAlertCount !== 1
                    ? ` (${item.openAlertCount})` : ''}</span>}
                {item.lastDecline && <span className="cases-decline-note">
                  Abgelehnt{item.lastDecline.memberName ? ` von ${item.lastDecline.memberName}` : ''}
                  {item.lastDecline.reason ? `: ${item.lastDecline.reason}` : ''}</span>}</div>
              <IconButton icon="open" label={`Fall ${item.caseNumber} öffnen`}
                mode={buttonDisplayMode} className="ghost"
                onClick={() => { setError(''); onOpenCase(item.id); }} />
            </li>)}
          </ul>
          {nextCursor && <IconButton icon="more" className="ghost"
            label={loadingMore ? 'Weitere Fälle werden geladen …' : 'Weitere Fälle laden'}
            mode={buttonDisplayMode} alwaysText={loadingMore}
            disabled={loadingMore} onClick={() => void loadMoreCases()} />}
        </>}
  </section>;

  return <section className="card cases-view cases-print-root">
    <div className="cases-detail-head">
      <div className="cases-detail-actions">
        <IconButton icon="list" label={caseReturnLabel(returnTo)}
          mode={buttonDisplayMode} className="ghost" onClick={closeCase} />
        <div className="cases-detail-neighbors">
        <IconButton icon="previous" visibleLabel="Vorherige Akte"
          label={neighbors.previous
            ? `Vorherige Akte ${neighbors.previous.caseNumber} öffnen`
            : returnTo === 'tagesliste'
              ? 'Vorherige Akte aus der Tagesliste nicht verfügbar'
              : returnTo === 'uebersicht'
                ? 'Vorherige Akte aus der Übersicht nicht verfügbar'
                : 'Keine vorherige Akte'}
          mode={buttonDisplayMode} className="ghost"
          disabled={!neighbors.previous}
          onClick={() => { if (!formSheetOpen() && neighbors.previous) {
            onNavigateCase(neighbors.previous.id);
          } }} />
        <IconButton icon="next" visibleLabel="Nächste Akte"
          label={neighbors.next
            ? `Nächste Akte ${neighbors.next.caseNumber} öffnen`
            : canLoadNextCase ? 'Nächste Akte öffnen'
              : returnTo === 'tagesliste'
                ? 'Nächste Akte aus der Tagesliste nicht verfügbar'
                : returnTo === 'uebersicht'
                  ? 'Nächste Akte aus der Übersicht nicht verfügbar'
                  : 'Keine nächste Akte'}
          mode={buttonDisplayMode} className="ghost"
          disabled={(!neighbors.next && !canLoadNextCase) || loadingMore}
          onClick={() => void openNextCase()} />
        </div>
      </div>
      {/* Sichtbar doppelt (Fallnummer steht im Kartenkopf): nur
          als Fokus-/Screenreader-Überschrift erhalten. */}
      <h2 ref={detailHeadingRef} tabIndex={-1} className="sr-only">Fallakte{detail ? ` ${detail.caseNumber}` : ''}</h2>
    </div>
    {error && <p className="error" role="alert">{error}</p>}
    {detail && <header className="cases-print-header" aria-hidden="true">
      <strong>Fallakte {detail.caseNumber}</strong>
      <span>{detail.stationName ? `Station: ${detail.stationName} · ` : ''}
        Druckdatum: {formatPrintDate()}</span>
    </header>}
    <section className="cases-label-section">
      {detailError ? <>
        <p className="error" role="alert">{detailError}</p>
        <IconButton icon="retry" label="Fall erneut laden"
          mode={buttonDisplayMode} className="ghost"
          onClick={() => setDetailAttempt(attempt => attempt + 1)} />
      </>
        : !detail ? <p role="status">Fallakte wird geprüft …</p> : <>
        <div className="cases-file-head">
          <div className="cases-file-title">
            {/* Aktenfoto im Kreis (#162/#29): Eingangsbild der
                Akte, sonst Initiale statt eines Fake-Fotos. */}
            <CasePhoto tenantId={tenant.id} caseId={detail.id}
              className="cases-file-avatar"
              label={detail.animalName?.trim() || 'Igel'} />
            <strong>{detail.caseNumber}</strong>
            {detail.animalName?.trim()
              && <span className="cases-animal-name">{detail.animalName}</span>}
            <span>{detail.stationName ?? 'Station unbekannt'} · Aufnahme {formatDate(detail.intakeAt)}</span>
          </div>
          {/* Status/Phase/Verantwortlich/Platz/Gewicht direkt im
              Kartenkopf (#162), als kompakte Liste statt ovaler
              Chips; die Übersicht dupliziert sie nicht mehr. */}
          <dl className="cases-detail cases-file-meta"
            aria-label="Status, Phase, Verantwortlich, Platz und Gewicht">
            <div><dt>Status</dt><dd>{detail.status === 'abgeschlossen'
              ? `Abgeschlossen${detail.closureLabel ? ` · ${detail.closureLabel}` : ''}`
              : 'Aktiv'}</dd></div>
            <div><dt>Phase</dt><dd>{detail.assignment
              ? germanPhaseLabel(detail.assignment.phase, detail.assignment.phaseLabel)
              : 'Nicht zugewiesen'}</dd></div>
            <div><dt>Verantwortlich</dt>
              <dd>{detail.assignment?.memberName ?? detail.assignment?.veterinarianName ?? detail.assignment?.stationName ?? '—'}</dd></div>
            <div><dt>Platz</dt>
              <dd>{detail.assignment?.placeName ?? 'Kein Platz'}</dd></div>
            {(detail.latestWeightGrams ?? detail.weightGrams) !== null
              && <div><dt>Gewicht</dt><dd>{detail.latestWeightGrams ?? detail.weightGrams} g
                {detail.latestWeightAt
                  ? ` (${formatDate(detail.latestWeightAt)})` : ' (Aufnahme)'}</dd></div>}
          </dl>
          <ol className="cases-phase-bar" aria-label="Phasen des Falls">
            {CASE_PHASE_STEPS.map(step => {
              const reached = reachedCasePhases(detail.status, detail.assignment,
                detail.history ?? []);
              const current = step.key
                === currentCasePhase(detail.status, detail.assignment);
              return <li key={step.key}
                className={current ? 'is-current' : reached.has(step.key) ? 'is-reached' : ''}
                aria-current={current ? 'step' : undefined}>
                <span>{step.label}</span>
                <small>{current ? 'aktuell' : reached.has(step.key) ? 'erreicht' : 'offen'}</small>
              </li>;
            })}
          </ol>
          <nav className="cases-quick-actions" aria-label="Menüband der Fallakte">
            {/* Menüband (#162): Neuer Eintrag mit Art-Auswahl,
                Zeitraumfilter und klar abgesetztes Fall
                abschließen neben den Schnellaktionen. */}
            {careEntryActions(roles, detail.status).length > 0
              && <span className="cases-entry-menu" ref={entryMenuRef}>
                <IconButton ref={entryMenuButtonRef} icon="plus" label="Neuer Eintrag"
                  visibleLabel="Neuer Eintrag" mode={buttonDisplayMode}
                  aria-haspopup="menu" aria-expanded={entryMenuOpen}
                  aria-controls="cases-entry-menu-items"
                  onClick={() => setEntryMenuOpen(open => !open)}
                  onKeyDown={event => {
                    if (event.key === 'Escape') setEntryMenuOpen(false);
                    if (event.key === 'ArrowDown') {
                      event.preventDefault();
                      setEntryMenuOpen(true);
                      window.requestAnimationFrame(() =>
                        document.querySelector<HTMLButtonElement>(
                          '#cases-entry-menu-items button')?.focus());
                    }
                  }} />
                {entryMenuOpen && <span className="cases-entry-menu-items" role="menu"
                  id="cases-entry-menu-items"
                  aria-label="Art des neuen Eintrags"
                  onKeyDown={event => {
                    const items = [...event.currentTarget
                      .querySelectorAll<HTMLButtonElement>('button')];
                    const index = items.indexOf(
                      document.activeElement as HTMLButtonElement);
                    if (event.key === 'Escape') {
                      setEntryMenuOpen(false);
                      entryMenuButtonRef.current?.focus();
                    } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                      event.preventDefault();
                      const next = event.key === 'ArrowDown'
                        ? items[(index + 1) % items.length]
                        : items[(index - 1 + items.length) % items.length];
                      next?.focus();
                    } else if (event.key === 'Home') {
                      event.preventDefault(); items[0]?.focus();
                    } else if (event.key === 'End') {
                      event.preventDefault(); items[items.length - 1]?.focus();
                    }
                  }}>
                  {careEntryActions(roles, detail.status).map(type =>
                    <button key={type} type="button" role="menuitem"
                      onClick={() => {
                        setEntryMenuOpen(false);
                        goToTabSection('pflege', () =>
                          requestHistoryQuickAction(tenant.id, detail.id, type,
                            setPendingHistorySwitch));
                      }}>{CARE_ACTION_CONFIG[type].label} erfassen</button>)}
                </span>}
              </span>}
            {caseQuickActions(roles, detail.status, detail.isAssignedToMe,
              detail.canAssign, Boolean(candidates)).map(action => {
              const config: Record<string, { label: string; icon: IconName; run: () => void }> = {
                medikation: { label: 'Medikation', icon: 'medication',
                  run: () => goToTabSection('medikation', () =>
                    scrollToCaseSection('fall-medikation')) },
                etikett: { label: 'Boxenetikett', icon: 'label',
                  run: () => goToTabSection('uebersicht', () =>
                    setLabelOpen(true)) },
                druck: { label: 'Fallakte drucken', icon: 'print',
                  run: () => printWithMode('cases-printing-file') },
                // Zuweisung (#209): in den Stammdaten-Tab wechseln
                // (FormSheet darf nicht im hidden-Panel öffnen),
                // Abschnitt zeigen und das bestehende Zuweisungs-
                // Formular direkt öffnen. Die Aktion steht nur mit
                // geladenen Kandidaten in der Leiste (wie der
                // Button in den Stammdaten).
                zuweisung: {
                  label: detail.assignment ? 'Zuweisung ändern' : 'Zuweisen',
                  icon: 'assign',
                  run: () => goToTabSection('stammdaten', () => {
                    scrollToCaseSection('fall-zuweisung');
                    window.dispatchEvent(new CustomEvent(ASSIGNMENT_OPEN_EVENT,
                      { detail: { tenantId: tenant.id, caseId: detail.id } }));
                  }),
                },
                // Auffälligkeit melden: Übersicht zeigen und das
                // Meldeformular dort direkt öffnen (wie der Button
                // oben im Meldungs-Abschnitt).
                auffaelligkeit: {
                  label: 'Auffälligkeit melden', icon: 'observation',
                  run: () => goToTabSection('uebersicht', () => {
                    scrollToCaseSection('fall-auffaelligkeiten');
                    window.dispatchEvent(new CustomEvent(ALERT_REPORT_OPEN_EVENT,
                      { detail: { tenantId: tenant.id, caseId: detail.id } }));
                  }),
                },
              };
              const item = config[action];
              return item && <IconButton key={action} icon={item.icon}
                label={item.label} mode={buttonDisplayMode} className="ghost"
                onClick={item.run} />;
            })}
            <IconButton icon="week"
              label={`Zeitraumfilter im Verlauf, aktiv: ${historyPeriodDays ? `letzte ${historyPeriodDays} Tage` : 'alle Einträge'}`}
              visibleLabel={`Zeitraum: ${historyPeriodDays ? `${historyPeriodDays} Tage` : 'alle'}`}
              mode={buttonDisplayMode}
              className="ghost"
              onClick={() => goToTabSection('pflege', () => {
                const select = document.getElementById(
                  'history-period-filter') as HTMLSelectElement | null;
                select?.scrollIntoView({ behavior: 'smooth', block: 'center' });
                if (select && !select.disabled) {
                  select.focus({ preventScroll: true });
                }
              })} />
            {detail.status === 'aktiv' && detail.canClose
              && <IconButton icon="check" label="Fall abschließen"
                mode={buttonDisplayMode} className="cases-close-action"
                onClick={() => goToTabSection('stammdaten', () => {
                  scrollToCaseSection('fall-stammdaten');
                  window.dispatchEvent(new CustomEvent(CASE_CLOSE_OPEN_EVENT,
                    { detail: { tenantId: tenant.id, caseId: detail.id } }));
                })} />}
          </nav>
          {pendingHistorySwitch && <div className="cases-history-switch"
            role="alert">
            <p>Im Verlauf ist bereits „{pendingHistorySwitch.openLabel}“
              geöffnet. {pendingHistorySwitch.canSwitch
                ? `Beim Wechsel zu „${pendingHistorySwitch.targetLabel}“ wird der ungespeicherte Entwurf verworfen.`
                : `Ein Wechsel zu „${pendingHistorySwitch.targetLabel}“ ist gerade nicht möglich, der Entwurf bleibt erhalten.`}</p>
            <div className="cases-history-switch-actions">
              <button ref={historySwitchKeepRef} type="button" className="ghost"
                onClick={() => {
                  setPendingHistorySwitch(null);
                  cancelHistorySwitch();
                }}>Entwurf behalten</button>
              {pendingHistorySwitch.canSwitch && <button type="button"
                onClick={() => setPendingHistorySwitch(
                  confirmHistorySwitch(pendingHistorySwitch))}>
                Entwurf verwerfen und zu {pendingHistorySwitch.targetLabel} wechseln
              </button>}
            </div>
          </div>}
        </div>
        <div className="cases-tabs" role="tablist" aria-label="Bereiche der Fallakte">
          {visibleCaseTabs.map(tab => <button key={tab.key} type="button" role="tab"
            id={`fall-tab-${tab.key}`} aria-selected={activeTab === tab.key}
            aria-controls={`fall-panel-${tab.key}`}
            tabIndex={activeTab === tab.key ? 0 : -1}
            className={activeTab === tab.key ? 'is-active' : ''}
            onClick={() => activateTab(tab.key)}
            onKeyDown={event => {
              const next = nextCaseTabKey(tab.key, event.key, visibleCaseTabKeys);
              if (!next) return;
              event.preventDefault();
              if (activateTab(next)) {
                document.getElementById(`fall-tab-${next}`)?.focus();
              }
            }}>{tab.label}</button>)}
        </div>
        <div role="tabpanel" id="fall-panel-uebersicht"
          aria-labelledby="fall-tab-uebersicht"
          className="cases-tabpanel cases-tabpanel--uebersicht"
          hidden={activeTab !== 'uebersicht'}>
        {/* Status/Phase/Verantwortlich/Platz/Gewicht stehen im
            Kartenkopf (#162) und werden hier nicht dupliziert;
            die Übersicht zeigt die Auffälligkeiten. */}
        {/* Designreferenz #162: Verlauf/Auffälligkeiten links,
            rechte Spalte Gewicht/Medikation/nächste Schritte.
            Nur echte Detaildaten und Links in die bestehenden
            Tabs, keine neue Fachlogik, keine Fake-Werte. */}
        <div className="cases-overview-layout">
          <div className="cases-overview-main">
            {detail.id === detailCaseId && renderHistory(detail.id, detail.status === 'abgeschlossen', 'uebersicht', detail.weightGrams !== null ? { occurredAt: detail.intakeAt, weightGrams: detail.weightGrams } : null)}
          </div>
          <aside className="cases-overview-side"
            aria-label={canViewMedicationOverview(roles)
              ? 'Gewicht, Medikation und nächste Schritte'
              : 'Gewicht und nächste Schritte'}>
            <section className="cases-side-card" aria-label="Gewicht">
              <h3>Gewicht</h3>
              {(detail.latestWeightGrams ?? detail.weightGrams) !== null
                ? <p><strong>{detail.latestWeightGrams ?? detail.weightGrams} g</strong>
                    {detail.latestWeightAt
                      ? ` · ${formatDate(detail.latestWeightAt)}` : ' · bei Aufnahme'}</p>
                : <p>Noch kein Gewicht erfasst.</p>}
              <IconButton icon="weight" label="Gewichtskurve im Pflege-Tab"
                mode={buttonDisplayMode} className="ghost"
                onClick={() => goToTabSection('pflege', () =>
                  scrollToCaseSection('fall-verlauf'))} />
            </section>
            {canViewMedicationOverview(roles)
              && <section className="cases-side-card" aria-label="Medikation">
              <h3>Medikation</h3>
              {/* Echte Zusammenfassung (#162): aktuell wirksame
                  Anordnungen mit Dosierung aus derselben
                  API-Antwort wie der Medikation-Tab, keine
                  reine Navigations-Attrappe. */}
              <MedicationOverviewSummary overview={medicationOverview}
                tenantId={tenant.id} caseId={detail.id} />
              <IconButton icon="medication" label="Medikation öffnen"
                mode={buttonDisplayMode} className="ghost"
                onClick={() => goToTabSection('medikation', () =>
                  scrollToCaseSection('fall-medikation'))} />
            </section>}
            <section className="cases-side-card" aria-label="Nächste Schritte">
              <h3>Nächste Schritte</h3>
              {detail.status === 'abgeschlossen'
                ? <p>Fall abgeschlossen{detail.closureLabel ? ` · ${detail.closureLabel}` : ''}. Keine weiteren Schritte.</p>
                : !detail.assignment
                  ? <p>Fall ist nicht zugewiesen. Zuweisung in den Stammdaten festlegen.</p>
                  : detail.releaseRequestedAt
                    ? <p>Auswilderung markiert. Abschluss durch die Station steht aus.</p>
                    : roles.includes('tierarzt') && !roles.some(role =>
                        ['admin', 'stationsleitung', 'stationspersonal',
                          'innenpaeppler', 'aussenpaeppler'].includes(role))
                      ? <p>Beobachtung im Pflege-Tab dokumentieren, Medikation im Medikation-Tab prüfen.</p>
                      : roles.includes('labor') && !roles.some(role =>
                          ['admin', 'stationsleitung', 'stationspersonal',
                            'innenpaeppler', 'aussenpaeppler', 'tierarzt'].includes(role))
                        ? <p>Proben in der Laboransicht bearbeiten.</p>
                        : <p>Pflege im Pflege-Tab dokumentieren, Auffälligkeiten hier in der Übersicht melden.</p>}
            </section>
          </aside>
        </div>
        {/* Boxenetikett nur über die Schnellaktion oben (#185):
            Felder und Druckvorschau öffnen als Overlay, statt die
            Übersicht dauerhaft mit Button oder Vorschau zu füllen. */}
        {labelOpen && <FormSheet open title="Boxenetikett – Druckvorschau"
          subtitle="Das Etikett enthält nur die Angaben unten und den QR-Code. Name und Warnung/Hinweise werden nicht gespeichert. Die Größe wirkt auf Vorschau und Druck; ein Drucker wird nicht erkannt."
          dirty={labelSnapshot !== '' && labelSnapshot !== JSON.stringify(
            [labelName, labelHints, labelSize, copies])}
          buttonDisplayMode={buttonDisplayMode}
          onClose={() => setLabelOpen(false)}>
        <div className="cases-label-block">
        <div className="cases-label-fields">
          <label htmlFor="cases-label-name">Name des Igels
            <input id="cases-label-name" maxLength={80} value={labelName}
              onChange={event => setLabelName(event.target.value)} /></label>
          <label htmlFor="cases-label-hints">Warnung/Hinweise (optional)
            <textarea id="cases-label-hints" rows={2} maxLength={120} value={labelHints}
              onChange={event => setLabelHints(event.target.value)} /></label>
          <label htmlFor="cases-label-size">Etikettengröße
            <select id="cases-label-size" value={labelSize}
              onChange={event => {
                if (isLabelSize(event.target.value)) setLabelSize(event.target.value);
              }}>
              {LABEL_SIZES.map(size =>
                <option key={size.key} value={size.key}>{size.label}</option>)}
            </select></label>
          <label htmlFor="cases-label-copies">Anzahl Etiketten
            <select id="cases-label-copies" value={copies}
              onChange={event => setCopies(event.target.value)}>
              {Array.from({ length: 8 }, (_, index) => String(index + 1))
                .map(count => <option key={count} value={count}>{count}</option>)}
            </select></label>
        </div>
        <div className={`cases-label-preview cases-label-preview--${labelSize}`}
          aria-label="Druckvorschau Boxenetikett">
          {Array.from({ length: Number(copies) }, (_, index) =>
            <article className="cases-print-label" key={index}>
              <div className="cases-print-details">
                <strong>{detail.caseNumber}</strong>
                <span className="cases-label-name">{labelName.trim() || 'Igel'}</span>
                <span>Box/Platz: {detail.assignment?.placeName ?? 'Kein Platz zugewiesen'}</span>
                <span>Aufnahme: {formatDate(detail.intakeAt)}</span>
                {(detail.latestWeightGrams ?? detail.weightGrams) !== null
                  && <span>Gewicht: {detail.latestWeightGrams ?? detail.weightGrams} g
                    {detail.latestWeightAt
                      ? ` (${formatDate(detail.latestWeightAt)})` : ' (Aufnahme)'}</span>}
              </div>
              {qrImage
                ? <img className="cases-label-qr" src={qrImage} alt="QR-Code zur Fallakte" />
                : <span className="cases-label-qr-placeholder"
                    role={qrError ? 'alert' : 'status'}>
                    {qrError || 'QR-Code wird erstellt …'}</span>}
              {detail.condition?.trim()
                && <span className="cases-label-hints">Zustand: {detail.condition.trim()}</span>}
              {labelHints.trim()
                && <span className="cases-label-hints">Warnung: {labelHints.trim()}</span>}
            </article>)}
        </div>
        {!qrImage && <p className="muted" role="status">
          {qrError ? 'Druck erst nach erfolgreicher QR-Erstellung.'
            : 'Druck wird nach der QR-Erstellung freigegeben.'}</p>}
        <div className="cases-label-actions form-sheet-actions">
          {qrError && <IconButton icon="retry" label="QR-Code erneut erstellen"
            mode={buttonDisplayMode} className="ghost"
            onClick={() => setQrAttempt(attempt => attempt + 1)} />}
          <IconButton icon="print" label="Etiketten drucken" alwaysText
            mode={buttonDisplayMode}
            onClick={() => printWithMode('cases-printing-labels')}
            disabled={!qrImage} />
          <IconButton icon="close" label="Abbrechen" mode={buttonDisplayMode}
            className="ghost form-sheet-cancel-action"
            onClick={event => {
              event.currentTarget.closest('.form-sheet')
                ?.querySelector<HTMLButtonElement>('.form-sheet-close')?.click();
            }} />
        </div>
        </div>
        </FormSheet>}
        </div>
        <div role="tabpanel" id="fall-panel-pflege"
          aria-labelledby="fall-tab-pflege"
          className="cases-tabpanel cases-tabpanel--pflege"
          hidden={activeTab !== 'pflege'}>
        {/* Aktionsleiste direkt unter der Tab-Leiste (#207): ohne
            Scrollen sichtbar, sticky beim Scrollen im Pflege-Tab,
            mobil eine horizontal scrollbare Zeile. Darstellung
            folgt der persönlichen Button-Einstellung (#180). */}
        {careEntryActions(roles, detail.status).length > 0
          && <nav className="cases-care-actions" aria-label="Pflege erfassen">
            {careEntryActions(roles, detail.status).map(type =>
              <IconButton key={type} icon={CARE_ACTION_CONFIG[type].icon}
                label={`${CARE_ACTION_CONFIG[type].label} erfassen`}
                visibleLabel={CARE_ACTION_CONFIG[type].label}
                mode={buttonDisplayMode} className="ghost"
                onClick={() => requestHistoryQuickAction(
                  tenant.id, detail.id, type, setPendingHistorySwitch)} />)}
          </nav>}
        <div id="fall-verlauf">{detail.id === detailCaseId && renderHistory(detail.id, detail.status === 'abgeschlossen', 'pflege', detail.weightGrams !== null ? { occurredAt: detail.intakeAt, weightGrams: detail.weightGrams } : null)}</div>
        </div>
        {canSeeCaseTasks && <div role="tabpanel" id="fall-panel-aufgaben"
          aria-labelledby="fall-tab-aufgaben"
          className="cases-tabpanel cases-tabpanel--aufgaben"
          hidden={activeTab !== 'aufgaben'}>
        <div id="fall-aufgaben">{detail.id === detailCaseId && (detail.status === 'abgeschlossen'
          ? <p>Dieser Fall ist abgeschlossen – es gibt keine offenen Aufgaben mehr.</p>
          : (activeTab === 'aufgaben' || caseTasksVisitedFor === detail.id)
            ? renderCaseTasks?.(detail.id) : null)}</div>
        </div>}
        <div role="tabpanel" id="fall-panel-stammdaten"
          aria-labelledby="fall-tab-stammdaten"
          className="cases-tabpanel cases-tabpanel--stammdaten"
          hidden={activeTab !== 'stammdaten'}>
        <div id="fall-zuweisung"><AssignmentSection key={`assign-${tenant.id}-${detail.id}`} tenantId={tenant.id}
          caseId={detail.id} stationId={detail.stationId} status={detail.status}
          assignment={detail.assignment} history={detail.history ?? []}
          candidates={candidates} canAssign={detail.canAssign} buttonDisplayMode={buttonDisplayMode}
          isAssignedToMe={detail.isAssignedToMe} csrfToken={csrfToken}
          onCsrfToken={onCsrfToken}
          onChanged={() => setDetailAttempt(attempt => attempt + 1)} /></div>
        <div id="fall-stammdaten"><CaseMasterDataSection key={`master-${tenant.id}-${detail.id}`} tenantId={tenant.id}
          caseId={detail.id} detail={detail} closureTypes={closureTypes}
          csrfToken={csrfToken} onCsrfToken={onCsrfToken}
          buttonDisplayMode={buttonDisplayMode}
          onChanged={() => setDetailAttempt(attempt => attempt + 1)} /></div>
        </div>
        <div role="tabpanel" id="fall-panel-medikation"
          aria-labelledby="fall-tab-medikation"
          className="cases-tabpanel cases-tabpanel--medikation"
          hidden={activeTab !== 'medikation'}>
        <div id="fall-medikation"><MedicationSection key={`${tenant.id}-${detail.id}`} tenantId={tenant.id}
          caseId={detail.id} roles={roles} csrfToken={csrfToken} onCsrfToken={onCsrfToken}
          status={detail.status} isAssignedToMe={detail.isAssignedToMe}
          assignment={detail.assignment} buttonDisplayMode={buttonDisplayMode}
          onOverviewChange={handleMedicationOverview} /></div>
        </div>
        <div role="tabpanel" id="fall-panel-behandlung"
          aria-labelledby="fall-tab-behandlung"
          className="cases-tabpanel cases-tabpanel--behandlung"
          hidden={activeTab !== 'behandlung'}>
        <div id="fall-diagnose"><ClinicalSection key={`${tenant.id}-${detail.id}`} tenantId={tenant.id}
          roles={roles} csrfToken={csrfToken} onCsrfToken={onCsrfToken}
          caseId={detail.id} status={detail.status}
          isAssignedToMe={detail.isAssignedToMe}
          buttonDisplayMode={buttonDisplayMode} /></div>
        </div>
        <div role="tabpanel" id="fall-panel-anhaenge"
          aria-labelledby="fall-tab-anhaenge"
          className="cases-tabpanel cases-tabpanel--anhaenge"
          hidden={activeTab !== 'anhaenge'}>
        <div id="fall-anhaenge">{detail.id === detailCaseId
          && renderAttachments?.(detail.id, detail.status === 'abgeschlossen')}</div>
        </div>
      </>}
    </section>
    <div className="cases-detail-head">
      <IconButton icon="list" label={caseReturnLabel(returnTo)}
        mode={buttonDisplayMode} className="ghost" onClick={closeCase} />
    </div>
  </section>;
}
