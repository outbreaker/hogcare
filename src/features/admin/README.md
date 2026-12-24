# Feature: Plattform und Verwaltung (Arbeitsstrom D)

Plattform, Demo und Verwaltung. PR #94 enthält keine API und keine
Migration (`017` bleibt frei). Geplanter Offboarding-Schnitt:
`public/api/members.php` mit `members-lib.php` (in den
Deploy-Allowlists vorregistriert, Umsetzung als eigener PR).
Passwort-Reset und Dokumente erst nach dem Mail-/Storage-Gate
(siehe `docs/architektur-und-betrieb.md`, Abschnitt „Welle 0“) und
bewusst nicht vorregistriert.
CSS: `admin.css` neben der Einstiegskomponente, Klassen mit Präfix `admin-`.
