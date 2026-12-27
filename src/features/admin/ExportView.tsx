import { useEffect, useRef, useState } from 'react';
import './admin.css';

// Export-UI (Issue #40) auf der bestehenden CSV-API aus PR #127:
// GET api/export.php?tenantId=&stationId=&from=&to=&includeFinder=
// Nur export.run (Stationsleitung/Admin), serverseitig geprüft; Labor
// erhält 403 und sieht den Einstieg nicht. Finder-Spalten nur als
// ausdrückliches Opt-in und nur mit finder.view; Standard ohne
// Finder-PII. Jeder Export wird serverseitig auditiert (fail closed).
// Kein PDF/Excel, keine neue API.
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

export default function ExportView({ tenantId, stations, canFinder }: {
  tenantId: number; stations: ExportStation[]; canFinder: boolean;
}) {
  const [filters, setFilters] = useState<ExportFilters>(emptyExportFilters);
  const [downloading, setDownloading] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [confirmFinder, setConfirmFinder] = useState(false);
  const dialogRef = useRef<HTMLDialogElement>(null);
  const cancelButtonRef = useRef<HTMLButtonElement>(null);

  useEffect(() => {
    if (confirmFinder) {
      dialogRef.current?.showModal();
      // Sichere Standardaktion fokussieren, damit Enter/Space nicht
      // versehentlich den Export mit Finder-Daten auslöst.
      cancelButtonRef.current?.focus();
    } else if (dialogRef.current?.open) {
      dialogRef.current.close();
    }
  }, [confirmFinder]);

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
    setError(''); setNotice('');
  }

  return <section className="card admin-export">
    <h2>CSV-Export</h2>
    <p>Fälle als CSV-Datei herunterladen (Aufnahme-Zeitraum, beide Daten
      einschließlich, Europe/Berlin). Standardmäßig ohne Finder-Daten.
      Jeder Export wird im Audit-Log vermerkt. Höchstens 10.000 Fälle je
      Export; sonst bitte den Zeitraum eingrenzen.</p>
    <form className="admin-export-filters" onSubmit={submit}>
      <label>Von
        <input type="date" lang="de-DE" title="Format TT.MM.JJJJ" value={filters.from} max={filters.to || undefined}
          onChange={set('from')} />
      </label>
      <label>Bis
        <input type="date" lang="de-DE" title="Format TT.MM.JJJJ" value={filters.to} min={filters.from || undefined}
          onChange={set('to')} />
      </label>
      <label>Station
        <select value={filters.stationId} onChange={set('stationId')}>
          <option value="">Alle Stationen</option>
          {stations.map(station => <option key={station.id} value={station.id}>
            {station.name} ({station.code}){station.isActive === false ? ' · Deaktiviert' : ''}
          </option>)}
        </select>
      </label>
      {canFinder && <label className="admin-export-finder">
        <input type="checkbox" checked={filters.includeFinder}
          onChange={event => {
            setFilters(previous => ({ ...previous, includeFinder: event.target.checked }));
            setError(''); setNotice('');
          }} />
        <span>Finder-Spalten aufnehmen (Name, Fundort, Kontakt, Überbringer).
          Nur wenn nötig: Die Datei enthält dann Personendaten.</span>
      </label>}
      <div className="admin-export-actions">
        <button type="submit" disabled={downloading}>
          {downloading ? 'Export wird erstellt …' : 'CSV herunterladen'}
        </button>
        <button type="button" onClick={resetFilters} disabled={downloading}>
          Filter zurücksetzen
        </button>
      </div>
    </form>
    {downloading && <p role="status">Export wird erstellt …</p>}
    {error && <p role="alert">{error}</p>}
    {notice && <p role="status">{notice}</p>}
    {confirmFinder && <dialog ref={dialogRef} className="admin-dialog"
      aria-labelledby="admin-export-dialog-title"
      aria-describedby="admin-export-dialog-description"
      onCancel={event => { event.preventDefault(); setConfirmFinder(false); }}
      onClose={() => setConfirmFinder(false)}>
      <h2 id="admin-export-dialog-title">Mit Finder-Daten exportieren?</h2>
      <p id="admin-export-dialog-description">Die CSV-Datei enthält dann
        Finder-Name, Fundort, Kontakt und Überbringer. Bitte nur exportieren,
        wenn diese Personendaten wirklich gebraucht werden, die Datei sicher
        aufbewahren und nicht unnötig weitergeben. Der Export wird im
        Audit-Log vermerkt.</p>
      <div className="admin-actions">
        <button type="button" ref={cancelButtonRef}
          onClick={() => setConfirmFinder(false)}>
          Abbrechen
        </button>
        <button type="button" disabled={downloading}
          onClick={() => { setConfirmFinder(false); void download(); }}>
          Mit Finder-Daten herunterladen
        </button>
      </div>
    </dialog>}
  </section>;
}
