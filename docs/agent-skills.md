# Gepinnte Agent-Skills

Quelle: privates Repo `outbreaker/agent-skills`, Zugriff bei outbreaker anfragen. Skills sind Anweisungen, keine Berechtigungen.

| Skill | Version | Einsatz |
|---|---:|---|
| project-planning | 0.2.0 | Epics, Abhängigkeiten, Reihenfolge |
| requirements-engineering | 0.2.0 | Fragenliste in Issues übersetzen |
| software-architecture | 0.2.0 | ADR und Datenmodell |
| api-design | 0.2.0 | REST-Endpunkte und Fehlerformate |
| frontend-development | 0.2.0 | React/TypeScript UI |
| backend-development | 0.2.0 | PHP-API und Rechte |
| database-design | 0.2.0 | MySQL, Migrationen, Transaktionen |
| security-review | 0.2.0 | Rechte, Datenschutz, Anhänge |
| test-development | 0.2.0 | Regressionen und Rechte-Tests |
| ui-ux-design | 0.2.0 | Handy/Tablet/PC, Barrierefreiheit |
| devops-platform | 0.2.0 | CI, Preview, Deploy, Cleanup |
| technical-documentation | 0.2.0 | Docs, Funktionen, Entscheidungen |
| code-review | 0.2.0 | Pre-PR-Review |
| implementation-step | 0.2.0 | kleine Umsetzungsschritte |
| multi-agent-collaboration | 0.1.0 | Orchestrierung und unabhängige Reviews |
| verify-pr-fix-on-preview | 0.1.0 | Desktop-/Mobiltest der Vorschau |

Rollen: Orchestrator besitzt Aufgabe und finale Antwort. Gemini prüft Architektur/UX, Groq ist schneller Challenger, NVIDIA/OpenRouter liefern unabhängige Gegenprüfung, Cloudflare ist Reserve, coder-local arbeitet asynchron an begrenzten Coding-Schritten. Größere Anpassungen immer mit anderen Agents; UI-Einzeiler darf ein Agent allein machen.
