<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';

/**
 * Einladungen per Link (Issues #14, #16).
 * - Token nur als SHA-256-Hash gespeichert, einmalig, 7 Tage gueltig,
 *   widerrufbar. Klartext gibt es nur in der Create-Antwort.
 * - Keine Eskalation: Nur Admin vergibt Admin, sonst nur eigene Rollen.
 * - Bestehende Nutzer werden nie ueberschrieben: Annahme nur eingeloggt
 *   mit der eingeladenen E-Mail, Name/Passwort bleiben unveraendert.
 * - Cross-Tenant ist ausgeschlossen: Jede Abfrage ist an tenant_id
 *   gebunden, zusammengesetzte FKs erzwingen es zusaetzlich in der DB.
 * - Bei Vorschau/Annahme wird die einladende Berechtigung erneut
 *   geprueft; eine inaktive Mitgliedschaft wird nur mit den Rollen
 *   der Einladung reaktiviert (alte Rollen/Teams werden ersetzt).
 */

const HOGCARE_INVITE_DAYS = 7;
const HOGCARE_INVITE_PASSWORD_MIN = 12;

final class HogcareInviteException extends RuntimeException {
    public function __construct(
        string $message,
        public readonly int $status = 400,
        public readonly ?string $errorCode = null,
    ) {
        parent::__construct($message);
    }
}

function hogcare_audit(PDO $db, int $tenantId, ?int $actorUserId, string $eventType, string $entityType, ?int $entityId, array $metadata = []): void {
    // Append-only: hier gibt es bewusst nur INSERT, keine Update-/Delete-Pfade.
    // action und event_type tragen denselben Wert: kanonisches Schema
    // aus 007/008, Alt-Schemata zieht 010 nach (PR #88).
    $db->prepare(
        'INSERT INTO audit_events (tenant_id, actor_user_id, action, event_type, entity_type, entity_id, metadata)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $tenantId, $actorUserId, $eventType, $eventType, $entityType, $entityId,
        $metadata === [] ? null : json_encode($metadata, JSON_UNESCAPED_UNICODE),
    ]);
}

/** Mitgliedschaft + Rollen des Akteurs, wenn er einladen darf. */
function hogcare_invite_actor(PDO $db, int $userId, int $tenantId, bool $forUpdate = false): array {
    $lock = $forUpdate && $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $stmt = $db->prepare(
        'SELECT m.id, m.role_key FROM tenant_memberships m
         JOIN users u ON u.id = m.user_id
         WHERE m.user_id = ? AND m.tenant_id = ? AND m.is_active = 1 AND m.offboarded_at IS NULL AND m.offboard_label IS NULL AND u.is_active = 1 LIMIT 1' . $lock
    );
    $stmt->execute([$userId, $tenantId]);
    $membership = $stmt->fetch();
    // Gleicher Fehler fuer Nichtmitglied und fehlende Berechtigung:
    // kein Rueckschluss auf fremde Vereine moeglich.
    if (!$membership) {
        throw new HogcareInviteException('Dafür fehlt die Berechtigung.', 403);
    }
    $roles = hogcare_membership_roles($db, (int)$membership['id'], $forUpdate);
    foreach ($roles as $role) {
        if (hogcare_role_can($role, 'members.invite')) {
            return ['membershipId' => (int)$membership['id'], 'roles' => $roles];
        }
    }
    throw new HogcareInviteException('Dafür fehlt die Berechtigung.', 403);
}

/**
 * Darf die einladende Mitgliedschaft diese Einladung heute noch
 * ausstellen? Bei Annahme/Vorschau erneut geprueft: Wer nach dem
 * Erstellen deaktiviert oder demoted wurde, dessen Link (bis 7 Tage
 * gueltig) darf keine Rollen mehr vergeben, die er selbst nicht mehr
 * vergeben duerfte. Die Einladung bleibt offen; ein berechtigtes
 * Mitglied kann sie widerrufen oder neu ausstellen.
 */
function hogcare_invite_inviter_authorized(PDO $db, int $tenantId, int $inviterMembershipId, array $roles, bool $forUpdate = false): bool {
    $lock = $forUpdate && $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $stmt = $db->prepare(
        'SELECT m.role_key FROM tenant_memberships m
         JOIN users u ON u.id = m.user_id
         WHERE m.id = ? AND m.tenant_id = ? AND m.is_active = 1 AND m.offboarded_at IS NULL AND m.offboard_label IS NULL AND u.is_active = 1 LIMIT 1' . $lock
    );
    $stmt->execute([$inviterMembershipId, $tenantId]);
    $membership = $stmt->fetch();
    if (!$membership) {
        return false;
    }
    $inviterRoles = hogcare_membership_roles($db, $inviterMembershipId, $forUpdate);
    // Matrix frisch laden: Vorschau/Annahme laufen ohne vorherigen
    // Kontext-Load, ein Entzug von roles.assign muss wirken.
    hogcare_permission_context_load($db, $tenantId, $forUpdate);
    $canInvite = false;
    $canAssign = false;
    foreach ($inviterRoles as $role) {
        $canInvite = $canInvite || hogcare_role_can($role, 'members.invite');
        // Einladungen tragen Rollen: Ohne roles.assign darf der Link
        // keine Rollen mehr vergeben, auch wenn members.invite bleibt.
        $canAssign = $canAssign || hogcare_role_can($role, 'roles.assign');
    }
    if (!$canInvite || !$canAssign) {
        return false;
    }
    $assignable = hogcare_invite_assignable_roles($inviterRoles, $db, $tenantId);
    foreach ($roles as $role) {
        if (!in_array($role, $assignable, true)) {
            return false;
        }
    }
    // Hochrisiko-Obergrenze auch per Einladung (#259).
    return hogcare_high_risk_excess($inviterRoles, $roles) === [];
}

/** Vergabebare Rollen: Admin alle Rollen des Vereins (inkl.
 * eigener, #259), sonst nur die eigenen Rollen. */
function hogcare_invite_assignable_roles(array $actorRoles, ?PDO $db = null, ?int $tenantId = null): array {
    if (!in_array('admin', $actorRoles, true)) { return array_values($actorRoles); }
    return $db !== null && $tenantId !== null
        ? array_keys(hogcare_tenant_role_labels($db, $tenantId))
        : array_keys(HOGCARE_ROLES);
}

function hogcare_invite_expiry_expression(PDO $db): string {
    return $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? "datetime(?, 'unixepoch')"
        : 'FROM_UNIXTIME(?)';
}

function hogcare_create_invitation(PDO $db, int $actorUserId, int $tenantId, string $email, array $roles, ?int $teamId): array {
    $email = hogcare_normalize_email($email);
    if (!hogcare_valid_email($email)) {
        throw new HogcareInviteException('Bitte geben Sie eine gültige E-Mail-Adresse an.', 400);
    }
    $roles = array_values(array_unique(array_filter($roles, 'is_string')));
    if ($roles === []) {
        throw new HogcareInviteException('Bitte wählen Sie mindestens eine Rolle.', 400);
    }
    $knownRoles = hogcare_tenant_role_labels($db, $tenantId);
    foreach ($roles as $role) {
        if (!isset($knownRoles[$role])) {
            throw new HogcareInviteException('Unbekannte Rolle.', 400);
        }
    }
    $token = hogcare_token();
    $expires = time() + HOGCARE_INVITE_DAYS * 86400;
    $forUpdate = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $db->beginTransaction();
    try {
        // Erstellen je Verein serialisieren: Die Sperre auf der
        // Vereinszeile haelt parallele Create-Requests (auch fuer
        // dieselbe Adresse) bis zum Commit zurueck, sonst koennten
        // zwei Requests beide keine offene Einladung sehen und zwei
        // gleichzeitig gueltige Links hinterlassen. SQLite (Tests)
        // schreibt ohnehin nur mit einer Verbindung gleichzeitig.
        $tenantLock = $db->prepare('SELECT id FROM tenants WHERE id = ?' . $forUpdate);
        $tenantLock->execute([$tenantId]);
        if (!$tenantLock->fetch()) {
            throw new HogcareInviteException('Dafür fehlt die Berechtigung.', 403);
        }
        // Berechtigung und Team erst hier, in der Transaktion und mit
        // Zeilensperren pruefen (Lock-Reihenfolge Verein -> Mitgliedschaft
        // -> Einladungen, wie bei der Annahme): Ein paralleler
        // Rollenentzug/Deaktivierung laeuft so nicht an der Pruefung vorbei.
        hogcare_permission_context_load($db, $tenantId, true);
        $actor = hogcare_invite_actor($db, $actorUserId, $tenantId, true);
        // Rollenhaltige Einladung ist Rollenvergabe: members.invite
        // allein reicht nicht, roles.assign muss effektiv gelten.
        $canAssign = false;
        foreach ($actor['roles'] as $actorRole) {
            $canAssign = $canAssign || hogcare_role_can($actorRole, 'roles.assign');
        }
        if (!$canAssign) {
            throw new HogcareInviteException('Diese Rolle dürfen Sie nicht vergeben.', 403);
        }
        $assignable = hogcare_invite_assignable_roles($actor['roles'], $db, $tenantId);
        foreach ($roles as $role) {
            if (!in_array($role, $assignable, true)) {
                throw new HogcareInviteException('Diese Rolle dürfen Sie nicht vergeben.', 403);
            }
        }
        if (hogcare_high_risk_excess($actor['roles'], $roles) !== []) {
            throw new HogcareInviteException(
                'Diese Rolle enthält Berechtigungen, die nur ein Admin vergeben darf.', 403);
        }
        if ($teamId !== null) {
            $team = $db->prepare('SELECT id FROM teams WHERE id = ? AND tenant_id = ? AND is_active = 1');
            $team->execute([$teamId, $tenantId]);
            if (!$team->fetch()) {
                throw new HogcareInviteException('Das gewählte Team gibt es in diesem Verein nicht.', 400);
            }
        }
        // Offene aeltere Einladungen an dieselbe Adresse widerrufen, damit
        // immer nur ein gueltiger Link je Person und Verein existiert.
        $old = $db->prepare(
            'SELECT id FROM invitations
             WHERE tenant_id = ? AND email = ? AND accepted_at IS NULL AND revoked_at IS NULL' . $forUpdate
        );
        $old->execute([$tenantId, $email]);
        foreach ($old->fetchAll(PDO::FETCH_COLUMN) as $oldId) {
            // Bedingt widerrufen: Eine parallel angenommene Einladung
            // wird nicht nachtraeglich widerrufen und nicht auditiert.
            $revoke = $db->prepare(
                'UPDATE invitations SET revoked_at = CURRENT_TIMESTAMP
                 WHERE id = ? AND accepted_at IS NULL AND revoked_at IS NULL'
            );
            $revoke->execute([(int)$oldId]);
            if ($revoke->rowCount() === 1) {
                hogcare_audit($db, $tenantId, $actorUserId, 'invite.revoked', 'invitation', (int)$oldId, ['reason' => 'superseded']);
            }
        }
        $db->prepare(
            'INSERT INTO invitations (tenant_id, email, token_hash, invited_by_membership_id, team_id, expires_at)
             VALUES (?, ?, ?, ?, ?, ' . hogcare_invite_expiry_expression($db) . ')'
        )->execute([$tenantId, $email, hogcare_token_hash($token), $actor['membershipId'], $teamId, $expires]);
        $invitationId = (int)$db->lastInsertId();
        $roleStmt = $db->prepare('INSERT INTO invitation_roles (invitation_id, role_key) VALUES (?, ?)');
        foreach ($roles as $role) {
            $roleStmt->execute([$invitationId, $role]);
        }
        hogcare_audit($db, $tenantId, $actorUserId, 'invite.created', 'invitation', $invitationId, [
            'roles' => $roles, 'teamId' => $teamId,
        ]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
    return [
        'id' => $invitationId,
        'email' => $email,
        'roles' => $roles,
        'teamId' => $teamId,
        'token' => $token,
        'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', $expires),
    ];
}

function hogcare_list_invitations(PDO $db, int $actorUserId, int $tenantId): array {
    hogcare_invite_actor($db, $actorUserId, $tenantId);
    $stmt = $db->prepare(
        'SELECT i.id, CASE WHEN EXISTS (
                    SELECT 1 FROM tenant_memberships m JOIN users u ON u.id = m.user_id
                    WHERE m.tenant_id = i.tenant_id AND m.offboard_label IS NOT NULL
                      AND LOWER(TRIM(u.email)) = LOWER(TRIM(i.email))
                ) THEN NULL ELSE i.email END AS email, i.team_id, t.name AS team_name, i.expires_at,
                i.accepted_at, i.revoked_at, i.created_at,
                CASE WHEN i.expires_at <= CURRENT_TIMESTAMP THEN 1 ELSE 0 END AS is_expired
         FROM invitations i
         LEFT JOIN teams t ON t.id = i.team_id AND t.tenant_id = i.tenant_id
         WHERE i.tenant_id = ?
         ORDER BY i.created_at DESC, i.id DESC LIMIT 100'
    );
    $stmt->execute([$tenantId]);
    $rows = $stmt->fetchAll();
    $rolesByInvitation = [];
    if ($rows !== []) {
        $ids = array_map(static fn(array $r): int => (int)$r['id'], $rows);
        $roleStmt = $db->prepare(
            'SELECT invitation_id, role_key FROM invitation_roles
             WHERE invitation_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')
             ORDER BY role_key'
        );
        $roleStmt->execute($ids);
        foreach ($roleStmt->fetchAll() as $roleRow) {
            $rolesByInvitation[(int)$roleRow['invitation_id']][] = (string)$roleRow['role_key'];
        }
    }
    $labels = hogcare_tenant_role_labels($db, $tenantId);
    return array_map(static function (array $row) use ($rolesByInvitation, $labels): array {
        $status = $row['accepted_at'] !== null ? 'accepted'
            : ($row['revoked_at'] !== null ? 'revoked'
            : ((int)$row['is_expired'] === 1 ? 'expired' : 'open'));
        $roles = array_values(array_filter(
            $rolesByInvitation[(int)$row['id']] ?? [],
            static fn(string $r): bool => isset($labels[$r])
        ));
        return [
            'id' => (int)$row['id'],
            'email' => $row['email'] === null ? null : (string)$row['email'],
            'roles' => $roles,
            'roleLabels' => array_map(static fn(string $r): string => $labels[$r] ?? $r, $roles),
            'teamId' => $row['team_id'] === null ? null : (int)$row['team_id'],
            'teamName' => $row['team_name'] === null ? null : (string)$row['team_name'],
            'status' => $status,
            'createdAt' => (string)$row['created_at'],
            'expiresAt' => (string)$row['expires_at'],
            'acceptedAt' => $row['accepted_at'] === null ? null : (string)$row['accepted_at'],
            'revokedAt' => $row['revoked_at'] === null ? null : (string)$row['revoked_at'],
        ];
    }, $rows);
}

function hogcare_revoke_invitation(PDO $db, int $actorUserId, int $tenantId, int $invitationId): void {
    $forUpdate = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $db->beginTransaction();
    try {
        // Berechtigung erst in der Transaktion und mit Zeilensperren
        // pruefen (Lock-Reihenfolge Verein -> Mitgliedschaft ->
        // Einladung, wie beim Erstellen): Eine Pruefung vor der
        // Transaktion koennte mit veralteten Berechtigungen widerrufen,
        // wenn Rolle/Mitgliedschaft parallel entzogen wird.
        $tenantLock = $db->prepare('SELECT id FROM tenants WHERE id = ?' . $forUpdate);
        $tenantLock->execute([$tenantId]);
        if (!$tenantLock->fetch()) {
            throw new HogcareInviteException('Dafür fehlt die Berechtigung.', 403);
        }
        hogcare_invite_actor($db, $actorUserId, $tenantId, true);
        $stmt = $db->prepare(
            'SELECT id, accepted_at, revoked_at,
                    CASE WHEN expires_at <= CURRENT_TIMESTAMP THEN 1 ELSE 0 END AS is_expired
             FROM invitations WHERE id = ? AND tenant_id = ?' . $forUpdate
        );
        $stmt->execute([$invitationId, $tenantId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new HogcareInviteException('Einladung nicht gefunden.', 404);
        }
        if ($row['accepted_at'] !== null) {
            throw new HogcareInviteException('Diese Einladung wurde bereits angenommen.', 409);
        }
        if ($row['revoked_at'] !== null) {
            throw new HogcareInviteException('Diese Einladung wurde bereits widerrufen.', 409);
        }
        if ((int)$row['is_expired'] === 1) {
            throw new HogcareInviteException('Diese Einladung ist bereits abgelaufen.', 409);
        }
        $update = $db->prepare(
            'UPDATE invitations SET revoked_at = CURRENT_TIMESTAMP
             WHERE id = ? AND tenant_id = ? AND accepted_at IS NULL AND revoked_at IS NULL'
        );
        $update->execute([$invitationId, $tenantId]);
        if ($update->rowCount() !== 1) {
            throw new HogcareInviteException('Einladung nicht gefunden.', 404);
        }
        hogcare_audit($db, $tenantId, $actorUserId, 'invite.revoked', 'invitation', $invitationId, ['reason' => 'manual']);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}

/** Vorschau fuer das Annahmeformular; ungueltig/abgelaufen/widerrufen = null. */
function hogcare_invitation_preview(PDO $db, string $token): ?array {
    if (!preg_match('/^[A-Za-z0-9_-]{40,200}$/', $token)) {
        return null;
    }
    $stmt = $db->prepare(
        'SELECT i.id, i.tenant_id, i.invited_by_membership_id, i.email, i.expires_at, tn.name AS tenant_name, t.name AS team_name
         FROM invitations i
         JOIN tenants tn ON tn.id = i.tenant_id
         LEFT JOIN teams t ON t.id = i.team_id AND t.tenant_id = i.tenant_id
         WHERE i.token_hash = ? AND i.accepted_at IS NULL AND i.revoked_at IS NULL
           AND i.expires_at > CURRENT_TIMESTAMP LIMIT 1'
    );
    $stmt->execute([hogcare_token_hash($token)]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }
    $roleStmt = $db->prepare('SELECT role_key FROM invitation_roles WHERE invitation_id = ? ORDER BY role_key');
    $roleStmt->execute([(int)$row['id']]);
    $labels = hogcare_tenant_role_labels($db, (int)$row['tenant_id']);
    $roles = array_values(array_filter(
        array_map('strval', $roleStmt->fetchAll(PDO::FETCH_COLUMN)),
        static fn(string $r): bool => isset($labels[$r])
    ));
    // Einladende Person inzwischen deaktiviert/demoted: Link wirkt wie
    // ungueltig (Annahme prueft dasselbe noch einmal mit Sperren).
    if ($roles === [] || !hogcare_invite_inviter_authorized(
        $db, (int)$row['tenant_id'], (int)$row['invited_by_membership_id'], $roles
    )) {
        return null;
    }
    return [
        'tenantName' => (string)$row['tenant_name'],
        'email' => (string)$row['email'],
        'roles' => $roles,
        'roleLabels' => array_map(static fn(string $r): string => $labels[$r] ?? $r, $roles),
        'teamName' => $row['team_name'] === null ? null : (string)$row['team_name'],
        'expiresAt' => (string)$row['expires_at'],
    ];
}

function hogcare_reserve_invitation_attempt(PDO $db, string $ipHash, string $tokenHash): ?int {
    // Wie beim Login: erst eintragen, dann zaehlen, damit parallele
    // Versuche das Limit nicht mit veraltetem Zaehler umgehen.
    $db->prepare('INSERT INTO invitation_attempts (ip_hash, token_hash, success) VALUES (?, ?, 0)')
        ->execute([$ipHash, $tokenHash]);
    $id = (int)$db->lastInsertId();
    $window = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? "created_at >= datetime('now', '-15 minutes')"
        : 'created_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 15 MINUTE)';
    $ip = $db->prepare("SELECT COUNT(*) FROM invitation_attempts WHERE success = 0 AND $window AND ip_hash = ?");
    $ip->execute([$ipHash]);
    $token = $db->prepare("SELECT COUNT(*) FROM invitation_attempts WHERE success = 0 AND $window AND token_hash = ?");
    $token->execute([$tokenHash]);
    if ((int)$ip->fetchColumn() > 30 || (int)$token->fetchColumn() > 10) {
        $db->prepare('DELETE FROM invitation_attempts WHERE id = ?')->execute([$id]);
        return null;
    }
    $db->exec($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? "DELETE FROM invitation_attempts WHERE created_at < datetime('now', '-1 day')"
        : 'DELETE FROM invitation_attempts WHERE created_at < DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 1 DAY)');
    return $id;
}

function hogcare_finish_invitation_attempt(PDO $db, int $id): void {
    $db->prepare('UPDATE invitation_attempts SET success = 1 WHERE id = ?')->execute([$id]);
}

/**
 * Versuch nicht als Fehlversuch werten: Nur ein ungueltiger Token ist
 * ein Rate-Limit-Fehlversuch. Wer den gueltigen Link besitzt, aber z. B.
 * erst einloggen muss (409), darf die eingeladene Person nicht fuer
 * 15 Minuten aussperren koennen.
 */
function hogcare_discard_invitation_attempt(PDO $db, int $id): void {
    $db->prepare('DELETE FROM invitation_attempts WHERE id = ?')->execute([$id]);
}

/**
 * Annahme transaktional: Mitgliedschaft + Rollen (+ Team) und das
 * Einloesen des Tokens passieren gemeinsam oder gar nicht.
 * $sessionUserId ist der eingeloggte Nutzer oder null.
 */
function hogcare_accept_invitation(PDO $db, string $token, string $displayName, string $password, ?int $sessionUserId, string $ipHash): array {
    $tokenHash = hogcare_token_hash($token);
    $attemptId = hogcare_reserve_invitation_attempt($db, $ipHash, $tokenHash);
    if ($attemptId === null) {
        throw new HogcareInviteException('Zu viele Versuche. Bitte warten Sie 15 Minuten.', 429);
    }
    $invalid = static fn(): HogcareInviteException => new HogcareInviteException(
        'Diese Einladung ist ungültig oder abgelaufen. Bitte fordern Sie einen neuen Link an.',
        400,
        'invite_invalid'
    );
    if (!preg_match('/^[A-Za-z0-9_-]{40,200}$/', $token)) {
        throw $invalid();
    }
    $isMysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $forUpdate = $isMysql ? ' FOR UPDATE' : '';
    $ignore = $isMysql ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
    // Verein vorab (ohne Sperre) ermitteln, damit die Lock-Reihenfolge
    // Verein -> Einladung -> Mitgliedschaft dieselbe ist wie beim
    // Erstellen (Supersede) und kein Deadlock entsteht. Der Zustand
    // der Einladung wird danach unter Sperre erneut geprueft.
    $tenantStmt = $db->prepare('SELECT tenant_id FROM invitations WHERE token_hash = ? LIMIT 1');
    $tenantStmt->execute([$tokenHash]);
    $knownTenantId = $tenantStmt->fetchColumn();
    if ($knownTenantId === false) {
        throw $invalid();
    }
    $db->beginTransaction();
    try {
        $tenantLock = $db->prepare('SELECT id FROM tenants WHERE id = ?' . $forUpdate);
        $tenantLock->execute([(int)$knownTenantId]);
        if (!$tenantLock->fetch()) {
            throw $invalid();
        }
        $stmt = $db->prepare(
            'SELECT id, tenant_id, email, team_id, invited_by_membership_id, accepted_at, revoked_at,
                    CASE WHEN expires_at <= CURRENT_TIMESTAMP THEN 1 ELSE 0 END AS is_expired
             FROM invitations WHERE token_hash = ? LIMIT 1' . $forUpdate
        );
        $stmt->execute([$tokenHash]);
        $invitation = $stmt->fetch();
        if (!$invitation || $invitation['accepted_at'] !== null || $invitation['revoked_at'] !== null
            || (int)$invitation['is_expired'] === 1) {
            throw $invalid();
        }
        $invitationId = (int)$invitation['id'];
        $tenantId = (int)$invitation['tenant_id'];
        // Defensiv normalisieren (Alt-Zeilen), Erstellen speichert normalisiert.
        $email = hogcare_normalize_email((string)$invitation['email']);
        $roleStmt = $db->prepare('SELECT role_key FROM invitation_roles WHERE invitation_id = ? ORDER BY role_key');
        $roleStmt->execute([$invitationId]);
        $labels = hogcare_tenant_role_labels($db, $tenantId);
        $roles = array_values(array_filter(
            array_map('strval', $roleStmt->fetchAll(PDO::FETCH_COLUMN)),
            static fn(string $r): bool => isset($labels[$r])
        ));
        if ($roles === []) {
            throw $invalid();
        }
        // Einladende Berechtigung erneut pruefen: Wurde die einladende
        // Person seit dem Erstellen deaktiviert oder demoted, vergibt
        // der Link keine Rollen mehr. Einladung bleibt offen (Rollback),
        // ein berechtigtes Mitglied kann widerrufen/neu ausstellen.
        if (!hogcare_invite_inviter_authorized(
            $db, $tenantId, (int)$invitation['invited_by_membership_id'], $roles, true
        )) {
            throw new HogcareInviteException(
                'Diese Einladung kann derzeit nicht angenommen werden. Bitte wenden Sie sich an den Verein, damit die Einladung geprüft wird.',
                409,
                'invite_inviter_unauthorized'
            );
        }

        // Normalisiert vergleichen wie die UI: Bestandskonten (z. B.
        // Bootstrap) koennen Grossschreibung enthalten, Einladungen
        // sind normalisiert. Nicht auf DB-Collation verlassen. Bei
        // Alt-Duplikaten nur in Schreibweise gewinnt die Session.
        $userStmt = $db->prepare(
            'SELECT id, is_active FROM users WHERE LOWER(TRIM(email)) = ?' . $forUpdate
        );
        $userStmt->execute([$email]);
        $existing = null;
        foreach ($userStmt->fetchAll() as $candidate) {
            $existing ??= $candidate;
            if ($sessionUserId !== null && (int)$candidate['id'] === $sessionUserId) {
                $existing = $candidate;
                break;
            }
        }
        $isNewUser = false;
        if ($existing) {
            // Bestehendes Konto: nie Name/Passwort ueberschreiben und nie
            // ohne Login uebernehmen (kein Account-Takeover per Link).
            if ($sessionUserId === null || $sessionUserId !== (int)$existing['id'] || (int)$existing['is_active'] !== 1) {
                throw new HogcareInviteException(
                    'Für diese E-Mail-Adresse gibt es bereits ein Konto. Bitte melden Sie sich mit dieser E-Mail-Adresse an und öffnen Sie den Einladungslink danach erneut.',
                    409,
                    'existing_user_login_required'
                );
            }
            $userId = (int)$existing['id'];
        } else {
            if ($sessionUserId !== null) {
                throw new HogcareInviteException(
                    'Sie sind mit einem anderen Konto angemeldet. Bitte melden Sie sich ab und öffnen Sie den Einladungslink erneut.',
                    409,
                    'logout_required'
                );
            }
            $displayName = trim($displayName);
            if (mb_strlen($displayName) < 2 || mb_strlen($displayName) > 160) {
                throw new HogcareInviteException('Bitte geben Sie Ihren Namen an (2 bis 160 Zeichen).', 400);
            }
            if (mb_strlen($password) < HOGCARE_INVITE_PASSWORD_MIN || strlen($password) > 1024) {
                throw new HogcareInviteException(
                    'Das Passwort muss mindestens ' . HOGCARE_INVITE_PASSWORD_MIN . ' Zeichen lang sein.',
                    400
                );
            }
            $db->prepare('INSERT INTO users (email, password_hash, display_name, is_active) VALUES (?, ?, ?, 1)')
                ->execute([$email, password_hash($password, PASSWORD_ARGON2ID), $displayName]);
            $userId = (int)$db->lastInsertId();
            $isNewUser = true;
        }

        // Token atomar einloesen: nur ein paralleler Versuch gewinnt.
        $claim = $db->prepare(
            'UPDATE invitations SET accepted_at = CURRENT_TIMESTAMP, accepted_by_user_id = ?
             WHERE id = ? AND accepted_at IS NULL AND revoked_at IS NULL
               AND expires_at > CURRENT_TIMESTAMP'
        );
        $claim->execute([$userId, $invitationId]);
        if ($claim->rowCount() !== 1) {
            throw $invalid();
        }

        $legacyRole = in_array('admin', $roles, true) ? 'admin' : 'member';
        $membershipStmt = $db->prepare(
            'SELECT id, role_key, is_active, offboarded_at, offboard_label FROM tenant_memberships WHERE tenant_id = ? AND user_id = ? LIMIT 1' . $forUpdate
        );
        $membershipStmt->execute([$tenantId, $userId]);
        $membership = $membershipStmt->fetch();
        $reactivated = false;
        $previousRoles = [];
        if ($membership) {
            $membershipId = (int)$membership['id'];
            if (($membership['offboarded_at'] ?? null) !== null || ($membership['offboard_label'] ?? null) !== null) {
                // Endgueltig verabschiedet: auch wenn eine aeltere
                // App-Version is_active zurueckgesetzt hat, darf eine
                // Einladung keine Rollen mehr vergeben.
                throw new HogcareInviteException('Diese Mitgliedschaft wurde endgültig verabschiedet.', 409, 'membership_offboarded');
            }
            if ((int)$membership['is_active'] !== 1) {
                throw new HogcareInviteException('Diese Mitgliedschaft muss durch die Verwaltung reaktiviert werden.', 409, 'membership_inactive');
            } else {
                // Aktive Mitgliedschaft: Einladungsrollen kommen hinzu,
                // vorhandene Admin-Legacyrolle wird nie gesenkt.
                $keptRole = $legacyRole === 'admin' || (string)$membership['role_key'] === 'admin' ? 'admin' : 'member';
                $db->prepare('UPDATE tenant_memberships SET is_active = 1, role_key = ? WHERE id = ?')
                    ->execute([$keptRole, $membershipId]);
            }
        } else {
            $db->prepare('INSERT INTO tenant_memberships (tenant_id, user_id, role_key, is_active) VALUES (?, ?, ?, 1)')
                ->execute([$tenantId, $userId, $legacyRole]);
            $membershipId = (int)$db->lastInsertId();
        }
        $roleInsert = $db->prepare("$ignore INTO membership_roles (membership_id, role_key) VALUES (?, ?)");
        foreach ($roles as $role) {
            $roleInsert->execute([$membershipId, $role]);
        }

        $teamId = $invitation['team_id'] === null ? null : (int)$invitation['team_id'];
        $teamJoined = false;
        if ($teamId !== null) {
            // Versprochenes Team nicht still weglassen: Wurde es seit
            // dem Erstellen deaktiviert (oder entfernt), Annahme
            // ablehnen und alles zurueckrollen. Die Einladung bleibt
            // offen, bis das Team wieder aktiv ist oder ein neuer
            // Link erstellt wird. FOR UPDATE serialisiert gegen ein
            // paralleles Deaktivieren.
            $teamStmt = $db->prepare('SELECT is_active FROM teams WHERE id = ? AND tenant_id = ?' . $forUpdate);
            $teamStmt->execute([$teamId, $tenantId]);
            $team = $teamStmt->fetch();
            if (!$team || (int)$team['is_active'] !== 1) {
                throw new HogcareInviteException(
                    'Das in dieser Einladung vorgesehene Team ist nicht mehr aktiv. Bitte wenden Sie sich an den Verein, damit die Einladung angepasst wird.',
                    409,
                    'invite_team_inactive'
                );
            }
            $db->prepare("$ignore INTO team_members (tenant_id, team_id, membership_id, team_role) VALUES (?, ?, ?, 'member')")
                ->execute([$tenantId, $teamId, $membershipId]);
            $teamJoined = true;
        }

        hogcare_audit($db, $tenantId, $userId, 'invite.accepted', 'invitation', $invitationId, [
            'roles' => $roles, 'teamId' => $teamJoined ? $teamId : null, 'existingUser' => !$isNewUser,
            'reactivated' => $reactivated,
            'previousRoles' => $reactivated ? $previousRoles : [],
        ]);
        $db->commit();
    } catch (HogcareInviteException $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        // Nur ein ungueltiger Token zaehlt als Fehlversuch; 409-Faelle
        // und Validierungsfehler bei gueltigem Link nicht (sonst kann
        // ein Linkbesitzer die eingeladene Person aussperren).
        if ($e->errorCode !== 'invite_invalid') {
            hogcare_discard_invitation_attempt($db, $attemptId);
        }
        throw $e;
    } catch (PDOException $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        // Parallele Annahme derselben E-Mail ueber einen zweiten Link:
        // das Konto existiert jetzt, also sicherer Login-Weg statt Fehler 500.
        if ((string)$e->getCode() === '23000') {
            hogcare_discard_invitation_attempt($db, $attemptId);
            throw new HogcareInviteException(
                'Für diese E-Mail-Adresse gibt es bereits ein Konto. Bitte melden Sie sich mit dieser E-Mail-Adresse an und öffnen Sie den Einladungslink danach erneut.',
                409,
                'existing_user_login_required'
            );
        }
        throw $e;
    }
    hogcare_finish_invitation_attempt($db, $attemptId);
    return ['userId' => $userId, 'tenantId' => $tenantId, 'isNewUser' => $isNewUser];
}
