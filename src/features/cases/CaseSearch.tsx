import { useEffect, useId, useRef, useState } from 'react';
import FormSheet from '../../FormSheet';
import IconButton, { type ButtonDisplayMode } from '../../IconButton';
import { formatGermanDateTime } from '../../date-time';
import './case-search.css';

// Fall öffnen (#179): Live-Suche in der Übersicht. PC/Tablet Overlay,
// Smartphone eigene Seite (FormSheet-Muster #176). Vorschläge kommen
// serverseitig berechtigt; Findername liefert die API nur mit
// finder.view oder bei eigener Päppler-Zuweisung, Labor nie.
// Labor allein öffnet keine Fallakte,
// sondern die Laboransicht zur sichtbaren Probe.
export type CaseSuggestion = {
  id: number; caseNumber: string; animalName: string | null;
  status: string; statusLabel: string; phaseLabel: string;
  stationName: string; placeName: string | null; responsibleName: string | null;
  intakeAt: string; labSampleId: number | null; canOpenCase: boolean; finderName?: string | null;
};

export default function CaseSearch({ open, tenantId, canFinder, csrfToken, onCsrfToken,
  onClose, onOpenCase, onOpenLab, buttonDisplayMode }: {
  open: boolean; tenantId: number; canFinder: boolean;
  buttonDisplayMode?: ButtonDisplayMode;
  csrfToken: string; onCsrfToken: (token: string) => void;
  onClose: () => void; onOpenCase: (caseId: number) => void;
  onOpenLab: (sampleId: number) => void;
}) {
  const [query, setQuery] = useState('');
  const [results, setResults] = useState<CaseSuggestion[]>([]);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');
  const [searched, setSearched] = useState(false);
  const [activeIndex, setActiveIndex] = useState(-1);
  const seqRef = useRef(0);
  const openingRef = useRef(false);
  const listId = useId();
  const inputId = useId();

  useEffect(() => {
    if (!open) return;
    setQuery(''); setResults([]); setError(''); setSearched(false);
    setActiveIndex(-1); openingRef.current = false;
  }, [open, tenantId]);

  useEffect(() => {
    if (!open) return;
    const trimmed = query.trim();
    const seq = ++seqRef.current;
    if (trimmed === '') {
      setResults([]); setLoading(false); setError(''); setSearched(false);
      setActiveIndex(-1);
      return;
    }
    setLoading(true); setError('');
    const controller = new AbortController();
    const timer = window.setTimeout(() => {
      // POST statt GET: Suchbegriff (ggf. Findername) nie in der URL,
      // damit er nicht in Server-Logs oder Browser-Verlauf landet.
      const request = (token: string) => fetch('api/case-assignments.php', {
        method: 'POST', signal: controller.signal,
        headers: { 'Content-Type': 'application/json', 'X-HogCare-Request': '1',
          'X-CSRF-Token': token },
        body: JSON.stringify({ tenantId, action: 'searchCases', q: trimmed }),
      });
      (async () => {
        let response = await request(csrfToken);
        let data = await response.json().catch(() => ({}));
        if (response.status === 403 && data.code === 'csrf_invalid') {
          const me = await fetch('api/me.php', { signal: controller.signal });
          const fresh = await me.json().catch(() => ({}));
          if (me.ok && fresh.csrfToken) {
            onCsrfToken(fresh.csrfToken);
            response = await request(fresh.csrfToken);
            data = await response.json().catch(() => ({}));
          }
        }
        if (!response.ok) throw new Error(data.error || 'Die Suche ist fehlgeschlagen. Bitte erneut versuchen.');
        return data.suggestions as CaseSuggestion[];
      })()
        .then(suggestions => {
          if (seqRef.current !== seq) return;
          setResults(Array.isArray(suggestions) ? suggestions : []);
          setSearched(true); setActiveIndex(-1);
        })
        .catch(fetchError => {
          if (seqRef.current !== seq || controller.signal.aborted) return;
          setResults([]); setSearched(true);
          setError(fetchError instanceof Error ? fetchError.message
            : 'Die Suche ist fehlgeschlagen. Bitte erneut versuchen.');
        })
        .finally(() => { if (seqRef.current === seq) setLoading(false); });
    }, 200);
    return () => { window.clearTimeout(timer); controller.abort(); };
  }, [open, query, tenantId, csrfToken, onCsrfToken]);

  function choose(suggestion: CaseSuggestion) {
    if (openingRef.current || loading) return;
    openingRef.current = true;
    seqRef.current += 1;
    // Pro Vorschlag (Backend): Labor+Paeppler sieht per Labor-Fenster
    // auch fremde Faelle, deren Akte aber nicht oeffnen (sonst 404).
    if (suggestion.canOpenCase) onOpenCase(suggestion.id);
    else if (suggestion.labSampleId !== null) onOpenLab(suggestion.labSampleId);
    else openingRef.current = false;
  }

  function onKeyDown(event: React.KeyboardEvent<HTMLInputElement>) {
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      event.preventDefault();
      if (results.length === 0) return;
      setActiveIndex(current => event.key === 'ArrowDown'
        ? (current + 1) % results.length
        : (current <= 0 ? results.length - 1 : current - 1));
    } else if (event.key === 'Enter' && activeIndex >= 0 && results[activeIndex]) {
      event.preventDefault(); choose(results[activeIndex]);
    }
    // Escape schließt über FormSheet.
  }

  const trimmed = query.trim();
  return <FormSheet open={open} title="Fall öffnen" dirty={false} onClose={onClose}
    buttonDisplayMode={buttonDisplayMode}
    subtitle={canFinder
      ? 'Nach Fallnummer, Tiername oder Findername suchen.'
      : 'Nach Fallnummer oder Tiername suchen.'}>
    <div className="case-search">
      <label htmlFor={inputId}>Fallnummer, Tiername{canFinder ? ' oder Findername' : ''}</label>
      <input id={inputId} type="search" autoComplete="off" value={query}
        placeholder="z. B. 7, 0007 oder Tiername"
        role="combobox" aria-expanded={results.length > 0}
        aria-controls={results.length > 0 ? listId : undefined} aria-autocomplete="list"
        aria-activedescendant={activeIndex >= 0 ? `${listId}-${activeIndex}` : undefined}
        onChange={event => { setQuery(event.target.value); setResults([]); setActiveIndex(-1); setSearched(false); }} onKeyDown={onKeyDown} />
      {trimmed === '' && <p className="case-search-hint">
        Bitte Fallnummer oder Name eingeben – Vorschläge erscheinen beim Tippen.</p>}
      {loading && <p role="status">Suche läuft …</p>}
      {error && <p className="error" role="alert">{error}</p>}
      {!loading && !error && searched && results.length === 0 &&
        <p role="status">Kein sichtbarer Fall zu „{trimmed}“ gefunden.</p>}
      {results.length > 0 && <ul id={listId} role="listbox" aria-label="Fallvorschläge"
        className="case-search-results">
        {results.map((suggestion, index) => {
          const disabled = loading || (!suggestion.canOpenCase && suggestion.labSampleId === null);
          return <li key={suggestion.id} id={`${listId}-${index}`} role="option"
            aria-selected={index === activeIndex}>
            <button type="button" tabIndex={-1} disabled={disabled}
              className={index === activeIndex ? 'case-search-result active' : 'case-search-result'}
              onMouseEnter={() => setActiveIndex(index)}
              onClick={() => choose(suggestion)}>
              <strong>{suggestion.caseNumber}
                {suggestion.animalName ? ` · ${suggestion.animalName}` : ''}</strong>
              <span>{suggestion.statusLabel} · {suggestion.phaseLabel} · {suggestion.stationName}
                {suggestion.placeName ? ` · Platz: ${suggestion.placeName}` : ''}
                {suggestion.responsibleName ? ` · ${suggestion.responsibleName}` : ' · Nicht zugewiesen'}</span>
              <span>Aufnahme {formatGermanDateTime(suggestion.intakeAt)}
                {suggestion.finderName ? ` · Finder: ${suggestion.finderName}` : ''}</span>
            </button>
          </li>;
        })}
      </ul>}
      <div className="form-sheet-actions">
        <IconButton icon="close" label="Abbrechen" mode={buttonDisplayMode}
          className="ghost form-sheet-cancel-action" onClick={onClose} />
      </div>
    </div>
  </FormSheet>;
}
