// Navigation Fallliste/Tagesliste <-> Fallakte (Issue #130).
// Reine Logik ohne DOM, damit sie in tests/case-navigation.mjs
// direkt geprüft werden kann. Die Fallakte ist eine eigene Ansicht;
// das Rückkehrziel (Fallliste oder Tagesliste) wird beim Öffnen
// festgehalten und im Browser-History-State mitgeführt, damit
// Browser-Zurück/Vorwärts dieselbe Ansicht wiederherstellt.

export const CASE_RETURN_VIEWS = ['faelle', 'tagesliste', 'uebersicht'];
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
