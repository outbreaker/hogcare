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

- `validate`: Checkout, Node- und PHP-Setup, Frontend-Dependencies,
  PHP-Lint, Tests, MySQL-Migrationstests mit MySQL-Service, Dependency-Audit,
  Frontend-Build.
- `build-pr`: PR-Paket nur für PRs aus dem eigenen Repository bauen;
  Fork-PRs erhalten keine Deploy-Secrets.
- `deploy-pr`: lokales reusable Workflow, das der PR-CI-Workflow nach
  erfolgreicher Validierung und Paket-Erstellung aus derselben PR-Version
  aufruft; lädt nur die Artefakte dieses Laufs und deployt per FTPS für
  same-repository PRs automatisch nach
  `hogcare.test.outbreaker.org/pr-<nr>/`, wenn
  `HOGCARE_DEPLOY_ENABLED=true` in Environment `dev` gesetzt ist.
- `deploy`: Main-Deploy verwendet Environment `prod`, läuft nur bei Push auf
  `main` und nur wenn `HOGCARE_DEPLOY_ENABLED=true` gesetzt ist. Ein Concurrency-
  Group serialisiert Deploys ohne ältere Läufe abzubrechen. Migrationen aus `database/migrations/` werden vom Runner
  `database/migrate.php` gegen die PROD-DB angewendet (`schema_migrations`).
- `cleanup-pr`: `pull_request_target` beim Schließen eines PR-Verzeichnisses,
  nur für PRs aus dem eigenen Repository und wenn
  `HOGCARE_DEPLOY_ENABLED=true` in Environment `dev` gesetzt ist. Preview-
  Deploy und Cleanup desselben PRs sind serialisiert; Cleanup löscht nur das
  jeweilige `pr-<nr>`-Verzeichnis.
- Die Deploy-Freigabe `HOGCARE_DEPLOY_ENABLED=true` ist eine optionale
  Environment-Variable. Die Workflows prüfen sie im jeweiligen Jobschritt,
  nachdem das Environment aufgelöst wurde.
  PR-CI bekommt keine Deploy-Secrets. Vorschau verwendet Environment `dev`, Cleanup nur `FTP_*`.
  Preview- und Main-Deploy wenden Migrationen vom Runner gegen die
  Remote-DB an und benötigen `DB_DATABASE`, `DB_HOST`, `DB_USER`,
  `DB_PASSWORD` aus `dev` bzw. `prod`. Ohne Freigabe oder bei unvollständiger FTP-Konfiguration
  wird nicht übertragen.
- CodeQL und Dependabot nach Repo-Einstellungen aktivieren, soweit Rechte reichen.
- Die aktiven Workflow-Dateien liegen unter `.github/workflows/` und stehen
  in CODEOWNERS unter outbreaker.
- Preview-Deploy verwendet explizites FTPS auf Port 21:
  `FTP_HOST` enthält nur den Hostnamen, ohne Schema oder Port.
  TLS für Anmeldung und Datenkanal sowie Zertifikatsprüfung sind Pflicht.
  `FTP_TARGET_DIR` bleibt ein Environment-Secret und bezeichnet einen
  absoluten kanonischen Unterpfad innerhalb der eingeschränkten FTP-Wurzel,
  keinen Betriebssystempfad; ohne abschließenden Slash. Preview-Ziel ist
  darunter `pr-<nr>/`.
  Vor dem Upload prüft ein separater Schritt Anmeldung, Zielverzeichnis
  und Verzeichnislisting (ohne Dateinamen ins Log zu schreiben).
  Die Preview prüft zusätzlich die FTP-Wurzel und meldet, ob die erste
  Komponente des konfigurierten Zielpfads im Listing vorkommt; Dateinamen
  werden dabei nicht ausgegeben.
  Netzwerkoperationen haben 20 Sekunden Timeout und höchstens einen Versuch;
  der Verbindungstest ist auf zwei Minuten, der Deploy-Job auf zehn Minuten
  begrenzt. FTPS-Fehler brechen den Job ab.
- Ein Allowlist-Guard beschränkt Deploy-Artefakte auf App-Dateien. Prod nutzt
  `mirror -R` ohne `--delete` und prüft vorab, dass im öffentlichen Ziel keine
  Altdateien außerhalb der Allowlist liegen. Prod-Runs prüfen vor Upload den
  aktuellen `main`-Head. Preview darf nur ihr PR-Unterverzeichnis löschen
  und prüft auch leere Verzeichnisse im Artefakt. Nach Deploy werden
  HTTP-Startseite (bytegenau zum Artefakt) und Health-API geprüft. Details:
  `docs/setup-und-deploy.md`.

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
- Demo-Station für PRs, danach Demo e.V. Demo-Station; Testaccounts
  vergibt outbreaker an den Verein.
