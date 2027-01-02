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

## Scheibe 3: umgestellt

| Erfassungsstelle | Ist vorher | Soll/Ist jetzt |
| --- | --- | --- |
| Medikation anordnen/ändern/absetzen/Freigabe/Gabe (inkl. Korrektur/Storno) | FormSheet seit #185, Aktionen ohne Button-Darstellung | Gemeinsames FormSheet, Button-Darstellung (Symbol/Symbol+Text/Text), Abbrechen leicht rot, Aktionen rechtsbündig, Fehler/Warnungen im Formular, Dirty-Rückfrage |
| Fütterungsplan anlegen/korrigieren/ungültig markieren | FormSheet seit #185, bei 409 wurde das Formular geschlossen und der Entwurf verworfen | FormSheet mit Button-Darstellung, Abbrechen leicht rot, rechtsbündig; bei 409 bleibt das Formular mit Entwurf sichtbar offen, Submit gesperrt, Fehler im Formular, Liste dahinter lädt neu |
| Auffälligkeit melden/bearbeiten/entscheiden | FormSheet seit #215, Aktionen ohne Button-Darstellung | FormSheet mit Button-Darstellung, Abbrechen leicht rot, rechtsbündig, Fehler im Formular, Dirty-Rückfrage, veraltete Meldung (Status- oder Versionswechsel) sperrt das Formular statt still zu senden |

## Scheibe 4: umgestellt

| Erfassungsstelle | Ist vorher | Soll/Ist jetzt |
| --- | --- | --- |
| Boxenetikett (Name, Warnung/Hinweise, Größe, Anzahl, Druckvorschau) | FormSheet seit #185, aber ohne Dirty-Rückfrage und ohne Abbrechen in der Aktionsleiste | Gemeinsames FormSheet, Dirty-Rückfrage gegen den Stand beim Öffnen, Aktionsleiste wie Fallaufnahme (rechtsbündig, Abbrechen leicht rot rechts außen, Button-Darstellung), QR-Fehler im Formular, Rückkehr in dieselbe Akte |
| Tagesliste: Wiegen (Gewicht in Gramm) | Inline-Eingabefeld in der Aufgabenkarte | Button „Wiegen“ öffnet FormSheet (Overlay/Formularseite), Fehler im Formular, Dirty-Rückfrage, Rückkehr in dieselbe Tagesliste mit Filter/Tag/Scroll; Idempotenz des Abhakens unverändert |

Abhaken ohne Eingabe bleibt Schnellaktion in der Tagesliste
(Medikation gegeben, Fütterung erledigt, Säubern erledigt) und
öffnet kein FormSheet. Zuweisung, Stammdaten, Fallabschluss und
Rollback hatten die Aktionsleiste wie Fallaufnahme bereits seit
Scheibe 3.

## Scheibe 5: umgestellt

| Erfassungsstelle | Ist vorher | Soll/Ist jetzt |
| --- | --- | --- |
| Labor: Probe anlegen (Fallauswahl, Ziel, Probenart, Entnahme) | Dauerhaft eingebettetes Formular über der Probenliste | Button „Probe anlegen“ öffnet FormSheet, Dirty-Rückfrage, Fehler im Formular, Rückkehr in dieselbe Probenliste mit Auswahl/Scroll |
| Labor: Annahme bestätigen, Stornieren | Direktaktion bzw. Inline-Rückfrage in der Probenkarte | FormSheet mit Probenkontext, Fehler im Formular, Abbrechen leicht rot |
| Labor: Befund eintragen, Probe ablehnen | Inline-Formular in der Probenkarte, Fehler auf der Seite dahinter | FormSheet, Dirty-Rückfrage, Fehler im Formular, Entwurf bleibt bei Fehler offen |
| Labor: Probenetikett (Größe, Anzahl, Druckvorschau) | Druckvorschau als Abschnitt unter der Liste | FormSheet wie Boxenetikett, Dirty-Rückfrage gegen Stand beim Öffnen, QR-Fehler im Formular, eigener Druckmodus nur für die Etiketten |

Alle Labor-Aktionen (Auslöser und Aktionsleisten) folgen der
Button-Darstellung; Rechte bleiben serverseitig, das Labor-DTO
bleibt finderfrei und strukturell freitextfrei.

## Scheibe 6: umgestellt

| Erfassungsstelle | Ist vorher | Soll/Ist jetzt |
| --- | --- | --- |
| Einladungen erstellen | Inline-Formular über der Liste | Button öffnet Overlay/Formularseite, Fehler im Formular, Dirty-Rückfrage, Link-Anzeige nach Erfolg in der Liste |
| Mitglieder/Rollen bearbeiten | FormSheet seit #268 | Unverändert gemeinsames FormSheet, Checkboxen mobil nebeneinander |
| Stationen anlegen/bearbeiten/deaktivieren | Inline-Formulare und Inline-Bestätigung | Buttons öffnen Overlay/Formularseite, Fehler im Formular, Dirty-Rückfrage, Rückkehr in dieselbe Liste |
| Branding, Retention-Frist | Dauerhaft eingebettete Formulare | Leseansicht mit Ist-Stand, Bearbeiten öffnet Overlay/Formularseite, Abbrechen verwirft auf den Stand beim Öffnen |
| Retention-Löschung bestätigen | Natives Dialog-Element | Gemeinsames FormSheet mit Folgenhinweis, Fehler im Formular |
| Diagnosekatalog-Eintrag anlegen | Inline-Formular unter den Listen | Button öffnet Overlay/Formularseite, Fehler im Formular, Dirty-Rückfrage |
| Export-Auswahl inkl. Finder-Bestätigung | Inline-Filterformular und natives Dialog-Element | Button öffnet Overlay/Formularseite, Finder-Bestätigung als Schritt im selben Formular, Erfolg in der Verwaltung gemeldet |

## Folgescheiben

Keine weiteren Erfassungsstellen offen; die Scheiben 1–6 sind
umgestellt.

Die Statistik-Sichtbarkeit ist seit #259 Teil der
Berechtigungsmatrix und kein eigenes Formular mehr.

Filter- und Suchformulare (Fallliste, Audit, Statistik) sind keine
Erfassung und bleiben in der Liste; Audit- und Statistik-Filter
bleiben dort, die Export-Auswahl läuft dagegen im FormSheet
(Scheibe 6). Login/Einladung/
Passwort-Reset sind eigene Seiten und bleiben unverändert.
