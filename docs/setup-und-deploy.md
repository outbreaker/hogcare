# Setup und Deploy

## Lokal

```bash
npm ci
npm test
npm run build
php -S 127.0.0.1:8080 -t public
```

Für die Frontend-Entwicklung zusätzlich `npm run dev`. Die Demo-Startseite ruft `api/health.php` auf; im Vite-Devserver ohne PHP erscheint die deutsche Fehlermeldung, im Build/Preview mit PHP ist der Status grün.

## Datenbanken

`db/schema.sql` und `db/seed-demo.sql` sind idempotent und enthalten nur Demo e.V./Demo-Station. Fachtabellen folgen in eigenen Issues.

## GitHub Owner-Einstellungen

Deploy-Jobs laufen erst, wenn outbreaker diese Repository-Variablen setzt:

- `HOGCARE_DEPLOY_ENABLED=true`
- `HOGCARE_FTP_HOST`, `HOGCARE_FTP_USER`, `HOGCARE_MAIN_PATH`, `HOGCARE_TEST_PATH`

Secrets in Environments `DEV` und `PROD`:

- `HOGCARE_FTP_PASSWORD`
- Datenbank- und App-Secrets der jeweiligen Umgebung

Ohne diese Einstellungen laufen validate/build-pr, Deploy/Cleanup werden übersprungen und im PR als Owner-Schritt gemeldet. Fork-PRs bekommen keine Secrets.

Migrationen werden ab Fachtabellen versioniert und in CI frisch sowie erneut ausgeführt getestet; Foundation-SQL bleibt idempotent.
