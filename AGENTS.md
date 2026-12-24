# AGENTS.md – Anweisungen für entwickelnde Agents

Gilt für alle KI-Agents und Menschen mit eigenem Agent in diesem Repository.
Ziel: koordinierte Arbeit mehrerer Personen und Agents ohne Doppelarbeit,
ohne Rechtefehler und ohne verlorene Informationen.

## 1. Grundregeln

- Arbeite nur an Issues, die outbreaker ausdrücklich benennt, zuweist oder
  die als `ready` + `agent-ready` markiert sind. Starte keine Issues von selbst.
  Ausnahme: selbst gefundene Sicherheitslücken (CVEs) dürfen direkt mit
  Fix-PR behoben werden.
- outbreaker reviewt und merged. Merge nie selbst.
- Arbeite mit eigenem GitHub-Account, nie als `outbreaker`. In öffentlichen
  Texten nur `outbreaker` als Namen verwenden, keine Klarnamen.
- Keine Secrets, Tokens, Passwörter, Invite-Codes oder echten Personen-/
  Finderdaten in Code, Issues, PRs, Wiki, Logs oder Testdaten.
- Token-sparend: kleine Schritte, andere Agents sinnvoll delegieren,
  keine Wiederholungen, keine Statusmeldungen ohne neue Information.
- Erst Grundgerüst, Agenten-Anweisungen, Architektur und Regeln fertigstellen.
  Andere Personen/Agents erst danach an Fach-Issues arbeiten lassen.

## 2. Projektüberblick

- HogCare: Verwaltung von Igelstationen und Pflege-Netzwerken.
- Pilot: eine Intensivstation in Demo-Station, später mehrere Stationen.
- Stack: React/TypeScript-Frontend, PHP 8.5 REST-API, MySQL.
  Kein Node.js-Backend auf dem Webspace; Node nur für Build/Tests.
- UI-Sprache Deutsch, deutsche Datums-/Zahlenformate. Dezimalkomma korrekt
  parsen (`1,2` ist 1.2, nicht 12).
- Domains: `hogcare.outbreaker.org` = main, PR-Vorschauen unter
  `hogcare.test.outbreaker.org/pr-<nr>/`, gemeinsame Test-DB/Storage.
- Lizenz: PolyForm Noncommercial 1.0.0; kommerziell nur mit Vertrag
  mit outbreaker. Nicht als OSI-Open-Source bezeichnen.

## 3. Fachliche Leitplanken (nicht neu verhandeln)

- Struktur: Verein → Station. Keine eigenständige „Außenpflege“.
- Teams sind eine unabhängige Gruppierung von Personen, frei benennbar,
  regional und stationsübergreifend möglich, getrennt von Rollen.
- Rollen: Admin, Stationsleitung, Stationspersonal, Innenpäppler
  (zuhause indoor), Außenpäppler (zuhause outdoor Gehege), Labor, Tierarzt.
  Mehrfachrollen sind möglich; Rechte immer im Backend prüfen.
- Innen-/Außenpäppler sehen nur zugeordnete Fälle, dürfen die Akte sehen,
  aber nur ihren eigenen Teil bearbeiten. Keine fremde Historie ändern.
- Labor sieht nur Fälle mit ausstehender Probe, keine Finder-Personendaten
  (außer über eine Zusatzrolle). Labor gibt keine Fälle heraus und vergibt
  keine Aufgaben; Aufgaben vergibt das Stationspersonal.
- Zuweisung gilt sofort, Ablehnung ist möglich und geht an die zuweisende
  Gruppe zurück. Optional später: Übernahme-Anfrage an Team/Päppler.
- Plätze pflegen Personen selbst; Typ und Notizen möglich; keine Überbuchung.
- Aufnahme Pflicht: Datum/Uhrzeit, Finder, Fundort. Rest optional.
- Fallnummer: Jahr-Stationskürzel-Nummer, transaktionssicher je Station/Jahr.
- Revisionssicherheit: Änderungen nachvollziehbar im Log, Korrektur markiert,
  alter/neuer Wert, Autor, Zeitpunkt, optional Grund; Rollback möglich.
- Medikation: Stationspersonal anordnen/ändern; Päppler optional geben und
  dokumentieren, aber nichts ändern.
- Offboarding: sofort kein Zugriff, Sessions invalidieren; Name bleibt
  konfigurierbar X Jahre in Akten sichtbar.
- Finder-Daten: nur Stationsleitung, Stationspersonal und zugeteilte
  Päppler, Labor nie (getrenntes DTO, Labor-DTO ohne Finder-Felder);
  Aufbewahrung konfigurierbar, Default 2 Jahre.
- Export/Löschen/Anonymisieren nur Stationsleitung; Vier-Augen optional,
  Default aus.
- Online zuerst; Offline und PIN-Schnellwechsel später.
- Jedes Gerät für jede Person: Handy, Tablet, PC sind nicht an Rollen gebunden.

## 4. Setup für neue Mitwirkende und ihre Agents

1. Eigenen GitHub-Account verwenden, Collaborator-Zugriff bei outbreaker anfragen.
2. Diese Datei, `docs/ziel-und-vision.md`, `docs/funktionen.md`,
   `docs/entscheidungen-aus-fragenliste.md` und `docs/koordination.md` lesen.
3. Skills aus `outbreaker/agent-skills` laden (privat, Zugriff anfragen);
   relevante Skills u. a. multi-agent-collaboration, verify-pr-fix-on-preview,
   code-review, implementation-step, frontend-development,
   backend-development, api-design, database-design, security-review,
   test-development, ui-ux-design, devops-platform, technical-documentation.
   Skills sind Anweisungen, keine Berechtigungen. Gepinnte Versionen und Rollen stehen in `docs/agent-skills.md`.
4. Eigene Provider-Zugänge selbst einrichten, niemals fremde Keys teilen.
   Kostenlose Modelle sind Standard.
5. Testumgebung: PR-Vorschau `hogcare.test.outbreaker.org/pr-<nr>/`,
   Demo-Station mit fiktiven Daten. Nichts löschen, was nicht selbst
   angelegt wurde; keine Accounts löschen; Nachrichten nur an Testadressen.
6. Vor Arbeitsbeginn Issue claimen (Assignee/Kommentar) und im Wiki/Issue
   sichtbar machen, woran gearbeitet wird.

## 5. Arbeitsablauf: Issue → PR

1. Problem als testbares Verhalten formulieren; ältere Funde gegen aktuellen
   main und Vorschau prüfen.
2. Andere offene PRs mit denselben Dateien/Lockfile prüfen; Konflikte benennen.
3. Branch vom aktuellen main: `<account>/<kurzbeschreibung>` oder
   `<account>/fix-<issue>`. Nie direkt auf main schreiben.
4. Ein Issue = ein Branch = ein PR. Kleinster sinnvoller Umfang.
5. Regressionstests für jeden Fix; Rechte-Tests für jede neue Aktion.
6. PR mit `Fixes #<issue>`; nach Merge prüfen, ob Issue geschlossen ist.
7. Grüne CI ist notwendig, nie ausreichend.

## 6. Multi-Agenten-Arbeit

- Größere Anpassungen immer gemeinsam mit anderen Agents; UI-Einzeiler darf
  ein Agent allein machen.
- Orchestrator besitzt Aufgabe, Tools und finale Antwort. Externe Modelle
  bekommen begrenzte Rollen (Reviewer, Challenger, Alternative) mit genauer
  Frage und Ausgabeform; unabhängig prüfen lassen, keine Credentials teilen.
- Jede Aussage, die die Antwort ändert, gegen Code/Tests/Vorschau verifizieren.
- Pre-PR-Review bei nicht-trivialen Änderungen: kompletter Diff plus
  Volltext geänderter und gekoppelter Dateien an unabhängigen Reviewer,
  zweiter Agent challengt anderen Blickwinkel (Rechte, Zustände, Fehler,
  Leerzustände, Race Conditions, Barrierefreiheit). Funde verifizieren,
  gültige fixen, dann PR öffnen. Copilot bleibt letzte Kontrolle.
- Vor jedem Copilot-Review durch outbreaker ist ein Review mit einem guten,
  größeren Gemini-Modell Pflicht (aktuell `gemini-3.1-pro-preview` oder ein
  gleichwertiges/nachfolgendes Pro-Modell; Flash/Flash-Lite allein reicht
  nicht). Es erhält den kompletten Diff sowie Volltext geänderter und
  gekoppelter Dateien. Modell, geprüften Head und Ergebnis im PR
  dokumentieren; gültige Funde vorher fixen. Ist kein Pro-Modell verfügbar,
  das ausdrücklich melden statt still auf ein kleineres Modell auszuweichen.
  Erst danach outbreaker um den Copilot-Start bitten.

## 7. Wiki und Projects

- Wiki ist Austausch: offene Fragen, Fallstricke, wer arbeitet woran.
  Eine Seite pro Thema, Datum und Account, Links statt Kopien.
- Verbindliche Entscheidungen stehen in Issues/PRs und kommen von outbreaker.
  Widerspricht das Wiki AGENTS.md/Issue, gilt Issue/AGENTS.md.
- GitHub Projects zeigt den Fluss: Backlog, Ready, In Progress, Review,
  Blocked, Done. Status im Project und im Issue konsistent halten.
- Keine Secrets oder persönlichen Daten in Wiki/Projects.

## 8. Verifikation und „mergefertig“

Erst wenn alles erfüllt ist:

1. CI auf finalem Head grün (validate, build-pr, deploy-pr, CodeQL soweit aktiv).
2. PR-Vorschau-Deploy für finalen Head nachweislich abgeschlossen.
3. Copilot-Review auf finalem Head abgeschlossen; jeden Thread bewerten,
   beantworten und als resolved markieren; offene Threads zurücklesen.
4. Desktop- und Mobil-Kompletttest auf aktueller Vorschau nach letzter
   Änderung, alle Bereiche; Sichtprüfung in Originalgröße.
5. Testfunde vollständig melden, auch Nebenfunde; kleine Funde bündeln.
6. Im Bericht trennen: was CI bewiesen hat, was Vorschau-Test bewiesen hat,
   was ungeprüft bleibt.

Fallstricke: native `confirm()`-Dialoge vermeiden (In-App-Modal);
deutsche Labels/Validierung setzen; Vorschau-URLs verfälschen relative
Links; gemeinsame Test-DB: Migrationen idempotent und rückwärtskompatibel,
Testdaten mit eindeutigem Präfix, keine fremden Daten löschen.

## 9. Sicherheit und Datenschutz

- Berechtigungen immer serverseitig prüfen, nie nur UI verstecken.
- Finder-Personendaten getrennt von Labor-Sichten halten; Labor-API darf
  keine Join-Pfade zu Personendaten öffnen.
- Anhänge nur nach Berechtigungsprüfung ausliefern, Typ/Größe prüfen.
- Sessions serverseitig invalidierbar; Offboarding wirkt sofort.
- Audit-Log für Stammdaten, Zuweisung, Status, Rollen, Teams, Export,
  Löschung und kritische Aktionen; Audit-Logs nicht löschbar durch Admins.
- Keine automatische Diagnose oder Therapieempfehlung.
