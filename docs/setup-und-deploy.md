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

Preview-Deploy und Cleanup laufen erst, wenn outbreaker die Environment-Variable `HOGCARE_DEPLOY_ENABLED=true` im Environment `dev` setzt. Der Main-Deploy auf `main` bleibt für das Environment `prod` bestehen und läuft nur, wenn dessen `HOGCARE_DEPLOY_ENABLED=true` ist. Ohne Freigabe werden keine Build-/FTP-Schritte des Produktions-Jobs ausgeführt.

Vorhandene Environment-Secrets in `dev` und `prod`:

- `DB_DATABASE`, `DB_HOST`, `DB_PASSWORD`, `DB_USER`
- `FTP_HOST`, `FTP_PASSWORD`, `FTP_TARGET_DIR`, `FTP_USER`

Die PR-CI erhält keine FTP- oder DB-Secrets. Der Preview-Deploy läuft als separates, default-branch-kontrolliertes `workflow_run` nach erfolgreicher CI und lädt nur das gebaute Artefakt aus genau diesem Lauf. Der Cleanup verwendet `pull_request_target`, damit auch dabei kein PR-kontrollierter Workflow die FTP-Secrets verarbeitet. Preview-Deploy und Cleanup benötigen nur `FTP_*`; `DB_*` werden nicht in einen Workflow injiziert, solange es keine geschützte Remote-Migration gibt.

`FTP_TARGET_DIR` muss in `dev` und `prod` ein absoluter, kanonischer Unterpfad innerhalb der eingeschränkten FTP-Wurzel sein: keine Root-, Dot-Segment- oder doppelten Slash-Pfade und **kein abschließender Slash**. outbreaker prüft das gesetzte Format im Environment `dev` vor dem Merge; der Secret-Wert wird dabei nicht ausgegeben. Der Preview-Deploy schreibt ausschließlich in `$FTP_TARGET_DIR/pr-<nr>/`; Cleanup löscht ausschließlich dieses PR-Verzeichnis. Nach dem Upload vergleicht der Workflow den HTTP-Inhalt der Startseite bytegenau mit `dist-package/index.html` (bis zu drei Versuche; der Deploy-SHA-Query-Parameter dient nur als Cache-Buster) und prüft zusätzlich die Health-API.

Fork-PRs bekommen keine Secrets und lösen keinen Preview-Deploy aus. Ohne `HOGCARE_DEPLOY_ENABLED=true` laufen Tests und Build weiter, die FTPS-Aktionen werden übersprungen.

## Migrationen und Produktions-Deploy

CI führt `db/schema.sql` und `db/seed-demo.sql` auf einer frischen Testdatenbank und erneut auf derselben Datenbank aus. Es gibt noch keinen Remote-Migrationsschritt. Der `prod`-Deploy vergleicht Schema-Dateien mit dem Commit des letzten erfolgreichen Main-Prod-Deploys und bricht bei Änderungen ab. So bleibt ein nicht migrierter Schemawechsel auch nach späteren Code-only-Pushes blockiert, bis ein geschützter Migrationsschritt umgesetzt ist. Die SQL-Dateien liegen nicht im öffentlichen Paket; das Paket enthält nur das Frontend und freigegebene App-Dateien.

Das Produktionspaket wird vor dem Upload gegen eine Allowlist geprüft: `index.html`, JavaScript-/CSS-Dateien direkt unter `assets/` sowie `api/health.php` und `api/bootstrap.php`; auch Verzeichnisse werden geprüft, nur `assets/` und `api/` sind erlaubt. Zusätzlich prüft der Prod-Job die vorhandenen Dateien im Document Root gegen dieselbe Liste und bricht bei alten/unerwarteten öffentlichen Dateien ab. Vor dem Aktivieren muss outbreaker vorhandene Altdateien, z. B. weitere PHP-/SQL-Dateien oder Uploads, außerhalb des Document Roots sichern/entfernen; der Workflow löscht solche Dateien nicht automatisch. Der Prod-Deploy verwendet FTPS `mirror -R` **ohne `--delete`**, damit Dateien auf dem Server nicht pauschal entfernt werden. Vorschau verwendet weiter `--delete`, aber ausschließlich im einzelnen `pr-<nr>`-Unterverzeichnis und erst nach vollständiger Datei- und Verzeichnis-Allowlist.

Vor dem Upload prüft der Main-Job außerdem erneut per GitHub API, dass sein Commit noch der aktuelle `main`-Head ist. Ältere queued Runs werden so übersprungen; die nicht-abbrechende Concurrency-Gruppe bleibt erhalten. Der letzte Prod-Schema-Stand wird aus abgeschlossenen Runs mit `conclusion=success` gesucht und nur dann akzeptiert, wenn der Deploy-Job und dessen FTPS-Deploy-Step erfolgreich waren.

Remote-Migrationen sind noch nicht implementiert. Zukünftige Migrationen müssen versioniert, in Reihenfolge vor dem Codewechsel ausgeführt sowie idempotent und rückwärtskompatibel sein. Schemaänderungen erfolgen expand/contract; destruktive Änderungen benötigen einen gesonderten, überprüften Rückweg. SQL-Artefakte dürfen nur über den geschützten Migrationsschritt übertragen/ausgeführt werden und niemals unter einer öffentlichen URL liegen. Bis dieser Schritt existiert, verhindert der Deploy-Guard Schemaänderungen, statt sie stillschweigend mit neuem Code zu kombinieren.

## Rollback und Testsystem

Es gibt keinen automatischen Produktions-Code- oder Datenbank-Rollback. Für einen reinen Code-Rollback revertiert outbreaker den fehlerhaften Main-Commit über einen geprüften PR; der nächste Push auf `main` deployt das vorherige App-Verhalten erneut. Da Prod-Uploads nicht mit `--delete` synchronisiert werden und nicht in der App-Allowlist liegen, bleiben sie unberührt. Es gibt keine automatische Rücknahme eines Schemawechsels: db-Änderungen werden aktuell vor Deploy abgewiesen. Sobald Migrationen hinzukommen, sind ein kompatibler Code-Rollback und eine vorwärtsgerichtete Reparatur zu bevorzugen; Datenbank-Restore erfolgt nur kontrolliert aus einem geprüften Snapshot und kann zwischenzeitliche Daten verlieren. Der Code-Rollback ist durch CI-Guards abgesichert, aber noch nicht gegen das Produktions-FTP-Ziel als Probe ausgeführt.

Der Preview-Cleanup entfernt nur dessen `pr-<nr>`-Dateien. Die gemeinsame Test-DB und das gemeinsame Test-Storage werden nicht automatisch zurückgedreht. Aktuell führt der Preview-Deploy keine Remote-Migrationen aus; zukünftige Testmigrationen müssen idempotent und rückwärtskompatibel sein. Demo-Daten können nur über einen separat autorisierten, geprüften Snapshot/Reset wiederhergestellt werden; ein automatischer Reset ist nicht vorhanden und fremde Testdaten dürfen nicht gelöscht werden.

`workflow_run`-Preview-Deploys benötigen die Workflow-Datei auf dem Default-Branch. Für diesen PR kann daher keine echte Preview-Verifikation stattfinden. Issue #65 wird nicht automatisch geschlossen: nach dem Merge muss ein Folge-PR einen erfolgreichen Preview-Deploy, den Inhalt-/Health-Check sowie Cleanup und Desktop-/Mobilprüfung bestätigen. Issue #11 bleibt offen, bis Remote-Migrationen und ein echter Produktions-Rollback bzw. dessen Probe umgesetzt sind.
