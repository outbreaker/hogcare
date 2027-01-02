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

`database/migrations/001_foundation.sql` und `database/seed-demo.sql` sind idempotent. Der Demo-Seed (Issue #12) enthält Demo e.V. mit Demo-Station (`DEMO`) und Demo-Nebenstation (`DEMO2`), je eine fiktive Person für Stationsleitung, Stationspersonal, Innen-/Außenpäppler, Labor und Tierarzt, eine Mehrfachrollen-Person (Innenpäppler+Labor), eine inaktive Person, drei Plätze mit Zwecken, drei Demo-Fälle mit fiktiven Finder-Daten sowie zwei Demo-Teams. Eindeutige Präfixe für die gemeinsame Test-DB: Slug `demo-…`, E-Mail `demo-…@example.invalid`, Teams `Demo-Team …`. Die Demo-Personen haben kein Passwort (`password_hash` ist `NULL`, kein Login möglich) und bewusst keine Admin-Rolle, damit der Bootstrap-Admin der einzige Admin bleibt. Fälle und Plätze sind integriert (#12); Laborproben und Zuweisungen folgen nach Strang A/C. Datenbankdateien werden nicht in `dist-package` kopiert und nicht öffentlich ausgeliefert.

### Demo-Daten und Reset

Der Seed läuft nicht im Deploy und nur in CI/DEV, niemals in PROD. `database/seed-demo.sql` erneut auszuführen ist kein vollständiger Reset: Der Seed ergänzt fehlende Demo-Zeilen und stellt nur bestimmte Felder wieder her; bestehende Fälle und Plätze werden nicht vollständig überschrieben.

Für einen reproduzierbaren Preview-Stand wird stattdessen der alte Demo-Mandant archiviert und ein neuer Demo-Mandant angelegt. Dabei werden bestehende User nicht geändert; ihre Mitgliedschaften, Rollen und persönliche Menüreihenfolge werden in den neuen Mandanten kopiert. Der alte Mandant und alle verknüpften Fachdaten bleiben erhalten; seine Stationen und Mitgliedschaften werden deaktiviert. Es werden keine Tabellen geleert, keine Append-only-Trigger umgangen und keine Migrationen oder Schemaobjekte verändert. Wegen der unveränderlichen Historie ist dies eine Mandantenrotation, kein Löschen oder idempotenter „Reset“: Jeder Lauf archiviert den aktuellen Stand erneut und erzeugt einen neuen Demo-Stand.

Die Ausführung ist ausschließlich manuell über den Workflow **Testdaten-Mandant rotieren** auf `main` mit der Eingabe `RESET` möglich. Der PHP-CLI-Guard verlangt zusätzlich `HOGCARE_ENVIRONMENT=dev`, die ausdrückliche Reset-Freigabe und die exakte Ziel-Allowlist `HOGCARE_RESET_ALLOWED_TARGET` (`<host>/<datenbank>`, getrennt von den DB-Secrets als Environment-Variable konfiguriert); Produktionsmarkierungen und jede Zielabweichung werden fail-closed abgewiesen. Der Workflow nutzt das geschützte Environment `dev` und dieselbe Concurrency-Gruppe wie Preview-Deploys. Die gemeinsame Test-DB wird von allen PR-Previews geteilt: Ein Lauf wirkt auf alle Previews gleichzeitig und darf keinesfalls während laufender Desktop- oder Mobil-Finaltests ausgeführt werden.

Das vollständige Tabelleninventar und die Wirkung der Rotation stehen in [Testdaten-Mandant rotieren](testdaten-rotation.md). Schema/Migrationen und Datenbank-Trigger bleiben unverändert.

## GitHub Owner-Einstellungen

Preview-Deploy und Cleanup laufen erst, wenn outbreaker die Environment-Variable `HOGCARE_DEPLOY_ENABLED=true` im Environment `dev` setzt. Der Main-Deploy auf `main` bleibt für das Environment `prod` bestehen und läuft nur, wenn dessen `HOGCARE_DEPLOY_ENABLED=true` ist. Ohne Freigabe werden keine Remote-Migrations-, FTP- oder Health-Check-Schritte ausgeführt.

Vorhandene Environment-Secrets und -Variablen in `dev` und `prod`:

- `DB_DATABASE`, `DB_HOST`, `DB_PASSWORD`, `DB_USER`
- `HOGCARE_ADMIN_EMAIL`, `HOGCARE_ADMIN_NAME`, `HOGCARE_ADMIN_PASSWORD`
- Secrets: `FTP_HOST`, `FTP_PASSWORD`, `FTP_USER`
- Variable: `FTP_TARGET_DIR` (kein Zugangsdaten-Secret; der Zielpfad ist keine Zugangsinformation)
- Optional für Passwort-Reset-Mails (#122): Secrets `HOGCARE_MAIL_FROM`, optional `HOGCARE_MAIL_FROM_NAME` (Absendername, z. B. Vereinsname; ohne Steuerzeichen/spitze Klammern, Umlaute erlaubt) und kanonische `HOGCARE_PUBLIC_URL` (nur HTTPS, außer lokal) je Environment (`dev`/`prod`) als GitHub-Environment-**Secrets** (keine Werte im Repo). Die Deploy-Workflows reichen sie an `scripts/create-runtime-config.php` weiter; das Skript validiert sie und übernimmt sie in die Runtime-Config: `HOGCARE_MAIL_FROM`/`HOGCARE_PUBLIC_URL` zusammen oder keine, `HOGCARE_MAIL_FROM_NAME` nur zusammen mit ihnen; halb gesetzte/ungültige Werte brechen fail-closed ab. In `dev` ergänzt der Preview-Workflow die Basis-URL um `pr-<nr>/`; ist `HOGCARE_PUBLIC_URL` nicht gesetzt, bleibt die Preview-URL leer und es wird kein Reset-Link erzeugt. Versand über `mail()` des Hostings (SMTP/1blu) mit Envelope-Sender gleich Absenderadresse und RFC-2047-kodiertem Betreff. Er läuft erst nach der Antwort (PHP-FPM: `fastcgi_finish_request`; sonst Antwort mit `Content-Length`/`Connection: close` vollständig ausliefern und flushen, dann senden) plus Mindestantwortzeit, damit keine Konto-Enumeration per Latenz möglich ist; ohne Konfiguration Admin-Link-Fallback. `api/health.php` meldet unter `mail` nur Booleans (`mailFromSet`/`mailFromNameSet`/`publicUrlSet`), `fastcgiFinishRequest` und `sapi` zur Diagnose, keine Werte.

### Passwort-Reset-Mail live testen (#122, Owner)

Die Workflows reichen die Secrets im jeweiligen Runtime-Config-Schritt weiter. In `.github/workflows/ci.yml` (Environment `prod`):

```yaml
HOGCARE_MAIL_FROM: ${{ secrets.HOGCARE_MAIL_FROM }}
HOGCARE_MAIL_FROM_NAME: ${{ secrets.HOGCARE_MAIL_FROM_NAME }}
HOGCARE_PUBLIC_URL: ${{ secrets.HOGCARE_PUBLIC_URL }}
```

In `.github/workflows/deploy-pr.yml` (Environment `dev`) ergänzt der Workflow die PR-Nummer:

```yaml
HOGCARE_MAIL_FROM: ${{ secrets.HOGCARE_MAIL_FROM }}
HOGCARE_MAIL_FROM_NAME: ${{ secrets.HOGCARE_MAIL_FROM_NAME }}
HOGCARE_PUBLIC_URL: ${{ secrets.HOGCARE_PUBLIC_URL && format('{0}/pr-{1}/', secrets.HOGCARE_PUBLIC_URL, steps.preview-inputs.outputs.pr_number) || '' }}
```

Die Bedingung sorgt dafür, dass ohne gesetztes dev-Secret weiterhin ein leerer Wert ankommt (kein Mailversand, Admin-Link-Fallback) statt einer ungültigen URL, die jeden Preview-Deploy fail-closed abbrechen würde. Voraussetzung: `HOGCARE_PUBLIC_URL` in `dev` ohne abschließenden Schrägstrich und ohne `pr-<nr>`-Suffix setzen (siehe Schritt 1), sonst entsteht ein doppelter Schrägstrich bzw. ein falscher Pfad.

1. In `dev` (Test) bzw. `prod` die Secrets setzen: `HOGCARE_MAIL_FROM` = Absenderadresse des Hostings, optional `HOGCARE_MAIL_FROM_NAME` = Anzeigename des Absenders (erscheint als `Name <adresse>` im From-Header; leer lassen für nur die Adresse), `HOGCARE_PUBLIC_URL` = kanonische Basis-URL der Umgebung ohne abschließenden Schrägstrich (prod: `https://hogcare.outbreaker.org`, dev: `https://hogcare.test.outbreaker.org`). In `prod` ist das zugleich die App-URL; in `dev` hängt der Preview-Workflow `/pr-<nr>/` an, sodass Reset-Links auf genau die Vorschau zeigen, aus der sie angefordert wurden. Die dev-Basis allein ist **keine** gültige App-URL und darf nicht als Reset-Ziel verwendet werden.
2. Deploy auslösen (Preview bzw. Main) und grünen Lauf abwarten; bei halb/ungültig gesetzten Secrets bricht der Runtime-Config-Schritt mit deutscher Meldung ab.
3. Auf der Umgebung „Passwort vergessen“ mit einer eigenen Testadresse anfordern, Mail-Eingang prüfen (Absender inkl. Anzeigename, Link `#reset=…`, 60 Minuten gültig), Link öffnen, neues Passwort setzen, Login damit prüfen; alter Link darf kein zweites Mal funktionieren. Beim Preview-Test muss der Link auf `https://hogcare.test.outbreaker.org/pr-<nr>/#reset=…` derselben PR-Vorschau zeigen; zeigt er nur auf die dev-Basis, ist der Test nicht bestanden.
4. Gegenprobe ohne Secrets bzw. mit unbekannter Adresse: gleiche generische Antwort, kein Versand, Admin-Reset-Link in der Mitgliederverwaltung funktioniert weiter als Fallback.
5. Kommt keine Mail an: zuerst `api/health.php` prüfen (`mail.mailFromSet`/`publicUrlSet` müssen `true` sein, sonst fehlen die Environment-Secrets im jeweiligen Environment `dev`/`prod` oder der Deploy lief vor dem Setzen), dann Hosting-/SMTP-Einstellung (1blu), Absenderberechtigung (SPF/DKIM) und PHP-Fehlerlog (`hogcare password reset mail REJECTED by mail()`) beim Provider prüfen; die App meldet bewusst keinen Unterschied zwischen bekannter/unbekannter Adresse.

### Anhänge-Storage (#29)

Fotos/Dokumente liegen wie bei FeWoDashboard im Hauptordner
`hogcare-storage` im Document Root (Vorschau
`hogcare.test/hogcare-storage`, Produktion
`hogcare/hogcare-storage`), darunter
`<Stationsname>-<Stations-ID>/<Aktennummer>/fotos|dokumente/` mit
zufälligen Dateinamen (0600). Der Hauptordner wird beim ersten
Upload angelegt, muss für PHP schreibbar sein und bekommt eine
`.htaccess`-Guard-Datei (`Require all denied`) plus `index.html`;
nach dem ersten Upload prüfen, dass eine Direkt-URL auf
`/hogcare-storage/` mit 403/404 verweigert wird (Apache muss
`.htaccess` auswerten). Ohne Konfiguration leitet die API genau
diesen Default je Umgebung ab (Vorschau `pr-<nr>`: Document Root
ist der Parent; Produktion: App-Ordner ist der Document Root).
Optional kann der Owner je Environment das Secret
`HOGCARE_STORAGE_PATH` setzen und in beiden Workflows im
Runtime-Config-Schritt durchreichen
(`HOGCARE_STORAGE_PATH: ${{ secrets.HOGCARE_STORAGE_PATH }}`);
`scripts/create-runtime-config.php` validiert und übernimmt es
fail-closed. Workflow-Dateien kann `robodev2026` nicht schreiben.
Relativ ist erlaubt und wird gegen den Webspace-Root (Parent des
Document Roots) aufgelöst: `hogcare.test/hogcare-storage` (dev)
bzw. `hogcare/hogcare-storage` (prod) sind die korrekten Werte
und entsprechen dem Default; ein absoluter Server-Pfad geht
ebenfalls. Punktsegmente sind verboten. Der Storage liegt strikt
innerhalb des eigenen Website-Roots und nur exakt in
`hogcare-storage`: kein `../` in andere Pages (z. B.
`hogcare/...` aus der Vorschau oder `hogcare.test/...` aus der
Produktion) und kein Geschwisterordner außerhalb; die Runtime
lehnt alles andere fail-closed ab.
Backup/Restore muss den Hauptordner zusammen mit der DB sichern;
Preview-Dateien sind Testdaten und werden beim PR-Cleanup nicht
automatisch gelöscht.

Die Admin-Werte als GitHub-Environment-Secrets jeweils in `dev` und `prod`
anlegen. Nach erfolgreichem Upload verwendet der Deploy die vorhandene CLI-
Bootstrap-Logik. Fehlt eines der drei Secrets, wird der Bootstrap mit einer
Warnung übersprungen; die Deploys laufen weiter. Ist bereits ein aktiver Admin
vorhanden, bleibt er unverändert und der Bootstrap wird erfolgreich
übersprungen. Das Passwort wird weder zurückgesetzt noch für bestehende
Nutzer übernommen. Bei neu angelegtem Admin sind die Secrets die Login-Daten.
Der Preview-Caller gibt die drei Secret-Namen explizit an den wiederverwendbaren
Workflow weiter; dessen Deploy-Job verwendet die Werte aus Environment `dev`.
CI prüft den Deploy-Bootstrap mit fiktiven Daten gegen die isolierte MySQL-
Testdatenbank, einschließlich Admin-Rolle und unverändertem erneutem Aufruf.

`FTP_TARGET_DIR` muss in den Environment-Einstellungen von `dev` und `prod` als Variable angelegt werden. Ein gleichnamiges Secret bitte entfernen; GitHub maskiert Secret-Werte auch dann in Logs, wenn derselbe Wert zusätzlich als Variable gesetzt ist.

Die PR-CI erhält keine FTP- oder DB-Secrets in ihren normalen Jobs. Nach erfolgreicher Validierung und Erstellung der PR-Artefakte ruft CI das lokale reusable Workflow `deploy-pr.yml` auf. Dadurch werden Workflow-Änderungen aus genau diesem PR-Branch ausgeführt und können im selben PR geprüft werden. Der Caller reicht das Actions-Token unter dem nicht-reservierten Namen `GH_TOKEN` sowie die benötigten FTP-/DB-Secrets explizit weiter. Im Deploy-Job kommen die geschützten FTP-/DB-Secrets aus dem Environment `dev`; Forks und externe PRs überspringen diesen Job und erhalten keine Environment-Freigabe. Der Preview-Deploy lädt ausschließlich Paket und nummerierte SQL-Migrationen aus dem aktuellen CI-Lauf. Die Deploy-Job-Bedingung prüft erneut das Repository. Damit sind PR-Workflow-Code und Migrationen aus demselben Repository Teil der Vertrauensgrenze und können DEV-Secrets bzw. die gemeinsame DEV-Datenbank verwenden. Für einen manuellen `workflow_dispatch` auf `main` sucht der Workflow den erfolgreichen CI-Lauf des aktuellen Heads erneut und verlangt weiterhin, dass eine andere Person als der PR-Autor genau diesen Head freigegeben hat. Cleanup verwendet `pull_request` beim Schließen, prüft dieselbe Repository-Zugehörigkeit und erhält nur `FTP_*` aus Environment `dev`; Forks werden übersprungen. Der Cleanup-Job checkt keinen PR-Inhalt aus und führt keine Repository-Skripte aus, sondern verwendet ausschließlich das inline geprüfte Löschskript. Preview-Deploy (DEV) und Main-Deploy (PROD) wenden Migrationen vor dem jeweiligen Code-Upload gegen die Remote-DB an und benötigen dafür `DB_DATABASE`, `DB_HOST`, `DB_USER`, `DB_PASSWORD` aus dem jeweiligen Environment.

Der Deploy meldet auf dem exakten PR-Head den nativen Job-Check `Preview-Deploy` sowie einen detaillierten `Preview-Deploy`-Check mit Link zur Preview und zum Workflow-Lauf. Grün bedeutet, dass Upload und HTTP-/Health-Prüfung erfolgreich waren; bei Fehlern ist der Check rot, bei deaktiviertem oder überholtem Deploy neutral. Der Check erscheint erst, wenn der serialisierte Deploy-Job startet und eine gegebenenfalls konfigurierte Environment-Freigabe vorliegt. Forks erhalten keinen Preview-Deploy-Check. Der Check darf deshalb nicht pauschal als Pflicht-Check für alle PRs konfiguriert werden. Bei Runner-Ausfall oder erzwungenem Abbruch kann ein Check offen bleiben; den Workflow-Lauf prüfen und gegebenenfalls erneut starten.

`FTP_TARGET_DIR` muss in `dev` und `prod` ein kanonischer Unterpfad innerhalb der eingeschränkten FTP-Wurzel sein. Der Workflow verwendet den Variablenwert exakt wie angegeben; ein führender Slash wird nicht ergänzt. Root-, Dot-Segment-, doppelte Slash-Pfade und ein abschließender Slash sind unzulässig. outbreaker prüft das gesetzte Format im Environment `dev` vor dem Merge. Preview- und Main-Deploy prüfen Anmeldung und Datenkanal, tolerieren einen `mkdir -p`-Fehler für ein bereits vorhandenes Zielverzeichnis, schalten danach den FTPS-Fehlerabbruch wieder ein und prüfen den Verzeichniswechsel fail-closed. lftp erhält die validierten Pfade ohne eingebettete Anführungszeichen. Preview schreibt Inhalte ausschließlich in `$FTP_TARGET_DIR/pr-<nr>/`; Cleanup löscht ausschließlich dieses PR-Verzeichnis. Nach dem Upload vergleicht der Workflow den HTTP-Inhalt der Startseite bytegenau mit `dist-package/index.html` (bis zu drei Versuche; der Deploy-SHA-Query-Parameter dient nur als Cache-Buster), prüft die Health-API und verlangt für `api/me.php` ohne Session-Cookie HTTP 401. Der gleiche anonyme Auth-Check läuft in CI gegen die lokale PHP-API.

Für `dev` muss `FTP_TARGET_DIR` dem Document Root von `hogcare.test.outbreaker.org` entsprechen, damit das PR-Unterverzeichnis unter der Preview-URL erreichbar ist. `hogcare.test` wird exakt als `hogcare.test` verwendet; falls der FTP-Server einen führenden Slash benötigt, muss er in der Variable gesetzt werden. Ein erfolgreicher FTPS-Upload beweist die Zuordnung zum HTTP-Document-Root nicht: Bei HTTP 404 die Domain-/Document-Root-Zuordnung beim Hosting prüfen und den Environment-Variablenwert korrigieren. Auch andere Server- oder Routingfehler können 404 verursachen; Preview und Health nach der Korrektur erneut prüfen.

Fork-PRs bekommen keine Secrets und lösen keinen Preview-Deploy aus. Ohne `HOGCARE_DEPLOY_ENABLED=true` laufen Tests und Build weiter; Remote-Migrationen und FTPS-Aktionen werden übersprungen.

## Migrationen und Produktions-Deploy

Migrationen liegen nummeriert im Repo unter `database/migrations/NNN_name.sql` und werden wie bei FeWoDashboard vom Runner `database/migrate.php` in Dateinamen-Reihenfolge gegen die Remote-DB angewendet, aufgezeichnet in `schema_migrations`, idempotent bei erneutem Lauf. DEV-Preview und PROD-Main nutzen die vorhandenen Secret-Namen `DB_DATABASE`, `DB_HOST`, `DB_USER`, `DB_PASSWORD`. SQL-Dateien liegen nicht im öffentlichen Paket. CI führt den Runner zweimal gegen die isolierte MySQL-Datenbank aus, damit auch der erneute idempotente Lauf geprüft wird. Der frühere Schema-Diff-Guard ist entfernt; Deploys brechen stattdessen bei fehlenden DB-Secrets oder fehlgeschlagener Migration ab.

Das Deploy-Paket wird im geschützten Deploy-Job aus den DB-Secrets um `hogcare-config.php` ergänzt und danach gegen eine Allowlist geprüft: `index.html`, `hogcare-config.php`, JavaScript-/CSS-Dateien direkt unter `assets/` sowie API-Dateien; auch Verzeichnisse werden geprüft, nur `assets/` und `api/` sind erlaubt. In Preview liegt die erzeugte Datei damit im jeweiligen `pr-<nr>`-Ordner, in Produktion direkt im Document Root. Die normale PR-CI erhält keine DB-Secrets, und die Config wird weder manuell auf dem Server abgelegt noch ins Repository aufgenommen. Zusätzlich prüft der Prod-Job die vorhandenen Dateien im Document Root gegen die Remote-Allowlist und bricht bei alten/unerwarteten öffentlichen Dateien ab. `api/statistics-settings.php` und `api/statistics-settings-lib.php` werden als Legacy-Shim weiter ausgeliefert (immer HTTP 410, kein Bootstrap, keine Authentifizierung, kein DB-Zugriff, kein Schreibpfad), damit der Deploy ohne `--delete` die alte schreibende Implementierung auf Prod überschreibt statt sie aufrufbar zu lassen; die Deploy-Verifikation verlangt für den Legacy-Endpunkt HTTP 410 und bricht sonst ab. Erst nach einem gesonderten, geprüften Remote-Cleanup dürfen Shim und Allowlist-Einträge in `scripts/check-deploy-artifact.sh`/`scripts/check-remote-files.sh` gemeinsam entfernt werden. Vor dem Aktivieren muss outbreaker vorhandene Altdateien, z. B. weitere PHP-/SQL-Dateien oder Uploads, außerhalb des Document Roots sichern/entfernen; der Workflow löscht solche Dateien nicht automatisch. Der Prod-Deploy verwendet FTPS `mirror -R` **ohne `--delete`**, damit Dateien auf dem Server nicht pauschal entfernt werden. Vorschau verwendet weiter `--delete`, aber ausschließlich im einzelnen `pr-<nr>`-Unterverzeichnis und erst nach vollständiger Datei- und Verzeichnis-Allowlist.

Vor der Migration und unmittelbar vor dem Upload prüft der Main-Job per GitHub API, dass sein Commit noch der aktuelle `main`-Head ist. Ältere queued Runs werden so übersprungen; die nicht-abbrechende Concurrency-Gruppe bleibt erhalten.

Migrationen müssen versioniert, in Reihenfolge vor dem Codewechsel ausgeführt sowie idempotent und rückwärtskompatibel sein. Schemaänderungen erfolgen expand/contract; destruktive Änderungen benötigen einen gesonderten, überprüften Rückweg. SQL-Artefakte dürfen nur über den geschützten Migrationsschritt übertragen/ausgeführt werden und niemals unter einer öffentlichen URL liegen. Fehlende Secrets oder Migrationsfehler brechen den Deploy fail-closed ab, statt neuen Code ohne passende DB auszurollen.

## Rollback und Testsystem

Es gibt keinen automatischen Produktions-Code- oder Datenbank-Rollback. Die folgende Anleitung beschreibt einen Code-Rollback; sie führt keine Aktion auf PROD aus:

1. Fehler anhand des Main-Deploy-Laufs erkennen: fehlgeschlagene Migration, FTPS-Upload oder Admin-Bootstrap sowie fehlgeschlagene HTTP-, Health- oder anonyme Auth-Prüfung. Den Lauf und den betroffenen Commit-SHA notieren. Ein Deploy-Fehler beweist nicht, dass der vorherige Produktionsstand unverändert blieb: insbesondere können Migrationen bereits ausgeführt worden sein.
2. Den Laufstatus prüfen und keinen weiteren Rollback-Versuch durch manuelle Serveränderungen starten. Läuft ein Deploy noch, zuerst dessen konkrete Phase beurteilen und ihn nicht blind abbrechen, weil eine Migration teilweise angewendet worden sein kann. Um weitere Deploys zu sperren, kann outbreaker `HOGCARE_DEPLOY_ENABLED` im Environment `prod` deaktivieren; das stoppt keinen bereits laufenden Job.
3. Den fehlerhaften Commit und seine Abhängigkeiten auf `main` prüfen. Einen Code-Rollback ausschließlich als geprüften Revert-PR gegen den aktuellen `main` vorbereiten (bei einem Merge-Commit die korrekte Mainline wählen, z. B. `git revert -m 1 <merge-commit>` oder den Revert über die GitHub-UI erstellen). PR-Review und Merge bleiben outbreaker vorbehalten. Kein Force-Push oder Reset von `main`, kein manueller Code-Upload und kein manuelles Löschen auf dem Server. Wurde `HOGCARE_DEPLOY_ENABLED` in Schritt 2 deaktiviert, aktiviert outbreaker es vor dem Merge des Revert-PR wieder; sonst bleibt der Main-Deploy übersprungen. Der Revert-Commit wird nach erfolgreicher CI durch den normalen Main-Deploy ausgerollt; der Main-Guard überspringt einen inzwischen überholten Lauf.
4. Auf den erfolgreichen Deploy des Revert-Commits warten und anschließend den ausgelieferten Stand, `/api/health.php` (`status: ok`) und die anonyme Auth-Antwort von `/api/me.php` (HTTP 401) prüfen. Ein Login-Check erfolgt nur mit einem dafür autorisierten Konto. Bleibt ein Fehler oder ist ein Schemawechsel beteiligt, nicht wiederholt Code hin- und herrollen, sondern zunächst die Datenbankkompatibilität und den Zustand mit outbreaker klären.

Es gibt keine automatische Rücknahme eines Schemawechsels. Migrationen werden vor dem Code-Upload angewendet; MySQL-DDL kann bei einem Fehler teilweise wirksam sein. Migrationen müssen daher idempotent und rückwärtskompatibel sein und Schemaänderungen expand/contract erfolgen. Diese Regel macht eine bereits vorhandene Vorwärtsmigration aber nicht automatisch ungefährlich: Auch sie kann destruktiv sein und Daten bereits beim Ausführen unwiederbringlich löschen. Beispielsweise entfernt `database/migrations/005_team_members_tenant_fk.sql` ungültige `team_members`-Zeilen, bevor die zusammengesetzten Fremdschlüssel angelegt werden. Jede Migration ist deshalb vor Merge und PROD-Deploy gesondert auf Lösch- und Datenverlustpfade zu prüfen; bei einem destruktiven Pfad entscheidet outbreaker vorher über Snapshot/Sicherung und Wiederherstellbarkeit. Ein späterer Code-Revert stellt bereits gelöschte Zeilen nicht wieder her. Nach einem Code-Revert bleiben `schema_migrations` und bereits angewendete Änderungen bestehen. Einen kompatiblen Code-Rollback und eine vorwärtsgerichtete Reparatur bevorzugen; keine destruktive Down-Migration erfinden oder ausführen. Ein Snapshot-Restore erfolgt ausschließlich kontrolliert durch outbreaker nach Prüfung des Snapshots und der Auswirkungen. Das Wiederherstellen kann alle Änderungen seit dem Snapshot verlieren, einschließlich zwischenzeitlicher PROD-Daten.

### Sichere, nicht-produktive Probe

Die automatisierte Probe verwendet Test-Fixtures und Mock-Aufrufe, kein PROD-Environment, keine FTP-/Datenbank-Secrets und keinen Serverzugriff:

1. `npm test` prüft die Paket-Allowlist und Storage-Ausschlüsse, den Prod-Workflow (nur `main`, Deploy-Toggle, aktueller-Main-Guard, Migration vor Upload, FTPS-Upload ohne `--delete`), den Migrations-Artefakt-Guard, die HTTP-/Health-/Auth-Verifikation und einen simulierten Revert in einem temporären Git-Repository ohne Remote.
2. `npm run build` prüft den Frontend-Build. Der CI-Job `validate` führt die nummerierten Migrationen zweimal gegen seine isolierte MySQL-Testdatenbank aus und prüft Health und anonyme Auth lokal; so werden Reihenfolge und Idempotenz auch mit der echten Migrationslaufzeit geprobt.
3. Die Simulation beweist nur, dass ein isolierter Revert-Commit den Fixture-Code wiederherstellt und dass die genannten Workflow-Verträge im Repository erhalten sind. Sie ist weder ein echter PR-/Review-/Merge-Ablauf noch ein PROD-Deploy, Snapshot-Restore oder Produktions-Rollback. Der Prod-Upload nutzt `mirror -R` ohne `--delete`; die automatisierte Fixture-Prüfung führt keinen Storage-Löschvorgang aus.

Weiterhin outbreaker vorbehalten bleiben die echte PROD-Rollback-Probe, jeder PROD-Snapshot/Restore sowie Änderungen an Environment-Variablen/-Secrets und Branch-Protection. Der Revert-PR, seine Freigabe und sein Merge erfolgen ebenfalls durch die dafür zuständigen Owner. Bis diese reale PROD-Probe erfolgt ist, bleibt Issue #11 offen.

Alle DEV-Preview-Migrationen und -Deploys verwenden eine gemeinsame Concurrency-Gruppe, sodass sie nicht parallel auf die geteilte DEV-Datenbank schreiben; der Preview-Cleanup teilt dieselbe Gruppe, um Dateisystem-Rennen mit einem Deploy zu verhindern. Der Cleanup entfernt nur dessen `pr-<nr>`-Dateien. Die gemeinsame Test-DB und das gemeinsame Test-Storage werden nicht automatisch zurückgedreht; Preview-Migrationen aus CI-Artefakten ändern daher die gemeinsame Test-DB. Testmigrationen müssen idempotent und rückwärtskompatibel sein. Demo-Daten können nur über einen separat autorisierten, geprüften Snapshot/Reset wiederhergestellt werden; ein automatischer Reset ist nicht vorhanden und fremde Testdaten dürfen nicht gelöscht werden.

Änderungen unter `.github/workflows/` haben outbreaker als CODEOWNER. Die Branch-Protection auf `main` muss deshalb für diese Pfade die vorgeschriebene Codeowner-Freigabe erzwingen; dadurch können Copilot/outbreaker Workflow-Änderungen einbringen, während andere Schreib-Collaborators wie robodev2026 sie nicht alleine übernehmen können.

Da der Preview-Deploy über ein lokales reusable Workflow vom PR-CI-Workflow aufgerufen wird, verwenden auch seine Workflow-Änderungen in diesem PR bereits die PR-Version. Die echte Verifikation läuft über Issue #67 mit einem kleinen Folge-PR (Demo e.V.): Preview-Deploy-Check, Inhalts- und Health-Check sowie Desktop- und Mobilansicht prüfen; nach Merge oder Schließen des PR den Cleanup der `pr-<nr>`-Preview verifizieren. Issue #11 bleibt offen, bis ein echter Produktions-Rollback bzw. dessen Probe umgesetzt ist.

## Runtime-Konfiguration und erster Admin (Auth)

Die PHP-API liest DB-Zugangsdaten aus der Umgebung oder aus
`hogcare-config.php` direkt im App-Verzeichnis (Preview: im jeweiligen
`pr-<nr>/`-Ordner; Prod: im Document Root). Die Deploy-Pipeline erzeugt
diese Datei für beide Umgebungen aus den jeweiligen `DB_HOST`,
`DB_DATABASE`, `DB_USER`, `DB_PASSWORD`-Secrets. Sie gibt ein Array mit
diesen Werten zurück und liegt nie im Repo; eine vorhandene Config im
übergeordneten Verzeichnis bleibt als Kompatibilitäts-Fallback möglich.
Ohne sie meldet die Auth-API „Datenbank ist nicht konfiguriert“,
Health bleibt ok.

Ersten Admin nur per CLI anlegen, kein Web-Setup und kein Demo-Passwort:

```bash
DB_HOST=... DB_DATABASE=... DB_USER=... DB_PASSWORD=... \
HOGCARE_BOOTSTRAP_ADMIN_EMAIL=... HOGCARE_BOOTSTRAP_ADMIN_PASSWORD=... \
php database/bootstrap-admin.php
```

Das Skript ist idempotent und nicht-destruktiv: Existiert bereits ein
aktiver Admin für den Verein, ändert es nichts. Eine bereits existierende
E-Mail lehnt es ab (kein Passwort-Reset, keine Reaktivierung, keine
Promotion) – Bootstrap nur mit ungenutzter E-Mail. Passwort mindestens
12 Zeichen. Google-Login, Einladungen, Passwort-Reset und 2FA folgen
in eigenen PRs zu Issue #14.
