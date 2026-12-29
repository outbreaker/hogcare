// History-Eigentum des Formular-Overlays (Issue #176): Nur der
// eigene Marker darf per history.back() konsumiert werden. Hat die
// Parent-Navigation den Eintrag schon ersetzt oder liegt ein anderer
// Eintrag oben, wuerde ein back() eine fremde Navigation ausloesen.

export function formSheetMarker(state) {
  if (!state || typeof state !== 'object') return null;
  return typeof state.hogcareFormSheet === 'string' && state.hogcareFormSheet
    ? state.hogcareFormSheet : null;
}

export function isOwnFormSheetEntry(state, marker) {
  return Boolean(marker) && formSheetMarker(state) === marker;
}

// Toter Eintrag: Marker im History-State, aber kein offenes Formular
// (Browser-Vorwaerts nach programmatischem Schliessen). Er darf die
// App nicht desynchronisieren und wird per back() wieder verlassen.
export function isDeadFormSheetEntry(state, sheetOpen) {
  return !sheetOpen && formSheetMarker(state) !== null;
}
