import { useEffect, useState } from 'react';
import './admin.css';
import { normalizeBranding, type Branding } from '../../branding';

// Branding-Basis (Issue #15): nur Admin (branding.manage) ändert
// Vereinsname und vorhandene Theme-/Branding-Werte (#37) über
// api/branding.php; der Server prüft erneut, Labor/Päppler erhalten
// 403, fremde Vereine 404. Kein Logo-Upload, keine Farberkennung.
// Ohne gespeicherte Zeile liefert der Server branding: null, dann
// gilt die statische branding.json; das Formular wird ehrlich mit
// diesen wirksamen Werten vorbefüllt (Vereinsname aus den
// Vereinsdaten, Titel ggf. daraus abgeleitet statt Demo-Wert).
const COLOR_FIELDS: { key: keyof Branding['colors']; label: string }[] = [
  { key: 'primary', label: 'Primärfarbe' },
  { key: 'dark', label: 'Dunkle Farbe' },
  { key: 'accent', label: 'Akzentfarbe' },
  { key: 'border', label: 'Rahmenfarbe' },
  { key: 'background', label: 'Hintergrundfarbe' },
];

export default function BrandingView({ tenantId, tenantName, staticBranding, csrfToken, onSaved }: {
  tenantId: number; tenantName: string; staticBranding: Branding;
  csrfToken: string; onSaved: (branding: Branding) => void;
}) {
  const [form, setForm] = useState<Branding | null>(null);
  const [source, setSource] = useState<'own' | 'static' | null>(null);
  const [serverClubName, setServerClubName] = useState(tenantName);
  const [dirty, setDirty] = useState(false);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState('');
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState(false);

  function prefill(clubName: string): Branding {
    return {
      ...staticBranding,
      clubName,
      title: staticBranding.title.includes(clubName)
        ? staticBranding.title
        : `HogCare – ${clubName}`.slice(0, 120),
    };
  }

  async function load() {
    setLoading(true); setLoadError('');
    try {
      const r = await fetch(`api/branding.php?tenantId=${tenantId}`);
      const d = await r.json().catch(() => ({}));
      if (!r.ok) throw new Error(d.error || 'Branding konnte nicht geladen werden.');
      const clubName = typeof d.clubName === 'string' && d.clubName ? d.clubName : tenantName;
      setServerClubName(clubName);
      if (d.branding) {
        setForm(normalizeBranding(d.branding));
        setSource('own');
      } else {
        setForm(prefill(clubName));
        setSource('static');
      }
      setDirty(false);
    } catch (e) {
      setLoadError(e instanceof Error ? e.message : 'Branding konnte nicht geladen werden.');
    } finally { setLoading(false); }
  }
  useEffect(() => { void load(); }, [tenantId]);

  // Statische Werte können erst nach dem Öffnen eintreffen: eine noch
  // unberührte Vorbefüllung damit aktualisieren, Eingaben nie ersetzen.
  useEffect(() => {
    if (source === 'static' && !dirty) setForm(prefill(serverClubName));
  }, [staticBranding]);

  async function save(event: React.FormEvent) {
    event.preventDefault();
    if (!form) return;
    setBusy(true); setError(''); setNotice('');
    try {
      const r = await fetch('api/branding.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-HogCare-Request': '1', 'X-CSRF-Token': csrfToken },
        body: JSON.stringify({ tenantId, ...form }),
      });
      const d = await r.json().catch(() => ({}));
      if (!r.ok) throw new Error(d.error || 'Branding konnte nicht gespeichert werden.');
      const saved = normalizeBranding(d.branding);
      setForm(saved);
      setSource('own');
      setDirty(false);
      onSaved(saved);
      setNotice(d.changed === false
        ? 'Keine Änderung – das Branding war bereits so gespeichert.'
        : 'Branding wurde gespeichert.');
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Branding konnte nicht gespeichert werden.');
    } finally { setBusy(false); }
  }

  const text = (key: 'clubName' | 'productName' | 'title' | 'tagline' | 'logo') =>
    (e: React.ChangeEvent<HTMLInputElement>) => {
      setDirty(true);
      setForm(current => current ? { ...current, [key]: e.target.value } : current);
    };
  const color = (key: keyof Branding['colors']) =>
    (e: React.ChangeEvent<HTMLInputElement>) => {
      setDirty(true);
      setForm(current => current
        ? { ...current, colors: { ...current.colors, [key]: e.target.value } } : current);
    };

  return <section className="card" aria-live="polite">
    <h2>Branding</h2>
    <p>Vereinsname und Theme-Werte dieses Vereins. Nur ein Admin darf sie
      ändern; Produktname und Titel müssen „HogCare“ enthalten, das Logo
      bleibt eine Datei im Branding-Ordner (kein Upload).</p>
    {source === 'static' && <p>Für diesen Verein ist noch kein eigenes
      Branding gespeichert; aktuell gelten die statischen Werte aus der
      Branding-Datei. Das Formular ist mit diesen wirksamen Werten
      vorbefüllt (Vereinsname aus den Vereinsdaten, der Titel bei Bedarf
      daraus abgeleitet). Erst das Speichern legt ein eigenes Branding
      für diesen Verein an.</p>}
    {loadError && <>
      <p className="error" role="alert">{loadError}</p>
      <div className="admin-actions">
        <button type="button" disabled={loading} onClick={() => void load()}>
          Erneut laden</button>
      </div>
    </>}
    {error && <p className="error" role="alert">{error}</p>}
    {notice && <p className="ok" role="status">{notice}</p>}
    {!form
      ? (!loadError && <p>Branding wird geladen …</p>)
      : <form className="admin-branding" onSubmit={save}>
      <label>Vereinsname
        <input required maxLength={160} value={form.clubName} onChange={text('clubName')} /></label>
      <label>Produktname
        <input required maxLength={40} value={form.productName} onChange={text('productName')} /></label>
      <label>Titel
        <input required maxLength={120} value={form.title} onChange={text('title')} /></label>
      <label>Untertitel (darf leer bleiben)
        <input maxLength={200} value={form.tagline} onChange={text('tagline')} /></label>
      <label>Logo-Pfad
        <input required maxLength={120} value={form.logo} onChange={text('logo')}
          placeholder="branding/logo.svg" /></label>
      {COLOR_FIELDS.map(({ key, label }) => <label key={key}>{label}
        <span className="admin-branding-color">
          <input type="color" aria-label={`${label} wählen`} value={form.colors[key]}
            onChange={color(key)} />
          <input required pattern="#[0-9a-fA-F]{6}" value={form.colors[key]}
            onChange={color(key)} />
        </span></label>)}
      <div className="admin-actions">
        <button type="submit" disabled={busy}>Branding speichern</button>
      </div>
    </form>}
  </section>;
}
