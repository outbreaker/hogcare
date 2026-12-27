<?php
declare(strict_types=1);
// Statischer Test fuer database/seed-demo.sql (Issue #12, Strang D).
// Laeuft ohne DB; die echte Idempotenz beweist der Seed-Lauf in CI/DEV
// (zweimal ausfuehren, Zeilenzahlen muessen gleich bleiben).
// Der automatische Test-Runner (Welle 0) findet diese Datei selbst,
// damit CI diese Invarianten immer prueft.
function assertTrue(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }
$seed = file_get_contents(__DIR__ . '/../database/seed-demo.sql');
assertTrue($seed !== false && $seed !== '', 'seed readable');

// Keine Passwoerter, kein Demo-Admin (Bootstrap-Admin bleibt moeglich).
assertTrue(!preg_match('/password_hash[^)]*\'[^\']+\'/i', $seed), 'no password literal');
assertTrue(str_contains($seed, 'password_hash bleibt NULL'), 'null password documented');
assertTrue(!str_contains($seed, "'admin' AS role_key"), 'no demo admin role');
foreach (['stationsleitung','stationspersonal','innenpaeppler','aussenpaeppler','labor','tierarzt'] as $role) {
    assertTrue(str_contains($seed, "'$role'"), "demo role $role");
}
// Mehrfachrolle und offgeboardete Person.
assertTrue(str_contains($seed, 'demo-multi@example.invalid'), 'multi-role person');
assertTrue(str_contains($seed, 'demo-inaktiv@example.invalid'), 'inactive person');
assertTrue(str_contains($seed, "ON DUPLICATE KEY UPDATE display_name=VALUES(display_name), is_active=0"), 'inactive person forced inactive on rerun');
assertTrue(str_contains($seed, 'UPDATE auth_sessions sess'), 'inactive person sessions revoked on rerun');
// Alle Demo-E-Mails fiktiv, keine echte Domain.
preg_match_all('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+/', $seed, $mails);
foreach ($mails[0] as $mail) {
    assertTrue(str_ends_with($mail, '@example.invalid'), "fictional mail $mail");
}
// Plaetze: drei Demo-Plaetze, Zwecke, ehrliche Belegung 0, NOT EXISTS.
foreach (['Demo-Platz Station','Demo-Platz Innenpflege','Demo-Platz Aussenpflege'] as $place) {
    assertTrue(str_contains($seed, $place), "demo place $place");
}
assertTrue(substr_count($seed, 'NOT EXISTS (SELECT 1 FROM places') === 3, 'places idempotent via NOT EXISTS');
assertTrue(str_contains($seed, 'INSERT IGNORE INTO place_purposes'), 'purposes idempotent');
assertTrue(str_contains($seed, 'v.station_slug = s.slug') && str_contains($seed, 'v.creator_email = cu.email'), 'purposes only on seed-owned places');
assertTrue(str_contains($seed, 'p.owner_membership_id IS NULL') && str_contains($seed, 'p.created_by_membership_id = m.id'), 'place creation identity guard');
// Faelle: INSERT IGNORE (kein Hijack fremder Zeilen), Demo-Keys eindeutig.
assertTrue(substr_count($seed, 'INSERT IGNORE INTO cases') === 3, 'cases insert ignore');
foreach (['demo-case-9901','demo-case-9902','demo-case-9903'] as $key) {
    assertTrue(substr_count($seed, "'$key'") >= 2, "case key $key in case and finder join");
}
assertTrue(str_contains($seed, 'Demo Finder') && str_contains($seed, 'Demo-Fundort'), 'fictional finder');
assertTrue(str_contains($seed, "finder_name=IF(anonymized_at IS NULL, VALUES(finder_name), 'Anonymisiert')"), 'anonymized finder name never restored by seed');
assertTrue(str_contains($seed, "find_location=IF(anonymized_at IS NULL, VALUES(find_location), 'Anonymisiert')"), 'anonymized find location never restored by seed');
assertTrue(str_contains($seed, 'finder_contact=IF(anonymized_at IS NULL, VALUES(finder_contact), NULL)'), 'finder contact reset, anonymized stays null');
assertTrue(str_contains($seed, 'delivered_by=IF(anonymized_at IS NULL, VALUES(delivered_by), NULL)'), 'delivered_by reset, anonymized stays null');
assertTrue(str_contains($seed, 'v.creator_email = u.email') && str_contains($seed, 'v.case_number = c.case_number'), 'finder only on full demo case identity');
assertTrue(!preg_match('/finder_contact[^)]*\'[^\']+@/', $seed), 'no finder contact mail');
// Counter nur vorwaerts, nie zurueck.
assertTrue(substr_count($seed, 'last_seq=GREATEST(last_seq, VALUES(last_seq))') === 2, 'counter monotonic');
// Kein Loeschen ausser der dokumentierten Admin-Rollen-Ausnahme.
assertTrue(substr_count(strtoupper($seed), 'DELETE ') === 1, 'only documented delete');
assertTrue(!str_contains(strtoupper($seed), 'DROP ') && !str_contains(strtoupper($seed), 'TRUNCATE'), 'no drop/truncate');
echo "demo seed tests ok\n";
