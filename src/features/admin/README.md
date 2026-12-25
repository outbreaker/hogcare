# Feature: Plattform und Verwaltung (Arbeitsstrom D)

Mitgliederverwaltung über `public/api/members.php`: Deaktivieren sperrt
den Vereinszugang vorübergehend; Offboarding pseudonymisiert dauerhaft.
Fälle, Schichten und Teamfunktionen werden zur gesonderten Übergabe
angezeigt. Die Berechtigungen und Statuswechsel prüft das Backend.
Passwort-Reset und Dokumente erst nach dem Mail-/Storage-Gate
(siehe `docs/architektur-und-betrieb.md`, Abschnitt „Welle 0“) und
bewusst nicht vorregistriert.
CSS: `admin.css` neben der Einstiegskomponente, Klassen mit Präfix `admin-`.
