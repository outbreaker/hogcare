# Verlauf-Vertrag (#25, Korrektur-Ausschnitt #20, Vorbereitung #26)

Stand: Strang B, Migration `015_case_history.sql` (Welle 0 reserviert),
Backend `public/api/case-history-lib.php` + `case-history.php`,
Tests `tests/history.php`. UI folgt in `src/features/history/`
(reserviert), sobald Strang A das Zugriffs-Prädikat liefert.
Kein Eingriff in `App.tsx`, `styles.css`, `package.json` oder Allowlists;
der Testlauf wird beim Zusammenführen der Stränge in `package.json`
ergänzt (bis dahin: `php tests/history.php` einzeln).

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
hogcare_case_access_context(PDO $db, int $tenantId, array $membership,
    int $caseId, string $action): ?array
// $membership: {id, userId, roles[]}
// $action: 'history.read' | 'history.write' | 'history.correct'
// Rückgabe: {phase: ?string, canRead, canWrite, canCorrectOwn, canCorrectAny}
// null = Fall nicht gefunden / kein Zugriff -> 404 ohne Existenzinfo
```

- Fehlt das Prädikat, ist der Verlauf fail-closed (404). Strang B baut
  keine eigene Zuweisungslogik.
- Labor allein bekommt nie Verlauf, selbst bei fehlerhaftem Prädikat.
  Labor plus Zusatzrolle wirkt über die Zusatzrolle.
- Tierarzt allein dokumentiert nur Beobachtungen; mit Zusatzrolle gilt
  die Union.
- Normaler Eintrag braucht `canWrite` (abgeschlossener Fall: A setzt
  `canWrite=false`). Korrektur/Void braucht `canCorrectAny` (Station)
  oder `canCorrectOwn` plus Autor-Gleichheit; ob nach Abschluss noch
  korrigiert werden darf, entscheidet A über diese beiden Flags.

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
  Tupel-Cursor `cursorOccurredAt`+`cursorId` (Antwort: `nextCursor`).
  Gleiche `occurred_at` verlieren keine Zeilen.
- `POST /api/case-history.php` JSON mit `tenantId`, `caseId`,
  `entryType`, `entryKind`, `occurredAt`, Payload, ggf.
  `correctsEntryId`+`correctionReason`, `idempotencyKey`.
  Antworten: 201 neu, 200 Replay, 400 Feldfehler (deutsch),
  403 keine Berechtigung, 404 Fall/Eintrag nicht gefunden,
  409 Konflikt (Kopf bewegt oder Idempotenz), 500 DB-Fehler.
- Kein PATCH/DELETE (405). DTO ohne E-Mail und ohne Finder-Daten;
  Autor nur als `authorMembershipId` + `authorDisplayName`.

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
