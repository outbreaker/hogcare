import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { createServer } from 'vite';

const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
try {
  const { default: CaseAlerts, AlertsOverview, ALERT_CATEGORIES, ALERT_DECISIONS, formatAlertTime, alertStatusLabel, sortCaseAlerts, filterCaseAlerts, canEditAlert, alertsOverviewRelevant, canMarkAlertRead } =
    await server.ssrLoadModule('/src/features/alerts/CaseAlerts.tsx');
  assert.deepEqual(ALERT_CATEGORIES.map(([value]) => value),
    ['verschlechterung', 'futterverweigerung', 'verletzt', 'rueckkehrbedarf', 'sonstige']);
  assert.deepEqual(ALERT_DECISIONS.map(([value]) => value),
    ['rueckkehr', 'tierarzt', 'weiterleitung', 'keine_aenderung']);
  assert.equal(formatAlertTime('2026-12-26T09:05:00'), '26.12.2026, 09:05');
  // #215: dokumentiert statt offen, Entscheidung nur bei Bedarf,
  // neueste Meldung oben (gleiche Zeit: später erfasst zuerst).
  assert.equal(alertStatusLabel({ status: 'dokumentiert', decisionNeeded: false }),
    'Dokumentiert · Keine Entscheidung nötig');
  assert.equal(alertStatusLabel({ status: 'offen', decisionNeeded: true }),
    'Offen · Entscheidung nötig');
  assert.equal(alertStatusLabel({ status: 'entschieden', decisionNeeded: false }),
    'Entschieden');
  assert.deepEqual(sortCaseAlerts([
    { id: 1, createdAt: '2026-12-24T09:00:00' },
    { id: 3, createdAt: '2026-12-24T09:00:00' },
    { id: 2, createdAt: '2026-12-25T09:00:00' },
  ]).map(alert => alert.id), [2, 3, 1]);

  // Filter: Zurückgezogene standardmäßig ausgeblendet, offene
  // Entscheidungen allein anzeigbar (beide zusammen: nur offene).
  const mixed = [
    { id: 1, status: 'dokumentiert', decisionNeeded: false, read: true },
    { id: 2, status: 'zurueckgezogen', decisionNeeded: false, read: false },
    { id: 3, status: 'offen', decisionNeeded: true, read: false },
    { id: 4, status: 'entschieden', decisionNeeded: false, read: false },
  ];
  assert.deepEqual(filterCaseAlerts(mixed,
    { showWithdrawn: false, onlyOpenDecisions: false }).map(a => a.id),
    [1, 3, 4]);
  assert.deepEqual(filterCaseAlerts(mixed,
    { showWithdrawn: true, onlyOpenDecisions: false }).map(a => a.id),
    [1, 2, 3, 4]);
  assert.deepEqual(filterCaseAlerts(mixed,
    { showWithdrawn: true, onlyOpenDecisions: true }).map(a => a.id), [3]);
  // Gelesen (#255): Übersicht blendet aus, Filter zeigt wieder,
  // Fallakte (ohne showRead) bleibt vollständig.
  assert.deepEqual(filterCaseAlerts(mixed,
    { showWithdrawn: false, onlyOpenDecisions: false, showRead: false })
    .map(a => a.id), [3, 4]);
  assert.deepEqual(filterCaseAlerts(mixed,
    { showWithdrawn: false, onlyOpenDecisions: false, showRead: true })
    .map(a => a.id), [1, 3, 4]);
  assert.equal(canMarkAlertRead({ status: 'dokumentiert', decisionNeeded: false }), true);
  assert.equal(canMarkAlertRead({ status: 'offen', decisionNeeded: true }), false,
    'offene Entscheidung kein Gelesen-Button');
  assert.equal(canMarkAlertRead({ status: 'entschieden', decisionNeeded: false }), false);
  assert.equal(canMarkAlertRead({ status: 'zurueckgezogen', decisionNeeded: false }), false);

  // Bearbeiten nur eigene offene/dokumentierte Meldung bei
  // aktivem Fall (#215).
  const ownAlert = { status: 'dokumentiert', caseStatus: 'aktiv', reporterMembershipId: 3 };
  assert.equal(canEditAlert(ownAlert, 3), true);
  assert.equal(canEditAlert({ ...ownAlert, status: 'offen' }, 3), true);
  assert.equal(canEditAlert(ownAlert, 2), false, 'fremde Meldung');
  assert.equal(canEditAlert(ownAlert, 2, true), true, 'Admin fremde Meldung');
  assert.equal(canEditAlert({ ...ownAlert, status: 'entschieden' }, 2, true), false);
  assert.equal(canEditAlert(ownAlert, null), false);
  assert.equal(canEditAlert({ ...ownAlert, status: 'entschieden' }, 3), false);
  assert.equal(canEditAlert({ ...ownAlert, status: 'zurueckgezogen' }, 3), false);
  assert.equal(canEditAlert({ ...ownAlert, caseStatus: 'abgeschlossen' }, 3), false);

  const base = { tenantId: 1, csrfToken: 'test', onCsrfToken: () => {} };
  const detail = renderToStaticMarkup(React.createElement(CaseAlerts, {
    ...base, caseId: 2, closed: false, roles: ['innenpaeppler'],
  }));
  assert.match(detail, /Auffälligkeitsmeldungen/);
  const closed = renderToStaticMarkup(React.createElement(CaseAlerts, {
    ...base, caseId: 2, closed: true, roles: ['stationspersonal'],
  }));
  assert.match(closed, /abgeschlossen/);
  // #163: Liste nur bei offenen oder heute neuen Meldungen;
  // ohne geladene relevante Meldung kein leerer Kasten oben.
  assert.deepEqual(alertsOverviewRelevant([
    { id: 1, status: 'offen', createdAt: '2026-12-20T09:00:00' },
    { id: 2, status: 'entschieden', createdAt: '2026-12-31T09:00:00' },
    { id: 3, status: 'entschieden', createdAt: '2026-12-20T09:00:00' },
    { id: 4, status: 'dokumentiert', createdAt: '2026-12-31T10:00:00' },
    { id: 5, status: 'zurueckgezogen', createdAt: '2026-12-20T09:00:00' },
    // UTC-Zeitpunkt spaet abends: Berlin-Tag entscheidet (#239).
    { id: 6, status: 'entschieden', createdAt: '2026-12-30T23:30:00Z' },
    { id: 7, status: 'entschieden', createdAt: '2026-12-31T23:30:00Z' },
  ], '2026-12-31').map(a => a.id), [1, 2, 4, 6]);
  const overview = renderToStaticMarkup(React.createElement(AlertsOverview, {
    ...base, roles: ['stationspersonal'], onOpenCase: () => {},
  }));
  assert.match(overview, /Meldungen werden geladen/,
    'Erstes Laden zeigt Ladehinweis statt leerem Block');
  const own = renderToStaticMarkup(React.createElement(AlertsOverview, {
    ...base, roles: ['innenpaeppler'], onOpenCase: () => {},
  }));
  assert.match(own, /Meldungen werden geladen/,
    'Erstes Laden zeigt Ladehinweis auch fuer Melder');
  const lab = renderToStaticMarkup(React.createElement(AlertsOverview, {
    ...base, roles: ['labor'], onOpenCase: () => {},
  }));
  assert.equal(lab, '', 'Labor sieht keine Meldungsliste');

  const component = readFileSync('src/features/alerts/CaseAlerts.tsx', 'utf8');
  const app = readFileSync('src/App.tsx', 'utf8');
  assert.match(app, /<CaseAlerts/);
  assert.match(app, /<AlertsOverview/);
  // #185: Melden/Entscheiden im FormSheet-Overlay, Fehler im
  // Formular (inForm), Zurueckziehen bleibt Button-Aktion.
  assert.match(component, /import FormSheet from '..\/..\/FormSheet'/);
  assert.match(component, /<FormSheet open title=\{`Entscheidung zu \$\{alert\.caseNumber\}`\}/);
  assert.match(component, /<FormSheet open title="Auffälligkeit melden"/);
  // #176 Scheibe 3: Button-Darstellung + leicht rotes Abbrechen
  // in allen drei Sheets (melden/bearbeiten/entscheiden).
  assert.equal((component.match(/form-sheet-cancel-action/g) ?? []).length, 3);
  assert.match(component, /busy=\{state\.saving \|\| uploadingImages\}\s*buttonDisplayMode=\{props\.buttonDisplayMode\}/);
  assert.match(component, /busy=\{saving \|\| imagesBusy\} buttonDisplayMode=\{buttonDisplayMode\}/);
  assert.match(component, /busy=\{saving\} buttonDisplayMode=\{buttonDisplayMode\} onClose=\{onCancel\}/);
  assert.match(component, /dirty=\{category !== 'verschlechterung' \|\| note !== ''\s*\|\| decisionRequested \|\| images\.length > 0\}/);
  // #215: Anfrage-Checkbox Standard aus, Verschlechterung erzwungen,
  // Entscheiden nur bei decisionNeeded, Zurückziehen auch dokumentiert.
  assert.match(component, /Entscheidung der Station anfordern/);
  assert.match(component, /bei Verschlechterung immer erforderlich/);
  assert.match(component, /checked=\{decisionNeeded\}/);
  assert.match(component, /disabled=\{state\.saving \|\| createdAlertId !== null \|\| category === 'verschlechterung'\}/);
  assert.match(component, /decisionRequested: decisionNeeded/);
  assert.match(component, /canDecide && alert\.decisionNeeded/);
  assert.match(component, /alert\.status === 'dokumentiert'\)/);
  assert.match(component, /sortCaseAlerts\(state\.alerts\)/);
  // Melden-Button oben im Abschnitt (Kopfzeile), nicht unter der
  // Liste; Schnellaktion im Kartenkopf öffnet per Event nur für
  // diesen Fall/Verein und setzt keinen offenen Entwurf zurück.
  assert.equal((component.match(/label="Auffälligkeit melden"/g) ?? []).length, 1);
  assert.ok(component.indexOf('label="Auffälligkeit melden"')
    < component.indexOf('<AlertList'), 'Button über der Meldungsliste');
  assert.match(component, /className="alerts-head"/);
  assert.match(component, /id="fall-auffaelligkeiten"/);
  assert.match(component, /ALERT_REPORT_OPEN_EVENT = 'hogcare:case-alert-report-open'|from '..\/cases\/case-navigation\.js'/);
  assert.match(component, /target\?\.tenantId !== props\.tenantId \|\| target\?\.caseId !== props\.caseId/);
  assert.match(component, /if \(props\.closed \|\| showForm \|\| state\.saving\) return;/);
  assert.match(component, /if \(state\.loading\) \{ pendingOpenRef\.current = true; return; \}/);
  assert.match(component, /if \(!state\.canReport\) return;/);
  assert.match(component, /onClick=\{openReport\}/);
  assert.match(component, /Keine Entscheidung nötig/);
  const alertsCss = readFileSync('src/features/alerts/alerts.css', 'utf8');
  // Checkbox-Zeile muss gegen .form-sheet-body label{display:grid}
  // gewinnen (Spezifität), sonst steht die Checkbox allein (#210).
  assert.match(alertsCss, /\.alerts-form label\.alerts-decision-request\{display:flex/);
  // Kartenregeln muessen .alerts-list li (0,1,1) schlagen.
  assert.match(alertsCss, /\.alerts-list li\.alerts-item\{/);
  assert.match(alertsCss, /\.alerts-list li\.alerts-item--decision\{/);
  // Status-Badge je Zustand + zurückgezogen gedämpft/durchgestrichen,
  // dokumentiert grün abgehoben; Filter-Checkboxen mit Zählern.
  assert.match(component, /alerts-status alerts-status--\$\{alert\.status\}/);
  assert.match(component, /Nur offene Entscheidungen \(\{openDecisionCount\}\)/);
  assert.match(component, /Zurückgezogene anzeigen \(\{withdrawnCount\}\)/);
  assert.match(component, /Gelesene anzeigen \(\{readCount\}\)/);
  assert.match(component, /visibleLabel="Gelesen markieren" alwaysText/);
  assert.match(component, /visibleLabel="Ungelesen markieren" alwaysText/);
  assert.match(component, /action: 'markRead', alertId: alert\.id, expectedVersion: alert\.version/);
  assert.match(component, /action: 'markUnread', alertId: alert\.id/);
  assert.match(component, /enableRead && canMarkAlertRead\(alert\) && !alert\.read/);
  assert.match(component, /ownOnly=\{!staff\} enableRead/);
  assert.match(component, /visibleLabel="Für alle gelesen" alwaysText/);
  assert.match(component, /action: 'markReadForAll', alertId: alert\.id, expectedVersion: alert\.version/);
  assert.match(component, /canMarkReadForAll && canMarkAlertRead\(alert\) && !alert\.readForAll/);
  assert.match(component, /canMarkReadForAll=\{state\.canMarkReadForAll\}/);
  assert.match(component, /const unreadRelevant = filterCaseAlerts\(relevant,/);
  assert.match(alertsCss, /\.alerts-status--read\{/);
  assert.match(component, /const \[showWithdrawn, setShowWithdrawn\] = useState\(false\);/);
  assert.match(component, /Keine Meldungen für diese Auswahl\./);
  for (const status of ['dokumentiert', 'offen', 'entschieden', 'zurueckgezogen']) {
    assert.match(alertsCss, new RegExp(`\\.alerts-status--${status}\\{`));
  }
  assert.match(alertsCss, /\.alerts-list li\.alerts-item--zurueckgezogen\{border-style:dashed/);
  assert.match(alertsCss, /\.alerts-item--zurueckgezogen strong\{text-decoration:line-through\}/);
  assert.match(alertsCss, /\.alerts-filters label\.alerts-filter\{display:flex/);
  assert.match(alertsCss, /\.alerts-head\{display:flex[^}]*justify-content:space-between/);
  assert.match(alertsCss, /@media print\{[^}]*\.alerts-head button[^}]*\{display:none\}/);
  assert.match(component, /post\(payload, true\)/);
  assert.match(component, /X-CSRF-Token/);
  assert.doesNotMatch(component, /confirm\(/);
  assert.doesNotMatch(component, /finder/i);
  assert.match(component, /canWithdraw/);
  // Abgeschlossener Fall: nur offene Altmeldung zurueckziehbar,
  // dokumentierte nicht (Server 409).
  assert.match(component, /alert\.caseStatus === 'aktiv'/);
  assert.match(component, /alert\.caseStatus !== 'aktiv' && alert\.status === 'offen'/);
  assert.match(component, /emptyText=\{state\.canDecide \? 'Keine Meldungen\.'/);
  // Doku muss das tatsächliche Zurückziehen/Rollenverhalten
  // beschreiben (offene Altmeldung nach Abschluss bereinigbar).
  const docs = readFileSync('docs/funktionen.md', 'utf8');
  assert.match(docs, /nach Fallabschluss nur noch offene\s+Altmeldungen, dokumentierte nicht mehr/);
  assert.doesNotMatch(docs, /Zurückziehen ist\s+nach Fallabschluss nicht mehr möglich/);
  assert.match(docs, /Admin\/Stationsleitung\/Stationspersonal\s+sowie zugewiesene Innen-\/Außenpäppler melden/);
  assert.match(docs, /reine Tierarzt-\/Labor-Rollen keine;\s+Zusatzrollen wirken über ihre Sicht/);
  assert.match(component, /reporterMembershipId === viewerMembershipId/);
  assert.match(component, /phaseOptions\.length > 1[\s\S]*?required/);
  // 409 in der Übersicht: Reload lässt die Liste gemountet (kein
  // Ladezustand-Unmount) und das Entscheidungs-Sheet hängt am
  // Snapshot statt am Listeneintrag, damit Entwurf/Fehler auch
  // sichtbar bleiben, wenn die Meldung aus der Liste verschwindet.
  assert.match(component, /if \(loadedKeyRef\.current !== loadKey\) setLoading\(true\);/);
  assert.match(component, /const \[decidingAlert, setDecidingAlert\] = useState<CaseAlert \| null>\(null\);/);
  assert.match(component, /alert=\{currentDeciding \?\? decidingAlert\} stale=\{decidingStale\} staleReason=\{decidingStaleReason\}/);
  assert.match(component, /currentDeciding\.status !== 'offen'/);
  assert.match(component, /disabled=\{saving \|\| stale\} label=\"Entscheidung speichern\"/);
  assert.doesNotMatch(component, /if \(alerts\.length === 0\) \{\s*\n\s*return/);
  assert.match(component, /onCancel=\{\(\) => \{ setDecidingAlert\(null\); setFormError\(''\); \}\}/);
  // Bearbeiten (#215): FormSheet mit vorbelegten Werten, Aktion
  // edit mit expectedVersion, „Bearbeitet“-Badge plus wer/wann,
  // Button nur bei canEdit + eigener bearbeitbarer Meldung.
  assert.match(component, /<FormSheet open title=\{`Meldung zu \$\{alert\.caseNumber\} bearbeiten`\}/);
  assert.match(component, /action: 'edit', alertId: alert\.id/);
  assert.match(component, /expectedVersion: alert\.version/);
  assert.match(component, /alerts-status--edited/);
  assert.match(component, />Bearbeitet<\/span>/);
  assert.match(component, /Bearbeitet\{alert\.editedByName/);
  assert.match(component, /canEdit && canEditAlert\(alert, viewerMembershipId, viewerIsAdmin\)/);
  assert.match(component, /viewerIsAdmin=\{props\.roles\.includes\('admin'\)\}/);
  assert.match(component, /export function CaseAlertHints/);
  assert.match(component, /icon="edit" label=\{`Meldung zu \$\{alert\.caseNumber\} bearbeiten`\}/);
  assert.match(component, /disabled=\{saving \|\| stale \|\| imagesBusy\} label=\"Änderungen speichern\"/);
  // Stale-Entwurf komplett read-only, auch die Entscheidungs-Checkbox.
  assert.match(component, /disabled=\{saving \|\| stale \|\| category === 'verschlechterung'\}/);
  // Abbrechen bleibt bei stale bedienbar (nur saving sperrt), sonst
  // waere das gesperrte Formular nicht schliessbar (Copilot #251).
  assert.doesNotMatch(component, /label="Abbrechen" disabled=\{saving \|\| stale\}/);
  assert.equal((component.match(/label="Abbrechen" disabled=\{saving\}/g) ?? []).length, 1);
  // Bearbeiten: Abbrechen sperrt zusaetzlich waehrend laufender
  // Bildoperationen, bleibt bei stale aber bedienbar.
  assert.match(component, /label="Abbrechen" disabled=\{saving \|\| imagesBusy\}/);
  // 409-Reload-Fehlschlag sperrt fail-closed statt editierbar zu lassen.
  assert.match(component, /async function load\(\): Promise<CaseAlert\[\] \| null>/);
  // Konflikte pro Meldung/Formular: zweiter 409 ueberschreibt den
  // ersten nicht. Die Sperre loest nur ein erfolgreiches Neuladen,
  // nie Schliessen/Wiedereroeffnen aus dem veralteten Stand
  // (Copilot #251); Wiedereroeffnen laedt erst frisch und oeffnet
  // mit dem aktuellen Stand, sonst gesperrt.
  assert.match(component, /useState<ReadonlySet<string>>\(new Set\(\)\)/);
  assert.match(component, /const key = `\$\{payload\.action\}:\$\{payload\.alertId\}`;/);
  assert.match(component, /setUnresolvedConflicts\(prev => new Set\(prev\)\.add\(key\)\)/);
  assert.match(component, /unresolvedConflicts\.has\(`decide:\$\{decidingAlert\.id\}`\) \? 'reload-failed'/);
  assert.match(component, /unresolvedConflicts\.has\(`edit:\$\{editingAlert\.id\}`\) \? 'reload-failed'/);
  assert.doesNotMatch(component, /clearConflict\(`(?:edit|decide):/);
  assert.match(component, /setUnresolvedConflicts\(new Set\(\)\);/);
  assert.match(component, /async function openEdit\(alert: CaseAlert\)/);
  assert.match(component, /async function openDecide\(alert: CaseAlert\)/);
  assert.match(component, /const fresh = await reloadAlerts\(\);/);
  assert.match(component, /setEditingAlert\(current \?\? alert\);/);
  assert.match(component, /setDecidingAlert\(current \?\? alert\);/);
  assert.match(component, /onClick=\{\(\) => void openEdit\(alert\)\}/);
  assert.match(component, /onClick=\{\(\) => void openDecide\(alert\)\}/);
  assert.doesNotMatch(component, /setReloadFailed|unresolvedConflictId/);
  // Versionskonflikt != nicht mehr offen: differenzierte Meldung.
  assert.match(component, /currentDeciding\.version !== decidingAlert\.version \? 'changed'/);
  assert.match(component, /staleReason === 'changed'[\s\S]*?wurde inzwischen geändert/);
  assert.match(alertsCss, /\.alerts-status--edited\{/);
  assert.match(docs, /als „Bearbeitet“ gekennzeichnet/);
  // #163: einklappbar mit Zaehler, relevante Meldungen statt aller.
  assert.match(component, /const \[collapsed, setCollapsed\] = useState\(false\);/);
  assert.match(component, /alertsOverviewRelevant\(state\.alerts, berlinTodayInput\(\)\)/);
  assert.match(component, /if \(!state\.error && relevant\.length === 0\) \{[\s\S]*?state\.loading[\s\S]*?Meldungen werden geladen/);
  assert.match(component, /aria-expanded=\{!collapsed\}/);
  // Toggle immer nur Pfeil ohne Wort, unabhaengig von der
  // persoenlichen Button-Darstellung (#163).
  assert.match(component, /className="ghost alerts-toggle" mode="icon"/);
  assert.doesNotMatch(component, /visibleLabel=\{collapsed \? 'Aufklappen' : 'Einklappen'\}/);
  assert.match(component, /<div hidden=\{collapsed\}><AlertList alerts=\{relevant\}/);
  // Eingeklappt gelb hinterlegt, damit offene Meldungen sichtbar
  // bleiben; aufgeklappt ohne Hervorhebung.
  assert.match(component, /collapsed\s*\n?\s*\? 'alerts-view alerts-view--collapsed' : 'alerts-view'/);
  assert.match(alertsCss, /\.alerts-view--collapsed\{background:#fff3d6;border:1px solid #c79a2e/);
} finally {
  await server.close();
}
console.log('case alerts ui tests ok');
