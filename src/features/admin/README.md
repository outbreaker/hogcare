# Feature: Plattform und Verwaltung (Arbeitsstrom D)

Plattform, Demo und Verwaltung. Geplante API-Dateien
`public/api/password-reset.php`/`password-reset-lib.php` und
`public/api/documents.php`/`documents-lib.php` sind in den
Deploy-Allowlists vorregistriert, Migration `017` ist reserviert.
Umsetzung erst, wenn Mail-Versand bzw. Storage außerhalb des Webroots
geklärt sind (siehe `docs/architektur-und-betrieb.md`, Abschnitt „Welle 0“).
CSS: `admin.css` neben der Einstiegskomponente, Klassen mit Präfix `admin-`.
