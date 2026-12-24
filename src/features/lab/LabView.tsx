import { useEffect, useRef, useState } from 'react';

/**
 * Labor/Proben (Issues #19, #30), Strang C.
 * Bewusst nicht in App.tsx verdrahtet: Welle 0 bindet die Ansicht in
 * Navigation/Routing ein und ergaenzt die Deploy-Allowlisten um
 * api/lab.php + api/lab-lib.php. Das DTO ist finderfrei; diese
 * Ansicht zeigt keine Finder-/Personendaten und keine Medikamenten-/
 * Dosierungsangaben.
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
};

type LabResponse = {
  samples: LabSample[];
  targets: { key: string; label: string }[];
  sampleTypes: { key: string; label: string }[];
};

function formatDateTime(value: string | null): string {
  if (!value) return '–';
  const date = new Date(value);
  return Number.isNaN(date.getTime())
    ? value
    : date.toLocaleString('de-DE', { dateStyle: 'medium', timeStyle: 'short' });
}

export function LabView({ tenantId, csrfToken, canManage }: {
  tenantId: number;
  csrfToken: string;
  canManage: boolean;
}) {
  const [data, setData] = useState<LabResponse | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [saving, setSaving] = useState(false);
  const [caseId, setCaseId] = useState('');
  const [targetKind, setTargetKind] = useState('labor');
  const [sampleType, setSampleType] = useState('kot');
  const [collectedAt, setCollectedAt] = useState('');
  const [findingFor, setFindingFor] = useState<number | null>(null);
  const [finding, setFinding] = useState('');
  const [recommendation, setRecommendation] = useState('');
  const [rejectFor, setRejectFor] = useState<number | null>(null);
  const [rejectReason, setRejectReason] = useState('');
  const [cancelFor, setCancelFor] = useState<number | null>(null);
  // Idempotency-Key bleibt ueber einen fehlgeschlagenen Versuch hinweg
  // stabil (Retry = Replay statt Doppel-Probe); erst Erfolg oder eine
  // Aenderung der Anlage-Felder erzeugt einen neuen Key.
  const createKey = useRef(crypto.randomUUID());
  const renewCreateKey = () => { createKey.current = crypto.randomUUID(); };

  async function load() {
    setLoading(true);
    setError('');
    try {
      const response = await fetch(`api/lab.php?tenantId=${tenantId}`);
      const body = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(body.error || 'Proben konnten nicht geladen werden.');
      setData(body as LabResponse);
    } catch (loadError) {
      setError(loadError instanceof Error ? loadError.message : 'Proben konnten nicht geladen werden.');
    } finally {
      setLoading(false);
    }
  }

  useEffect(() => {
    setData(null);
    setFindingFor(null); setRejectFor(null); setCancelFor(null);
    setFinding(''); setRecommendation(''); setRejectReason('');
    void load();
  }, [tenantId]);

  async function post(payload: Record<string, unknown>, success: string): Promise<boolean> {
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
      if (!response.ok) throw new Error(body.error || 'Die Änderung konnte nicht gespeichert werden.');
      setNotice(success);
      setFindingFor(null);
      setRejectFor(null);
      setCancelFor(null);
      setFinding('');
      setRecommendation('');
      setRejectReason('');
      await load();
      return true;
    } catch (postError) {
      setError(postError instanceof Error ? postError.message : 'Die Änderung konnte nicht gespeichert werden.');
      return false;
    } finally {
      setSaving(false);
    }
  }

  async function create(event: React.FormEvent) {
    event.preventDefault();
    const ok = await post({
      action: 'create',
      caseId: Number(caseId),
      targetKind,
      sampleType,
      collectedAt: collectedAt || null,
      idempotencyKey: createKey.current,
    }, 'Probe angelegt. Bitte mit der angezeigten Beschriftung versehen.');
    if (ok) {
      renewCreateKey();
      setCaseId('');
      setCollectedAt('');
    }
  }

  if (loading && !data) return <section className="card"><p>Proben werden geladen …</p></section>;

  return (
    <section>
      <h2>Labor und Proben</h2>
      <p className="muted">
        Ausstehende Proben mit Ziel Station oder Labor. Nach einem Befund bleibt die Probe
        für das Labor noch 14 Tage lesbar.
      </p>
      {error && <p className="error" role="alert">{error}</p>}
      {notice && <p className="ok" role="status">{notice}</p>}

      {canManage && (
        <form className="card form-grid" onSubmit={create}>
          <h3>Probe anlegen</h3>
          <label>
            Fall-ID
            <input inputMode="numeric" required value={caseId}
              onChange={event => { setCaseId(event.target.value); renewCreateKey(); }} />
          </label>
          <label>
            Ziel
            <select value={targetKind} onChange={event => { setTargetKind(event.target.value); renewCreateKey(); }}>
              {(data?.targets ?? []).map(target => (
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
            <input type="datetime-local" value={collectedAt}
              onChange={event => { setCollectedAt(event.target.value); renewCreateKey(); }} />
          </label>
          <button type="submit" disabled={saving}>Probe anlegen</button>
        </form>
      )}

      {(data?.samples.length ?? 0) === 0 && (
        <div className="card empty"><p>Keine Proben sichtbar.</p></div>
      )}
      <div className="cards">
        {(data?.samples ?? []).map(sample => (
          <article className="card" key={sample.id}>
            <p className="eyebrow">{sample.caseNumber}</p>
            <h3>{sample.labelCode}</h3>
            <p>
              <span className="badge">{sample.sampleTypeLabel}</span>{' '}
              <span className="badge">Ziel: {sample.targetLabel}</span>{' '}
              <span className="badge">{sample.statusLabel}</span>
            </p>
            <p className="muted">
              Entnommen: {formatDateTime(sample.collectedAt)} · Angenommen: {formatDateTime(sample.receivedAt)}
              {sample.sex && <> · Geschlecht: {sample.sex}</>}
              {sample.ageClass && <> · Alter: {sample.ageClass}</>}
            </p>
            {sample.finding && (
              <p style={{ whiteSpace: 'pre-wrap' }}><strong>Befund</strong> ({formatDateTime(sample.findingAt)}): {sample.finding}</p>
            )}
            {sample.recommendation && <p style={{ whiteSpace: 'pre-wrap' }}><strong>Empfehlung:</strong> {sample.recommendation}</p>}
            {sample.rejectionReason && (
              <p style={{ whiteSpace: 'pre-wrap' }}><strong>Abgelehnt</strong> ({formatDateTime(sample.rejectedAt)}): {sample.rejectionReason}</p>
            )}
            {sample.labVisibleUntil && (
              <p className="muted">Für das Labor lesbar bis {formatDateTime(sample.labVisibleUntil)}.</p>
            )}

            <div className="place-actions">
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
              <form className="form-grid" onSubmit={event => {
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
              <form className="form-grid" onSubmit={event => {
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
        ))}
      </div>
    </section>
  );
}
