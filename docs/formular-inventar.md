# Formular-Inventar (Issue #176)

Gemeinsames Muster: PC/Tablet fokussiertes Overlay, Smartphone eigene
Formularseite (`src/FormSheet.tsx`). Ausgangskontext bleibt gemountet
(Filter/Suche/Scroll erhalten), Fehler erscheinen im Formular,
ungespeicherte Eingaben werden nicht still verworfen (Rückfrage bei
Schließen/Escape/Browser-Zurück). Labor sieht nie Finder-/Kontakt-PII;
Rechte bleiben serverseitig.

## Scheibe 1: umgestellt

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

## Scheibe 2: umgestellt

| Erfassungsstelle | Ist vorher | Soll/Ist jetzt |
| --- | --- | --- |
| Teams: anlegen, umbenennen, Person hinzufügen | Inline-Formulare in der Liste, Umbenennen per `window.prompt` | Button öffnet Overlay/Formularseite, Fehler im Formular, Dirty-Rückfrage, Rückkehr in dieselbe Teamliste mit Suche |
| Plätze: anlegen, bearbeiten | Natives Dialog-Element ohne Dirty-Rückfrage und ohne Button-Darstellung | Gemeinsames FormSheet (Overlay/Formularseite), Dirty-Rückfrage, Button-Darstellung inkl. Speichern/Abbrechen, Rückkehr in dieselbe Liste mit Filter/Suche |

Teamrolle ändern und Mitglied entfernen bleiben Schnellaktionen in der
Mitgliederzeile (keine Formular-Erfassung); Such-/Filterfelder bleiben
in der Liste.

## Folgescheiben (noch inline, Reihenfolge Vorschlag)

| Scheibe | Stellen | Ist |
| --- | --- | --- |
| 2 | Medikation anordnen/ändern/absetzen/Freigabe/Gabe; Fütterungsplan; Auffälligkeit melden/entscheiden | Inline in der Akte |
| 3 | Zuweisung/Übergabe, Stammdaten ändern, Fallabschluss, Rollback, Boxenetikett; Tagesliste-Schnellaktionen mit Eingabe | Inline/dauerhaft in der Akte |
| 4 | Labor Probe anlegen/Annahme/Befund/Storno/Etikett | Inline in Laboransicht |
| 5 | Einladungen, Mitglieder/Rollen, Stationen, Branding, Diagnosekatalog, Retention, Export-Auswahl, Statistik-Sichtbarkeit | Inline in Verwaltung/Listen |

Filter- und Suchformulare (Fallliste, Audit, Export-Filter, Statistik)
sind keine Erfassung und bleiben in der Liste. Login/Einladung/
Passwort-Reset sind eigene Seiten und bleiben unverändert.
