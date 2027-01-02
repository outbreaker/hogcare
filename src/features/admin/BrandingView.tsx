import { useEffect, useState } from 'react';
import './admin.css';
import { normalizeBranding, type Branding } from '../../branding';
import FormSheet from '../../FormSheet';
import IconButton, { type ButtonDisplayMode } from '../../IconButton';

// Branding-Basis (Issue #15): nur Admin (branding.manage) ändert
// Vereinsname und vorhandene Theme-/Branding-Werte (#37) über
// api/branding.php; der Server prüft erneut, Labor/Päppler erhalten
// 403, fremde Vereine 404. Kein Logo-Upload, keine Farberkennung.
// Ohne gespeicherte Zeile liefert der Server branding: null, dann
// gilt die statische branding.json; das Formular wird ehrlich mit
// diesen wirksamen Werten vorbefüllt (Vereinsname aus den
// Vereinsdaten, Titel ggf. daraus abgeleitet statt Demo-Wert).
// Formular im gemeinsamen FormSheet (#176 Scheibe 6): Leseansicht
// zeigt den Ist-Stand, der Entwurf lebt nur im Sheet und wird beim
// Schließen ohne Speichern auf den Snapshot vom Öffnen verworfen.
const COLOR_FIELDS: { key: keyof Branding['colors']; label: string }[] = [
  { key: 'primary', label: 'Primärfarbe' },
  { key: 'dark', label: 'Dunkle Farbe' },
  { key: 'accent', label: 'Akzentfarbe' },
  { key: 'border', label: 'Rahmenfarbe' },
  { key: 'background', label: 'Hintergrundfarbe' },
];

export default function BrandingView({ tenantId, tenantName, staticBranding, csrfToken, onSaved, buttonDisplayMode }: {
  tenantId: number; tenantName: string; staticBranding: Branding;
  csrfToken: string; onSaved: (branding: Branding) => void;
  buttonDisplayMode?: ButtonDisplayMode;
}) {
  const [form, setForm] = useState<Branding | null>(null);
  const [source, setSource] = useState<'own' | 'static' | null>(null);
  const [serverClubName, setServerClubName] = useState(tenantName);
  const [dirty, setDirty] = useState(false);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState('');
  const [formError, setFormError] = useState('');
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState(false);
  const [open, setOpen] = useState(false);
  const [snapshot, setSnapshot] = useState<Branding | null>(null);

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
  // Bei offenem Sheet nicht anfassen, sonst driftet der Entwurf vom
  // Snapshot weg, ohne dass jemand etwas eingegeben hätte.
  useEffect(() => {
    if (!open && source === 'static' && !dirty) setForm(prefill(serverClubName));
  }, [staticBranding]);

  function openSheet() {
    if (!form) return;
    setSnapshot({ ...form, colors: { ...form.colors } });
    setDirty(false);
    setFormError(''); setNotice('');
    setOpen(true);
  }

  function closeSheet() {
    // Ohne Speichern gilt wieder der Stand vom Öffnen; der Entwurf
    // darf nicht still in der Leseansicht weiterleben.
    if (snapshot) setForm(snapshot);
    setDirty(false);
    setFormError('');
    setOpen(false);
  }

  async function save(event: React.FormEvent) {
    event.preventDefault();
    if (!form || busy) return;
    setBusy(true); setFormError(''); setNotice('');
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
      setSnapshot(saved);
      setSource('own');
      setDirty(false);
      onSaved(saved);
      setOpen(false);
      setNotice(d.changed === false
        ? 'Keine Änderung – das Branding war bereits so gespeichert.'
        : 'Branding wurde gespeichert.');
    } catch (e) {
      setFormError(e instanceof Error ? e.message : 'Branding konnte nicht gespeichert werden.');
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

  // Dirty gegen den Snapshot vom Öffnen, damit Zurückändern auf den
  // Ausgangswert keine Verwerfen-Rückfrage auslöst.
  const sheetDirty = open && !!form && !!snapshot
    && JSON.stringify(form) !== JSON.stringify(snapshot);
  // Leseansicht zeigt auch bei offenem Sheet den gespeicherten Stand,
  // nicht den Entwurf dahinter.
  const shown = open && snapshot ? snapshot : form;

  return <section className="card" aria-live="polite">
    <h2>Branding</h2>
    <p>Vereinsname und Theme-Werte dieses Vereins. Nur ein Admin darf sie
      ändern; Produktname und Titel müssen „HogCare“ enthalten, das Logo
      bleibt eine Datei im Branding-Ordner (kein Upload).</p>
    {source === 'static' && <p>Für diesen Verein ist noch kein eigenes
      Branding gespeichert; aktuell gelten die statischen Werte aus der
      Branding-Datei. Beim Bearbeiten ist das Formular mit diesen
      wirksamen Werten vorbefüllt (Vereinsname aus den Vereinsdaten, der
      Titel bei Bedarf daraus abgeleitet). Erst das Speichern legt ein
      eigenes Branding für diesen Verein an.</p>}
    {loadError && <>
      <p className="error" role="alert">{loadError}</p>
      <div className="admin-actions">
        <IconButton icon="retry" mode={buttonDisplayMode}
          label="Erneut laden" disabled={loading}
          onClick={() => void load()} />
      </div>
    </>}
    {notice && <p className="ok" role="status">{notice}</p>}
    {!shown
      ? (!loadError && <p>Branding wird geladen …</p>)
      : <>
        <p><strong>{shown.clubName}</strong> · {shown.title}
          {shown.tagline && <> · {shown.tagline}</>}<br />
          Logo: {shown.logo} · Primärfarbe {shown.colors.primary} ·
          Akzentfarbe {shown.colors.accent}</p>
        <div className="admin-actions">
          <IconButton icon="edit" mode={buttonDisplayMode}
            label="Branding bearbeiten" onClick={openSheet} />
        </div>
      </>}
    {open && form && <FormSheet open title="Branding bearbeiten"
      dirty={sheetDirty} busy={busy} buttonDisplayMode={buttonDisplayMode}
      onClose={closeSheet}>
      <form onSubmit={save}>
        <div className="admin-branding">
          <label>Vereinsname
            <input required maxLength={160} value={form.clubName} disabled={busy} onChange={text('clubName')} /></label>
          <label>Produktname
            <input required maxLength={40} value={form.productName} disabled={busy} onChange={text('productName')} /></label>
          <label>Titel
            <input required maxLength={120} value={form.title} disabled={busy} onChange={text('title')} /></label>
          <label>Untertitel (darf leer bleiben)
            <input maxLength={200} value={form.tagline} disabled={busy} onChange={text('tagline')} /></label>
          <label>Logo-Pfad
            <input required maxLength={120} value={form.logo} disabled={busy} onChange={text('logo')}
              placeholder="branding/logo.svg" /></label>
          {COLOR_FIELDS.map(({ key, label }) => <label key={key}>{label}
            <span className="admin-branding-color">
              <input type="color" aria-label={`${label} wählen`} value={form.colors[key]} disabled={busy}
                onChange={color(key)} />
              <input required pattern="#[0-9a-fA-F]{6}" value={form.colors[key]} disabled={busy}
                onChange={color(key)} />
            </span></label>)}
        </div>
        {formError && <p className="error" role="alert">{formError}</p>}
        <div className="form-sheet-actions">
          <IconButton type="submit" icon="save" mode={buttonDisplayMode}
            disabled={busy} label="Branding speichern" visibleLabel="Speichern" />
          <IconButton icon="close" className="ghost form-sheet-cancel-action"
            mode={buttonDisplayMode} label="Abbrechen" disabled={busy}
            onClick={event => {
              event.currentTarget.closest('.form-sheet')
                ?.querySelector<HTMLButtonElement>('.form-sheet-close')?.click();
            }} />
        </div>
      </form>
    </FormSheet>}
  </section>;
}
