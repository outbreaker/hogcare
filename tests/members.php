<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/members-lib.php';
require_once __DIR__ . '/../public/api/invitations-lib.php';
function check(bool $value, string $message): void {
    if (!$value) { fwrite(STDERR, "FAIL: $message\n"); exit(1); }
}
function membersError(callable $fn, int $status): void {
    try { $fn(); } catch (HogcareMembersException $e) { check($e->status === $status, 'error status'); return; }
    check(false, 'expected error');
}
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { echo "members tests skipped (sqlite missing)\n"; exit(0); }
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY)');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, display_name TEXT, is_active INTEGER, memberships_disabled INTEGER DEFAULT 0)');
$db->exec('CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, role_key TEXT, is_active INTEGER,
    deactivated_at TEXT, deactivated_by_user_id INTEGER, reactivated_at TEXT, reactivated_by_user_id INTEGER,
    offboarded_at TEXT, offboarded_by_user_id INTEGER, pseudonymized_at TEXT, pseudonymized_by_user_id INTEGER, offboard_label TEXT)');
$db->exec('CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)');
$db->exec('CREATE TABLE auth_sessions (id INTEGER PRIMARY KEY, user_id INTEGER, revoked_at TEXT)');
$db->exec('CREATE TABLE invitations (id INTEGER PRIMARY KEY, tenant_id INTEGER, email TEXT, accepted_at TEXT, revoked_at TEXT)');
$db->exec('CREATE TABLE teams (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT)');
$db->exec('CREATE TABLE team_members (tenant_id INTEGER, team_id INTEGER, membership_id INTEGER, team_role TEXT)');
$db->exec('CREATE TABLE cases (id INTEGER PRIMARY KEY, tenant_id INTEGER, case_number TEXT, status TEXT)');
$db->exec('CREATE TABLE case_assignments (id INTEGER PRIMARY KEY, tenant_id INTEGER, case_id INTEGER, membership_id INTEGER, ended_at TEXT)');
$db->exec('CREATE TABLE shift_slots (id INTEGER PRIMARY KEY, tenant_id INTEGER, shift_date TEXT, label TEXT, is_active INTEGER, starts_at TEXT)');
$db->exec('CREATE TABLE shift_participations (id INTEGER PRIMARY KEY, tenant_id INTEGER, slot_id INTEGER, membership_id INTEGER, ended_at TEXT)');
$db->exec('CREATE TABLE places (id INTEGER PRIMARY KEY, tenant_id INTEGER, owner_membership_id INTEGER, name TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE audit_events (id INTEGER PRIMARY KEY, tenant_id INTEGER, actor_user_id INTEGER, action TEXT, event_type TEXT, entity_type TEXT, entity_id TEXT, metadata TEXT)');
$db->exec("INSERT INTO tenants VALUES (1),(2);
 INSERT INTO users (id,email,display_name,is_active) VALUES
 (1,'a@example.invalid','A',1),(2,'b@example.invalid','B',1),(3,'c@example.invalid','C',1),(4,'d@example.invalid','D',1);
 INSERT INTO tenant_memberships (id,tenant_id,user_id,role_key,is_active) VALUES
 (1,1,1,'admin',1),(2,1,2,'member',1),(3,1,3,'admin',1),(4,2,2,'member',1),(5,1,4,'member',1);
 INSERT INTO membership_roles VALUES (1,'admin'),(2,'labor'),(3,'admin'),(4,'labor'),(5,'stationsleitung');
 INSERT INTO auth_sessions VALUES (1,2,NULL),(2,2,NULL),(3,4,NULL);
 INSERT INTO invitations VALUES (1,1,'B@example.invalid',NULL,NULL),(2,2,'b@example.invalid',NULL,NULL);
 INSERT INTO teams VALUES (1,1,'Team');
 INSERT INTO team_members VALUES (1,1,2,'leader');
 INSERT INTO cases VALUES (1,1,'2026-TEST-1','aktiv');
 INSERT INTO case_assignments VALUES (1,1,1,2,NULL);
 INSERT INTO shift_slots VALUES (1,1,'2099-01-01','Dienst',1,'09:00:00');
 INSERT INTO shift_participations VALUES (1,1,1,2,NULL);
 INSERT INTO places VALUES (1,1,2,'Außenplatz Test',1),(2,1,2,'Inaktiv',0),(3,2,2,'Fremd',1)");
membersError(fn() => hogcare_members_transition($db, 1, 1, 1, 'deactivate'), 403);
membersError(fn() => hogcare_members_transition($db, 4, 1, 3, 'deactivate'), 403);
membersError(fn() => hogcare_members_transition($db, 1, 1, 4, 'deactivate'), 404);
hogcare_members_transition($db, 1, 1, 2, 'deactivate');
check((int)$db->query('SELECT is_active FROM users WHERE id=2')->fetchColumn() === 1, 'other tenant retains global user');
check((int)$db->query('SELECT COUNT(*) FROM auth_sessions WHERE user_id=2 AND revoked_at IS NULL')->fetchColumn() === 0, 'all sessions revoked');
check($db->query('SELECT revoked_at FROM invitations WHERE id=1')->fetchColumn() !== null, 'tenant invitation revoked');
check($db->query('SELECT revoked_at FROM invitations WHERE id=2')->fetchColumn() === null, 'other tenant invitation preserved');
check($db->query('SELECT role_key FROM membership_roles WHERE membership_id=2')->fetchColumn() === 'labor', 'deactivation retains roles');
$deactivated = array_values(array_filter(hogcare_members_list($db, hogcare_members_actor($db, 1, 1))['members'], fn(array $m): bool => $m['id'] === 2))[0];
check($deactivated['displayName'] === 'B' && $deactivated['email'] === 'b@example.invalid' && $deactivated['canReactivate'], 'deactivation preserves identity and permits reactivation');
$before = $db->query('SELECT deactivated_at, deactivated_by_user_id FROM tenant_memberships WHERE id=2')->fetch();
hogcare_members_transition($db, 1, 1, 2, 'offboard');
$after = $db->query('SELECT * FROM tenant_memberships WHERE id=2')->fetch();
check($after['deactivated_at'] === $before['deactivated_at'] && $after['deactivated_by_user_id'] === $before['deactivated_by_user_id'], 'original deactivation metadata retained');
check($after['offboard_label'] === 'Ehemaliges Mitglied #2', 'tenant label');
check($after['offboarded_at'] === $after['pseudonymized_at']
    && abs((new DateTimeImmutable($after['offboarded_at'], new DateTimeZone('Europe/Berlin')))->getTimestamp() - time()) < 120,
    'offboarded/pseudonymized Berlin-Wandzeit, nicht UTC-Sessionzeit');
check((int)$db->query('SELECT COUNT(*) FROM membership_roles WHERE membership_id=2')->fetchColumn() === 0, 'roles ended');
$members = hogcare_members_list($db, hogcare_members_actor($db, 1, 1))['members'];
$target = array_values(array_filter($members, fn(array $m): bool => $m['id'] === 2))[0];
check($target['email'] === null && $target['userId'] === null && count($target['cases']) === 1 && count($target['places']) === 1 && $target['places'][0]['name'] === 'Außenplatz Test' && count($target['shifts']) === 1 && count($target['teams']) === 1, 'private pending handovers incl places');
check((int)$db->query("SELECT COUNT(*) FROM audit_events WHERE action='member.handover_pending'")->fetchColumn() === 6, 'handover IDs audited at both transitions');
$auditCount = (int)$db->query('SELECT COUNT(*) FROM audit_events')->fetchColumn();
hogcare_members_transition($db, 1, 1, 2, 'offboard');
check((int)$db->query('SELECT COUNT(*) FROM audit_events')->fetchColumn() === $auditCount, 'retry idempotent');
membersError(fn() => hogcare_members_transition($db, 1, 1, 2, 'reactivate'), 409);
hogcare_members_transition($db, 1, 1, 5, 'deactivate');
check((int)$db->query('SELECT is_active FROM users WHERE id=4')->fetchColumn() === 0, 'last membership disables user');
$db->exec("INSERT INTO invitations VALUES (3,1,'d@example.invalid',NULL,NULL)");
hogcare_members_transition($db, 1, 1, 5, 'reactivate');
check((int)$db->query('SELECT is_active FROM users WHERE id=4')->fetchColumn() === 1, 'reactivation restores user');
check($db->query('SELECT revoked_at FROM invitations WHERE id=3')->fetchColumn() !== null, 'invitation created while inactive revoked on reactivation');
check($db->query('SELECT revoked_at FROM auth_sessions WHERE id=3')->fetchColumn() !== null, 'reactivation does not restore session');
hogcare_members_transition($db, 1, 1, 3, 'deactivate');
check((int)$db->query('SELECT is_active FROM tenant_memberships WHERE id=3')->fetchColumn() === 0, 'admin may deactivate another admin');
membersError(fn() => hogcare_members_transition($db, 4, 1, 1, 'deactivate'), 403);
$auditCount = (int)$db->query('SELECT COUNT(*) FROM audit_events')->fetchColumn();
membersError(fn() => hogcare_members_transition($db, 1, 1, 1, 'deactivate'), 409);
check((int)$db->query('SELECT is_active FROM tenant_memberships WHERE id=1')->fetchColumn() === 1
    && (int)$db->query('SELECT COUNT(*) FROM audit_events')->fetchColumn() === $auditCount, 'last admin rejected without changes');
$db->exec("CREATE TRIGGER fail_member_audit BEFORE INSERT ON audit_events WHEN NEW.action='member.reactivate' BEGIN SELECT RAISE(ABORT, 'audit failure'); END");
try { hogcare_members_transition($db, 1, 1, 3, 'reactivate'); check(false, 'audit failure expected'); } catch (PDOException) {}
check((int)$db->query('SELECT is_active FROM tenant_memberships WHERE id=3')->fetchColumn() === 0, 'audit failure rolls back transition');
// Legacy-Reaktivierung (aeltere App-Version setzt is_active zurueck)
// darf ein endgueltiges Offboarding nicht rueckgaengig machen.
$db->exec("UPDATE tenant_memberships SET is_active = 1 WHERE id = 2");
$db->exec("INSERT INTO membership_roles VALUES (2,'admin')");
$db->exec('UPDATE users SET is_active = 1 WHERE id = 2');
membersError(fn() => hogcare_members_actor($db, 2, 1), 404);
check(!hogcare_can($db, 2, 1, 'members.manage'), 'offboarded admin has no permission despite legacy reactivation');
$db->beginTransaction();
check(hogcare_write_actor($db, 1, 2, 2) === null, 'offboarded writer rejected despite legacy reactivation');
$db->rollBack();
// Schichtfilter um Berliner Mitternacht: 2026-07-02 00:30 Berlin ist
// 2026-07-01 22:30 UTC. Vergangene Berlin-Schichten duerfen nicht als
// zukuenftig erscheinen, zukuenftige Berlin-Schichten nicht fehlen.
$db->exec("INSERT INTO shift_slots VALUES
 (2,1,'2026-07-01','Berlin gestern spaet',1,'23:59:00'),
 (3,1,'2026-07-02','Berlin heute vergangen',1,'00:15:00'),
 (4,1,'2026-07-02','Berlin heute zukuenftig',1,'00:45:00'),
 (5,1,'2026-07-03','Berlin morgen',1,'00:15:00');
 INSERT INTO shift_participations VALUES
 (2,1,2,2,NULL),(3,1,3,2,NULL),(4,1,4,2,NULL),(5,1,5,2,NULL)");
$midnightMembers = hogcare_members_list($db, hogcare_members_actor($db, 1, 1),
    new DateTimeImmutable('2026-07-02 00:30:00', new DateTimeZone('Europe/Berlin')))['members'];
$midnightTarget = array_values(array_filter($midnightMembers, fn(array $m): bool => $m['id'] === 2))[0];
$midnightLabels = array_column($midnightTarget['shifts'], 'label');
check(in_array('Berlin heute zukuenftig', $midnightLabels, true)
    && in_array('Berlin morgen', $midnightLabels, true)
    && !in_array('Berlin gestern spaet', $midnightLabels, true)
    && !in_array('Berlin heute vergangen', $midnightLabels, true),
    'Schichtfilter Berliner Mitternacht statt UTC-Datum');

// Personenrollen bearbeiten (#259 Scheibe 1), frische DB.
$db2 = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
foreach ([
 'CREATE TABLE tenants (id INTEGER PRIMARY KEY)',
 'CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, display_name TEXT, is_active INTEGER, memberships_disabled INTEGER DEFAULT 0)',
 'CREATE TABLE tenant_memberships (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, role_key TEXT, is_active INTEGER, offboarded_at TEXT, offboard_label TEXT)',
 'CREATE TABLE membership_roles (membership_id INTEGER, role_key TEXT)',
 'CREATE TABLE audit_events (id INTEGER PRIMARY KEY, tenant_id INTEGER, actor_user_id INTEGER, action TEXT, event_type TEXT, entity_type TEXT, entity_id TEXT, metadata TEXT)',
] as $sql) { $db2->exec($sql); }
$db2->exec("INSERT INTO tenants VALUES (1),(2);
 INSERT INTO users (id,email,display_name,is_active) VALUES
 (1,'a@example.invalid','A',1),(2,'b@example.invalid','B',1),(3,'c@example.invalid','C',1),(4,'d@example.invalid','D',1),(5,'e@example.invalid','E',1);
 INSERT INTO tenant_memberships (id,tenant_id,user_id,role_key,is_active) VALUES
 (1,1,1,'admin',1),(2,1,2,'member',1),(3,1,3,'member',1),(4,1,4,'member',1),(5,2,5,'member',1),(6,1,5,'member',0);
 INSERT INTO membership_roles VALUES (1,'admin'),(2,'stationsleitung'),(3,'labor'),(4,'stationspersonal'),(5,'admin'),(6,'labor')");
$rolesOf = fn(int $id): array => $db2->query("SELECT role_key FROM membership_roles WHERE membership_id=$id ORDER BY role_key")->fetchAll(PDO::FETCH_COLUMN);
// Stationsleitung darf Nicht-Admin-Rollen ändern.
hogcare_members_update_roles($db2, 2, 1, 3, ['labor', 'innenpaeppler'], ['labor']);
check($rolesOf(3) === ['innenpaeppler', 'labor'], 'stationsleitung edits roles');
$audit = $db2->query("SELECT metadata FROM audit_events WHERE action='member.roles_updated' ORDER BY id DESC LIMIT 1")->fetchColumn();
check(str_contains((string)$audit, 'previous_roles') && str_contains((string)$audit, 'new_roles'), 'audit old/new');
// Stationsleitung: kein Admin vergeben, keine Admin-Person bearbeiten.
membersError(fn() => hogcare_members_update_roles($db2, 2, 1, 3, ['admin'], ['innenpaeppler','labor']), 403);
membersError(fn() => hogcare_members_update_roles($db2, 2, 1, 1, ['admin', 'labor'], ['admin']), 403);
check($rolesOf(3) === ['innenpaeppler', 'labor'], 'no partial change on 403');
// Stationspersonal/Labor: kein Bearbeiten.
membersError(fn() => hogcare_members_update_roles($db2, 4, 1, 3, ['labor'], ['innenpaeppler','labor']), 403);
membersError(fn() => hogcare_members_update_roles($db2, 3, 1, 4, ['labor'], ['stationspersonal']), 403);
// Fremder Verein 404, unbekannt/leer 422, veraltet 409, deaktiviert 409.
membersError(fn() => hogcare_members_update_roles($db2, 1, 1, 5, ['labor'], ['admin']), 404);
membersError(fn() => hogcare_members_update_roles($db2, 1, 1, 3, ['gibtsnicht'], ['innenpaeppler','labor']), 422);
membersError(fn() => hogcare_members_update_roles($db2, 1, 1, 3, [], ['innenpaeppler','labor']), 422);
membersError(fn() => hogcare_members_update_roles($db2, 1, 1, 3, ['labor'], ['tierarzt']), 409);
membersError(fn() => hogcare_members_update_roles($db2, 1, 1, 6, ['labor'], ['labor']), 409);
// Eigene kritische Rolle geschützt; letzter Admin geschützt.
membersError(fn() => hogcare_members_update_roles($db2, 2, 1, 2, ['stationspersonal'], ['stationsleitung']), 403);
membersError(fn() => hogcare_members_update_roles($db2, 1, 1, 1, ['stationsleitung'], ['admin']), 403);
// Admin darf Admin vergeben, danach darf anderer Admin entziehen.
hogcare_members_update_roles($db2, 1, 1, 3, ['admin', 'labor'], ['innenpaeppler', 'labor']);
check($rolesOf(3) === ['admin', 'labor'], 'admin grants admin');
hogcare_members_update_roles($db2, 3, 1, 1, ['stationsleitung'], ['admin']);
check($rolesOf(1) === ['stationsleitung'], 'second admin may demote first');
echo "members roles tests ok\n";
echo "members tests ok\n";
