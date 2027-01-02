<?php
declare(strict_types=1);
/**
 * Editierbare Berechtigungsmatrix + eigene Rollen (#259 Scheibe 2):
 * gespeicherte Matrix ist die serverseitige Quelle, Schutzregeln
 * (Admin-Spalte, Stationsleitungs-Obergrenze, Labor nie Finder-PII,
 * Kernrecht, Statistik/Stationsbetrieb/Aufgaben setzbar), Version 409, Reset, eigene Rolle
 * anlegen/vergeben/einladen, Personenrollen ohne Regression.
 * Nur Demo-Daten.
 */
require_once __DIR__ . '/../public/api/permissions-view-lib.php';
require_once __DIR__ . '/../public/api/members-lib.php';
require_once __DIR__ . '/../public/api/invitations-lib.php';
require_once __DIR__ . '/../public/api/export-lib.php';
require_once __DIR__ . '/../public/api/known-contacts-lib.php';
require_once __DIR__ . '/../public/api/case-attachments-lib.php';
function mxAssert(bool $c, string $m): void {
    if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); }
}
function expectMatrixError(callable $fn, int $status, string $m, ?string $message = null): void {
    try { $fn(); } catch (Throwable $e) {
        if (!isset($e->status)) { throw $e; }
        mxAssert($e->status === $status, "$m (Status {$e->status} statt $status: {$e->getMessage()})");
        if ($message !== null) {
            mxAssert($e->getMessage() === $message,
                "$m (Meldung '{$e->getMessage()}' statt '$message')");
        }
        return;
    }
    mxAssert(false, "$m (keine Exception)");
}
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "permissions matrix edit tests skipped (sqlite missing)\n"; exit(0);
}
$db = new PDO('sqlite::memory:', null, null,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
foreach ([
 'CREATE TABLE tenants (id INTEGER PRIMARY KEY, name TEXT)',
 'CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, display_name TEXT, is_active INTEGER, memberships_disabled INTEGER DEFAULT 0)',
 'CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, role_key TEXT, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT)',
 'CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)',
 'CREATE TABLE audit_events (id INTEGER PRIMARY KEY, tenant_id INTEGER, actor_user_id INTEGER, action TEXT, event_type TEXT, entity_type TEXT, entity_id TEXT, metadata TEXT)',
 'CREATE TABLE tenant_custom_roles (id INTEGER PRIMARY KEY, tenant_id INTEGER, role_key TEXT, label TEXT, description TEXT, created_by_user_id INTEGER, UNIQUE(tenant_id, role_key), UNIQUE(tenant_id, label))',
 'CREATE TABLE tenant_role_permission_overrides (tenant_id INTEGER, role_key TEXT, permission_key TEXT, is_granted INTEGER, updated_by_user_id INTEGER, PRIMARY KEY(tenant_id, role_key, permission_key))',
 'CREATE TABLE tenant_permission_matrix_state (tenant_id INTEGER PRIMARY KEY, version INTEGER, updated_by_user_id INTEGER)',
 'CREATE TABLE invitations (id INTEGER PRIMARY KEY, tenant_id INTEGER, email TEXT, token_hash TEXT, invited_by_membership_id INTEGER, team_id INTEGER, expires_at TEXT, accepted_at TEXT, revoked_at TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)',
 'CREATE TABLE invitation_roles (invitation_id INTEGER, role_key TEXT)',
 'CREATE TABLE teams (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, is_active INTEGER)',
 'CREATE TABLE team_members (tenant_id INTEGER, team_id INTEGER, membership_id INTEGER, team_role TEXT)',
 'CREATE TABLE cases (id INTEGER PRIMARY KEY, tenant_id INTEGER, case_number TEXT, status TEXT)',
 'CREATE TABLE case_assignments (id INTEGER PRIMARY KEY, tenant_id INTEGER, case_id INTEGER, membership_id INTEGER, ended_at TEXT)',
 'CREATE TABLE shift_slots (id INTEGER PRIMARY KEY, tenant_id INTEGER, shift_date TEXT, label TEXT, is_active INTEGER, starts_at TEXT)',
 'CREATE TABLE shift_participations (id INTEGER PRIMARY KEY, tenant_id INTEGER, slot_id INTEGER, membership_id INTEGER, ended_at TEXT)',
 'CREATE TABLE places (id INTEGER PRIMARY KEY, tenant_id INTEGER, owner_membership_id INTEGER, name TEXT, is_active INTEGER)',
 'CREATE TABLE tenant_statistics_settings (tenant_id INTEGER PRIMARY KEY, roles_json TEXT, updated_by_membership_id INTEGER)',
] as $sql) { $db->exec($sql); }
$db->exec("INSERT INTO tenants VALUES (1,'Demo e.V.'),(2,'Demo Zwei');
 INSERT INTO users (id,email,display_name,is_active) VALUES
 (1,'a@example.invalid','A',1),(2,'b@example.invalid','B',1),(3,'c@example.invalid','C',1),
 (4,'d@example.invalid','D',1),(5,'e@example.invalid','E',1),(6,'f@example.invalid','F',1);
 INSERT INTO tenant_memberships (id,tenant_id,user_id,role_key,is_active) VALUES
 (1,1,1,'admin',1),(2,1,2,'member',1),(3,1,3,'member',1),
 (4,1,4,'member',1),(5,1,5,'member',1),(6,2,6,'admin',1);
 INSERT INTO membership_roles VALUES
 (1,'admin'),(2,'stationsleitung'),(3,'stationspersonal'),
 (4,'labor'),(5,'innenpaeppler'),(6,'admin')");

$grantsOf = static function (array $payload): array {
    $grants = [];
    foreach ($payload['roles'] as $role) {
        if ($role['editable']) {
            $grants[$role['key']] = $role['permissions'];
        }
    }
    return $grants;
};

// Ausgangslage = Standardwerte, Version 1, Personal nur lesend.
$payload = hogcare_permission_matrix_payload($db, 1, ['admin']);
mxAssert($payload['version'] === 1 && $payload['canEdit'], 'Version 1, Admin editiert');
mxAssert(!hogcare_permission_matrix_payload($db, 1, ['stationspersonal'])['canEdit'],
    'Stationspersonal nur lesend');
mxAssert(!hogcare_can($db, 3, 1, 'cases.reopen'), 'Personal darf standardmaessig nicht wieder oeffnen');

// Admin vergibt cases.reopen an Stationspersonal: wirkt sofort
// in hogcare_can und in der Payload, Audit alt/neu ohne PII.
$grants = $grantsOf($payload);
$grants['stationspersonal'][] = 'cases.reopen';
$payload = hogcare_permissions_update_matrix($db, 1, 1, $grants, 1);
mxAssert($payload['version'] === 2, 'Version erhoeht');
mxAssert(hogcare_can($db, 3, 1, 'cases.reopen'), 'Matrix-Aenderung wirkt serverseitig');
mxAssert(hogcare_can($db, 1, 1, 'export.run'), 'Admin behaelt vollen Zugriff');
$audit = (string)$db->query("SELECT metadata FROM audit_events WHERE action='permissions.matrix_updated' ORDER BY id DESC LIMIT 1")->fetchColumn();
mxAssert(str_contains($audit, 'previous_permissions') && str_contains($audit, 'new_permissions')
    && str_contains($audit, 'cases.reopen') && !str_contains($audit, '@'),
    'Audit alt/neu ohne PII');

// Drei Rechte setzbar: Statistik (dieselbe Rollenliste wie
// frueher #160), Stationsbetrieb, Aufgaben zuweisen.
$grants = $grantsOf($payload);
$grants['labor'][] = 'statistics.view';
$grants['stationspersonal'][] = 'stations.manage';
$grants['innenpaeppler'][] = 'tasks.assign';
$payload = hogcare_permissions_update_matrix($db, 1, 1, $grants, $payload['version']);
mxAssert(hogcare_can($db, 4, 1, 'statistics.view'), 'Labor Statistik aus Matrix');
mxAssert(hogcare_can($db, 3, 1, 'stations.manage'), 'Personal Stationsbetrieb aus Matrix');
mxAssert(hogcare_can($db, 5, 1, 'tasks.assign'), 'Innenpaeppler Aufgaben aus Matrix');
mxAssert(hogcare_statistics_allowed_roles($db, 1) === ['admin', 'stationsleitung', 'labor'],
    'Statistik-Rollenliste eine Quelle');
mxAssert(!hogcare_can($db, 4, 1, 'finder.view'), 'Labor Statistik ohne Finder');
// Leitung darf Statistik nicht neu vergeben, aber entziehen.
$leitungPayload = hogcare_permission_matrix_payload($db, 1, ['stationsleitung']);
$grants = $grantsOf($leitungPayload);
$bad = $grants; $bad['tierarzt'][] = 'statistics.view';
expectMatrixError(fn() => hogcare_permissions_update_matrix($db, 2, 1, $bad, $payload['version']),
    403, 'Leitung Statistik neu vergeben 403');
$grants['labor'] = array_values(array_diff($grants['labor'], ['statistics.view']));
$payload = hogcare_permissions_update_matrix($db, 2, 1, $grants, $payload['version']);
mxAssert(!hogcare_can($db, 4, 1, 'statistics.view'), 'Leitung entzieht Statistik');
mxAssert(hogcare_statistics_allowed_roles($db, 1) === ['admin', 'stationsleitung'],
    'Statistik nach Entzug Default');
// Admin stellt Labor wieder her, Reset unten nimmt es zurueck.
$grants = $grantsOf(hogcare_permission_matrix_payload($db, 1, ['admin']));
$grants['labor'][] = 'statistics.view';
$payload = hogcare_permissions_update_matrix($db, 1, 1, $grants, $payload['version']);

// Veralteter Stand 409 ohne Teiländerung, Unbekanntes 422,
// Admin-Spalte 403, Labor-Finder 403, Kernrecht bleibt.
$grants = $grantsOf($payload);
expectMatrixError(fn() => hogcare_permissions_update_matrix($db, 1, 1, $grants, 1), 409, 'veraltet 409');
$bad = $grants; $bad['labor'][] = 'finder.view';
expectMatrixError(fn() => hogcare_permissions_update_matrix($db, 1, 1, $bad, $payload['version']),
    403, 'Labor nie Finder', 'Labor erhält niemals Finder- oder Kontaktdaten.');
$bad = $grants; $bad['labor'][] = 'privacy.retention';
expectMatrixError(fn() => hogcare_permissions_update_matrix($db, 1, 1, $bad, $payload['version']),
    403, 'Labor nie Datenschutz/Löschung',
    'Labor erhält niemals Datenschutz- und Löschrechte.');
$bad = $grants; $bad['admin'] = ['dashboard.view'];
expectMatrixError(fn() => hogcare_permissions_update_matrix($db, 1, 1, $bad, $payload['version']), 403, 'Admin-Spalte gesperrt');
$bad = $grants; $bad['labor'][] = 'gibts.nicht';
expectMatrixError(fn() => hogcare_permissions_update_matrix($db, 1, 1, $bad, $payload['version']), 422, 'unbekannt 422');
$bad = $grants; unset($bad['tierarzt']);
expectMatrixError(fn() => hogcare_permissions_update_matrix($db, 1, 1, $bad, $payload['version']), 422, 'unvollstaendig 422');
mxAssert(!hogcare_can($db, 4, 1, 'finder.view'), 'Labor weiterhin ohne Finder');
$noCore = $grants;
$noCore['labor'] = array_values(array_diff($noCore['labor'], ['dashboard.view']));
$payload = hogcare_permissions_update_matrix($db, 1, 1, $noCore, $payload['version']);
$labor = array_values(array_filter($payload['roles'], fn($r) => $r['key'] === 'labor'))[0];
mxAssert(in_array('dashboard.view', $labor['permissions'], true), 'Kernrecht bleibt');

// Stationsleitung: eigene Spalte und Hochrisiko-Vergabe gesperrt,
// normale Aenderung erlaubt; Personal/Labor 403, fremder Verein 404.
$leitungPayload = hogcare_permission_matrix_payload($db, 1, ['stationsleitung']);
$grants = $grantsOf($leitungPayload);
mxAssert(!isset($grants['stationsleitung']) && !isset($grants['admin']),
    'Leitung sieht Admin-/Leitungs-Spalte nicht editierbar');
$bad = $grants; $bad['stationsleitung'] = ['dashboard.view'];
expectMatrixError(fn() => hogcare_permissions_update_matrix($db, 2, 1, $bad, $payload['version']),
    403, 'Leitung eigene Spalte 403');
$bad = $grants; $bad['innenpaeppler'][] = 'export.run';
expectMatrixError(fn() => hogcare_permissions_update_matrix($db, 2, 1, $bad, $payload['version']),
    403, 'Leitung Hochrisiko 403');
$grants['innenpaeppler'][] = 'teams.view';
$payload = hogcare_permissions_update_matrix($db, 2, 1, $grants, $payload['version']);
mxAssert(hogcare_can($db, 5, 1, 'teams.view'), 'Leitung normale Vergabe wirkt');
expectMatrixError(fn() => hogcare_permissions_update_matrix($db, 3, 1, $grants, $payload['version']),
    403, 'Personal speichern 403');
expectMatrixError(fn() => hogcare_permissions_update_matrix($db, 4, 1, $grants, $payload['version']),
    403, 'Labor speichern 403');
expectMatrixError(fn() => hogcare_permissions_update_matrix($db, 1, 2, $grants, 1),
    404, 'fremder Verein 404');

// Eigene Rolle anlegen (Leitung darf), Duplikat 409, startet mit
// Kernrecht; danach Berechtigung in der Matrix vergeben.
$payload = hogcare_permissions_create_role($db, 2, 1, 'Futterteam', 'Futter vorbereiten', $payload['version']);
$custom = array_values(array_filter($payload['roles'], fn($r) => $r['isCustom']))[0] ?? null;
mxAssert($custom !== null && $custom['label'] === 'Futterteam', 'eigene Rolle in Payload');
mxAssert($custom['permissions'] === ['dashboard.view'], 'eigene Rolle startet mit Kernrecht');
expectMatrixError(fn() => hogcare_permissions_create_role($db, 1, 1, 'futterteam', '', $payload['version']),
    409, 'doppelter Rollenname 409');
expectMatrixError(fn() => hogcare_permissions_create_role($db, 1, 1, 'Admin', '', $payload['version']),
    409, 'Fachrollen-Name 409');
$payload = hogcare_permission_matrix_payload($db, 1, ['admin']);
$grants = $grantsOf($payload);
$grants[$custom['key']][] = 'shifts.view';
$payload = hogcare_permissions_update_matrix($db, 1, 1, $grants, $payload['version']);

// Eigene Rolle einer Person vergeben (Personenrollen, #268) und
// per Einladung vergeben; wirkt in hogcare_can.
hogcare_members_update_roles($db, 1, 1, 5, ['innenpaeppler', $custom['key']],
    ['innenpaeppler']);
mxAssert(hogcare_can($db, 5, 1, 'shifts.view'), 'eigene Rolle wirkt bei Person');
$members = hogcare_members_list($db, hogcare_members_actor($db, 1, 1));
mxAssert(in_array($custom['key'], array_column($members['availableRoles'], 'key'), true),
    'eigene Rolle in Mitglieder-Rollenliste');
$invite = hogcare_create_invitation($db, 1, 1, 'neu@example.invalid', [$custom['key']], null);
mxAssert($invite['roles'] === [$custom['key']], 'eigene Rolle einladbar');
$listed = hogcare_list_invitations($db, 1, 1);
mxAssert(($listed[0]['roleLabels'] ?? []) === ['Futterteam'], 'Einladung zeigt Rollenlabel');


// Copilot #271: Harte Labor-Sperre auf Mitgliedschaftsebene.
// Eigene Rolle traegt Finder-/Kontakt-/Retention-/Export-Rechte;
// ohne Labor wirkt sie, mit Labor-Rolle nie (auch nicht Admin).
$payload = hogcare_permission_matrix_payload($db, 1, ['admin']);
$grants = $grantsOf($payload);
array_push($grants[$custom['key']],
    'finder.view', 'cases.edit_master_data', 'privacy.retention',
    'export.run', 'cases.view_all');
$payload = hogcare_permissions_update_matrix($db, 1, 1, $grants, $payload['version']);
hogcare_members_update_roles($db, 1, 1, 4, ['labor', $custom['key']], ['labor']);
mxAssert(hogcare_can($db, 5, 1, 'finder.view')
    && hogcare_can($db, 5, 1, 'cases.edit_master_data')
    && hogcare_can($db, 5, 1, 'privacy.retention'),
    'eigene Rolle ohne Labor: Finder/Kontakt/Retention erlaubt');
mxAssert(!hogcare_can($db, 4, 1, 'finder.view')
    && !hogcare_can($db, 4, 1, 'cases.edit_master_data')
    && !hogcare_can($db, 4, 1, 'privacy.retention')
    && hogcare_can($db, 4, 1, 'export.run'),
    'Labor+eigene Rolle: PII-Rechte gesperrt, Standard-Export bleibt');
$laborPermissions = hogcare_tenant_permissions_for_roles($db, 1, ['labor', $custom['key']]);
mxAssert(!in_array('finder.view', $laborPermissions, true)
    && !in_array('cases.edit_master_data', $laborPermissions, true)
    && !in_array('privacy.retention', $laborPermissions, true),
    'effektive Rechte Labor+eigene Rolle ohne PII');
$laborAdminPermissions = hogcare_tenant_permissions_for_roles($db, 1, ['labor', 'admin']);
mxAssert(!in_array('finder.view', $laborAdminPermissions, true)
    && !in_array('*', $laborAdminPermissions, true)
    && in_array('export.run', $laborAdminPermissions, true),
    'Labor+Admin: kein Finder, kein implizites Sternrecht');
$db->exec("INSERT INTO cases VALUES (1,1,'2026-DEMO-0001','aktiv');
 INSERT INTO case_assignments VALUES (1,1,1,4,NULL)");
$laborAccess = hogcare_case_access($db, 1, 4, ['labor', $custom['key']], 1);
mxAssert($laborAccess !== null && !$laborAccess['canFinder']
    && !$laborAccess['canEditMasterData']
    && !$laborAccess['canViewMasterDataChanges'],
    'Fallzugriff Labor+eigene Rolle ohne Finder/Kontakt');
$laborCarerAccess = hogcare_case_access($db, 1, 4, ['labor', 'innenpaeppler'], 1);
mxAssert($laborCarerAccess !== null && !$laborCarerAccess['canFinder'],
    'zugewiesener Labor-Paeppler ohne Finder');
$db->exec('UPDATE case_assignments SET membership_id = 5 WHERE id = 1');
$carerAccess = hogcare_case_access($db, 1, 5, ['innenpaeppler'], 1);
mxAssert($carerAccess !== null && $carerAccess['canFinder'],
    'zugewiesener Paeppler ohne Labor mit Finder');
expectMatrixError(fn() => hogcare_export_actor($db, 4, 1, true), 403,
    'Labor+eigene Rolle Finder-Export 403');
mxAssert(hogcare_export_actor($db, 4, 1, false)['canFinder'] === false
    && hogcare_export_actor($db, 5, 1, true)['canFinder'] === true,
    'Export: Labor nur Standard, ohne Labor Finder erlaubt');
expectMatrixError(fn() => hogcare_known_contacts_actor($db, 4, 1), 403,
    'Labor+eigene Rolle bekannte Kontakte 403');
mxAssert(hogcare_known_contacts_actor($db, 5, 1)['membershipId'] === 5,
    'bekannte Kontakte ohne Labor erlaubt');
$laborMembership = ['id' => 4, 'roles' => ['labor', $custom['key']]];
mxAssert(hogcare_attachments_linked_batch($db, 1, $laborMembership,
        [['alertId' => 1]])['linked']['alert:1'] === []
    && hogcare_attachments_cover_batch($db, 1, $laborMembership, [1])['covers'][1] === null,
    'Labor+eigene Rolle keine Anhang-DTOs');
try {
    hogcare_attachment_access($db, 1, $laborMembership, 1);
    mxAssert(false, 'Labor+eigene Rolle Anhang-Zugriff gesperrt');
} catch (DomainException) {
    mxAssert(true, 'Labor+eigene Rolle Anhang-Zugriff gesperrt');
}
mxAssert(hogcare_attachment_access($db, 1,
    ['id' => 5, 'roles' => ['innenpaeppler', $custom['key']]], 1)['canFinder'],
    'Anhang-Zugriff ohne Labor erlaubt');

// Reset stellt Standardwerte wieder her, eigene Rolle bleibt.
$payload = hogcare_permissions_reset_matrix($db, 1, 1, $payload['version']);
mxAssert(!hogcare_can($db, 3, 1, 'cases.reopen'), 'Reset: Personal ohne cases.reopen');
mxAssert(!hogcare_can($db, 5, 1, 'teams.view'), 'Reset: Innenpaeppler ohne teams.view');
mxAssert(!hogcare_can($db, 5, 1, 'tasks.assign'), 'Reset: Innenpaeppler ohne tasks.assign');
mxAssert(!hogcare_can($db, 3, 1, 'stations.manage'), 'Reset: Personal ohne Stationsbetrieb');
mxAssert(!hogcare_can($db, 4, 1, 'statistics.view'), 'Reset: Labor ohne Statistik');
mxAssert(hogcare_statistics_allowed_roles($db, 1) === ['admin', 'stationsleitung'], 'Reset: Statistik Default');
$customAfter = array_values(array_filter($payload['roles'], fn($r) => $r['isCustom']))[0] ?? null;
mxAssert($customAfter !== null && $customAfter['permissions'] === ['dashboard.view'],
    'Reset: eigene Rolle bleibt mit Kernrecht');
mxAssert(hogcare_can($db, 1, 1, 'finder.view'), 'Admin nach Reset voller Zugriff');
mxAssert(!hogcare_can($db, 4, 1, 'finder.view'), 'Labor nach Reset nie Finder');

// Pre-PR-Review: Hochrisiko nicht ueber Rollenvergabe aushebeln.
// Admin gibt der eigenen Rolle branding.manage; Leitung darf sie
// weder sich selbst noch anderen geben.
$payload = hogcare_permission_matrix_payload($db, 1, ['admin']);
$grants = $grantsOf($payload);
$grants[$custom['key']][] = 'branding.manage';
$payload = hogcare_permissions_update_matrix($db, 1, 1, $grants, $payload['version']);
expectMatrixError(fn() => hogcare_members_update_roles($db, 2, 1, 2,
    ['stationsleitung', $custom['key']], ['stationsleitung']),
    403, 'Leitung vergibt sich selbst keine Rolle');
expectMatrixError(fn() => hogcare_members_update_roles($db, 2, 1, 3,
    ['stationspersonal', $custom['key']], ['stationspersonal']),
    403, 'Leitung vergibt keine Hochrisiko-Rolle an andere');
mxAssert(!hogcare_can($db, 2, 1, 'branding.manage'), 'Leitung ohne branding.manage');

// No-Change-Save: kein Versionssprung. Reset auditiert alt/neu.
$payload = hogcare_permission_matrix_payload($db, 1, ['admin']);
$same = hogcare_permissions_update_matrix($db, 1, 1, $grantsOf($payload), $payload['version']);
mxAssert($same['version'] === $payload['version'], 'No-Change ohne Versionssprung');
$payload = hogcare_permissions_reset_matrix($db, 1, 1, $payload['version']);
$audit = (string)$db->query("SELECT metadata FROM audit_events WHERE action='permissions.matrix_reset' ORDER BY id DESC LIMIT 1")->fetchColumn();
mxAssert(str_contains($audit, 'previous_permissions') && str_contains($audit, 'branding.manage'),
    'Reset-Audit mit Altwerten');

// Copilot #271: roles.assign entzogen, members.invite bleibt:
// Leitung darf keine rollenhaltige Einladung erstellen und ein
// vorher erstellter Link wird bei Vorschau/Revalidierung ungueltig.
$leitungInvite = hogcare_create_invitation($db, 2, 1,
    'leitung@example.invalid', ['stationsleitung'], null);
$grants = $grantsOf($payload);
$grants['stationsleitung'] = array_values(array_diff(
    $grants['stationsleitung'], ['roles.assign']));
$payload = hogcare_permissions_update_matrix($db, 1, 1, $grants, $payload['version']);
mxAssert(hogcare_can($db, 2, 1, 'members.invite')
    && !hogcare_can($db, 2, 1, 'roles.assign'),
    'Leitung behaelt members.invite ohne roles.assign');
expectMatrixError(fn() => hogcare_create_invitation($db, 2, 1,
    'neu2@example.invalid', ['stationsleitung'], null), 403,
    'Einladung ohne roles.assign 403');
mxAssert(hogcare_invitation_preview($db, $leitungInvite['token']) === null,
    'Vorschau ohne roles.assign ungueltig');
mxAssert(!hogcare_invite_inviter_authorized($db, 1, 2, ['stationsleitung']),
    'Revalidierung ohne roles.assign false');
$payload = hogcare_permissions_reset_matrix($db, 1, 1, $payload['version']);
mxAssert(hogcare_invitation_preview($db, $leitungInvite['token']) !== null,
    'Reset stellt Einladungs-Vorschau wieder her');

// Entzug von members.manage/roles.assign wirkt serverseitig.
$grants = $grantsOf($payload);
$grants['stationsleitung'] = array_values(array_diff(
    $grants['stationsleitung'], ['members.manage', 'roles.assign']));
$payload = hogcare_permissions_update_matrix($db, 1, 1, $grants, $payload['version']);
expectMatrixError(fn() => hogcare_members_actor($db, 2, 1), 403,
    'Leitung ohne members.manage/roles.assign ausgesperrt');
$payload = hogcare_permissions_reset_matrix($db, 1, 1, $payload['version']);
mxAssert(hogcare_members_actor($db, 2, 1)['membershipId'] === 2,
    'Reset stellt Mitglieder-Rechte wieder her');

// Stale Cache: paralleler Entzug wirkt im Write-Actor.
hogcare_permission_context_load($db, 1, true);
$db->exec("INSERT INTO tenant_role_permission_overrides
    (tenant_id, role_key, permission_key, is_granted, updated_by_user_id)
    VALUES (1, 'stationsleitung', 'export.run', 0, 1)");
$db->beginTransaction();
$actor = hogcare_write_actor($db, 1, 2, 2);
$db->rollBack();
mxAssert($actor !== null && !in_array('export.run', $actor['permissions'], true),
    'Write-Actor laedt Matrix frisch nach Sperre');
$db->exec("DELETE FROM tenant_role_permission_overrides WHERE tenant_id = 1");
hogcare_permission_context_invalidate($db, 1);


// Copilot #271: care.document/vet.document wirken auch fuer
// Stations- und Tierarztrollen, nicht nur fuer Zugewiesene.
// Standards bleiben: Leitung/Personal/Paeppler care.document,
// Tierarzt vet.document; Entzug stoppt Schreiben und
// Fremdkorrektur, Reset stellt die Standards wieder her.
require_once __DIR__ . '/../public/api/case-assignments-lib.php';
require_once __DIR__ . '/../public/api/case-clinical-lib.php';
require_once __DIR__ . '/../public/api/case-history-lib.php';
$db->exec("INSERT INTO users (id,email,display_name,is_active)
    VALUES (7,'g@example.invalid','G',1);
 INSERT INTO tenant_memberships (id,tenant_id,user_id,role_key,is_active)
    VALUES (7,1,7,'member',1);
 INSERT INTO membership_roles VALUES (7,'tierarzt');
 INSERT OR IGNORE INTO cases (id,tenant_id,case_number,status)
    VALUES (1,1,'2026-DEMO-0001','aktiv');
 INSERT OR IGNORE INTO case_assignments (id,tenant_id,case_id,membership_id,ended_at)
    VALUES (1,1,1,5,NULL)");
$payload = hogcare_permissions_reset_matrix(
    $db, 1, 1, hogcare_permission_matrix_payload($db, 1, ['admin'])['version']);
$documentPredicates = static function () use ($db): array {
    $actors = [
        'leitung' => ['id' => 2, 'roles' => ['stationsleitung']],
        'personal' => ['id' => 3, 'roles' => ['stationspersonal']],
        'paeppler' => ['id' => 5, 'roles' => ['innenpaeppler']],
        'tierarzt' => ['id' => 7, 'roles' => ['tierarzt']],
    ];
    $result = [];
    foreach ($actors as $name => $actor) {
        $result[$name] = [
            hogcare_clinical_case_predicate($db, 1, $actor, 1),
            hogcare_history_case_predicate($db, 1, $actor, 1, 'history.write'),
        ];
    }
    return $result;
};
foreach ($documentPredicates() as $name => [$clinical, $history]) {
    mxAssert($clinical['canWrite'] && $history['canWrite'],
        "Standard Dokumentation $name");
}
mxAssert($documentPredicates()['personal'][0]['canCorrectAny']
    && $documentPredicates()['personal'][1]['canCorrectAny'],
    'Standard Fremdkorrektur Station');
$grants = $grantsOf($payload);
foreach (['stationsleitung', 'stationspersonal', 'innenpaeppler'] as $role) {
    $grants[$role] = array_values(array_diff($grants[$role], ['care.document']));
}
$grants['tierarzt'] = array_values(array_diff($grants['tierarzt'], ['vet.document']));
$payload = hogcare_permissions_update_matrix($db, 1, 1, $grants, $payload['version']);
foreach ($documentPredicates() as $name => [$clinical, $history]) {
    mxAssert(!$clinical['canWrite'] && !$history['canWrite'],
        "Entzug Dokumentation wirkt $name");
    mxAssert(!$clinical['canCorrectOwn'] && !$history['canCorrectOwn'],
        "Entzug Eigenkorrektur wirkt $name");
}
mxAssert(!$documentPredicates()['personal'][0]['canCorrectAny']
    && !$documentPredicates()['personal'][1]['canCorrectAny'],
    'Entzug Fremdkorrektur Station');
$payload = hogcare_permissions_reset_matrix($db, 1, 1, $payload['version']);
foreach ($documentPredicates() as $name => [$clinical, $history]) {
    mxAssert($clinical['canWrite'] && $history['canWrite'],
        "Reset Dokumentation $name");
}

// Copilot #271: Medikation mit Actor aus
// hogcare_clinical_membership() (nur id/userId/roles, ohne
// permissions) darf nie TypeError ausloesen: Anordnen/Freigeben
// mit medication.order erlaubt, nach Entzug sauber forbidden
// (403 im Endpunkt), Reset stellt die Erlaubnis wieder her.
require_once __DIR__ . '/../public/api/medication-lib.php';
$db->exec('CREATE TABLE case_medication_records (
    id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER,
    case_id INTEGER, author_membership_id INTEGER, action TEXT,
    order_id INTEGER, target_id INTEGER, payload TEXT, warnings TEXT,
    idempotency_key TEXT, recorded_at TEXT,
    UNIQUE(tenant_id, idempotency_key))');
$medActor = hogcare_clinical_membership($db, 3, 1);
mxAssert($medActor !== null && !array_key_exists('permissions', $medActor),
    'Clinical-Actor ohne permissions (Copilot-Szenario)');
$medNow = intdiv(time(), 60) * 60;
$medOrder = static function (string $key) use ($medNow): array {
    [$errors, $values] = hogcare_medication_validate([
        'action' => 'order', 'idempotencyKey' => $key,
        'name' => 'Demo', 'dosage' => '1', 'unit' => 'ml',
        'application' => 'oral', 'intervalMinutes' => 120,
        'startsAt' => gmdate('Y-m-d\TH:i:s\Z', $medNow),
        'endsAt' => gmdate('Y-m-d\TH:i:s\Z', $medNow + 7200),
        'reason' => 'Anordnung',
    ]);
    mxAssert($errors === [], 'Medikations-Testwerte gueltig');
    return $values;
};
$medGrant = static function (string $key): array {
    [$errors, $values] = hogcare_medication_validate([
        'action' => 'grant', 'idempotencyKey' => $key,
        'personId' => 5, 'reason' => 'Demo',
    ]);
    mxAssert($errors === [], 'Freigabe-Testwerte gueltig');
    return $values;
};
$medWrite = static function (array $values) use ($db, $medActor, $medNow): array {
    return hogcare_medication_write(
        $db, 1, $medActor, 1, $values, new DateTimeImmutable('@' . $medNow));
};
mxAssert($medWrite($medOrder('matrix-med-order-1'))['result']['id'] > 0,
    'Medikation anordnen mit Standardrecht erlaubt');
$grants = $grantsOf($payload);
$grants['stationspersonal'] = array_values(array_diff(
    $grants['stationspersonal'], ['medication.order']));
$payload = hogcare_permissions_update_matrix($db, 1, 1, $grants, $payload['version']);
foreach ([
    'anordnen' => $medOrder('matrix-med-order-2'),
    'freigeben' => $medGrant('matrix-med-grant-1'),
] as $label => $values) {
    try {
        $medWrite($values);
        mxAssert(false, "Medikation $label nach Entzug forbidden");
    } catch (RuntimeException $e) {
        mxAssert($e->getMessage() === 'forbidden',
            "Medikation $label nach Entzug forbidden statt TypeError");
    }
}
mxAssert((int)$db->query('SELECT COUNT(*) FROM case_medication_records')->fetchColumn() === 1,
    'Entzug schreibt keine Medikations-Saetze');
$payload = hogcare_permissions_reset_matrix($db, 1, 1, $payload['version']);
mxAssert($medWrite($medGrant('matrix-med-grant-2'))['result']['id'] > 0,
    'Reset stellt medication.order wieder her');

echo "permissions matrix edit tests ok\n";
