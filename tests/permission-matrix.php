<?php
declare(strict_types=1);
/**
 * Matrix-Inventar/Test-Harness (Issue #16, Rest-Slice).
 * Inventarisiert jeden API-Endpoint mit Methoden, Aktionen,
 * tatsaechlich im Code (Endpoint + gleichnamige Lib) geprueften
 * Permission-Literalen, Rollen-Helper-Zuordnungen (ausdruecklich
 * keine Permission-Pruefung), Objektgrenze, Fehlercodes und
 * Negativtest-Referenz. Der Test scannt public/api/*.php und
 * schlaegt fehl, wenn ein neuer Endpoint, eine neue Aktion (nur
 * Request-Dispatcher, keine Lib-internen Aliase) oder Methode,
 * eine Permission-Nutzung ohne Eintrag in der zentralen Matrix
 * oder ohne Inventar-Zeile, ein Fehlercode ohne Matrix-Zeile oder
 * ein veralteter Fehlercode in der Zeile (zweiseitiger Abgleich
 * gegen alle emittierbaren Codes inkl. explizit modellierter
 * geteilter Code-Quellen) oder eine von der Doku-Tabelle
 * abweichende Zeile auftaucht, eine
 * Matrix-Permission nicht abgedeckt ist oder die
 * Negativtest-Referenz keine echte Assertion ist.
 * Keine Rechte-/Verhaltensänderung.
 */
require_once __DIR__ . '/../public/api/permissions-lib.php';
function pmAssert(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }

$inventory = [
    ['endpoint' => 'audit.php', 'methods' => ['GET'], 'actions' => [], 'permissions' => ['audit.view'], 'roleHelpers' => [], 'boundary' => 'tenant', 'errors' => [401, 403, 404, 405, 422, 500], 'negativeTest' => ['tests/audit-read.php', 'cross tenant 404']],
    ['endpoint' => 'case-alerts.php', 'methods' => ['GET', 'POST'], 'actions' => ['create', 'decide', 'withdraw'], 'permissions' => ['cases.view_all', 'cases.view_assigned'], 'roleHelpers' => ['hogcare_case_access (case-assignments-lib)' => ['cases.view_all', 'cases.view_assigned', 'finder.view']], 'boundary' => 'tenant+case-assignment', 'errors' => [400, 401, 403, 404, 405, 409, 422, 500], 'negativeTest' => ['tests/case-alerts.php', 'labor melden 404']],
    ['endpoint' => 'case-assignments.php', 'methods' => ['GET', 'POST'], 'actions' => ['assign', 'close', 'decline', 'markRelease', 'unassign'], 'permissions' => ['cases.assign', 'cases.close', 'cases.view_all', 'cases.view_assigned', 'finder.view'], 'roleHelpers' => [], 'boundary' => 'tenant+case-assignment', 'errors' => [400, 401, 403, 404, 405, 409, 422, 500], 'negativeTest' => ['tests/case-assignments.php', 'labor cannot access a case label']],
    ['endpoint' => 'case-clinical.php', 'methods' => ['GET', 'POST'], 'actions' => [], 'permissions' => [], 'roleHelpers' => ['hogcare_case_access (case-assignments-lib)' => ['cases.view_all', 'cases.view_assigned'], 'hogcare_clinical_case_predicate (Rollen: Station/Tierarzt schreiben, Labor nie)' => ['care.document', 'vet.document']], 'boundary' => 'tenant+case-assignment', 'errors' => [400, 401, 403, 404, 405, 409, 500], 'negativeTest' => ['tests/clinical.php', 'carer cannot $kind foreign entry']],
    ['endpoint' => 'case-contacts.php', 'methods' => ['DELETE', 'GET', 'PUT'], 'actions' => [], 'permissions' => [], 'roleHelpers' => ['hogcare_case_access (case-assignments-lib)' => ['cases.view_all', 'cases.view_assigned', 'finder.view']], 'boundary' => 'tenant+case', 'errors' => [400, 401, 403, 404, 405, 500], 'negativeTest' => ['tests/case-contacts.php', 'unassigned, labor, or cross-tenant case must be hidden']],
    ['endpoint' => 'case-history.php', 'methods' => ['GET', 'POST'], 'actions' => [], 'permissions' => [], 'roleHelpers' => ['hogcare_case_access (case-assignments-lib)' => ['cases.view_all', 'cases.view_assigned'], 'hogcare_history_case_predicate (Rollen: Station/Tierarzt/Zugewiesene schreiben, Labor nie)' => ['care.document', 'vet.document']], 'boundary' => 'tenant+case-assignment', 'errors' => [400, 401, 403, 404, 405, 409, 500], 'negativeTest' => ['tests/history-access.php', 'foreign/lab 404']],
    ['endpoint' => 'cases.php', 'methods' => ['POST'], 'actions' => [], 'permissions' => ['cases.create', 'finder.view'], 'roleHelpers' => [], 'boundary' => 'tenant+station', 'errors' => [400, 401, 403, 404, 405, 409, 500], 'negativeTest' => ['tests/cases.php', 'foreign station hidden']],
    ['endpoint' => 'clinical-lists.php', 'methods' => ['GET', 'POST'], 'actions' => [], 'permissions' => [], 'roleHelpers' => ['hogcare_clinical_can_manage (Rollen: admin/stationsleitung)' => []], 'boundary' => 'tenant', 'errors' => [400, 401, 403, 404, 405, 500], 'negativeTest' => ['tests/clinical.php', 'labor cannot manage clinical lists']],
    ['endpoint' => 'export.php', 'methods' => ['GET'], 'actions' => [], 'permissions' => ['export.run', 'finder.view'], 'roleHelpers' => [], 'boundary' => 'tenant', 'errors' => [401, 403, 404, 405, 422, 500], 'negativeTest' => ['tests/export.php', 'cross-tenant 404']],
    ['endpoint' => 'feeding-plan.php', 'methods' => ['GET', 'POST'], 'actions' => [], 'permissions' => ['cases.view_all', 'cases.view_assigned'], 'roleHelpers' => ['hogcare_case_access (case-assignments-lib)' => ['cases.view_all', 'cases.view_assigned']], 'boundary' => 'tenant+case-assignment', 'errors' => [400, 401, 403, 404, 405, 409, 500], 'negativeTest' => ['tests/feeding-plan.php', 'fremd/labor 404']],
    ['endpoint' => 'health.php', 'methods' => [], 'actions' => [], 'permissions' => [], 'roleHelpers' => [], 'boundary' => 'public', 'errors' => [], 'negativeTest' => ['tests/health.php', 'health failed']],
    ['endpoint' => 'invitation-accept.php', 'methods' => ['POST'], 'actions' => ['(default)', 'preview'], 'permissions' => [], 'roleHelpers' => ['Token + Rate-Limit (keine Permission)' => []], 'boundary' => 'token', 'errors' => [400, 404, 405, 409, 429, 500], 'negativeTest' => ['tests/invitations.php', 'alter link nicht annehmbar']],
    ['endpoint' => 'invitations.php', 'methods' => ['GET', 'POST'], 'actions' => ['create', 'revoke'], 'permissions' => ['members.invite'], 'roleHelpers' => [], 'boundary' => 'tenant', 'errors' => [400, 401, 403, 404, 405, 409, 429, 500], 'negativeTest' => ['tests/invitations.php', 'labor darf nicht einladen']],
    ['endpoint' => 'lab.php', 'methods' => ['GET', 'POST'], 'actions' => ['cancel', 'create', 'finding', 'receive', 'reject'], 'permissions' => ['samples.manage', 'samples.result', 'samples.submit', 'samples.view_pending'], 'roleHelpers' => [], 'boundary' => 'tenant+sample', 'errors' => [400, 401, 403, 404, 405, 409, 422, 500], 'negativeTest' => ['tests/lab.php', 'labor legt nie an']],
    ['endpoint' => 'login.php', 'methods' => ['POST'], 'actions' => [], 'permissions' => [], 'roleHelpers' => ['Credentials + Rate-Limit (keine Permission)' => []], 'boundary' => 'public-credentials', 'errors' => [400, 401, 405, 429, 500], 'negativeTest' => ['tests/auth.php', 'login throttled']],
    ['endpoint' => 'logout.php', 'methods' => ['POST'], 'actions' => [], 'permissions' => [], 'roleHelpers' => ['eigene Session (keine Permission)' => []], 'boundary' => 'own-session', 'errors' => [400, 401, 403, 405, 500], 'negativeTest' => ['tests/auth.php', 'revoked session rejected']],
    ['endpoint' => 'me.php', 'methods' => ['GET', 'POST'], 'actions' => [], 'permissions' => [], 'roleHelpers' => ['hogcare_current_session (aktive Mitgliedschaft)' => ['dashboard.view']], 'boundary' => 'own-session+tenant', 'errors' => [400, 401, 403, 404, 405, 422, 500], 'negativeTest' => ['tests/auth.php', 'revoked admin no permissions at all']],
    ['endpoint' => 'medication.php', 'methods' => ['GET', 'POST'], 'actions' => ['correct', 'event', 'grant', 'order', 'revise', 'revoke', 'stop'], 'permissions' => [], 'roleHelpers' => ['hogcare_case_access (case-assignments-lib)' => ['cases.view_all', 'cases.view_assigned'], 'Rollen-Check medication-lib (Station/Tierarzt anordnen, Paeppler nur geben)' => ['medication.order']], 'boundary' => 'tenant+case-assignment', 'errors' => [400, 401, 403, 404, 405, 409, 500], 'negativeTest' => ['tests/medication.php', 'hogcare_medication_get($db, 1, $labor, 1)']],
    ['endpoint' => 'members.php', 'methods' => ['GET', 'POST'], 'actions' => ['deactivate', 'offboard', 'password_reset_link', 'reactivate'], 'permissions' => [], 'roleHelpers' => ['hogcare_members_actor (Rollen: admin/stationsleitung)' => ['members.manage', 'roles.assign']], 'boundary' => 'tenant', 'errors' => [400, 401, 403, 404, 405, 409, 422, 500], 'negativeTest' => ['tests/members.php', 'hogcare_members_actor($db, 2, 1), 404']],
    ['endpoint' => 'password-reset.php', 'methods' => ['POST'], 'actions' => ['redeem', 'request'], 'permissions' => [], 'roleHelpers' => ['Token (keine Permission)' => []], 'boundary' => 'token', 'errors' => [400, 405, 422, 500], 'negativeTest' => ['tests/password-reset.php', 'cross tenant 404']],
    ['endpoint' => 'places.php', 'methods' => ['DELETE', 'GET', 'PATCH', 'POST'], 'actions' => [], 'permissions' => ['places.manage_all', 'places.manage_own', 'places.view_all', 'places.view_own'], 'roleHelpers' => [], 'boundary' => 'tenant+own', 'errors' => [400, 401, 403, 404, 405, 409, 422, 500], 'negativeTest' => ['tests/places.php', 'create for other forbidden']],
    ['endpoint' => 'retention.php', 'methods' => ['GET', 'POST'], 'actions' => [], 'permissions' => ['privacy.retention'], 'roleHelpers' => [], 'boundary' => 'tenant', 'errors' => [400, 401, 403, 404, 405, 422, 500], 'negativeTest' => ['tests/retention.php', 'labor 403']],
    ['endpoint' => 'shifts.php', 'methods' => ['GET', 'POST'], 'actions' => ['assign', 'create', 'deactivate', 'join', 'leave', 'remove', 'substitute', 'update'], 'permissions' => ['shifts.assign', 'shifts.manage', 'shifts.participate', 'shifts.view'], 'roleHelpers' => [], 'boundary' => 'tenant', 'errors' => [400, 401, 403, 404, 405, 409, 422, 500], 'negativeTest' => ['tests/shifts.php', 'cross-tenant station hidden']],
    ['endpoint' => 'stations.php', 'methods' => ['GET', 'PATCH', 'POST'], 'actions' => [], 'permissions' => ['stations.admin', 'stations.view'], 'roleHelpers' => ['kein Code-Check (Matrix-Reserve; Schreiben nur stations.admin)' => ['stations.manage']], 'boundary' => 'tenant', 'errors' => [400, 401, 403, 404, 405, 409, 422, 500], 'negativeTest' => ['tests/stations.php', 'cross-tenant update 404']],
    ['endpoint' => 'statistics.php', 'methods' => ['GET'], 'actions' => [], 'permissions' => ['statistics.view'], 'roleHelpers' => [], 'boundary' => 'tenant', 'errors' => [401, 403, 404, 405, 422, 500], 'negativeTest' => ['tests/statistics.php', 'labor 403']],
    ['endpoint' => 'tasks.php', 'methods' => ['GET'], 'actions' => [], 'permissions' => ['cases.view_all', 'cases.view_assigned'], 'roleHelpers' => ['kein Code-Check (Matrix-Reserve; keine Vergabe-Aktion)' => ['tasks.assign']], 'boundary' => 'tenant+case-assignment', 'errors' => [401, 403, 404, 405, 422, 500], 'negativeTest' => ['tests/tasks.php', 'DTO enthält keine Finder-Daten']],
    ['endpoint' => 'teams.php', 'methods' => ['GET', 'POST'], 'actions' => ['addMember', 'create', 'removeMember', 'rename', 'setActive', 'setMemberRole'], 'permissions' => ['cases.view_all', 'teams.manage', 'teams.view'], 'roleHelpers' => ['eigene Teammitgliedschaft (own-Join in hogcare_teams_list)' => ['teams.view_own']], 'boundary' => 'tenant+team', 'errors' => [400, 401, 403, 404, 405, 409, 422, 500], 'negativeTest' => ['tests/teams.php', 'Paeppler darf kein Team anlegen']],
];

// Geteilte Code-Quellen fuer Fehlercodes, die nicht als Literal in
// Endpoint/gleichnamiger Lib stehen. Jeder Eintrag nennt die Quelle
// und wird gegen den Code verifiziert (Anker-Aufruf im Endpoint,
// Code-Literal in der Quelldatei) – keine beliebigen Extras.
// Bootstrap-/Auth-Helper stehen in der Helper-Map im Scan unten:
// hogcare_db (bootstrap.php) -> 500, hogcare_request_data und
// hogcare_require_json_request (bootstrap.php) -> 400,
// hogcare_require_method(_any) (bootstrap.php) -> 405,
// hogcare_require_auth (auth-lib.php) -> 401,
// hogcare_require_csrf (auth-lib.php) -> 403.
$sharedErrorSources = [
    // invitation-accept nutzt die geteilte invitations-lib.php
    // (keine gleichnamige Lib); hogcare_accept_invitation wirft
    // HogcareInviteException mit 400/409/429, der Endpoint mappt
    // $e->status. 403 aus hogcare_invite_actor gehoert nur zum
    // invitations.php-Pfad und zaehlt hier nicht.
    'invitation-accept.php' => [
        ['file' => 'invitations-lib.php', 'anchor' => 'hogcare_accept_invitation', 'errors' => [400, 409, 429]],
    ],
];

// --- Scan: Endpoints, Methoden, Aktionen, Permissions, Fehlercodes ---
$matrixPermissions = [];
foreach (HOGCARE_PERMISSIONS as $grants) {
    foreach ($grants as $perm) { if ($perm !== '*') { $matrixPermissions[$perm] = true; } }
}
$apiDir = __DIR__ . '/../public/api';
$endpoints = [];
foreach (glob($apiDir . '/*.php') as $file) {
    $name = basename($file);
    if (str_ends_with($name, '-lib.php') || in_array($name, ['bootstrap.php', 'permissions-lib.php'], true)) { continue; }
    $src = (string)file_get_contents($file);
    // Aktionen/Permissions/Fehler koennen in der gleichnamigen Lib stehen.
    $lib = $apiDir . '/' . substr($name, 0, -4) . '-lib.php';
    $libSrc = is_file($lib) ? (string)file_get_contents($lib) : '';
    $scan = $src . $libSrc;
    preg_match_all("/'(GET|POST|PUT|PATCH|DELETE)'/", $src, $m);
    $methods = array_values(array_unique($m[1])); sort($methods);
    // Aktionen nur aus dem Request-Dispatcher: Endpoint-Datei plus
    // negierte Allowlist-Validierung in der Lib (medication/members,
    // wo die Lib die Request-Aktion validiert). Lib-interne Aliase
    // (z. B. teams add/remove/setRole hinter addMember/removeMember/
    // setMemberRole) sind keine API-Aktionen und zaehlen nicht.
    $actions = [];
    preg_match_all("/\\\$action === '([A-Za-z0-9_-]+)'/", $src, $m);
    $actions = array_merge($actions, $m[1]);
    preg_match_all("/action'\] \?\? null\) === '([A-Za-z0-9_-]+)'/", $src, $m);
    $actions = array_merge($actions, $m[1]);
    if (preg_match_all('/match \(\$action\) \{(.*?)\n    \};/s', $src, $blocks)) {
        foreach ($blocks[1] as $block) {
            preg_match_all("/^\s*'([A-Za-z0-9_-]+)' => (?:hogcare_|throw)/m", $block, $m);
            $actions = array_merge($actions, $m[1]);
        }
    }
    if (preg_match_all('/switch \(\$action\) \{(.*?)\n    \}/s', $src, $blocks)) {
        foreach ($blocks[1] as $block) {
            preg_match_all("/case '([A-Za-z0-9_-]+)':/", $block, $m);
            $actions = array_merge($actions, $m[1]);
        }
    }
    preg_match_all('/in_array\(\$action, \[(.*?)\]/s', $src, $lists);
    foreach ($lists[1] as $list) {
        preg_match_all("/'([A-Za-z0-9_-]+)'/", $list, $m);
        $actions = array_merge($actions, $m[1]);
    }
    // Lib-Dispatcher: nur die negierte Allowlist der Request-Aktion
    // (!in_array($action, [...], true) mit Fehlerpfad), keine
    // internen $action-Vergleiche oder Teil-Listen der Lib.
    preg_match_all('/!in_array\(\$action, \[(.*?)\], true\)/s', $libSrc, $lists);
    foreach ($lists[1] as $list) {
        preg_match_all("/'([A-Za-z0-9_-]+)'/", $list, $m);
        $actions = array_merge($actions, $m[1]);
    }
    // Default-Aktion: POST ohne action ist ein eigener Pfad statt
    // 'Ungueltige Aktion' (invitation-accept: Beitritt ohne action).
    $hasActionPreview = str_contains($src, "['action'] ?? null) ===");
    $rejectsInvalidAction = str_contains($src, 'Ungültige Aktion');
    if ($hasActionPreview && !$rejectsInvalidAction) {
        $actions[] = '(default)';
    }
    $actions = array_values(array_unique($actions)); sort($actions);
    // Permission-Literale aus dem Code sammeln (nicht aus der Matrix
    // ableiten): Literale in Permission-Pruefkontexten ( *_can(...),
    // $has(...), in_array(..., $permissions), *_write_actor(...),
    // $requiredPermission-Zuweisung). Eine neue Permission im Code,
    // die noch nicht in der zentralen Matrix steht, faellt hier auf;
    // eine neue Nutzung in einem bestehenden Endpoint muss in dessen
    // Inventar-Zeile auftauchen (Abgleich unten).
    $permissions = [];
    $permPatterns = [
        '/\b\w*_can\([^;]*?[\'"]([a-z]+\.[a-z_]+)[\'"]/s',
        '/\$has\([\'"]([a-z]+\.[a-z_]+)[\'"]\)/',
        '/in_array\([\'"]([a-z]+\.[a-z_]+)[\'"],\s*\$permissions/',
        '/\b\w*_write_actor\([^;]*?[\'"]([a-z]+\.[a-z_]+)[\'"]/s',
        '/\$requiredPermission\s*=[^;]*?[\'"]([a-z]+\.[a-z_]+)[\'"]/s',
        '/\$requiredPermission\s*=[^;]*?:\s*[\'"]([a-z]+\.[a-z_]+)[\'"]/s',
    ];
    foreach ($permPatterns as $pattern) {
        preg_match_all($pattern, $scan, $m);
        $permissions = array_merge($permissions, $m[1]);
    }
    $permissions = array_values(array_unique($permissions)); sort($permissions);
    foreach ($permissions as $perm) {
        pmAssert(isset($matrixPermissions[$perm]),
            "$name Permission $perm im Code, fehlt in zentraler Matrix (permissions-lib.php)");
    }
    // Fehlercode-Literale: hogcare_respond(..., NNN), Exception('...', NNN)
    // und mehrzeilige Hogcare*Exception-Throws (Nachricht kann
    // verkettet/mehrzeilig sein, Code ist das Zahlenargument).
    $errors = [];
    preg_match_all('/hogcare_respond\([^;]*?,\s*([45]\d\d)\)/s', $scan, $m);
    $errors = array_merge($errors, array_map('intval', $m[1]));
    preg_match_all("/Exception\('[^']*',\s*([45]\d\d)\)/", $scan, $m);
    $errors = array_merge($errors, array_map('intval', $m[1]));
    if (preg_match_all('/new Hogcare\w+Exception\((.*?)\)\s*[,;]/s', $scan, $throws)) {
        foreach ($throws[1] as $args) {
            preg_match_all('/,\s*([45]\d\d)\b/', $args, $m);
            $errors = array_merge($errors, array_map('intval', $m[1]));
        }
    }
    // Geteilte Helper (bootstrap.php/auth-lib.php), nur Aufrufe im
    // Endpoint selbst: hogcare_db 500 (DB nicht konfiguriert/
    // erreichbar), hogcare_request_data 400 (ungueltiges JSON),
    // require_json 400, require_method(_any) 405, require_auth
    // 401, require_csrf 403.
    foreach (['hogcare_db' => 500, 'hogcare_request_data' => 400,
              'hogcare_require_method_any' => 405, 'hogcare_require_method' => 405,
              'hogcare_require_json_request' => 400,
              'hogcare_require_auth' => 401, 'hogcare_require_csrf' => 403] as $helper => $code) {
        if (str_contains($src, $helper . '(')) { $errors[] = $code; }
    }
    // Explizit modellierte geteilte Libs (siehe $sharedErrorSources):
    // Anker muss im Endpoint aufgerufen werden und jeder Code als
    // Exception-Literal in der Quelldatei stehen.
    foreach ($sharedErrorSources[$name] ?? [] as $source) {
        pmAssert(str_contains($src, $source['anchor'] . '('),
            "$name geteilte Fehlerquelle {$source['file']}: Anker {$source['anchor']} wird nicht aufgerufen");
        $sourcePath = $apiDir . '/' . $source['file'];
        pmAssert(is_file($sourcePath), "$name geteilte Fehlerquelle fehlt: {$source['file']}");
        $sourceCode = (string)file_get_contents($sourcePath);
        pmAssert(str_contains($sourceCode, 'function ' . $source['anchor'] . '('),
            "$name geteilte Fehlerquelle {$source['file']}: Funktion {$source['anchor']} fehlt");
        foreach ($source['errors'] as $code) {
            pmAssert(preg_match('/Exception\([^;]*?,\s*' . $code . '\b/s', $sourceCode) === 1,
                "$name geteilte Fehlerquelle {$source['file']}: Code $code steht dort nicht als Exception-Literal");
            $errors[] = $code;
        }
    }
    $errors = array_values(array_unique($errors)); sort($errors);
    $endpoints[$name] = ['methods' => $methods, 'actions' => $actions,
        'permissions' => $permissions, 'errors' => $errors];
}
ksort($endpoints);

// Auch geteilte Libs (auth-lib, bootstrap, fremde *-lib) duerfen keine
// Permission pruefen, die nicht in der zentralen Matrix steht.
foreach (glob($apiDir . '/*.php') as $file) {
    if (basename($file) === 'permissions-lib.php') { continue; }
    $code = (string)file_get_contents($file);
    foreach (['/\b\w*_can\([^;]*?[\'"]([a-z]+\.[a-z_]+)[\'"]/s',
              '/\$has\([\'"]([a-z]+\.[a-z_]+)[\'"]\)/',
              '/in_array\([\'"]([a-z]+\.[a-z_]+)[\'"],\s*\$permissions/',
              '/\b\w*_write_actor\([^;]*?[\'"]([a-z]+\.[a-z_]+)[\'"]/s'] as $pattern) {
        preg_match_all($pattern, $code, $m);
        foreach (array_unique($m[1]) as $perm) {
            pmAssert(isset($matrixPermissions[$perm]),
                basename($file) . " Permission $perm im Code, fehlt in zentraler Matrix");
        }
    }
}

// --- Abgleich Inventar <-> Code ---
$byEndpoint = [];
foreach ($inventory as $row) {
    pmAssert(!isset($byEndpoint[$row['endpoint']]), 'doppelte Matrix-Zeile ' . $row['endpoint']);
    $byEndpoint[$row['endpoint']] = $row;
}
pmAssert(array_keys($byEndpoint) === array_keys($endpoints),
    'Endpoint-Inventar unvollstaendig: Matrix [' . implode(',', array_keys($byEndpoint))
    . '] vs. Code [' . implode(',', array_keys($endpoints)) . ']');
$docs = (string)file_get_contents(__DIR__ . '/../docs/funktionen.md');
foreach ($endpoints as $name => $found) {
    $row = $byEndpoint[$name];
    foreach (['methods', 'actions', 'permissions'] as $field) {
        $listed = $row[$field]; sort($listed);
        pmAssert($listed === $found[$field],
            "$name $field: Matrix [" . implode(',', $listed) . '] vs. Code ['
            . implode(',', $found[$field]) . ']');
    }
    // Fehlercodes zweiseitig: Die Zeile muss exakt die Menge der
    // emittierbaren Codes sein (Endpoint + gleichnamige Lib +
    // geteilte Helper/Libs oben). Ein neuer Code ohne Zeile und ein
    // veralteter Code in der Zeile (z. B. 500 ohne Quelle) fallen
    // beide auf.
    $listedErrors = $row['errors']; sort($listedErrors);
    pmAssert($listedErrors === $found['errors'],
        "$name Fehlercodes: Matrix [" . implode(',', $listedErrors)
        . '] vs. emittierbar [' . implode(',', $found['errors']) . ']'
        . ' (fehlt in Matrix: [' . implode(',', array_diff($found['errors'], $listedErrors)) . ']'
        . ', veraltet in Matrix: [' . implode(',', array_diff($listedErrors, $found['errors'])) . '])');
    pmAssert($row['boundary'] !== '', "$name Objektgrenze fehlt");
    foreach ($row['errors'] as $code) {
        pmAssert(in_array($code, [400, 401, 403, 404, 405, 409, 422, 429, 500], true),
            "$name unbekannter Fehlercode $code");
    }
    $helperPerms = array_merge([], ...array_values($row['roleHelpers'] ?: [[]]));
    if ($row['permissions'] !== [] || $helperPerms !== []) {
        pmAssert(in_array(403, $row['errors'], true) || in_array(404, $row['errors'], true),
            "$name ohne Negativ-Fehlercode 403/404");
    }
    // Negativtest: echte Assertion in einer anderen Testdatei,
    // keine Selbstreferenz auf diese Datei.
    [$testFile, $needle] = $row['negativeTest'];
    pmAssert($testFile !== 'tests/permission-matrix.php',
        "$name Negativtest darf keine Selbstreferenz sein");
    $path = __DIR__ . '/../' . $testFile;
    pmAssert(is_file($path), "$name Negativtest-Datei fehlt: $testFile");
    // Assertion kann mehrzeilig sein: Needle in der Assertion-Zeile
    // oder in den folgenden Zeilen desselben Aufrufs.
    $onAssertionLine = false;
    $lines = file($path);
    foreach ($lines as $i => $line) {
        if (!preg_match('/assert|Assert|expect|Expect|check\(|medThrows|membersError|fwrite/', $line)) {
            continue;
        }
        for ($j = $i; $j < min($i + 6, count($lines)); $j++) {
            if (str_contains($lines[$j], $needle)) { $onAssertionLine = true; break 2; }
        }
    }
    pmAssert($onAssertionLine,
        "$name Negativtest-Referenz '$needle' ist keine Assertion in $testFile");
    // Doku-Drift: die komplette Tabellenzeile (alle Spalten:
    // Methoden, Aktionen, Permissions, Rollen-Helper, Objektgrenze,
    // Fehlercodes, Negativtest) muss exakt dem Inventar entsprechen.
    $docLine = '';
    foreach (explode("\n", $docs) as $line) {
        if (str_contains($line, "`$name`")) { $docLine = trim($line); break; }
    }
    pmAssert($docLine !== '', "$name fehlt in docs/funktionen.md");
    $cell = static fn(array $values): string => $values === [] ? '–' : implode(', ', $values);
    $helpers = [];
    foreach ($row['roleHelpers'] as $helper => $perms) {
        $helpers[] = $perms === [] ? $helper : $helper . ' → ' . implode(', ', $perms);
    }
    $expectedDocLine = '| `' . $name . '` | ' . $cell($row['methods'])
        . ' | ' . $cell($row['actions']) . ' | ' . $cell($row['permissions'])
        . ' | ' . ($helpers === [] ? '–' : implode('; ', $helpers))
        . ' | ' . $row['boundary'] . ' | ' . $cell($row['errors'])
        . ' | `' . $row['negativeTest'][0] . '` |';
    pmAssert($docLine === $expectedDocLine,
        "$name Doku-Zeile driftet vom Inventar:\n  Doku:     $docLine\n  Inventar: $expectedDocLine");
}

// --- Permissions: globale Abdeckung aller Matrix-Permissions ---
// Abgedeckt ist eine Permission durch ein Code-Literal in einer Zeile
// oder durch eine ausdruecklich als Rollen-Helper gekennzeichnete
// Zuordnung (keine behauptete Permission-Pruefung).
$inventoried = [];
foreach ($inventory as $row) {
    foreach ($row['permissions'] as $perm) {
        pmAssert(isset($matrixPermissions[$perm]), "Matrix-Permission $perm existiert nicht ({$row['endpoint']})");
        $inventoried[$perm] = true;
    }
    foreach ($row['roleHelpers'] as $helper => $perms) {
        pmAssert($helper !== '', "Rollen-Helper ohne Bezeichnung ({$row['endpoint']})");
        foreach ($perms as $perm) {
            pmAssert(isset($matrixPermissions[$perm]),
                "Rollen-Helper-Permission $perm existiert nicht ({$row['endpoint']}: $helper)");
            $inventoried[$perm] = true;
        }
    }
}
$missing = array_diff(array_keys($matrixPermissions), array_keys($inventoried));
pmAssert($missing === [], 'Permissions ohne Matrix-Zeile: ' . implode(',', $missing));
// Rollen je Permission kommen aus der Matrix (Admin via '*'), Labor-Grenzen:
foreach (array_keys($matrixPermissions) as $perm) {
    pmAssert(hogcare_role_can('admin', $perm), "admin muss $perm koennen (eigener Tenant)");
}
pmAssert(!hogcare_role_can('labor', 'finder.view'), 'labor nie finder.view');
pmAssert(!hogcare_role_can('labor', 'medication.order'), 'labor kein medication.order');
pmAssert(!hogcare_role_can('labor', 'care.document'), 'labor kein care.document');
pmAssert(!hogcare_role_can('labor', 'cases.view_all'), 'labor keine klinischen Listen/Faelle');
// Fail-closed: leere/unbekannte Rolle, Legacy role_key, Cross-Tenant-Admin.
pmAssert(hogcare_permissions_for_roles([]) === [], 'fail-closed leere Rolle');
pmAssert(hogcare_permissions_for_roles(['gibtsnicht']) === [], 'fail-closed unbekannte Rolle');
if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY)');
    $db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, is_active INTEGER)');
    $db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, role_key TEXT, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT)');
    $db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)');
    $db->exec('INSERT INTO tenants VALUES (1),(2)');
    $db->exec('INSERT INTO users VALUES (1,1),(2,1)');
    // Admin nur im eigenen Tenant; Legacy role_key='admin' ohne Rollen: nichts.
    $db->exec("INSERT INTO tenant_memberships VALUES (1,1,1,'member',1,NULL,NULL),(2,1,2,'admin',1,NULL,NULL)");
    $db->exec("INSERT INTO membership_roles VALUES (1,'admin')");
    pmAssert(hogcare_can($db, 1, 1, 'export.run'), 'admin eigener Tenant');
    pmAssert(!hogcare_can($db, 1, 2, 'export.run'), 'admin Cross-Tenant 404-Grenze');
    pmAssert(!hogcare_can($db, 1, 2, 'dashboard.view'), 'admin Cross-Tenant kein Dashboard');
    pmAssert(!hogcare_can($db, 2, 1, 'export.run'), 'legacy role_key keine Rechte');
    pmAssert(!hogcare_can($db, 2, 1, 'dashboard.view'), 'legacy role_key kein Dashboard');
}
echo 'permission matrix tests ok (' . count($inventory) . ' endpoints, '
    . count($matrixPermissions) . " permissions)\n";
