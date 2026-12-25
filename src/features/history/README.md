# Feature: Verlauf und Tagespflege (Arbeitsstrom B)

Verlaufseinträge und Tagespflege eines Falls. API in PR #95:
`public/api/case-history.php` mit `case-history-lib.php` (in den
Deploy-Allowlists vorregistriert, Migration `015`).
Vertrag: `docs/verlauf-vertrag.md`; Arbeitsdefaults:
`docs/architektur-und-betrieb.md`, Abschnitt „Welle 0“.
Das Backend nutzt seit dem A-Merge (#97) das echte Zugriffsprädikat
`hogcare_case_access()`. Die UI wird in der Fallakte über `App.tsx`
eingehängt. Schnellaktionen:
Gewicht, Fütterung, Beobachtung, Urin/Kot; Korrektur/Ungültig nur
als neuer Eintrag mit Grund, korrigierte Einträge sichtbar markiert,
nie editierbar. CSS: `history.css` neben der Einstiegskomponente,
Klassen mit Präfix `history-`.
