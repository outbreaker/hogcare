# Architektur und Betrieb

## Stack

- Frontend: React + TypeScript, responsive Web-App für Handy, Tablet, PC.
- Backend: PHP 8.5 REST-API, MySQL. Kein Node.js-Backend auf dem Webspace.
- Node.js nur für Entwicklung, Build und Tests.
- UI Deutsch, deutsche Formate, Dezimalkomma korrekt parsen.

## Domains und Umgebungen

- `hogcare.outbreaker.org`: main-Branch, Pilot-/Produktivstand.
- `hogcare.test.outbreaker.org/pr-<nr>/`: PR-Vorschau je Pull Request.
- Test-DB und Test-Storage werden von allen PRs gemeinsam genutzt.
  Deshalb: Migrationen idempotent und rückwärtskompatibel, Testdaten mit
  eindeutigem Präfix, Demo-Station mit fiktiven Daten, keine fremden
  Testdaten löschen, keine echten Personendaten in Vorschauen.
- Forks/eigene Provider mit eigener Domain sind später möglich, nicht
  Scope des Piloten.
- Serverstandort und Backups in Deutschland sind Betriebsvorgabe.

## Pipelines (Vorbild FeWoDashboard, angepasst)

- `validate`: Checkout, Node-Setup, Frontend-Dependencies, PHP-Dependencies,
  PHP-Lint, Tests, MySQL-Migrationstests mit MySQL-Service, Dependency-Audit,
  Frontend-Build.
- `build-pr` / `deploy-pr`: PR-Paket bauen und nach
  `hogcare.test.outbreaker.org/pr-<nr>/` deployen, nur für PRs aus dem
  eigenen Repository, keine Secrets an Fork-PRs.
- `deploy`: nur bei Push auf main nach grünem validate, Ziel
  `hogcare.outbreaker.org`, Konfiguration aus Secrets, Migrationen vor
  Deploy, Storage-Zugriffsschutz prüfen.
- `cleanup-pr`: geschlossene PR-Verzeichnisse per FTPS löschen,
  PR-Nummer und Zielpfad strikt validieren.
- CodeQL und Dependabot nach Repo-Einstellungen aktivieren, soweit Rechte reichen.
- Workflow-Dateien brauchen ggf. `workflow`-Scope; Anlage durch outbreaker
  oder Agent mit ausreichenden Rechten, Secrets nur in GitHub Environments.

## Datenmodell-Leitplanken

- Verein → Station → Fall; Teams unabhängig von Rollen und Stationen.
- Explizite Zuweisungstabelle Person ↔ Fall mit Status, Zeitraum, Quelle,
  Ablehnung und Historie; Sichtbarkeit folgt Zuweisung, nicht nur Station.
- Rollen je Person und Kontext; Mehrfachrollen; aktive Kontexte sichtbar,
  Rechte nicht ungeprüft addieren, besonders Labor plus Zusatzrolle.
- Finder-Personendaten getrennt modellieren; Labor-API ohne Personendaten.
- Append-only Verlauf und Audit-Log; Korrekturen als markierte Änderung mit
  altem/neuem Wert, Autor, Zeitpunkt, Grund; Rollback als neue Aktion.
- Fallnummer je Station/Jahr transaktionssicher vergeben.
- Platzbelegung transaktionssicher prüfen; keine Überbuchung auch bei
  parallelen Zuweisungen.
- Retention-Jobs für Finder-Daten (Default 2 Jahre, konfigurierbar) und
  Namenssichtbarkeit nach Offboarding (X Jahre konfigurierbar).
- Anhänge außerhalb öffentlicher Auslieferung, nur nach Rechteprüfung.

## Auth und Sicherheit

- E-Mail-Account und Google-Login zum Start, 2FA möglich, weitere Anbieter
  einrichtbar. Einladungen für Team-/Plattformbeitritt.
- Sessions serverseitig invalidierbar; Offboarding wirkt sofort.
- Berechtigungen immer im Backend; Tests für jede Rolle und jeden
  kritischen Endpunkt, inklusive Labor ohne Finder-Daten und Päppler
  nur zugeordnete Fälle.
- Export/Löschen nur Stationsleitung; optionaler Vier-Augen-Workflow mit
  Zuständen angefragt, genehmigt, ausgeführt, auch wenn Default aus ist.

## Betrieb

- Backups für DB und Anhänge getrennt, Restore regelmäßig testen.
- Monitoring, Fehlerprotokoll, Update- und Sicherheitsprozess als eigene Issues.
- Demo-Station für PRs, danach Stachelkugel Petershagen; Testaccounts
  vergibt outbreaker an den Verein.
