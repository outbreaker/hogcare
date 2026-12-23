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
    $db->prepare(
        'INSERT INTO audit_events (tenant_id, actor_user_id, event_type, entity_type, entity_id, metadata)
         VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([
        $tenantId, $actorUserId, $eventType, $entityType, $entityId,
        $metadata === [] ? null : json_encode($metadata, JSON_UNESCAPED_UNICODE),
    ]);
}

/** Mitgliedschaft + Rollen des Akteurs, wenn er einladen darf. */
function hogcare_invite_actor(PDO $db, int $userId, int $tenantId): array {
    $stmt = $db->prepare(
        'SELECT m.id, m.role_key FROM tenant_memberships m
         JOIN users u ON u.id = m.user_id
         WHERE m.user_id = ? AND m.tenant_id = ? AND m.is_active = 1 AND u.is_active = 1 LIMIT 1'
    );
    $stmt->execute([$userId, $tenantId]);
    $membership = $stmt->fetch();
    // Gleicher Fehler fuer Nichtmitglied und fehlende Berechtigung:
    // kein Rueckschluss auf fremde Vereine moeglich.
    if (!$membership) {
        throw new HogcareInviteException('Dafür fehlt die Berechtigung.', 403);
    }
    $roles = hogcare_membership_roles($db, (int)$membership['id'], (string)$membership['role_key']);
    foreach ($roles as $role) {
        if (hogcare_role_can($role, 'members.invite')) {
            return ['membershipId' => (int)$membership['id'], 'roles' => $roles];
        }
    }
    throw new HogcareInviteException('Dafür fehlt die Berechtigung.', 403);
}

/** Vergabebare Rollen: Admin alle, sonst nur die eigenen Rollen. */
function hogcare_invite_assignable_roles(array $actorRoles): array {
    return in_array('admin', $actorRoles, true) ? array_keys(HOGCARE_ROLES) : array_values($actorRoles);
}

function hogcare_invite_expiry_expression(PDO $db): string {
    return $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? "datetime(?, 'unixepoch')"
        : 'FROM_UNIXTIME(?)';
}

function hogcare_create_invitation(PDO $db, int $actorUserId, int $tenantId, string $email, array $roles, ?int $teamId): array {
    $actor = hogcare_invite_actor($db, $actorUserId, $tenantId);
    $email = hogcare_normalize_email($email);
    if (!hogcare_valid_email($email)) {
        throw new HogcareInviteException('Bitte geben Sie eine gültige E-Mail-Adresse an.', 400);
    }
    $roles = array_values(array_unique(array_filter($roles, 'is_string')));
    if ($roles === []) {
        throw new HogcareInviteException('Bitte wählen Sie mindestens eine Rolle.', 400);
    }
    foreach ($roles as $role) {
        if (!isset(HOGCARE_ROLES[$role])) {
            throw new HogcareInviteException('Unbekannte Rolle.', 400);
        }
    }
    $assignable = hogcare_invite_assignable_roles($actor['roles']);
    foreach ($roles as $role) {
        if (!in_array($role, $assignable, true)) {
            throw new HogcareInviteException('Diese Rolle dürfen Sie nicht vergeben.', 403);
        }
    }
    if ($teamId !== null) {
        $team = $db->prepare('SELECT id FROM teams WHERE id = ? AND tenant_id = ? AND is_active = 1');
        $team->execute([$teamId, $tenantId]);
        if (!$team->fetch()) {
            throw new HogcareInviteException('Das gewählte Team gibt es in diesem Verein nicht.', 400);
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
        'SELECT i.id, i.email, i.team_id, t.name AS team_name, i.expires_at,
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
    return array_map(static function (array $row) use ($rolesByInvitation): array {
        $status = $row['accepted_at'] !== null ? 'accepted'
            : ($row['revoked_at'] !== null ? 'revoked'
            : ((int)$row['is_expired'] === 1 ? 'expired' : 'open'));
        $roles = array_values(array_filter(
            $rolesByInvitation[(int)$row['id']] ?? [],
            static fn(string $r): bool => isset(HOGCARE_ROLES[$r])
        ));
        return [
            'id' => (int)$row['id'],
            'email' => (string)$row['email'],
            'roles' => $roles,
            'roleLabels' => array_map(static fn(string $r): string => HOGCARE_ROLES[$r], $roles),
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
    hogcare_invite_actor($db, $actorUserId, $tenantId);
    $forUpdate = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $db->beginTransaction();
    try {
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
        'SELECT i.id, i.email, i.expires_at, tn.name AS tenant_name, t.name AS team_name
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
    $roles = array_values(array_filter(
        array_map('strval', $roleStmt->fetchAll(PDO::FETCH_COLUMN)),
        static fn(string $r): bool => isset(HOGCARE_ROLES[$r])
    ));
    return [
        'tenantName' => (string)$row['tenant_name'],
        'email' => (string)$row['email'],
        'roles' => $roles,
        'roleLabels' => array_map(static fn(string $r): string => HOGCARE_ROLES[$r], $roles),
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
    $db->beginTransaction();
    try {
        $stmt = $db->prepare(
            'SELECT id, tenant_id, email, team_id, accepted_at, revoked_at,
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
        $email = (string)$invitation['email'];
        $roleStmt = $db->prepare('SELECT role_key FROM invitation_roles WHERE invitation_id = ? ORDER BY role_key');
        $roleStmt->execute([$invitationId]);
        $roles = array_values(array_filter(
            array_map('strval', $roleStmt->fetchAll(PDO::FETCH_COLUMN)),
            static fn(string $r): bool => isset(HOGCARE_ROLES[$r])
        ));
        if ($roles === []) {
            throw $invalid();
        }

        $userStmt = $db->prepare('SELECT id, is_active FROM users WHERE email = ? LIMIT 1' . $forUpdate);
        $userStmt->execute([$email]);
        $existing = $userStmt->fetch();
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
            'SELECT id, role_key FROM tenant_memberships WHERE tenant_id = ? AND user_id = ? LIMIT 1' . $forUpdate
        );
        $membershipStmt->execute([$tenantId, $userId]);
        $membership = $membershipStmt->fetch();
        if ($membership) {
            $membershipId = (int)$membership['id'];
            // Vorhandene Admin-Legacyrolle nie durch eine Einladung senken.
            $keptRole = $legacyRole === 'admin' || (string)$membership['role_key'] === 'admin' ? 'admin' : 'member';
            $db->prepare('UPDATE tenant_memberships SET is_active = 1, role_key = ? WHERE id = ?')
                ->execute([$keptRole, $membershipId]);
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
        ]);
        $db->commit();
    } catch (HogcareInviteException $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $e;
    } catch (PDOException $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        // Parallele Annahme derselben E-Mail ueber einen zweiten Link:
        // das Konto existiert jetzt, also sicherer Login-Weg statt Fehler 500.
        if ((string)$e->getCode() === '23000') {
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
