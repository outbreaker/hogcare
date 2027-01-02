import assert from 'node:assert/strict';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { createServer } from 'vite';

const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
try {
  const { MembersList, MemberCard, MemberSearch, filterMembers } = await server.ssrLoadModule('/src/features/admin/MembersView.tsx');
  const member = (overrides = {}) => ({
    id: 2, userId: 2, displayName: 'Testperson', email: 'test@example.invalid',
    isActive: true, isOffboarded: false, canReactivate: true, roles: ['stationspersonal'],
    teams: [{ id: 1, name: 'Team Nord', teamRole: 'leader' }],
    cases: [{ id: 1, caseNumber: '2026-TEST-1' }],
    places: [{ id: 1, name: 'Außenplatz Test' }],
    shifts: [{ id: 1, slotId: 1, date: '2026-12-31', label: 'Frühdienst' }],
    ...overrides,
  });
  const render = (members, props = {}) => renderToStaticMarkup(React.createElement(MembersList, {
    members, viewerId: 1, isAdmin: true, onAction: () => {}, ...props,
  }));
  const renderCard = (m, props = {}) => renderToStaticMarkup(React.createElement(MemberCard, {
    member: m, viewerId: 1, isAdmin: true, activeAdmins: 1, onAction: () => {}, defaultExpanded: true, ...props,
  }));
  const closed = render([member()]);
  assert.match(closed, /Testperson/);
  assert.match(closed, /Rollen: Stationspersonal/);
  assert.match(closed, />Aktiv</);
  assert.match(closed, /Team: Team Nord/);
  assert.match(closed, /aria-expanded="false"/);
  assert.match(closed, /aria-controls="admin-member-details-2"/);
  assert.match(closed, />Details anzeigen/);
  // Details-Element wird immer gerendert, damit aria-controls nie ins Leere zeigt;
  // eingeklappt ist es per hidden ausgeblendet (nicht sichtbar/fokussierbar).
  assert.match(closed, /<div id="admin-member-details-2" class="admin-member-details" hidden="">/);
  assert.match(closed, /Übergabe prüfen/);
  const active = renderCard(member());
  assert.match(active, /aria-expanded="true"/);
  assert.match(active, /<div id="admin-member-details-2" class="admin-member-details">/);
  assert.doesNotMatch(active, /admin-member-details" hidden/);
  assert.match(active, />Details ausblenden/);
  assert.match(active, /Übergabe prüfen/);
  assert.match(active, />Aktiv</);
  assert.match(active, />Deaktivieren<\/button>/);
  assert.match(active, />Offboarding durchführen<\/button>/);
  assert.doesNotMatch(active, />Reaktivieren<\/button>/);
  for (const text of ['2026-TEST-1', 'Außenplatz Test', '31.12.2026', 'Frühdienst', 'Team Nord', 'Teamleitung']) {
    assert.ok(active.includes(text), text);
  }
  const inactive = renderCard(member({ isActive: false }));
  assert.match(inactive, />Deaktiviert</);
  assert.match(inactive, />Reaktivieren<\/button>/);
  assert.match(inactive, />Offboarding durchführen<\/button>/);
  assert.match(inactive, /Teamfunktionen sind derzeit inaktiv/);
  const offboarded = renderCard(member({ userId: null, isActive: false, isOffboarded: true, email: null, roles: [] }));
  assert.match(offboarded, />Ausgeschieden</);
  assert.doesNotMatch(offboarded, />Deaktivieren<\/button>|>Reaktivieren<\/button>|>Offboarding durchführen<\/button>/);
  assert.match(offboarded, /2026-TEST-1/);
  assert.match(offboarded, /Team Nord/);
  assert.match(offboarded, /Teamfunktionen sind beendet/);
  assert.match(render([]), /Keine Mitglieder vorhanden/);
  // Live-Suche Mitglieder-Tab: Name/E-Mail/Team/Rolle (Label + Key),
  // Gross-/Kleinschreibung egal, leer = alle, ohne Treffer = leer.
  const searchable = [
    member({ id: 2, displayName: 'Anna Beispiel', email: 'anna@example.invalid',
      roles: ['labor'], teams: [{ id: 1, name: 'Team Nord', teamRole: 'member' }] }),
    member({ id: 3, displayName: 'Bert Beispiel', email: 'bert@example.invalid',
      roles: ['eigene-rolle'], teams: [{ id: 2, name: 'Team Süd', teamRole: 'member' }] }),
  ];
  const labels = { labor: 'Labor', 'eigene-rolle': 'Nachtwache' };
  assert.deepEqual(filterMembers(searchable, '', labels).map(m => m.id), [2, 3]);
  assert.deepEqual(filterMembers(searchable, 'ANNA', labels).map(m => m.id), [2]);
  assert.deepEqual(filterMembers(searchable, 'bert@example', labels).map(m => m.id), [3]);
  assert.deepEqual(filterMembers(searchable, 'team süd', labels).map(m => m.id), [3]);
  assert.deepEqual(filterMembers(searchable, 'Labor', labels).map(m => m.id), [2]);
  assert.deepEqual(filterMembers(searchable, 'nachtwache', labels).map(m => m.id), [3]);
  assert.deepEqual(filterMembers(searchable, 'gibtsnicht', labels), []);
  const search = renderToStaticMarkup(React.createElement(MemberSearch, {
    label: 'Mitglied suchen', placeholder: 'Name, E-Mail, Team oder Rolle',
    value: 'anna', onChange: () => {},
  }));
  assert.match(search, /Mitglied suchen/);
  assert.match(search, /type="search"/);
  assert.match(search, /aria-label="Suche zurücksetzen"/);
  const emptySearch = renderToStaticMarkup(React.createElement(MemberSearch, {
    label: 'Mitglied suchen', placeholder: 'Name', value: '', onChange: () => {},
  }));
  assert.doesNotMatch(emptySearch, /Suche zurücksetzen/);
  const self = renderCard(member({ userId: 1 }));
  assert.match(self, /eigene Mitgliedschaft/);
  assert.match(self, /disabled="">Deaktivieren/);
  assert.match(self, /disabled="">Offboarding durchführen/);
  const lastAdmin = renderCard(member({ roles: ['admin'] }));
  assert.match(lastAdmin, /letzte aktive Admin/);
  assert.match(lastAdmin, /disabled="">Offboarding durchführen/);
  const manager = renderCard(member({ roles: ['admin'], isActive: false }), { isAdmin: false });
  assert.match(manager, /Nur Admins/);
  assert.doesNotMatch(manager, />Reaktivieren<\/button>/);
  const unavailable = renderCard(member({ isActive: false, canReactivate: false }));
  assert.match(unavailable, /Reaktivierung ist derzeit nicht möglich/);
  assert.doesNotMatch(unavailable, />Reaktivieren<\/button>/);
  assert.doesNotMatch(renderCard(member({ roles: ['admin'] }), { activeAdmins: 2 }), /letzte aktive Admin/);
  const css = await (await import('node:fs/promises')).readFile('src/features/admin/admin.css', 'utf8');
  assert.match(css, /\.admin-member-search\{display:flex;[^}]*max-width:100%;box-sizing:border-box\}/);
  assert.match(css, /\.admin-member-search input\[type=search\]\{min-height:44px;min-width:0/);
  assert.match(css, /\.admin-member-toggle\{min-height:44px/);
  assert.match(css, /\.admin-member-toggle:focus-visible\{outline:3px/);
  assert.match(css, /\.admin-member-details\[hidden\]\{display:none\}/);
  assert.match(css, /@media\(max-width:640px\)\{\.admin-member-toggle\{width:100%\}\}/);
  // Rollen-FormSheet mobil: Checkbox+Label eine Zeile, kein Ueberlauf
  // (Spezifitaet gegen .form-sheet-body label/input).
  assert.match(css, /\.form-sheet-body \.admin-role-option\{display:flex/);
  assert.match(css, /\.form-sheet-body \.admin-role-option input\{width:22px;height:22px;min-height:0/);
  assert.match(css, /\.admin-role-edit\{[^}]*max-width:100%;box-sizing:border-box\}/);
  // Mobil (echtes Geraet, PR #268): Fieldset darf den Dialog nicht
  // ueber die Viewportbreite ziehen (UA min-inline-size:min-content),
  // Warntext bricht um statt rechts abgeschnitten zu werden.
  assert.match(css, /\.admin-role-edit\{[^}]*min-inline-size:0/);
  assert.match(css, /\.admin-role-warning\{[^}]*max-width:100%;box-sizing:border-box;overflow-wrap:anywhere\}/);
  const membersView = await (await import('node:fs/promises')).readFile('src/features/admin/MembersView.tsx', 'utf8');
  assert.match(membersView, /<legend>Rollen<\/legend>/);
  assert.doesNotMatch(membersView, /Mehrfachauswahl/);
  assert.match(membersView, /visibleLabel=\{saving \? undefined : 'Speichern'\}/);
  assert.match(membersView, /eigene Plätze \(\{\(member\.places \?\? \[\]\)\.length\}\)/);
  assert.match(membersView, /onRolesChanged\?\.\(\);/);
  const editable = renderCard(member({ canEditRoles: true }), { onEditRoles: () => {}, buttonDisplayMode: 'icon-text' });
  assert.match(editable, /Rollen bearbeiten/);
  // Nur-Symbol-Modus (persoenliche Einstellung): kein sichtbarer Text,
  // aber aria-label und Tooltip tragen die volle Bezeichnung.
  const iconOnly = renderCard(member({ canEditRoles: true }), { onEditRoles: () => {}, buttonDisplayMode: 'icon' });
  assert.match(iconOnly, /aria-label="Rollen bearbeiten" title="Rollen bearbeiten"/);
  assert.doesNotMatch(iconOnly, /icon-button-label">Rollen bearbeiten/);
  // Eigene Karte: Hinweis verweist auf den Button darunter, nicht "oben";
  // ohne Bearbeitungsrecht kein Verweis auf einen fehlenden Button.
  const selfEditable = renderCard(member({ userId: 1, canEditRoles: true }), { onEditRoles: () => {} });
  assert.match(selfEditable, /Rollen können über „Rollen bearbeiten“ geändert werden/);
  assert.doesNotMatch(selfEditable, /Rollen sind oben bearbeitbar/);
  assert.doesNotMatch(self, /Rollen können über/);
  const notEditable = renderCard(member({ canEditRoles: false }), { onEditRoles: () => {} });
  assert.doesNotMatch(notEditable, /Rollen bearbeiten/);
  console.log('members UI tests ok');
} finally {
  await server.close();
}
