# Setup und Deploy

## Lokal

```bash
npm ci
npm test
npm run build
bash scripts/package.sh
php -S 127.0.0.1:8080 -t dist-package
```

Für die Frontend-Entwicklung zusätzlich `npm run dev`. Die Demo-Startseite ruft `api/health.php` auf; im Vite-Devserver ohne PHP erscheint die deutsche Fehlermeldung, im Build/Preview mit PHP ist der Status grün.

## Datenbanken

`db/schema.sql` und `db/seed-demo.sql` sind idempotent und enthalten in dieser Foundation nur Demo e.V./Demo-Station. Rollen, Teams, Fälle, Laborproben und Plätze folgen mit den Fachtabellen in Issue #12 und eigenen Issues. Datenbankdateien werden nicht in `dist-package` kopiert und nicht öffentlich ausgeliefert.

## GitHub Owner-Einstellungen

Preview-Deploy und Cleanup laufen erst, wenn outbreaker die Environment-Variable `HOGCARE_DEPLOY_ENABLED=true` im Environment `dev` setzt. Der Main-Deploy ist zusätzlich im Workflow hart deaktiviert; eine Variable im Environment `prod` kann ihn nicht freischalten.

Vorhandene Environment-Secrets in `dev` und `prod`:

- `DB_DATABASE`, `DB_HOST`, `DB_PASSWORD`, `DB_USER`
- `FTP_HOST`, `FTP_PASSWORD`, `FTP_TARGET_DIR`, `FTP_USER`

Die PR-CI erhält keine FTP- oder DB-Secrets. Der Preview-Deploy läuft als separates, default-branch-kontrolliertes `workflow_run` nach erfolgreicher CI und lädt nur das gebaute Artefakt aus genau diesem Lauf. Der Cleanup verwendet `pull_request_target`, damit auch dabei kein PR-kontrollierter Workflow die FTP-Secrets verarbeitet. Preview-Deploy und Cleanup benötigen nur `FTP_*`; `DB_*` werden nicht in einen Workflow injiziert, solange es keine geschützte Remote-Migration gibt.

`FTP_TARGET_DIR` muss im `dev`-Environment ein absoluter, kanonischer Unterpfad innerhalb der eingeschränkten FTP-Wurzel sein (keine Root-, Dot-Segment- oder doppelten Slash-Pfade). Der Preview-Deploy schreibt ausschließlich in `$FTP_TARGET_DIR/pr-<nr>/`; Cleanup löscht ausschließlich dieses PR-Verzeichnis. Nach dem Upload prüft CI sowohl `https://hogcare.test.outbreaker.org/pr-<nr>/` als auch die Health-API unter `/api/health.php` per HTTP.

Fork-PRs bekommen keine Secrets und lösen keinen Preview-Deploy aus. Ohne `HOGCARE_DEPLOY_ENABLED=true` laufen Tests und Build weiter, die FTPS-Aktionen werden übersprungen.

## Migrationen und Produktions-Deploy

CI führt `db/schema.sql` und `db/seed-demo.sql` auf einer frischen Testdatenbank und erneut auf derselben Datenbank aus. Es gibt noch keinen Remote-Migrationsschritt. Die SQL-Dateien liegen nicht im öffentlichen Paket; das Paket enthält nur das Frontend und `public/api`.

Der Main-Deploy bleibt hart deaktiviert, weil noch kein isoliertes Produktions-Release, kein geschützter Remote-Migrationsschritt und kein getesteter Produktions-Rollback existiert. Keine Änderung von `HOGCARE_DEPLOY_ENABLED` oder ein manuelles Starten darf als Freigabe verstanden werden. Vor einer späteren Aktivierung müssen Migrationen versioniert, in Reihenfolge vor dem Codewechsel ausgeführt und idempotent sowie rückwärtskompatibel sein. Schemaänderungen erfolgen expand/contract; destruktive Änderungen benötigen einen gesonderten, überprüften Rückweg. SQL-Artefakte dürfen nur über den geschützten Migrationsschritt übertragen/ausgeführt werden und niemals unter einer öffentlichen URL liegen.

## Rollback und Testsystem

Derzeit gibt es keinen automatischen Produktions-Deploy und daher auch keinen automatischen Produktions-Code- oder Datenbank-Rollback. Vor einer künftigen Freigabe sind ein unveränderliches vorheriges Release-Artefakt und ein getesteter Datenbank-Snapshot/Restore erforderlich. Bei einem fehlgeschlagenen Code-Deploy muss auf das vorherige Release zurückgeschaltet werden, ohne Uploads, Anhänge oder Runtime-Storage zu überschreiben oder zu löschen. Ein Schema-Rollback wird nicht versprochen: nach einer Migration sind ein kompatibler Code-Rollback und eine vorwärtsgerichtete Reparatur zu bevorzugen; ein Datenbank-Restore erfolgt nur kontrolliert aus einem geprüften Snapshot und kann zwischenzeitliche Daten verlieren.

Der Preview-Cleanup entfernt nur dessen `pr-<nr>`-Dateien. Die gemeinsame Test-DB und das gemeinsame Test-Storage werden nicht automatisch zurückgedreht. Aktuell führt der Preview-Deploy keine Remote-Migrationen aus; zukünftige Testmigrationen müssen idempotent und rückwärtskompatibel sein. Demo-Daten können nur über einen separat autorisierten, geprüften Snapshot/Reset wiederhergestellt werden; ein automatischer Reset ist nicht vorhanden und fremde Testdaten dürfen nicht gelöscht werden. Der Paket-Test prüft, dass DB-Dateien sowie beispielhafte Upload- und Storage-Dateien nicht ins öffentliche Paket gelangen.

Issue #11 wird damit nicht geschlossen: Remote-Migrationen, Produktions-Release/Rollback und produktiver Storage-Schutz sind nicht implementiert oder gegen ein echtes Zielsystem getestet.
