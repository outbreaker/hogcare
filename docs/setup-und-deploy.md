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

Deploy-Jobs laufen erst, wenn outbreaker die Repository-Variable `HOGCARE_DEPLOY_ENABLED=true` setzt.

Secrets in den Environments `dev` und `prod`:

- `DB_DATABASE`, `DB_HOST`, `DB_PASSWORD`, `DB_USER`
- `FTP_HOST`, `FTP_PASSWORD`, `FTP_TARGET_DIR`, `FTP_USER`

`FTP_TARGET_DIR` muss im `dev`-Environment exakt das FTP-Verzeichnis sein, das als Document Root von `hogcare.test.outbreaker.org` ausgeliefert wird. Der Preview-Deploy schreibt nach `$FTP_TARGET_DIR/pr-<nr>/`, die Preview liegt dann unter `https://hogcare.test.outbreaker.org/pr-<nr>/`. Zeigt `FTP_TARGET_DIR` auf ein anderes Verzeichnis, meldet FTPS Erfolg, die Preview-URL liefert aber 404 (siehe Issue #64).

Im `prod`-Environment muss `FTP_TARGET_DIR` entsprechend der Document Root von `hogcare.outbreaker.org` sein.

Ohne diese Einstellungen laufen validate/build-pr, Deploy wird übersprungen und im PR als Owner-Schritt gemeldet. Fork-PRs bekommen keine Secrets.

Migrationen werden ab Fachtabellen versioniert und in CI frisch sowie erneut ausgeführt getestet; Foundation-SQL bleibt idempotent. Main-Deploy-Migrationen, Storage-Schutz und Rollback sind noch nicht Teil dieser Foundation und werden in Issue #11 bzw. dem Copilot-Folge-Issue #65 umgesetzt; bis dahin `HOGCARE_DEPLOY_ENABLED` für `prod` nicht aktivieren.
