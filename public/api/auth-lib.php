<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/permissions-lib.php';

const HOGCARE_SESSION_COOKIE = 'hogcare_session';
const HOGCARE_SESSION_DAYS = 14;
const HOGCARE_SESSION_IDLE_HOURS = 48;

function hogcare_normalize_email(string $email): string {
    return strtolower(trim($email));
}
function hogcare_valid_email(string $email): bool {
    return strlen($email) <= 190 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}
function hogcare_token(): string {
    return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
}
function hogcare_token_hash(string $token): string {
    return hash('sha256', $token);
}
function hogcare_csrf_token(string $sessionToken): string {
    // Deterministic per session: me.php can return it without rotating,
    // so parallel tabs keep working and GET stays side-effect free.
    return hash_hmac('sha256', 'hogcare-csrf', $sessionToken);
}
function hogcare_cookie_path(?string $scriptName = null): string {
    $scriptName ??= (string)($_SERVER['SCRIPT_NAME'] ?? '/api/login.php');
    $apiDir = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');
    $base = rtrim(dirname($apiDir), '/');
    return ($base === '' || $base === '.') ? '/' : $base . '/';
}
function hogcare_is_https(): bool {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}
function hogcare_set_session_cookie(string $token, int $expires): void {
    setcookie(HOGCARE_SESSION_COOKIE, $token, [
        'expires' => $expires,
        'path' => hogcare_cookie_path(),
        'secure' => hogcare_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}
function hogcare_clear_session_cookie(): void {
    hogcare_set_session_cookie('', time() - 3600);
}
const HOGCARE_BUTTON_DISPLAY_MODES = ['icon', 'icon-text', 'text'];
/** Gespeicherte Button-Darstellung (#180) sicher lesen: unbekannt/fehlend = Default 'icon'. */
function hogcare_button_display_mode_decode(mixed $raw): string {
    return is_string($raw) && in_array($raw, HOGCARE_BUTTON_DISPLAY_MODES, true) ? $raw : 'icon';
}
/** Eingabe pruefen: nur die drei bekannten Modi, sonst Fehler (422 im Endpunkt). */
function hogcare_button_display_mode_validate(mixed $value): string {
    if (!is_string($value) || !in_array($value, HOGCARE_BUTTON_DISPLAY_MODES, true)) {
        throw new InvalidArgumentException('button_display_mode');
    }
    return $value;
}
/**
 * Eigene Button-Darstellung nur fuer den eigenen aktiven Nutzer
 * speichern (#180). Kein Verein noetig: die Einstellung gilt je
 * Nutzer, andere Nutzer bleiben unveraendert. Die Sperre auf der
 * users-Zeile serialisiert gegen gleichzeitige Deaktivierung.
 * Fehlt die Spalte (Migration 035 noch nicht gelaufen), schlaegt das
 * Speichern ehrlich fehl statt still nichts zu tun.
 */
function hogcare_save_button_display_mode(PDO $db, int $userId, string $mode): bool {
    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) { $db->beginTransaction(); }
    try {
        $lock = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $stmt = $db->prepare('SELECT is_active FROM users WHERE id = ?' . $lock);
        $stmt->execute([$userId]);
        if ((int)$stmt->fetchColumn() !== 1) {
            if ($ownTransaction) { $db->rollBack(); }
            return false;
        }
        $db->prepare('UPDATE users SET button_display_mode = ? WHERE id = ?')
            ->execute([$mode, $userId]);
        if ($ownTransaction) { $db->commit(); }
        return true;
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}
/**
 * Button-Darstellung fuer die Payload lesen. Fehlende Spalte vor
 * Migration 035 (Alt-/Test-Schema) ergibt den Default statt eines
 * Fehlers; echte DB-Fehler werden weitergereicht.
 */
function hogcare_button_display_mode(PDO $db, int $userId): string {
    try {
        $stmt = $db->prepare('SELECT button_display_mode FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        return hogcare_button_display_mode_decode($stmt->fetchColumn());
    } catch (PDOException $e) {
        $sqlState = (string)($e->errorInfo[0] ?? $e->getCode());
        $driverCode = (int)($e->errorInfo[1] ?? 0);
        if ($sqlState === '42S22' || $driverCode === 1054
            || str_contains($e->getMessage(), 'no such column: button_display_mode')) {
            return 'icon';
        }
        throw $e;
    }
}
const HOGCARE_MOBILE_NAV_VIEWS = ['uebersicht', 'tagesliste', 'faelle', 'labor', 'plaetze', 'teams-organisation', 'schichten', 'statistik', 'verwaltung'];
/** Alt-Schluessel der getrennten Menuepunkte (#237) -> gemeinsamer Punkt. */
function hogcare_mobile_nav_view_normalize(mixed $view): ?string {
    if ($view === 'teams' || $view === 'organisation') { return 'teams-organisation'; }
    return is_string($view) && in_array($view, HOGCARE_MOBILE_NAV_VIEWS, true) ? $view : null;
}
/** Gespeicherte Reihenfolge sicher lesen: nur bekannte Schluessel, ohne Duplikate; korrupt = Standard (null). */
function hogcare_mobile_nav_order_decode(?string $raw): ?array {
    if ($raw === null || trim($raw) === '') { return null; }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || !array_is_list($decoded)) { return null; }
    $order = [];
    foreach ($decoded as $view) {
        // Gespeicherte Alt-Reihenfolgen (#237): 'teams'/'organisation'
        // auf den gemeinsamen Punkt abbilden und deduplizieren.
        $normalized = hogcare_mobile_nav_view_normalize($view);
        if ($normalized !== null && !in_array($normalized, $order, true)) {
            $order[] = $normalized;
        }
    }
    return $order === [] ? null : $order;
}
/** Eingabe pruefen: null = Reset, sonst nicht-leere Liste bekannter Schluessel ohne Duplikate. */
function hogcare_mobile_nav_order_validate(mixed $value): ?array {
    if ($value === null) { return null; }
    if (!is_array($value) || !array_is_list($value) || $value === []
        || count($value) > count(HOGCARE_MOBILE_NAV_VIEWS) + 1) {
        throw new InvalidArgumentException('mobile_nav_order');
    }
    foreach ($value as $view) {
        if (!is_string($view)) {
            throw new InvalidArgumentException('mobile_nav_order');
        }
    }
    if (count(array_unique($value)) !== count($value)) {
        throw new InvalidArgumentException('mobile_nav_order');
    }
    $order = [];
    foreach ($value as $view) {
        $normalized = hogcare_mobile_nav_view_normalize($view);
        if ($normalized === null) {
            throw new InvalidArgumentException('mobile_nav_order');
        }
        // Alt-Client mit beiden Alt-Schluesseln (#237): deduplizieren
        // statt ablehnen, echte Duplikate bleiben ungueltig.
        if (in_array($normalized, $order, true)
            && !($normalized === 'teams-organisation'
                && ($view === 'teams' || $view === 'organisation'))) {
            throw new InvalidArgumentException('mobile_nav_order');
        }
        if (!in_array($normalized, $order, true)) { $order[] = $normalized; }
    }
    return $order;
}
/**
 * Eigene Reihenfolge nur fuer die eigene aktive Mitgliedschaft speichern.
 * Fremder Verein/Nutzer, deaktiviert oder offboardet: false (404 ohne
 * Existenz-Leak). Ein UPDATE ist atomar; die Sperre serialisiert gegen
 * gleichzeitiges Deaktivieren/Offboarden derselben Mitgliedschaft.
 */
function hogcare_save_mobile_nav_order(PDO $db, int $userId, int $tenantId, ?array $order): bool {
    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) { $db->beginTransaction(); }
    try {
        $lock = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $stmt = $db->prepare(
            'SELECT m.id FROM tenant_memberships m JOIN users u ON u.id = m.user_id
             WHERE m.user_id = ? AND m.tenant_id = ? AND m.is_active = 1
               AND m.offboarded_at IS NULL AND m.offboard_label IS NULL AND u.is_active = 1
             LIMIT 1' . $lock
        );
        $stmt->execute([$userId, $tenantId]);
        $membershipId = $stmt->fetchColumn();
        if ($membershipId === false) {
            if ($ownTransaction) { $db->rollBack(); }
            return false;
        }
        $db->prepare('UPDATE tenant_memberships SET mobile_nav_order = ? WHERE id = ? AND tenant_id = ? AND user_id = ?')
            ->execute([$order === null ? null : json_encode($order), (int)$membershipId, $tenantId, $userId]);
        if ($ownTransaction) { $db->commit(); }
        return true;
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}

/** Seitenmenue eingeklappt (#183): nur 1/'1'/true zaehlt, alles
 * andere (inkl. korrupt/fehlend) ist der Default ausgeklappt. */
function hogcare_sidebar_collapsed_decode(mixed $raw): bool {
    return $raw === true || $raw === 1 || $raw === '1';
}
/** Fehlende Spalte vor Migration 036 ist ein erwarteter Zustand
 * (gemeinsame Test-DB, Teil-Deploy): MySQL 42S22/1054, SQLite
 * "no such column". Andere DB-Fehler sind echt und propagieren. */
function hogcare_sidebar_column_missing(PDOException $e): bool {
    $sqlState = (string)($e->errorInfo[0] ?? $e->getCode());
    $driverCode = (int)($e->errorInfo[1] ?? 0);
    return $sqlState === '42S22' || $driverCode === 1054
        || str_contains($e->getMessage(), 'no such column');
}
/** Gespeicherter Zustand des eigenen Nutzers; ohne Spalte Default. */
function hogcare_user_sidebar_collapsed(PDO $db, int $userId): bool {
    try {
        $stmt = $db->prepare('SELECT sidebar_collapsed FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $value = $stmt->fetchColumn();
    } catch (PDOException $e) {
        if (!hogcare_sidebar_column_missing($e)) { throw $e; }
        return false;
    }
    return $value === false ? false : hogcare_sidebar_collapsed_decode($value);
}
/**
 * Zustand nur fuer den eigenen aktiven Nutzer speichern (Session-ID
 * kommt vom Aufrufer, nie aus der Eingabe). Deaktiviert/unbekannt:
 * false (404 ohne Existenz-Leak). Sperre auf der users-Zeile
 * serialisiert gegen gleichzeitiges Deaktivieren. Fehlt die Spalte
 * noch, schlaegt das Speichern ehrlich fehl (500), statt still
 * nichts zu speichern.
 */
function hogcare_save_sidebar_collapsed(PDO $db, int $userId, bool $collapsed): bool {
    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) { $db->beginTransaction(); }
    try {
        $lock = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $stmt = $db->prepare('SELECT is_active FROM users WHERE id = ?' . $lock);
        $stmt->execute([$userId]);
        if ((int)$stmt->fetchColumn() !== 1) {
            if ($ownTransaction) { $db->rollBack(); }
            return false;
        }
        $db->prepare('UPDATE users SET sidebar_collapsed = ? WHERE id = ?')
            ->execute([$collapsed ? 1 : 0, $userId]);
        if ($ownTransaction) { $db->commit(); }
        return true;
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}

/** Nur die fehlende Legacy-Tabelle (Migration 031 noch nicht
 * gelaufen) ist ein erwarteter Zustand: MySQL meldet SQLSTATE
 * 42S02 / Treiber-Code 1146, SQLite "no such table". Jede andere
 * PDOException (fehlende Spalte, Verbindungs-/Rechtefehler) ist ein
 * echter Fehler und darf nicht als "kein Branding" verschwinden. */
function hogcare_tenant_branding_table_missing(PDOException $e): bool {
    $sqlState = (string)($e->errorInfo[0] ?? $e->getCode());
    $driverCode = (int)($e->errorInfo[1] ?? 0);
    return $sqlState === '42S02' || $driverCode === 1146
        || str_contains($e->getMessage(), 'no such table: tenant_branding');
}

/** Vorhandene Branding-Werte (#37) je Verein (#15): ohne Zeile in
 * tenant_branding null, damit die statische branding.json wirksam
 * bleibt und nicht von Demo-Werten ueberschrieben wird. Fehlt die
 * Tabelle in Alt-/Test-Schemata ganz, ebenfalls null. Echte
 * DB-Fehler werden weitergereicht (Fehleroberflaeche der Endpunkte,
 * z. B. 500 in branding.php), nie still zu null. */
function hogcare_tenant_branding(PDO $db, int $tenantId, string $tenantName): ?array {
    try {
        $stmt = $db->prepare('SELECT product_name, title, tagline, logo, color_primary,
            color_dark, color_accent, color_border, color_background
            FROM tenant_branding WHERE tenant_id = ?');
        $stmt->execute([$tenantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        if (!hogcare_tenant_branding_table_missing($e)) { throw $e; }
        return null;
    }
    if (!$row) { return null; }
    return [
        'clubName' => $tenantName,
        'productName' => (string)$row['product_name'],
        'title' => (string)$row['title'],
        'tagline' => (string)$row['tagline'],
        'logo' => (string)$row['logo'],
        'colors' => ['primary' => (string)$row['color_primary'],
            'dark' => (string)$row['color_dark'], 'accent' => (string)$row['color_accent'],
            'border' => (string)$row['color_border'],
            'background' => (string)$row['color_background']],
    ];
}
function hogcare_user_payload(PDO $db, array $user): array {
    $stmt = $db->prepare(
        'SELECT t.id, t.slug, t.name, m.id AS membership_id, m.mobile_nav_order
         FROM tenant_memberships m JOIN tenants t ON t.id = m.tenant_id
         WHERE m.user_id = ? AND m.is_active = 1 AND m.offboarded_at IS NULL AND m.offboard_label IS NULL ORDER BY t.name'
    );
    $stmt->execute([(int)$user['id']]);
    $tenants = [];
    foreach ($stmt->fetchAll() as $row) {
        $tenantId = (int)$row['id'];
        $roles = hogcare_membership_roles($db, (int)$row['membership_id']);
        $stations = $db->prepare('SELECT id, slug, name, code, is_active FROM stations WHERE tenant_id = ? ORDER BY is_active DESC, name');
        $stations->execute([$tenantId]);
        // Teams nur ueber die eigene Mitgliedschaft desselben Vereins:
        // kein Cross-Tenant-Zugriff ueber team_members moeglich.
        $teams = $db->prepare(
            'SELECT tm.team_id AS id, t.name, tm.team_role
             FROM team_members tm
             JOIN teams t ON t.id = tm.team_id AND t.tenant_id = ? AND t.is_active = 1
             WHERE tm.membership_id = ? ORDER BY t.name'
        );
        $teams->execute([$tenantId, (int)$row['membership_id']]);
        // Wer einladen darf, braucht alle aktiven Teams des Vereins fuer die
        // optionale Team-Zuordnung der Einladung, nicht nur die eigenen.
        $roleLabels = hogcare_tenant_role_labels($db, $tenantId);
        $permissions = hogcare_permissions_for_roles($roles);
        // Statistik je Verein konfiguriert (#160): statistics.view
        // dynamisch setzen/entfernen, damit Sidebar und mobile
        // Navigation (inkl. gespeicherter Reihenfolge) der
        // serverseitigen Berechtigung folgen. Admin immer.
        if (hogcare_statistics_can_view($db, $roles, $tenantId)) {
            if (!in_array(HOGCARE_STATISTICS_VIEW_PERMISSION, $permissions, true)) {
                $permissions[] = HOGCARE_STATISTICS_VIEW_PERMISSION;
                sort($permissions);
            }
        } else {
            $permissions = array_values(array_diff($permissions, [HOGCARE_STATISTICS_VIEW_PERMISSION]));
        }
        $inviteTeams = [];
        if (in_array('*', $permissions, true) || in_array('members.invite', $permissions, true)) {
            $allTeams = $db->prepare('SELECT id, name FROM teams WHERE tenant_id = ? AND is_active = 1 ORDER BY name');
            $allTeams->execute([$tenantId]);
            $inviteTeams = array_map(static fn(array $t): array => [
                'id' => (int)$t['id'], 'name' => (string)$t['name'],
            ], $allTeams->fetchAll());
        }
        $tenants[] = [
            'id' => $tenantId,
            'slug' => (string)$row['slug'],
            'name' => (string)$row['name'],
            // Legacy-Feld nur noch abgeleitet: entzogene Admin-Rolle
            // darf auch in der Payload nicht als 'admin' auftauchen.
            'role' => in_array('admin', $roles, true) ? 'admin' : 'member',
            'roles' => $roles,
            'roleLabels' => array_map(static fn(string $r): string => $roleLabels[$r] ?? $r, $roles),
            // Rollenliste nur fuer Admin/Stationsleitung
            // (Einladungen/Mitglieder), nicht fuer alle Mitglieder.
            'availableRoles' => (in_array('admin', $roles, true)
                || in_array('stationsleitung', $roles, true))
                ? array_map(
                    static fn(string $key, string $label): array => ['key' => $key, 'label' => $label],
                    array_keys($roleLabels), array_values($roleLabels))
                : [],
            'permissions' => $permissions,
            'stations' => array_map(static fn(array $s): array => [
                'id' => (int)$s['id'], 'slug' => (string)$s['slug'],
                'name' => (string)$s['name'], 'code' => (string)$s['code'],
                'isActive' => (int)($s['is_active'] ?? 1) === 1,
            ], $stations->fetchAll()),
            'teams' => array_map(static fn(array $t): array => [
                'id' => (int)$t['id'], 'name' => (string)$t['name'],
                'teamRole' => (string)$t['team_role'],
            ], $teams->fetchAll()),
            'inviteTeams' => $inviteTeams,
            'mobileNavOrder' => hogcare_mobile_nav_order_decode($row['mobile_nav_order'] ?? null),
            'branding' => hogcare_tenant_branding($db, $tenantId, (string)$row['name']),
        ];
    }
    return [
        'id' => (int)$user['id'],
        'email' => (string)$user['email'],
        'displayName' => (string)$user['display_name'],
        'sidebarCollapsed' => hogcare_user_sidebar_collapsed($db, (int)$user['id']),
        'buttonDisplayMode' => hogcare_button_display_mode($db, (int)$user['id']),
        'tenants' => $tenants,
    ];
}
/**
 * Alle Sessions eines Nutzers widerrufen (Offboarding/Deaktivierung, #21).
 * Der spaetere Offboarding-Endpunkt ruft das in derselben Transaktion wie
 * die Deaktivierung auf; bis dahin nutzt es die Session-Pruefung unten.
 * Gibt die Zahl der widerrufenen Sessions zurueck.
 */
/**
 * Logout atomar auditieren und Sitzung widerrufen. Normale Sitzungen
 * tragen user.id, tenantlose (hogcare_session_identity) userId.
 * Schlaegt das Audit fehl, bleibt die Sitzung bestehen (Rollback).
 */
function hogcare_logout_session(PDO $db, array $session): void {
    $actorId = (int)($session['user']['id'] ?? $session['userId'] ?? 0);
    $db->beginTransaction();
    try {
        hogcare_audit_log($db, null, $actorId, 'auth.logout', 'auth_session', (int)$session['sessionId']);
        $db->prepare('UPDATE auth_sessions SET revoked_at = CURRENT_TIMESTAMP WHERE id = ?')
            ->execute([(int)$session['sessionId']]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}
function hogcare_revoke_user_sessions(PDO $db, int $userId): int {
    $stmt = $db->prepare(
        'UPDATE auth_sessions SET revoked_at = CURRENT_TIMESTAMP
         WHERE user_id = ? AND revoked_at IS NULL'
    );
    $stmt->execute([$userId]);
    return $stmt->rowCount();
}
/**
 * Nutzer global deaktivieren und alle Sessions atomar widerrufen (#21).
 * Einziger vorgesehener Weg, users.is_active auf 0 zu setzen: nur so ist
 * garantiert, dass De- und Reaktivierung ohne zwischenzeitlichen
 * Token-Aufruf alte Sessions nicht wiederbelebt. Der spaetere
 * Offboarding-/Verwaltungs-Endpunkt ruft diese Funktion auf; die
 * Lazy-Pruefung in hogcare_current_session bleibt nur Fallback fuer
 * direkt in der DB deaktivierte Konten. Laeuft der Aufrufer bereits in
 * einer Transaktion, gehoert Commit/Rollback ihm.
 */
function hogcare_deactivate_user(PDO $db, int $userId): int {
    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) { $db->beginTransaction(); }
    try {
        $db->prepare('UPDATE users SET is_active = 0, memberships_disabled = 0 WHERE id = ?')->execute([$userId]);
        $revoked = hogcare_revoke_user_sessions($db, $userId);
        if ($ownTransaction) { $db->commit(); }
        return $revoked;
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}
/**
 * Session nur fuer einen weiterhin aktiven Nutzer anlegen (#21).
 * Login prueft is_active vor dem langsamen password_verify; ohne diese
 * atomare Pruefung beim Insert koennte eine Deaktivierung dazwischen
 * laufen und die neue Session bliebe offen (und wuerde bei Reaktivierung
 * ohne Token-Aufruf wieder gueltig). Die Sperre auf der users-Zeile
 * serialisiert gegen hogcare_deactivate_user: entweder entsteht die
 * Session vor dem Widerruf und wird mit widerrufen, oder die
 * Deaktivierung war zuerst da und es entsteht keine Session.
 * Rueckgabe false, wenn der Nutzer (inzwischen) deaktiviert ist.
 */
function hogcare_create_session(PDO $db, int $userId, string $token, int $expires): bool {
    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) { $db->beginTransaction(); }
    try {
        $lock = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $stmt = $db->prepare('SELECT is_active FROM users WHERE id = ?' . $lock);
        $stmt->execute([$userId]);
        if ((int)$stmt->fetchColumn() !== 1) {
            if ($ownTransaction) { $db->rollBack(); }
            return false;
        }
        $expiryExpression = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? "datetime(?, 'unixepoch')"
            : 'FROM_UNIXTIME(?)';
        $db->prepare(
            "INSERT INTO auth_sessions (user_id, token_hash, csrf_hash, expires_at, last_seen_at)
             VALUES (?, ?, ?, $expiryExpression, CURRENT_TIMESTAMP)"
        )->execute([$userId, hogcare_token_hash($token), hogcare_token_hash(hogcare_csrf_token($token)), $expires]);
        if ($ownTransaction) { $db->commit(); }
        return true;
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}
/**
 * Gueltige Session ohne Tenant-Pflicht: fuer die Einladungsannahme eines
 * bestehenden Nutzers, der gerade in keinem Verein aktiv ist und sich
 * deshalb nicht regulaer anmelden kann. Gibt Nutzer-ID, E-Mail,
 * Session-ID und CSRF zurueck, damit die UI eine solche tenantlose
 * Sitzung anzeigen und per Logout beenden kann (sonst Sackgasse:
 * me.php/logout.php verlangten eine Session mit Verein).
 */
function hogcare_session_identity(PDO $db): ?array {
    $token = (string)($_COOKIE[HOGCARE_SESSION_COOKIE] ?? '');
    if ($token === '' || strlen($token) > 200) { return null; }
    $stmt = $db->prepare(
        'SELECT s.id AS session_id, s.csrf_hash, s.expires_at, s.last_seen_at, u.id, u.email, u.is_active
         FROM auth_sessions s JOIN users u ON u.id = s.user_id
         WHERE s.token_hash = ? AND s.revoked_at IS NULL LIMIT 1'
    );
    $stmt->execute([hogcare_token_hash($token)]);
    $row = $stmt->fetch();
    if (!$row || (int)$row['is_active'] !== 1) { return null; }
    $now = time();
    $expiresAt = hogcare_db_timestamp_epoch($db, (string)$row['expires_at']);
    if ($expiresAt === null || $expiresAt <= $now) { return null; }
    $lastSeen = $row['last_seen_at']
        ? hogcare_db_timestamp_epoch($db, (string)$row['last_seen_at'])
        : $expiresAt - HOGCARE_SESSION_DAYS * 86400;
    if ($lastSeen === null) { return null; }
    if ($lastSeen <= $now - HOGCARE_SESSION_IDLE_HOURS * 3600) { return null; }
    return ['userId' => (int)$row['id'], 'email' => (string)$row['email'],
        'sessionId' => (int)$row['session_id'], 'csrfHash' => (string)$row['csrf_hash'],
        'csrfToken' => hogcare_csrf_token($token)];
}
function hogcare_current_session(PDO $db): ?array {
    $token = (string)($_COOKIE[HOGCARE_SESSION_COOKIE] ?? '');
    if ($token === '' || strlen($token) > 200) { return null; }
    $stmt = $db->prepare(
        'SELECT s.id AS session_id, s.csrf_hash, s.expires_at, s.last_seen_at,
                u.id, u.email, u.display_name, u.is_active
         FROM auth_sessions s JOIN users u ON u.id = s.user_id
         WHERE s.token_hash = ? AND s.revoked_at IS NULL LIMIT 1'
    );
    $stmt->execute([hogcare_token_hash($token)]);
    $row = $stmt->fetch();
    if (!$row) { return null; }
    if ((int)$row['is_active'] !== 1) {
        // Deaktiviert (#21): Sessions endgueltig widerrufen, damit eine
        // spaetere Reaktivierung alte Tokens nicht wiederbelebt.
        // Nur globale Deaktivierung; eine deaktivierte Mitgliedschaft
        // bei weiter aktivem Nutzer laeuft ueber die Payload-Pruefung
        // unten und wird vom Offboarding-Endpunkt widerrufen.
        hogcare_revoke_user_sessions($db, (int)$row['id']);
        return null;
    }
    $now = time();
    $expiresAt = hogcare_db_timestamp_epoch($db, (string)$row['expires_at']);
    if ($expiresAt === null || $expiresAt <= $now) { return null; }
    $lastSeen = $row['last_seen_at']
        ? hogcare_db_timestamp_epoch($db, (string)$row['last_seen_at'])
        : $expiresAt - HOGCARE_SESSION_DAYS * 86400;
    if ($lastSeen === null) { return null; }
    if ($lastSeen <= $now - HOGCARE_SESSION_IDLE_HOURS * 3600) { return null; }
    if ($lastSeen <= $now - 300) {
        $db->prepare('UPDATE auth_sessions SET last_seen_at = CURRENT_TIMESTAMP WHERE id = ?')
            ->execute([(int)$row['session_id']]);
    }
    $payload = hogcare_user_payload($db, $row);
    if ($payload['tenants'] === []) { return null; }
    return ['sessionId' => (int)$row['session_id'], 'csrfHash' => (string)$row['csrf_hash'], 'csrfToken' => hogcare_csrf_token($token), 'user' => $payload];
}
function hogcare_require_auth(PDO $db): array {
    $session = hogcare_current_session($db);
    if ($session === null) { hogcare_respond(['error' => 'Bitte melden Sie sich an.'], 401); }
    return $session;
}
function hogcare_require_csrf(array $session): void {
    $token = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($token === '' || !hash_equals($session['csrfHash'], hogcare_token_hash($token))) {
        hogcare_respond(['error' => 'Sitzung abgelaufen. Bitte laden Sie die Seite neu.', 'code' => 'csrf_invalid'], 403);
    }
}
function hogcare_reserve_login_attempt(PDO $db, string $emailHash, string $ipHash): ?int {
    // Insert before password verification so parallel requests count
    // against the limit instead of all passing a stale counter check.
    $db->prepare('INSERT INTO login_attempts (email_hash, ip_hash, success) VALUES (?, ?, 0)')
        ->execute([$emailHash, $ipHash]);
    $id = (int)$db->lastInsertId();
    $window = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? "created_at >= datetime('now', '-15 minutes')"
        : 'created_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 15 MINUTE)';
    $pair = $db->prepare("SELECT COUNT(*) FROM login_attempts WHERE success = 0 AND $window AND email_hash = ? AND ip_hash = ?");
    $pair->execute([$emailHash, $ipHash]);
    $ip = $db->prepare("SELECT COUNT(*) FROM login_attempts WHERE success = 0 AND $window AND ip_hash = ?");
    $ip->execute([$ipHash]);
    if ((int)$pair->fetchColumn() > 5 || (int)$ip->fetchColumn() > 30) {
        $db->prepare('DELETE FROM login_attempts WHERE id = ?')->execute([$id]);
        return null;
    }
    $db->exec($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? "DELETE FROM login_attempts WHERE created_at < datetime('now', '-1 day')"
        : 'DELETE FROM login_attempts WHERE created_at < DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 1 DAY)');
    return $id;
}
function hogcare_finish_login_attempt(PDO $db, int $id, bool $success): void {
    if ($success) {
        $db->prepare('UPDATE login_attempts SET success = 1 WHERE id = ?')->execute([$id]);
    }
}

/**
 * Erfolgreiche Anmeldung atomar abschliessen: Sitzung, last_login_at,
 * Login-Versuch und Audit-Eintrag werden gemeinsam committed oder
 * gemeinsam zurueckgerollt (keine Anmeldung ohne Audit-Spur).
 * Rueckgabe false, wenn der Nutzer inzwischen deaktiviert ist.
 */
function hogcare_complete_login(PDO $db, int $userId, int $attemptId, string $token, int $expires, int $tenantCount, ?string $verifiedPasswordHash = null, ?string $rehashPasswordHash = null): bool {
    $db->beginTransaction();
    try {
        if ($verifiedPasswordHash !== null) {
            // Login hat das Passwort vor dieser Transaktion geprueft
            // (langsames Argon2id ohne Sperre). Unter der User-Sperre
            // revalidieren, damit ein dazwischen gelaufener Passwort-
            // Reset (gleiche Sperre, widerruft Sessions) nicht durch
            // eine neue Session mit dem alten Passwort umgangen wird
            // (Copilot #123). Rehash nur hier und nur auf dem
            // verifizierten Hash, nie unbedingtes UPDATE.
            $lock = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
            $stmt = $db->prepare('SELECT is_active, password_hash FROM users WHERE id = ?' . $lock);
            $stmt->execute([$userId]);
            $row = $stmt->fetch();
            if (!$row || (int)$row['is_active'] !== 1
                || !hash_equals($verifiedPasswordHash, (string)$row['password_hash'])) {
                $db->rollBack();
                return false;
            }
            if ($rehashPasswordHash !== null) {
                $db->prepare('UPDATE users SET password_hash = ? WHERE id = ? AND password_hash = ?')
                    ->execute([$rehashPasswordHash, $userId, $verifiedPasswordHash]);
            }
        }
        if (!hogcare_create_session($db, $userId, $token, $expires)) {
            $db->rollBack();
            return false;
        }
        $db->prepare('UPDATE users SET last_login_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$userId]);
        hogcare_finish_login_attempt($db, $attemptId, true);
        hogcare_audit_log($db, null, $userId, 'auth.login_success', 'user', $userId,
            ['tenant_count' => $tenantCount]);
        $db->commit();
        return true;
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}

/**
 * Sitzung rotieren (Rechtezuwachs, z. B. Einladungsannahme eines
 * bestehenden Nutzers): alte Sitzung aus dem Cookie widerrufen und
 * eine neue mit neuem CSRF-Token ausstellen.
 */
function hogcare_rotate_session(PDO $db, int $userId): string {
    $oldToken = (string)($_COOKIE[HOGCARE_SESSION_COOKIE] ?? '');
    if ($oldToken !== '' && strlen($oldToken) <= 200) {
        $db->prepare(
            'UPDATE auth_sessions SET revoked_at = CURRENT_TIMESTAMP
             WHERE token_hash = ? AND user_id = ? AND revoked_at IS NULL'
        )->execute([hogcare_token_hash($oldToken), $userId]);
    }
    return hogcare_start_session($db, $userId);
}

/** Neue Sitzung anlegen und Cookie setzen; gibt CSRF-Token zurueck. */
function hogcare_start_session(PDO $db, int $userId): string {
    $token = hogcare_token();
    $expires = time() + HOGCARE_SESSION_DAYS * 86400;
    if (!hogcare_create_session($db, $userId, $token, $expires)) {
        throw new RuntimeException('session for inactive user');
    }
    hogcare_set_session_cookie($token, $expires);
    return hogcare_csrf_token($token);
}

const HOGCARE_PASSWORD_RESET_MINUTES = 60;
/**
 * Reset-Link nur aus konfigurierter kanonischer URL (nie HTTP_HOST,
 * Copilot #123) und nur mit gueltiger Absenderadresse. Reset-Token
 * nur ueber HTTPS, http nur lokal. Ohne vollstaendige Konfiguration
 * null: kein Mailversand, Admin-Reset-Link bleibt Fallback (#122).
 */
function hogcare_password_reset_mail_url(?string $from, ?string $publicUrl, string $token): ?string {
    if ($from === null || !hogcare_valid_email($from) || $publicUrl === null || $token === '') return null;
    // Whitespace/Steuerzeichen/Backslash in der URL nie in einen
    // Mail-Link uebernehmen: Browser deuten Backslash in speziellen
    // URLs als Schraegstrich um, der Host koennte abweichen.
    if (preg_match('/[\x00-\x20\x7F\\\\]/', $publicUrl) === 1) return null;
    if (filter_var($publicUrl, FILTER_VALIDATE_URL) === false) return null;
    $parts = parse_url($publicUrl);
    if (!is_array($parts) || empty($parts['host'])
        || isset($parts['user']) || isset($parts['pass'])
        || isset($parts['query']) || isset($parts['fragment'])) return null;
    // parse_url liefert IPv6-Hosts mit Klammern, z. B. [::1].
    $host = strtolower((string)$parts['host']);
    if (str_starts_with($host, '[') && str_ends_with($host, ']')) $host = substr($host, 1, -1);
    $isLocal = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
    if (($parts['scheme'] ?? '') !== 'https' && !(($parts['scheme'] ?? '') === 'http' && $isLocal)) return null;
    return rtrim($publicUrl, '/') . '/#reset=' . rawurlencode($token);
}
/**
 * From-Header aus Absenderadresse + optionalem Absendernamen
 * (HOGCARE_MAIL_FROM_NAME, #122). Ohne Namen nur die Adresse.
 * Ungueltiger Name (Steuerzeichen, spitze Klammern, zu lang) oder
 * ungueltige Adresse: null, kein Versand. Nicht-ASCII/Sonderzeichen
 * im Namen werden als RFC-2047-Encoded-Word kodiert, damit der
 * Header nie roh aus der Konfiguration uebernommen wird.
 */
function hogcare_mail_from_header(?string $from, ?string $name): ?string {
    if ($from === null || !hogcare_valid_email($from)) return null;
    // Rohwert pruefen: trim wuerde fuehrende/abschliessende CR/LF
    // sonst still entfernen statt den Namen abzulehnen.
    if ($name !== null && preg_match('/[\x00-\x1F\x7F<>]/', $name) === 1) return null;
    $name = $name === null ? '' : trim($name);
    if ($name === '') return $from;
    if (strlen($name) > 100) return null;
    if (preg_match("/^[A-Za-z0-9 .'-]+$/", $name) === 1) return $name . ' <' . $from . '>';
    // RFC 2047: Ein Encoded-Word darf hoechstens 75 Zeichen lang
    // sein. Lange Namen daher an Zeichengrenzen (nie mitten in
    // einer UTF-8-Sequenz) in mehrere Encoded-Words teilen;
    // 45 Bytes ergeben 60 Base64-Zeichen plus 12 Zeichen Rahmen.
    if (preg_match_all('/./us', $name, $chars) === false) return null;
    $words = [];
    $chunk = '';
    foreach ($chars[0] as $char) {
        if ($chunk !== '' && strlen($chunk) + strlen($char) > 45) {
            $words[] = '=?UTF-8?B?' . base64_encode($chunk) . '?=';
            $chunk = '';
        }
        $chunk .= $char;
    }
    if ($chunk !== '') $words[] = '=?UTF-8?B?' . base64_encode($chunk) . '?=';
    return implode(' ', $words) . ' <' . $from . '>';
}
/**
 * Reset-Mail als fertige Nachricht (#122): Betreff RFC-2047-kodiert
 * (rohes UTF-8 im Subject lehnen manche MTAs ab), Envelope-Sender
 * gleich Absenderadresse, damit SPF/Hosting-Absenderpruefung nicht
 * am PHP-Default-Sender scheitert. null bei ungueltiger Konfiguration.
 */
function hogcare_password_reset_mail_message(?string $from, ?string $name, ?string $publicUrl, string $token): ?array {
    $url = hogcare_password_reset_mail_url($from, $publicUrl, $token);
    $fromHeader = hogcare_mail_from_header($from, $name);
    if ($url === null || $fromHeader === null || $from === null) return null;
    return [
        'subject' => '=?UTF-8?B?' . base64_encode('HogCare: Passwort zurücksetzen') . '?=',
        'body' => "Setzen Sie Ihr Passwort innerhalb von 60 Minuten zurück:\n$url\n\nFalls Sie das nicht angefordert haben, ignorieren Sie diese E-Mail.",
        'headers' => 'From: ' . $fromHeader . "\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=utf-8",
        'envelope' => $from,
    ];
}
function hogcare_send_password_reset_mail(string $email, array $message): bool {
    $sent = @mail($email, $message['subject'], $message['body'], $message['headers'], '-f' . $message['envelope']);
    // Nur Ergebnis loggen, nie Adresse/Token: sonst waere der
    // Versand auf dem Hosting voellig unbeobachtbar (#122).
    error_log('hogcare password reset mail ' . ($sent ? 'accepted by mail()' : 'REJECTED by mail()'));
    return $sent;
}
function hogcare_password_reset_expiry(PDO $db): string {
    return $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? "datetime('now', '+" . HOGCARE_PASSWORD_RESET_MINUTES . " minutes')"
        : 'DATE_ADD(CURRENT_TIMESTAMP, INTERVAL ' . HOGCARE_PASSWORD_RESET_MINUTES . ' MINUTE)';
}
function hogcare_create_password_reset(PDO $db, int $userId, string $source, ?int $tenantId = null, ?int $actorId = null): string {
    $token = hogcare_token();
    $db->prepare('UPDATE password_resets SET revoked_at = CURRENT_TIMESTAMP WHERE user_id = ? AND used_at IS NULL AND revoked_at IS NULL')->execute([$userId]);
    $db->prepare('INSERT INTO password_resets (user_id, tenant_id, requested_by_user_id, source, token_hash, expires_at) VALUES (?, ?, ?, ?, ?, ' . hogcare_password_reset_expiry($db) . ')')
        ->execute([$userId, $tenantId, $actorId, $source, hogcare_token_hash($token)]);
    hogcare_audit_log($db, $tenantId, $actorId ?? $userId, 'auth.password_reset_requested', 'user', $userId, ['source' => $source]);
    return $token;
}
function hogcare_request_password_reset(PDO $db, string $email, string $ip): ?string {
    // Gleiche Antwort fuer bekannte/unbekannte Konten; Rate-Limit ueber
    // getrennte Hashes in login_attempts, ohne E-Mail/IP im Klartext.
    $attempt = hogcare_reserve_login_attempt($db, hash('sha256', 'reset:' . $email), hash('sha256', 'reset:' . $ip));
    if ($attempt === null || !hogcare_valid_email($email)) return null;
    $stmt = $db->prepare('SELECT id FROM users WHERE LOWER(TRIM(email)) = ? AND is_active = 1 LIMIT 1');
    $stmt->execute([$email]);
    $id = $stmt->fetchColumn();
    if ($id === false) {
        // Gleiche Arbeitsmenge wie der Trefferpfad (Token/Hash +
        // Schreibzugriffe auf leere Menge), kein Audit fuer Unbekannte,
        // damit die Antwortzeit kein Konto verraet (Copilot #123).
        $dummy = hogcare_token_hash(hogcare_token());
        $db->prepare('UPDATE password_resets SET revoked_at = CURRENT_TIMESTAMP WHERE user_id = 0 AND token_hash = ?')->execute([$dummy]);
        $db->prepare('SELECT COUNT(*) FROM password_resets WHERE token_hash = ?')->execute([$dummy]);
        return null;
    }
    $db->beginTransaction();
    try { $token = hogcare_create_password_reset($db, (int)$id, 'self'); $db->commit(); return $token; }
    catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
}
function hogcare_redeem_password_reset(PDO $db, string $token, string $password): bool {
    if (strlen($password) < 12 || strlen($password) > 1024 || strlen($token) < 20 || strlen($token) > 200) return false;
    $lock = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $db->beginTransaction();
    try {
        // Lock-Reihenfolge wie beim Admin-Link: User vor Reset-Zeile,
        // sonst Deadlock bei gleichzeitiger Link-Erstellung und
        // Einloesung (Copilot #123). Erst ohne Sperre nur die User-ID
        // lesen, dann User sperren und Token darunter revalidieren.
        $probe = $db->prepare('SELECT user_id FROM password_resets WHERE token_hash = ? LIMIT 1');
        $probe->execute([hogcare_token_hash($token)]);
        $userId = $probe->fetchColumn();
        if ($userId === false) { $db->rollBack(); return false; }
        $lockUser = $db->prepare('SELECT id FROM users WHERE id = ?' . $lock);
        $lockUser->execute([(int)$userId]); $lockUser->fetch();
        $stmt = $db->prepare('SELECT r.id, r.user_id, r.tenant_id, r.source FROM password_resets r JOIN users u ON u.id = r.user_id WHERE r.token_hash = ? AND r.used_at IS NULL AND r.revoked_at IS NULL AND r.expires_at > CURRENT_TIMESTAMP AND u.is_active = 1 LIMIT 1' . $lock);
        $stmt->execute([hogcare_token_hash($token)]);
        $row = $stmt->fetch();
        if (!$row) { $db->rollBack(); return false; }
        if ((string)$row['source'] === 'admin') {
            // Admin-Link gilt nur, solange das Ziel keine aktive
            // Mitgliedschaft in einem anderen Verein hat; das kann sich
            // nach dem Erstellen aendern (Copilot #123). Die User-Zeile
            // ist oben bereits gesperrt, damit keine Einladungsannahme
            // dazwischenkommt.
            $other = $db->prepare('SELECT COUNT(*) FROM tenant_memberships WHERE user_id = ? AND is_active = 1
                AND offboarded_at IS NULL AND offboard_label IS NULL AND tenant_id <> ?');
            $other->execute([(int)$row['user_id'], (int)($row['tenant_id'] ?? 0)]);
            if ((int)$other->fetchColumn() > 0) {
                $db->prepare('UPDATE password_resets SET revoked_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([(int)$row['id']]);
                $db->commit(); return false;
            }
        }
        // Erst nach gueltigem Token teuer hashen (Copilot #123).
        $hash = password_hash($password, PASSWORD_ARGON2ID);
        $db->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([$hash, (int)$row['user_id']]);
        $db->prepare('UPDATE password_resets SET used_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([(int)$row['id']]);
        $db->prepare('UPDATE password_resets SET revoked_at = CURRENT_TIMESTAMP WHERE user_id = ? AND id <> ? AND used_at IS NULL AND revoked_at IS NULL')->execute([(int)$row['user_id'], (int)$row['id']]);
        hogcare_revoke_user_sessions($db, (int)$row['user_id']);
        hogcare_audit_log($db, $row['tenant_id'] === null ? null : (int)$row['tenant_id'], (int)$row['user_id'], 'auth.password_reset_completed', 'user', (int)$row['user_id'], ['source' => (string)$row['source']]);
        $db->commit(); return true;
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
}
