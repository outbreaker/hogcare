# ADR 0001: Architektur und Datenmodell-Leitplanken

Status: akzeptiert für Foundation, Änderungen nur per neuem ADR.

## Entscheidung

- Frontend: React + TypeScript mit Vite, responsive Web-App für Handy, Tablet und PC.
- Backend: PHP 8.5 REST-API, MySQL. Kein Node-Backend auf dem Webspace; Node nur Build/Test.
- Struktur: Verein/Mandant → Station → Fall. Teams sind unabhängige Gruppierungen, getrennt von Rollen.
- Öffentliche Demo heißt **Demo e.V.** mit Demo-Station. HogCare bleibt für viele Vereine offen.
- Domains: `hogcare.outbreaker.org` für main, `hogcare.test.outbreaker.org/pr-<nr>/` für PR-Vorschauen.
- Test-DB und Test-Storage werden von PRs gemeinsam genutzt. Migrationen sind deshalb idempotent und rückwärtskompatibel; Testdaten brauchen eindeutige Präfixe.
- Rechte werden serverseitig geprüft. Labor-Sichten dürfen keine Finder-Personendaten ausliefern.
- Verlauf/Audit sind append-only; Korrekturen werden markiert und mit altem/neuem Wert, Autor, Zeitpunkt und optional Grund protokolliert.
- Anhänge werden nur nach Berechtigungsprüfung ausgeliefert und liegen nicht öffentlich im Webroot.
- Secrets nur in GitHub Environments/Server-Umgebung, nie im Repo.

## Folgen

Fachtabellen, Auth, Rollen, Teams, Zuweisungen und Fallakte kommen in eigenen Issues auf diesem Grundgerüst. Foundation enthält nur App-Shell, Health-API, Demo-Mandant/Station und Pipelines.
