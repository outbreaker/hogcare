# Koordination: Menschen, Agents, Issues, Projects, Wiki

## Reihenfolge

1. Zuerst Grundsetup: Dokumentation, AGENTS.md, Architektur/ADR,
   Frontend-/Backend-Grundgerüst, CI/Pipelines, PR-Vorschauen, Demo-Seed.
2. Erst wenn Grundgerüst, Agenten-Anweisungen, Architektur und Regeln
   stehen, arbeiten weitere Personen und Agents an Fach-Issues.
3. Fachfunktionen in Milestones: Kern/Rechte, Fallakte, Labor/Proben,
   Plätze/Zuweisung, Tagesliste/Schicht, Etiketten, Branding,
   Datenschutz/Export/Statistik, Pilot.

## Werkzeuge

- Issues: verbindliche Arbeitseinheiten mit Ziel, Hintergrund mit
  Fragen-Nummern, Umfang/nicht Umfang, Akzeptanzkriterien, Abhängigkeiten,
  Tests und Agenten-Hinweis.
- Epics: Sammel-Issues mit Checkliste der Teil-Issues.
- Milestones: lieferbare Stufen, keine Wunschlisten.
- GitHub Projects: Backlog, Ready, In Progress, Review, Blocked, Done.
- Wiki: Austausch, offene Fragen, Fallstricke, wer arbeitet woran.
  Verbindliche Entscheidungen stehen in Issues/PRs.
- Pull Requests: klein, ein Issue je PR, `Fixes #<issue>`, Preview-Test
  Desktop und mobil, Copilot-Threads resolved, outbreaker merged.

## Regeln gegen Doppelarbeit

- Issue vor Start claimen (Assignee oder Claim-Kommentar).
- Blockierte Issues mit `blocked` und Abhängigkeit kennzeichnen.
- Größere Änderungen erst als Entscheidungs-/ADR-Issue, dann Umsetzung.
- UI-Einzeiler darf ein Agent allein machen; größere Anpassungen immer
  gemeinsam mit anderen Agents und Pre-PR-Review.
- Status sichtbar machen: welcher Agent prüft was, Blocker sofort melden.

## Labels

- Typ: `epic`, `feature`, `bug`, `decision`, `docs`, `security`, `privacy`
- Bereich: `frontend`, `backend`, `database`, `ux`, `tests`, `devops`
- Priorität: `prio:must`, `prio:should`, `prio:later`
- Status: `ready`, `blocked`, `needs-decision`, `agent-ready`, `human-needed`
- Stufe: `setup`, `mvp`, `pilot`, `later`

## Project und Wiki einrichten

Falls Project/Wiki nicht per API angelegt werden können, richtet outbreaker
sie einmalig in GitHub ein: Project „HogCare“ mit Spalten Backlog, Ready,
In Progress, Review, Blocked, Done; Wiki-Seiten Home, Agenten-Austausch,
Offene Fragen, Fallstricke. Danach verlinken Issues und Wiki aufeinander.
