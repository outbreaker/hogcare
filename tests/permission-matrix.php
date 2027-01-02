<?php
declare(strict_types=1);
/**
 * Matrix-Inventar/Test-Harness (Issue #16, Rest-Slice).
 * Inventarisiert jeden API-Endpoint mit Methoden, Aktionen,
 * tatsaechlich im Code (Endpoint + gleichnamige Lib) geprueften
 * Permission-Literalen, Rollen-Helper-Zuordnungen (ausdruecklich
 * keine Permission-Pruefung), Objektgrenze, Fehlercodes und
 * Negativtest-Referenz. Zusaetzlich wird die transitive
 * Include-Huelle (require/include in Endpoint und Libs) je
 * Endpoint inventarisiert: Permission-Literale und
 * Fehlercode-Literale aus direkten/transitiven Abhaengigkeiten
 * stehen als eigene Abhaengigkeits-Felder in der Zeile (keine
 * Behauptung, der Endpoint pruefe sie direkt; so bleibt Drift in
 * geteilten Libs wie case-assignments-lib jeder einbindenden
 * Zeile zugeordnet). Der Test scannt public/api/*.php und
 * schlaegt fehl, wenn ein neuer Endpoint, eine neue Aktion (nur
 * Request-Dispatcher, keine Lib-internen Aliase) oder Methode,
 * eine Permission-Nutzung ohne Eintrag in der zentralen Matrix
 * oder ohne Inventar-Zeile, ein Fehlercode ohne Matrix-Zeile oder
 * ein veralteter Fehlercode in der Zeile (zweiseitiger Abgleich
 * gegen alle emittierbaren Codes inkl. explizit modellierter
 * geteilter Code-Quellen), eine nicht aufloesbare Include-
 * Abhaengigkeit oder eine von der Doku-Tabelle abweichende Zeile
 * auftaucht, eine Matrix-Permission nicht abgedeckt ist oder die
 * Negativtest-Referenz keine ueberpruefbare Negativ-Assertion
 * (Fehler-Erwartung mit Callable+Status/Exception oder Assertion
 * eines negativen Zustands) ist.
 * Keine Rechte-/Verhaltensänderung.
 */
require_once __DIR__ . '/../public/api/permissions-lib.php';
function pmAssert(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }

/** Permission-Literale in Pruefkontexten (nicht aus der Matrix abgeleitet). */
function pmPermissionLiterals(string $scan): array {
    $permissions = [];
    foreach ([
        '/\b\w*_can\([^;]*?[\'"]([a-z]+\.[a-z_]+)[\'"]/s',
        '/\$has\([\'"]([a-z]+\.[a-z_]+)[\'"]\)/',
        '/in_array\([\'"]([a-z]+\.[a-z_]+)[\'"],\s*\$permissions/',
        '/\b\w*_write_actor\([^;]*?[\'"]([a-z]+\.[a-z_]+)[\'"]/s',
        '/\$requiredPermission\s*=[^;]*?[\'"]([a-z]+\.[a-z_]+)[\'"]/s',
        '/\$requiredPermission\s*=[^;]*?:\s*[\'"]([a-z]+\.[a-z_]+)[\'"]/s',
    ] as $pattern) {
        preg_match_all($pattern, $scan, $m);
        $permissions = array_merge($permissions, $m[1]);
    }
    $permissions = array_values(array_unique($permissions)); sort($permissions);
    return $permissions;
}

/** Fehlercode-Literale: hogcare_respond(..., NNN), Exception('...', NNN), Hogcare*Exception. */
function pmErrorLiterals(string $scan): array {
    $errors = [];
    preg_match_all('/hogcare_respond\([^;]*?,\s*([45]\d\d)\)/s', $scan, $m);
    $errors = array_merge($errors, array_map('intval', $m[1]));
    preg_match_all('/http_response_code\(([45]\d\d)\)/', $scan, $m);
    $errors = array_merge($errors, array_map('intval', $m[1]));
    preg_match_all("/Exception\('[^']*',\s*([45]\d\d)\)/", $scan, $m);
    $errors = array_merge($errors, array_map('intval', $m[1]));
    if (preg_match_all('/new Hogcare\w+Exception\((.*?)\)\s*[,;]/s', $scan, $throws)) {
        foreach ($throws[1] as $args) {
            preg_match_all('/,\s*([45]\d\d)\b/', $args, $m);
            $errors = array_merge($errors, array_map('intval', $m[1]));
        }
    }
    $errors = array_values(array_unique($errors)); sort($errors);
    return $errors;
}

/**
 * Negativtest-Referenz an ueberpruefbare Assertion/Call-Struktur
 * binden: Die Referenz muss in einer einzelnen Anweisung stehen,
 * die erkennbar einen negativen Zustand/Fehler behauptet –
 * Fehler-Erwartungs-Helper mit Callable und Status/Exception,
 * Assertion mit Negation/Null-/Status-/Meldungsvergleich,
 * assert*(false)-Sentinel im try mit Catch-Assertion,
 * Ausnahme-Variable aus dem Catch oder Guard mit exit(1).
 * Triviale assertTrue(true)/fwrite/Diagnose reichen nicht,
 * Kommentare zaehlen nicht.
 */
function pmNegativeAssertion(string $source, string $needle): bool {
    $tokens = token_get_all($source);
    $offsets = []; $pos = 0;
    foreach ($tokens as $i => $token) {
        $offsets[$i] = $pos;
        $pos += strlen(is_array($token) ? $token[1] : $token);
    }
    $offset = 0;
    while (($at = strpos($source, $needle, $offset)) !== false) {
        $offset = $at + 1;
        $idx = null;
        foreach ($tokens as $i => $token) {
            $len = strlen(is_array($token) ? $token[1] : $token);
            if ($at >= $offsets[$i] && $at < $offsets[$i] + $len) { $idx = $i; break; }
        }
        if ($idx === null) { continue; }
        $token = $tokens[$idx];
        if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) { continue; }
        $start = 0;
        for ($i = $idx - 1; $i >= 0; $i--) {
            if (in_array($tokens[$i], [';', '{', '}'], true)) { $start = $offsets[$i] + 1; break; }
        }
        $end = strlen($source);
        for ($i = $idx; $i < count($tokens); $i++) {
            if ($tokens[$i] === ';') { $end = $offsets[$i] + 1; break; }
        }
        $stmt = trim((string)preg_replace('/\s+/', ' ', substr($source, $start, $end - $start)));
        $before = substr($source, max(0, $start - 1200), min(1200, $start));
        $after = substr($source, $end, 800);
        // Fehler-Erwartung: Helper mit Callable + Status/Exception.
        if (preg_match('/\b(?:expect\w*(?:Error|Status)|assert\w*Error|medThrows|membersError)\s*\(/', $stmt)
            && preg_match('/\b(?:static\s+)?fn\s*\(/', $stmt)
            && preg_match('/,\s*[45]\d\d\b|Exception::class/', $stmt)) {
            return true;
        }
        // Guard: if (negativer Zustand) { fwrite(...); exit(1); }
        if (str_starts_with($stmt, 'fwrite(')
            && preg_match('/if\s*\([^)]*(?:!==|=== null|empty\()/', $before)
            && str_contains($after, 'exit(1)')) {
            return true;
        }
        if (!preg_match('/\b(assert\w*|check|\w*Assert)\s*\(/', $stmt, $cm)) { continue; }
        // Erstes Argument (Komma auf Klammertiefe 1).
        $open = strpos($stmt, '(', (int)strpos($stmt, $cm[0]));
        $depth = 0; $firstArg = substr($stmt, $open + 1);
        for ($i = $open; $i < strlen($stmt); $i++) {
            if ($stmt[$i] === '(') { $depth++; }
            if ($stmt[$i] === ')') { $depth--; }
            if ($stmt[$i] === ',' && $depth === 1) { $firstArg = substr($stmt, $open + 1, $i - $open - 1); break; }
        }
        $firstArg = trim($firstArg);
        if (in_array($firstArg, ['true', '1'], true)) { continue; }
        // Sentinel im try: assert*(false, ...) + Catch-Assertion.
        if ($firstArg === 'false'
            && str_contains($before, 'try')
            && preg_match('/catch\b.*?->(?:status|getMessage\(\))\s*===/s', $after)) {
            return true;
        }
        // Ausnahme-Variable: $threw aus Catch-Vergleich behauptet.
        if (preg_match('/^\$(\w+)$/', $firstArg, $vm)
            && preg_match('/catch\b.*?\$' . $vm[1] . '\s*=.*?->(?:status|getMessage\(\))\s*===/s', $before)) {
            return true;
        }
        // Negativer Zustand direkt in der Assertion.
        if (str_starts_with($firstArg, '!')
            || str_contains($firstArg, '!isset(')
            || str_contains($firstArg, '!str_contains(')
            || preg_match('/===\s*(?:(?:null|false|0)\b|\[\])/', $firstArg)
            || preg_match('/->status\s*===\s*[45]\d\d\b/', $firstArg)
            || preg_match('/getMessage\(\)\s*===/', $firstArg)
            || str_starts_with($firstArg, 'empty(')) {
            return true;
        }
    }
    return false;
}

$inventory = [
    ['endpoint' => 'audit.php', 'methods' => ['GET'], 'actions' => [], 'permissions' => ['audit.view'], 'roleHelpers' => [], 'boundary' => 'tenant', 'errors' => [401, 403, 404, 405, 422, 500], 'dependencies' => ['audit-lib.php', 'audit.php', 'auth-lib.php', 'bootstrap.php', 'permissions-lib.php'], 'dependencyPermissions' => ['members.invite'], 'dependencyErrors' => [400, 401, 403, 405, 500], 'negativeTest' => ['tests/audit-read.php', 'cross tenant 404']],
    ['endpoint' => 'branding.php', 'methods' => ['GET', 'POST'], 'actions' => [], 'permissions' => ['branding.manage'], 'roleHelpers' => [], 'boundary' => 'tenant', 'errors' => [400, 401, 403, 404, 405, 422, 500], 'dependencies' => ['auth-lib.php', 'bootstrap.php', 'branding-lib.php', 'branding.php', 'permissions-lib.php'], 'dependencyPermissions' => ['members.invite'], 'dependencyErrors' => [400, 401, 403, 405, 500], 'negativeTest' => ['tests/branding-admin.php', 'labor 403']],
    ['endpoint' => 'case-alerts.php', 'methods' => ['GET', 'POST'], 'actions' => ['create', 'decide', 'edit', 'markRead', 'markReadForAll', 'markUnread', 'withdraw'], 'permissions' => ['cases.view_all', 'cases.view_assigned'], 'roleHelpers' => ['hogcare_case_access (case-assignments-lib)' => ['cases.view_all', 'cases.view_assigned', 'finder.view']], 'boundary' => 'tenant+case-assignment', 'errors' => [400, 401, 403, 404, 405, 409, 422, 500], 'dependencies' => ['auth-lib.php', 'bootstrap.php', 'case-alerts-lib.php', 'case-alerts.php', 'case-assignments-lib.php', 'case-contacts-lib.php', 'cases-lib.php', 'permissions-lib.php', 'places-lib.php'], 'dependencyPermissions' => ['cases.assign', 'cases.close', 'cases.reopen', 'cases.create', 'cases.edit_master_data', 'cases.view_all', 'cases.view_assigned', 'finder.view', 'members.invite', 'places.manage_all', 'places.manage_own', 'samples.result', 'samples.view_pending'], 'dependencyErrors' => [400, 401, 403, 404, 405, 409, 422, 500], 'negativeTest' => ['tests/case-alerts.php', 'labor melden 404']],
    ['endpoint' => 'case-assignments.php', 'methods' => ['GET', 'POST'], 'actions' => ['assign', 'close', 'createVeterinarian', 'decline', 'markRelease', 'reopen', 'rollbackMasterData', 'searchCases', 'unassign', 'updateMasterData'], 'permissions' => ['cases.assign', 'cases.close', 'cases.reopen', 'cases.edit_master_data', 'cases.view_all', 'cases.view_assigned', 'finder.view', 'samples.result', 'samples.view_pending'], 'roleHelpers' => [], 'boundary' => 'tenant+case-assignment', 'errors' => [400, 401, 403, 404, 405, 409, 422, 500], 'dependencies' => ['auth-lib.php', 'bootstrap.php', 'case-assignments-lib.php', 'case-assignments.php', 'case-contacts-lib.php', 'cases-lib.php', 'permissions-lib.php', 'places-lib.php'], 'dependencyPermissions' => ['cases.create', 'cases.edit_master_data', 'finder.view', 'members.invite', 'places.manage_all', 'places.manage_own'], 'dependencyErrors' => [400, 401, 403, 404, 405, 409, 422, 500], 'negativeTest' => ['tests/case-assignments.php', 'labor cannot access a case label']],
    ['endpoint' => 'case-attachments.php', 'methods' => ['GET', 'POST'], 'actions' => [], 'permissions' => [], 'roleHelpers' => ['hogcare_case_access (case-assignments-lib)' => ['cases.view_all', 'cases.view_assigned']], 'boundary' => 'tenant+case-assignment', 'errors' => [400, 401, 403, 404, 405, 409, 413, 422, 500], 'dependencies' => ['auth-lib.php', 'bootstrap.php', 'case-assignments-lib.php', 'case-attachments-lib.php', 'case-attachments.php', 'case-contacts-lib.php', 'cases-lib.php', 'permissions-lib.php', 'places-lib.php'], 'dependencyPermissions' => ['cases.assign', 'cases.close', 'cases.reopen', 'cases.create', 'cases.edit_master_data', 'cases.view_all', 'cases.view_assigned', 'finder.view', 'members.invite', 'places.manage_all', 'places.manage_own', 'samples.result', 'samples.view_pending'], 'dependencyErrors' => [400, 401, 403, 404, 405, 409, 422, 500], 'negativeTest' => ['tests/case-attachments.php', 'typ 422']],
    ['endpoint' => 'case-clinical.php', 'methods' => ['GET', 'POST'], 'actions' => [], 'permissions' => ['care.document', 'vet.document'], 'roleHelpers' => ['hogcare_case_access (case-assignments-lib)' => ['cases.view_all', 'cases.view_assigned'], 'hogcare_clinical_case_predicate (Rollen: Station/Tierarzt schreiben, Labor nie)' => ['vet.document']], 'boundary' => 'tenant+case-assignment', 'errors' => [400, 401, 403, 404, 405, 409, 500], 'dependencies' => ['auth-lib.php', 'bootstrap.php', 'case-assignments-lib.php', 'case-clinical-lib.php', 'case-clinical.php', 'case-contacts-lib.php', 'cases-lib.php', 'clinical-lists-lib.php', 'permissions-lib.php', 'places-lib.php'], 'dependencyPermissions' => ['cases.assign', 'cases.close', 'cases.reopen', 'cases.create', 'cases.edit_master_data', 'cases.view_all', 'cases.view_assigned', 'finder.view', 'members.invite', 'places.manage_all', 'places.manage_own', 'samples.result', 'samples.view_pending'], 'dependencyErrors' => [400, 401, 403, 404, 405, 409, 422, 500], 'negativeTest' => ['tests/clinical.php', 'carer cannot $kind foreign entry']],
    ['endpoint' => 'case-contacts.php', 'methods' => ['DELETE', 'PUT'], 'actions' => [], 'permissions' => ['cases.edit_master_data', 'finder.view'], 'roleHelpers' => ['hogcare_case_access (case-assignments-lib)' => ['cases.view_all', 'cases.view_assigned', 'finder.view']], 'boundary' => 'tenant+case', 'errors' => [400, 401, 403, 404, 405, 409, 422, 500], 'dependencies' => ['auth-lib.php', 'bootstrap.php', 'case-assignments-lib.php', 'case-contacts-lib.php', 'case-contacts.php', 'cases-lib.php', 'permissions-lib.php', 'places-lib.php'], 'dependencyPermissions' => ['cases.assign', 'cases.close', 'cases.reopen', 'cases.create', 'cases.edit_master_data', 'cases.view_all', 'cases.view_assigned', 'finder.view', 'members.invite', 'places.manage_all', 'places.manage_own', 'samples.result', 'samples.view_pending'], 'dependencyErrors' => [400, 401, 403, 404, 405, 409, 422, 500], 'negativeTest' => ['tests/case-contacts.php', 'unassigned, labor, or cross-tenant case must be hidden']],
    ['endpoint' => 'case-history.php', 'methods' => ['GET', 'POST'], 'actions' => [], 'permissions' => ['care.document', 'vet.document'], 'roleHelpers' => ['hogcare_case_access (case-assignments-lib)' => ['cases.view_all', 'cases.view_assigned'], 'hogcare_history_case_predicate (Rollen: Station/Tierarzt/Zugewiesene schreiben, Labor nie)' => ['vet.document']], 'boundary' => 'tenant+case-assignment', 'errors' => [400, 401, 403, 404, 405, 409, 500], 'dependencies' => ['auth-lib.php', 'bootstrap.php', 'case-assignments-lib.php', 'case-contacts-lib.php', 'case-history-lib.php', 'case-history.php', 'cases-lib.php', 'permissions-lib.php', 'places-lib.php'], 'dependencyPermissions' => ['cases.assign', 'cases.close', 'cases.reopen', 'cases.create', 'cases.edit_master_data', 'cases.view_all', 'cases.view_assigned', 'finder.view', 'members.invite', 'places.manage_all', 'places.manage_own', 'samples.result', 'samples.view_pending'], 'dependencyErrors' => [400, 401, 403, 404, 405, 409, 422, 500], 'negativeTest' => ['tests/history-access.php', 'foreign/lab 404']],
    ['endpoint' => 'cases.php', 'methods' => ['POST'], 'actions' => [], 'permissions' => ['cases.create', 'finder.view'], 'roleHelpers' => [], 'boundary' => 'tenant+station', 'errors' => [400, 401, 403, 404, 405, 409, 422, 500], 'dependencies' => ['auth-lib.php', 'bootstrap.php', 'case-contacts-lib.php', 'cases-lib.php', 'cases.php', 'permissions-lib.php'], 'dependencyPermissions' => ['cases.edit_master_data', 'finder.view', 'members.invite'], 'dependencyErrors' => [400, 401, 403, 405, 500], 'negativeTest' => ['tests/cases.php', 'foreign station hidden']],
    ['endpoint' => 'clinical-lists.php', 'methods' => ['GET', 'POST'], 'actions' => [], 'permissions' => [], 'roleHelpers' => ['hogcare_clinical_can_manage (Rollen: admin/stationsleitung)' => []], 'boundary' => 'tenant', 'errors' => [400, 401, 403, 404, 405, 500], 'dependencies' => ['auth-lib.php', 'bootstrap.php', 'clinical-lists-lib.php', 'clinical-lists.php', 'permissions-lib.php'], 'dependencyPermissions' => ['members.invite'], 'dependencyErrors' => [400, 401, 403, 405, 500], 'negativeTest' => ['tests/clinical.php', 'labor cannot manage clinical lists']],
    ['endpoint' => 'export.php', 'methods' => ['GET'], 'actions' => [], 'permissions' => ['export.run', 'finder.view'], 'roleHelpers' => [], 'boundary' => 'tenant', 'errors' => [401, 403, 404, 405, 422, 500], 'dependencies' => ['auth-lib.php', 'bootstrap.php', 'case-contacts-lib.php', 'export-lib.php', 'export.php', 'permissions-lib.php'], 'dependencyPermissions' => ['cases.edit_master_data', 'finder.view', 'members.invite'], 'dependencyErrors' => [400, 401, 403, 405, 500], 'negativeTest' => ['tests/export.php', 'cross-tenant 404']],
    ['endpoint' => 'feeding-plan.php', 'methods' => ['GET', 'POST'], 'actions' => [], 'permissions' => ['cases.view_all', 'cases.view_assigned'], 'roleHelpers' => ['hogcare_case_access (case-assignments-lib)' => ['cases.view_all', 'cases.view_assigned']], 'boundary' => 'tenant+case-assignment', 'errors' => [400, 401, 403, 404, 405, 409, 500], 'dependencies' => ['auth-lib.php', 'bootstrap.php', 'case-assignments-lib.php', 'case-contacts-lib.php', 'cases-lib.php', 'feeding-plan-lib.php', 'feeding-plan.php', 'permissions-lib.php', 'places-lib.php'], 'dependencyPermissions' => ['cases.assign', 'cases.close', 'cases.reopen', 'cases.create', 'cases.edit_master_data', 'cases.view_all', 'cases.view_assigned', 'finder.view', 'members.invite', 'places.manage_all', 'places.manage_own', 'samples.result', 'samples.view_pending'], 'dependencyErrors' => [400, 401, 403, 404, 405, 409, 422, 500], 'negativeTest' => ['tests/feeding-plan.php', 'fremd/labor 404']],
    ['endpoint' => 'health.php', 'methods' => [], 'actions' => [], 'permissions' => [], 'roleHelpers' => [], 'boundary' => 'public', 'errors' => [], 'dependencies' => ['health.php'], 'dependencyPermissions' => [], 'dependencyErrors' => [], 'negativeTest' => ['tests/health.php', 'health failed']],
    ['endpoint' => 'invitation-accept.php', 'methods' => ['POST'], 'actions' => ['(default)', 'preview'], 'permissions' => [], 'roleHelpers' => ['Token + Rate-Limit (keine Permission)' => []], 'boundary' => 'token', 'errors' => [400, 404, 405, 409, 429, 500], 'dependencies' => ['auth-lib.php', 'bootstrap.php', 'invitation-accept.php', 'invitations-lib.php', 'permissions-lib.php'], 'dependencyPermissions' => ['members.invite', 'roles.assign'], 'dependencyErrors' => [400, 401, 403, 404, 405, 409, 429, 500], 'negativeTest' => ['tests/invitations.php', 'alter link nicht annehmbar']],
    ['endpoint' => 'invitations.php', 'methods' => ['GET', 'POST'], 'actions' => ['create', 'revoke'], 'permissions' => ['members.invite', 'roles.assign'], 'roleHelpers' => [], 'boundary' => 'tenant', 'errors' => [400, 401, 403, 404, 405, 409, 429, 500], 'dependencies' => ['auth-lib.php', 'bootstrap.php', 'invitations-lib.php', 'invitations.php', 'permissions-lib.php'], 'dependencyPermissions' => ['members.invite'], 'dependencyErrors' => [400, 401, 403, 405, 500], 'negativeTest' => ['tests/invitations.php', 'labor darf nicht einladen']],
    ['endpoint' => 'known-contacts.php', 'methods' => ['GET', 'POST'], 'actions' => [], 'permissions' => ['finder.view'], 'roleHelpers' => ['hogcare_case_access (case-assignments-lib)' => ['cases.view_all', 'cases.view_assigned', 'finder.view']], 'boundary' => 'tenant+case-assignment', 'errors' => [400, 401, 403, 404, 405, 409, 422, 500], 'dependencies' => ['auth-lib.php', 'bootstrap.php', 'case-assignments-lib.php', 'case-contacts-lib.php', 'cases-lib.php', 'known-contacts-lib.php', 'known-contacts.php', 'permissions-lib.php', 'places-lib.php'], 'dependencyPermissions' => ['cases.assign', 'cases.close', 'cases.reopen', 'cases.create', 'cases.edit_master_data', 'cases.view_all', 'cases.view_assigned', 'finder.view', 'members.invite', 'places.manage_all', 'places.manage_own', 'samples.result', 'samples.view_pending'], 'dependencyErrors' => [400, 401, 403, 404, 405, 409, 422, 500], 'negativeTest' => ['tests/known-contacts.php', 'labor 403']],
    ['endpoint' => 'lab.php', 'methods' => ['GET', 'POST'], 'actions' => ['cancel', 'create', 'finding', 'receive', 'reject'], 'permissions' => ['samples.manage', 'samples.result', 'samples.submit', 'samples.view_pending'], 'roleHelpers' => [], 'boundary' => 'tenant+sample', 'errors' => [400, 401, 403, 404, 405, 409, 422, 500], 'dependencies' => ['auth-lib.php', 'bootstrap.php', 'case-assignments-lib.php', 'case-contacts-lib.php', 'cases-lib.php', 'lab-lib.php', 'lab.php', 'permissions-lib.php', 'places-lib.php'], 'dependencyPermissions' => ['cases.assign', 'cases.close', 'cases.reopen', 'cases.create', 'cases.edit_master_data', 'cases.view_all', 'cases.view_assigned', 'finder.view', 'members.invite', 'places.manage_all', 'places.manage_own', 'samples.result', 'samples.view_pending'], 'dependencyErrors' => [400, 401, 403, 404, 405, 409, 422, 500], 'negativeTest' => ['tests/lab.php', 'labor legt nie an']],
    ['endpoint' => 'login.php', 'methods' => ['POST'], 'actions' => [], 'permissions' => [], 'roleHelpers' => ['Credentials + Rate-Limit (keine Permission)' => []], 'boundary' => 'public-credentials', 'errors' => [400, 401, 405, 429, 500], 'dependencies' => ['auth-lib.php', 'bootstrap.php', 'login.php', 'permissions-lib.php'], 'dependencyPermissions' => ['members.invite'], 'dependencyErrors' => [400, 401, 403, 405, 500], 'negativeTest' => ['tests/auth.php', 'login throttled']],
    ['endpoint' => 'logout.php', 'methods' => ['POST'], 'actions' => [], 'permissions' => [], 'roleHelpers' => ['eigene Session (keine Permission)' => []], 'boundary' => 'own-session', 'errors' => [400, 401, 403, 405, 500], 'dependencies' => ['auth-lib.php', 'bootstrap.php', 'logout.php', 'permissions-lib.php'], 'dependencyPermissions' => ['members.invite'], 'dependencyErrors' => [400, 401, 403, 405, 500], 'negativeTest' => ['tests/auth.php', 'revoked session rejected']],
    ['endpoint' => 'me.php', 'methods' => ['GET', 'POST'], 'actions' => [], 'permissions' => [], 'roleHelpers' => ['hogcare_current_session (aktive Mitgliedschaft)' => ['dashboard.view']], 'boundary' => 'own-session+tenant', 'errors' => [400, 401, 403, 404, 405, 422, 500], 'dependencies' => ['auth-lib.php', 'bootstrap.php', 'me.php', 'permissions-lib.php'], 'dependencyPermissions' => ['members.invite'], 'dependencyErrors' => [400, 401, 403, 405, 500], 'negativeTest' => ['tests/auth.php', 'revoked admin no permissions at all']],
['endpoint' => 'medication.php', 'methods' => ['GET', 'POST'], 'actions' => ['correct', 'event', 'grant', 'order', 'revise', 'revoke', 'stop'], 'permissions' => ['medication.order'], 'roleHelpers' => ['hogcare_case_access (case-assignments-lib)' => ['cases.view_all', 'cases.view_assigned'], 'Rollen-Check medication-lib (Station/Tierarzt anordnen, Paeppler nur geben)' => ['medication.order']], 'boundary' => 'tenant+case-assignment', 'errors' => [400, 401, 403, 404, 405, 409, 500], 'dependencies' => ['auth-lib.php', 'bootstrap.php', 'case-assignments-lib.php', 'case-contacts-lib.php', 'cases-lib.php', 'clinical-lists-lib.php', 'medication-lib.php', 'medication.php', 'permissions-lib.php', 'places-lib.php'], 'dependencyPermissions' => ['cases.assign', 'cases.close', 'cases.reopen', 'cases.create', 'cases.edit_master_data', 'cases.view_all', 'cases.view_assigned', 'finder.view', 'members.invite', 'places.manage_all', 'places.manage_own', 'samples.result', 'samples.view_pending'], 'dependencyErrors' => [400, 401, 403, 404, 405, 409, 422, 500], 'negativeTest' => ['tests/medication.php', 'hogcare_medication_get($db, 1, $labor, 1)']],
    ['endpoint' => 'members.php', 'methods' => ['GET', 'POST'], 'actions' => ['deactivate', 'offboard', 'password_reset_link', 'reactivate', 'update_roles'], 'permissions' => ['members.manage', 'roles.assign'], 'roleHelpers' => [], 'boundary' => 'tenant', 'errors' => [400, 401, 403, 404, 405, 409, 422, 500], 'dependencies' => ['auth-lib.php', 'bootstrap.php', 'members-lib.php', 'members.php', 'permissions-lib.php'], 'dependencyPermissions' => ['members.invite'], 'dependencyErrors' => [400, 401, 403, 405, 500], 'negativeTest' => ['tests/members.php', 'hogcare_members_actor($db, 2, 1), 404']],
    ['endpoint' => 'organisation.php', 'methods' => ['GET'], 'actions' => [], 'permissions' => ['stations.view', 'teams.manage', 'teams.view', 'teams.view_own'], 'roleHelpers' => ['eigene Teammitgliedschaft + inaktive Personen nur Admin/Stationsleitung (organisation-lib)' => []], 'boundary' => 'tenant+team', 'errors' => [401, 403, 404, 405, 422, 500], 'dependencies' => ['auth-lib.php', 'bootstrap.php', 'organisation-lib.php', 'organisation.php', 'permissions-lib.php'], 'dependencyPermissions' => ['members.invite'], 'dependencyErrors' => [400, 401, 403, 405, 500], 'negativeTest' => ['tests/organisation.php', 'labor ohne Team 403']],
    ['endpoint' => 'password-reset.php', 'methods' => ['POST'], 'actions' => ['redeem', 'request'], 'permissions' => [], 'roleHelpers' => ['Token (keine Permission)' => []], 'boundary' => 'token', 'errors' => [400, 405, 422, 500], 'dependencies' => ['auth-lib.php', 'bootstrap.php', 'password-reset.php', 'permissions-lib.php'], 'dependencyPermissions' => ['members.invite'], 'dependencyErrors' => [400, 401, 403, 405, 500], 'negativeTest' => ['tests/password-reset.php', 'cross tenant 404']],
    ['endpoint' => 'permissions.php', 'methods' => ['GET', 'POST'], 'actions' => ['create_role', 'reset_matrix', 'update_matrix'], 'permissions' => [], 'roleHelpers' => ['hogcare_permissions_actor (stations.view lesen) + hogcare_permissions_write_actor (Rollen: admin/stationsleitung schreiben)' => ['stations.view', 'roles.assign']], 'boundary' => 'tenant', 'errors' => [400, 401, 403, 405, 422, 500], 'dependencies' => ['auth-lib.php', 'bootstrap.php', 'permissions-lib.php', 'permissions-view-lib.php', 'permissions.php'], 'dependencyPermissions' => ['members.invite', 'stations.view'], 'dependencyErrors' => [400, 401, 403, 404, 405, 409, 422, 500], 'negativeTest' => ['tests/permissions-matrix-edit.php', 'Labor nie Finder']],
    ['endpoint' => 'places.php', 'methods' => ['DELETE', 'GET', 'PATCH', 'POST'], 'actions' => [], 'permissions' => ['places.manage_all', 'places.manage_own', 'places.view_all', 'places.view_own', 'places.view_summary'], 'roleHelpers' => [], 'boundary' => 'tenant+own', 'errors' => [400, 401, 403, 404, 405, 409, 422, 500], 'dependencies' => ['auth-lib.php', 'bootstrap.php', 'permissions-lib.php', 'places-lib.php', 'places.php'], 'dependencyPermissions' => ['members.invite'], 'dependencyErrors' => [400, 401, 403, 405, 500], 'negativeTest' => ['tests/places.php', 'create for other forbidden']],
    ['endpoint' => 'retention.php', 'methods' => ['GET', 'POST'], 'actions' => ['delete_eligible'], 'permissions' => ['privacy.retention'], 'roleHelpers' => [], 'boundary' => 'tenant', 'errors' => [400, 401, 403, 404, 405, 409, 422, 500], 'dependencies' => ['auth-lib.php', 'bootstrap.php', 'case-contacts-lib.php', 'permissions-lib.php', 'retention-lib.php', 'retention.php'], 'dependencyPermissions' => ['cases.edit_master_data', 'finder.view', 'members.invite'], 'dependencyErrors' => [400, 401, 403, 405, 500], 'negativeTest' => ['tests/retention.php', 'labor 403']],
    ['endpoint' => 'shifts.php', 'methods' => ['GET', 'POST'], 'actions' => ['assign', 'create', 'deactivate', 'demandOverrideReset', 'demandOverrideSave', 'demandTemplateDelete', 'demandTemplateSave', 'join', 'leave', 'reactivate', 'remove', 'update'], 'permissions' => ['shifts.assign', 'shifts.demand', 'shifts.manage', 'shifts.participate', 'shifts.view'], 'roleHelpers' => [], 'boundary' => 'tenant', 'errors' => [400, 401, 403, 404, 405, 409, 422, 500], 'dependencies' => ['auth-lib.php', 'bootstrap.php', 'permissions-lib.php', 'shifts-lib.php', 'shifts.php'], 'dependencyPermissions' => ['members.invite'], 'dependencyErrors' => [400, 401, 403, 405, 500], 'negativeTest' => ['tests/shifts.php', 'cross-tenant station hidden']],
    ['endpoint' => 'stations.php', 'methods' => ['GET', 'PATCH', 'POST'], 'actions' => [], 'permissions' => ['stations.admin', 'stations.manage', 'stations.view'], 'roleHelpers' => [], 'boundary' => 'tenant', 'errors' => [400, 401, 403, 404, 405, 409, 422, 500], 'dependencies' => ['auth-lib.php', 'bootstrap.php', 'permissions-lib.php', 'stations-lib.php', 'stations.php'], 'dependencyPermissions' => ['members.invite'], 'dependencyErrors' => [400, 401, 403, 405, 500], 'negativeTest' => ['tests/stations.php', 'cross-tenant update 404']],
    ['endpoint' => 'statistics.php', 'methods' => ['GET'], 'actions' => [], 'permissions' => [], 'roleHelpers' => ['hogcare_statistics_can_view (Rollen je Verein in Matrix, Default Admin/Stationsleitung)' => ['statistics.view']], 'boundary' => 'tenant', 'errors' => [401, 403, 404, 405, 422, 500], 'dependencies' => ['auth-lib.php', 'bootstrap.php', 'permissions-lib.php', 'statistics-lib.php', 'statistics.php'], 'dependencyPermissions' => ['members.invite'], 'dependencyErrors' => [400, 401, 403, 405, 500], 'negativeTest' => ['tests/statistics.php', 'labor 403']],
    ['endpoint' => 'statistics-settings.php', 'methods' => [], 'actions' => [], 'permissions' => [], 'roleHelpers' => ['Legacy-Shim ohne Auth/DB/Schreibpfad, immer 410 (keine Permission)' => []], 'boundary' => 'public-legacy', 'errors' => [410], 'dependencies' => ['statistics-settings-lib.php', 'statistics-settings.php'], 'dependencyPermissions' => [], 'dependencyErrors' => [], 'negativeTest' => ['tests/statistics-settings-legacy.php', 'legacy 410 shim']],
    ['endpoint' => 'tasks.php', 'methods' => ['GET'], 'actions' => [], 'permissions' => ['cases.view_all', 'cases.view_assigned'], 'roleHelpers' => ['kein Code-Check (noch keine Vergabe-Aktion; Recht in Matrix speicherbar)' => ['tasks.assign']], 'boundary' => 'tenant+case-assignment', 'errors' => [401, 403, 404, 405, 422, 500], 'dependencies' => ['auth-lib.php', 'bootstrap.php', 'case-assignments-lib.php', 'case-contacts-lib.php', 'cases-lib.php', 'clinical-lists-lib.php', 'medication-lib.php', 'permissions-lib.php', 'places-lib.php', 'tasks-lib.php', 'tasks.php'], 'dependencyPermissions' => ['cases.assign', 'cases.close', 'cases.reopen', 'cases.create', 'cases.edit_master_data', 'cases.view_all', 'cases.view_assigned', 'finder.view', 'medication.order', 'members.invite', 'places.manage_all', 'places.manage_own', 'samples.result', 'samples.view_pending'], 'dependencyErrors' => [400, 401, 403, 404, 405, 409, 422, 500], 'negativeTest' => ['tests/tasks.php', 'DTO enthält keine Finder-Daten']],
    ['endpoint' => 'teams.php', 'methods' => ['GET', 'POST'], 'actions' => ['addMember', 'create', 'removeMember', 'rename', 'setActive', 'setMemberRole'], 'permissions' => ['cases.view_all', 'places.view_all', 'places.view_own', 'teams.manage', 'teams.view'], 'roleHelpers' => ['eigene Teammitgliedschaft (own-Join in hogcare_teams_list)' => ['teams.view_own']], 'boundary' => 'tenant+team', 'errors' => [400, 401, 403, 404, 405, 409, 422, 500], 'dependencies' => ['auth-lib.php', 'bootstrap.php', 'permissions-lib.php', 'shifts-lib.php', 'teams-lib.php', 'teams.php'], 'dependencyPermissions' => ['members.invite', 'shifts.assign', 'shifts.demand', 'shifts.manage', 'shifts.participate'], 'dependencyErrors' => [400, 401, 403, 404, 405, 409, 422, 500], 'negativeTest' => ['tests/teams.php', 'Paeppler darf kein Team anlegen']],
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
    // Methoden nur aus Dispatcher-Allowlists, nie aus beliebigen
    // Verb-Literalen: Der Fallback $_SERVER['REQUEST_METHOD'] ?? 'GET'
    // ist kein erlaubtes GET (case-contacts erlaubt nur PUT/DELETE).
    $methods = [];
    preg_match_all("/hogcare_require_method\\('(GET|POST|PUT|PATCH|DELETE)'\\)/", $src, $m);
    $methods = array_merge($methods, $m[1]);
    foreach (['/hogcare_require_method_any\\(\\[(.*?)\\]\\)/s',
              '/!in_array\\(\\$method, \\[([^]]*)\\], true\\)/s'] as $pattern) {
        if (preg_match_all($pattern, $src, $lists)) {
            foreach ($lists[1] as $list) {
                preg_match_all("/'(GET|POST|PUT|PATCH|DELETE)'/", $list, $m);
                $methods = array_merge($methods, $m[1]);
            }
        }
    }
    // Negierte Einzelvergleiche als Allowlist (teams.php:
    // $method !== 'GET' && $method !== 'POST' -> 405).
    if (preg_match_all('/if \(\$method !== \'(GET|POST|PUT|PATCH|DELETE)\'/', $src, $m)) {
        $methods = array_merge($methods, $m[1]);
        preg_match_all('/&& \$method !== \'(GET|POST|PUT|PATCH|DELETE)\'/', $src, $m);
        $methods = array_merge($methods, $m[1]);
    }
    // Direkter Dispatcher-Vergleich (invitations.php GET-Liste vor
    // require_method POST); der blosse ?? 'GET'-Fallback ohne
    // Vergleich zaehlt weiterhin nicht.
    preg_match_all("/REQUEST_METHOD'\\] \\?\\? 'GET'\\) === '(GET|POST|PUT|PATCH|DELETE)'/", $src, $m);
    $methods = array_merge($methods, $m[1]);
    $methods = array_values(array_unique($methods)); sort($methods);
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
    // ableiten). Eine neue Permission im Code, die noch nicht in der
    // zentralen Matrix steht, oder eine neue Nutzung ohne
    // Inventar-Zeile faellt im aggregierten Abgleich unten auf
    // (alle betroffenen Zeilen werden genannt).
    $permissions = pmPermissionLiterals($scan);
    // Transitive Include-Huelle: require/include in Endpoint und
    // Libs rekursiv aufloesen. Jede Include-Anweisung muss ein
    // literales __DIR__-Ziel in public/api sein (einzige Ausnahme:
    // der modellierte Runtime-Config-Require in bootstrap.php);
    // sonst ist die Abhaengigkeit nicht inventarisierbar.
    $dependencies = [];
    $queue = [$name];
    while ($queue !== []) {
        $current = array_pop($queue);
        if (isset($dependencies[$current])) { continue; }
        pmAssert(is_file($apiDir . '/' . $current),
            "$name Include-Ziel fehlt: $current");
        $dependencies[$current] = true;
        $currentSrc = (string)file_get_contents($apiDir . '/' . $current);
        preg_match_all('/\b(?:require|include)(?:_once)?\b([^;]*);/s', $currentSrc, $includes);
        foreach ($includes[1] as $args) {
            if (preg_match("/__DIR__\s*\.\s*'\/([A-Za-z0-9_-]+\.php)'/", $args, $im)) {
                $queue[] = $im[1];
            } else {
                pmAssert($current === 'bootstrap.php' && trim($args) === '$configFile',
                    "$name nicht aufloesbare Include-Abhaengigkeit in $current: "
                    . trim((string)preg_replace('/\s+/', ' ', $args)));
            }
        }
    }
    $dependencies = array_keys($dependencies); sort($dependencies);
    // Abhaengigkeits-Literale: alles aus der Huelle ausser Endpoint
    // und gleichnamiger Lib (die stehen in permissions/errors).
    $dependencyScan = '';
    foreach ($dependencies as $dep) {
        if ($dep === $name || $dep === substr($name, 0, -4) . '-lib.php') { continue; }
        $dependencyScan .= (string)file_get_contents($apiDir . '/' . $dep) . "\n";
    }
    $dependencyPermissions = pmPermissionLiterals($dependencyScan);
    $dependencyErrors = pmErrorLiterals($dependencyScan);
    $errors = pmErrorLiterals($scan);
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
        'permissions' => $permissions, 'errors' => $errors,
        'dependencies' => $dependencies,
        'dependencyPermissions' => $dependencyPermissions,
        'dependencyErrors' => $dependencyErrors];
}
ksort($endpoints);

// Die Include-Huellen muessen jede API-Datei abdecken; eine
// verwaiste Lib ohne Endpoint waere sonst uninventarisiert. Ihre
// Permission-Literale werden je einbindender Zeile oben gesammelt
// und im Abgleich gegen Matrix und Inventar geprueft.
$coveredFiles = [];
foreach ($endpoints as $found) {
    foreach ($found['dependencies'] as $dep) { $coveredFiles[$dep] = true; }
}
foreach (glob($apiDir . '/*.php') as $file) {
    pmAssert(isset($coveredFiles[basename($file)]),
        'API-Datei in keiner Include-Huelle inventarisiert: ' . basename($file));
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
// Abweichungen aggregieren statt beim ersten Treffer abzubrechen:
// Drift in einer geteilten Lib muss alle einbindenden Zeilen nennen
// (z. B. neues Permission-Literal in case-assignments-lib auch fuer
// die case-contacts-Zeile).
$mismatches = [];
foreach ($endpoints as $name => $found) {
    $row = $byEndpoint[$name];
    foreach (['methods', 'actions', 'permissions', 'dependencies',
              'dependencyPermissions', 'errors', 'dependencyErrors'] as $field) {
        $listed = $row[$field]; sort($listed);
        if ($listed !== $found[$field]) {
            $mismatches[] = "$name $field: Matrix [" . implode(',', $listed)
                . '] vs. Code [' . implode(',', $found[$field]) . ']'
                . ' (fehlt in Matrix: [' . implode(',', array_diff($found[$field], $listed)) . ']'
                . ', veraltet in Matrix: [' . implode(',', array_diff($listed, $found[$field])) . '])';
        }
    }
    // Neue Permission-Literale (direkt oder Abhaengigkeit) muessen in
    // der zentralen Matrix stehen.
    foreach (array_merge($found['permissions'], $found['dependencyPermissions']) as $perm) {
        if (!isset($matrixPermissions[$perm])) {
            $mismatches[] = "$name Permission $perm im Code, fehlt in zentraler Matrix (permissions-lib.php)";
        }
    }
    pmAssert($row['boundary'] !== '', "$name Objektgrenze fehlt");
    foreach (array_merge($row['errors'], $row['dependencyErrors']) as $code) {
        pmAssert(in_array($code, [400, 401, 403, 404, 405, 409, 410, 413, 422, 429, 500], true),
            "$name unbekannter Fehlercode $code");
    }
    $helperPerms = array_merge([], ...array_values($row['roleHelpers'] ?: [[]]));
    if ($row['permissions'] !== [] || $helperPerms !== []) {
        pmAssert(in_array(403, $row['errors'], true) || in_array(404, $row['errors'], true),
            "$name ohne Negativ-Fehlercode 403/404");
    }
    // Negativtest: ueberpruefbare Negativ-Assertion in einer anderen
    // Testdatei, keine Selbstreferenz auf diese Datei.
    [$testFile, $needle] = $row['negativeTest'];
    pmAssert($testFile !== 'tests/permission-matrix.php',
        "$name Negativtest darf keine Selbstreferenz sein");
    $path = __DIR__ . '/../' . $testFile;
    pmAssert(is_file($path), "$name Negativtest-Datei fehlt: $testFile");
    pmAssert(pmNegativeAssertion((string)file_get_contents($path), $needle),
        "$name Negativtest-Referenz '$needle' ist keine ueberpruefbare Negativ-Assertion in $testFile"
        . ' (Fehler-Erwartung mit Callable+Status/Exception oder Assertion eines negativen Zustands noetig)');
    // Doku-Drift: die komplette Tabellenzeile (alle Spalten inkl.
    // Abhaengigkeits-Permissions/-Fehlercodes) muss exakt dem
    // Inventar entsprechen.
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
        . ' | ' . $cell($row['dependencyPermissions'])
        . ' | ' . $cell($row['dependencyErrors'])
        . ' | `' . $row['negativeTest'][0] . '` |';
    pmAssert($docLine === $expectedDocLine,
        "$name Doku-Zeile driftet vom Inventar:\n  Doku:     $docLine\n  Inventar: $expectedDocLine");
}
pmAssert($mismatches === [],
    "Matrix-Drift:\n  " . implode("\n  ", $mismatches));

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
// Pflicht, kein Skip: Ohne pdo_sqlite blieben Tenant-/Legacy-/
// Cross-Tenant-Rechtepruefungen ungeprueft, der Lauf meldete aber ok.
pmAssert(in_array('sqlite', PDO::getAvailableDrivers(), true),
    'pdo_sqlite fehlt: Tenant-/Legacy-/Cross-Tenant-Rechtepruefungen nicht ausfuehrbar');
{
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
