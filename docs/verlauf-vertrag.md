# Verlauf-Vertrag (#25, Korrektur-Ausschnitt #20, Vorbereitung #26)

Stand: Strang B, Migration `015_case_history.sql` (Welle 0 reserviert),
Backend `public/api/case-history-lib.php` + `case-history.php`,
Tests `tests/history.php` und `tests/history-access.php`
(Integration mit dem echten A-Prädikat aus #97). Die Fallakte zeigt die
Verlaufs-UI aus `src/features/history/`; der automatische Test-Runner
findet die Verlaufstests selbst.

## Defaults (Welle 0)

- Fall aktiv/abgeschlossen plus Abschlussart; die Phase kommt aus der
  Zuweisung (eine verantwortliche Person, optional ein Platz) und wird
  je Eintrag als `phase_snapshot` festgehalten, nie vom Client gesetzt.
- Finder-Daten nur Station und zugeteilte Päppler, Labor nie. Der
  Verlauf enthält keine Finder-Daten und liest sie nie.
- Rollen-Union mit Zuweisungsgrenze: Mehrfachrollen vereinen Rechte,
  der Fallzugriff bleibt an die Zuweisung gebunden.

## Zugriff: nur über das A-Prädikat

```php
hogcare_case_access(PDO $db, int $tenantId, int $membershipId,
    array $roles, int $caseId): ?array
// Strang A (#97): {case, assignment, canViewAll, isAssigned,
//                  canFinder, canAssign, canClose}
// null = Fall nicht gefunden / kein Zugriff -> 404 ohne Existenzinfo
// Adapter hogcare_history_case_predicate() bildet darauf ab:
// {phase, canRead, canWrite, canCorrectOwn, canCorrectAny}
```

- Fehlt das Prädikat, ist der Verlauf fail-closed (404). Strang B baut
  keine eigene Zuweisungslogik.
- Schreiben prüft den Zugriff erst nach der Sperre der Fallzeile
  (gleiche Sperrreihenfolge wie Zuweisung/Abschluss in #97), damit
  eine parallele Übergabe/ein Abschluss keine veraltete Berechtigung
  oder Phase durchlässt.
- Adapter-Regeln: Schreiben nur bei aktivem Fall und Zuweisung oder
  Stations-/Tierarzt-Rolle; eigene Korrektur wie Schreiben,
  Fremdkorrektur nur Station (Admin/Stationsleitung/-personal) und
  nur bei aktivem Fall; Phase ist der Zuweisungs-Snapshot, bei
  Station ohne Zuweisung `station`, sonst `null`.
- Labor allein bekommt nie Verlauf, selbst bei fehlerhaftem Prädikat.
  Labor plus Zusatzrolle wirkt über die Zusatzrolle.
- Tierarzt allein dokumentiert nur Beobachtungen; mit Zusatzrolle gilt
  die Union.
- Normaler Eintrag braucht `canWrite` (abgeschlossener Fall:
  `canWrite=false`). Korrektur/Void braucht `canCorrectAny` (Station)
  oder `canCorrectOwn` plus Autor-Gleichheit; nach Abschluss sind
  beide Flags `false`, Lesen bleibt möglich.

## Schema (Migration 015)

`case_history_entries`, append-only (Trigger gegen UPDATE/DELETE):

- Typen: `weight`, `feeding`, `observation`, `urine`, `feces`.
- Arten: `normal`, `correction`, `void` (Ungültig-Markierung).
- `occurred_at` lokale Wandzeit Europe/Berlin, Rückdatierung erlaubt,
  Zukunft max. +15 Minuten; `recorded_at` Serverzeit.
- Payload strikt je Typ, Fremdfelder sind 400, kein stilles Ignorieren:
  - Gewicht: `weight_grams` 1..100000 Pflicht, Notiz optional.
  - Fütterung: `food_text` Pflicht, `amount_value`/`amount_unit`
    (`g`/`ml`/`stueck`) nur gemeinsam, Dezimalkomma wird geparst.
  - Beobachtung: `note` Pflicht.
  - Urin/Kot: `excretion_status` (`normal`/`auffaellig`/`keine`)
    Pflicht, Notiz optional.
- Korrektur: gleicher Verein/Fall/Typ (zusammengesetzter FK),
  `correction_reason` Pflicht, Ziel muss Kettenkopf sein.
  `UNIQUE(tenant_id, corrects_entry_id)` verhindert Verzweigungen
  auch bei parallelen Anfragen (Verlierer bekommt 409).
- Void: keine Payload, Grund Pflicht, Ziel kein Void. Eine Korrektur
  auf einen Void ist erlaubt (Wert wird mit Grund wieder gültig).
  Kette bleibt linear: Original → Korrektur → Void → Korrektur …
- Effektiv = Kettenkopf und nicht `void` (abgeleitet per
  `NOT EXISTS`, keine materialisierte Spalte). Originalwerte bleiben
  unverändert; DTO markiert `supersededById`, `isHead`, `isEffective`.
- `idempotency_key` Pflicht, eindeutig je Verein. Replay nur bei
  identischer Payload inkl. Autor/Fall (200), sonst 409.
- Audit-Log in derselben Transaktion, nur Codes/IDs, keine Freitexte.

## API

- `GET /api/case-history.php?tenantId=&caseId=` mit `type`,
  `effectiveOnly=1`, `sort=asc|desc` (Default desc), `limit` ≤ 100 und
  Tupel-Cursor `cursorOccurredAt`+`cursorId` (Antwort: `nextCursor`,
  auf der letzten Seite `null`; Cursor-Datum strikt kalendergeprüft).
  Gleiche `occurred_at` verlieren keine Zeilen.
- `POST /api/case-history.php` JSON mit `tenantId`, `caseId`,
  `entryType`, `entryKind`, `occurredAt`, Payload, ggf.
  `correctsEntryId`+`correctionReason`, `idempotencyKey`.
  Antworten: 201 neu, 200 Replay, 400 Feldfehler (deutsch),
  403 keine Berechtigung, 404 Fall/Eintrag nicht gefunden,
  409 Konflikt (Kopf bewegt oder Idempotenz), 500 DB-Fehler.
- Kein PATCH/DELETE (405). DTO ohne E-Mail und ohne Finder-Daten;
  Autor nur als `authorMembershipId` + `authorDisplayName`.

## Schreibzugriff und Verabschiedung

Schreibtransaktionen laden den Akteur erneut unter Sperren: Verein →
Mitgliedschaft → Benutzerkonto → aktuelle Rollen → Fall/weitere Fachzeilen.
Die Sperren bleiben bis Commit bestehen; ein vor der Verabschiedung geladenes
Rollen-Snapshot berechtigt keinen späteren Schreibzugriff. Das gilt auch
für Korrekturen und Idempotenz-Replays. Die Vereinssperre serialisiert
Schreibzugriffe innerhalb eines Vereins; Lastverhalten und vereinsübergreifende
Deadlocks sind damit nicht ausgeschlossen. Datenbankfehler werden nicht als
erfolgreiche Schreibzugriffe behandelt.

Gezielte Regression: `php tests/write-revocation.php`. Der getrennte
MySQL-Test `tests/write-revocation-integration.php` benötigt
`HOGCARE_RACE_DSN` auf eine wegwerfbare Instanz und prüft echte Sperrwartezeiten
für Verlauf/Teams sowie die umgekehrte Commit-Reihenfolge. Er ersetzt keine
vollständige Parallelitäts- oder Vorschauprüfung aller Endpunkte.

## Vorbereitung #26

- Gewichtskurve: `GET ...&type=weight&effectiveOnly=1&sort=asc`,
  effektive Gewichte aufsteigend, Cursor für lange Verläufe.
- Fütterungspläne sind keine Verlaufseinträge: eigene Tabelle in #26
  (Standard/individuell durch Stationspersonal, Futterart/Menge/Wasser),
  Verlauf dokumentiert nur die tatsächliche Fütterung dagegen.
- Tageswerte/Tagesliste lesen effektive Einträge je Fall und Tag.

## Agenten-Challenge (verifiziert übernommen)

- Gemini (Flash-Lite): Kopf-der-Kette-Regel, Tupel-Cursor,
  Unique gegen Korrektur-Race, `canWrite`-Sperre bei Abschluss —
  übernommen. Materialisierte Effektiv-Spalte verworfen: widerspricht
  Append-only, `NOT EXISTS` über den Ketten-Index reicht.
- coder-local (Ollama): exakter Idempotenz-Vergleich, effektive
  Gewichte aufsteigend für #26, Fütterungspläne als getrennte Tabelle —
  übernommen. Zeit-Synchronisation allgemein verworfen (kein Beleg;
  Wandzeit plus Serverzeit sind getrennt definiert).
