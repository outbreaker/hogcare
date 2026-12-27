# Feature: Plattform und Verwaltung (Arbeitsstrom D)

Mitgliederverwaltung über `public/api/members.php`: Deaktivieren sperrt
den Vereinszugang vorübergehend; Offboarding pseudonymisiert dauerhaft.
Fälle, Schichten und Teamfunktionen werden zur gesonderten Übergabe
angezeigt. Die Berechtigungen und Statuswechsel prüft das Backend.
Passwort-Reset und Dokumente erst nach dem Mail-/Storage-Gate
(siehe `docs/architektur-und-betrieb.md`, Abschnitt „Welle 0“) und
bewusst nicht vorregistriert.
CSS: `admin.css` neben der Einstiegskomponente, Klassen mit Präfix `admin-`.

CSV-Export-UI (`ExportView.tsx`, Issue #40) auf `api/export.php`:
nur mit `export.run` sichtbar, Finder-Spalten nur als Opt-in mit
`finder.view`, Warnhinweis und In-App-Bestätigung.

Datenschutz/Aufbewahrung (`RetentionView.tsx`, Issue #38) auf
`api/retention.php`: nur mit `privacy.retention` sichtbar, Dry-Run
ohne Personendaten, echte Löschung/Anonymisierung nur löschfähiger
Gruppen nach In-App-Bestätigung mit Folgenhinweis; der Server prüft
unter Sperre erneut und auditiert nur Zählwerte.
