import { useEffect, useState } from 'react';
import FormSheet from '../../FormSheet';
import IconButton, { type ButtonDisplayMode } from '../../IconButton';
import './admin.css';

// Statistik-Sichtbarkeit je Verein (Issue #160): nur Admin
// (statistics.configure) stellt ein, welche Rollen die Statistik
// sehen; Default Admin + Stationsleitung, Admin immer (Checkbox
// fest gesetzt). Der Server prüft erneut, fremde Vereine 404,
// andere Rollen 403. Nach dem Speichern lädt die App die
// Berechtigungen neu, damit Navigation/API übereinstimmen.
// Formular im gemeinsamen FormSheet (#176 Scheibe 6): Leseansicht
// zeigt die freigeschalteten Rollen, Abbrechen verwirft den Entwurf
// auf den Snapshot vom Öffnen.
export type StatisticsRole = { key: string; label: string };

export const DEFAULT_STATISTICS_ROLES = ['admin', 'stationsleitung'];

/** Rolle an-/abwählen; Admin bleibt immer enthalten. */
export function toggleStatisticsRole(selected: string[], role: string): string[] {
  if (role === 'admin') return selected.includes('admin') ? selected : ['admin', ...selected];
  return selected.includes(role)
    ? selected.filter(r => r !== role)
    : [...selected, role];
}

export default function StatisticsSettingsView({ tenantId, csrfToken, onSaved, buttonDisplayMode }: {
  tenantId: number; csrfToken: string; onSaved: () => void;
  buttonDisplayMode?: ButtonDisplayMode;
}) {
  const [roles, setRoles] = useState<string[] | null>(null);
  const [available, setAvailable] = useState<StatisticsRole[]>([]);
  const [isDefault, setIsDefault] = useState(true);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState('');
  const [formError, setFormError] = useState('');
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState(false);
  const [open, setOpen] = useState(false);
  const [snapshot, setSnapshot] = useState<string[] | null>(null);

  async function load() {
    setLoading(true); setLoadError('');
    try {
      const r = await fetch(`api/statistics-settings.php?tenantId=${tenantId}`);
      const d = await r.json().catch(() => ({}));
      if (!r.ok) throw new Error(d.error || 'Statistik-Einstellungen konnten nicht geladen werden.');
      setRoles(Array.isArray(d.roles) ? d.roles : DEFAULT_STATISTICS_ROLES);
      setAvailable(Array.isArray(d.availableRoles) ? d.availableRoles : []);
      setIsDefault(d.isDefault !== false);
    } catch (e) {
      setLoadError(e instanceof Error ? e.message : 'Statistik-Einstellungen konnten nicht geladen werden.');
    } finally { setLoading(false); }
  }
  useEffect(() => { void load(); }, [tenantId]);

  function openSheet() {
    if (!roles) return;
    setSnapshot([...roles]);
    setFormError(''); setNotice('');
    setOpen(true);
  }

  function closeSheet() {
    // Ohne Speichern gilt wieder die Auswahl vom Öffnen.
    if (snapshot) setRoles([...snapshot]);
    setFormError('');
    setOpen(false);
  }

  async function save(body: { roles: string[] } | { reset: true }, doneText: string) {
    if (busy) return;
    setBusy(true); setFormError(''); setNotice('');
    try {
      const r = await fetch('api/statistics-settings.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-HogCare-Request': '1', 'X-CSRF-Token': csrfToken },
        body: JSON.stringify({ tenantId, ...body }),
      });
      const d = await r.json().catch(() => ({}));
      if (!r.ok) throw new Error(d.error || 'Statistik-Einstellungen konnten nicht gespeichert werden.');
      const saved = Array.isArray(d.roles) ? d.roles : DEFAULT_STATISTICS_ROLES;
      setRoles(saved);
      setSnapshot([...saved]);
      setIsDefault(d.isDefault !== false);
      setOpen(false);
      setNotice(d.changed === false
        ? 'Keine Änderung – die Einstellung war bereits so gespeichert.'
        : doneText);
      onSaved();
    } catch (e) {
      setFormError(e instanceof Error ? e.message : 'Statistik-Einstellungen konnten nicht gespeichert werden.');
    } finally { setBusy(false); }
  }

  const sheetDirty = open && !!roles && !!snapshot
    && (roles.length !== snapshot.length
      || roles.some(role => !snapshot.includes(role)));
  // Leseansicht zeigt den gespeicherten Stand, nicht den Entwurf.
  const shownRoles = open && snapshot ? snapshot : roles;
  const selectedLabels = shownRoles
    ? available.filter(({ key }) => key === 'admin' || shownRoles.includes(key))
      .map(({ label }) => label)
    : [];

  return <section className="card" aria-live="polite">
    <h2>Statistik-Sichtbarkeit</h2>
    <p>Welche Rollen dieses Vereins die Statistik sehen dürfen.
      Standard ist Admin und Stationsleitung; nur ein Admin darf
      das ändern, und Admin behält immer Zugriff. Auch
      freigeschaltete Rollen erhalten in der Statistik niemals
      Finder- oder Kontaktdaten.</p>
    {loadError && <>
      <p className="error" role="alert">{loadError}</p>
      <div className="admin-actions">
        <IconButton icon="retry" mode={buttonDisplayMode}
          label="Erneut laden" disabled={loading}
          onClick={() => void load()} />
      </div>
    </>}
    {notice && <p className="ok" role="status">{notice}</p>}
    {!roles
      ? (!loadError && <p>Statistik-Einstellungen werden geladen …</p>)
      : <>
        <p>Statistik sehen: <strong>{selectedLabels.join(', ')}</strong>
          {isDefault ? ' (Standard)' : ''}</p>
        <div className="admin-actions">
          <IconButton icon="edit" mode={buttonDisplayMode}
            label="Sichtbarkeit bearbeiten" onClick={openSheet} />
        </div>
      </>}
    {open && roles && <FormSheet open title="Sichtbarkeit bearbeiten"
      dirty={sheetDirty} busy={busy} buttonDisplayMode={buttonDisplayMode}
      onClose={closeSheet}>
      <form onSubmit={event => {
        event.preventDefault();
        void save({ roles }, 'Statistik-Sichtbarkeit wurde gespeichert.');
      }}>
        <fieldset className="admin-role-edit">
          <legend>Rollen mit Statistik-Zugriff{isDefault ? ' (Standard)' : ''}</legend>
          {available.map(({ key, label }) => <label key={key}
            className="admin-role-option admin-statistics-role">
            <input type="checkbox" checked={key === 'admin' || roles.includes(key)}
              disabled={key === 'admin' || busy}
              onChange={() => setRoles(current => current
                ? toggleStatisticsRole(current, key) : current)} />
            <span>{label}{key === 'admin' ? ' (immer)' : ''}</span>
          </label>)}
        </fieldset>
        {formError && <p className="error" role="alert">{formError}</p>}
        <div className="form-sheet-actions admin-sheet-actions-3">
          <IconButton type="submit" icon="save" mode={buttonDisplayMode}
            disabled={busy} label="Sichtbarkeit speichern" visibleLabel="Speichern" />
          <IconButton icon="reset" className="ghost" mode={buttonDisplayMode} disabled={busy}
            label="Auf Default zurücksetzen" visibleLabel="Default"
            onClick={() => void save({ reset: true },
              'Auf Standard zurückgesetzt: Admin und Stationsleitung.')} />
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
