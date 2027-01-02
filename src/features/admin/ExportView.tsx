import { useState } from 'react';
import FormSheet from '../../FormSheet';
import IconButton, { type ButtonDisplayMode } from '../../IconButton';
import './admin.css';

// Export-UI (Issue #40) auf der bestehenden CSV-API aus PR #127:
// GET api/export.php?tenantId=&stationId=&from=&to=&includeFinder=
// Nur export.run (Stationsleitung/Admin), serverseitig geprüft; Labor
// erhält 403 und sieht den Einstieg nicht. Finder-Spalten nur als
// ausdrückliches Opt-in und nur mit finder.view; Standard ohne
// Finder-PII. Jeder Export wird serverseitig auditiert (fail closed).
// Kein PDF/Excel, keine neue API. Auswahl im FormSheet (Issue #176
// Scheibe 6); die Finder-Bestätigung ist ein Schritt im selben Sheet,
// kein natives dialog und kein verschachteltes Sheet.
export type ExportStation = {
  id: number; name: string; code: string; isActive?: boolean;
};
export type ExportFilters = {
  from: string; to: string; stationId: string; includeFinder: boolean;
};
export const emptyExportFilters: ExportFilters = {
  from: '', to: '', stationId: '', includeFinder: false,
};

export function buildExportQuery(tenantId: number, filters: ExportFilters): string {
  const params = new URLSearchParams({ tenantId: String(tenantId) });
  if (filters.stationId) params.set('stationId', filters.stationId);
  if (filters.from) params.set('from', filters.from);
  if (filters.to) params.set('to', filters.to);
  params.set('includeFinder', filters.includeFinder ? '1' : '0');
  return `api/export.php?${params.toString()}`;
}

export function validateExportFilters(filters: ExportFilters): string {
  for (const value of [filters.from, filters.to]) {
    if (value && !/^\d{4}-\d{2}-\d{2}$/.test(value)) {
      return 'Zeitraum ist ungültig.';
    }
  }
  if (filters.from && filters.to && filters.from > filters.to) {
    return 'Zeitraum ist ungültig (Beginn nach Ende).';
  }
  if (filters.stationId && !/^[1-9]\d*$/.test(filters.stationId)) {
    return 'Station ist ungültig.';
  }
  return '';
}

// Dateiname aus Content-Disposition der API, sonst fester Fallback.
// Nur ein einfacher Dateiname wird übernommen (keine Pfade).
export function exportFilename(contentDisposition: string | null): string {
  const match = /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(contentDisposition ?? '');
  const name = match?.[1]?.trim().split(/[\\/]/).pop() ?? '';
  return /^[\w.-]+$/.test(name) ? name : 'hogcare-faelle.csv';
}

// Datenzeilen der CSV zählen (Semikolon, Anführungszeichen, CRLF),
// damit ein leerer Export ehrlich als „keine Fälle“ gemeldet wird.
// Die API liefert bei leerem Ergebnis nur die Kopfzeile.
export function countCsvDataRows(csv: string): number {
  const text = csv.replace(/^\uFEFF/, '');
  let rows = 0;
  let inQuotes = false;
  let rowHasContent = false;
  for (let i = 0; i < text.length; i++) {
    const char = text[i];
    if (inQuotes) {
      if (char === '"') {
        if (text[i + 1] === '"') i++;
        else inQuotes = false;
      }
      continue;
    }
    if (char === '"') { inQuotes = true; rowHasContent = true; }
    else if (char === '\n') {
      if (rowHasContent) rows++;
      rowHasContent = false;
    } else if (char !== '\r') rowHasContent = true;
  }
  if (rowHasContent) rows++;
  return Math.max(0, rows - 1);
}

export function exportResultMessage(rowCount: number, includeFinder: boolean): string {
  if (rowCount === 0) {
    return 'Keine Fälle für diese Auswahl gefunden. Die CSV-Datei enthält nur die Kopfzeile.';
  }
  const cases = rowCount === 1 ? '1 Fall' : `${rowCount} Fällen`;
  return includeFinder
    ? `CSV mit ${cases} und Finder-Spalten wurde heruntergeladen. Bitte sicher aufbewahren.`
    : `CSV mit ${cases} wurde heruntergeladen.`;
}

export default function ExportView({ tenantId, stations, canFinder, buttonDisplayMode }: {
  tenantId: number; stations: ExportStation[]; canFinder: boolean;
  buttonDisplayMode?: ButtonDisplayMode;
}) {
  const [filters, setFilters] = useState<ExportFilters>(emptyExportFilters);
  const [downloading, setDownloading] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [open, setOpen] = useState(false);
  // Bestätigungsschritt im selben Sheet statt nativem dialog.
  const [confirmFinder, setConfirmFinder] = useState(false);
  const dirty = JSON.stringify(filters) !== JSON.stringify(emptyExportFilters);

  // Schließen (auch Verwerfen nach Rückfrage und Erfolg) setzt die
  // Auswahl zurück; die Erfolgs-Notice auf der Seite bleibt stehen.
  function closeSheet() {
    setOpen(false);
    setConfirmFinder(false);
    setFilters(emptyExportFilters);
    setError('');
  }

  const set = (key: 'from' | 'to' | 'stationId') =>
    (event: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) => {
      setFilters(previous => ({ ...previous, [key]: event.target.value }));
      setError(''); setNotice('');
    };

  async function download() {
    if (downloading) return;
    const problem = validateExportFilters(filters);
    if (problem) { setError(problem); return; }
    // Finder-Opt-in nie ohne ausdrückliches Recht senden; der Server
    // prüft finder.view zusätzlich und antwortet sonst mit 403.
    const active = { ...filters, includeFinder: filters.includeFinder && canFinder };
    setDownloading(true); setError(''); setNotice('');
    try {
      const response = await fetch(buildExportQuery(tenantId, active));
      if (!response.ok) {
        const body = await response.json().catch(() => ({})) as { error?: string };
        throw new Error(body.error || 'Export konnte nicht erstellt werden.');
      }
      const blob = await response.blob();
      const rowCount = countCsvDataRows(await blob.text());
      const url = URL.createObjectURL(blob);
      try {
        const link = document.createElement('a');
        link.href = url;
        link.download = exportFilename(response.headers.get('Content-Disposition'));
        document.body.appendChild(link);
        link.click();
        link.remove();
      } finally {
        URL.revokeObjectURL(url);
      }
      setNotice(exportResultMessage(rowCount, active.includeFinder));
      // Erfolg: Sheet schließt, Notice steht auf der Seite. Fehler
      // (catch) bleibt dagegen im offenen Sheet sichtbar.
      closeSheet();
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Export konnte nicht erstellt werden.');
    } finally {
      setDownloading(false);
    }
  }

  function submit(event: React.FormEvent) {
    event.preventDefault();
    if (downloading) return;
    const problem = validateExportFilters(filters);
    if (problem) { setError(problem); setNotice(''); return; }
    if (filters.includeFinder && canFinder) {
      setError(''); setNotice('');
      setConfirmFinder(true);
      return;
    }
    void download();
  }

  function resetFilters() {
    setFilters(emptyExportFilters);
    setConfirmFinder(false);
    setError(''); setNotice('');
  }

  return <section className="card admin-export">
    <h2>CSV-Export</h2>
    <p>Fälle als CSV-Datei herunterladen. Standardmäßig ohne Finder-Daten.
      Jeder Export wird im Audit-Log vermerkt. Höchstens 10.000 Fälle je
      Export; sonst bitte den Zeitraum eingrenzen.</p>
    <IconButton icon="download" className="admin-export-open"
      mode={buttonDisplayMode} label="CSV-Export" visibleLabel="CSV-Export"
      onClick={() => { setError(''); setNotice(''); setConfirmFinder(false); setOpen(true); }} />
    {notice && <p role="status">{notice}</p>}
    {open && <FormSheet open title="CSV-Export"
      subtitle="Aufnahme-Zeitraum, beide Daten einschließlich, Europe/Berlin"
      dirty={dirty} busy={downloading} buttonDisplayMode={buttonDisplayMode}
      onClose={closeSheet}>
      {confirmFinder ? <div className="admin-export-confirm">
        <h3>Mit Finder-Daten exportieren?</h3>
        <p className="admin-export-warning">Die CSV-Datei enthält dann
          Finder-Name, Fundort, Kontakt und Überbringer. Bitte nur exportieren,
          wenn diese Personendaten wirklich gebraucht werden, die Datei sicher
          aufbewahren und nicht unnötig weitergeben. Der Export wird im
          Audit-Log vermerkt.</p>
        {downloading && <p role="status">Export wird erstellt …</p>}
        {error && <p className="error" role="alert">{error}</p>}
        <div className="form-sheet-actions">
          <IconButton icon="download" mode={buttonDisplayMode} alwaysText
            label="Mit Finder-Daten herunterladen" disabled={downloading}
            onClick={() => void download()} />
          {/* Sichere Standardaktion fokussieren, damit Enter/Space nicht
              versehentlich den Export mit Finder-Daten auslöst. Abbrechen
              geht nur zurück zur Auswahl, ohne Download. */}
          <IconButton icon="close" className="ghost form-sheet-cancel-action"
            mode={buttonDisplayMode} label="Abbrechen" autoFocus
            disabled={downloading}
            onClick={() => { setError(''); setConfirmFinder(false); }} />
        </div>
      </div> : <form className="admin-export-filters" onSubmit={submit}>
        <label>Von
          <input type="date" lang="de-DE" title="Format TT.MM.JJJJ" value={filters.from} max={filters.to || undefined}
            disabled={downloading} onChange={set('from')} />
        </label>
        <label>Bis
          <input type="date" lang="de-DE" title="Format TT.MM.JJJJ" value={filters.to} min={filters.from || undefined}
            disabled={downloading} onChange={set('to')} />
        </label>
        <label>Station
          <select value={filters.stationId} disabled={downloading} onChange={set('stationId')}>
            <option value="">Alle Stationen</option>
            {stations.map(station => <option key={station.id} value={station.id}>
              {station.name} ({station.code}){station.isActive === false ? ' · Deaktiviert' : ''}
            </option>)}
          </select>
        </label>
        {canFinder && <label className="admin-export-finder admin-check-option">
          <input type="checkbox" checked={filters.includeFinder} disabled={downloading}
            onChange={event => {
              setFilters(previous => ({ ...previous, includeFinder: event.target.checked }));
              setError(''); setNotice('');
            }} />
          <span>Finder-Spalten aufnehmen (Name, Fundort, Kontakt, Überbringer).
            Nur wenn nötig: Die Datei enthält dann Personendaten.</span>
        </label>}
        {downloading && <p role="status">Export wird erstellt …</p>}
        {error && <p className="error" role="alert">{error}</p>}
        <div className="form-sheet-actions admin-sheet-actions-3">
          {/* autoFocus: Nach Abbrechen in der Finder-Bestätigung
              mountet die Auswahl neu und der Fokus landet auf der
              Primäraktion statt auf body; beim ersten Öffnen zieht
              das FormSheet den Fokus danach ins erste Eingabefeld. */}
          <IconButton type="submit" icon="download" mode={buttonDisplayMode}
            label="CSV herunterladen" visibleLabel="Herunterladen"
            autoFocus disabled={downloading} />
          <IconButton icon="reset" className="ghost" mode={buttonDisplayMode}
            label="Filter zurücksetzen" visibleLabel="Zurücksetzen"
            disabled={downloading || !dirty} onClick={resetFilters} />
          <IconButton icon="close" className="ghost form-sheet-cancel-action"
            mode={buttonDisplayMode} label="Abbrechen" disabled={downloading}
            onClick={event => {
              event.currentTarget.closest('.form-sheet')
                ?.querySelector<HTMLButtonElement>('.form-sheet-close')?.click();
            }} />
        </div>
      </form>}
    </FormSheet>}
  </section>;
}
