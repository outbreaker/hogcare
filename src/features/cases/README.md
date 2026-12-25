# Feature: Fälle (Arbeitsstrom A)

Fallakte, Zuweisung an eine verantwortliche Person (optional mit Platz)
und Abschluss. API in PR #97: `public/api/case-assignments.php` mit
`case-assignments-lib.php` (in den Deploy-Allowlists vorregistriert,
Migration `014`). Vertrag und Arbeitsdefaults:
`docs/architektur-und-betrieb.md`, Abschnitt „Welle 0“.
CSS: `cases.css` neben der Einstiegskomponente, Klassen mit Präfix `cases-`.

`ContactEditor.tsx` erfasst optional eine fallgebundene Kontaktperson
(Migration `017`); Stationsrollen und die aktuell zugeteilte Pflegeperson
können sie ändern. Kontaktfelder erscheinen nicht in Falllisten. Der
Intake-Fingerprint liegt in der Kontakt-PII-Tabelle und wird bei Änderung
oder Entfernung des Kontakts gelöscht. Ein PII-freier Status verhindert,
dass eine spätere Wiederholung frühere Kontaktdaten wiederherstellt.
