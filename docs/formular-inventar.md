# Formular-Inventar (Issue #176)

Gemeinsames Muster: PC/Tablet fokussiertes Overlay, Smartphone eigene
Formularseite (`src/FormSheet.tsx`). Ausgangskontext bleibt gemountet
(Filter/Suche/Scroll erhalten), Fehler erscheinen im Formular,
ungespeicherte Eingaben werden nicht still verworfen (Rückfrage bei
Schließen/Escape/Browser-Zurück). Labor sieht nie Finder-/Kontakt-PII;
Rechte bleiben serverseitig.

## Scheibe 1 (dieser PR): umgestellt

| Erfassungsstelle | Ist vorher | Soll/Ist jetzt |
| --- | --- | --- |
| Verlauf: Gewicht, Fütterung, Beobachtung, Urin, Kot | Inline-Formular in der Akte | Overlay/Formularseite |
| Verlauf: Korrektur, Ungültig markieren/Wiederherstellen | Inline | Overlay/Formularseite |
| Klinik: Diagnose, Befund, Behandlung, Wundversorgung, Kontrolle („Neuer Eintrag“) | Dauerhaft eingebettetes Formular | Button „Neuer Eintrag“ öffnet Overlay/Formularseite |
| Klinik: Korrektur/Storno | Inline | Overlay/Formularseite |
| Schichten: Anlegen/Bearbeiten im Wochenkalender (#178) | Inline-Formular über Tagesliste | Overlay/Formularseite, Rückkehr in dieselbe Woche |

## Bereits gutes Muster (nicht zurückgebaut)

| Stelle | Muster |
| --- | --- |
| Fallaufnahme | Eigene Formularseite |
| Fallakte | Eigene Seite |
| Kontaktperson, Kontakt/Überbringer (#159) | Overlay |
| Platz anlegen/bearbeiten (#184) | Dialog/Overlay |

## Folgescheiben (noch inline, Reihenfolge Vorschlag)

| Scheibe | Stellen | Ist |
| --- | --- | --- |
| 2 | Medikation anordnen/ändern/absetzen/Freigabe/Gabe; Fütterungsplan; Auffälligkeit melden/entscheiden | Inline in der Akte |
| 3 | Zuweisung/Übergabe, Stammdaten ändern, Fallabschluss, Rollback, Boxenetikett; Tagesliste-Schnellaktionen mit Eingabe | Inline/dauerhaft in der Akte |
| 4 | Labor Probe anlegen/Annahme/Befund/Storno/Etikett | Inline in Laboransicht |
| 5 | Teams, Einladungen, Mitglieder/Rollen, Stationen, Branding, Diagnosekatalog, Retention, Export-Auswahl, Statistik-Sichtbarkeit | Inline in Verwaltung/Listen |

Filter- und Suchformulare (Fallliste, Audit, Export-Filter, Statistik)
sind keine Erfassung und bleiben in der Liste. Login/Einladung/
Passwort-Reset sind eigene Seiten und bleiben unverändert.
