import assert from 'node:assert';
import { readFileSync } from 'node:fs';
const app=readFileSync('src/App.tsx','utf8');
assert.match(readFileSync('src/branding.ts','utf8'),/Demo e\.V\./);
assert.match(app,/Kontomenü für/);
assert.match(app,/aria-haspopup="dialog"/);
assert.match(app,/aria-expanded=\{userMenuOpen\}/);
assert.match(app,/role="dialog" aria-label="Benutzermenü"/);
assert.doesNotMatch(app,/role="menu(item)?"/);
assert.match(app,/aria-controls="user-menu"/);
// User-Icon ohne Chevron („v“) daneben.
assert.match(app,/<span aria-hidden="true">👤<\/span>/);
assert.doesNotMatch(app,/👤⌄/);
assert.match(app,/onClick=\{logout\}/);
// Sortieren nicht im Dropdown, sondern auf eigener Einstellungsseite (#121).
assert.match(app,/setView\('einstellungen'\)/);
assert.match(app,/>Einstellungen<\/button>/);
assert.match(app,/activeView === 'einstellungen' && <section className="card user-settings">/);
assert.doesNotMatch(app,/user-dropdown[\s\S]{0,600}<MobileNavOrderEditor/);
// Dialog-Fokus: beim Oeffnen in den Dialog, Escape zurueck zum Ausloeser.
assert.match(app,/userSettingsButtonRef\.current\?\.focus\(\)/);
assert.match(app,/ref=\{userSettingsButtonRef\}/);
// Fokus nach Auswahl von „Einstellungen“ auf die Seitenueberschrift bewegen.
assert.match(app,/settingsHeadingRef\.current\?\.focus\(\)/);
assert.match(app,/<h2 ref=\{settingsHeadingRef\} tabIndex=\{-1\}>Meine Einstellungen<\/h2>/);
// Logout idempotent: 401 = Sitzung bereits weg, kein UI-Fehler bis Reload.
assert.match(app,/response\.ok \|\| response\.status === 401/);
// Veraltetes CSRF-Token: frisches Token per me.php holen und einmal retryen.
assert.match(app,/data\.code === 'csrf_invalid'/);
assert.match(app,/requestLogout\(fresh\.csrfToken\)/);
// Auch der neue Schreibpfad Menue-Reihenfolge refresht veraltetes CSRF,
// aber nur fuer dieselbe Person und denselben Verein.
assert.match(app,/requestMobileNavOrder\(fresh\.csrfToken\)/);
assert.match(app,/fresh\.user\?\.id === currentUserId/);
const styles=readFileSync('src/styles.css','utf8');
assert.match(styles,/\.user-dropdown\{/);
assert.match(styles,/width:min\(280px,calc\(100vw - 32px\)\)/);
// Bottom-Nav: vier Bereiche plus „Mehr“, lesbare Labels, Touch-Ziele >= 44px.
assert.match(styles,/\.bottom-nav\{display:grid;grid-template-columns:repeat\(4,minmax\(0,1fr\)\)/);
assert.match(styles,/\.bottom-nav\.has-more\{grid-template-columns:repeat\(5,minmax\(0,1fr\)\)/);
assert.match(styles,/\.bottom-nav button\{min-width:min\(44px,100%\);min-height:56px;/);
// Verwaltung darf die Layout-Breite nicht aufziehen (Matrix/Listen),
// sonst rutschen Labor/Mehr aus der fixierten Bottom-Nav.
assert.match(styles,/html,body,#root,\.shell,\.content\{max-width:100dvw;overflow-x:clip\}/);
assert.match(styles,/\.content>\*\{min-width:0;max-width:100%\}/);
assert.match(styles,/\.bottom-nav\{[^}]*width:100dvw;max-width:100dvw;box-sizing:border-box/);
assert.match(styles,/padding:18px 16px calc\(164px \+ env\(safe-area-inset-bottom\)\)/);
// Neue UI-Farben aus Branding-Variablen ableiten, nicht hart codieren (Fork-Farben).
assert.match(styles,/outline:3px solid color-mix\(in srgb,var\(--lime\) 68%,black\)/);
assert.doesNotMatch(styles,/#48694b|#6a910f|#e4f2c8|#edf4e5/);
assert.match(styles,/\.bottom-nav button:focus-visible\{outline:3px solid #fff;outline-offset:2px\}/);
assert.match(app,/can\(tenant, 'cases\.create'\) &&\s*<button type="button" onClick=\{\(\) => openIntake\(tenant\.id, 'uebersicht'\)\}>Neuen Fall aufnehmen<\/button>/);
assert.match(app,/<fieldset className="intake-group intake-section-igel"><legend><span className="intake-step-badge" aria-hidden="true">1<\/span><span className="sr-only">Schritt 1: <\/span>Igel<\/legend>/);
assert.match(app,/<fieldset className="intake-group intake-section-fund"><legend><span className="intake-step-badge" aria-hidden="true">2<\/span><span className="sr-only">Schritt 2: <\/span>Fundort und Finder<\/legend>/);
// Legend sitzt als Kartenkopf absolut in der Karte, die Felder
// beginnen darunter (padding-top), sonst verschiebt sie Felder.
assert.match(styles,/\.intake-group legend\{position:absolute;top:14px;left:16px;/);
// Einladung: Token überlebt Reload per sessionStorage, nicht in der URL.
assert.match(app,/sessionStorage\.getItem\(INVITE_STORAGE_KEY\)/);
assert.match(app,/storeInvite\(inviteToken, inviteNeedsLogin\)/);
assert.match(app,/storeInvite\('', false\)/);
// Erfolgstext mit Leerzeichen und konsistenter Sie-Anrede.
assert.match(app,/bitte kopieren Sie ihn jetzt und geben Sie ihn weiter\.<\/strong>\{' '\}/);
assert.match(app,/data\.code === 'invite_invalid'/);
assert.match(app,/Einladung abbrechen und zur Anmeldung/);
assert.match(app,/invitation\.status === 'accepted' && invitation\.acceptedAt[\s\S]*angenommen am \$\{formatDate\(invitation\.acceptedAt\)\}/);
assert.match(app,/invitation\.status === 'revoked' && invitation\.revokedAt[\s\S]*widerrufen am \$\{formatDate\(invitation\.revokedAt\)\}/);
assert.match(app,/invitation\.status === 'expired'[\s\S]*abgelaufen am \$\{formatDate\(invitation\.expiresAt\)\}/);
assert.match(app,/gültig bis \$\{formatDate\(invitation\.expiresAt\)\}/);
// E-Mail-Abgleich normalisiert wie Backend (Bestand mit Grossschreibung).
assert.match(app,/function normalizeEmail\(email: string\)/);
assert.match(app,/sameEmail\(sessionEmail, invitePreview\.email\)/);
assert.match(app,/!sameEmail\(sessionEmail, invitePreview\.email\)/);
// Tenantlose Sitzung: Identitaet aus me.php/login.php, Abmelde-Weg offen.
assert.match(app,/tenantless_session/);
assert.match(app,/setIdentityEmail\(data\.email\)/);
assert.match(app,/keinem Verein zugeordnet/);
assert.doesNotMatch(app,/user\.email [!=]== invitePreview\.email/);
// Reset-Token: nach dem Einlesen sofort aus dem Fragment entfernen.
assert.match(app,/if \(!resetToken\) return;[\s\S]*?window\.history\.replaceState\(null, '',\s*window\.location\.pathname \+ window\.location\.search\);[\s\S]*?\}, \[resetToken\]\);/);
// Token im Fragment statt Query (kein Server-Access-Log), Alt-Query lesbar.
assert.match(app,/window\.location\.pathname\}#invite=\$\{encodeURIComponent\(data\.invitation\.token\)\}/);
assert.doesNotMatch(app,/\?invite=\$\{/);
assert.match(app,/window\.location\.hash\.replace\(\/\^#\/, ''\)/);
assert.match(app,/new URLSearchParams\(window\.location\.search\)\.get\('invite'\)/);
// Teams: spaete Antworten des vorherigen Vereins nie unter neuem rendern.
const teamsView=readFileSync('src/TeamsView.tsx','utf8');
assert.match(teamsView,/generationRef = useRef\(0\)/);
assert.match(teamsView,/if \(generation !== generationRef\.current \|\| seq !== loadSeqRef\.current\) return;/);
assert.match(teamsView,/if \(generation !== generationRef\.current\) return false;/);
// Plätze-Formular (Desktop): Name/Station brauchen sichtbaren Abstand und
// dürfen ihre Grid-Spalte nicht überlaufen.
assert.match(app, /<p className="place-free">\{place\.isActive\s*\? <><strong>\{place\.free\}<\/strong> frei\s*<span> von \{place\.capacity\} · \{place\.occupied\} belegt<\/span><\/>\s*: 'Deaktiviert – nicht belegbar'\}<\/p>/);
assert.match(styles,/\.form-grid\{display:grid;grid-template-columns:repeat\(auto-fit,minmax\(min\(200px,100%\),1fr\)\);gap:16px 18px;min-width:0\}/);
assert.match(styles,/\.form-grid label\{min-width:0\}/);
assert.match(styles,/\.form-grid input,\.form-grid select\{width:100%;min-width:0\}/);
assert.match(styles,/\.place-form>\*\{min-width:0\}/);
assert.match(styles,/\.place-form textarea\{width:100%;min-width:0;max-width:100%\}/);
assert.match(styles,/\.purposes\{[^}]*min-width:0;max-width:100%\}/);
// Mobil-Fund #232: Zweck-Raster mobil einspaltig, damit
// „Auswilderungsplatz“ nicht mitten im Wort bricht.
assert.match(styles,/\.purpose-grid\{grid-template-columns:1fr\}/);
// #105: Diagnose/Behandlung in Fallakte + Aufnahme, nicht nur Listenverwaltung.
const clinicalCases=readFileSync('src/features/cases/ClinicalCases.tsx','utf8');
assert.match(app,/loadClinicalLists/);
const casesView=readFileSync('src/features/cases/CasesView.tsx','utf8');
assert.match(casesView,/ClinicalSection/);
assert.match(casesView,/Boxenetikett/);
assert.match(app,/Diagnose hinzufügen/); // #252 statt Erstdiagnose (optional)
assert.match(app,/api\/case-clinical\.php/);
assert.match(clinicalCases,/Diagnose und Behandlung/);
assert.match(clinicalCases,/api\/case-clinical\.php/);
assert.match(clinicalCases,/entryKind === 'void'/);
assert.match(clinicalCases,/generationRef = useRef\(0\)/);
assert.match(clinicalCases,/generation !== generationRef\.current/);
// Naive Berlin-Wandzeit nicht browser-lokal parsen (wie LabView),
// Korrektur-Buttons nur mit serverseitigem canCorrect.
assert.match(clinicalCases,/import \{ berlinDateTimeInput, formatGermanDateTime \} from '..\/..\/date-time'/);
assert.match(clinicalCases,/formatGermanDateTime\(value, \{ fallback: value \}\)/);
assert.match(clinicalCases,/entry\.canCorrect/);
const clinicalLib=readFileSync('public/api/case-clinical-lib.php','utf8');
// Rechte/Replay erst unter Fallsperre (wie Verlauf/Labor), sonst
// liefert parallele Uebergabe noch DTO nach Zugriffsentzug.
assert.match(clinicalLib,/hogcare_case_find\(\$db, \$tenantId, \$caseId, true\);[\s\S]*?\$predicate = hogcare_clinical_case_predicate/);
console.log('smoke ok');

// Labor ist verdrahtet; Fallauswahl statt numerischer Fall-ID.
assert.match(app,/import \{ LabView \} from '.\/features\/lab\/LabView'/);
assert.match(app,/view: 'labor', label: 'Labor'/);
assert.match(app,/canManage=\{can\(tenant, 'samples\.manage'\)\} canSubmit=\{can\(tenant, 'samples\.submit'\)\}/);
const labView=readFileSync('src/features/lab/LabView.tsx','utf8');
assert.match(labView,/api\/case-assignments\.php\?\$\{params\.toString\(\)\}/);
assert.match(labView,/params\.set\('assignment', 'mine'\)/);
assert.match(labView,/Nur die 200 neuesten Treffer/);
assert.doesNotMatch(labView,/Fall-ID/);
assert.match(labView,/Bitte Fall auswählen/);
assert.match(labView,/function newIdempotencyKey\(\)/);
assert.doesNotMatch(labView,/useRef\(crypto\.randomUUID\(\)\)/);
// Naive API-Zeiten sind Europe/Berlin-Wandzeit und duerfen nicht als
// Browser-lokale Zeit geparst werden (Copilot-Fund PR #96).
assert.match(labView,/formatGermanDateTimeMedium/);
const dateTime=readFileSync('src/date-time.ts','utf8');
assert.match(dateTime,/Naive Wandzeit exakt erhalten/);
assert.match(dateTime,/timeZone: parsed\.naive \? 'UTC' : BERLIN_TIME_ZONE/);
assert.match(labView,/generationRef = useRef\(0\)/);
assert.match(labView,/if \(generation !== generationRef\.current \|\| seq !== casesSeqRef\.current\) return;/);
assert.match(labView,/savingTokenRef\.current/);
// Proben-Transition serialisiert mit Zuweisung/Abschluss: Fallzeile
// wird vor der Probe gesperrt, Sichtbarkeit darunter neu bewertet.
const labLib=readFileSync('public/api/lab-lib.php','utf8');
assert.match(labLib,/hogcare_case_find\(\$db, \$tenantId, \(int\)\$caseId, true\)/);
// Idempotency-Replay wird erst unter der Fallsperre gelesen, damit
// eine parallele Uebergabe die Sichtbarkeit nicht veralten laesst.
assert.match(labLib,/FROM cases WHERE tenant_id = \? AND id = \? LIMIT 1' \. \$lock\);[\s\S]*?\$existing = \$findReplay\(\);/);
// Probenliste paginiert statt still abzuschneiden (Copilot PR #96).
assert.match(labView,/hasMore: boolean/);
assert.match(labView,/nextCursor: string \| null/);
assert.match(labView,/params\.set\('cursor', cursor\)/);
assert.doesNotMatch(labView,/offset/);
assert.match(labView,/Weitere Proben laden/);
// Nachladen ersetzt die Liste durch frische Seiten statt anzuhängen,
// damit unsichtbar gewordene Proben (14-Tage-Fenster, Übergabe)
// nicht mit Befund/Empfehlung stehen bleiben (Copilot PR #96).
assert.match(labView,/async function loadMore\(\)/);
assert.match(labView,/const fresh = new Map<number, LabSample>\(\)/);
assert.doesNotMatch(labView,/previous\.samples\.map/);
assert.match(labLib,/function hogcare_lab_page/);
assert.match(labLib,/hogcare_lab_cursor_decode/);
assert.doesNotMatch(labLib,/LIMIT 500| OFFSET /);
