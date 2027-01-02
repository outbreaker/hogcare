# Kernpfad: Fallzuweisung, Liste, Detail, Abschluss (#18/#33/#23/#24)

Stand: Backend-Grundlage Strang A auf `main` 874f037. Migration
`014_case_assignments.sql` ist für Strang A reserviert. Die UI in
`src/features/cases` (Welle 0) baut auf diesem Vertrag auf; Welle 0
nimmt `api/case-assignments.php` und `api/case-assignments-lib.php`
in die Deploy-Allowlists auf und registriert
`tests/case-assignments.php` in `package.json`.

## Entschiedene Defaults

- Fallstatus `aktiv`/`abgeschlossen` plus Abschlussart
  (`auswilderung`, `euthanasie`, `rueckgabe_finder`, `tod`,
  `tierarzt`, `verlegung`). Kein Reopen in diesem Schnitt.
- Genau eine aktive verantwortliche Person (Mitgliedschaft) plus
  optional ein Platz. Zuweisung sofort wirksam, Ablehnung mit Grund.
- Phase (`station`/`innen`/`aussen`) ist Snapshot der Zuweisung:
  Stationsplatz → `station`, eigener Platz → `location_kind`, ohne
  Platz aus den Zielrollen (mehrdeutig → Phase muss mitkommen).
- Rollen-Union plus Zuweisungsgrenze. Finder-Daten nur
  Stationsleitung/-personal/Admin oder aktuell zugewiesene
  Päppler, Labor nie, Tierarzt Akte ohne Finder. Stammdaten und
  Kontaktperson bearbeiten nur Admin/Stationsleitung/
  Stationspersonal (`cases.edit_master_data`, #261); Päppler
  lesen vorhandene Kontaktdaten nur, leere Kontaktperson wird
  ihnen gar nicht angezeigt.
- Nach Übergabe/Ablehnung/Entzug verliert die vorherige Person den
  Fallzugriff; Historie bleibt attribuiert.

## Schema (Migration 014, additiv/rückwärtskompatibel)

- `cases`: `status`, `closure_type`, `closed_at`,
  `closed_by_membership_id`, `closure_note`,
  `release_requested_at`, `release_requested_by_membership_id`,
  CHECK Status/Abschluss konsistent, Tenant-FKs.
- `case_assignments`: `tenant_id`, `case_id`, `membership_id`,
  `place_id` (nullable), `phase`, `assigned_by_membership_id`,
  `assigned_at`, `handover_note`, `ended_at`,
  `ended_by_membership_id`, `end_reason`
  (`uebergabe`/`ablehnung`/`abschluss`/`entzug`), `decline_reason`.
  Generierte Spalte `active_case_id` mit
  `UNIQUE (tenant_id, active_case_id)` erzwingt höchstens eine
  aktive Zuweisung je Fall. Alle FKs zusammengesetzt mit Tenant.

## API `public/api/case-assignments.php`

- `GET ?tenantId=` Liste, serverseitig gefiltert, nie Finder-Felder.
  Filter: `status`, `stationId`, `assignment=mine|unassigned|assigned`,
  `search` (Nummer/Grund/Person/Platz), `limit` (max. 200), `offset`.
  `summary` (gesamt/aktiv/unzugeordnet) nur bei `cases.view_all`.
  Päppler: nur eigene aktive Fälle. Nur-Labor: 403 ohne Daten.
- `GET ?tenantId=&caseId=` Detail mit Stammdaten, Status/Abschluss,
  Phase, aktueller Zuweisung, Historie; `finder` nur nach
  Zugriffsprädikat. Nicht sichtbar/fremd: 404.
- `candidates` (Personen mit zuweisbarer Rolle, aktive Plätze mit
  freier Kapazität, ohne Platz-Notizen) nur bei `cases.assign`.
- `POST {tenantId, action, ...}` mit CSRF:
  - `assign {caseId, membershipId, placeId?, phase?, handoverNote?,
    expectedCurrentAssignmentId}` — nur `cases.assign`. Ziel aktiv,
    gleicher Verein, Rolle Leitung/Personal/Innen/Außen (Admin
    allein und Labor nicht zuweisbar). Platz aktiv, gleiche Station,
    Eigentümer leer (Stationsplatz) oder Zielperson. Belegung über
    `hogcare_place_reserve/release` in derselben Transaktion,
    Sperrreihenfolge Fall → Zuweisung → Plätze nach ID. Gleicher
    Platz bleibt belegt. Identische Wiederholung ist Replay, auch
    als Netzwerk-Retry mit dem ursprünglichen (dann veralteten)
    `expectedCurrentAssignmentId`. Sonst veraltetes
    `expectedCurrentAssignmentId` → 409 `assignment_changed`,
    voller Platz → 409 `place_full`.
  - `unassign {caseId, expectedCurrentAssignmentId}` — Station,
    Fall wird unzugeordnet, Platz frei, Historie `entzug`.
    Wiederholung bei bereits unzugeordnetem Fall ist Replay.
  - `decline {caseId, expectedCurrentAssignmentId, reason}` — nur
    aktuell zugewiesene Person, Grund Pflicht, an die konkrete
    Zuweisung gebunden: veraltete Ablehnung gegen eine neuere
    Zuweisung derselben Person → 409 `assignment_changed` (auch als
    Retry einer bereits abgelehnten alten Zuweisung), identische
    Wiederholung ist nur ohne aktive Zuweisung Replay. Fall bleibt als
    unzugeordnet bei der Station, Platz frei, Historie
    `ablehnung` mit Grund. Benachrichtigung
    gibt es noch nicht (kein Mail-/Push-Pfad), Station sieht den
    Fall in Liste/Historie.
  - `close {caseId, closureType, note?}` — nur `cases.close`,
    beendet Zuweisung (`abschluss`) und Platzbelegung.
  - `reopen {caseId}` — nur `cases.reopen` (Admin/Stationsleitung;
    Stationspersonal mit `cases.close` darf nicht wieder öffnen),
    Zuweisung/Platz/Meldungen werden nicht wiederhergestellt.
  - `markRelease {caseId}` — nur aktuell zugewiesene
    Außenpäppler-Person, setzt Auswilderungs-Markierung, Abschluss
    bleibt Sache der Station.
- Fehler deutsch mit `code`: 403 Rolle, 404 fremd/nicht sichtbar,
  409 Konflikt (voll/geschlossen/geändert), 422 Eingabe.
- Audit (`audit_events`, nur IDs/Codes, keine Freitexte):
  `case.assigned`, `case.unassigned`, `case.assignment_declined`,
  `case.closed`, `case.reopened`, `case.release_requested`.

## Akzeptanz auf Ist-Stand gekürzt

- #18: explizite Zuweisung + Prädikat + Historie. Eigene Einträge
  editieren gehört zu Verlauf/Medikation (Strang B), hier nur die
  Grenze: fremde Fälle/Historie nicht sichtbar, keine Änderung
  fremder Zuweisungen.
- #33: sofort wirksam, Übergabe-Info, Ablehnung mit Grund an die
  Station zurück (als unzugeordneter Fall), Platz frei/weiter
  zuweisen. Benachrichtigung offen, bis ein Kanal existiert.
- #23: Liste/Suche/Filter/Status/Platz/Kennzahlen als API; Box ist
  der Platzname, Kapazität über `candidates`/Plätze. UI folgt in
  `src/features/cases`.
- #24: Detail/Stammdaten/Status/Abschlussarten/Auswilderung
  markieren als API. Stammdaten bearbeiten und Reopen sind nicht
  in diesem Schnitt.

## Offene Risiken

- Offboarding (#21) beendet aktive Fallzuweisungen nicht automatisch; der
  Übergabebedarf wird protokolliert, muss aber noch durch die Station
  bearbeitet werden. Die ehemalige Person verliert sofort den Zugriff.
  Die Fallliste zeigt bis zur Übergabe weiterhin das pseudonymisierte
  ehemalige Mitglied als zuständig.
  Offene Medikationsfälligkeiten werden in der Tagesliste an die
  Stationsleitung geroutet; das ersetzt nicht die gesonderte Fallübergabe.
- Belegter Platz: Eigentümer/Station/Innen-Außen sind in
  `places-lib.php` jetzt gegen Änderung gesperrt (409), solange
  `occupied_count > 0`.
- Echte MySQL-Parallelität (Sperren, generierte Unique-Spalte)
  ist per SQLite-Tests nicht bewiesen; Preview mit Test-DB nötig.
