// Navigation Fallliste/Tagesliste <-> Fallakte (Issue #130).
// Reine Logik ohne DOM, damit sie in tests/case-navigation.mjs
// direkt geprüft werden kann. Die Fallakte ist eine eigene Ansicht;
// das Rückkehrziel (Fallliste oder Tagesliste) wird beim Öffnen
// festgehalten und im Browser-History-State mitgeführt, damit
// Browser-Zurück/Vorwärts dieselbe Ansicht wiederherstellt.

export const CASE_RETURN_VIEWS = ['faelle', 'tagesliste', 'uebersicht'];
// Pflege-Aktionsleiste (CasesView) öffnet das Verlauf-Formular
// (HistoryView) per Event; Name nur hier, damit beide Seiten
// nicht auseinanderlaufen (#207).
export const HISTORY_OPEN_EVENT = 'hogcare:case-history-open';
// Schnellaktion im Kartenkopf (CasesView) öffnet das Meldeformular
// (CaseAlerts in der Übersicht) per Event, gleiche Referenzlogik.
export const ALERT_REPORT_OPEN_EVENT = 'hogcare:case-alert-report-open';
// Schnellaktion „Gabe dokumentieren“ (Päppler-Startansicht #168)
// öffnet das Gabe-Formular (MedicationSection, Medikation-Tab)
// per Event, gleiche Referenzlogik (Copilot #231).
export const MEDICATION_EVENT_OPEN_EVENT = 'hogcare:case-medication-event-open';
// Schnellaktion „Ablehnung melden“ (Päppler-Startansicht #168)
// öffnet das Ablehnungs-Formular (AssignmentSection,
// Stammdaten-Tab) per Event, gleiche Referenzlogik (Copilot #231).
export const ASSIGNMENT_DECLINE_OPEN_EVENT = 'hogcare:case-assignment-decline-open';
// Menüband „Fall abschließen“ (CasesView) öffnet das Abschluss-
// Formular (CaseMasterDataSection, Stammdaten-Tab) per Event (#162).
export const CASE_CLOSE_OPEN_EVENT = 'hogcare:case-close-open';
export const CASE_REOPEN_OPEN_EVENT = 'hogcare:case-reopen-open';
// Verlauf (HistoryView) meldet den aktiven Zeitraum, damit das
// Menüband im Kartenkopf ihn schon vor dem Pflege-Tab zeigt (#162).
export const HISTORY_PERIOD_EVENT = 'hogcare:case-history-period';
// Erfolgsseite der Fallaufnahme (#169) öffnet die bestehende
// Boxenetikett-Druckvorschau in der Fallakte, keine zweite
// Etikett-Logik in der Aufnahme.
export const CASE_LABEL_OPEN_EVENT = 'hogcare:case-label-open';
export const INTAKE_RETURN_VIEWS = ['faelle', 'uebersicht'];

export function caseReturnLabel(returnTo) {
  return returnTo === 'tagesliste' ? 'Zurück zur Tagesliste'
    : returnTo === 'uebersicht' ? 'Zurück zur Übersicht' : 'Zurück zur Fallliste';
}

/**
 * Vorherige/nächste Akte in der aktuellen (serverseitig gefilterten
 * und damit nur sichtbare Fälle enthaltenden) Falllistenreihenfolge.
 * Nur beim Öffnen aus der Fallliste ist diese Reihenfolge die
 * Ausgangsreihenfolge. Die Tagesliste besteht dagegen aus mehreren
 * Bereichen (Aufgaben, Fütterung, Meldungen) ohne eine gemeinsame
 * Aktenreihenfolge; dort bleiben die Pfeile deaktiviert, statt die
 * unabhängige Fallliste als Tageslistenreihenfolge auszugeben.
 * Steht die offene Akte nicht in der Fallliste, gibt es ebenfalls
 * keine Nachbarn statt einer geratenen Reihenfolge.
 */
export function caseListNeighbors(cases, caseId, returnTo = 'faelle') {
  if (returnTo !== 'faelle') return { index: -1, previous: null, next: null };
  const index = cases.findIndex(item => item.id === caseId);
  if (index < 0) return { index: -1, previous: null, next: null };
  return {
    index,
    previous: index > 0 ? cases[index - 1] : null,
    next: index < cases.length - 1 ? cases[index + 1] : null,
  };
}

/** History-State validieren; alles andere ist kein Fallakten-State. */
export function parseCaseHistoryState(state) {
  const target = state && typeof state === 'object' ? state.hogcareCase : null;
  if (!target || typeof target !== 'object') return null;
  const { tenantId, caseId } = target;
  if (!Number.isInteger(tenantId) || tenantId < 1) return null;
  if (!Number.isInteger(caseId) || caseId < 1) return null;
  if (!CASE_RETURN_VIEWS.includes(target.returnTo)) return null;
  return { tenantId, caseId, returnTo: target.returnTo };
}

export function caseHistoryState(tenantId, caseId, returnTo) {
  return { hogcareCase: { tenantId, caseId, returnTo } };
}

/**
 * Liegt der eigene Fallakten-Eintrag oben? Nur dann darf die
 * Parent-Navigation ihn per history.back() konsumieren. Liegt ein
 * Formular-Overlay (#176) darueber oder hat eine andere Navigation
 * den Eintrag ersetzt, wuerde back() den falschen Eintrag treffen.
 */
export function isCurrentCaseHistoryEntry(state, target) {
  if (!target || (state && typeof state === 'object' && 'hogcareFormSheet' in state)) {
    return false;
  }
  const current = parseCaseHistoryState(state);
  return Boolean(current && current.tenantId === target.tenantId
    && current.caseId === target.caseId && current.returnTo === target.returnTo);
}

/**
 * popstate auswerten: State mit Fall -> Akte öffnen (Vorwärts),
 * State ohne Fall bei offener Akte -> zum Rückkehrziel schließen
 * (Zurück), sonst nichts tun.
 */
export function resolveCasePopState(state, currentTarget, currentTenantId) {
  const target = parseCaseHistoryState(state);
  // State eines anderen Vereins (z. B. nach Vereinswechsel per
  // Browser-Vorwärts erreicht) niemals öffnen: die Fall-ID gilt nur
  // innerhalb ihres Vereins.
  if (target && target.tenantId !== currentTenantId) return { action: 'none' };
  if (target) return { action: 'open', target };
  if (currentTarget) return { action: 'close', returnTo: currentTarget.returnTo };
  return { action: 'none' };
}

/**
 * Scroll-Wiederherstellung nach Rückkehr aus der Fallakte: erst
 * scrollen, wenn das Dokument hoch genug für die Zielposition ist
 * (Tagesliste lädt asynchron), höchstens ~3 s warten.
 */
export const SCROLL_RESTORE_TIMEOUT_MS = 3000;
export function scrollRestoreStep({ savedY, documentHeight, viewportHeight, elapsedMs }) {
  if (documentHeight - viewportHeight >= savedY - 2) return 'scroll';
  return elapsedMs >= SCROLL_RESTORE_TIMEOUT_MS ? 'give-up' : 'wait';
}

/**
 * Beim Wiederöffnen per Browser-Vorwärts (popstate) die aktuelle
 * Scrollposition der Ausgangsansicht sichern, damit das nächste
 * Zurück dorthin zurückführt statt an den Seitenanfang. Ist die
 * Akte schon offen (Vorwärts zwischen zwei Akten), bleibt die
 * früher gesicherte Position maßgeblich.
 */
export function scrollToSaveOnPopOpen(currentTarget, target, scrollY) {
  if (currentTarget || !target) return null;
  return { view: target.returnTo, y: scrollY };
}

/** Fallaufnahme als eigene Formularseite (Issue #144). */
export function intakeReturnLabel(returnTo) {
  return returnTo === 'uebersicht' ? 'Zurück zur Übersicht' : 'Zurück zur Fallliste';
}
export function parseIntakeHistoryState(state) {
  const target = state && typeof state === 'object' ? state.hogcareIntake : null;
  if (!target || typeof target !== 'object') return null;
  const { tenantId, returnTo } = target;
  if (!Number.isInteger(tenantId) || tenantId < 1) return null;
  if (!INTAKE_RETURN_VIEWS.includes(returnTo)) return null;
  return { tenantId, returnTo };
}
export function intakeHistoryState(tenantId, returnTo) {
  return { hogcareIntake: { tenantId, returnTo } };
}

/** Wie isCurrentCaseHistoryEntry, fuer den Aufnahme-Eintrag. */
export function isCurrentIntakeHistoryEntry(state, target) {
  if (!target || (state && typeof state === 'object' && 'hogcareFormSheet' in state)) {
    return false;
  }
  const current = parseIntakeHistoryState(state);
  return Boolean(current && current.tenantId === target.tenantId
    && current.returnTo === target.returnTo);
}
export function resolveIntakePopState(state, currentTarget, currentTenantId) {
  const target = parseIntakeHistoryState(state);
  if (target && target.tenantId !== currentTenantId) return { action: 'none' };
  if (target) return { action: 'open', target };
  if (currentTarget) return { action: 'close', returnTo: currentTarget.returnTo };
  return { action: 'none' };
}

/**
 * Tabs der Fallakte (Issue #185, Pflege-Tab #207). Reine Logik ohne DOM:
 * Verein, Akte und aktiver Tab stehen dauerhaft als
 * #tenant=<id>&case=<id>&tab=<key> im URL-Hash, damit ein Reload
 * dieselbe Akte im selben Tab wieder öffnet statt auf die
 * Haupt-Übersicht zu fallen. Ungültiger/fehlender Tab gilt als
 * Übersicht. Keine Chips/Badges an den Tabs.
 */
export const CASE_TABS = [
  { key: 'uebersicht', label: 'Übersicht' },
  // Pflege bewusst weit vorne (#207): tägliche Arbeit der Päppler.
  { key: 'pflege', label: 'Pflege' },
  // Aufgaben genau dieser Akte (Tageslisten-Logik, #163).
  { key: 'aufgaben', label: 'Aufgaben' },
  { key: 'stammdaten', label: 'Stammdaten' },
  { key: 'medikation', label: 'Medikation' },
  { key: 'behandlung', label: 'Behandlung' },
  // Fotos/Dokumente der Akte (#29).
  { key: 'anhaenge', label: 'Anhänge' },
];
export const CASE_TAB_KEYS = CASE_TABS.map(tab => tab.key);
export const DEFAULT_CASE_TAB = 'uebersicht';

export function parseCaseTab(hash) {
  const params = new URLSearchParams(String(hash ?? '').replace(/^#/, ''));
  const tab = params.get('tab');
  return CASE_TAB_KEYS.includes(tab) ? tab : DEFAULT_CASE_TAB;
}

/** Hash mit gesetztem Tab; vorhandene Parameter bleiben erhalten. */
export function caseTabHash(hash, tab) {
  const params = new URLSearchParams(String(hash ?? '').replace(/^#/, ''));
  params.set('tab', CASE_TAB_KEYS.includes(tab) ? tab : DEFAULT_CASE_TAB);
  return `#${params.toString()}`;
}

/**
 * Kanonischer Fallakten-Hash mit Verein, Akte und Tab. Genau
 * diese Form schreibt die App beim Öffnen, Tabwechsel und
 * Nachbarwechsel; der Fall-Link-Loader liest sie beim Reload.
 */
export function caseHash(tenantId, caseId, tab) {
  const params = new URLSearchParams({
    tenant: String(tenantId),
    case: String(caseId),
    tab: CASE_TAB_KEYS.includes(tab) ? tab : DEFAULT_CASE_TAB,
  });
  return `#${params.toString()}`;
}

/**
 * Nur der Tab-Parameter als Hash-Suffix ('' ohne gültigen Tab).
 * Übergabeform für den Etikett-/Deep-Link-Flow: Er konsumiert den
 * eingehenden Hash-Eintrag und übergibt den Tab explizit an
 * openCase, das daraus den kanonischen caseHash schreibt.
 */
export function caseTabHashSuffix(hash) {
  const params = new URLSearchParams(String(hash ?? '').replace(/^#/, ''));
  const tab = params.get('tab');
  return CASE_TAB_KEYS.includes(tab) ? `#tab=${tab}` : '';
}

/**
 * Tab-Suffix nur aus einem echten Deep-Link auf genau diese Akte
 * (#tenant=…&case=…&tab=…). Ein veralteter #tab=…-Hash aus der
 * Liste (nach Rückkehr aus einer Akte) wird beim Öffnen der
 * nächsten Akte nicht geerbt; Nachbar-Akten behalten den Tab
 * dagegen aus dem kanonischen Hash der offenen Akte.
 */
export function deepLinkCaseTabHashSuffix(hash, tenantId, caseId) {
  const params = new URLSearchParams(String(hash ?? '').replace(/^#/, ''));
  if (Number(params.get('tenant')) !== tenantId
    || Number(params.get('case')) !== caseId) return '';
  return caseTabHashSuffix(hash);
}

/**
 * Tastatur im Tablist (ARIA Authoring Practices, automatische
 * Aktivierung): Pfeile wechseln mit Umlauf, Home/End ans
 * erste/letzte Tab. Andere Tasten: null (kein Eingriff).
 */
export function nextCaseTabKey(current, key, keys = CASE_TAB_KEYS) {
  const visible = keys.filter(tabKey => CASE_TAB_KEYS.includes(tabKey));
  const list = visible.length > 0 ? visible : CASE_TAB_KEYS;
  const index = list.indexOf(current);
  const from = index < 0 ? 0 : index;
  if (key === 'Home') return list[0];
  if (key === 'End') return list[list.length - 1];
  if (key === 'ArrowRight' || key === 'ArrowDown') {
    return list[(from + 1) % list.length];
  }
  if (key === 'ArrowLeft' || key === 'ArrowUp') {
    return list[(from - 1 + list.length) % list.length];
  }
  return null;
}
