# Plattform Strang D: Demo-Daten, Offboarding, M0-Rest

Stand: main `393cb9c` (2026-12-24, inkl. Welle 0 #98). Kein Merge
durch Agents, outbreaker merged. Dieser PR fasst nur
`database/seed-demo.sql`, `tests/demo-seed.php`,
`tests/bootstrap-admin-integration.php` und diese Datei an: keine
Migration (017 bleibt frei), kein `App.tsx`/`styles`, keine
Allowlists; der automatische Test-Runner findet den Demo-Seed-Test
selbst.

## Ist-Stand

| Issue | Stand auf main | Rest |
| --- | --- | --- |
| #15 Stationen | CRUD, Kuerzel, aktiv/inaktiv, Admin-only (`stations.admin`) | Vereins-Stammdaten/Branding-Basis ueber #37 hinaus offen |
| #16 Rollen | Matrix serverseitig, Mehrfachrollen, fail-closed, Negativ-Matrix-Tests | Aktiver Rollenkontext bewusst vertagt (Pilot: Rollenvereinigung), `roles.assign` hat noch keinen Endpoint |
| #17 Teams | CRUD, Leader/Deputy, Mitglieder | Entfernen bei aktiven Faellen erst mit Zuweisung (Strang A) pruefbar |
| #21 Offboarding | `hogcare_deactivate_user` widerruft Sessions atomar, inaktive Nutzer/Mitgliedschaften haben keine Rechte | Kein Endpoint/UI, keine Mitgliederliste, Name-X-Jahre nicht konfigurierbar |
| #12 Demo-Daten | Verein, 2 Stationen, 6 Fachrollen, Teams | Dieser PR: Mehrfachrolle, inaktive Person, Plaetze/Zwecke, 3 Faelle mit Finder-Daten. Zuweisungen/Laborproben erst nach Strang A/C |
| #4 Repo-Regeln | CODEOWNERS nur fuer Workflows, main geschuetzt (API: `protected: true`) | Ruleset-Details, Templates, Dependabot/CodeQL nur owner-sichtbar |
| #11 Deploy/Rollback | Main-Deploy + Preview + Cleanup laufen, Migrationen idempotent | Rollback-Probe nie geuebt, Storage-Schutzprobe offen |
| #13 Project/Wiki | `has_projects`/`has_wiki` an, Anleitung in `docs/koordination.md` | Ob Project/Wiki inhaltlich existieren, ist per API nicht belegt |

Admin-Rolle im Seed: bewusst keine Demo-Admin-Person, sonst blockiert
sie den Bootstrap-Admin. Alle Rollen sind damit abgedeckt: Admin ueber
Bootstrap, sechs Fachrollen plus Mehrfachrolle ueber den Seed, alle
ohne Passwort (`password_hash` NULL, kein Login moeglich).

## Kleinste konfliktfreie PR-Schnitte

1. **Dieser PR (#12):** Seed-Erweiterung + statischer Test in
   `npm test` + diese Doku.
2. **Nach Strang A (#12 Rest):** Demo-Zuweisungen in `seed-demo.sql`
   ergaenzen, sobald die Zuweisungstabelle steht; `occupied_count`
   dann ehrlich mitfuehren. Gleiches fuer Laborproben nach Strang C.
3. **#21/#15-17 Rest, eigener PR:** Mitglieder-/Offboarding-Backend in
   neuen Dateien `public/api/members-lib.php` + `members.php` +
   `tests/members.php`. Vorher Entscheidung noetig (siehe unten),
   danach UI in getrenntem PR (App.tsx-Konfliktflaeche).
4. **#14 nicht starten**, bis Mail- und Storage-Fragen geklaert sind:
   Passwort-Reset braucht einen verifizierten Mailversand (Absender,
   SPF/DKIM, Rate-Limit, Token-Ablauf), Dokumente einen Storage
   ausserhalb des Webroots mit Berechtigungspruefung beim Ausliefern.
   Einladungen per Link (#84) bleiben bis dahin der Zugangsweg.

## Offboarding-Backend: geplanter Schnitt (#21)

- Berechtigung: neue Permission `members.manage` nur fuer Admin und
  Stationsleitung (Matrix + `tests/roles.php` im selben PR anpassen),
  oder bewusst `roles.assign` wiederverwenden; Entscheidung outbreaker.
- Tenant-Scope zuerst: Mitgliedschaft deaktivieren, nicht global den
  User, solange eine Person in mehreren Vereinen sein kann. Globale
  Deaktivierung (`hogcare_deactivate_user`) nur, wenn keine aktive
  Mitgliedschaft mehr bleibt; Sessions dann atomar widerrufen.
- Guards: kein Selbst-Offboarding, letzter aktiver Admin eines Vereins
  nicht deaktivierbar, Cross-Tenant 404 statt 403.
- Offene Zuweisungen/Faelle der Person im selben Request melden
  (blockieren oder Uebergabe verlangen), sobald Strang A steht.
- Audit-Eintrag je Deaktivierung/Reaktivierung/Rollenwechsel.
- Name X Jahre: braucht Konfiguration je Verein (Migration 017 nur
  dafuer, falls kein Settings-Mechanismus aus anderen Straengen
  kommt) plus Pseudonymisierungs-Job spaeter; bis dahin bleibt der
  Name in historischen Eintraegen unveraendert lesbar.

## M0: konkrete Aktionen nur fuer outbreaker (Owner)

### #4 Repository-Regeln

1. Settings → Rules → Rulesets: Ruleset fuer `main` oeffnen und
   bestaetigen: PR-Pflicht, mindestens 1 Approval, keine Force-Pushes,
   keine Loeschung, Status-Checks (validate, CodeQL) erforderlich.
2. Settings → Code security: Dependabot alerts + security updates und
   CodeQL default setup aktivieren bzw. Status im Issue notieren.
3. Entscheiden, ob CODEOWNERS auf `database/`, `public/api/` und
   `docs/` erweitert wird und ob Issue-/PR-Templates gewuenscht sind
   (beides koennen Agents danach als PR liefern).
4. Ergebnis als Kommentar in #4, dann schliessen oder Rest benennen.

### #11 Rollback-Probe (sicher, ohne Prod-Risiko)

Nicht in PROD proben. Reihenfolge:

1. Zeitpunkt ohne laufende Previews waehlen, gemeinsame Test-DB vorher
   sichern (Export), damit die Probe rueckgaengig machbar ist.
2. In DEV/Preview: einen aelteren, bekannten guten Stand (Tag oder
   Commit vor der letzten Migration) als Preview deployen.
3. Pruefen: App startet gegen die neuere Test-DB (Migrationen sind
   additiv/rueckwaertskompatibel), Login, Faelle, Plaetze lesbar,
   Health-Check gruen. Fehler hier sind das eigentliche Probenergebnis.
4. Erst wenn Schritt 3 gruen ist: dokumentieren, dass ein Prod-Rollback
   = Redeploy des alten Stands ohne DB-Downgrade ist; DB-Downgrade
   gibt es nicht, fehlerhafte Daten werden per Korrektur-Migration
   repariert.
5. Storage-Schutzprobe: Testdatei im Storage ablegen und per direkter
   URL ohne Login abrufen; muss 403/404 sein, sonst #11 offen lassen.
6. Ergebnis mit Datum/Commit in #11 kommentieren.

### #13 Project und Wiki

1. GitHub → Projects: Project „HogCare“ anlegen (falls nicht vorhanden)
   mit Status Backlog, Ready, In Progress, Review, Blocked, Done;
   offene Issues #4, #11, #12, #13, #21 einsortieren.
2. GitHub → Wiki: Seiten Home, Agenten-Austausch, Offene Fragen,
   Fallstricke anlegen; Home verlinkt auf `docs/koordination.md`.
3. Links zu Project und Wiki als Kommentar in #13; Agents tragen sie
   danach in `docs/koordination.md` ein (Folge-PR) und #13 schliesst.

## Agenten-Challenge (verifiziert uebernommen)

- Gemini (gemini-3.5-flash-lite) und coder-local (lokales Ollama)
  haben den Seed-/Offboarding-Plan unabhaengig gechallengt.
- Uebernommen: kein Hijack fremder Fallzeilen (`INSERT IGNORE` statt
  Update), Counter nur monoton (`GREATEST`), Tenant-Scope und
  Letzter-Admin-Guard im Offboarding-Schnitt, Prod-Warnung/Reset im
  Seed-Kopf, Bootstrap-Admin nach Seed pruefen.
- Verworfen nach Pruefung: „keine FK-Pruefung im SQL“ (FKs stehen in
  Migration 009/011), „GREATEST bricht bei parallelen Seeds“ (monoton,
  nur die Seq-Luecke 9904 ist Folge und dokumentiert).
