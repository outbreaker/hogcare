<?php
declare(strict_types=1);

function resetFail(string $message, int $status = 1): never
{
    fwrite(STDERR, $message . "\n");
    exit($status);
}

$dryRun = in_array('--dry-run', $argv, true);
if (count($argv) !== ($dryRun ? 2 : 1)) {
    resetFail("Verwendung: php scripts/rotate-demo-tenant.php [--dry-run]", 2);
}

$environment = getenv('HOGCARE_ENVIRONMENT');
$enabled = getenv('HOGCARE_TEST_RESET_ENABLED');
$confirmation = getenv('HOGCARE_RESET_CONFIRMATION');
$database = getenv('DB_DATABASE');
$host = getenv('DB_HOST');
$user = getenv('DB_USER');
$password = getenv('DB_PASSWORD');
$allowedTarget = getenv('HOGCARE_RESET_ALLOWED_TARGET');

if ($environment !== 'dev' || $enabled !== 'true') {
    resetFail('Abbruch: Testumgebung nicht ausdrücklich freigegeben.');
}
if ($confirmation !== 'RESET') {
    resetFail('Abbruch: Bestätigung muss exakt RESET lauten.');
}
if (!is_string($database) || !preg_match('/^[A-Za-z0-9_-]+$/', $database)
    || preg_match('/(^|[_-])(prod|production|live)([_-]|$)/i', $database)) {
    resetFail('Abbruch: Datenbankname ist nicht als Testdatenbank zulässig.');
}
if (!is_string($host) || !preg_match('/^[A-Za-z0-9.:-]+$/', $host)
    || preg_match('/(^|[.-])(prod|production|live)([.-]|$)/i', $host)) {
    resetFail('Abbruch: Datenbankhost ist nicht als Testziel zulässig.');
}
// Fail-closed Allowlist statt Namensheuristik: Das exakte Ziel
// "<host>/<datenbank>" muss getrennt von den DB-Secrets konfiguriert
// sein (GitHub-Environment-Variable im dev-Environment, nicht aus
// DB_HOST/DB_DATABASE abgeleitet). Fehlt sie oder weicht das
// konfigurierte DB-Ziel ab, wird nichts angefasst - auch eine
// Prod-DB namens *_demo auf einem neutralen Host scheitert hier,
// solange sie nicht ausdrücklich als einziges Reset-Ziel eingetragen
// wurde. Host-Vergleich case-insensitiv ohne abschließenden Punkt,
// Datenbankname exakt.
$normalizeHost = static fn(string $value): string => rtrim(strtolower(trim($value)), '.');
$allowedParts = is_string($allowedTarget) ? explode('/', trim($allowedTarget)) : [];
if (count($allowedParts) !== 2
    || $normalizeHost($allowedParts[0]) !== $normalizeHost($host)
    || $allowedParts[1] !== $database) {
    resetFail('Abbruch: Datenbankziel steht nicht exakt auf der Reset-Allowlist (HOGCARE_RESET_ALLOWED_TARGET).');
}
if (!is_string($user) || $user === '' || !is_string($password) || $password === '') {
    resetFail('Abbruch: Datenbankkonfiguration unvollständig.');
}

try {
    $stage = 'Datenbankverbindung';
    $db = new PDO(
        'mysql:host=' . $host . ';dbname=' . $database . ';charset=utf8mb4',
        $user,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
    $db->exec("SET time_zone = '+00:00'");
    $lock = $db->query("SELECT GET_LOCK('hogcare-demo-tenant-rotation', 10)")->fetchColumn();
    if ((int)$lock !== 1) {
        resetFail('Abbruch: Reset-Sperre konnte nicht erworben werden.');
    }

    $stage = 'Quellmandant prüfen';
    $source = $db->query("SELECT id FROM tenants WHERE slug = 'demo-ev' FOR UPDATE")->fetchColumn();
    if ($source === false) {
        resetFail('Abbruch: Aktiver Demo-Mandant fehlt; es wurde nichts geändert.');
    }
    $sourceId = (int)$source;

    $membershipCount = $db->prepare(
        'SELECT COUNT(*) FROM tenant_memberships WHERE tenant_id = ?'
    );
    $membershipCount->execute([$sourceId]);
    if ((int)$membershipCount->fetchColumn() === 0) {
        resetFail('Abbruch: Im aktiven Demo-Mandanten fehlen Mitgliedschaften; es wurde nichts geändert.');
    }

    $before = [
        'stations' => (int)$db->query("SELECT COUNT(*) FROM stations WHERE tenant_id = $sourceId")->fetchColumn(),
        'tenant_memberships' => (int)$db->query("SELECT COUNT(*) FROM tenant_memberships WHERE tenant_id = $sourceId")->fetchColumn(),
        'teams' => (int)$db->query("SELECT COUNT(*) FROM teams WHERE tenant_id = $sourceId")->fetchColumn(),
        'places' => (int)$db->query("SELECT COUNT(*) FROM places WHERE tenant_id = $sourceId")->fetchColumn(),
        'cases' => (int)$db->query("SELECT COUNT(*) FROM cases WHERE tenant_id = $sourceId")->fetchColumn(),
        'audit_events' => (int)$db->query("SELECT COUNT(*) FROM audit_events WHERE tenant_id = $sourceId")->fetchColumn(),
    ];
    fwrite(STDOUT, "Mandantenzähler vorher:\n");
    foreach ($before as $table => $count) {
        fwrite(STDOUT, "$table: $count\n");
    }

    if ($dryRun) {
        fwrite(STDOUT, "Dry-Run: Archivierung des aktiven Demo-Mandanten und Neuanlage des Seed-Stands geplant; keine Daten geändert.\n");
        $db->query("SELECT RELEASE_LOCK('hogcare-demo-tenant-rotation')");
        exit(0);
    }

    $db->beginTransaction();
    $stage = 'Quellmandant archivieren';
    $archiveSlug = 'demo-ev-archived-' . $sourceId;
    $db->prepare('UPDATE tenants SET slug = ?, name = ? WHERE id = ?')
        ->execute([$archiveSlug, 'Demo e.V. – Archiviert ' . $sourceId, $sourceId]);
    $db->prepare('UPDATE stations SET is_active = 0 WHERE tenant_id = ?')->execute([$sourceId]);

    $db->prepare('INSERT INTO tenants (slug, name) VALUES (?, ?)')
        ->execute(['demo-ev', 'Demo e.V.']);
    $tenantId = (int)$db->lastInsertId();

    $stage = 'Memberships und Rollen kopieren';
    $copyMemberships = $db->prepare(
        'INSERT INTO tenant_memberships
            (tenant_id, user_id, role_key, is_active, created_at, updated_at,
             deactivated_at, deactivated_by_user_id, reactivated_at, reactivated_by_user_id,
             offboarded_at, offboarded_by_user_id, pseudonymized_at, pseudonymized_by_user_id,
             offboard_label, mobile_nav_order)
         SELECT ?, user_id, role_key, is_active, created_at, updated_at,
                deactivated_at, deactivated_by_user_id, reactivated_at, reactivated_by_user_id,
                offboarded_at, offboarded_by_user_id, pseudonymized_at, pseudonymized_by_user_id,
                offboard_label, mobile_nav_order
         FROM tenant_memberships WHERE tenant_id = ?'
    );
    $copyMemberships->execute([$tenantId, $sourceId]);
    $db->prepare(
        'INSERT INTO membership_roles (membership_id, role_key, created_at)
         SELECT new_membership.id, roles.role_key, roles.created_at
         FROM membership_roles roles
         JOIN tenant_memberships old_membership ON old_membership.id = roles.membership_id
         JOIN tenant_memberships new_membership
           ON new_membership.tenant_id = ? AND new_membership.user_id = old_membership.user_id
         WHERE old_membership.tenant_id = ?'
    )->execute([$tenantId, $sourceId]);
    $db->prepare(
        'UPDATE tenant_memberships SET is_active = 0 WHERE tenant_id = ?'
    )->execute([$sourceId]);

    $stations = [
        ['demo-station', 'Demo-Station', 'DEMO'],
        ['demo-nebenstation', 'Demo-Nebenstation', 'DEMO2'],
    ];
    $stage = 'Demo-Stationen anlegen';
    $insertStation = $db->prepare(
        'INSERT INTO stations (tenant_id, slug, name, code, is_active) VALUES (?, ?, ?, ?, 1)'
    );
    $stationIds = [];
    foreach ($stations as [$slug, $name, $code]) {
        $insertStation->execute([$tenantId, $slug, $name, $code]);
        $stationIds[$slug] = (int)$db->lastInsertId();
    }

    $members = $db->prepare(
        'SELECT m.id, m.user_id, m.role_key,
                GROUP_CONCAT(r.role_key ORDER BY r.role_key) AS roles
         FROM tenant_memberships m
         LEFT JOIN membership_roles r ON r.membership_id = m.id
         WHERE m.tenant_id = ? AND m.is_active = 1
           AND m.offboarded_at IS NULL AND m.offboard_label IS NULL
         GROUP BY m.id, m.user_id, m.role_key
         ORDER BY m.id'
    );
    $members->execute([$tenantId]);
    $members = $members->fetchAll();
    if ($members === []) {
        throw new RuntimeException('No active memberships available for demo seed.');
    }
    $rolesFor = static function (array $member): array {
        $roles = $member['roles'] === null || $member['roles'] === ''
            ? [] : explode(',', (string)$member['roles']);
        if ($member['role_key'] !== 'member' && !in_array($member['role_key'], $roles, true)) {
            $roles[] = (string)$member['role_key'];
        }
        return $roles;
    };
    $findMember = static function (string $role) use ($members, $rolesFor): ?array {
        foreach ($members as $member) {
            if (in_array($role, $rolesFor($member), true)) {
                return $member;
            }
        }
        return null;
    };
    $stationMember = $findMember('stationspersonal')
        ?? $findMember('stationsleitung')
        ?? $findMember('admin')
        ?? $members[0];
    foreach (['innenpaeppler', 'aussenpaeppler', 'tierarzt'] as $requiredRole) {
        if ($findMember($requiredRole) === null) {
            fwrite(STDOUT, "Warnung: Rolle $requiredRole fehlt; Seed-Zuweisung nutzt Stationsmitgliedschaft.\n");
        }
    }

    $stage = 'Teams anlegen';
    $insertTeam = $db->prepare('INSERT INTO teams (tenant_id, name) VALUES (?, ?)');
    $teamIds = [];
    foreach (['Nord', 'Süd'] as $teamName) {
        $insertTeam->execute([$tenantId, 'Demo-Team ' . $teamName]);
        $teamIds[] = (int)$db->lastInsertId();
    }
    $insertTeamMember = $db->prepare(
        'INSERT INTO team_members (tenant_id, team_id, membership_id, team_role) VALUES (?, ?, ?, ?)'
    );
    // Deterministische Besetzung Nord/Süd: je eine Leitung und eine
    // Stellvertretung (deputy), alle übrigen aktiven Memberships als
    // Mitglieder, abwechselnd auf beide Teams verteilt. Leitung Nord
    // bevorzugt Stationsleitung, Leitung Süd Stationspersonal;
    // Stellvertretung bevorzugt Stationsleitung/-personal/Admin,
    // sonst die erste noch nicht vergebene Membership in ID-Reihenfolge.
    // Niemand bekommt zwei Teamrollen; fehlt eine zweite Person für
    // ein Team, bleibt die Stellvertretung leer (Warnung statt
    // Doppelbesetzung).
    $assignedTeamRole = [];
    $pickMember = static function (array $preferredRoles) use ($members, $rolesFor, &$assignedTeamRole): ?array {
        foreach ($preferredRoles as $role) {
            foreach ($members as $member) {
                if (!isset($assignedTeamRole[(int)$member['id']])
                    && in_array($role, $rolesFor($member), true)) {
                    return $member;
                }
            }
        }
        foreach ($members as $member) {
            if (!isset($assignedTeamRole[(int)$member['id']])) {
                return $member;
            }
        }
        return null;
    };
    $teamRosters = [[], []];
    foreach ([['stationsleitung', 'admin'], ['stationspersonal', 'stationsleitung', 'admin']] as $teamIndex => $leaderRoles) {
        $leader = $pickMember($leaderRoles);
        if ($leader !== null) {
            $assignedTeamRole[(int)$leader['id']] = 'leader';
            $teamRosters[$teamIndex][] = [$leader, 'leader'];
        }
    }
    foreach ([0, 1] as $teamIndex) {
        $deputy = $pickMember(['stationsleitung', 'stationspersonal', 'admin']);
        if ($deputy === null) {
            fwrite(STDOUT, "Warnung: Keine weitere Membership für Stellvertretung in Team " . ($teamIndex === 0 ? 'Nord' : 'Süd') . ".\n");
            continue;
        }
        $assignedTeamRole[(int)$deputy['id']] = 'deputy';
        $teamRosters[$teamIndex][] = [$deputy, 'deputy'];
    }
    $nextTeam = 0;
    foreach ($members as $member) {
        if (isset($assignedTeamRole[(int)$member['id']])) {
            continue;
        }
        $teamRosters[$nextTeam][] = [$member, 'member'];
        $nextTeam = 1 - $nextTeam;
    }
    foreach ($teamRosters as $teamIndex => $roster) {
        foreach ($roster as [$member, $teamRole]) {
            $insertTeamMember->execute([$tenantId, $teamIds[$teamIndex], (int)$member['id'], $teamRole]);
        }
    }

    // Grundsetup-Plätze je Station: Stationsbox (ohne Owner, Phase
    // station), Innenplatz (Innenpäppler), Außenplatz und
    // Winterschlafplatz (Außenpäppler). Tierarzt ist bewusst kein
    // Platz: Die Tierarzt-Phase läuft ohne Platz (places-lib kennt
    // keinen Tierarzt-Zweck), der Tierarzt-Fall unten hat place_id NULL.
    $stage = 'Demo-Plätze anlegen';
    $innenMember = $findMember('innenpaeppler') ?? $stationMember;
    $aussenMember = $findMember('aussenpaeppler') ?? $stationMember;
    $tierarztMember = $findMember('tierarzt') ?? $stationMember;
    $insertPlace = $db->prepare(
        'INSERT INTO places
            (tenant_id, station_id, owner_membership_id, created_by_membership_id,
             name, location_kind, notes, capacity, occupied_count, is_active)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 1)'
    );
    $insertPurpose = $db->prepare(
        'INSERT INTO place_purposes (tenant_id, place_id, purpose) VALUES (?, ?, ?)'
    );
    $placeIds = [];
    $placePurposeCount = 0;
    foreach ($stationIds as $stationSlug => $stationId) {
        $placeRows = [
            'station' => ['Demo-Stationsbox', null, 'innen', ['box', 'gehege'], 4],
            'innen' => ['Demo-Innenplatz', (int)$innenMember['id'], 'innen', ['raum'], 2],
            'aussen' => ['Demo-Außenplatz', (int)$aussenMember['id'], 'aussen', ['aussengehege'], 2],
            'winterschlaf' => ['Demo-Winterschlafplatz', (int)$aussenMember['id'], 'aussen', ['winterschlaf'], 2],
        ];
        foreach ($placeRows as $placeKey => [$placeName, $ownerId, $locationKind, $purposes, $capacity]) {
            $insertPlace->execute([
                $tenantId, $stationId, $ownerId, (int)$stationMember['id'],
                $placeName, $locationKind, 'Fiktiver Demo-Platz für Tests.', $capacity,
            ]);
            $placeId = (int)$db->lastInsertId();
            $placeIds[$stationSlug][$placeKey] = $placeId;
            foreach ($purposes as $purpose) {
                $insertPurpose->execute([$tenantId, $placeId, $purpose]);
                $placePurposeCount++;
            }
        }
    }

    $insertCase = $db->prepare(
        'INSERT INTO cases
            (tenant_id, station_id, intake_at, case_number_year, case_number_seq,
             case_number, intake_reason, weight_grams, sex, age_class, condition_notes,
             notes, created_by_membership_id, idempotency_key)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    // Ausschließlich synthetische Demo-Kontakt-/Überbringerdaten
    // (example.invalid), damit Finder-Ansicht und Export testbar sind,
    // ohne echte Personendaten zu seeden.
    $insertFinder = $db->prepare(
        'INSERT INTO case_finder_details
            (tenant_id, case_id, finder_name, find_location, finder_contact, delivered_by)
         VALUES (?, ?, ?, ?, ?, ?)'
    );
    $insertPerson = $db->prepare(
        'INSERT INTO case_person_details
            (tenant_id, case_id, person_role, name, city, email, relationship, note)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $insertAssignment = $db->prepare(
        'INSERT INTO case_assignments
            (tenant_id, case_id, membership_id, place_id, phase, assigned_by_membership_id, assigned_at)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $reservePlace = $db->prepare(
        'UPDATE places SET occupied_count = occupied_count + 1
         WHERE tenant_id = ? AND id = ? AND occupied_count < capacity'
    );
    $today = new DateTimeImmutable('today', new DateTimeZone('UTC'));
    $year = (int)$today->format('Y');
    $seedRows = [];
    $lastSeqByStation = [];
    $stage = 'Demo-Fälle anlegen';
    foreach ($stationIds as $stationSlug => $stationId) {
        // Je Station Station/Innen/Außen; auf der Demo-Station
        // zusätzlich Winterschlaf (Platz-Zweck, Phase aussen),
        // Tierarzt (Phase ohne Platz) und ein abgeschlossener Fall
        // (Auswilderung, Zuweisung beendet, Platz freigegeben).
        // Reihenfolge = Fallnummern-Sequenz, deshalb Aufnahmedaten
        // aufsteigend (ältester Fall zuerst), wie bei echter Aufnahme.
        $caseRows = [
            ['station', 'station', $stationMember, 'station', 3],
            ['innen', 'innen', $innenMember, 'innen', 2],
            ['aussen', 'aussen', $aussenMember, 'aussen', 1],
        ];
        if ($stationSlug === 'demo-station') {
            $caseRows = [
                ['abgeschlossen', 'aussen', $aussenMember, 'aussen', 30],
                ['winterschlaf', 'aussen', $aussenMember, 'winterschlaf', 21],
                ['station', 'station', $stationMember, 'station', 6],
                ['innen', 'innen', $innenMember, 'innen', 5],
                ['aussen', 'aussen', $aussenMember, 'aussen', 4],
                ['tierarzt', 'tierarzt', $tierarztMember, null, 1],
            ];
        }
        foreach ($caseRows as $sequence => [$caseKey, $phase, $assignedMember, $placeKey, $intakeDaysAgo]) {
            $numberSeq = $sequence + 1;
            $caseNumber = sprintf('%d-%s-%04d', $year, $stationSlug === 'demo-station' ? 'DEMO' : 'DEMO2', $numberSeq);
            $intakeAt = $today->modify('-' . $intakeDaysAgo . ' days')
                ->setTime(9 + ($sequence % 6), 15)->format('Y-m-d H:i:s');
            $insertCase->execute([
                $tenantId, $stationId, $intakeAt, $year, $numberSeq, $caseNumber,
                'zufallsfund', 420 + $sequence * 80, null, 'juvenil',
                'Fiktiver Demo-Fall für Tests.', 'Demo-Datensatz, keine echten Personendaten.',
                (int)$stationMember['id'], 'demo-reset-' . $stationSlug . '-' . $caseKey,
            ]);
            $caseId = (int)$db->lastInsertId();
            $finderEmail = 'demo-finder-' . $stationSlug . '-' . $caseKey . '@example.invalid';
            $deliveredEmail = 'demo-ueberbringer-' . $stationSlug . '-' . $caseKey . '@example.invalid';
            $insertFinder->execute([
                $tenantId, $caseId, 'Demo Finder', 'Demo-Fundort',
                $finderEmail, 'Demo Überbringer',
            ]);
            $insertPerson->execute([
                $tenantId, $caseId, 'finder_contact', 'Demo Finder', 'Demo-Ort',
                $finderEmail, 'Finder', 'Synthetischer Demo-Kontakt.',
            ]);
            $insertPerson->execute([
                $tenantId, $caseId, 'delivered_by', 'Demo Überbringer', 'Demo-Ort',
                $deliveredEmail, 'Überbringer', 'Synthetischer Demo-Überbringer.',
            ]);
            $placeId = $placeKey === null ? null : $placeIds[$stationSlug][$placeKey];
            $insertAssignment->execute([
                $tenantId, $caseId, (int)$assignedMember['id'], $placeId, $phase,
                (int)$stationMember['id'], $intakeAt,
            ]);
            $assignmentId = (int)$db->lastInsertId();
            if ($caseKey === 'abgeschlossen') {
                // Abschluss wie hogcare_case_close(): Zuweisung mit
                // Grund abschluss beenden, Platz nicht belegt zählen,
                // Fall mit Abschlussart/-zeit/-person schließen.
                $closedAt = $today->modify('-2 days')->setTime(11, 0)->format('Y-m-d H:i:s');
                $db->prepare(
                    'UPDATE case_assignments
                     SET ended_at = ?, ended_by_membership_id = ?, end_reason = ?
                     WHERE tenant_id = ? AND id = ? AND ended_at IS NULL'
                )->execute([$closedAt, (int)$stationMember['id'], 'abschluss', $tenantId, $assignmentId]);
                $db->prepare(
                    "UPDATE cases SET status = 'abgeschlossen', closure_type = 'auswilderung',
                            closed_at = ?, closed_by_membership_id = ?, closure_note = ?
                     WHERE tenant_id = ? AND id = ? AND status = 'aktiv'"
                )->execute([
                    $closedAt, (int)$stationMember['id'],
                    'Fiktive Demo-Auswilderung.', $tenantId, $caseId,
                ]);
            } elseif ($placeId !== null) {
                $reservePlace->execute([$tenantId, $placeId]);
                if ($reservePlace->rowCount() !== 1) {
                    throw new RuntimeException('Demo place capacity exceeded.');
                }
            }
            $seedRows[] = [$stationId, $numberSeq];
            $lastSeqByStation[$stationSlug] = $numberSeq;
        }
    }
    $counter = $db->prepare(
        'INSERT INTO case_number_counters (tenant_id, station_id, year, last_seq) VALUES (?, ?, ?, ?)'
    );
    foreach (array_keys($stationIds) as $stationSlug) {
        $counter->execute([$tenantId, $stationIds[$stationSlug], $year, $lastSeqByStation[$stationSlug]]);
    }

    $defaultLists = [
        ['intake_reason', 'zufallsfund', 'Zufallsfund', 10],
        ['intake_reason', 'abgabe', 'Abgabe', 20],
        ['intake_reason', 'fund_sichtung', 'Fund-/Sichtung', 30],
        ['diagnosis', 'unklar', 'Unklar', 10],
        ['diagnosis', 'untersuchung_ausstehend', 'Untersuchung ausstehend', 20],
        ['finding', 'unauffaellig', 'Unauffällig', 10],
        ['finding', 'auffaellig', 'Auffällig', 20],
        ['finding', 'untersuchung_ausstehend', 'Untersuchung ausstehend', 30],
    ];
    $stage = 'Defaultwerte und Audit-Eintrag anlegen';
    $insertList = $db->prepare(
        'INSERT INTO clinical_list_items (tenant_id, list_key, code, label, sort_order) VALUES (?, ?, ?, ?, ?)'
    );
    foreach ($defaultLists as [$listKey, $code, $label, $sortOrder]) {
        $insertList->execute([$tenantId, $listKey, $code, $label, $sortOrder]);
    }
    $db->prepare('INSERT INTO tenant_retention_settings (tenant_id, retention_years) VALUES (?, 2)')
        ->execute([$tenantId]);
    $db->prepare(
        "INSERT INTO audit_events (tenant_id, actor_user_id, action, event_type, entity_type, entity_id, metadata)
         VALUES (?, NULL, 'testdaten.reset', 'testdaten.reset', 'tenant', ?, JSON_OBJECT('source', 'testdaten-reset'))"
    )->execute([$tenantId, (string)$tenantId]);

    $stage = 'Transaktion abschließen';
    $db->commit();
    $after = [
        'stations' => 2,
        'tenant_memberships' => count($members),
        'teams' => 2,
        'team_members' => count($members),
        'places' => array_sum(array_map('count', $placeIds)),
        'place_purposes' => $placePurposeCount,
        'cases' => count($seedRows),
        'case_finder_details' => count($seedRows),
        'case_person_details' => count($seedRows) * 2,
        'case_assignments' => count($seedRows),
        'case_number_counters' => count($stationIds),
        'clinical_list_items' => count($defaultLists),
        'audit_events' => 1,
    ];
    fwrite(STDOUT, "Mandantenzähler nachher (neuer Demo-Mandant):\n");
    foreach ($after as $table => $count) {
        fwrite(STDOUT, "$table: $count\n");
    }
    fwrite(STDOUT, "Neuer Seed-Mandant: Demo e.V.; IDs und Daten bleiben intern.\n");
} catch (Throwable $error) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    $failureCode = $error instanceof PDOException ? (string)$error->getCode() : get_class($error);
    resetFail("Reset fehlgeschlagen während „{$stage}“ (Fehlerklasse/-code: $failureCode); Transaktion zurückgerollt. Keine Details oder Zugangsdaten ausgegeben.");
} finally {
    if (isset($db) && $db instanceof PDO) {
        try {
            $db->query("SELECT RELEASE_LOCK('hogcare-demo-tenant-rotation')");
        } catch (Throwable) {
        }
    }
}
