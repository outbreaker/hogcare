# Testdaten-Mandant rotieren

## Wann und wie

Die Test-DB ist **eine gemeinsame Datenbank für alle PR-Previews**. Eine Rotation ändert deshalb den Demo-Mandanten, den alle Previews sehen. Sie darf nur nach Abstimmung mit outbreaker und **niemals während laufender Desktop- oder Mobil-Finaltests** gestartet werden.

Auf `main` den Workflow **Testdaten-Mandant rotieren** manuell starten und als Bestätigung exakt `RESET` eingeben. Der Workflow ist nicht an PRs, Deployments oder Zeitpläne gebunden. Er läuft unter dem geschützten Environment `dev`, serialisiert sich mit Preview-Deploys und verlangt in `scripts/rotate-demo-tenant.php` zusätzlich DEV-Umgebung, Freigabe und eine exakte Ziel-Allowlist: `HOGCARE_RESET_ALLOWED_TARGET` muss als `<host>/<datenbank>` getrennt von den DB-Secrets konfiguriert sein (Environment-Variable `HOGCARE_RESET_ALLOWED_TARGET` im `dev`-Environment, im Workflow als Env durchgereicht) und exakt zu `DB_HOST`/`DB_DATABASE` passen. Eine Namensheuristik (`*_demo` auf neutralem Host) reicht nicht mehr; fehlt die Allowlist oder weicht das Ziel ab, bricht das Skript vor jeder Verbindung ab (fail-closed). Werte von Secrets werden nicht ausgegeben; geloggt werden nur Tabellenzähler und Warnungen ohne Benutzerkennungen.

Das Skript unterstützt `--dry-run`; dafür gelten dieselben Guards und dieselbe Eingabebestätigung. Der Datenbankname darf nur aus Buchstaben, Zahlen, `_` oder `-` bestehen, Produktionsmarkierungen (`prod`/`production`/`live`) in Host oder DB-Name werden blockiert, und `HOGCARE_RESET_ALLOWED_TARGET` muss exakt `<DB_HOST>/<DB_DATABASE>` sein. Lokal nur gegen eine eigens angelegte Test-Datenbank ausführen:

```sh
HOGCARE_ENVIRONMENT=dev \
HOGCARE_TEST_RESET_ENABLED=true \
HOGCARE_RESET_CONFIRMATION=RESET \
HOGCARE_RESET_ALLOWED_TARGET=127.0.0.1/hogcare_demo \
DB_HOST=127.0.0.1 DB_DATABASE=hogcare_demo \
DB_USER=test DB_PASSWORD=test \
php scripts/rotate-demo-tenant.php --dry-run
```

Ohne `--dry-run` werden nach der Vorschau bestehende Demo-Mandantendaten nicht gelöscht: Der aktuelle `demo-ev` erhält einen Archiv-Slug und wird umbenannt. Seine Stationen und Mitgliedschaften werden deaktiviert. Ein neuer `demo-ev` mit zwei Stationen wird angelegt, vorhandene Memberships und Rollen werden kopiert, danach werden Teams Nord/Süd (je Leitung, Stellvertretung und Mitglieder aus den aktiven Memberships), Default-Listen, Fallnummern, Plätze je Station (Stationsbox, Innen-, Außen- und Winterschlafplatz) und Demofälle erzeugt: je Station Station/Innen/Außen mit Platzbelegung, auf der Demo-Station zusätzlich Winterschlaf (Platz-Zweck), Tierarzt (Phase ohne Platz) und ein abgeschlossener Fall (Auswilderung, Zuweisung beendet). Jeder Fall trägt synthetische Finder-Kontakt- und Überbringerdaten (`example.invalid`). Fehlt ein Päppler- oder Tierarzt-Rollentyp, meldet das Skript eine Warnung und weist den repräsentativen Fall dem Stationsmitglied zu. Die Fall- und Audit-Historie des alten Mandanten bleibt vollständig erhalten; Benutzerkonten, Passwort-Hashes und Sessions bleiben unverändert. Persönliche `mobile_nav_order`-Einstellungen werden in die kopierten Memberships übernommen.

Jeder echte Lauf rotiert erneut. Wegen des Verbots, Fachdaten zu löschen oder Append-only-Trigger zu ändern, ist dies **keine idempotente Löschung**; stattdessen wird pro Lauf ein weiterer archivierter Mandant erhalten.

## Tabelleninventar

Die Rotation löscht **keine** Zeile und ändert weder Schema noch Trigger. Bestehende mandantengebundene Zeilen bleiben mit ihren ursprünglichen IDs im archivierten Mandanten. Der neue Mandant enthält nur den unten beschriebenen Seed.

| Tabellen | Behandlung |
| --- | --- |
| `users`, `auth_sessions`, `login_attempts` | Global; bleiben unverändert erhalten. Passwort-Hashes und Sessions werden nicht angefasst. |
| `schema_migrations` | Unverändert; Rotation führt keine Migrationen aus. |
| `tenants` | Alter Mandant wird durch reservierten Slug `demo-ev-archived-<id>` und Archivnamen markiert; neuer `demo-ev` wird angelegt. |
| `stations` | Alte Stationen bleiben erhalten und werden deaktiviert; neue Demo-Station und Demo-Nebenstation werden angelegt. |
| `tenant_memberships`, `membership_roles` | Alte Memberships/Rollen bleiben, alte Memberships werden deaktiviert. Memberships und alle Rollen für den neuen Mandanten kopieren; `mobile_nav_order` sowie Offboarding-/Aktivstatus-Felder übernehmen. |
| `teams`, `team_members` | Alte Teamdaten bleiben archiviert. Neue Teams `Demo-Team Nord` und `Demo-Team Süd` werden angelegt, je mit Leitung (`leader`), Stellvertretung (`deputy`) und den übrigen aktiven kopierten Memberships als Mitgliedern. |
| `cases`, `case_finder_details`, `case_person_details`, `case_number_counters`, `case_assignments` | Alte Fälle, Finder-/Personendaten, Zähler und Zuweisungen bleiben archiviert. Im neuen Mandanten werden neun Fälle angelegt (je Station Station/Innen/Außen, auf der Demo-Station zusätzlich Winterschlaf, Tierarzt und abgeschlossen/Auswilderung) mit synthetischen Finder-Kontakt- und Überbringerdaten (`example.invalid`), Zuweisungen (abgeschlossener Fall: beendet, Platz freigegeben) und Fallnummern-Zählern je Station. |
| `places`, `place_purposes` | Alte Plätze bleiben archiviert. Im neuen Mandanten werden je Station Stationsbox (`box`/`gehege`, ohne Owner), Innenplatz (`raum`), Außenplatz (`aussengehege`) und Winterschlafplatz (`winterschlaf`) angelegt; `occupied_count` entspricht den aktiven platzgebundenen Zuweisungen. Tierarzt ist kein Platz, sondern eine Zuweisungsphase ohne Platz. |
| `case_samples`, `case_contact_details`, `case_history_entries`, `case_clinical_entries`, `case_medication_records`, `case_feeding_plans`, `case_alerts`, `case_master_data_changes` | Alle bestehenden Labor-, Kontakt-, Personen-, Verlaufs-, Klinik-, Medikations-, Fütterungs-, Warnungs- und Korrekturdaten bleiben unverändert im Archiv. Im neuen Mandanten werden dafür keine Zeilen angelegt. |
| `shift_slots`, `shift_participations` | Bestehende Schichten und Teilnahme bleiben im Archiv; keine neuen Schichten in diesem Seed. |
| `invitations`, `invitation_roles`, `invitation_attempts`, `password_resets` | Bleiben erhalten; keine Tokens oder Einladungen werden gelöscht. Alte Memberships sind jedoch deaktiviert. |
| `audit_events` | Append-only; bestehende Einträge bleiben. Ein neuer, PII-freier `testdaten.reset`-Eintrag markiert den neuen Mandanten. |
| `clinical_list_items` | Alte Katalogwerte bleiben erhalten. Im neuen Mandanten werden die acht neutralen Defaultwerte aus Migration 019 angelegt. |
| `tenant_retention_settings`, `tenant_branding`, `tenant_statistics_settings` | Alte Einstellungen bleiben archiviert. Im neuen Mandanten wird nur die Default-Aufbewahrung von zwei Jahren explizit angelegt; Branding und Statistik verwenden die bestehenden Defaults. |

Die Tabellenliste entspricht dem Bestand aus `database/migrations/001`–`034` (Lücken sind beabsichtigt); `schema_migrations` wird vom Migrationsrunner verwaltet. Das Skript überprüft vor der Rotation, dass es einen aktiven Demo-Mandanten und mindestens eine Membership zum Kopieren gibt. Ein Fehler innerhalb der Rotation rollt die Datenänderungen zurück; MySQL-DDL findet nicht statt.

## Grenzen

- Der Archiv-Mandant bleibt in der Datenbank und in Audit-/Historienansichten erhalten; die Rotation ist keine Anonymisierung oder Löschung.
- Alte User-Membership-Zugriffe werden deaktiviert. Login-Accounts bleiben erhalten und können den neuen Mandanten über die kopierte aktive Membership aufrufen.
- Seed-Daten enthalten ausschließlich Demo e.V., Demo-Station, Demo-Nebenstation und fiktive Angaben unter `example.invalid`.
- Prüfen vor dem Auslösen: keine laufenden Finaltests oder sonstigen Arbeiten, die auf die gemeinsame Preview-Datenbank angewiesen sind.
