import { useCallback, useEffect, useRef, useState } from 'react';
import TeamsView, { CapacityBar } from './TeamsView';
import OrganisationView from './features/organisation/OrganisationView';
import { LabView } from './features/lab/LabView';
import { StatisticsView } from './features/statistics/StatisticsView';
import ShiftCalendar from './features/shifts/ShiftCalendar';
import MembersView from './features/admin/MembersView';
import PermissionsView from './features/admin/PermissionsView';
import RetentionView from './features/admin/RetentionView';
import AuditView from './features/admin/AuditView';
import ExportView from './features/admin/ExportView';
import BrandingView from './features/admin/BrandingView';
import CasesView from './features/cases/CasesView';
import CaregiverHome, { type CaregiverAction } from './features/caregiver/CaregiverHome';
import CaseSearch from './features/cases/CaseSearch';
import {
  loadClinicalLists, newClinicalKey, postJson,
  type ClinicalListItem,
} from './features/cases/ClinicalCases';
import HistoryView, { WeightCurveOverview } from './features/history/HistoryView';
import { TaskList } from './features/tasks/TaskList';
import FeedingPlan, { FeedingOverview } from './features/feeding/FeedingPlan';
import CaseAttachments, {
  ImagePicker, linkedImagesError, uploadLinkedImages,
  type PendingImage,
} from './features/attachments/CaseAttachments';
import CaseAlerts, { AlertsOverview } from './features/alerts/CaseAlerts';
import PlacesOverview from './features/places/PlacesOverview';
import { DEFAULT_BRANDING, applyBranding, loadBranding, normalizeBranding, type Branding } from './branding';
import { ContactEditor, type ContactPerson } from './features/cases/ContactEditor';
import { MobileNavigation, MobileNavOrderEditor, orderMobileNavItems } from './MobileNavigation';
import {
  caseHistoryState, intakeHistoryState, intakeReturnLabel, resolveCasePopState,
  isCurrentCaseHistoryEntry, isCurrentIntakeHistoryEntry,
  parseCaseHistoryState, parseIntakeHistoryState, resolveIntakePopState, scrollRestoreStep, scrollToSaveOnPopOpen,
  caseHash, caseTabHashSuffix, deepLinkCaseTabHashSuffix, parseCaseTab,
  HISTORY_OPEN_EVENT, ALERT_REPORT_OPEN_EVENT,
  MEDICATION_EVENT_OPEN_EVENT, ASSIGNMENT_DECLINE_OPEN_EVENT, CASE_LABEL_OPEN_EVENT,
  type CaseReturnView, type CaseTarget, type IntakeReturnView, type IntakeTarget,
} from './features/cases/case-navigation.js';
import { isDeadFormSheetEntry } from './form-sheet-history.js';
import { adminTabHash, isMainView, mainViewHash, parseAdminTab, parseMainView, type AdminTab, type MainView } from './main-navigation.js';
import { SESSION_EXPIRED_EVENT } from './session.js';
import { berlinDateTimeInput, formatGermanDate } from './date-time';
import IconButton, { ButtonIcon, normalizeButtonDisplayMode, type ButtonDisplayMode } from './IconButton';
import FormSheet from './FormSheet';
import {
  allowedTeamsOrganisationViews, normalizeMobileNavOrder,
  parseTeamsOrganisationHash, parseTeamsOrganisationTenant, teamsOrganisationHash,
  type TeamsOrganisationSubView,
} from './teams-organisation-nav.js';

type Health = { status: string; app: string; tenant: string };
type Station = { id: number; slug: string; name: string; code: string; isActive?: boolean };
type Team = { id: number; name: string; teamRole: string };
type InviteTeam = { id: number; name: string };
type Tenant = {
  id: number; slug: string; name: string; role: string;
  roles: string[]; roleLabels: string[]; permissions: string[];
  availableRoles?: { key: string; label: string }[];
  stations: Station[]; teams: Team[]; inviteTeams: InviteTeam[];
  mobileNavOrder?: string[] | null;
  branding?: Branding | null;
};
type Invitation = {
  id: number; email: string | null; roles: string[]; roleLabels: string[];
  teamId: number | null; teamName: string | null;
  status: 'open' | 'accepted' | 'revoked' | 'expired';
  createdAt: string; expiresAt: string;
  acceptedAt: string | null; revokedAt: string | null;
};
type InvitePreview = {
  tenantName: string; email: string; roles: string[]; roleLabels: string[];
  teamName: string | null; expiresAt: string;
};

const ROLE_LABELS: Record<string, string> = {
  admin: 'Admin', stationsleitung: 'Stationsleitung',
  stationspersonal: 'Stationspersonal', innenpaeppler: 'Innenpäppler',
  aussenpaeppler: 'Außenpäppler', labor: 'Labor', tierarzt: 'Tierarzt',
};
const STATUS_LABELS: Record<Invitation['status'], string> = {
  open: 'Offen', accepted: 'Angenommen', revoked: 'Widerrufen', expired: 'Abgelaufen',
};

const formatDate = (value: string) => formatGermanDate(value);
type User = { id: number; email: string; displayName: string; sidebarCollapsed?: boolean; tenants: Tenant[]; buttonDisplayMode?: ButtonDisplayMode };
type AuthResponse = { user: User; csrfToken: string };
// Tenantlose Sitzung (gueltig, aber kein aktiver Verein): me.php
// antwortet 401 mit code tenantless_session + E-Mail/CSRF, login.php
// mit user=null. Die UI muss sie zuordnen bzw. abmelden koennen.
type TenantlessResponse = { code?: string; email?: string; csrfToken?: string };
type View = MainView | 'fallakte' | 'fallaufnahme';
const NAV: { view: MainView; label: string; icon: string; permission?: string }[] = [
  { view: 'uebersicht', label: 'Übersicht', icon: '⌂' },
  { view: 'tagesliste', label: 'Tagesliste', icon: '☑', permission: 'cases.view_assigned' },
  { view: 'faelle', label: 'Fälle', icon: '🦔', permission: 'cases.view_assigned' },
  { view: 'labor', label: 'Labor', icon: '🧪', permission: 'samples.view_pending' },
  { view: 'plaetze', label: 'Plätze', icon: '▦', permission: 'places.view_own' },
  { view: 'teams-organisation', label: 'Teams', icon: '👥', permission: 'teams.view_own' },
  { view: 'schichten', label: 'Schichten', icon: '🗓', permission: 'shifts.view' },
  { view: 'statistik', label: 'Statistik', icon: '📊', permission: 'statistics.view' },
  { view: 'verwaltung', label: 'Verwaltung', icon: '⚙', permission: 'stations.view' },
];

// Wie Backend hogcare_normalize_email (strtolower(trim(...)), ASCII):
// Einladungen sind normalisiert gespeichert, Bestandskonten (z. B.
// Bootstrap) können Großschreibung enthalten.
function normalizeEmail(email: string) {
  return email.trim().replace(/[A-Z]/g, c => c.toLowerCase());
}
function sameEmail(a: string, b: string) {
  return normalizeEmail(a) === normalizeEmail(b);
}
// Neue Links tragen den Token im Fragment (#invite=…): Fragmente werden
// nicht an den Server gesendet und landen so nicht in Access-Logs.
// Alte ?invite=-Links werden rückwärtskompatibel gelesen und sofort
// aus der URL entfernt (erster Document-Request kann sie aber schon
// geloggt haben – Restrisiko nur für bereits verteilte Alt-Links).
function inviteTokenFromUrl() {
  const fragment = new URLSearchParams(window.location.hash.replace(/^#/, ''));
  return fragment.get('invite')
    || new URLSearchParams(window.location.search).get('invite');
}
function resetTokenFromUrl() { return new URLSearchParams(window.location.hash.replace(/^#/, '')).get('reset') ?? ''; }
function caseLinkFromUrl(): { tenantId: number; caseId: number } | null {
  const fragment = new URLSearchParams(window.location.hash.replace(/^#/, ''));
  const tenantId = Number(fragment.get('tenant'));
  const caseId = Number(fragment.get('case'));
  return Number.isSafeInteger(tenantId) && tenantId > 0
    && Number.isSafeInteger(caseId) && caseId > 0 ? { tenantId, caseId } : null;
}
function sampleLinkFromUrl(): { tenantId: number; sampleId: number } | null {
  const fragment = new URLSearchParams(window.location.hash.replace(/^#/, ''));
  const tenantId = Number(fragment.get('tenant'));
  const sampleId = Number(fragment.get('sample'));
  return Number.isSafeInteger(tenantId) && tenantId > 0
    && Number.isSafeInteger(sampleId) && sampleId > 0 ? { tenantId, sampleId } : null;
}

// Einladungs-Token überlebt einen Reload (z. B. mobil versehentlich),
// ohne in URL/Historie/Logs zu stehen: nur sessionStorage dieses Tabs,
// pfad-skopiert (Preview /pr-<nr>/ vs. Prod), gelöscht bei Annahme/Abbruch.
const INVITE_STORAGE_KEY = `hogcare.invite:${window.location.pathname}`;
function storedInvite(): { token: string; needsLogin: boolean } {
  try {
    const raw = window.sessionStorage.getItem(INVITE_STORAGE_KEY);
    if (!raw) return { token: '', needsLogin: false };
    const parsed = JSON.parse(raw) as { token?: string; needsLogin?: boolean };
    return { token: parsed.token ?? '', needsLogin: parsed.needsLogin === true };
  } catch { return { token: '', needsLogin: false }; }
}
function storeInvite(token: string, needsLogin: boolean) {
  try {
    if (token) window.sessionStorage.setItem(INVITE_STORAGE_KEY, JSON.stringify({ token, needsLogin }));
    else window.sessionStorage.removeItem(INVITE_STORAGE_KEY);
  } catch { /* Storage nicht verfügbar: Token bleibt im State */ }
}

function can(tenant: Tenant, permission?: string) {
  return !permission || tenant.permissions.includes('*') || tenant.permissions.includes(permission)
    || (permission === 'cases.view_assigned' && tenant.permissions.includes('cases.view_all'))
    || (permission === 'teams.view_own' && tenant.permissions.includes('teams.view'))
    || (permission === 'places.view_own' && tenant.permissions.includes('places.view_all'))
    || (permission === 'samples.view_pending'
      && (tenant.permissions.includes('samples.manage') || tenant.permissions.includes('samples.submit')));
}

type Place = {
  id: number; name: string; locationKind: string; locationLabel: string;
  purposes: string[]; purposeLabels: string[]; notes: string | null;
  capacity: number; occupied: number; free: number; isActive: boolean;
  stationId: number; stationName: string | null;
  ownerMembershipId: number | null; ownerName: string | null; canEdit: boolean;
  ownerTeams?: { id: number; name: string }[];
};
type PlaceOption = { key: string; label: string };
type PlaceMember = { membershipId: number; displayName: string; roles?: string[] };
type PlaceCounts = { places: number; capacity: number; occupied: number; free: number };
type CaregiverSummary = {
  membershipId: number; displayName: string; roles: string[];
  innen: PlaceCounts; aussen: PlaceCounts;
};
type PlacesResponse = {
  viewerMembershipId: number; canManageAll: boolean; viewerRoles?: string[];
  places: Place[]; stations: Station[]; members: PlaceMember[];
  purposes: PlaceOption[]; locations: PlaceOption[];
  caregiverSummary?: CaregiverSummary[];
};

function PlacesView({ tenant, csrfToken, buttonDisplayMode }: {
  tenant: Tenant; csrfToken: string; buttonDisplayMode?: ButtonDisplayMode;
}) {
  const [data, setData] = useState<PlacesResponse | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [formError, setFormError] = useState('');
  const [notice, setNotice] = useState('');
  const [saving, setSaving] = useState(false);
  const [formOpen, setFormOpen] = useState(false);
  const [search, setSearch] = useState('');
  const [placeKindFilter, setPlaceKindFilter] = useState('');
  const [placeTeamFilter, setPlaceTeamFilter] = useState('');
  const [onlyFree, setOnlyFree] = useState(false);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [name, setName] = useState('');
  const [stationId, setStationId] = useState<number | ''>('');
  const [locationKind, setLocationKind] = useState('innen');
  const [purposes, setPurposes] = useState<string[]>(['box']);
  const [capacity, setCapacity] = useState('1');
  const [notes, setNotes] = useState('');
  const [ownerMembershipId, setOwnerMembershipId] = useState<string>('');
  const [isActive, setIsActive] = useState(true);
  const [initialForm, setInitialForm] = useState('');

  // Rollen der Person, der der Platz gehoert (#184): Stationsplatz
  // (keine Person) behaelt alle Zwecke, Paeppler nur ihre Art.
  const ownerRoles = !data ? tenant.roles
    : data.canManageAll
      ? (ownerMembershipId === '' ? [] : data.members.find(m => String(m.membershipId) === ownerMembershipId)?.roles ?? [])
      : (data.viewerRoles ?? tenant.roles);
  const isStationPlace = !!data?.canManageAll && ownerMembershipId === '';
  const isInnen = ownerRoles.includes('innenpaeppler');
  const isAussen = ownerRoles.includes('aussenpaeppler');
  const isCaregiverPlace = !isStationPlace && (isInnen || isAussen);
  const allowedKinds = isCaregiverPlace
    ? [...(isInnen ? ['innen'] : []), ...(isAussen ? ['aussen'] : [])]
    : ['innen', 'aussen'];
  const allowedPurposes = !isCaregiverPlace ? null
    : locationKind === 'innen' ? ['box', 'gehege'] : ['gehege', 'auswilderung', 'winterschlaf'];
  const legacyPurposes = editingId !== null && isCaregiverPlace
    && (!allowedKinds.includes(locationKind)
      || purposes.some(purpose => !(allowedPurposes ?? []).includes(purpose)));

  // Ausgangsstand beim Oeffnen festhalten: FormSheet fragt vor dem
  // Verwerfen ungespeicherter Eingaben zurueck (#176/#206).
  useEffect(() => {
    if (formOpen) {
      setInitialForm(JSON.stringify({
        editingId, name, stationId, locationKind, purposes, capacity,
        notes, ownerMembershipId, isActive,
      }));
    }
    // Nur beim Oeffnen, nicht bei jeder Eingabe.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [formOpen]);
  const formDirty = formOpen && initialForm !== '' && JSON.stringify({
    editingId, name, stationId, locationKind, purposes, capacity,
    notes, ownerMembershipId, isActive,
  }) !== initialForm;

  async function load() {
    setLoading(true);
    setError('');
    try {
      const response = await fetch(`api/places.php?tenantId=${tenant.id}`);
      const body = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(body.error || 'Plätze konnten nicht geladen werden.');
      const places = body as PlacesResponse;
      setData(places);
      setStationId(current => current === '' ? (places.stations[0]?.id ?? '') : current);
      setOwnerMembershipId(current => current === '' && !places.canManageAll ? String(places.viewerMembershipId) : current);
    } catch (loadError) {
      setError(loadError instanceof Error ? loadError.message : 'Plätze konnten nicht geladen werden.');
    } finally {
      setLoading(false);
    }
  }

  useEffect(() => { void load(); }, [tenant.id]);

  function defaultFor(kind: string) {
    return kind === 'aussen' ? ['gehege'] : ['box'];
  }
  function chooseKind(kind: string) {
    setLocationKind(kind);
    setPurposes(defaultFor(kind));
  }
  function chooseOwner(value: string) {
    setOwnerMembershipId(value);
    if (!data) return;
    const roles = value === '' ? [] : data.members.find(m => String(m.membershipId) === value)?.roles ?? [];
    const kinds = [...(roles.includes('innenpaeppler') ? ['innen'] : []),
      ...(roles.includes('aussenpaeppler') ? ['aussen'] : [])];
    // Personenwechsel: Zwecke auf den einfachen Standard der Art
    // zuruecksetzen, sonst wuerde die API Alt-Zwecke der bisherigen
    // Person fuer die neue Person ablehnen.
    if (kinds.length > 0 && !kinds.includes(locationKind)) chooseKind(kinds[0]);
    else if (kinds.length > 0) setPurposes(defaultFor(locationKind));
  }

  function openCreate() {
    setEditingId(null);
    setName(''); setCapacity('1'); setNotes(''); setIsActive(true);
    setFormError(''); setError(''); setNotice('');
    if (data) {
      setStationId(data.stations[0]?.id ?? '');
      const owner = data.canManageAll ? '' : String(data.viewerMembershipId);
      setOwnerMembershipId(owner);
      const roles = data.canManageAll ? [] : (data.viewerRoles ?? tenant.roles);
      const kind = roles.includes('aussenpaeppler') && !roles.includes('innenpaeppler') ? 'aussen' : 'innen';
      setLocationKind(kind);
      setPurposes(defaultFor(kind));
    }
    setFormOpen(true);
  }

  function edit(place: Place) {
    setEditingId(place.id);
    setName(place.name);
    setStationId(place.stationId);
    setLocationKind(place.locationKind);
    setPurposes(place.purposes);
    setCapacity(String(place.capacity));
    setNotes(place.notes ?? '');
    setOwnerMembershipId(place.ownerMembershipId === null ? '' : String(place.ownerMembershipId));
    setIsActive(place.isActive);
    setFormError(''); setError(''); setNotice('');
    setFormOpen(true);
  }

  async function request(method: string, payload: Record<string, unknown>) {
    const response = await fetch('api/places.php', {
      method,
      headers: {
        'Content-Type': 'application/json',
        'X-HogCare-Request': '1',
        'X-CSRF-Token': csrfToken,
      },
      body: JSON.stringify(payload),
    });
    const body = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(body.error || 'Die Änderung konnte nicht gespeichert werden.');
    return body;
  }

  async function save(event: React.FormEvent) {
    event.preventDefault();
    if (saving || !data) return;
    setSaving(true);
    setFormError('');
    const payload: Record<string, unknown> = {
      tenantId: tenant.id,
      name,
      stationId: stationId === '' ? null : stationId,
      locationKind,
      purposes,
      capacity: Number(capacity),
      notes: notes.trim() === '' ? null : notes,
      isActive,
    };
    if (data.canManageAll) {
      payload.ownerMembershipId = ownerMembershipId === '' ? null : Number(ownerMembershipId);
    }
    try {
      if (editingId === null) {
        await request('POST', payload);
        setNotice('Platz angelegt.');
      } else {
        await request('PATCH', { ...payload, id: editingId });
        setNotice('Platz gespeichert.');
      }
      setFormOpen(false);
      await load();
    } catch (saveError) {
      setFormError(saveError instanceof Error ? saveError.message : 'Die Änderung konnte nicht gespeichert werden.');
    } finally {
      setSaving(false);
    }
  }

  async function toggleActive(place: Place) {
    if (saving) return;
    setSaving(true);
    setError('');
    setNotice('');
    try {
      if (place.isActive) {
        await request('DELETE', { tenantId: tenant.id, id: place.id });
        setNotice('Platz wurde deaktiviert.');
      } else {
        await request('PATCH', {
          tenantId: tenant.id, id: place.id, name: place.name,
          stationId: place.stationId, locationKind: place.locationKind,
          purposes: place.purposes, capacity: place.capacity,
          notes: place.notes, isActive: true,
          ...(data?.canManageAll ? { ownerMembershipId: place.ownerMembershipId } : {}),
        });
        setNotice('Platz wurde aktiviert.');
      }
      await load();
    } catch (toggleError) {
      setError(toggleError instanceof Error ? toggleError.message : 'Die Änderung konnte nicht gespeichert werden.');
    } finally {
      setSaving(false);
    }
  }

  if (loading && !data) {
    return <section className="card" aria-live="polite"><h2>Plätze</h2><p>Plätze werden geladen …</p></section>;
  }
  if (!data) {
    return <section className="card" aria-live="polite"><h2>Plätze</h2>
      <p className="error" role="alert">{error || 'Plätze konnten nicht geladen werden.'}</p>
      <button type="button" onClick={() => void load()}>Erneut versuchen</button></section>;
  }

  const summary = (data.caregiverSummary ?? []).filter(person =>
    person.displayName.toLowerCase().includes(search.trim().toLowerCase()));
  const counts = (value: PlaceCounts) =>
    `${value.places} ${value.places === 1 ? 'Platz' : 'Plätze'} · Kapazität ${value.capacity} gesamt · ${value.free} frei · ${value.occupied} belegt`;
  const placeTeams = [...new Map(data.places.flatMap(place => place.ownerTeams ?? [])
    .map(team => [team.id, team])).values()].sort((a, b) => a.name.localeCompare(b.name, 'de'));
  const visiblePlaces = data.places.filter(place =>
    (placeKindFilter === '' || place.locationKind === placeKindFilter)
    && (placeTeamFilter === '' || (place.ownerTeams ?? []).some(team => String(team.id) === placeTeamFilter))
    && (!onlyFree || (place.isActive && place.free > 0)));

  return <>
    {(data.caregiverSummary?.length ?? 0) > 0 && <section className="card">
      <h2>Päppler-Plätze im Überblick</h2>
      <p className="muted">Je Person Anzahl der Innen- und Außenplätze sowie deren
        Kapazität gesamt, frei und belegt.
        Persönliche Platznamen stehen unten bei den Plätzen.</p>
      <label>Person suchen<input value={search} onChange={e => setSearch(e.target.value)}
        placeholder="Name" /></label>
      <div className="place-summary">
        {summary.map(person => <article key={person.membershipId} className="place-card">
          <strong>{person.displayName}</strong>
          <p>Innen: {counts(person.innen)}</p>
          {person.innen.capacity > 0 && <CapacityBar label="Innen" counts={person.innen} />}
          <p>Außen: {counts(person.aussen)}</p>
          {person.aussen.capacity > 0 && <CapacityBar label="Außen" counts={person.aussen} />}
        </article>)}
        {summary.length === 0 && <p>Keine Person gefunden.</p>}
      </div>
    </section>}
    <section className="card">
      <h2>{data.canManageAll ? 'Alle Plätze im Verein' : 'Meine Plätze'}</h2>
      <p className="muted">Die freie Zahl wird automatisch berechnet (Kapazität minus Belegung).
        {data.canManageAll
          ? ' Als Stationsleitung können Sie alle Plätze anpassen und Stationsplätze anlegen.'
          : ' Sie pflegen Ihre eigenen Plätze selbst.'}
        {' '}Die Zuweisung von Fällen zu Personen und Plätzen erfolgt in der Fallakte.</p>
      {notice && <p className="ok" role="status">{notice}</p>}
      {error && <p className="error" role="alert">{error}</p>}
      <div className="place-actions">
        <IconButton icon="plus" label="Platz anlegen" mode={buttonDisplayMode}
          disabled={saving || data.stations.length === 0} onClick={openCreate} />
      </div>
      {data.stations.length === 0 &&
        <p className="error" role="alert">Für diesen Verein ist keine aktive Station verfügbar.</p>}
      <div className="place-filters">
        <label>Ort<select value={placeKindFilter} onChange={e => setPlaceKindFilter(e.target.value)}>
          <option value="">Alle Orte</option>
          <option value="innen">Innen</option>
          <option value="aussen">Außen</option>
        </select></label>
        {placeTeams.length > 0 && <label>Team<select value={placeTeamFilter}
          onChange={e => setPlaceTeamFilter(e.target.value)}>
          <option value="">Alle Teams</option>
          {placeTeams.map(team => <option key={team.id} value={team.id}>{team.name}</option>)}
        </select></label>}
        <label className="check place-free-filter">
          <input type="checkbox" checked={onlyFree} onChange={e => setOnlyFree(e.target.checked)} />
          Nur freie Plätze</label>
      </div>
      {data.places.length === 0
        ? <p>Noch keine Plätze angelegt.</p>
        : visiblePlaces.length === 0
          ? <p>Keine Plätze für diese Auswahl.</p>
          : <div className="place-grid">
          {visiblePlaces.map(place => <article key={place.id} className={place.isActive ? 'place-card' : 'place-card inactive'}>
            <div className="place-head">
              <strong>{data.canManageAll && place.ownerName ? place.ownerName : place.name}</strong>
              <span className="badge">{place.locationLabel}</span>
              {!place.isActive
                ? <span className="badge muted-badge">Deaktiviert</span>
                : place.free > 0
                  ? <span className="badge place-status-free">Frei</span>
                  : <span className="badge place-status-full">Voll belegt</span>}
            </div>
            {data.canManageAll && place.ownerName && <p className="muted">Persönlicher Name: {place.name}</p>}
            <p className="badges">{place.purposeLabels.map(label =>
              <span key={label} className="badge purpose">{label}</span>)}</p>
            <p className="place-free">{place.isActive
              ? <><strong>{place.free}</strong> frei
                <span> von {place.capacity} · {place.occupied} belegt</span></>
              : 'Deaktiviert – nicht belegbar'}</p>
            {place.isActive && <CapacityBar label="Kapazität" counts={place} />}
            {(place.ownerTeams?.length ?? 0) > 0 &&
              <p className="muted">Team: {place.ownerTeams!.map(team => team.name).join(', ')}</p>}
            <p className="muted">{place.stationName ?? 'Station'}
              {' · '}{place.ownerName ?? 'Stationsplatz'}</p>
            {place.notes && <p>{place.notes}</p>}
            {place.canEdit && <div className="place-actions">
              <IconButton icon="edit" className="ghost" mode={buttonDisplayMode}
                disabled={saving} onClick={() => edit(place)}
                label={`Platz ${place.name} bearbeiten`} visibleLabel="Bearbeiten" />
              <IconButton icon={place.isActive ? 'void' : 'check'} className="ghost"
                mode={buttonDisplayMode} disabled={saving}
                onClick={() => void toggleActive(place)}
                label={place.isActive ? `Platz ${place.name} deaktivieren` : `Platz ${place.name} aktivieren`}
                visibleLabel={place.isActive ? 'Deaktivieren' : 'Aktivieren'} />
            </div>}
          </article>)}
        </div>}
    </section>
    {formOpen && <FormSheet open
      title={editingId === null ? 'Platz anlegen' : 'Platz bearbeiten'}
      subtitle="Nach dem Speichern geht es zurück in dieselbe Plätze-Liste mit Filter und Suche."
      dirty={formDirty} busy={saving} buttonDisplayMode={buttonDisplayMode}
      onClose={() => setFormOpen(false)}>
      <form className="place-form" onSubmit={save}>
        {formError && <p className="error" role="alert">{formError}</p>}
        <div className="form-grid">
          <label>{isCaregiverPlace ? 'Persönlicher Name (optional)' : 'Name (optional)'}
            <input maxLength={160}
              placeholder={locationKind === 'aussen' ? 'z. B. Garten' : 'z. B. Box 1'}
              value={name} onChange={e => setName(e.target.value)} /></label>
          <label>Station<select required value={stationId}
            onChange={e => setStationId(Number(e.target.value))}>
            {editingId !== null && !data.stations.some(station => station.id === stationId) &&
              <option value={stationId} disabled>
                {data.places.find(place => place.id === editingId)?.stationName ?? 'Station'} (deaktiviert)
              </option>}
            {data.stations.map(station =>
              <option key={station.id} value={station.id}>{station.name} ({station.code})</option>)}
          </select></label>
          {allowedKinds.length > 1
            ? <label>Art<select value={locationKind} onChange={e => chooseKind(e.target.value)}>
                {data.locations.filter(location => allowedKinds.includes(location.key)).map(location =>
                  <option key={location.key} value={location.key}>{location.label}</option>)}
              </select></label>
            : <p className="place-kind"><span>Art</span>
                <strong>{locationKind === 'aussen' ? 'Außenplatz' : 'Innenplatz'}</strong></p>}
          <label>Kapazität<input type="number" inputMode="numeric" required min={1} max={1000} step={1}
            value={capacity} onChange={e => setCapacity(e.target.value)} /></label>
          {data.canManageAll && <label>Gehört zu<select value={ownerMembershipId}
            onChange={e => chooseOwner(e.target.value)}>
            <option value="">Stationsplatz (keine Person)</option>
            {data.members.map(member =>
              <option key={member.membershipId} value={member.membershipId}>
                {member.displayName}{member.membershipId === data.viewerMembershipId ? ' (ich)' : ''}
              </option>)}
          </select></label>}
        </div>
        {legacyPurposes
          ? <fieldset className="purposes">
              <legend>Bestehende Zwecke</legend>
              <p>{purposes.map(purpose =>
                data.purposes.find(option => option.key === purpose)?.label ?? purpose).join(', ')}
                {' '}bleiben erhalten.</p>
              <button type="button" className="ghost"
                onClick={() => chooseKind(allowedKinds.includes(locationKind)
                  ? locationKind : allowedKinds[0])}>
                Auf einfache Zwecke umstellen</button>
            </fieldset>
          : isCaregiverPlace && locationKind === 'aussen'
            ? <fieldset className="purposes">
                <legend>Zweck</legend>
                <p><strong>Gehege</strong></p>
                <label className="check">
                  <input type="checkbox" checked={purposes.includes('auswilderung')}
                    onChange={e => setPurposes(current => e.target.checked
                      ? [...new Set([...current, 'gehege', 'auswilderung'])]
                      : current.filter(purpose => purpose !== 'auswilderung'))} />
                  Auch für Auswilderung geeignet</label>
                <label className="check">
                  <input type="checkbox" checked={purposes.includes('winterschlaf')}
                    onChange={e => setPurposes(current => e.target.checked
                      ? [...new Set([...current, 'gehege', 'winterschlaf'])]
                      : current.filter(purpose => purpose !== 'winterschlaf'))} />
                  Auch für Winterschlaf geeignet</label>
              </fieldset>
            : <fieldset className="purposes">
                <legend>{isCaregiverPlace ? 'Zweck' : 'Zwecke (mehrere möglich)'}</legend>
                <div className="purpose-grid">
                  {data.purposes
                    .filter(purpose => allowedPurposes === null || allowedPurposes.includes(purpose.key))
                    .map(purpose => <label key={purpose.key} className="check">
                      <input type="checkbox" checked={purposes.includes(purpose.key)}
                        onChange={e => setPurposes(current => e.target.checked
                          ? [...current, purpose.key]
                          : current.filter(key => key !== purpose.key))} />
                      {purpose.label}</label>)}
                </div>
              </fieldset>}
        <label>Notizen<textarea rows={3} maxLength={2000}
          placeholder="Optional"
          value={notes} onChange={e => setNotes(e.target.value)} /></label>
        <label className="check"><input type="checkbox" checked={isActive}
          onChange={e => setIsActive(e.target.checked)} /> Aktiv (belegbar)</label>
        {purposes.length === 0 && <p className="error" role="alert">Bitte mindestens einen Zweck auswählen.</p>}
        <div className="form-sheet-actions">
          <IconButton type="submit" icon="save" mode={buttonDisplayMode}
            disabled={saving || purposes.length === 0}
            label={saving ? 'Speichern läuft …'
              : editingId === null ? 'Platz anlegen' : 'Änderungen speichern'} />
          <IconButton icon="close" className="ghost form-sheet-cancel-action"
            mode={buttonDisplayMode} label="Abbrechen" disabled={saving}
            onClick={event => {
              event.currentTarget.closest('.form-sheet')
                ?.querySelector<HTMLButtonElement>('.form-sheet-close')?.click();
            }} />
        </div>
      </form>
    </FormSheet>}
  </>;
}

// Eine Diagnose-/Behandlungszeile der Fallaufnahme (#252):
// Listenauswahl und/oder Freitext, eigener Idempotency-Key,
// saved markiert den Teilfehler-Retry ohne Duplikat.
type IntakeClinicalRow = {
  // id bleibt stabil (React-Key, sonst Fokusverlust beim Tippen),
  // key ist der Idempotency-Key und wechselt bei jeder Änderung.
  // entryId/images: Diagnosebilder haengen am gespeicherten
  // Diagnose-Eintrag, Teilfehler-Retry laedt nur den Rest.
  id: string; key: string; listId: string; text: string; saved: boolean;
  entryId: number | null; images: PendingImage[];
};
function emptyClinicalRow(): IntakeClinicalRow {
  return { id: newClinicalKey(), key: newClinicalKey(),
    listId: '', text: '', saved: false, entryId: null, images: [] };
}

type IntakeFields = {
  intakeAt: string; finderName: string; findLocation: string;
  animalName: string; intakeReason: string; weightGrams: string; sex: string;
  ageClass: string; notes: string;
};
function nowLocal(): string {
  // Das Backend liest intakeAt als Europe/Berlin-Wandzeit, daher den
  // Default unabhaengig von der Geraete-Zeitzone in Berlin erzeugen.
  return berlinDateTimeInput();
}
function newIdempotencyKey(): string {
  // ANNAHME: crypto.randomUUID verfuegbar (moderne Browser, HTTPS);
  // Fallback haelt Doppel-Submit-Schutz auch ohne sie aufrecht.
  if (typeof crypto !== 'undefined' && 'randomUUID' in crypto) return crypto.randomUUID();
  return `key-${Date.now()}-${Math.random().toString(36).slice(2)}-${Math.random().toString(36).slice(2)}`;
}
const emptyIntake = (): IntakeFields => ({
  intakeAt: nowLocal(), finderName: '', findLocation: '',
  animalName: '', intakeReason: '', weightGrams: '', sex: '', ageClass: '',
  notes: '',
});

// Freie Stationsplätze aus den bestehenden Zuweisungs-Kandidaten
// (#169). Die Aufnahme reserviert keine eigene Kapazität: Nach dem
// Anlegen läuft die normale Stations-Zuweisung mit Platz, deren
// Serverprüfung Überbuchung auch bei parallelen Aufnahmen verhindert.
type IntakePlace = {
  id: number; name: string; stationId: number;
  ownerMembershipId: number | null; locationLabel?: string;
  purposeLabels?: string[]; capacity: number; occupied: number; free: number;
};
function intakePlaceLabel(place: IntakePlace, stationName?: string): string {
  const details = [
    stationName,
    place.locationLabel,
    ...(place.purposeLabels ?? []),
    `${place.free} von ${place.capacity} frei`,
  ].filter(Boolean).join(' · ');
  // Keine Roh-Codes in der sichtbaren UI (#169): gleichnamige
  // Boxen unterscheiden Standort/Zweck/Freikapazität, nicht die ID.
  return details ? `${place.name} (${details})` : place.name;
}

function IntakeForm({ tenant, csrfToken, onCsrfToken, visible, returnTo, onBack, onCreated, onOpenCase, buttonDisplayMode }: {
  tenant: Tenant; csrfToken: string; onCsrfToken: (token: string) => void;
  buttonDisplayMode?: ButtonDisplayMode;
  visible: boolean; returnTo: IntakeReturnView; onBack: () => void; onCreated: () => void;
  onOpenCase: (caseId: number, openLabel: boolean) => void;
}) {
  const [fields, setFields] = useState<IntakeFields>(emptyIntake);
  const activeStations = tenant.stations.filter(s => s.isActive !== false);
  const [stationId, setStationId] = useState<number | null>(activeStations[0]?.id ?? null);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [generalError, setGeneralError] = useState('');
  const [submitting, setSubmitting] = useState(false);
  const [createdNumber, setCreatedNumber] = useState('');
  const [createdCaseId, setCreatedCaseId] = useState<number | null>(null);
  const canAssign = tenant.permissions.includes('*')
    || tenant.permissions.includes('cases.assign');
  const [intakePlaces, setIntakePlaces] = useState<IntakePlace[]>([]);
  const [placesLoading, setPlacesLoading] = useState(false);
  const [placesError, setPlacesError] = useState('');
  const [placesReload, setPlacesReload] = useState(0);
  const [selectedPlaceId, setSelectedPlaceId] = useState('');
  const [reservedPlaceName, setReservedPlaceName] = useState('');
  const [assignmentError, setAssignmentError] = useState('');
  const [assignmentSaving, setAssignmentSaving] = useState(false);
  const intakeRunRef = useRef(0);
  // Strukturierte Kontakt-/Ueberbringer-Angaben (#159) wie
  // Kontaktperson: Overlay + Zusammenfassung statt Freitext.
  const [finderContact, setFinderContact] = useState<ContactPerson | null>(null);
  const [deliveredBy, setDeliveredBy] = useState<ContactPerson | null>(null);
  type EditorTarget = 'finderContact' | 'deliveredBy';
  const [editorTarget, setEditorTarget] = useState<EditorTarget | null>(null);
  const contactEditorOpen = editorTarget !== null;
  // Feldfehler je Overlay-Ziel: Kontakt- und Ueberbringer-Fehler
  // duerfen einander nicht ueberschreiben, beide bleiben sichtbar.
  const [contactErrorsByTarget, setContactErrorsByTarget] =
    useState<Partial<Record<EditorTarget, Record<string, string>>>>({});
  const contactErrors = editorTarget ? contactErrorsByTarget[editorTarget] : undefined;
  const contactTriggerRef = useRef<HTMLButtonElement>(null);
  const headingRef = useRef<HTMLHeadingElement>(null);
  useEffect(() => { if (visible) headingRef.current?.focus(); }, [visible]);
  // Wechsel Formular -> Erfolgsseite: Submit-Button wird unmountet,
  // Fokus auf die Erfolgs-Überschrift statt ans Dokumentende.
  useEffect(() => {
    if (visible && createdNumber) headingRef.current?.focus();
  }, [visible, createdNumber]);
  const resetForm = useCallback(() => {
    intakeRunRef.current += 1;
    setFields(emptyIntake()); setErrors({}); setGeneralError('');
    setFinderContact(null); setDeliveredBy(null);
    setCreatedCaseId(null); setCreatedNumber(''); setEditorTarget(null);
    setContactErrorsByTarget({}); setDiagnoses([emptyClinicalRow()]);
    setDiagnosisRemoveId(null);
    setTreatment(emptyClinicalRow()); setTreatmentImages([]);
    setTreatmentEntryId(null);
    setClinicalError('');
    setSelectedPlaceId(''); setReservedPlaceName('');
    setPlacesLoading(false); setPlacesError('');
    setAssignmentError(''); setAssignmentSaving(false);
    setIntakeImages([]); setPhotoError(''); setPhotoSaving(false);
    // Belegung kann sich durch die Aufnahme geändert haben: freie
    // Plätze beim nächsten Öffnen frisch laden statt alte Auswahl
    // oder alte Freizahlen zu zeigen.
    setPlacesReload(value => value + 1);
    setIdempotencyKey(newIdempotencyKey());
  }, []);
  // Erfolg nur auf der Formularseite zeigen: Verlassen setzt zurück,
  // damit Wiederöffnen kein altes Ergebnis mit Kontakt-PII zeigt.
  // Entwurf ohne Erfolg bleibt dagegen erhalten.
  useEffect(() => {
    if (!visible) { setEditorTarget(null); if (createdNumber) resetForm(); }
  }, [visible, createdNumber, resetForm]);
  // Unberührtes Formular bekommt beim Öffnen eine frische Aufnahmezeit.
  useEffect(() => {
    if (!visible || createdNumber || finderContact || deliveredBy || diagnoses.some(d => d.listId || d.text.trim() || d.images.length > 0) || treatment.listId || treatment.text.trim() || selectedPlaceId || intakeImages.length > 0 || treatmentImages.length > 0) return;
    setFields(current => Object.entries(current).every(([key, value]) =>
      key === 'intakeAt' || value === '')
      ? { ...current, intakeAt: nowLocal() } : current);
  }, [visible]); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => {
    if (stationId === null || !activeStations.some(station => station.id === stationId)) {
      setStationId(activeStations[0]?.id ?? null);
    }
  }, [tenant.stations]); // eslint-disable-line react-hooks/exhaustive-deps
  const [clinicalLists, setClinicalLists] = useState<ClinicalListItem[]>([]);
  // Diagnosen je Diagnose einzeln hinzufuegen (#252): jede Zeile
  // wird ein eigener klinischer Diagnose-Eintrag mit eigenem
  // Idempotency-Key; gespeicherte Zeilen bleiben beim Teilfehler-
  // Retry aussen vor, damit nichts doppelt entsteht.
  const [diagnoses, setDiagnoses] = useState<IntakeClinicalRow[]>(
    () => [emptyClinicalRow()]);
  // Diagnose entfernen nur nach Bestaetigung im Popup (#252):
  // der Muelleimer merkt sich nur die Zeile, entfernt wird erst
  // nach ausdruecklichem Bestaetigen, Abbrechen laesst alles stehen.
  const [diagnosisRemoveId, setDiagnosisRemoveId] =
    useState<string | null>(null);
  // Behandlung direkt bei der Aufnahme wie klinischer Eintrag
  // inkl. Behandlungsliste, Freitext und Bildern (#252).
  const [treatment, setTreatment] = useState<IntakeClinicalRow>(
    emptyClinicalRow);
  const [treatmentImages, setTreatmentImages] = useState<PendingImage[]>([]);
  const [treatmentEntryId, setTreatmentEntryId] = useState<number | null>(null);
  const [clinicalError, setClinicalError] = useState('');
  const [clinicalSaving, setClinicalSaving] = useState(false);
  // Fotos direkt bei der Aufnahme (Kategorie Eingang): Fall wird
  // zuerst angelegt, Bilder danach hochgeladen; Teilfehler steht
  // auf der Erfolgsseite mit Retry nur fuer den Rest.
  const [intakeImages, setIntakeImages] = useState<PendingImage[]>([]);
  const [photoError, setPhotoError] = useState('');
  const [photoSaving, setPhotoSaving] = useState(false);
  const [idempotencyKey, setIdempotencyKey] = useState(newIdempotencyKey);
  useEffect(() => {
    let cancelled = false;
    loadClinicalLists(tenant.id)
      .then(data => { if (!cancelled) setClinicalLists(data.items.filter(i => i.isActive)); })
      .catch(() => { if (!cancelled) setClinicalLists([]); });
    return () => { cancelled = true; };
  }, [tenant.id]);
  // Freie Stationsplätze erst laden, wenn die Aufnahme sichtbar
  // ist. Ohne cases.assign gar nicht anfragen; der Server prüft
  // dasselbe Recht erneut und liefert sonst 403 ohne Daten.
  useEffect(() => {
    if (!visible || !canAssign || (createdNumber && !assignmentError)) {
      // Abbrechen/Verlassen darf keinen Ladezustand hinterlassen:
      // der abgebrochene Request setzt ihn wegen cancelled nicht
      // zurueck, sonst bleibt die Boxauswahl beim Wiederoeffnen
      // deaktiviert (#267).
      setPlacesLoading(false);
      return undefined;
    }
    let cancelled = false;
    setPlacesLoading(true); setPlacesError('');
    fetch(`api/case-assignments.php?tenantId=${tenant.id}&candidates=1`)
      .then(async response => {
        const data = await response.json().catch(() => ({}));
        if (!response.ok) {
          throw new Error(data.error
            || 'Freie Plätze konnten nicht geladen werden.');
        }
        return data as { candidates?: { places?: IntakePlace[] } | null };
      })
      .then(data => {
        if (cancelled) return;
        const places = (data.candidates?.places ?? []).filter(place =>
          place.ownerMembershipId === null && place.free > 0);
        setIntakePlaces(places);
        setSelectedPlaceId(current => current
          && places.some(place => String(place.id) === current
            && place.stationId === stationId) ? current : '');
      })
      .catch(loadError => {
        if (!cancelled) {
          setIntakePlaces([]);
          setPlacesError(loadError instanceof Error ? loadError.message
            : 'Freie Plätze konnten nicht geladen werden.');
        }
      })
      .finally(() => { if (!cancelled) setPlacesLoading(false); });
    return () => { cancelled = true; };
    // stationId nur zur Bereinigung einer veralteten Auswahl beim
    // Laden; Stationswechsel selbst lädt keine neue Liste, weil die
    // Kandidaten alle Stationen des Vereins enthalten.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [visible, createdNumber, assignmentError, canAssign, tenant.id, placesReload]);
  const stationPlaces = stationId === null ? []
    : intakePlaces.filter(place => place.stationId === stationId);
  const selectedPlace = stationPlaces.find(place =>
    String(place.id) === selectedPlaceId) ?? null;
  const selectedStationName = activeStations.find(
    station => station.id === stationId)?.name;

  const set = (key: keyof IntakeFields) => (e: React.ChangeEvent<HTMLInputElement | HTMLTextAreaElement>) =>
    setFields(f => ({ ...f, [key]: e.target.value }));
  const fieldError = (key: string) => errors[key]
    ? <span className="field-error" role="alert">{errors[key]}</span> : null;
  // Server-Feldfehler eines Personen-Overlays auch an der
  // Zusammenfassung zeigen, damit Fehler beider Overlays sichtbar
  // sind, obwohl nur eines geoeffnet sein kann.
  const personFieldErrors = (prefix: string) => Object.entries(errors)
    .filter(([key]) => key.startsWith(prefix))
    .map(([key, message]) => <span key={key} className="field-error" role="alert">{message}</span>);
  const clearPersonErrors = (target: EditorTarget) => {
    const prefix = target === 'finderContact' ? 'finderContactDetails.'
      : 'deliveredByDetails.';
    setContactErrorsByTarget(current => ({ ...current, [target]: undefined }));
    setErrors(current => Object.fromEntries(
      Object.entries(current).filter(([key]) => !key.startsWith(prefix))));
  };

  // Diagnosen und Behandlung nach der Fallanlage speichern
  // (#252): jede Diagnose einzeln inkl. Diagnosebildern,
  // Behandlung inkl. Bildern. Teilfehler ohne doppelten Fall:
  // gespeicherte Zeilen sind markiert, der Retry auf der
  // Erfolgsseite speichert nur den Rest; Bilder haengen am
  // jeweils gespeicherten Eintrag.
  async function saveIntakeClinical(caseId: number) {
    const pendingDiagnoses = diagnoses.filter(row =>
      (!row.saved && (row.listId || row.text.trim()))
      || (row.entryId !== null && row.images.length > 0));
    const pendingTreatment = !treatment.saved
      && (treatment.listId || treatment.text.trim()) ? treatment : null;
    if (pendingDiagnoses.length === 0 && !pendingTreatment
      && treatmentImages.length === 0) return;
    setClinicalSaving(true); setClinicalError('');
    const failures: string[] = [];
    try {
      for (const row of pendingDiagnoses) {
        let entryId = row.entryId;
        if (!row.saved) {
          try {
            const result = await postJson('api/case-clinical.php', {
              tenantId: tenant.id, caseId, entryType: 'diagnosis',
              entryKind: 'normal', occurredAt: fields.intakeAt,
              listItemId: row.listId ? Number(row.listId) : undefined,
              listKey: row.listId ? 'diagnosis' : undefined,
              freeText: row.text.trim() || undefined,
              idempotencyKey: row.key,
            }, csrfToken, onCsrfToken);
            const created = result.entry as { id?: unknown } | undefined;
            if (typeof created?.id !== 'number') {
              throw new Error('Eine Diagnose konnte nicht gespeichert werden.');
            }
            entryId = created.id;
            setDiagnoses(current => current.map(item =>
              item.id === row.id
                ? { ...item, saved: true, entryId } : item));
          } catch (error) {
            failures.push(error instanceof Error ? error.message
              : 'Eine Diagnose konnte nicht gespeichert werden.');
            continue;
          }
        }
        if (entryId !== null && row.images.length > 0) {
          try {
            await uploadLinkedImages({
              tenantId: tenant.id, caseId,
              link: { clinicalEntryId: entryId }, images: row.images,
              csrfToken, onCsrfToken,
              onUploaded: uploaded => setDiagnoses(current =>
                current.map(item => item.id === row.id
                  ? { ...item, images: item.images.filter(
                      image => image.key !== uploaded.key) }
                  : item)),
            });
          } catch (error) {
            failures.push(error instanceof Error ? error.message
              : 'Die Diagnosebilder konnten nicht hochgeladen werden.');
          }
        }
      }
      let entryId = treatmentEntryId;
      if (pendingTreatment) {
        try {
          const result = await postJson('api/case-clinical.php', {
            tenantId: tenant.id, caseId, entryType: 'treatment',
            entryKind: 'normal', occurredAt: fields.intakeAt,
            listItemId: pendingTreatment.listId
              ? Number(pendingTreatment.listId) : undefined,
            listKey: pendingTreatment.listId ? 'treatment' : undefined,
            freeText: pendingTreatment.text.trim() || undefined,
            idempotencyKey: pendingTreatment.key,
          }, csrfToken, onCsrfToken);
          const created = result.entry as { id?: unknown } | undefined;
          if (typeof created?.id !== 'number') {
            throw new Error('Die Behandlung konnte nicht gespeichert werden.');
          }
          entryId = created.id;
          setTreatmentEntryId(entryId);
          setTreatment(current => ({ ...current, saved: true }));
        } catch (error) {
          failures.push(error instanceof Error ? error.message
            : 'Die Behandlung konnte nicht gespeichert werden.');
        }
      }
      if (entryId !== null && treatmentImages.length > 0) {
        try {
          await uploadLinkedImages({
            tenantId: tenant.id, caseId,
            link: { clinicalEntryId: entryId }, images: treatmentImages,
            csrfToken, onCsrfToken,
            onUploaded: uploaded => setTreatmentImages(previous =>
              previous.filter(item => item.key !== uploaded.key)),
          });
        } catch (error) {
          failures.push(error instanceof Error ? error.message
            : 'Die Behandlungsbilder konnten nicht hochgeladen werden.');
        }
      }
      if (failures.length > 0) setClinicalError(failures.join(' '));
    } finally {
      setClinicalSaving(false);
    }
  }

  // Gemeinsamer POST mit einmaligem CSRF-Retry für Fallanlage und
  // anschließende Box-Reservierung. Der Idempotency-Key der
  // Fallanlage bzw. der Replay der Zuweisung macht den Retry sicher.
  async function postIntakeJson(url: string, payload: unknown) {
    const request = (token: string) => fetch(url, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-HogCare-Request': '1', 'X-CSRF-Token': token,
      },
      body: JSON.stringify(payload),
    });
    let response = await request(csrfToken);
    let data = await response.json().catch(() => ({}));
    if (response.status === 403 && data.code === 'csrf_invalid') {
      const me = await fetch('api/me.php');
      const fresh = me.ok
        ? await me.json().catch(() => null) as AuthResponse | null : null;
      if (fresh?.csrfToken) {
        onCsrfToken(fresh.csrfToken);
        response = await request(fresh.csrfToken);
        data = await response.json().catch(() => ({}));
      }
    }
    return { response, data };
  }

  // Box über die bestehende Zuweisungslogik reservieren (#169):
  // Ziel Station + konkreter Stationsplatz, Kapazität prüft der
  // Server transaktionssicher. Ein Fehler macht die Aufnahme nicht
  // rückgängig, sondern steht ehrlich auf der Erfolgsseite mit
  // erneutem Versuch (z. B. wenn der Platz parallel belegt wurde).
  async function reserveSelectedPlace(caseId: number, place: IntakePlace,
    targetStationId: number, run: number) {
    setAssignmentSaving(true); setAssignmentError('');
    try {
      const { response, data } = await postIntakeJson(
        'api/case-assignments.php', {
          tenantId: tenant.id, caseId, action: 'assign',
          targetType: 'station', stationId: targetStationId,
          placeId: place.id, expectedCurrentAssignmentId: null,
        });
      if (!response.ok) {
        throw new Error(data.error
          || 'Die Box konnte nicht reserviert werden.');
      }
      if (intakeRunRef.current === run) {
        setReservedPlaceName(data.case?.assignment?.placeName ?? place.name);
        setAssignmentError('');
      }
      return true;
    } catch (error) {
      if (intakeRunRef.current === run) {
        setReservedPlaceName('');
        setAssignmentError(error instanceof Error ? error.message
          : 'Die Box konnte nicht reserviert werden.');
        // Boxliste immer frisch laden: Bei identischer
        // Fehlermeldung ändert sich assignmentError nicht, der
        // Lade-Effekt liefe sonst nicht und eine inzwischen
        // belegte Box bliebe als veraltete Auswahl stehen.
        setPlacesReload(value => value + 1);
      }
      return false;
    } finally {
      if (intakeRunRef.current === run) setAssignmentSaving(false);
    }
  }

  async function uploadIntakePhotos(caseId: number) {
    if (intakeImages.length === 0) return;
    setPhotoSaving(true); setPhotoError('');
    try {
      await uploadLinkedImages({
        tenantId: tenant.id, caseId, link: {}, images: intakeImages,
        csrfToken, onCsrfToken,
        onUploaded: uploaded => setIntakeImages(previous =>
          previous.filter(item => item.key !== uploaded.key)),
      });
    } catch (error) {
      setPhotoError(error instanceof Error ? error.message
        : 'Die Fotos konnten nicht hochgeladen werden.');
    } finally {
      setPhotoSaving(false);
    }
  }

  async function submit(event: React.FormEvent) {
    event.preventDefault();
    if (submitting || stationId === null) return;
    const invalidImages = linkedImagesError(intakeImages)
      || diagnoses.map(row => linkedImagesError(row.images)).find(Boolean)
      || linkedImagesError(treatmentImages);
    if (invalidImages) { setGeneralError(invalidImages); return; }
    // Diagnose-/Behandlungsbilder brauchen einen Eintrag: ohne
    // Liste und Freitext gaebe es nichts, woran sie haengen (#252).
    if (diagnoses.some(row => row.images.length > 0 && !row.listId
      && !row.text.trim())) {
      setGeneralError('Bitte zur Diagnose eine Auswahl oder einen '
        + 'Freitext ergänzen, damit die Diagnosebilder gespeichert '
        + 'werden können.');
      return;
    }
    if (treatmentImages.length > 0 && !treatment.listId
      && !treatment.text.trim()) {
      setGeneralError('Bitte zur Behandlung eine Auswahl oder einen '
        + 'Freitext ergänzen, damit die Behandlungsbilder gespeichert '
        + 'werden können.');
      return;
    }
    setSubmitting(true); setErrors({}); setGeneralError('');
    setAssignmentError(''); setReservedPlaceName('');
    const run = intakeRunRef.current;
    const placeToReserve = selectedPlace;
    const targetStationId = stationId;
    const payload = {
      tenantId: tenant.id, stationId, idempotencyKey,
      intakeAt: fields.intakeAt, finderName: fields.finderName, findLocation: fields.findLocation,
      finderContactDetails: finderContact || undefined,
      deliveredByDetails: deliveredBy || undefined,
      animalName: fields.animalName || undefined,
      intakeReason: fields.intakeReason || undefined,
      weightGrams: fields.weightGrams === '' ? undefined : Number(fields.weightGrams),
      sex: fields.sex || undefined, ageClass: fields.ageClass || undefined,
      notes: fields.notes || undefined,
    };
    try {
      const { response, data } = await postIntakeJson('api/cases.php', payload);
      if (!response.ok) {
        if (data.fields) {
          const fieldErrors = Object.fromEntries(
            Object.entries(data.fields).filter(([, v]) => typeof v === 'string')) as Record<string, string>;
          setErrors(fieldErrors);
          // Server-Feldfehler aller Personen-Overlays ins jeweilige
          // Formular zurueckspielen (kein break: Kontakt- und
          // Ueberbringer-Fehler bleiben beide erhalten und stehen
          // zusaetzlich an den Zusammenfassungen); geoeffnet wird
          // das erste fehlerhafte Overlay. Entwurf bleibt erhalten.
          const errorsByTarget: Partial<Record<EditorTarget, Record<string, string>>> = {};
          for (const [prefix, target] of [
            ['finderContactDetails.', 'finderContact'],
            ['deliveredByDetails.', 'deliveredBy'],
          ] as const) {
            const personErrors = Object.fromEntries(
              Object.entries(fieldErrors)
                .filter(([key]) => key.startsWith(prefix))
                .map(([key, message]) => [key.slice(prefix.length), message]));
            if (Object.keys(personErrors).length > 0) errorsByTarget[target] = personErrors;
          }
          setContactErrorsByTarget(errorsByTarget);
          const firstTarget = (['finderContact', 'deliveredBy'] as const)
            .find(target => errorsByTarget[target]);
          if (firstTarget) setEditorTarget(firstTarget);
        }
        throw new Error(data.error || 'Aufnahme fehlgeschlagen. Bitte erneut versuchen.');
      }
      const caseId = Number(data.case?.id);
      if (!Number.isSafeInteger(caseId) || caseId < 1) {
        throw new Error('Der Fall wurde gespeichert, aber die Fallnummer kann nicht geladen werden. Bitte laden Sie die Seite neu.');
      }
      setCreatedNumber(data.case?.caseNumber ?? '');
      setCreatedCaseId(caseId);
      await uploadIntakePhotos(caseId);
      if (placeToReserve) {
        await reserveSelectedPlace(caseId, placeToReserve, targetStationId, run);
      }
      await saveIntakeClinical(caseId);
      // Listen-Reload erst nach Box-Reservierung, Diagnosen und Behandlung:
      // CasesView bleibt hinter der Aufnahme gemountet und wuerde
      // sonst sofort laden und den neuen Fall ohne Box/Diagnose
      // zeigen, ohne spaeteren Reload zur Korrektur.
      onCreated();
    } catch (error) {
      setGeneralError(error instanceof Error ? error.message : 'Aufnahme fehlgeschlagen. Bitte erneut versuchen.');
    } finally {
      setSubmitting(false);
    }
  }

  async function persistContact(value: ContactPerson | null) {
    if (editorTarget === 'finderContact') {
      setFinderContact(value); clearPersonErrors('finderContact');
      // Finder aus Kontakt: Der Kontaktname ist der Findername und
      // wird ins Pflichtfeld uebernommen (nicht doppelt tippen).
      if (value?.name.trim()) {
        setFields(f => ({ ...f, finderName: value.name.trim() }));
        setErrors(current => Object.fromEntries(
          Object.entries(current).filter(([key]) => key !== 'finderName')));
      }
      return;
    }
    if (editorTarget === 'deliveredBy') {
      setDeliveredBy(value); clearPersonErrors('deliveredBy'); return;
    }
  }

  function openContactEditor(event: React.MouseEvent<HTMLButtonElement>,
    target: EditorTarget) {
    if (event) contactTriggerRef.current = event.currentTarget;
    // Gespeicherte Server-Feldfehler dieses Ziels anzeigen statt
    // loeschen; Fehler des anderen Overlays bleiben erhalten.
    setEditorTarget(target);
  }

  function closeContactEditor() {
    setEditorTarget(null);
    window.requestAnimationFrame(() => contactTriggerRef.current?.focus());
  }

  if (activeStations.length === 0) {
    return <section className="card"><button type="button" className="ghost" disabled={submitting} onClick={onBack}>← {intakeReturnLabel(returnTo)}</button><h2 ref={headingRef} tabIndex={-1}>Fall aufnehmen</h2>
      <p>Für diesen Verein ist keine aktive Station verfügbar.</p></section>;
  }
  if (createdNumber) {
    const successBusy = submitting || assignmentSaving || clinicalSaving || photoSaving;
    const createdStation = activeStations.find(station => station.id === stationId);
    return <section className="card intake-success" aria-live="polite">
      <p className="eyebrow">Aufnahme abgeschlossen</p>
      <h2 ref={headingRef} tabIndex={-1}>Fall aufgenommen</h2>
      <p>Fallnummer</p><p className="big case-number">{createdNumber}</p>
      <dl className="intake-success-details">
        {fields.animalName.trim() && <div><dt>Tiername</dt><dd>{fields.animalName.trim()}</dd></div>}
        {createdStation && <div><dt>Station</dt><dd>{createdStation.name}</dd></div>}
        <div><dt>Box/Platz</dt><dd>{reservedPlaceName
          ? `${reservedPlaceName} (reserviert)`
          : assignmentSaving ? 'Reservierung läuft …'
          : assignmentError ? 'Über die Aufnahme nicht reserviert'
          : 'Keine Box zugewiesen'}</dd></div>
      </dl>
      {assignmentError && <>
        <p className="error" role="alert">Der Fall ist aufgenommen, aber die Box konnte nicht reserviert werden: {assignmentError}</p>
        {placesLoading
          ? <p>Freie Plätze werden neu geladen …</p>
          : stationPlaces.length > 0
            ? <label>Andere freie Box wählen
                <select value={selectedPlaceId} disabled={successBusy}
                  onChange={e => setSelectedPlaceId(e.target.value)}>
                  <option value="">Bitte wählen</option>
                  {stationPlaces.map(place =>
                    <option key={place.id} value={place.id}>{intakePlaceLabel(place, selectedStationName)}</option>)}
                </select>
              </label>
            : <p>Aktuell ist keine freie Box an dieser Station verfügbar. Die Zuweisung kann später in der Fallakte erfolgen.</p>}
        {selectedPlace && stationId !== null && <div className="intake-retry-actions"><IconButton icon="retry"
          label={assignmentSaving ? 'Reservierung läuft …' : 'Box erneut reservieren'}
          mode={buttonDisplayMode} disabled={successBusy || createdCaseId === null}
          onClick={() => {
            if (createdCaseId !== null) {
              // Reload erst nach dem Retry, sonst zeigt die Liste
              // den Fall weiter ohne die reservierte Box.
              void reserveSelectedPlace(createdCaseId, selectedPlace,
                stationId, intakeRunRef.current).then(() => onCreated());
            }
          }} /></div>}
      </>}
      {photoError && intakeImages.length > 0 && <>
        <p className="error" role="alert">Der Fall ist aufgenommen, aber nicht alle Fotos konnten hochgeladen werden: {photoError}</p>
        <div className="intake-retry-actions"><IconButton icon="retry" mode={buttonDisplayMode}
          label={photoSaving ? 'Fotos werden hochgeladen …' : 'Fotos erneut hochladen'}
          disabled={successBusy || createdCaseId === null}
          onClick={() => {
            if (createdCaseId !== null) {
              void uploadIntakePhotos(createdCaseId).then(() => onCreated());
            }
          }} /></div>
      </>}
      {clinicalError && <>
        <p className="error" role="alert">Der Fall ist aufgenommen, aber Diagnosen/Behandlung fehlen noch: {clinicalError}</p>
        <div className="intake-retry-actions"><IconButton icon="retry" mode={buttonDisplayMode}
          label={clinicalSaving ? 'Speichert …' : 'Diagnosen/Behandlung erneut speichern'}
          disabled={successBusy || createdCaseId === null}
          onClick={() => {
            if (createdCaseId !== null) {
              void saveIntakeClinical(createdCaseId).then(() => onCreated());
            }
          }} /></div>
      </>}
      <div className="intake-success-actions">
        <IconButton icon="label" label="Boxenetikett drucken"
          mode={buttonDisplayMode} disabled={successBusy || createdCaseId === null}
          onClick={() => { if (createdCaseId !== null) onOpenCase(createdCaseId, true); }} />
        <IconButton icon="open" label="Fall öffnen" className="ghost"
          mode={buttonDisplayMode} disabled={successBusy || createdCaseId === null}
          onClick={() => { if (createdCaseId !== null) onOpenCase(createdCaseId, false); }} />
        <IconButton icon="plus" label="Weiteren Fall aufnehmen" className="ghost"
          mode={buttonDisplayMode} disabled={successBusy} onClick={() => {
            resetForm(); window.requestAnimationFrame(() => headingRef.current?.focus());
          }} />
        <IconButton icon="list" label={intakeReturnLabel(returnTo)} className="ghost"
          mode={buttonDisplayMode} disabled={successBusy} onClick={onBack} />
      </div>
    </section>;
  }
  return <section className="card intake-card"><button type="button" className="ghost" disabled={submitting} onClick={onBack}>← {intakeReturnLabel(returnTo)}</button><div className="section-heading">
    <div><p className="eyebrow">Neue Aufnahme</p><h2 ref={headingRef} tabIndex={-1}>Fall aufnehmen</h2>
      <p>Die Aufnahme führt in fünf Schritten durch Igel, Fund, Kontakt, Box und Abschluss. Zurück erhält den Entwurf, Abbrechen verwirft ihn.</p></div>
    <span className="badge">* Pflichtangaben</span>
  </div>
    <form id="fallaufnahme-form" className="intake-form" onSubmit={submit}>
      <fieldset className="intake-group intake-section-igel"><legend><span className="intake-step-badge" aria-hidden="true">1</span><span className="sr-only">Schritt 1: </span>Igel</legend>
      <label>Tiername
        <input autoComplete="off" maxLength={190} value={fields.animalName} onChange={set('animalName')} />{fieldError('animalName')}</label>
      <label>Aufnahmegrund
        {clinicalLists.some(i => i.key === 'intake_reason')
          ? <select value={fields.intakeReason}
              onChange={e => setFields(f => ({ ...f, intakeReason: e.target.value }))}>
              <option value="">Bitte wählen</option>
              {clinicalLists.filter(i => i.key === 'intake_reason')
                .map(i => <option key={i.id} value={i.label}>{i.label}</option>)}
            </select>
          : <input autoComplete="off" value={fields.intakeReason} onChange={set('intakeReason')} />}
        {fieldError('intakeReason')}</label>
      <div className="wide intake-diagnoses">
        <strong>Diagnose</strong>
        {diagnoses.map((row, index) => <div key={row.id}
          className="intake-clinical-row intake-diagnosis-row">
          <span className="intake-diagnosis-number"
            aria-hidden="true">{index + 1}</span>
          <div className="intake-diagnosis-fields">
          <select aria-label={`Diagnose ${index + 1}`} value={row.listId}
            disabled={submitting || row.saved}
            onChange={e => setDiagnoses(current => current.map(item =>
              item.id === row.id
                ? { ...item, listId: e.target.value, key: newClinicalKey() }
                : item))}>
            <option value="">Keine Auswahl</option>
            {clinicalLists.filter(i => i.key === 'diagnosis')
              .map(i => <option key={i.id} value={i.id}>{i.label}</option>)}
          </select>
          <label>Freitext
            <textarea rows={2} maxLength={4000} value={row.text}
              aria-label={`Diagnose ${index + 1} Freitext`}
              disabled={submitting || row.saved}
              onChange={e => setDiagnoses(current => current.map(item =>
                item.id === row.id
                  ? { ...item, text: e.target.value, key: newClinicalKey() }
                  : item))} />
          </label>
          <ImagePicker images={row.images} disabled={submitting}
            label="Diagnosebilder" buttonDisplayMode={buttonDisplayMode}
            onChange={images => setDiagnoses(current =>
              current.map(item => item.id === row.id
                ? { ...item, images } : item))} />
          {diagnoses.length > 1 && <IconButton icon="trash" className="ghost"
            label={`Diagnose ${index + 1} entfernen`}
            visibleLabel="Entfernen" mode={buttonDisplayMode}
            disabled={submitting || row.saved}
            onClick={() => setDiagnosisRemoveId(row.id)} />}
          </div>
        </div>)}
        <IconButton icon="plus" className="ghost" label="Diagnose hinzufügen"
          mode={buttonDisplayMode} disabled={submitting}
          onClick={() => setDiagnoses(current =>
            [...current, emptyClinicalRow()])} />
      </div>
      <div className="wide intake-treatment">
        <strong>Behandlung</strong>
        <div className="intake-clinical-row">
          <select aria-label="Behandlung" value={treatment.listId}
            disabled={submitting || treatment.saved}
            onChange={e => setTreatment(current =>
              ({ ...current, listId: e.target.value, key: newClinicalKey() }))}>
            <option value="">Keine Auswahl</option>
            {clinicalLists.filter(i => i.key === 'treatment')
              .map(i => <option key={i.id} value={i.id}>{i.label}</option>)}
          </select>
          <label>Freitext
            <textarea rows={2} maxLength={4000} value={treatment.text}
              disabled={submitting || treatment.saved}
              onChange={e => setTreatment(current =>
                ({ ...current, text: e.target.value, key: newClinicalKey() }))} />
          </label>
        </div>
        <ImagePicker images={treatmentImages} disabled={submitting}
          label="Behandlungsbilder" onChange={setTreatmentImages}
          buttonDisplayMode={buttonDisplayMode} />
      </div>
      <label>Gewicht in Gramm
        <input type="number" min="1" inputMode="numeric" value={fields.weightGrams} onChange={set('weightGrams')} />
        {fieldError('weightGrams')}</label>
      <label>Geschlecht
        <select value={fields.sex}
          onChange={e => setFields(f => ({ ...f, sex: e.target.value }))}>
          <option value="">Bitte wählen</option>
          <option value="Weiblich">Weiblich</option>
          <option value="Männlich">Männlich</option>
          <option value="Unbekannt">Unbekannt</option>
        </select>{fieldError('sex')}</label>
      <label>Alter
        <select value={fields.ageClass}
          onChange={e => setFields(f => ({ ...f, ageClass: e.target.value }))}>
          <option value="">Bitte wählen</option>
          <option value="Baby">Baby</option>
          <option value="Jungtier">Jungtier</option>
          <option value="Ausgewachsen">Ausgewachsen</option>
          <option value="Unbekannt">Unbekannt</option>
        </select>{fieldError('ageClass')}</label>
      <label className="wide intake-notes">Freitext
        <textarea rows={3} value={fields.notes} onChange={set('notes')} />{fieldError('notes')}</label>
      <div className="wide intake-photos">
        <ImagePicker images={intakeImages} disabled={submitting}
          label="Fotos" onChange={setIntakeImages}
          buttonDisplayMode={buttonDisplayMode} />
      </div>
      </fieldset>
      <fieldset className="intake-group intake-section-fund"><legend><span className="intake-step-badge" aria-hidden="true">2</span><span className="sr-only">Schritt 2: </span>Fundort und Finder</legend>
      <label>Station *
        <select required aria-required="true" value={stationId ?? ''} onChange={e => {
          setStationId(Number(e.target.value));
          // Boxauswahl gilt nur für die bisherige Station.
          setSelectedPlaceId('');
        }}>
          {activeStations.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}
        </select>{fieldError('stationId')}</label>
      <label>Datum/Uhrzeit der Aufnahme *
        <input type="datetime-local" lang="de-DE" title="Format TT.MM.JJJJ und HH:MM" required aria-required="true" value={fields.intakeAt} onChange={set('intakeAt')} />
        {fieldError('intakeAt')}</label>
      <label>Finder *
        <input required aria-required="true" autoComplete="off" value={fields.finderName} onChange={set('finderName')} />
        {fieldError('finderName')}</label>
      <label>Fundort *
        <input required aria-required="true" autoComplete="off" value={fields.findLocation} onChange={set('findLocation')} />
        {fieldError('findLocation')}</label>
      </fieldset>
      <fieldset className="intake-group intake-section-kontakt"><legend><span className="intake-step-badge" aria-hidden="true">3</span><span className="sr-only">Schritt 3: </span>Kontakt und Überbringer</legend>
      <p className="wide intake-group-hint">Alle Angaben in diesem Schritt sind freiwillig.</p>
      <section className="cases-contact-summary" aria-label="Kontakt (soweit bekannt)">
        <div><strong>Kontakt (soweit bekannt)</strong>
          {finderContact ? <ContactDetails contact={finderContact} />
            : <p>Keine Kontaktangaben angegeben.</p>}
          {fieldError('finderContact')}{personFieldErrors('finderContactDetails.')}</div>
        <div className="cases-contact-actions">
          <IconButton icon={finderContact ? 'edit' : 'person-plus'} className="ghost"
            label={finderContact ? 'Kontakt bearbeiten' : 'Kontakt hinzufügen'}
            visibleLabel={finderContact ? 'Bearbeiten' : 'Kontakt hinzufügen'}
            mode={buttonDisplayMode}
            onClick={event => openContactEditor(event, 'finderContact')} />
          {finderContact && <IconButton icon="trash" className="ghost"
            label="Kontakt entfernen" visibleLabel="Entfernen"
            mode={buttonDisplayMode}
            onClick={() => { setFinderContact(null); clearPersonErrors('finderContact'); }} />}
        </div>
      </section>
      <section className="cases-contact-summary" aria-label="Überbringer (falls abweichend)">
        <div><strong>Überbringer (falls abweichend)</strong>
          {deliveredBy ? <ContactDetails contact={deliveredBy} />
            : <p>Kein Überbringer angegeben.</p>}
          {fieldError('deliveredBy')}{personFieldErrors('deliveredByDetails.')}</div>
        <div className="cases-contact-actions">
          <IconButton icon={deliveredBy ? 'edit' : 'person-plus'} className="ghost"
            label={deliveredBy ? 'Überbringer bearbeiten' : 'Überbringer hinzufügen'}
            visibleLabel={deliveredBy ? 'Bearbeiten' : 'Überbringer hinzufügen'}
            mode={buttonDisplayMode}
            onClick={event => openContactEditor(event, 'deliveredBy')} />
          {deliveredBy && <IconButton icon="trash" className="ghost"
            label="Überbringer entfernen" visibleLabel="Entfernen"
            mode={buttonDisplayMode}
            onClick={() => { setDeliveredBy(null); clearPersonErrors('deliveredBy'); }} />}
        </div>
      </section>
      </fieldset>
      <fieldset className="intake-group intake-section-box"><legend><span className="intake-step-badge" aria-hidden="true">4</span><span className="sr-only">Schritt 4: </span>Platz/Box</legend>
      {!canAssign
        ? <p className="wide intake-group-hint">Sie dürfen keine Fälle zuweisen. Die Box kann nach der Aufnahme von Stationsleitung oder Stationspersonal zugewiesen werden.</p>
        : <>
          <label className="wide">Freie Box an der gewählten Station
            <select value={selectedPlaceId} disabled={placesLoading || submitting}
              onChange={e => setSelectedPlaceId(e.target.value)}>
              <option value="">Keine Box reservieren</option>
              {stationPlaces.map(place =>
                <option key={place.id} value={place.id}>{intakePlaceLabel(place, selectedStationName)}</option>)}
            </select>
          </label>
          <div className="wide intake-place-status" aria-live="polite">
            {placesLoading
              ? <p>Freie Plätze werden geladen …</p>
              : placesError
                ? <p className="error" role="alert">{placesError} Die Aufnahme ist auch ohne Box möglich.</p>
                : stationPlaces.length === 0
                  ? <p>An dieser Station ist aktuell keine freie Box verfügbar. Die Aufnahme ist auch ohne Box möglich.</p>
                  : <p>{selectedPlace
                      ? `„${selectedPlace.name}“ (${selectedStationName}) wird nach dem Speichern über die Zuweisung reserviert. Die Kapazität prüft der Server.`
                      : 'Ohne Auswahl wird keine Box reserviert. Die Zuweisung kann später in der Fallakte erfolgen.'}</p>}
            <IconButton icon="reset" label="Freie Plätze neu laden" className="ghost"
              mode={buttonDisplayMode} disabled={placesLoading || submitting}
              onClick={() => setPlacesReload(value => value + 1)} />
          </div>
        </>}
      </fieldset>
      <fieldset className="intake-group intake-section-abschluss"><legend><span className="intake-step-badge" aria-hidden="true">5</span><span className="sr-only">Schritt 5: </span>Abschluss</legend>
      <div className="wide intake-summary">
        <p><strong>Pflichtangaben:</strong> Station, Datum/Uhrzeit, Finder und Fundort.</p>
        <p><strong>Box:</strong> {selectedPlace
          ? `„${selectedPlace.name}“ (${selectedStationName}) wird nach dem Speichern reserviert.`
          : 'Keine Box ausgewählt.'}</p>
        <p>Nach dem Speichern erscheinen Fallnummer, Boxenetikett und der direkte Weg in die Fallakte.</p>
      </div>
      </fieldset>
      {generalError && <p className="error wide" role="alert">{generalError}</p>}
    </form>
    {/* Sticky-Aktion (#169) bewusst ausserhalb des Formular-Grids:
        Als Grid-Item in eigener Zeile haette sie keinen Weg zum
        Mitlaufen. Submit bleibt per form-Attribut mit dem Formular
        verbunden; Abbrechen leicht rot und verwirft den Entwurf. */}
    <div className="intake-actions">
      <IconButton icon="plus" type="submit" form="fallaufnahme-form"
        disabled={submitting} mode={buttonDisplayMode}
        label={submitting ? 'Aufnahme läuft …' : 'Fall aufnehmen'} />
      <IconButton icon="close" label="Abbrechen" mode={buttonDisplayMode}
        className="ghost intake-cancel" disabled={submitting}
        onClick={() => { resetForm(); onBack(); }} />
    </div>
    {(() => {
      const removeIndex = diagnoses.findIndex(
        row => row.id === diagnosisRemoveId);
      const removeRow = removeIndex >= 0 ? diagnoses[removeIndex] : null;
      if (!removeRow || removeRow.saved || diagnoses.length < 2) return null;
      const removeLabel = clinicalLists.find(
        item => item.key === 'diagnosis'
          && String(item.id) === removeRow.listId)?.label;
      const removeDetails = [
        removeLabel,
        removeRow.text.trim() || null,
        removeRow.images.length > 0
          ? `${removeRow.images.length} Diagnosebild${
            removeRow.images.length === 1 ? '' : 'er'}`
          : null,
      ].filter(Boolean).join(' · ');
      return <FormSheet open
        title={`Diagnose ${removeIndex + 1} entfernen?`}
        subtitle={removeDetails || 'Ohne Auswahl, Freitext und Bilder'}
        dirty={false} busy={submitting} buttonDisplayMode={buttonDisplayMode}
        onClose={() => setDiagnosisRemoveId(null)}>
        <p>Diese Diagnose wird aus der Fallaufnahme entfernt.
          Auswahl, Freitext und Diagnosebilder dieser Zeile gehen
          verloren. Gespeichert ist noch nichts, in der Fallakte
          wird nichts gelöscht.</p>
        <div className="form-sheet-actions">
          <IconButton icon="trash"
            label={`Diagnose ${removeIndex + 1} endgültig entfernen`}
            visibleLabel="Entfernen" mode={buttonDisplayMode} alwaysText
            className="intake-diagnosis-remove-confirm"
            disabled={submitting}
            onClick={() => {
              setDiagnoses(current => current.length > 1
                ? current.filter(item => item.id !== removeRow.id
                  || item.saved)
                : current);
              setDiagnosisRemoveId(null);
            }} />
          <IconButton icon="close" label="Abbrechen"
            mode={buttonDisplayMode} disabled={submitting}
            className="ghost intake-diagnosis-remove-cancel"
            onClick={event => {
              event.currentTarget.closest('.form-sheet')
                ?.querySelector<HTMLButtonElement>('.form-sheet-close')
                ?.click();
            }} />
        </div>
      </FormSheet>;
    })()}
    <ContactEditor open={contactEditorOpen}
        label={editorTarget === 'deliveredBy' ? 'Überbringer' : 'Kontakt'}
        initialValue={editorTarget === 'deliveredBy' ? deliveredBy : finderContact}
        externalErrors={contactErrors}
        tenantId={tenant.id} csrfToken={csrfToken} onCsrfToken={onCsrfToken}
        buttonDisplayMode={buttonDisplayMode}
        initialQuery={editorTarget === 'finderContact' ? fields.finderName : ''}
        onCancel={closeContactEditor} onSave={persistContact} />
  </section>;
}

function ContactDetails({ contact }: { contact: ContactPerson }) {
  return <ul className="cases-contact-details">
    {[contact.name, contact.relationship, contact.street, [contact.postalCode, contact.city].filter(Boolean).join(' '),
        contact.phone, contact.mobile, contact.email, contact.note].filter(Boolean).map((value, index) =>
        <li key={`${index}-${value}`}>{value}</li>)}
  </ul>;
}

type ClinicalListsResponse = { items: ClinicalListItem[]; canManage: boolean };

function ClinicalListsAdmin({ tenant, csrfToken, buttonDisplayMode }: {
  tenant: Tenant; csrfToken: string; buttonDisplayMode?: ButtonDisplayMode;
}) {
  const [data, setData] = useState<ClinicalListsResponse | null>(null);
  const [listKey, setListKey] = useState('diagnosis');
  const [code, setCode] = useState('');
  const [label, setLabel] = useState('');
  const [isActive, setIsActive] = useState(true);
  const [error, setError] = useState('');
  const [formError, setFormError] = useState('');
  const [notice, setNotice] = useState('');
  const [formOpen, setFormOpen] = useState(false);
  const [saving, setSaving] = useState(false);
  // Ausgangsstand ist das leere Formular mit Diagnosen-Liste und
  // aktivem Eintrag; jede Abweichung ist ungespeichert (#176).
  const formDirty = code.trim() !== '' || label.trim() !== ''
    || !isActive || listKey !== 'diagnosis';

  async function load() {
    setError('');
    try {
      const response = await fetch(`api/clinical-lists.php?tenantId=${tenant.id}`);
      const body = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(body.error || 'Listen konnten nicht geladen werden.');
      setData(body as ClinicalListsResponse);
    } catch (loadError) {
      setError(loadError instanceof Error ? loadError.message : 'Listen konnten nicht geladen werden.');
    }
  }

  useEffect(() => { void load(); }, [tenant.id]);

  function openCreate() {
    setListKey('diagnosis');
    setCode('');
    setLabel('');
    setIsActive(true);
    setFormError('');
    setError('');
    setNotice('');
    setFormOpen(true);
  }

  async function save(event: React.FormEvent) {
    event.preventDefault();
    if (saving) return;
    setSaving(true);
    setFormError('');
    setNotice('');
    try {
      const response = await fetch('api/clinical-lists.php', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-HogCare-Request': '1',
          'X-CSRF-Token': csrfToken,
        },
        body: JSON.stringify({
          tenantId: tenant.id, key: listKey, code: code.trim(), label: label.trim(), isActive,
        }),
      });
      const body = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(body.error || 'Die Liste konnte nicht gespeichert werden.');
    } catch (saveError) {
      setFormError(saveError instanceof Error ? saveError.message : 'Die Liste konnte nicht gespeichert werden.');
      setSaving(false);
      return;
    }
    setCode('');
    setLabel('');
    setNotice('Eintrag gespeichert.');
    setFormOpen(false);
    setSaving(false);
    await load();
  }

  const labels: Record<string, string> = {
    intake_reason: 'Aufnahmegründe',
    diagnosis: 'Diagnosen',
    finding: 'Befunde',
    treatment: 'Behandlungen',
  };
  return <section className="card">
    <h2>Aufnahmegründe, Diagnosen, Befunde und Behandlungen</h2>
    {error && <p className="error" role="alert">{error}</p>}
    {notice && <p className="ok" role="status">{notice}</p>}
    {data?.canManage && <div className="place-actions">
      <IconButton icon="plus" label="Eintrag anlegen" mode={buttonDisplayMode}
        disabled={saving} onClick={openCreate} />
    </div>}
    {data && <div>
      {Object.keys(labels).map(key => <div key={key}>
        <h3>{labels[key]}</h3>
        <ul className="rows">
          {data.items.filter(item => item.key === key).map(item =>
            <li key={item.id}>
              <strong>{item.label}</strong>
              <span>{item.code}{item.isActive ? '' : ' · Deaktiviert'}</span>
            </li>)}
        </ul>
      </div>)}
    </div>}
    {formOpen && <FormSheet open title="Eintrag anlegen"
      dirty={formDirty} busy={saving} buttonDisplayMode={buttonDisplayMode}
      onClose={() => setFormOpen(false)}>
      <form onSubmit={save}>
        {formError && <p className="error" role="alert">{formError}</p>}
        <label>Liste
          <select value={listKey} disabled={saving} onChange={e => setListKey(e.target.value)}>
            {Object.entries(labels).map(([key, labelText]) =>
              <option key={key} value={key}>{labelText}</option>)}
          </select>
        </label>
        <label>Kürzel
          <input required pattern="[a-z0-9][a-z0-9_-]{0,63}" value={code} disabled={saving}
            onChange={e => setCode(e.target.value)} placeholder="z. B. trauma" />
        </label>
        <label>Bezeichnung
          <input required maxLength={255} value={label} disabled={saving}
            onChange={e => setLabel(e.target.value)} />
        </label>
        <label className="admin-role-option">
          <input type="checkbox" checked={isActive} disabled={saving}
            onChange={e => setIsActive(e.target.checked)} />
          <span>Aktiv</span></label>
        <div className="form-sheet-actions">
          <IconButton type="submit" icon="save" mode={buttonDisplayMode}
            disabled={saving}
            label={saving ? 'Speichern läuft …' : 'Eintrag speichern'}
            visibleLabel={saving ? undefined : 'Speichern'} />
          <IconButton icon="close" className="ghost form-sheet-cancel-action"
            mode={buttonDisplayMode} label="Abbrechen" disabled={saving}
            onClick={event => {
              event.currentTarget.closest('.form-sheet')
                ?.querySelector<HTMLButtonElement>('.form-sheet-close')?.click();
            }} />
        </div>
      </form>
    </FormSheet>}
  </section>;
}

type ManagedStation = { id: number; slug: string; name: string; code: string; isActive: boolean };

function StationAdmin({ tenant, csrfToken, onCsrfToken, onChanged, canAdmin, buttonDisplayMode }: {
  tenant: Tenant; canAdmin: boolean;
  csrfToken: string;
  onCsrfToken: (token: string) => void;
  onChanged: () => void;
  buttonDisplayMode?: ButtonDisplayMode;
}) {
  const [stations, setStations] = useState<ManagedStation[] | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [formError, setFormError] = useState('');
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState(false);
  const [createOpen, setCreateOpen] = useState(false);
  const [newName, setNewName] = useState('');
  const [newCode, setNewCode] = useState('');
  const [editing, setEditing] = useState<ManagedStation | null>(null);
  const [editName, setEditName] = useState('');
  const [editCode, setEditCode] = useState('');
  const [confirmCodeChange, setConfirmCodeChange] = useState(false);
  const [deactivateStation, setDeactivateStation] = useState<ManagedStation | null>(null);
  const [activateStation, setActivateStation] = useState<ManagedStation | null>(null);
  const tenantId = tenant.id;

  async function request(path: string, options: RequestInit = {}, retryCsrf = true): Promise<Response> {
    const response = await fetch(path, {
      ...options,
      headers: {
        'Content-Type': 'application/json',
        'X-HogCare-Request': '1',
        'X-CSRF-Token': csrfToken,
      },
    });
    if (response.status === 403 && retryCsrf) {
      const data = await response.clone().json().catch(() => ({}));
      if (data.code === 'csrf_invalid') {
        const me = await fetch('api/me.php');
        if (me.ok) {
          const fresh = await me.json().catch(() => null) as AuthResponse | null;
          if (fresh?.csrfToken) {
            onCsrfToken(fresh.csrfToken);
            return fetch(path, {
              ...options,
              headers: {
                'Content-Type': 'application/json',
                'X-HogCare-Request': '1',
                'X-CSRF-Token': fresh.csrfToken,
              },
            });
          }
        }
      }
    }
    return response;
  }

  async function load() {
    setLoading(true);
    setError('');
    try {
      const response = await fetch(`api/stations.php?tenantId=${tenantId}`);
      const data = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(data.error || 'Stationen konnten nicht geladen werden.');
      setStations(data.stations as ManagedStation[]);
    } catch (loadError) {
      setStations(null);
      setError(loadError instanceof Error ? loadError.message : 'Stationen konnten nicht geladen werden.');
    } finally {
      setLoading(false);
    }
  }

  useEffect(() => {
    let cancelled = false;
    setLoading(true);
    setError('');
    setNotice('');
    setEditing(null);
    setCreateOpen(false);
    setDeactivateStation(null);
    setActivateStation(null);
    setFormError('');
    fetch(`api/stations.php?tenantId=${tenantId}`)
      .then(async response => {
        const data = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(data.error || 'Stationen konnten nicht geladen werden.');
        return data.stations as ManagedStation[];
      })
      .then(list => { if (!cancelled) setStations(list); })
      .catch(loadError => {
        if (!cancelled) {
          setStations(null);
          setError(loadError instanceof Error ? loadError.message : 'Stationen konnten nicht geladen werden.');
        }
      })
      .finally(() => { if (!cancelled) setLoading(false); });
    return () => { cancelled = true; };
  }, [tenantId]);

  function applyStation(station: ManagedStation) {
    setStations(current => {
      const list = current ?? [];
      const next = list.some(s => s.id === station.id)
        ? list.map(s => (s.id === station.id ? station : s))
        : [...list, station];
      return next.sort((a, b) => Number(b.isActive) - Number(a.isActive) || a.name.localeCompare(b.name, 'de'));
    });
    onChanged();
  }

  // Formularfehler gehoeren ins offene FormSheet, Lade- und
  // Aktivieren-Fehler auf die Seite (#176).
  async function submit(path: string, method: string, body: unknown, success: string,
    reportError: (message: string) => void = setError) {
    if (busy) return null;
    setBusy(true);
    reportError('');
    setNotice('');
    try {
      const response = await request(path, { method, body: JSON.stringify(body) });
      const data = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(data.error || 'Die Änderung konnte nicht gespeichert werden.');
      applyStation(data.station as ManagedStation);
      setNotice(success);
      return data.station as ManagedStation;
    } catch (submitError) {
      reportError(submitError instanceof Error ? submitError.message : 'Die Änderung konnte nicht gespeichert werden.');
      return null;
    } finally {
      setBusy(false);
    }
  }

  function openCreate() {
    setNewName('');
    setNewCode('');
    setEditing(null);
    setDeactivateStation(null);
    setActivateStation(null);
    setFormError('');
    setError('');
    setNotice('');
    setCreateOpen(true);
  }

  async function createStation(event: React.FormEvent) {
    event.preventDefault();
    const created = await submit('api/stations.php', 'POST',
      { tenantId, name: newName, code: newCode }, 'Station wurde angelegt.', setFormError);
    if (created) { setNewName(''); setNewCode(''); setCreateOpen(false); }
  }

  function startEditing(station: ManagedStation) {
    setEditing(station);
    setEditName(station.name);
    setEditCode(station.code);
    setConfirmCodeChange(false);
    setCreateOpen(false);
    setDeactivateStation(null);
    setActivateStation(null);
    setFormError('');
    setError('');
    setNotice('');
  }

  function openDeactivate(station: ManagedStation) {
    setDeactivateStation(station);
    setActivateStation(null);
    setCreateOpen(false);
    setEditing(null);
    setFormError('');
    setError('');
    setNotice('');
  }

  function openActivate(station: ManagedStation) {
    setActivateStation(station);
    setDeactivateStation(null);
    setCreateOpen(false);
    setEditing(null);
    setFormError('');
    setError('');
    setNotice('');
  }

  async function saveStation(event: React.FormEvent) {
    event.preventDefault();
    if (!editing) return;
    const saved = await submit('api/stations.php', 'PATCH', {
      tenantId, id: editing.id, name: editName, code: editCode, confirmCodeChange,
    }, 'Station wurde gespeichert.', setFormError);
    if (saved) setEditing(null);
  }

  async function setActive(station: ManagedStation, isActive: boolean) {
    // Aktivieren und Deaktivieren laufen beide im FormSheet
    // (Bestätigung, Fehler dort), keine Schnellaktion.
    const saved = await submit('api/stations.php', 'PATCH',
      { tenantId, id: station.id, isActive },
      isActive ? 'Station wurde aktiviert.' : 'Station wurde deaktiviert. Sie bleibt mit ihrer Historie erhalten.',
      setFormError);
    if (saved) {
      setDeactivateStation(null);
      setActivateStation(null);
    }
  }

  const codeChanged = editing !== null
    && editCode.trim().toUpperCase() !== editing.code.toUpperCase();
  const createDirty = newName.trim() !== '' || newCode.trim() !== '';
  const editDirty = editing !== null && (editName !== editing.name
    || editCode !== editing.code || confirmCodeChange);
  // autoFocus: sichere Standardaktion im eingabefreien
  // Aktivieren-/Deaktivieren-Sheet; bei Anlegen/Bearbeiten zieht das FormSheet
  // den Fokus danach ins erste Eingabefeld (#176 Scheibe 6 Review).
  const cancelButton = <IconButton icon="close" className="ghost form-sheet-cancel-action"
    mode={buttonDisplayMode} label="Abbrechen" autoFocus disabled={busy}
    onClick={event => {
      event.currentTarget.closest('.form-sheet')
        ?.querySelector<HTMLButtonElement>('.form-sheet-close')?.click();
    }} />;

  return <>
    <section className="card">
      <h2>Verein</h2>
      <p className="big">{tenant.name}</p>
      <p>Der Vereinsname wird im Branding-Abschnitt der Verwaltung
        von einem Admin geändert.</p>
    </section>
    <section className="card" aria-live="polite">
      <h2>{canAdmin ? 'Stationen verwalten' : 'Stationsbetrieb'}</h2>
      <p>{canAdmin
        ? 'Das Stationskürzel steckt in jeder Fallnummer (Jahr-Kürzel-Nummer) und ist je Verein eindeutig. Stationen werden deaktiviert statt gelöscht, damit Nummern und Historie stabil bleiben.'
        : 'Sie dürfen bestehende Stationen umbenennen. Anlegen, Kürzel ändern und Deaktivieren braucht die Berechtigung „Stationen anlegen und ändern“.'}</p>
      {error && <p className="error" role="alert">{error}</p>}
      {notice && <p className="ok" role="status">{notice}</p>}
      {canAdmin && !loading && stations !== null && <div className="station-actions">
        <IconButton icon="plus" label="Station anlegen" mode={buttonDisplayMode}
          disabled={busy} onClick={openCreate} />
      </div>}
      {loading ? <p>Stationen werden geladen …</p>
        : stations === null ? <IconButton icon="retry" className="ghost" mode={buttonDisplayMode}
            label="Erneut laden" disabled={loading || busy} onClick={() => void load()} />
        : stations.length === 0 ? <p>Noch keine Station angelegt.</p>
        : <ul className="rows station-rows">{stations.map(station => <li key={station.id}>
            <div className="station-main">
              <strong>{station.name}</strong>
              <span>Kürzel {station.code}</span>
              <span className={station.isActive ? 'badge active' : 'badge'}>
                {station.isActive ? 'Aktiv' : 'Deaktiviert'}</span>
            </div>
            <div className="station-actions">
              <IconButton icon="edit" className="ghost" mode={buttonDisplayMode}
                disabled={busy} onClick={() => startEditing(station)}
                label={`Station ${station.name} bearbeiten`} visibleLabel="Bearbeiten" />
              {canAdmin && (station.isActive
                ? <IconButton icon="void" className="ghost" mode={buttonDisplayMode}
                    disabled={busy} onClick={() => openDeactivate(station)}
                    label={`Station ${station.name} deaktivieren`} visibleLabel="Deaktivieren" />
                : <IconButton icon="check" className="ghost" mode={buttonDisplayMode}
                    disabled={busy} onClick={() => openActivate(station)}
                    label={`Station ${station.name} aktivieren`} visibleLabel="Aktivieren" />)}
            </div>
          </li>)}</ul>}
      {createOpen && <FormSheet open title="Station anlegen"
        dirty={createDirty} busy={busy} buttonDisplayMode={buttonDisplayMode}
        onClose={() => setCreateOpen(false)}>
        <form className="station-form" onSubmit={createStation}>
          {formError && <p className="error" role="alert">{formError}</p>}
          <label>Stationsname
            <input required minLength={2} maxLength={160} value={newName} disabled={busy}
              placeholder="z. B. Demo-Station" onChange={e => setNewName(e.target.value)} /></label>
          <label>Stationskürzel
            <input required minLength={2} maxLength={10} autoCapitalize="characters"
              pattern="[A-Za-z][A-Za-z0-9]{1,9}" value={newCode} disabled={busy} placeholder="z. B. DEMO"
              onChange={e => setNewCode(e.target.value.toUpperCase())} />
            <span className="hint">2 bis 10 Zeichen, beginnt mit einem Buchstaben,
              nur Buchstaben und Ziffern. Beispiel Fallnummer: 2026-{newCode || 'DEMO'}-1</span></label>
          <div className="form-sheet-actions">
            <IconButton type="submit" icon="save" mode={buttonDisplayMode}
              disabled={busy}
              label={busy ? 'Anlegen läuft …' : 'Station anlegen'}
              visibleLabel={busy ? undefined : 'Anlegen'} />
            {cancelButton}
          </div>
        </form>
      </FormSheet>}
      {editing && <FormSheet open title="Station bearbeiten"
        dirty={editDirty} busy={busy} buttonDisplayMode={buttonDisplayMode}
        onClose={() => setEditing(null)}>
        <form className="station-form" onSubmit={saveStation}>
          {formError && <p className="error" role="alert">{formError}</p>}
          <label>Stationsname
            <input required minLength={2} maxLength={160} value={editName} disabled={busy}
              onChange={e => setEditName(e.target.value)} /></label>
          <label>Stationskürzel
            <input required maxLength={10} autoCapitalize="characters" value={editCode}
              disabled={busy || !canAdmin}
              onChange={e => { setEditCode(e.target.value.toUpperCase()); setConfirmCodeChange(false); }} />
            {!canAdmin && <span className="hint">Das Kürzel ändern darf nur mit der
              Berechtigung „Stationen anlegen und ändern“.</span>}</label>
          {canAdmin && codeChanged && <>
            <p className="error">Achtung: Das Kürzel steckt in Fallnummern.
              Bereits vergebene Nummern ändern sich nicht rückwirkend.</p>
            <label className="admin-role-option">
              <input type="checkbox" checked={confirmCodeChange} disabled={busy}
                onChange={e => setConfirmCodeChange(e.target.checked)} />
              <span>Ich bestätige die Änderung des Stationskürzels ausdrücklich.</span>
            </label>
          </>}
          <div className="form-sheet-actions">
            <IconButton type="submit" icon="save" mode={buttonDisplayMode}
              disabled={busy || (codeChanged && (!canAdmin || !confirmCodeChange))}
              label={busy ? 'Speichern läuft …' : 'Änderungen speichern'}
              visibleLabel={busy ? undefined : 'Speichern'} />
            {cancelButton}
          </div>
        </form>
      </FormSheet>}
      {deactivateStation && <FormSheet open title="Station deaktivieren"
        dirty={false} busy={busy} buttonDisplayMode={buttonDisplayMode}
        onClose={() => setDeactivateStation(null)}>
        <div className="station-form">
          {formError && <p className="error" role="alert">{formError}</p>}
          <p>Station {deactivateStation.name} wirklich deaktivieren?
            Sie bleibt mit ihrer Historie erhalten.</p>
          <div className="form-sheet-actions">
            <IconButton icon="trash" mode={buttonDisplayMode} alwaysText
              disabled={busy} onClick={() => void setActive(deactivateStation, false)}
              label="Ja, deaktivieren" visibleLabel="Ja, deaktivieren" />
            {cancelButton}
          </div>
        </div>
      </FormSheet>}
      {activateStation && <FormSheet open title="Station aktivieren"
        dirty={false} busy={busy} buttonDisplayMode={buttonDisplayMode}
        onClose={() => setActivateStation(null)}>
        <div className="station-form">
          {formError && <p className="error" role="alert">{formError}</p>}
          <p>Station {activateStation.name} wirklich aktivieren?</p>
          <div className="form-sheet-actions">
            <IconButton icon="check" mode={buttonDisplayMode} alwaysText
              disabled={busy} onClick={() => void setActive(activateStation, true)}
              label="Ja, aktivieren" visibleLabel="Ja, aktivieren" />
            {cancelButton}
          </div>
        </div>
      </FormSheet>}
    </section>
  </>;}

// Offenes FormSheet blockiert Navigation (Haupt-/Mobilmenü,
// Vereinswechsel, Einstellungen, Aktenwechsel): Das Overlay
// blockiert nur die Maus; Tastatur/Screenreader könnten sonst
// unter dem Sheet weg navigieren und einen Entwurf still
// verwerfen (Copilot #200). Session-Ablauf/Logout bleiben frei.
const formSheetOpen = () => document.querySelector('.form-sheet') !== null;

function AdminTabHashSync({ tab }: { tab?: AdminTab }) {
  useEffect(() => {
    if (!tab || parseAdminTab(window.location.hash) === tab) return;
    window.history.replaceState(window.history.state, '',
      window.location.pathname + window.location.search
      + adminTabHash(window.location.hash, tab));
  }, [tab]);
  return null;
}

export default function App() {
  const [health, setHealth] = useState<Health | null>(null);
  const [healthError, setHealthError] = useState('');
  const [user, setUser] = useState<User | null>(null);
  const [identityEmail, setIdentityEmail] = useState('');
  const [csrfToken, setCsrfToken] = useState('');
  const [authLoading, setAuthLoading] = useState(true);
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [authError, setAuthError] = useState('');
  const [submitting, setSubmitting] = useState(false);
  // Hauptansicht aus #view=… wiederherstellen, damit ein Reload
  // z. B. in der Tagesliste dort bleibt (#163). Token-/Etikett-
  // Deep-Links besitzen den Hash und starten auf der Übersicht,
  // ihre Flows setzen die Zielansicht selbst.
  const [view, setView] = useState<View>(() => parseMainView(window.location.hash)
    ?? (parseAdminTab(window.location.hash) && window.location.hash.startsWith('#verwaltung-') ? 'verwaltung' : 'uebersicht'));
  // Gemeinsamer Bereich Teams/Organisation (#237): aktive Unteransicht,
  // Deep-Link (#view=teams-organisation&ansicht=…) bzw. Alt-Links
  // (#view=teams / #view=organisation) setzen sie beim Start.
  const [teamsOrganisationView, setTeamsOrganisationView] =
    useState<TeamsOrganisationSubView>(
      () => parseTeamsOrganisationHash(window.location.hash) ?? 'teams');
  const teamsOrganisationLinkConsumedRef = useRef(false);
  const teamsOrganisationViewRef = useRef<TeamsOrganisationSubView>('teams');
  teamsOrganisationViewRef.current = teamsOrganisationView;
  const teamsOrganisationScrollRef = useRef<Partial<Record<TeamsOrganisationSubView, number>>>({});
  const [teamsOrganisationReload, setTeamsOrganisationReload] = useState(0);
  const [permissionsReload, setPermissionsReload] = useState(0);
  const [adminTab, setAdminTab] = useState<AdminTab>(() => parseAdminTab(window.location.hash) ?? 'mitglieder');
  const adminTabRef = useRef(adminTab); adminTabRef.current = adminTab;
  // Ungespeicherter Matrix-Entwurf (#259): Navigation weg aus der
  // Verwaltung fragt zurück, statt den Entwurf still zu verwerfen.
  const permissionsDirtyRef = useRef(false);
  const permissionsLeaveConfirmedRef = useRef(false);
  const [pendingPermissionsLeave, setPendingPermissionsLeave] =
    useState<{ run: () => void } | null>(null);
  function guardPermissionsLeave(run: () => void): boolean {
    if (!permissionsDirtyRef.current || permissionsLeaveConfirmedRef.current) {
      return false;
    }
    setPendingPermissionsLeave({ run });
    return true;
  }
  const clearTeamsOrganisationLink = useCallback(() => {
    if (parseTeamsOrganisationHash(window.location.hash)) {
      window.history.replaceState(null, '',
        window.location.pathname + window.location.search);
    }
    teamsOrganisationLinkConsumedRef.current = false;
    teamsOrganisationScrollRef.current = {};
    setTeamsOrganisationVisited([]);
  }, []);
  const [teamsOrganisationVisited, setTeamsOrganisationVisited] =
    useState<TeamsOrganisationSubView[]>(() => {
      const initial = parseTeamsOrganisationHash(window.location.hash);
      return initial ? [initial] : [];
    });
  const [tenantId, setTenantId] = useState<number | null>(null);
  const [labelTarget, setLabelTarget] = useState(caseLinkFromUrl);
  const [labelLinkDenied, setLabelLinkDenied] = useState(false);
  // Fallakte als eigene Ansicht (Issue #130) mit Rückkehrziel und
  // Scrollposition der Ausgangsansicht (Fallliste oder Tagesliste).
  const [caseTarget, setCaseTarget] = useState<CaseTarget | null>(null);
  const [intakeTarget, setIntakeTarget] = useState<IntakeTarget | null>(null);
  const [caseListReturnReload, setCaseListReturnReload] = useState(0);
  // Erhöht sich bei jeder Rückkehr aus der Fallakte zur Tagesliste,
  // damit die gemountet bleibende Tagesliste inkl. Fütterungs-
  // übersicht still neu lädt.
  const [taskListReturnReload, setTaskListReturnReload] = useState(0);
  const caseScrollRef = useRef<{ view: CaseReturnView | IntakeReturnView; y: number } | null>(null);
  const casePushedRef = useRef(false);
  const caseTargetRef = useRef<CaseTarget | null>(null);
  caseTargetRef.current = caseTarget;
  const intakePushedRef = useRef(false);
  const intakeTargetRef = useRef<IntakeTarget | null>(null);
  intakeTargetRef.current = intakeTarget;
  const tenantIdRef = useRef<number | null>(null);
  tenantIdRef.current = tenantId;
  const viewRef = useRef<View>('uebersicht');
  viewRef.current = view;
  const userRef = useRef<User | null>(null);
  userRef.current = user;
  const identityEmailRef = useRef('');
  identityEmailRef.current = identityEmail;
  // Zeitpunkt, ab dem die aktuelle Sitzung gilt. Session-401 von
  // Requests, die vor einer (erneuten) Anmeldung starteten, sind
  // veraltet und duerfen die neue Sitzung nicht beenden.
  const sessionEstablishedAtRef = useRef(0);
  const [sampleLabelTarget, setSampleLabelTarget] = useState(sampleLinkFromUrl);
  const [sampleLabelLinkDenied, setSampleLabelLinkDenied] = useState(false);
  const [userMenuOpen, setUserMenuOpen] = useState(false);
  const [caseSearchOpen, setCaseSearchOpen] = useState(false);
  const [labFocusSampleId, setLabFocusSampleId] = useState<number | null>(null);
  const [navOrderSaving, setNavOrderSaving] = useState(false);
  const [navOrderNotice, setNavOrderNotice] = useState('');
  const [navOrderError, setNavOrderError] = useState('');
  const [sidebarSaving, setSidebarSaving] = useState(false);
  const [buttonModeSaving, setButtonModeSaving] = useState(false);
  const [buttonModeNotice, setButtonModeNotice] = useState('');
  const [buttonModeError, setButtonModeError] = useState('');
  const [resetToken, setResetToken] = useState(resetTokenFromUrl);
  const [resetPassword, setResetPassword] = useState('');
  const [resetPassword2, setResetPassword2] = useState('');
  const [resetNotice, setResetNotice] = useState('');
  const [inviteToken, setInviteToken] = useState(
    () => inviteTokenFromUrl() ?? storedInvite().token);
  const [invitePreview, setInvitePreview] = useState<InvitePreview | null>(null);
  const [inviteError, setInviteError] = useState('');
  const [inviteLoading, setInviteLoading] = useState(false);
  const [inviteName, setInviteName] = useState('');
  const [invitePassword, setInvitePassword] = useState('');
  const [invitePassword2, setInvitePassword2] = useState('');
  const [inviteSubmitting, setInviteSubmitting] = useState(false);
  const [inviteNeedsLogin, setInviteNeedsLogin] = useState(
    () => !inviteTokenFromUrl() && storedInvite().needsLogin);
  const [branding, setBranding] = useState<Branding>(DEFAULT_BRANDING);
  // Wirksames statisches Branding (branding.json) getrennt merken, damit
  // Logout/Vereinswechsel ohne Tenant-Branding darauf zurueckfaellt statt
  // das Branding des vorigen Vereins zu zeigen.
  const [staticBranding, setStaticBranding] = useState<Branding>(DEFAULT_BRANDING);
  const [logoFailed, setLogoFailed] = useState(false);
  const userMenuRef = useRef<HTMLDivElement>(null);
  const userButtonRef = useRef<HTMLButtonElement>(null);
  const userSettingsButtonRef = useRef<HTMLButtonElement>(null);
  const settingsHeadingRef = useRef<HTMLHeadingElement>(null);
  const clearSampleLabelTarget = useCallback(() => setSampleLabelTarget(null), []);

  useEffect(() => {
    if (!userMenuOpen) return;
    // Dialog-Semantik (#121): Fokus beim Oeffnen in den Dialog bewegen,
    // Escape stellt ihn auf den Ausloeser zurueck (siehe close()).
    userSettingsButtonRef.current?.focus();
    function close(event: MouseEvent | KeyboardEvent) {
      if (event instanceof KeyboardEvent && event.key !== 'Escape') return;
      if (event instanceof MouseEvent && userMenuRef.current?.contains(event.target as Node)) return;
      setUserMenuOpen(false);
      if (event instanceof KeyboardEvent) userButtonRef.current?.focus();
    }
    document.addEventListener('mousedown', close);
    document.addEventListener('keydown', close);
    return () => {
      document.removeEventListener('mousedown', close);
      document.removeEventListener('keydown', close);
    };
  }, [userMenuOpen]);

  useEffect(() => {
    // Beim Wechsel aus dem Dialog auf die Einstellungsseite Fokus nicht auf
    // dem unmountenden Button verlieren, sondern zur Ueberschrift bewegen.
    if (view === 'einstellungen') settingsHeadingRef.current?.focus();
  }, [view]);

  useEffect(() => {
    let cancelled = false;
    loadBranding().then(loaded => {
      if (cancelled) return;
      // Nur als statische Basis merken; welcher Wert gilt, entscheidet
      // der Tenant-Effekt unten (Tenant-Branding gewinnt, sonst statisch).
      setStaticBranding(loaded);
    });
    return () => { cancelled = true; };
  }, []);

  useEffect(() => {
    // Tenant-Branding (#15) aus me.php gewinnt nach Login ueber die
    // statische branding.json. Ohne Zeile liefert der Server null:
    // dann gilt statisch. Das gilt auch nach Logout (user null) und
    // beim Wechsel zu einem Verein ohne eigenes Branding, damit nie
    // das Branding eines anderen Vereins stehen bleibt.
    const active = user?.tenants.find(t => t.id === tenantId) ?? user?.tenants[0];
    const loaded = active?.branding
      ? normalizeBranding(active.branding) : staticBranding;
    setBranding(loaded); setLogoFailed(false); applyBranding(loaded);
  }, [user, tenantId, staticBranding]);

  useEffect(() => {
    fetch('api/health.php').then(r => { if (!r.ok) throw new Error('API nicht erreichbar'); return r.json(); })
      .then(setHealth).catch(() => setHealthError('Die Demo-API ist gerade nicht erreichbar.'));
    fetch('api/me.php').then(async r => {
      const data = await r.json().catch(() => null) as
        (AuthResponse & TenantlessResponse) | null;
      if (r.status === 401) {
        if (data?.code === 'tenantless_session' && data.email) {
          sessionEstablishedAtRef.current = Date.now(); setIdentityEmail(data.email);
          if (data.csrfToken) setCsrfToken(data.csrfToken);
        }
        return null;
      }
      if (!r.ok || !data) throw new Error('Sitzung konnte nicht geprüft werden.');
      return data;
    }).then(data => {
      if (data) { sessionEstablishedAtRef.current = Date.now(); setUser(data.user); setCsrfToken(data.csrfToken); setTenantId(data.user.tenants[0]?.id ?? null); }
    }).catch(() => setAuthError('Die Anmeldung ist gerade nicht erreichbar.'))
      .finally(() => setAuthLoading(false));
  }, []);

  useEffect(() => {
    if (!resetToken) return;
    // Reset-Token sofort aus dem Fragment entfernen (Adressleiste/
    // Browser-Historie); er lebt nur noch im React-State dieses Tabs.
    window.history.replaceState(null, '',
      window.location.pathname + window.location.search);
  }, [resetToken]);

  useEffect(() => {
    if (!inviteToken) return;
    // Token sofort aus der URL entfernen (Fragment bzw. Alt-Query,
    // Browser-Historie/Referer); er lebt nur noch im
    // State/sessionStorage dieses Tabs. Vorschau per POST mit Token
    // im Body, damit er nicht in Server-Access-Logs landet.
    window.history.replaceState(null, '', window.location.pathname);
    setInviteLoading(true);
    fetch('api/invitation-accept.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-HogCare-Request': '1' },
      body: JSON.stringify({ action: 'preview', token: inviteToken }),
    })
      .then(async r => {
        const data = await r.json().catch(() => ({}));
        if (!r.ok) {
          // Nur definitiv ungültige Einladung aus dem Storage löschen;
          // Netzwerk/429/5xx behalten, damit Reload erneut versuchen kann.
          if (data.code === 'invite_invalid') storeInvite('', false);
          throw new Error(data.error || 'Diese Einladung ist ungültig oder abgelaufen.');
        }
        return data.invitation as InvitePreview;
      })
      .then(setInvitePreview)
      .catch(error => setInviteError(
        error instanceof Error ? error.message : 'Einladung konnte nicht geladen werden.'))
      .finally(() => setInviteLoading(false));
  }, [inviteToken]);

  const openCase = useCallback((caseTenantId: number, caseId: number,
    returnTo: CaseReturnView, deepLinkTabHash?: string,
    options?: { replaceFormSheet?: boolean }) => {
    // Wie navigateCase/closeCase: bei offenem FormSheet keine Akte
    // öffnen (Tastatur/Screenreader unter dem Overlay, Etikett-Link),
    // sonst Entwurf still verworfen (Copilot #200). Einzige Ausnahme:
    // die Fall-öffnen-Suche (#179/#216) ist selbst das FormSheet und
    // wird durch die Akte ersetzt; sie ist nicht dirty und beim
    // synchronen Aufruf noch im DOM, der Guard würde sonst jeden
    // Vorschlag-Klick still abbrechen.
    if (formSheetOpen() && !options?.replaceFormSheet) return;
    if (viewRef.current !== 'fallaufnahme') {
      caseScrollRef.current = { view: returnTo, y: window.scrollY };
    }
    // Akte über offener Aufnahme (Etikett-Link): den gepushten
    // Aufnahme-Eintrag durch den Akten-Eintrag ersetzen statt einen
    // weiteren zu pushen. Sonst bliebe der Aufnahme-Eintrag unter der
    // Akte liegen und Browser-Zurück nach Wegnavigieren würde das
    // Formular unerwartet wieder öffnen (Copilot-Fund #145).
    const intakeEntryUnderneath = intakePushedRef.current
      // Fall-oeffnen-Suche (#179) ist ein FormSheet mit eigenem
      // History-Eintrag: Akten-Eintrag ersetzt ihn, sonst landet
      // Browser-Zurueck auf dem toten FormSheet-Eintrag.
      || Boolean((window.history.state as { hogcareFormSheet?: unknown } | null)?.hogcareFormSheet);
    setIntakeTarget(null); intakePushedRef.current = false;
    setCaseTarget({ tenantId: caseTenantId, caseId, returnTo });
    setView('fallakte');
    // Tab nur bei Deep-Link mit case-Param auf diese Akte behalten
    // (#185); ein veralteter #tab=… aus Liste/Tagesliste wird nicht
    // in die nächste Akte geerbt. Der Etikett-Flow konsumiert den
    // eingehenden Hash-Eintrag vorher und übergibt den Tab
    // explizit. Geschrieben wird immer der kanonische Hash mit
    // Verein, Akte und Tab, damit ein Reload dieselbe Akte im
    // selben Tab wieder öffnet; andere Hash-Parameter
    // (invite/reset/view) bleiben nicht stehen.
    const tabSuffix = deepLinkTabHash
      ?? deepLinkCaseTabHashSuffix(window.location.hash, caseTenantId, caseId);
    const hash = caseHash(caseTenantId, caseId, parseCaseTab(tabSuffix));
    if (intakeEntryUnderneath) {
      window.history.replaceState(caseHistoryState(caseTenantId, caseId, returnTo), '',
        window.location.pathname + window.location.search + hash);
    } else {
      window.history.pushState(caseHistoryState(caseTenantId, caseId, returnTo), '',
        window.location.pathname + window.location.search + hash);
    }
    casePushedRef.current = true;
    window.scrollTo(0, 0);
  }, []);
  // Schnellaktionen der Päppler-Startansicht (#168): Akte im
  // Ziel-Tab öffnen und das bestehende Formular per Event öffnen.
  // Die Akte lädt asynchron, daher bis zum Erscheinen des
  // Formulars kurz wiederholen statt ins Leere zu senden.
  const openCaseQuick = useCallback((caseId: number, tab: string,
    action: CaregiverAction, returnTo: CaseReturnView = 'uebersicht') => {
    const targetTenantId = tenantIdRef.current;
    if (!targetTenantId) return;
    openCase(targetTenantId, caseId, returnTo, `#tab=${tab}`);
    if (action === 'open') return;
    // Gabe dokumentieren und Ablehnung melden öffnen ihre
    // Formulare per Event statt nur den Tab zu zeigen
    // (Copilot #231); die Zielkomponenten prüfen Rechte und
    // Zustand selbst.
    const eventName = action === 'contact' ? ALERT_REPORT_OPEN_EVENT
      : action === 'medication' ? MEDICATION_EVENT_OPEN_EVENT
      : action === 'decline' ? ASSIGNMENT_DECLINE_OPEN_EVENT
      : HISTORY_OPEN_EVENT;
    const detail: { tenantId: number; caseId: number; type?: string;
      handled?: boolean } = action === 'contact' || action === 'medication'
        || action === 'decline'
      ? { tenantId: targetTenantId, caseId }
      : { tenantId: targetTenantId, caseId, type: action };
    let tries = 0;
    const timer = window.setInterval(() => {
      tries += 1;
      if (document.querySelector(
        'form.history-form, form.alerts-form, form.cases-medication-form, form.cases-assignment-form')
        || tries > 20) { window.clearInterval(timer); return; }
      window.dispatchEvent(new CustomEvent(eventName, { detail }));
      // Empfänger bestätigt die Übernahme (Formular geöffnet,
      // vorgemerkt oder Hinweis gesetzt): nicht weiter senden,
      // sonst öffnete ein schnelles Abbrechen das Formular erneut.
      if (detail.handled) window.clearInterval(timer);
    }, 300);
  }, [openCase]);
  // Aufnahme-Erfolgsseite (#169): Fall direkt öffnen oder dieselbe
  // Akte mit der bestehenden Boxenetikett-Druckvorschau öffnen.
  // Rückkehrziel bleibt die Ansicht, aus der die Aufnahme kam.
  const openCreatedCase = useCallback((caseId: number, openLabel: boolean) => {
    const targetTenantId = tenantIdRef.current;
    if (!targetTenantId) return;
    const returnTo = intakeTargetRef.current?.returnTo ?? 'faelle';
    openCase(targetTenantId, caseId, returnTo, '#tab=uebersicht');
    if (!openLabel) return;
    const detail: { tenantId: number; caseId: number; handled?: boolean } =
      { tenantId: targetTenantId, caseId };
    let tries = 0;
    const timer = window.setInterval(() => {
      tries += 1;
      // Akte wieder verlassen oder gewechselt: nicht weiter senden,
      // sonst öffnete ein späteres normales Öffnen desselben Falls
      // unerwartet die Etikett-Vorschau.
      const current = caseTargetRef.current;
      if (document.querySelector('.cases-label-preview') || tries > 20
        || !current || current.caseId !== caseId
        || current.tenantId !== targetTenantId) {
        window.clearInterval(timer); return;
      }
      window.dispatchEvent(new CustomEvent(CASE_LABEL_OPEN_EVENT, { detail }));
      if (detail.handled) window.clearInterval(timer);
    }, 300);
  }, [openCase]);
  // Vorherige/nächste Akte aus der offenen Akte: gleicher Verein,
  // gleiches Rückkehrziel, gesicherte Listenposition bleibt. Der
  // History-Eintrag wird ersetzt statt gestapelt, damit
  // „Zurück zur Liste“ und Browser-Zurück direkt zur Ausgangsliste
  // führen und nicht erst durch alle besuchten Akten.
  const navigateCase = useCallback((caseId: number) => {
    if (formSheetOpen()) return;
    const current = caseTargetRef.current;
    if (!current || current.caseId === caseId) return;
    setCaseTarget({ ...current, caseId });
    // Nachbar-Akte behält den aktiven Tab (#185); die case-ID im
    // kanonischen Hash wird mit aktualisiert, damit ein Reload
    // die Nachbar-Akte und nicht die vorige öffnet.
    window.history.replaceState(
      caseHistoryState(current.tenantId, caseId, current.returnTo), '',
      window.location.pathname + window.location.search
      + caseHash(current.tenantId, caseId,
        parseCaseTab(window.location.hash)));
    window.scrollTo(0, 0);
  }, []);
  const closeCaseTo = useCallback((returnTo: CaseReturnView) => {
    if (returnTo === 'tagesliste') {
      setTaskListReturnReload(value => value + 1);
    }
    setCaseTarget(null);
    setView(returnTo);
  }, []);
  const closeCase = useCallback(() => {
    if (formSheetOpen()) return;
    // Browser-Zurück nur nutzen, wenn der eigene Akten-Eintrag oben
    // liegt; popstate schließt dann und stellt Scroll/Kontext wieder
    // her. Liegt ein Formular-Overlay (#176) darueber oder wurde der
    // Eintrag ersetzt, wuerde back() den falschen Eintrag treffen.
    if (casePushedRef.current
      && isCurrentCaseHistoryEntry(window.history.state, caseTargetRef.current)) {
      window.history.back(); return;
    }
    casePushedRef.current = false;
    if (caseTargetRef.current) closeCaseTo(caseTargetRef.current.returnTo);
  }, [closeCaseTo]);
  const openIntake = useCallback((intakeTenantId: number, returnTo: IntakeReturnView) => {
    if (intakeTargetRef.current) return;
    caseScrollRef.current = { view: returnTo, y: window.scrollY };
    setCaseTarget(null); casePushedRef.current = false;
    setIntakeTarget({ tenantId: intakeTenantId, returnTo });
    setView('fallaufnahme');
    window.history.pushState(intakeHistoryState(intakeTenantId, returnTo), '',
      window.location.pathname + window.location.search);
    intakePushedRef.current = true;
    window.scrollTo(0, 0);
  }, []);
  const closeIntakeTo = useCallback((returnTo: IntakeReturnView) => {
    setIntakeTarget(null);
    setView(returnTo);
  }, []);
  const closeIntake = useCallback(() => {
    // Abbrechen/Zurueck schliesst deterministisch in der Ansicht
    // (#267): history.back() hing am popstate-Dispatch und konnte
    // bei einem dazwischenliegenden FormSheet-Eintrag nur die URL
    // aendern, waehrend die Aufnahme offen blieb. Der eigene
    // Intake-Eintrag wird ersetzt, damit Browser-Vorwaerts die
    // verworfene Aufnahme nicht erneut oeffnet.
    if (intakePushedRef.current
      && isCurrentIntakeHistoryEntry(window.history.state, intakeTargetRef.current)) {
      window.history.replaceState(null, '',
        window.location.pathname + window.location.search);
    }
    intakePushedRef.current = false;
    if (intakeTargetRef.current) closeIntakeTo(intakeTargetRef.current.returnTo);
  }, [closeIntakeTo]);
  const leaveCaseViaNavigation = useCallback(() => {
    // Hauptnavigation/Vereinswechsel weg von der offenen Akte: den
    // gepushten History-Eintrag konsumieren, sonst öffnet
    // Browser-Vorwärts die Akte erneut.
    if (casePushedRef.current) {
      window.history.replaceState(null, '',
        window.location.pathname + window.location.search);
    }
    setCaseTarget(null);
    casePushedRef.current = false;
    if (intakePushedRef.current) {
      window.history.replaceState(null, '',
        window.location.pathname + window.location.search);
    }
    setIntakeTarget(null);
    intakePushedRef.current = false;
    caseScrollRef.current = null;
  }, []);
  useEffect(() => {
    // Zentrale Session-401-Behandlung (Issue #14): Der Fetch-Interceptor
    // in session.js meldet abgelaufene/ungueltige Sitzungen. Statt
    // lokaler Fehler in der angemeldeten Shell geht es sauber zur
    // Anmeldung zurueck. Ohne aktive Sitzung (erster Besuch) und bei
    // veralteten Requests vor der aktuellen Anmeldung passiert nichts.
    const onSessionExpired = (event: Event) => {
      if (!userRef.current && !identityEmailRef.current) return;
      const startedAt = (event as CustomEvent<{ startedAt?: number }>).detail?.startedAt;
      // Gleichstand zaehlt als veraltet: Date.now() hat nur
      // Millisekundenaufloesung, ein Request von vor der erneuten
      // Anmeldung kann denselben Zeitstempel tragen.
      if (typeof startedAt === 'number' && startedAt <= sessionEstablishedAtRef.current) return;
      sessionEstablishedAtRef.current = 0;
      leaveCaseViaNavigation();
      clearTeamsOrganisationLink();
      setUserMenuOpen(false);
      setUser(null);
      setIdentityEmail('');
      setCsrfToken('');
      setTenantId(null);
      setPassword('');
      setLabelTarget(null);
      setLabelLinkDenied(false);
      setSampleLabelTarget(null);
      setSampleLabelLinkDenied(false);
      setCaseSearchOpen(false);
      setLabFocusSampleId(null);
      setView('uebersicht');
      setResetNotice('');
      setAuthError('Ihre Sitzung ist abgelaufen. Bitte melden Sie sich erneut an.');
    };
    window.addEventListener(SESSION_EXPIRED_EVENT, onSessionExpired);
    return () => window.removeEventListener(SESSION_EXPIRED_EVENT, onSessionExpired);
  }, [leaveCaseViaNavigation, clearTeamsOrganisationLink]);
  useEffect(() => {
    const onPopState = (event: PopStateEvent) => {
      // Formular-Overlay (#176) besitzt seinen History-Eintrag selbst:
      // Schließen/Zurück darf die Akte nicht neu öffnen oder scrollen.
      if (sessionStorage.getItem('hogcare-form-sheet-consume')) {
        sessionStorage.removeItem('hogcare-form-sheet-consume');
        return;
      }
      if (document.querySelector('.form-sheet')) return;
      if (isDeadFormSheetEntry(event.state, false)) {
        // Browser-Vorwaerts auf den konsumierten Formular-Eintrag:
        // toten State sofort wieder verlassen statt desynchronisieren.
        sessionStorage.setItem('hogcare-form-sheet-consume', '1');
        window.history.back();
        return;
      }
      // Dispatch nach State-Inhalt: Case- und Intake-Einträge können
      // übereinander liegen (Etikett-Link aus offener Aufnahme).
      if (parseCaseHistoryState(event.state)) {
        const result = resolveCasePopState(event.state, caseTargetRef.current, tenantIdRef.current);
        if (result.action === 'open') {
          const savedScroll = scrollToSaveOnPopOpen(
            caseTargetRef.current, result.target, window.scrollY);
          if (savedScroll && viewRef.current !== 'fallaufnahme') caseScrollRef.current = savedScroll;
          setIntakeTarget(null); intakePushedRef.current = false;
          setCaseTarget(result.target);
          setView('fallakte');
          casePushedRef.current = true;
          window.scrollTo(0, 0);
        }
        return;
      }
      if (parseIntakeHistoryState(event.state)) {
        const intakeResult = resolveIntakePopState(
          event.state, intakeTargetRef.current, tenantIdRef.current);
        if (intakeResult.action === 'open') {
          const targetTenant = userRef.current?.tenants
            .find(tenant => tenant.id === intakeResult.target.tenantId);
          if (!targetTenant || !can(targetTenant, 'cases.create')) {
            setIntakeTarget(null); intakePushedRef.current = false;
            setView('uebersicht');
            return;
          }
          if (!intakeTargetRef.current && viewRef.current !== 'fallakte') {
            caseScrollRef.current = { view: intakeResult.target.returnTo, y: window.scrollY };
          }
          setCaseTarget(null); casePushedRef.current = false;
          setIntakeTarget(intakeResult.target);
          setView('fallaufnahme');
          intakePushedRef.current = true;
          window.scrollTo(0, 0);
        }
        return;
      }
      if (intakeTargetRef.current) {
        intakePushedRef.current = false;
        closeIntakeTo(intakeTargetRef.current.returnTo);
        return;
      }
      const result = resolveCasePopState(event.state, caseTargetRef.current, tenantIdRef.current);
      if (result.action === 'close') {
        casePushedRef.current = false;
        closeCaseTo(result.returnTo);
      }
    };
    window.addEventListener('popstate', onPopState);
    return () => window.removeEventListener('popstate', onPopState);
  }, [closeCaseTo, closeIntakeTo]);
  useEffect(() => {
    // Scrollposition der Ausgangsansicht wiederherstellen. Die
    // Tagesliste lädt ihre Zeilen asynchron, deshalb bis ~3 s warten,
    // bis das Dokument hoch genug für die Zielposition ist. Scrollt
    // der Nutzer selbst, bricht die Wiederherstellung ab.
    const saved = caseScrollRef.current;
    if (!saved || caseTarget !== null || intakeTarget !== null || view !== saved.view) return;
    caseScrollRef.current = null;
    let cancelled = false;
    let timer = 0;
    let programmaticY: number | null = null;
    const startedAt = Date.now();
    const cancel = () => { cancelled = true; window.clearTimeout(timer); };
    const onUserScroll = () => cancel();
    const onScroll = () => {
      // Scroll-Ereignisse, die nicht von unserem scrollTo stammen
      // (z. B. Scrollbalken ziehen), sind Nutzer-Scrollen.
      if (programmaticY === null || Math.abs(window.scrollY - programmaticY) > 2) cancel();
    };
    const restore = () => {
      if (cancelled) return;
      const step = scrollRestoreStep({
        savedY: saved.y,
        documentHeight: document.documentElement.scrollHeight,
        viewportHeight: window.innerHeight,
        elapsedMs: Date.now() - startedAt,
      });
      if (step === 'scroll') {
        window.scrollTo(0, saved.y);
        programmaticY = window.scrollY;
        return;
      }
      if (step === 'wait') timer = window.setTimeout(restore, 100);
    };
    window.addEventListener('wheel', onUserScroll, { passive: true });
    window.addEventListener('touchmove', onUserScroll, { passive: true });
    window.addEventListener('keydown', onUserScroll);
    window.addEventListener('scroll', onScroll, { passive: true });
    const frame = window.requestAnimationFrame(restore);
    return () => {
      cancel();
      window.cancelAnimationFrame(frame);
      window.removeEventListener('wheel', onUserScroll);
      window.removeEventListener('touchmove', onUserScroll);
      window.removeEventListener('keydown', onUserScroll);
      window.removeEventListener('scroll', onScroll);
    };
  }, [view, caseTarget, intakeTarget]);

  useEffect(() => {
    if (!user || !labelTarget) return;
    const targetTenant = user.tenants.find(tenant => tenant.id === labelTarget.tenantId);
    setLabelLinkDenied(!targetTenant || !can(targetTenant, 'cases.view_assigned'));
    if (targetTenant) setTenantId(targetTenant.id);
    if (targetTenant && can(targetTenant, 'cases.view_assigned')) {
      // Reload des eigenen Fallakten-Eintrags: History-State und
      // kanonischer Hash (#tenant=…&case=…&tab=…) zeigen schon auf
      // genau diese Akte. Nur den State wiederherstellen, keinen
      // weiteren Eintrag pushen; Browser-Zurück führt weiter zur
      // Ausgangsansicht, der Tab kommt aus dem Hash.
      const ownEntry = parseCaseHistoryState(window.history.state);
      if (ownEntry && ownEntry.tenantId === labelTarget.tenantId
        && ownEntry.caseId === labelTarget.caseId) {
        setCaseTarget(ownEntry);
        setView('fallakte');
        casePushedRef.current = true;
        setLabelTarget(null);
        return;
      }
      // Frischer Deep-Link: den eingehenden Hash-Eintrag zuerst per
      // replaceState in den Falllisten-Eintrag verwandeln, sonst
      // stellt Browser-Zurück das Fragment wieder her und
      // hashchange öffnet den Fall erneut. openCase pusht danach
      // den Fallakten-Eintrag mit kanonischem Hash; den Tab des
      // Deep-Links übergibt dieser Flow explizit, weil der
      // case-Param dann schon konsumiert ist.
      const tabHash = caseTabHashSuffix(window.location.hash);
      window.history.replaceState(null, '',
        window.location.pathname + window.location.search
        + mainViewHash('', 'faelle'));
      openCase(labelTarget.tenantId, labelTarget.caseId, 'faelle', tabHash);
      setLabelTarget(null);
    } else {
      setView('faelle');
      window.history.replaceState(null, '', window.location.pathname + window.location.search);
      setLabelTarget(null);
    }
  }, [user, labelTarget, openCase]);

  useEffect(() => {
    if (!user || !sampleLabelTarget) return;
    const targetTenant = user.tenants.find(tenant => tenant.id === sampleLabelTarget.tenantId);
    setSampleLabelLinkDenied(!targetTenant || !can(targetTenant, 'samples.view_pending'));
    if (targetTenant) setTenantId(targetTenant.id);
    setView('labor');
    window.history.replaceState(null, '', window.location.pathname + window.location.search);
    if (!targetTenant || !can(targetTenant, 'samples.view_pending')) {
      setSampleLabelTarget(null);
    }
  }, [user, sampleLabelTarget]);

  useEffect(() => {
    const onHashChange = () => {
      setLabelLinkDenied(false);
      // Der kanonische Fallakten-Hash enthält tenant/case: Beim
      // Browser-Vorwärts in die Akte (popstate hat sie geöffnet)
      // oder bei manueller Tab-Änderung an der offenen Akte darf
      // er den Deep-Link-Flow nicht erneut auslösen, sonst würde
      // dieselbe Akte ein zweites Mal gepusht. Nur ein Link auf
      // eine andere Akte ist ein neuer Deep-Link.
      const link = caseLinkFromUrl();
      const ownEntry = parseCaseHistoryState(window.history.state);
      const openTarget = caseTargetRef.current;
      const isOpenCaseLink = link !== null && (
        (ownEntry !== null && ownEntry.tenantId === link.tenantId
          && ownEntry.caseId === link.caseId)
        || (openTarget !== null && openTarget.tenantId === link.tenantId
          && openTarget.caseId === link.caseId));
      setLabelTarget(isOpenCaseLink ? null : link);
      setSampleLabelLinkDenied(false);
      setSampleLabelTarget(sampleLinkFromUrl());
      // Teams/Organisation besitzt den Hash mit Unteransicht und
      // optionalem Verein (#237); Alt-Links #view=teams bzw.
      // #view=organisation laufen ueber denselben Pfad. Ein Link
      // auf einen fremden/unbekannten Verein wird abgewiesen und
      // aus der URL entfernt, statt die Daten des aktuell
      // ausgewaehlten Vereins unter fremder ID zu zeigen
      // (Copilot-Fund PR #242).
      const subView = parseTeamsOrganisationHash(window.location.hash);
      if (subView && permissionsDirtyRef.current
        && !permissionsLeaveConfirmedRef.current) {
        // Entwurf nicht still verwerfen: Hash auf Verwaltung
        // zurück und dieselbe Rückfrage wie bei interner
        // Navigation öffnen. Erst Verwerfen wendet den
        // ursprünglich gewünschten Hash an.
        const intendedHash = window.location.hash;
        window.history.replaceState(window.history.state, '',
          window.location.pathname + window.location.search
          + adminTabHash('', 'rechte'));
        guardPermissionsLeave(() => {
          window.location.hash = intendedHash;
        });
        return;
      }
      if (subView && !formSheetOpen()
        && !caseTargetRef.current && !intakeTargetRef.current) {
        const linkTenantId = parseTeamsOrganisationTenant(window.location.hash);
        const currentUser = userRef.current;
        if (linkTenantId && currentUser
          && !currentUser.tenants.some(t => t.id === linkTenantId)) {
          const currentView = viewRef.current;
          const hash = currentView === 'teams-organisation'
            ? teamsOrganisationHash(teamsOrganisationViewRef.current,
              tenantIdRef.current ?? currentUser.tenants[0]?.id)
            : mainViewHash('', isMainView(currentView)
              ? currentView : 'uebersicht');
          window.history.replaceState(window.history.state, '',
            window.location.pathname + window.location.search + hash);
          return;
        }
        if (linkTenantId && currentUser) setTenantId(linkTenantId);
        setTeamsOrganisationView(subView);
        setTeamsOrganisationVisited(current =>
          current.includes(subView) ? current : [...current, subView]);
        setView('teams-organisation');
        return;
      }
      // Manuell geänderter/eingefügter #view=…-Hash wechselt die
      // Hauptansicht. Bei offener Akte/Aufnahme besitzt deren
      // History-Eintrag den Hash (#tenant=…&case=…&tab=…), dann
      // nichts tun; Browser-Zurück aus der Akte regelt popstate.
      const mainView = parseMainView(window.location.hash)
        ?? (window.location.hash.startsWith('#verwaltung-') ? 'verwaltung' as const : null);
      const nextAdminTab = parseAdminTab(window.location.hash);
      if (mainView === 'verwaltung'
        && nextAdminTab !== 'rechte' && adminTabRef.current === 'rechte'
        && permissionsDirtyRef.current && !permissionsLeaveConfirmedRef.current) {
        const intendedHash = window.location.hash;
        window.history.replaceState(window.history.state, '',
          window.location.pathname + window.location.search
          + adminTabHash('', 'rechte'));
        guardPermissionsLeave(() => { window.location.hash = intendedHash; });
        return;
      }
      if (mainView && mainView !== 'verwaltung'
        && permissionsDirtyRef.current
        && !permissionsLeaveConfirmedRef.current) {
        const intendedHash = window.location.hash;
        window.history.replaceState(window.history.state, '',
          window.location.pathname + window.location.search
          + adminTabHash('', 'rechte'));
        guardPermissionsLeave(() => {
          window.location.hash = intendedHash;
        });
        return;
      }
      if (mainView && !formSheetOpen()
        && !caseTargetRef.current && !intakeTargetRef.current) {
        if (mainView === 'verwaltung') setAdminTab(nextAdminTab ?? 'mitglieder');
        setView(mainView);
      }
    };
    window.addEventListener('hashchange', onHashChange);
    return () => window.removeEventListener('hashchange', onHashChange);
  }, []);

  useEffect(() => {
    // Aktive Hauptansicht als #view=… in die URL schreiben, damit
    // Reload und geteilte Links dieselbe Ansicht öffnen (#163).
    // Nur replaceState: Hauptnavigation erzeugt wie bisher keinen
    // eigenen History-Eintrag, Akte/Aufnahme pushen ihre Einträge
    // darüber und Browser-Zurück landet wieder auf dieser URL.
    // Solange ein Token-/Etikett-Deep-Link noch nicht konsumiert
    // ist, den Hash nicht anfassen: Die Flows oben entfernen ihn
    // selbst, und ein frühes Überschreiben würde ihr Ziel löschen.
    // Teams/Organisation schreibt seinen Hash selbst
    // (#view=teams-organisation&ansicht=…&tenant=…, #237); die
    // generische Synchronisierung wuerde Verein/Unteransicht
    // sonst beim Oeffnen wieder aus der URL entfernen.
    if (!isMainView(view) || view === 'teams-organisation'
      || inviteToken || resetToken
      || labelTarget || sampleLabelTarget) return;
    const hash = view === 'verwaltung'
      ? adminTabHash(window.location.hash, parseAdminTab(window.location.hash) ?? adminTab)
      : mainViewHash(window.location.hash, view);
    if (hash !== window.location.hash) {
      window.history.replaceState(window.history.state, '',
        window.location.pathname + window.location.search + hash);
    }
  }, [view, adminTab, inviteToken, resetToken, labelTarget, sampleLabelTarget]);

  useEffect(() => {
    // Hash-/manuell gesetzte Hauptansicht ohne Recht im aktuellen
    // Verein auf die Uebersicht zuruecksetzen (Copilot-Review
    // #239): Die Anzeige fiel ueber activeView schon zurueck, aber
    // View-State und Hash blieben stehen und wuerden beim
    // Vereinswechsel ploetzlich die alte Ansicht oeffnen.
    // Ausnahmen: Einstellungen (eigene), Statistik (bewusste
    // Keine-Berechtigung-Ansicht, #174), Teams/Organisation als
    // Teammitglied und Etikett-Deep-Links (eigene Fehleransicht).
    if (!user || inviteToken || resetToken || labelTarget
      || sampleLabelTarget || labelLinkDenied || sampleLabelLinkDenied
      || !isMainView(view) || view === 'uebersicht'
      || view === 'einstellungen' || view === 'statistik') return;
    const currentTenant = user.tenants.find(t => t.id === tenantId)
      ?? user.tenants[0];
    if (!currentTenant) return;
    const entry = NAV.find(item => item.view === view);
    const allowed = view === 'teams-organisation'
      ? allowedTeamsOrganisationViews(
        currentTenant.permissions, currentTenant.teams.length > 0).length > 0
      : entry !== undefined && can(currentTenant, entry.permission);
    if (!allowed) setView('uebersicht');
  }, [user, tenantId, view, inviteToken, resetToken, labelTarget,
    sampleLabelTarget, labelLinkDenied, sampleLabelLinkDenied]);

  useEffect(() => {
    // Deep-/Alt-Link auf Teams/Organisation erst nach der Anmeldung
    // oeffnen (Rechte des Vereins entscheiden dann ueber die
    // sichtbare Unteransicht); nur einmal konsumieren, damit ein
    // spaeteres refreshUser() nicht zurueckspringt.
    if (!user || teamsOrganisationLinkConsumedRef.current) return;
    const subView = parseTeamsOrganisationHash(window.location.hash);
    if (!subView) return;
    teamsOrganisationLinkConsumedRef.current = true;
    const linkTenantId = parseTeamsOrganisationTenant(window.location.hash);
    if (linkTenantId && !user.tenants.some(t => t.id === linkTenantId)) {
      // Fremder/unbekannter Verein im Link: nicht die Daten des
      // aktuell ausgewaehlten Vereins unter fremder ID zeigen
      // (Copilot-Fund PR #242), Link verwerfen.
      window.history.replaceState(null, '',
        window.location.pathname + window.location.search
        + mainViewHash('', 'uebersicht'));
      setView('uebersicht');
      return;
    }
    if (linkTenantId) setTenantId(linkTenantId);
    setTeamsOrganisationView(subView);
    setTeamsOrganisationVisited(current =>
      current.includes(subView) ? current : [...current, subView]);
    setView('teams-organisation');
  }, [user]);

  useEffect(() => {
    // Deep-Link auf eine nicht erlaubte Unteransicht auf die
    // tatsaechlich gezeigte korrigieren (#237).
    if (!user || view !== 'teams-organisation') return;
    // Initialer Deep-Link auf einen gueltigen Nicht-Standard-Verein:
    // Der Deep-Link-Effect setzt tenantId erst in diesem Commit, die
    // Korrektur darf nicht vorher mit dem Default-Verein laufen und
    // ansicht/tenant in der URL durch dessen Werte ersetzen
    // (Copilot-Hinweis PR #242). Sobald tenantId dem Link folgt,
    // laeuft sie mit dem richtigen Verein erneut.
    const linkTenantId = parseTeamsOrganisationTenant(window.location.hash);
    if (linkTenantId && linkTenantId !== tenantId) return;
    const activeTenant = user.tenants.find(t => t.id === tenantId) ?? user.tenants[0];
    if (!activeTenant) return;
    const allowed = allowedTeamsOrganisationViews(
      activeTenant.permissions, activeTenant.teams.length > 0);
    const hashView = parseTeamsOrganisationHash(window.location.hash);
    if (allowed.length > 0 && hashView && !allowed.includes(hashView)) {
      window.history.replaceState(null, '',
        window.location.pathname + window.location.search
        + teamsOrganisationHash(allowed[0], activeTenant.id));
    }
  }, [user, tenantId, view]);

  useEffect(() => { if (inviteToken) storeInvite(inviteToken, inviteNeedsLogin); },
    [inviteToken, inviteNeedsLogin]);

  function clearInvite() {
    storeInvite('', false);
    setInviteToken('');
    setInvitePreview(null);
    setInviteError('');
    setInviteNeedsLogin(false);
    window.history.replaceState(null, '', window.location.pathname);
  }

  async function acceptInvite(event: React.FormEvent) {
    event.preventDefault();
    if (inviteSubmitting) return;
    const sessionEmail = user?.email ?? identityEmail;
    const matchingUser = sessionEmail && invitePreview && sameEmail(sessionEmail, invitePreview.email);
    if (!matchingUser && invitePassword !== invitePassword2) {
      setInviteError('Die Passwörter stimmen nicht überein.');
      return;
    }
    setInviteSubmitting(true);
    setInviteError('');
    try {
      const response = await fetch('api/invitation-accept.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-HogCare-Request': '1' },
        body: JSON.stringify({
          token: inviteToken,
          displayName: matchingUser ? '' : inviteName,
          password: matchingUser ? '' : invitePassword,
        }),
      });
      const data = await response.json().catch(() => ({}));
      if (!response.ok) {
        if (data.code === 'existing_user_login_required' && invitePreview) {
          setInviteNeedsLogin(true);
          setEmail(invitePreview.email);
          setPassword('');
        }
        if (data.code === 'logout_required') {
          // Sitzung kam erst nach dem Laden dazu (anderer Tab):
          // Identitaet nachladen, damit der Abmelde-Button erscheint.
          const me = await fetch('api/me.php').catch(() => null);
          const meData = await me?.json().catch(() => null) as TenantlessResponse | null;
          if (meData?.code === 'tenantless_session' && meData.email) {
            setIdentityEmail(meData.email);
            if (meData.csrfToken) setCsrfToken(meData.csrfToken);
          }
        }
        throw new Error(data.error || 'Beitritt fehlgeschlagen.');
      }
      sessionEstablishedAtRef.current = Date.now(); setUser(data.user);
      setIdentityEmail('');
      setCsrfToken(data.csrfToken);
      setTenantId(data.tenantId ?? data.user.tenants[0]?.id ?? null);
      setInvitePassword('');
      setInvitePassword2('');
      clearInvite();
    } catch (error) {
      setInviteError(error instanceof Error ? error.message : 'Beitritt fehlgeschlagen.');
    } finally {
      setInviteSubmitting(false);
    }
  }

  async function requestReset() {
    setSubmitting(true); setAuthError(''); setResetNotice('');
    try {
      const r = await fetch('api/password-reset.php', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-HogCare-Request': '1' }, body: JSON.stringify({ action: 'request', email }) });
      const d = await r.json().catch(() => ({})); if (!r.ok) throw new Error(d.error || 'Anfrage fehlgeschlagen.');
      setResetNotice(d.message);
    } catch (e) { setAuthError(e instanceof Error ? e.message : 'Anfrage fehlgeschlagen.'); } finally { setSubmitting(false); }
  }
  async function redeemReset(event: React.FormEvent) {
    event.preventDefault(); if (resetPassword !== resetPassword2) { setAuthError('Die Passwörter stimmen nicht überein.'); return; }
    setSubmitting(true); setAuthError('');
    try {
      const r = await fetch('api/password-reset.php', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-HogCare-Request': '1' }, body: JSON.stringify({ action: 'redeem', token: resetToken, password: resetPassword }) });
      const d = await r.json().catch(() => ({})); if (!r.ok) throw new Error(d.error || 'Zurücksetzen fehlgeschlagen.');
      setResetToken(''); setUser(null); setCsrfToken(''); setResetPassword(''); setResetPassword2(''); history.replaceState(null, '', window.location.pathname + window.location.search);
      setResetNotice('Passwort wurde geändert. Bitte melden Sie sich neu an.');
    } catch (e) { setAuthError(e instanceof Error ? e.message : 'Zurücksetzen fehlgeschlagen.'); } finally { setSubmitting(false); }
  }
  async function login(event: React.FormEvent) {
    event.preventDefault();
    setSubmitting(true);
    setAuthError('');
    try {
      const response = await fetch('api/login.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-HogCare-Request': '1' },
        body: JSON.stringify({ email, password }),
      });
      const data = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(data.error || 'Anmeldung fehlgeschlagen.');
      if (!data.user) {
        // Konto ohne aktiven Verein: Identitaet merken; auf der
        // Einladungsseite kann die Einladung jetzt angenommen werden.
        sessionEstablishedAtRef.current = Date.now(); setIdentityEmail(data.email ?? email);
        setCsrfToken(data.csrfToken ?? '');
        setInviteNeedsLogin(false);
        setPassword('');
        setAuthError('Ihr Konto ist derzeit keinem Verein zugeordnet.');
        return;
      }
      setIdentityEmail('');
      sessionEstablishedAtRef.current = Date.now(); setUser(data.user);
      setCsrfToken(data.csrfToken);
      setTenantId(data.user.tenants[0]?.id ?? null);
      setPassword('');
    } catch (error) {
      setAuthError(error instanceof Error ? error.message : 'Anmeldung fehlgeschlagen.');
    } finally {
      setSubmitting(false);
    }
  }

  async function refreshUser() {
    const me = await fetch('api/me.php').catch(() => null);
    if (me?.ok) {
      const fresh = await me.json().catch(() => null) as AuthResponse | null;
      if (fresh) { setUser(fresh.user); setCsrfToken(fresh.csrfToken); }
    }
  }

  async function logout() {
    if (submitting) return;
    setUserMenuOpen(false);
    setSubmitting(true);
    setAuthError('');
    const finishLogout = () => {
      // Fallakten-Navigation wie beim Verlassen per Hauptnavigation
      // bereinigen, damit Browser-Vorwärts nach erneutem Anmelden
      // (anderer Nutzer/Verein) die alte Akte nicht wieder öffnet.
      leaveCaseViaNavigation();
      clearTeamsOrganisationLink();
      sessionEstablishedAtRef.current = 0;
      setAuthError('');
      setUser(null);
      setIdentityEmail('');
      setCsrfToken('');
      setTenantId(null);
      setPassword('');
      setLabelTarget(null);
      setLabelLinkDenied(false);
      setView('uebersicht');
    };
    const requestLogout = (token: string) => fetch('api/logout.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-HogCare-Request': '1', 'X-CSRF-Token': token },
      body: '{}',
    });
    try {
      let response = await requestLogout(csrfToken);
      // 401 heißt: Sitzung ist bereits weg (z. B. Doppelklick/zweiter Tab) –
      // das ist eine erfolgreiche Abmeldung, kein Fehler.
      if (response.ok || response.status === 401) { finishLogout(); return; }
      const data = await response.json().catch(() => ({}));
      if (response.status === 403 && data.code === 'csrf_invalid') {
        // CSRF-Token veraltet (z. B. Login in anderem Tab): Sitzung prüfen,
        // frisches Token holen und genau einmal erneut abmelden.
        const me = await fetch('api/me.php');
        if (me.status === 401) {
          // Tenantlose Sitzung: frisches CSRF aus der 401-Antwort
          // holen und damit erneut abmelden statt fertig zu melden.
          const meData = await me.json().catch(() => null) as TenantlessResponse | null;
          if (meData?.code === 'tenantless_session' && meData.csrfToken) {
            setCsrfToken(meData.csrfToken);
            response = await requestLogout(meData.csrfToken);
            if (response.ok || response.status === 401) { finishLogout(); return; }
          } else { finishLogout(); return; }
        }
        if (me.ok) {
          const fresh = await me.json().catch(() => null) as AuthResponse | null;
          if (fresh?.csrfToken) {
            setCsrfToken(fresh.csrfToken);
            response = await requestLogout(fresh.csrfToken);
            if (response.ok || response.status === 401) { finishLogout(); return; }
          }
        }
      }
      throw new Error('Abmeldung fehlgeschlagen. Bitte laden Sie die Seite neu.');
    } catch (error) {
      // Antwort kann verloren gehen, obwohl der Server die Sitzung bereits
      // widerrufen hat: dann zeigt me.php 401 und die UI meldet korrekt ab.
      const me = await fetch('api/me.php').catch(() => null);
      if (me?.status === 401) {
        const meData = await me.json().catch(() => null) as TenantlessResponse | null;
        if (meData?.code !== 'tenantless_session') { finishLogout(); return; }
        if (meData.email) setIdentityEmail(meData.email);
        if (meData.csrfToken) setCsrfToken(meData.csrfToken);
      }
      setAuthError(error instanceof Error ? error.message : 'Abmeldung fehlgeschlagen.');
    } finally {
      setSubmitting(false);
    }
  }

  if (inviteToken) {
    const sessionEmail = user?.email ?? identityEmail;
    const matchingUser = sessionEmail && invitePreview && sameEmail(sessionEmail, invitePreview.email);
    const otherUser = sessionEmail && invitePreview && !sameEmail(sessionEmail, invitePreview.email);
    return <main className="login-main">
      <header><p className="eyebrow">HogCare</p><h1>Einladung</h1>
        <p>Beitritt per Einladungslink.</p></header>
      <section aria-live="polite">
        {inviteLoading || authLoading ? <p>Prüfe Einladung …</p>
        : !invitePreview ? <>
            <p className="error" role="alert">{inviteError || 'Diese Einladung ist ungültig oder abgelaufen.'}</p>
            <button type="button" onClick={clearInvite}>Zur Anmeldung</button>
          </>
        : <>
            <h2>{invitePreview.tenantName}</h2>
            <p>Sie wurden als <strong>{invitePreview.roleLabels.join(', ')}</strong> eingeladen{invitePreview.teamName
              ? <> für das Team <strong>{invitePreview.teamName}</strong></> : null}.{' '}
              Der Link gilt bis {formatDate(invitePreview.expiresAt)} und kann nur einmal verwendet werden.</p>
            <p>Einladung für: <strong>{invitePreview.email}</strong></p>
            {matchingUser ? <form onSubmit={acceptInvite}>
                <p>Sie sind mit dieser E-Mail-Adresse angemeldet. Ihr Name und Ihr Passwort bleiben unverändert.</p>
                <button type="submit" disabled={inviteSubmitting}>
                  {inviteSubmitting ? 'Beitritt läuft …' : 'Einladung annehmen und beitreten'}</button>
              </form>
            : inviteNeedsLogin ? <>
                <p>Für diese E-Mail-Adresse gibt es bereits ein Konto. Bitte melden Sie sich damit an,
                  danach können Sie die Einladung hier annehmen.</p>
                <form onSubmit={login}>
                  <label>E-Mail<input type="email" autoComplete="username" readOnly value={invitePreview.email} /></label>
                  <label>Passwort<input type="password" autoComplete="current-password" required
                    value={password} onChange={e => setPassword(e.target.value)} /></label>
                  <button type="submit" disabled={submitting}>{submitting ? 'Anmeldung läuft …' : 'Anmelden'}</button>
                </form>
              </>
            : otherUser ? <>
                <p className="error" role="alert">Sie sind als {sessionEmail} angemeldet, die Einladung gilt aber
                  für {invitePreview.email}. Bitte melden Sie sich ab und öffnen Sie den Link erneut.</p>
                <button type="button" onClick={logout} disabled={submitting}>Abmelden</button>
              </>
            : <form onSubmit={acceptInvite}>
                <label>Ihr Name<input type="text" autoComplete="name" required minLength={2} maxLength={160}
                  value={inviteName} onChange={e => setInviteName(e.target.value)} /></label>
                <label>Passwort (mindestens 12 Zeichen)<input type="password" autoComplete="new-password"
                  required minLength={12} value={invitePassword}
                  onChange={e => setInvitePassword(e.target.value)} /></label>
                <label>Passwort wiederholen<input type="password" autoComplete="new-password"
                  required minLength={12} value={invitePassword2}
                  onChange={e => setInvitePassword2(e.target.value)} /></label>
                <button type="submit" disabled={inviteSubmitting}>
                  {inviteSubmitting ? 'Beitritt läuft …' : 'Konto erstellen und beitreten'}</button>
              </form>}
            {inviteError && <p className="error" role="alert">{inviteError}</p>}
            {authError && <p className="error" role="alert">{authError}</p>}
            <button type="button" className="ghost" onClick={clearInvite}>
              Einladung abbrechen und zur Anmeldung</button>
          </>}
      </section>
    </main>;
  }

  if (!user || resetToken) {
    return <main className="login-main login-screen">
      <header>
        {logoFailed
          ? <span className="brand-mark login-logo-fallback" aria-hidden="true">🦔</span>
          : <img className="login-logo" src={branding.logo} alt={`Logo ${branding.clubName}`}
              onError={() => setLogoFailed(true)} />}
        <p className="eyebrow">{branding.productName}</p><h1>{branding.clubName}</h1>
        {branding.tagline && <p>{branding.tagline}</p>}
      </header>
      <section className="login-form-card" aria-live="polite">
        <h2>Anmelden</h2>
        <p>Willkommen zurück. Melden Sie sich mit Ihrem Konto an.</p>
        {resetToken ? <form onSubmit={redeemReset}>
          <label>Neues Passwort<input type="password" autoComplete="new-password" required minLength={12} value={resetPassword} onChange={e => setResetPassword(e.target.value)} /></label>
          <label>Passwort wiederholen<input type="password" autoComplete="new-password" required minLength={12} value={resetPassword2} onChange={e => setResetPassword2(e.target.value)} /></label>
          <button type="submit" disabled={submitting}>Passwort setzen</button>
        </form> : authLoading ? <p>Prüfe Sitzung …</p> : <form onSubmit={login}>
          <label>E-Mail<input type="email" autoComplete="username" required value={email} onChange={e => setEmail(e.target.value)} /></label>
          <label>Passwort<input type="password" autoComplete="current-password" required value={password} onChange={e => setPassword(e.target.value)} /></label>
          <button type="submit" disabled={submitting}>{submitting ? 'Anmeldung läuft …' : 'Anmelden'}</button>
          <button type="button" className="ghost" disabled={submitting || !email} onClick={requestReset}>Passwort vergessen</button>
        </form>}
        {resetNotice && <p role="status">{resetNotice}</p>}
        {authError && <p className="error" role="alert">{authError}</p>}
        {identityEmail && <>
          <p>Sie sind als {identityEmail} angemeldet, Ihr Konto ist aber
            derzeit keinem Verein zugeordnet. Öffnen Sie einen
            Einladungslink für diese E-Mail-Adresse oder melden Sie
            sich ab, um ein anderes Konto zu verwenden.</p>
          <button type="button" onClick={logout} disabled={submitting}>
            {submitting ? 'Abmeldung läuft …' : 'Abmelden'}</button>
        </>}
      </section>
      <section className="login-status" aria-live="polite">
        <h2>Systemstatus</h2>
        {health ? <p className="ok">Bereit: {health.app} für {health.tenant} ({health.status})</p> : healthError ? <p className="error">{healthError}</p> : <p>Prüfe Verbindung …</p>}
      </section>
    </main>;
  }

  const tenant = user.tenants.find(t => t.id === tenantId) ?? user.tenants[0];
  const currentUserId = user.id;
  // Eigene Teams sehen auch Rollen ohne teams.view_own (z. B. Labor als Teammitglied).
  const teamsOrganisationViews = allowedTeamsOrganisationViews(
    tenant.permissions, tenant.teams.length > 0);
  const nav = NAV.filter(item => item.view === 'teams-organisation'
    ? teamsOrganisationViews.length > 0
    : can(tenant, item.permission));
  // Nur mobile Navigation persoenlich sortiert (#121); Sidebar bleibt Standard.
  // Alt-Reihenfolgen mit 'teams'/'organisation' auf den gemeinsamen
  // Punkt migrieren (#237), sonst stuende er doppelt bzw. gar nicht da.
  const mobileNav = orderMobileNavItems(
    nav, normalizeMobileNavOrder(tenant.mobileNavOrder));
  async function saveMobileNavOrder(nextOrder: string[] | null) {
    if (navOrderSaving) return;
    const targetTenantId = tenant.id;
    const previousOrder = tenant.mobileNavOrder ?? null;
    const applyOrder = (order: string[] | null) => setUser(current => current ? {
      ...current,
      tenants: current.tenants.map(t => t.id === targetTenantId ? { ...t, mobileNavOrder: order } : t),
    } : current);
    applyOrder(nextOrder);
    setNavOrderSaving(true);
    setNavOrderNotice('');
    setNavOrderError('');
    try {
      const requestMobileNavOrder = (token: string) => fetch('api/me.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-HogCare-Request': '1', 'X-CSRF-Token': token },
        body: JSON.stringify({ tenantId: targetTenantId, order: nextOrder }),
      });
      let response = await requestMobileNavOrder(csrfToken);
      let data = await response.json().catch(() => ({}));
      if (response.status === 403 && data.code === 'csrf_invalid') {
        // Token durch Session-Rotation in anderem Tab veraltet: frisches
        // Token holen und einmal retryen, aber nur fuer dieselbe Person
        // und denselben Verein (sonst Rollback mit Fehlermeldung).
        const me = await fetch('api/me.php').catch(() => null);
        const fresh = me?.ok ? await me.json().catch(() => null) : null;
        if (fresh?.csrfToken && fresh.user?.id === currentUserId
          && fresh.user.tenants?.some((t: Tenant) => t.id === targetTenantId)) {
          setCsrfToken(fresh.csrfToken);
          response = await requestMobileNavOrder(fresh.csrfToken);
          data = await response.json().catch(() => ({}));
        }
      }
      if (!response.ok) throw new Error(data.error || 'Die Reihenfolge konnte nicht gespeichert werden.');
      applyOrder(Array.isArray(data.mobileNavOrder) ? data.mobileNavOrder : null);
      if (tenantIdRef.current === targetTenantId) {
        setNavOrderNotice(nextOrder === null ? 'Standardreihenfolge wiederhergestellt.' : 'Reihenfolge gespeichert.');
      }
    } catch (saveError) {
      applyOrder(previousOrder);
      if (tenantIdRef.current === targetTenantId) {
        setNavOrderError(saveError instanceof Error ? saveError.message : 'Die Reihenfolge konnte nicht gespeichert werden.');
      }
    } finally {
      setNavOrderSaving(false);
    }
  }
  function moveMobileNavItem(view: string, direction: -1 | 1) {
    const views = mobileNav.map(item => item.view as string);
    const index = views.indexOf(view);
    const target = index + direction;
    if (index < 0 || target < 0 || target >= views.length) return;
    [views[index], views[target]] = [views[target], views[index]];
    void saveMobileNavOrder(views);
  }
  // Seitenmenue eingeklappt (#183): persoenlich je Nutzer,
  // serverseitig gespeichert, optimistisch mit Rollback bei Fehler.
  // Nur Desktop/Tablet; die Bottom-Navigation bleibt unveraendert.
  const sidebarCollapsed = user.sidebarCollapsed === true;
  async function toggleSidebar() {
    if (sidebarSaving) return;
    const next = !sidebarCollapsed;
    const apply = (value: boolean) => setUser(current => current && current.id === currentUserId
      ? { ...current, sidebarCollapsed: value } : current);
    apply(next);
    setSidebarSaving(true);
    try {
      const request = (token: string) => fetch('api/me.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-HogCare-Request': '1', 'X-CSRF-Token': token },
        body: JSON.stringify({ sidebarCollapsed: next }),
      });
      let response = await request(csrfToken);
      let data = await response.json().catch(() => ({}));
      if (response.status === 403 && data.code === 'csrf_invalid') {
        const me = await fetch('api/me.php').catch(() => null);
        const fresh = me?.ok ? await me.json().catch(() => null) : null;
        if (fresh?.csrfToken && fresh.user?.id === currentUserId) {
          setCsrfToken(fresh.csrfToken);
          response = await request(fresh.csrfToken);
          data = await response.json().catch(() => ({}));
        }
      }
      if (!response.ok) throw new Error(data.error || 'Die Einstellung konnte nicht gespeichert werden.');
      apply(data.sidebarCollapsed === true);
    } catch (saveError) {
      apply(!next);
      if (userRef.current?.id === currentUserId) {
        setAuthError(saveError instanceof Error ? saveError.message : 'Die Einstellung konnte nicht gespeichert werden.');
      }
    } finally {
      setSidebarSaving(false);
    }
  }
  const buttonDisplayMode = normalizeButtonDisplayMode(user.buttonDisplayMode);
  async function saveButtonDisplayMode(nextMode: ButtonDisplayMode) {
    if (buttonModeSaving || nextMode === buttonDisplayMode) return;
    const previousMode = buttonDisplayMode;
    // Sofort wirksam (optimistisch), bei Fehler ehrlich zurueck.
    setUser(current => current && current.id === currentUserId
      ? { ...current, buttonDisplayMode: nextMode } : current);
    setButtonModeSaving(true);
    setButtonModeNotice('');
    setButtonModeError('');
    try {
      const requestMode = (token: string) => fetch('api/me.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-HogCare-Request': '1', 'X-CSRF-Token': token },
        body: JSON.stringify({ buttonDisplayMode: nextMode }),
      });
      let response = await requestMode(csrfToken);
      let data = await response.json().catch(() => ({}));
      if (response.status === 403 && data.code === 'csrf_invalid') {
        const me = await fetch('api/me.php').catch(() => null);
        const fresh = me?.ok ? await me.json().catch(() => null) : null;
        if (fresh?.csrfToken && fresh.user?.id === currentUserId) {
          setCsrfToken(fresh.csrfToken);
          response = await requestMode(fresh.csrfToken);
          data = await response.json().catch(() => ({}));
        }
      }
      if (!response.ok) throw new Error(data.error || 'Die Button-Darstellung konnte nicht gespeichert werden.');
      setUser(current => current && current.id === currentUserId
        ? { ...current, buttonDisplayMode: normalizeButtonDisplayMode(data.buttonDisplayMode) } : current);
      setButtonModeNotice('Button-Darstellung gespeichert.');
    } catch (saveError) {
      setUser(current => current && current.id === currentUserId
        ? { ...current, buttonDisplayMode: previousMode } : current);
      setButtonModeError(saveError instanceof Error ? saveError.message
        : 'Die Button-Darstellung konnte nicht gespeichert werden.');
    } finally {
      setButtonModeSaving(false);
    }
  }
  const activeTeamsOrganisationView = teamsOrganisationViews.includes(teamsOrganisationView)
    ? teamsOrganisationView : teamsOrganisationViews[0];
  function clearTeamsOrganisationHash() {
    if (parseTeamsOrganisationHash(window.location.hash)) {
      window.history.replaceState(null, '',
        window.location.pathname + window.location.search);
    }
  }
  function navigateToView(nextView: View) {
    if (nextView !== 'verwaltung'
      && guardPermissionsLeave(() => navigateToView(nextView))) return;
    if (nextView === 'teams-organisation') {
      openTeamsOrganisation(activeTeamsOrganisationView ?? 'teams');
      return;
    }
    if (viewRef.current === 'teams-organisation' && activeTeamsOrganisationView) {
      teamsOrganisationScrollRef.current[activeTeamsOrganisationView] = window.scrollY;
    }
    clearTeamsOrganisationHash();
    setView(nextView);
  }
  function openTeamsOrganisation(subView: TeamsOrganisationSubView) {
    // Nach bestaetigtem Verwerfen ist der Rueckfrage-Dialog im DOM
    // noch nicht abgebaut; er darf die freigegebene Navigation nicht
    // als fremdes FormSheet blockieren (#271).
    if (!teamsOrganisationViews.includes(subView)
      || (formSheetOpen() && !permissionsLeaveConfirmedRef.current)) return;
    if (guardPermissionsLeave(() => openTeamsOrganisation(subView))) return;
    if (viewRef.current === 'teams-organisation' && activeTeamsOrganisationView) {
      teamsOrganisationScrollRef.current[activeTeamsOrganisationView] = window.scrollY;
    }
    setTeamsOrganisationView(subView);
    setTeamsOrganisationVisited(current =>
      current.includes(subView) ? current : [...current, subView]);
    setView('teams-organisation');
    window.history.replaceState(null, '',
      window.location.pathname + window.location.search
      + teamsOrganisationHash(subView, tenant.id));
    setTeamsOrganisationReload(value => value + 1);
    const savedScroll = teamsOrganisationScrollRef.current[subView];
    window.requestAnimationFrame(() => window.scrollTo(0, savedScroll ?? 0));
  }
  const adminTabs: { key: AdminTab; label: string }[] = [
    ...((can(tenant, 'members.manage') || can(tenant, 'roles.assign'))
      ? [{ key: 'mitglieder' as AdminTab, label: 'Mitglieder' }] : []),
    ...(can(tenant, 'members.invite')
      ? [{ key: 'einladungen' as AdminTab, label: 'Einladungen' }] : []),
    ...((can(tenant, 'stations.view') || tenant.roles.includes('admin')
      || tenant.roles.includes('stationsleitung'))
      ? [{ key: 'rechte' as AdminTab, label: 'Rollen und Berechtigungen' }] : []),
    { key: 'stationen', label: 'Stationen' },
    ...((tenant.roles.includes('admin') || tenant.roles.includes('stationsleitung'))
      ? [{ key: 'listen' as AdminTab, label: 'Listen' }] : []),
    ...(can(tenant, 'branding.manage')
      ? [{ key: 'branding' as AdminTab, label: 'Branding' }] : []),
    ...(can(tenant, 'audit.view')
      ? [{ key: 'audit' as AdminTab, label: 'Audit-Log' }] : []),
    ...(can(tenant, 'export.run')
      ? [{ key: 'export' as AdminTab, label: 'Export' }] : []),
    ...(can(tenant, 'privacy.retention')
      ? [{ key: 'aufbewahrung' as AdminTab, label: 'Aufbewahrung' }] : []),
  ];
  const activeAdminTab = adminTabs.some(tab => tab.key === adminTab)
    ? adminTab : adminTabs[0]?.key;
  function openAdminTab(next: AdminTab) {
    if (next === activeAdminTab || formSheetOpen()) return;
    const run = () => {
      setAdminTab(next);
      window.history.pushState(null, '', window.location.pathname
        + window.location.search + adminTabHash(window.location.hash, next));
      window.scrollTo(0, 0);
      window.requestAnimationFrame(() =>
        document.getElementById(`verwaltung-tab-${next}`)
          ?.scrollIntoView({ block: 'nearest', inline: 'nearest' }));
    };
    if (activeAdminTab === 'rechte' && next !== 'rechte'
      && guardPermissionsLeave(run)) return;
    run();
  }
  const activeView = view === 'einstellungen' || view === 'statistik' || nav.some(item => item.view === view)
    || (view === 'fallakte' && caseTarget !== null && can(tenant, 'cases.view_assigned'))
    || (view === 'fallaufnahme' && intakeTarget !== null && intakeTarget.tenantId === tenant.id && can(tenant, 'cases.create'))
    || (view === 'faelle' && (labelTarget !== null || labelLinkDenied))
    || (view === 'labor' && (sampleLabelTarget !== null || sampleLabelLinkDenied))
    ? view : 'uebersicht';
  // In der Fallakte bleibt der Ausgangsbereich in der Navigation aktiv.
  const navView = activeView === 'fallakte' && caseTarget ? caseTarget.returnTo
    : activeView === 'fallaufnahme' && intakeTarget ? intakeTarget.returnTo : activeView;
  const station = tenant.stations.find(s => s.isActive !== false) ?? tenant.stations[0];

  return <div className={sidebarCollapsed ? 'shell sidebar-collapsed' : 'shell'}>
    <aside className="sidebar">
      <div className="brand">
        {logoFailed
          ? <span className="brand-mark" aria-hidden="true">🦔</span>
          : <img className="brand-logo" src={branding.logo} alt={`Logo ${branding.clubName}`}
              onError={() => setLogoFailed(true)} />}
        <div className="brand-text"><strong>{branding.productName}</strong><span>{tenant.name}</span></div></div>
      <nav id="hauptnavigation" aria-label="Hauptnavigation">
        {nav.map(item => <button key={item.view} type="button"
          className={navView === item.view ? 'nav-item active' : 'nav-item'}
          aria-label={item.label} title={item.label}
          aria-current={navView === item.view ? 'page' : undefined}
          onClick={() => {
            if (formSheetOpen()) return;
            const run = () => {
              setLabelTarget(null); setLabelLinkDenied(false);
              leaveCaseViaNavigation();
              navigateToView(item.view);
              window.scrollTo(0, 0);
              setSampleLabelTarget(null); setSampleLabelLinkDenied(false);
            };
            if (item.view !== 'verwaltung' && guardPermissionsLeave(run)) return;
            run();
          }}>
          <span className="nav-icon" aria-hidden="true">{item.icon}</span><span className="nav-label">{item.label}</span></button>)}
      </nav>
      <div className="sidebar-footer">
        <div className="sidebar-user">
          <strong>{user.displayName}</strong>
          <span>{tenant.roleLabels.join(', ') || 'Mitglied'}</span>
        </div>
        <button type="button" className="sidebar-toggle" disabled={sidebarSaving}
          aria-expanded={!sidebarCollapsed} aria-controls="hauptnavigation"
          aria-label={sidebarCollapsed ? 'Seitenmenü ausklappen' : 'Seitenmenü einklappen'}
          title={sidebarCollapsed ? 'Seitenmenü ausklappen' : 'Seitenmenü einklappen'}
          onClick={() => void toggleSidebar()}>
          <svg aria-hidden="true" viewBox="0 0 24 24" width="22" height="22" fill="none"
            stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
            <rect x="3" y="4" width="18" height="16" rx="3" />
            <path d="M9 4v16" />
            {sidebarCollapsed
              ? <path d="m13 9 3 3-3 3" />
              : <path d="m16 9-3 3 3 3" />}
          </svg>
        </button>
      </div>
    </aside>
    <div className="content">
      <header className="topbar">
        <div><p className="eyebrow">{station ? `${station.name} · ${station.code}` : tenant.name}</p>
          <h1>{activeView === 'fallakte' ? 'Fallakte' : activeView === 'fallaufnahme' ? 'Fall aufnehmen' : activeView === 'einstellungen' ? 'Einstellungen' : NAV.find(item => item.view === activeView)?.label}</h1></div>
        <div className="topbar-actions">
          {user.tenants.length > 1 && <label className="tenant-select">Verein
            <select value={tenant.id} onChange={e => {
              if (formSheetOpen()) { e.target.value = String(tenant.id); return; }
              const nextTenantId = Number(e.target.value);
              const run = () => {
                setLabelTarget(null); setLabelLinkDenied(false);
                leaveCaseViaNavigation();
                setSampleLabelTarget(null); setSampleLabelLinkDenied(false);
                setNavOrderNotice(''); setNavOrderError('');
                clearTeamsOrganisationLink();
                setAdminTab('mitglieder');
                setTenantId(nextTenantId); setView('uebersicht');
              };
              if (guardPermissionsLeave(run)) {
                e.target.value = String(tenant.id);
                return;
              }
              run();
            }}>
              {user.tenants.map(t => <option key={t.id} value={t.id}>{t.name}</option>)}
            </select></label>}
          <div className="user-menu" ref={userMenuRef}>
            <button type="button" className="user-button" ref={userButtonRef} aria-label={`Kontomenü für ${user.displayName} öffnen`}
              aria-haspopup="dialog" aria-expanded={userMenuOpen} aria-controls="user-menu"
              onClick={() => setUserMenuOpen(open => !open)}>
              <span aria-hidden="true">👤</span>
            </button>
            {userMenuOpen && <div id="user-menu" className="user-dropdown" role="dialog" aria-label="Benutzermenü">
              <div className="user-dropdown-head">
                <strong>{user.displayName}</strong>
                <span>{user.email}</span>
                <span>{tenant.roleLabels.join(', ') || 'Mitglied'}</span>
              </div>
              <button type="button" ref={userSettingsButtonRef} onClick={() => {
                if (formSheetOpen()) return;
                const run = () => {
                  setUserMenuOpen(false);
                  setLabelTarget(null); setLabelLinkDenied(false);
                  leaveCaseViaNavigation();
                  setSampleLabelTarget(null); setSampleLabelLinkDenied(false);
                  clearTeamsOrganisationLink();
                  setView('einstellungen');
                  window.scrollTo(0, 0);
                };
                if (guardPermissionsLeave(run)) return;
                run();
              }}>Einstellungen</button>
              <button type="button" onClick={logout} disabled={submitting}>
                {submitting ? 'Abmeldung läuft …' : 'Abmelden'}
              </button>
            </div>}
          </div>
        </div>
      </header>
      {authError && <p className="error" role="alert">{authError}</p>}
      {activeView === 'einstellungen' && <section className="card user-settings">
        <h2 ref={settingsHeadingRef} tabIndex={-1}>Meine Einstellungen</h2>
        <p>{user.displayName} · {user.email}</p>
        <p>{tenant.name} · {tenant.roleLabels.join(', ') || 'Mitglied'}</p>
        <section className="button-display-setting" aria-labelledby="button-display-title">
          <p id="button-display-title" className="mobile-nav-order-title">Button-Darstellung</p>
          <p className="mobile-nav-order-hint">Gilt für Fallakte, Fallliste, Kontakt-Dialoge und Fallaufnahme, wird sofort wirksam und für Ihr Konto gespeichert. Einzelne primäre und kritische Aktionen zeigen immer Text.</p>
          <div className="button-display-options" role="radiogroup" aria-label="Button-Darstellung">
            {([
              { value: 'icon', label: 'Nur Symbol' },
              { value: 'icon-text', label: 'Symbol und Text' },
              { value: 'text', label: 'Nur Text' },
            ] as { value: ButtonDisplayMode; label: string }[]).map(option =>
              <label key={option.value} className="check button-display-option">
                <input type="radio" name="button-display-mode" value={option.value}
                  checked={buttonDisplayMode === option.value}
                  disabled={buttonModeSaving}
                  onChange={() => void saveButtonDisplayMode(option.value)} />
                <span>{option.label}</span>
                <span className="icon-button icon-button-preview" aria-hidden="true">
                  {option.value !== 'text' && <ButtonIcon name="print" />}
                  {option.value !== 'icon' && <span className="icon-button-label">Fallakte drucken</span>}
                </span>
              </label>)}
          </div>
          {buttonModeNotice && <p role="status">{buttonModeNotice}</p>}
          {buttonModeError && <p className="error" role="alert">{buttonModeError}</p>}
        </section>
        <MobileNavOrderEditor items={mobileNav}
          hasCustomOrder={Boolean(tenant.mobileNavOrder?.length)}
          saving={navOrderSaving} notice={navOrderNotice} error={navOrderError}
          onMove={moveMobileNavItem} onReset={() => void saveMobileNavOrder(null)} />
      </section>}
      {activeView === 'uebersicht' && <>
        <section className="overview-welcome">
          <div><p className="eyebrow">Ihr Arbeitsbereich</p>
            <h2>Willkommen, {user.displayName}</h2>
            <p>Hier finden Sie Ihren Überblick für {station?.name ?? tenant.name}.</p></div>
          <div className="overview-actions">
            {can(tenant, 'cases.create') &&
              <button type="button" onClick={() => openIntake(tenant.id, 'uebersicht')}>Neuen Fall aufnehmen</button>}
            {(can(tenant, 'cases.view_assigned') || can(tenant, 'samples.view_pending')) &&
              <button type="button" onClick={() => setCaseSearchOpen(true)}>Fall öffnen</button>}
          </div>
        </section>
        <div className="cards">
          <section className="card"><h2>Station</h2>
            <p className="big">{station?.name ?? 'Keine Station'}</p>
            <p>Stationskürzel für Fallnummern: <strong>{station?.code ?? '–'}</strong></p></section>
          <section className="card"><h2>Meine Rollen</h2>
            <p className="big">{tenant.roleLabels.join(', ') || 'Mitglied'}</p>
            <p>Mehrfachrollen sind möglich, Rechte prüft das Backend.</p></section>
          <section className="card"><h2>Meine Teams</h2>
            <p className="big">{tenant.teams.length}</p>
            <p>{tenant.teams.map(t => t.name).join(', ') || 'Noch keinem Team zugeordnet.'}</p></section>
          <section className="card"><h2>Systemstatus</h2>
            <p className="big">{health ? 'Bereit' : 'Prüfe …'}</p>
            <p>{health ? `${health.app} für ${health.tenant} (${health.status})` : healthError || 'Verbindung wird geprüft.'}</p></section>
        </div>
      </>}
      {activeView === 'uebersicht'
        && can(tenant, 'places.view_summary')
        && <PlacesOverview key={`places-overview-${tenant.id}`} tenantId={tenant.id}
          buttonDisplayMode={buttonDisplayMode} onOpenPlaces={() => setView('plaetze')} />}
      {activeView === 'uebersicht' && <CaregiverHome key={tenant.id}
        tenantId={tenant.id} roles={tenant.roles} onOpenCase={openCaseQuick}
        buttonDisplayMode={buttonDisplayMode} />}
      <CaseSearch open={caseSearchOpen} tenantId={tenant.id}
        buttonDisplayMode={buttonDisplayMode}
        csrfToken={csrfToken} onCsrfToken={setCsrfToken}
        canFinder={can(tenant, 'finder.view')
          || tenant.roles.includes('innenpaeppler')
          || tenant.roles.includes('aussenpaeppler')}
        onClose={() => setCaseSearchOpen(false)}
        onOpenCase={caseId => { setCaseSearchOpen(false); openCase(tenant.id, caseId, 'uebersicht', undefined, { replaceFormSheet: true }); }}
        onOpenLab={sampleId => {
          setCaseSearchOpen(false);
          // FormSheet-Eintrag ersetzen statt toten Eintrag stehen lassen.
          window.history.replaceState(null, '', window.location.pathname + window.location.search);
          setLabFocusSampleId(sampleId);
          setView('labor');
        }} />
      {(activeView === 'tagesliste'
        || (activeView === 'fallakte' && caseTarget?.returnTo === 'tagesliste'))
        && <div hidden={activeView !== 'tagesliste'}>
          <TaskList tenantId={tenant.id} roles={tenant.roles} csrfToken={csrfToken}
            onCsrfToken={setCsrfToken}
            returnReloadCounter={taskListReturnReload}
            buttonDisplayMode={buttonDisplayMode}
            belowWeek={<AlertsOverview key={`alerts-${tenant.id}`}
              tenantId={tenant.id}
              roles={tenant.roles} csrfToken={csrfToken}
              onCsrfToken={setCsrfToken}
              buttonDisplayMode={buttonDisplayMode}
              returnReloadCounter={taskListReturnReload}
              onOpenCase={caseId => openCase(tenant.id, caseId, 'tagesliste')} />}
            onOpenSample={sampleId => {
              setLabFocusSampleId(sampleId);
              setView('labor');
            }}
            onOpenCase={(caseId, tab) => tab
              ? openCaseQuick(caseId, tab, 'open', 'tagesliste')
              : openCase(tenant.id, caseId, 'tagesliste')} />
          <FeedingOverview key={tenant.id} tenantId={tenant.id}
            returnReloadCounter={taskListReturnReload}
            onOpenCase={caseId => openCase(tenant.id, caseId, 'tagesliste')} />
        </div>}
      {(activeView === 'faelle' || activeView === 'fallakte' || activeView === 'fallaufnahme') && <>
        {!labelLinkDenied && can(tenant, 'cases.view_assigned')
          && <div hidden={activeView === 'fallaufnahme'}><CasesView key={tenant.id} tenant={tenant} roles={tenant.roles}
            csrfToken={csrfToken} onCsrfToken={setCsrfToken} buttonDisplayMode={buttonDisplayMode}
            detailCaseId={activeView === 'fallakte' ? caseTarget?.caseId ?? null : null}
            returnTo={caseTarget?.returnTo ?? 'faelle'}
            canCreate={can(tenant, 'cases.create')}
            onCreateCase={() => openIntake(tenant.id, 'faelle')}
            returnReloadCounter={caseListReturnReload}
            onOpenCase={caseId => openCase(tenant.id, caseId, 'faelle')}
            onNavigateCase={navigateCase}
            onCloseCase={closeCase}
            renderCaseTasks={caseId => <TaskList key={`case-tasks-${tenant.id}-${caseId}`}
              tenantId={tenant.id} roles={tenant.roles} csrfToken={csrfToken}
              onCsrfToken={setCsrfToken} caseId={caseId}
              buttonDisplayMode={buttonDisplayMode}
              returnReloadCounter={taskListReturnReload} />}
            renderAttachments={(caseId, closed) => <CaseAttachments
              key={`attachments-${tenant.id}-${caseId}`}
              tenantId={tenant.id} caseId={caseId} closed={closed}
              csrfToken={csrfToken} onCsrfToken={setCsrfToken}
              buttonDisplayMode={buttonDisplayMode} />}
            renderHistory={(caseId, closed, part, intakeWeight) => part === 'uebersicht'
              ? <CaseAlerts key={`alerts-${tenant.id}-${caseId}`}
                  tenantId={tenant.id} caseId={caseId} closed={closed}
                  roles={tenant.roles} csrfToken={csrfToken} onCsrfToken={setCsrfToken}
                  buttonDisplayMode={buttonDisplayMode} />
              : <>
                  {/* Pflege-Tab (#207): Plan, Gewichtskurve, Verlauf;
                      die Aktionsleiste darüber kommt aus CasesView. */}
                  <FeedingPlan key={`feeding-${tenant.id}-${caseId}`}
                    tenantId={tenant.id} caseId={caseId} closed={closed}
                    roles={tenant.roles} csrfToken={csrfToken} onCsrfToken={setCsrfToken}
                    buttonDisplayMode={buttonDisplayMode} />
                  <WeightCurveOverview key={`weights-${tenant.id}-${caseId}`}
                    tenantId={tenant.id} caseId={caseId}
                    intakeWeight={intakeWeight} />
                  <HistoryView key={`${tenant.id}-${caseId}`}
                    tenantId={tenant.id} caseId={caseId} closed={closed}
                    roles={tenant.roles} csrfToken={csrfToken} onCsrfToken={setCsrfToken}
                    buttonDisplayMode={buttonDisplayMode} />
                </>} /></div>}
        {activeView === 'faelle' && labelLinkDenied && <section className="card empty" role="alert">
          <h2>Keine Berechtigung</h2>
          <p>Sie dürfen diese Fallakte nicht öffnen.</p>
        </section>}
        {!labelLinkDenied && activeView === 'faelle' && !can(tenant, 'cases.create')
          && !can(tenant, 'cases.view_assigned')
          && <section className="card empty"><h2>Fälle</h2>
            <p>Noch keine Fälle sichtbar. Päppler sehen nur zugeordnete Fälle, Station und Leitung alle.</p></section>}
      </>}
      {can(tenant, 'cases.create') && <div hidden={activeView !== 'fallaufnahme'}>
        <IntakeForm key={tenant.id} tenant={tenant} csrfToken={csrfToken} onCsrfToken={setCsrfToken}
          buttonDisplayMode={buttonDisplayMode}
          visible={activeView === 'fallaufnahme'}
          returnTo={intakeTarget?.returnTo ?? 'faelle'} onBack={closeIntake}
          onCreated={() => setCaseListReturnReload(value => value + 1)}
          onOpenCase={openCreatedCase} />
      </div>}
      {activeView === 'labor' && sampleLabelLinkDenied
        ? <section className="card empty" role="alert">
          <h2>Keine Berechtigung</h2>
          <p>Sie dürfen diese Probe nicht öffnen.</p>
        </section>
        : activeView === 'labor' && <LabView key={tenant.id} tenantId={tenant.id} csrfToken={csrfToken}
          canManage={can(tenant, 'samples.manage')} canSubmit={can(tenant, 'samples.submit')}
          linkedSampleId={sampleLabelTarget?.tenantId === tenant.id ? sampleLabelTarget.sampleId : null}
          focusSampleId={labFocusSampleId} onFocusOpened={() => setLabFocusSampleId(null)}
          buttonDisplayMode={buttonDisplayMode}
          onTargetOpened={clearSampleLabelTarget} />}
      {activeView === 'plaetze' && <PlacesView key={tenant.id} tenant={tenant} csrfToken={csrfToken} buttonDisplayMode={buttonDisplayMode} />}
      {activeView === 'teams-organisation' && activeTeamsOrganisationView && <>
        {teamsOrganisationViews.length > 1 && <div className="teams-organisation-switch"
          role="tablist" aria-label="Teams oder Organisation anzeigen">
          {teamsOrganisationViews.map(subView => <button key={subView} type="button"
            role="tab" id={`teams-organisation-tab-${subView}`}
            aria-selected={activeTeamsOrganisationView === subView}
            aria-controls={teamsOrganisationVisited.includes(subView)
              || activeTeamsOrganisationView === subView
              ? `teams-organisation-panel-${subView}` : undefined}
            tabIndex={activeTeamsOrganisationView === subView ? 0 : -1}
            className={activeTeamsOrganisationView === subView ? 'active' : ''}
            aria-label={subView === 'teams' ? 'Teams anzeigen' : 'Organisation anzeigen'}
            title={subView === 'teams' ? 'Teams' : 'Organisation'}
            onKeyDown={event => {
              if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
              event.preventDefault();
              const index = teamsOrganisationViews.indexOf(subView);
              const next = event.key === 'Home' ? teamsOrganisationViews[0]
                : event.key === 'End' ? teamsOrganisationViews[teamsOrganisationViews.length - 1]
                : teamsOrganisationViews[(index + (event.key === 'ArrowRight' ? 1 : -1)
                    + teamsOrganisationViews.length) % teamsOrganisationViews.length];
              openTeamsOrganisation(next);
              window.requestAnimationFrame(() =>
                document.getElementById(`teams-organisation-tab-${next}`)?.focus({ preventScroll: true }));
            }}
            onClick={() => openTeamsOrganisation(subView)}>
            {buttonDisplayMode !== 'text' &&
              <span className={`teams-organisation-icon teams-organisation-icon--${subView}`} aria-hidden="true">{subView === 'teams' ? '👥' : <ButtonIcon name="hierarchy" />}</span>}
            {buttonDisplayMode !== 'icon' &&
              <span>{subView === 'teams' ? 'Teams' : 'Organisation'}</span>}
          </button>)}
        </div>}
        {/* Beide Views bleiben nach dem ersten Besuch gemountet
            (hidden), damit Suche/Filter/Scroll beim Umschalten
            erhalten bleiben (#237). */}
        {teamsOrganisationViews.includes('teams')
          && (teamsOrganisationVisited.includes('teams')
            || activeTeamsOrganisationView === 'teams') &&
          <div role={teamsOrganisationViews.length > 1 ? 'tabpanel' : undefined} id="teams-organisation-panel-teams"
            aria-labelledby={teamsOrganisationViews.length > 1 ? 'teams-organisation-tab-teams' : undefined}
            hidden={activeTeamsOrganisationView !== 'teams'}>
            <TeamsView key={tenant.id} tenantId={tenant.id} csrfToken={csrfToken}
              buttonDisplayMode={buttonDisplayMode}
              reloadCounter={activeTeamsOrganisationView === 'teams'
                ? teamsOrganisationReload : 0} />
          </div>}
        {teamsOrganisationViews.includes('organisation')
          && (teamsOrganisationVisited.includes('organisation')
            || activeTeamsOrganisationView === 'organisation') &&
          <div role={teamsOrganisationViews.length > 1 ? 'tabpanel' : undefined} id="teams-organisation-panel-organisation"
            aria-labelledby={teamsOrganisationViews.length > 1 ? 'teams-organisation-tab-organisation' : undefined}
            hidden={activeTeamsOrganisationView !== 'organisation'}>
            <OrganisationView key={tenant.id} tenantId={tenant.id}
              userId={user.id} buttonDisplayMode={buttonDisplayMode}
              reloadCounter={activeTeamsOrganisationView === 'organisation'
                ? teamsOrganisationReload : 0} />
          </div>}
      </>}
      {activeView === 'schichten' && <ShiftCalendar key={tenant.id} tenantId={tenant.id} csrfToken={csrfToken} buttonDisplayMode={buttonDisplayMode} />}
      {activeView === 'statistik' && (can(tenant, 'statistics.view')
        ? <StatisticsView key={tenant.id} tenantId={tenant.id} stations={tenant.stations} />
        : <section className="card empty" role="alert">
            <h2>Keine Berechtigung</h2>
            <p>Die Statistik ist für Ihre Rolle in diesem Verein nicht
              freigeschaltet. Ein Admin kann die Sichtbarkeit in der
              Verwaltung einstellen.</p>
          </section>)}
      {activeView === 'verwaltung' && <>
        <AdminTabHashSync tab={activeAdminTab} />
        <div className="admin-tabs" role="tablist" aria-label="Bereiche der Verwaltung">
          {adminTabs.map(tab => <button key={tab.key} type="button" role="tab"
            id={`verwaltung-tab-${tab.key}`}
            aria-selected={activeAdminTab === tab.key}
            aria-controls={`verwaltung-panel-${tab.key}`}
            tabIndex={activeAdminTab === tab.key ? 0 : -1}
            className={activeAdminTab === tab.key ? 'admin-tab active' : 'admin-tab'}
            onKeyDown={event => {
              if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
              event.preventDefault();
              const index = adminTabs.findIndex(item => item.key === tab.key);
              const next = event.key === 'Home' ? adminTabs[0]
                : event.key === 'End' ? adminTabs[adminTabs.length - 1]
                : adminTabs[(index + (event.key === 'ArrowRight' ? 1 : -1)
                    + adminTabs.length) % adminTabs.length];
              openAdminTab(next.key);
              window.requestAnimationFrame(() =>
                document.getElementById(`verwaltung-tab-${next.key}`)?.focus({ preventScroll: true }));
            }}
            onClick={() => openAdminTab(tab.key)}>{tab.label}</button>)}
        </div>
        {activeAdminTab && <div role="tabpanel" id={`verwaltung-panel-${activeAdminTab}`}
          aria-labelledby={`verwaltung-tab-${activeAdminTab}`} className="admin-tab-panel">
        {activeAdminTab === 'mitglieder' &&
            <MembersView key={tenant.id} tenantId={tenant.id} csrfToken={csrfToken}
              viewerId={user.id} isAdmin={tenant.roles.includes('admin')}
              buttonDisplayMode={buttonDisplayMode}
              onRolesChanged={() => {
                setPermissionsReload(value => value + 1);
                void refreshUser();
              }} />}
        {activeAdminTab === 'einladungen' &&
            <InvitationsPanel key={tenant.id} tenant={tenant} csrfToken={csrfToken}
              buttonDisplayMode={buttonDisplayMode} />}
        {activeAdminTab === 'rechte' &&
            <PermissionsView key={`permissions-${tenant.id}`} tenantId={tenant.id}
              reloadCounter={permissionsReload} csrfToken={csrfToken}
              viewerId={user.id} isAdmin={tenant.roles.includes('admin')}
              canOpenRoleMembers={can(tenant, 'members.manage') || can(tenant, 'roles.assign')}
              buttonDisplayMode={buttonDisplayMode}
              onChanged={() => void refreshUser()}
              onDirtyChange={dirty => { permissionsDirtyRef.current = dirty; }} />}
        {activeAdminTab === 'aufbewahrung' &&
          <RetentionView key={`retention-${tenant.id}`} tenantId={tenant.id} csrfToken={csrfToken}
            buttonDisplayMode={buttonDisplayMode} />}
        {activeAdminTab === 'audit' &&
          <AuditView key={`audit-${tenant.id}`} tenantId={tenant.id} />}
        {activeAdminTab === 'branding' &&
          <BrandingView key={`branding-${tenant.id}`} tenantId={tenant.id}
            tenantName={tenant.name} staticBranding={staticBranding} csrfToken={csrfToken}
            buttonDisplayMode={buttonDisplayMode}
            onSaved={saved => {
              setBranding(saved); setLogoFailed(false); applyBranding(saved);
              setUser(current => current ? { ...current, tenants: current.tenants.map(t =>
                t.id === tenant.id ? { ...t, name: saved.clubName, branding: saved } : t) } : current);
              void refreshUser();
            }} />}
        {activeAdminTab === 'export' &&
          <ExportView key={`export-${tenant.id}`} tenantId={tenant.id}
            stations={tenant.stations} canFinder={can(tenant, 'finder.view')}
            buttonDisplayMode={buttonDisplayMode} />}
        {activeAdminTab === 'listen' &&
          <ClinicalListsAdmin key={tenant.id} tenant={tenant} csrfToken={csrfToken}
            buttonDisplayMode={buttonDisplayMode} />}
        {activeAdminTab === 'stationen' && ((can(tenant, 'stations.admin') || can(tenant, 'stations.manage'))
          ? <StationAdmin tenant={tenant} csrfToken={csrfToken}
              canAdmin={can(tenant, 'stations.admin')}
              buttonDisplayMode={buttonDisplayMode}
              onCsrfToken={setCsrfToken} onChanged={refreshUser} />
          : <section className="card"><h2>Stationen</h2>
              {tenant.stations.length === 0
                ? <p>Noch keine Station angelegt.</p>
                : <ul className="rows">{tenant.stations.map(s => <li key={s.id}>
                    <strong>{s.name}</strong>
                    <span>Kürzel {s.code}{s.isActive === false ? ' · Deaktiviert' : ''}</span>
                  </li>)}</ul>}
              <p>Stationen umbenennen braucht die Berechtigung
                „Stationsbetrieb verwalten“. Sie sehen die Stationen hier
                nur lesend.</p>
            </section>)}
        </div>}
      </>}
    </div>
    <MobileNavigation items={mobileNav} activeView={navView} onNavigate={nextView => {
      if (formSheetOpen()) return;
      const run = () => {
        setLabelTarget(null); setLabelLinkDenied(false);
        leaveCaseViaNavigation();
        navigateToView(nextView as View);
        window.scrollTo(0, 0);
        setSampleLabelTarget(null); setSampleLabelLinkDenied(false);
      };
      if (nextView !== 'verwaltung' && guardPermissionsLeave(run)) return;
      run();
    }} />
    <FormSheet open={pendingPermissionsLeave !== null} variant="confirm"
      title="Ungespeicherte Änderungen"
      subtitle="Berechtigungsmatrix"
      dirty={false} buttonDisplayMode={buttonDisplayMode}
      onClose={() => setPendingPermissionsLeave(null)}>
      <p>Es gibt ungespeicherte Änderungen in der Berechtigungsmatrix.
        Beim Verlassen der Verwaltung gehen sie verloren.</p>
      <div className="form-sheet-actions">
        <IconButton icon="edit" mode={buttonDisplayMode} alwaysText
          label="Weiter bearbeiten"
          onClick={() => setPendingPermissionsLeave(null)} />
        <IconButton icon="trash" mode={buttonDisplayMode} alwaysText
          className="form-sheet-cancel-action" label="Entwurf verwerfen"
          onClick={() => {
            const pending = pendingPermissionsLeave;
            setPendingPermissionsLeave(null);
            if (!pending) return;
            permissionsLeaveConfirmedRef.current = true;
            // History-Marker des Rueckfrage-Dialogs vom aktuellen
            // Eintrag loesen, bevor die Navigation ihn ersetzt:
            // Sonst konsumiert das FormSheet-Cleanup den Eintrag
            // per history.back() und macht die Navigation rueck-
            // gaengig (Teams blieb in der Verwaltung, Uebersicht
            // sprang zurueck, #271). URL bleibt unveraendert.
            window.history.replaceState(null, '',
              window.location.pathname + window.location.search
              + window.location.hash);
            try {
              pending.run();
            } finally {
              // Hash-Navigation feuert hashchange asynchron; die
              // Bestaetigung muss bis dahin gelten, sonst fragt der
              // Guard erneut. Der Timeout laeuft nach dem Event.
              window.setTimeout(() => {
                permissionsLeaveConfirmedRef.current = false;
              }, 0);
            }
          }} />
      </div>
    </FormSheet>
  </div>;
}


function InvitationsPanel({ tenant, csrfToken, buttonDisplayMode }: {
  tenant: Tenant; csrfToken: string; buttonDisplayMode?: ButtonDisplayMode;
}) {
  const [invitations, setInvitations] = useState<Invitation[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [formError, setFormError] = useState('');
  const [notice, setNotice] = useState('');
  const [formOpen, setFormOpen] = useState(false);
  const [email, setEmail] = useState('');
  const [selectedRoles, setSelectedRoles] = useState<string[]>([]);
  const [teamId, setTeamId] = useState('');
  const [createdLink, setCreatedLink] = useState('');
  const [copied, setCopied] = useState(false);
  const [submitting, setSubmitting] = useState(false);
  const [confirmRevokeId, setConfirmRevokeId] = useState<number | null>(null);
  const [emailError, setEmailError] = useState('');
  const emailInputRef = useRef<HTMLInputElement>(null);
  // Keine Eskalation: Admin vergibt alle Rollen, sonst nur eigene.
  // Admin-Erkennung ueber die Rolle, nicht ueber '*': Admin+Labor
  // hat wegen der Labor-PII-Sperre kein '*' in den effektiven
  // Rechten, darf serverseitig aber weiterhin alle Rollen vergeben.
  // Das Backend prueft dieselbe Regel noch einmal serverseitig.
  const assignableRoles = tenant.roles.includes('admin')
    ? (tenant.availableRoles?.map(role => role.key) ?? Object.keys(ROLE_LABELS))
    : tenant.roles;
  const roleLabelMap = {
    ...ROLE_LABELS,
    ...Object.fromEntries((tenant.availableRoles ?? []).map(role => [role.key, role.label])),
    ...Object.fromEntries(tenant.roles.map((role, index) => [role, tenant.roleLabels[index] ?? role])),
  };
  const formDirty = email.trim() !== '' || selectedRoles.length > 0 || teamId !== '';

  async function load() {
    const response = await fetch(`api/invitations.php?tenantId=${tenant.id}`);
    const data = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(data.error || 'Einladungen konnten nicht geladen werden.');
    setInvitations(data.invitations);
  }

  useEffect(() => {
    load().catch(e => setError(e instanceof Error ? e.message : 'Einladungen konnten nicht geladen werden.'))
      .finally(() => setLoading(false));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [tenant.id]);

  async function post(body: Record<string, unknown>) {
    const response = await fetch('api/invitations.php', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json', 'X-HogCare-Request': '1',
        'X-CSRF-Token': csrfToken,
      },
      body: JSON.stringify({ tenantId: tenant.id, ...body }),
    });
    const data = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(data.error || 'Aktion fehlgeschlagen.');
    return data;
  }

  function openCreate() {
    setEmail('');
    setSelectedRoles([]);
    setTeamId('');
    setFormError('');
    setEmailError('');
    setError('');
    setNotice('');
    // createdLink bleibt stehen: Der einmalige Link darf durch das
    // Oeffnen des Formulars nicht verloren gehen.
    setFormOpen(true);
  }

  async function create(event: React.FormEvent) {
    event.preventDefault();
    if (submitting) return;
    // Deutsche Inline-Prüfung statt nativer Browser-Meldung
    // (FormSheet: Fehler im Formular, Entwurf bleibt, Fokus Feld).
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.trim())) {
      setEmailError('Bitte geben Sie eine gültige E-Mail-Adresse ein.');
      emailInputRef.current?.focus();
      return;
    }
    setEmailError('');
    if (selectedRoles.length === 0) {
      setFormError('Bitte wählen Sie mindestens eine Rolle.');
      return;
    }
    setSubmitting(true);
    setFormError('');
    setNotice('');
    let data;
    try {
      data = await post({
        action: 'create', email, roles: selectedRoles,
        teamId: teamId === '' ? null : Number(teamId),
      });
    } catch (e) {
      setFormError(e instanceof Error ? e.message : 'Einladung konnte nicht erstellt werden.');
      setSubmitting(false);
      return;
    }
    setCreatedLink(`${window.location.origin}${window.location.pathname}#invite=${encodeURIComponent(data.invitation.token)}`);
    setCopied(false);
    setEmail('');
    setSelectedRoles([]);
    setTeamId('');
    setNotice('Einladungslink erstellt.');
    setFormOpen(false);
    setSubmitting(false);
    await load().catch(e => setError(
      e instanceof Error ? e.message : 'Einladungen konnten nicht geladen werden.'));
  }

  async function revoke(id: number) {
    if (submitting) return;
    setSubmitting(true);
    setError('');
    setNotice('');
    try {
      await post({ action: 'revoke', invitationId: id });
      setConfirmRevokeId(null);
      await load();
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Widerruf fehlgeschlagen.');
    } finally {
      setSubmitting(false);
    }
  }

  async function copyLink() {
    try {
      await navigator.clipboard.writeText(createdLink);
      setCopied(true);
    } catch {
      setCopied(false);
    }
  }

  return <section className="card">
    <h2>Einladungen</h2>
    <p>Einladungslink erstellen und persönlich weitergeben. Der Link gilt 7 Tage,
      kann nur einmal verwendet werden und wird nur hier einmalig angezeigt.
      Ein neuer Link an dieselbe Adresse widerruft den alten.</p>
    <div className="place-actions">
      <IconButton icon="person-plus" label="Einladung erstellen" mode={buttonDisplayMode}
        disabled={submitting} onClick={openCreate} />
    </div>
    {notice && <p className="ok" role="status">{notice}</p>}
    {createdLink && <div className="invite-link" aria-live="polite">
      <p><strong>Link erstellt – bitte kopieren Sie ihn jetzt und geben Sie ihn weiter.</strong>{' '}
        Er wird aus Sicherheitsgründen nicht erneut angezeigt.</p>
      <input type="text" readOnly value={createdLink} aria-label="Einladungslink"
        onFocus={e => e.target.select()} />
      <button type="button" className="ghost" onClick={copyLink}>
        {copied ? 'Kopiert' : 'Link kopieren'}</button>
    </div>}
    {error && <p className="error" role="alert">{error}</p>}
    <h3>Gesendete Einladungen</h3>
    {loading ? <p>Lade Einladungen …</p>
    : invitations.length === 0 ? <p>Noch keine Einladungen erstellt.</p>
    : <ul className="rows invite-rows">{invitations.map(invitation => <li key={invitation.id}>
        <div>
          <strong>{invitation.email ?? 'Ausgeschiedenes Mitglied'}</strong>
          <span>{invitation.roleLabels.join(', ')}
            {invitation.teamName ? ` · Team ${invitation.teamName}` : ''}</span>
          <span>Erstellt {formatDate(invitation.createdAt)} ·{' '}
            {invitation.status === 'accepted' && invitation.acceptedAt
              ? `angenommen am ${formatDate(invitation.acceptedAt)}`
              : invitation.status === 'revoked' && invitation.revokedAt
                ? `widerrufen am ${formatDate(invitation.revokedAt)}`
                : invitation.status === 'expired'
                  ? `abgelaufen am ${formatDate(invitation.expiresAt)}`
                  : `gültig bis ${formatDate(invitation.expiresAt)}`}</span>
        </div>
        <span className={`badge badge-${invitation.status}`}>{STATUS_LABELS[invitation.status]}</span>
        {invitation.status === 'open' && (confirmRevokeId === invitation.id
          ? <span className="confirm-actions">
              <span>Link wirklich widerrufen?</span>
              <button type="button" className="ghost" disabled={submitting}
                onClick={() => revoke(invitation.id)}>Ja, widerrufen</button>
              <button type="button" className="ghost" disabled={submitting}
                onClick={() => setConfirmRevokeId(null)}>Abbrechen</button>
            </span>
          : <button type="button" className="ghost" disabled={submitting}
              onClick={() => setConfirmRevokeId(invitation.id)}>Widerrufen</button>)}
      </li>)}</ul>}
    {formOpen && <FormSheet open title="Einladung erstellen"
      dirty={formDirty} busy={submitting} buttonDisplayMode={buttonDisplayMode}
      onClose={() => setFormOpen(false)}>
      <form onSubmit={create} noValidate>
        {formError && <p className="error" role="alert">{formError}</p>}
        <label>E-Mail der eingeladenen Person
          <input ref={emailInputRef} type="email" required value={email} disabled={submitting}
            aria-invalid={Boolean(emailError)}
            aria-describedby={emailError ? 'invitation-email-error' : undefined}
            onChange={e => { setEmail(e.target.value); if (emailError) setEmailError(''); }} />
          {emailError && <span id="invitation-email-error" className="field-error" role="alert">{emailError}</span>}</label>
        <fieldset className="admin-role-edit">
          <legend>Rollen</legend>
          {assignableRoles.map(role => <label key={role} className="admin-role-option">
            <input type="checkbox" checked={selectedRoles.includes(role)} disabled={submitting}
              onChange={e => setSelectedRoles(current => e.target.checked
                ? [...current, role] : current.filter(r => r !== role))} />
            <span>{roleLabelMap[role] ?? role}</span></label>)}
        </fieldset>
        {tenant.inviteTeams.length > 0 && <label>Team
          <select value={teamId} disabled={submitting} onChange={e => setTeamId(e.target.value)}>
            <option value="">Kein Team</option>
            {tenant.inviteTeams.map(team =>
              <option key={team.id} value={team.id}>{team.name}</option>)}
          </select></label>}
        <div className="form-sheet-actions">
          <IconButton type="submit" icon="save" mode={buttonDisplayMode}
            disabled={submitting}
            label={submitting ? 'Erstellen läuft …' : 'Einladungslink erstellen'}
            visibleLabel={submitting ? undefined : 'Erstellen'} />
          <IconButton icon="close" className="ghost form-sheet-cancel-action"
            mode={buttonDisplayMode} label="Abbrechen" disabled={submitting}
            onClick={event => {
              event.currentTarget.closest('.form-sheet')
                ?.querySelector<HTMLButtonElement>('.form-sheet-close')?.click();
            }} />
        </div>
      </form>
    </FormSheet>}
  </section>;
}
