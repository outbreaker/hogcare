# Feature: Verlauf und Tagespflege (Arbeitsstrom B)

Verlaufseinträge und Tagespflege eines Falls. API in PR #95:
`public/api/case-history.php` mit `case-history-lib.php` (in den
Deploy-Allowlists vorregistriert, Migration `015`).
Vertrag: `docs/verlauf-vertrag.md`; Arbeitsdefaults:
`docs/architektur-und-betrieb.md`, Abschnitt „Welle 0“.
Die UI wird hier als eigenes Feature gebaut und erst beim
Zusammenführen der Stränge in `App.tsx`/`styles.css` eingehängt;
bis dahin keine Änderung an geteilten Dateien. Schnellaktionen:
Gewicht, Fütterung, Beobachtung, Urin/Kot; Korrektur/Ungültig nur
als neuer Eintrag mit Grund, korrigierte Einträge sichtbar markiert,
nie editierbar. CSS: `history.css` neben der Einstiegskomponente,
Klassen mit Präfix `history-`.
