# Funktionen

Dieses Dokument beschreibt die Funktionen so, dass der Verein sie
nachlesen und Änderungen gezielt besprechen kann. Grundlage ist die
beantwortete Fragenliste (92 Fragen); die Zuordnung steht in
[Entscheidungen aus der Fragenliste](entscheidungen-aus-fragenliste.md).
Änderungen an Funktionen werden zuerst hier und im zugehörigen Issue
beschrieben, dann umgesetzt.

## Datums-/Zeitformate

- Alle sichtbaren Daten und Uhrzeiten werden zentral deutsch
  formatiert (`de-DE`, Europe/Berlin): TT.MM.JJJJ, HH:MM (24 Stunden),
  deutsche Monats- und Wochentagsnamen, keine US-Reihenfolge.
  Naive API-Wandzeiten bleiben exakt, Zeitpunkte mit Offset werden in
  Berlin dargestellt. PHP läuft Europe/Berlin, MySQL-Session UTC (+00:00, keine
  TZ-Tabellen nötig); TIMESTAMP-Instanten werden mit Z ausgegeben
  und in Berlin angezeigt, DATETIME bleibt Berliner Wandzeit. Native Datums-/Zeitfelder tragen
  `lang="de-DE"` und einen deutschen Format-Hinweis; ihre innere Reihenfolge rendert
  der Browser trotzdem in seiner eigenen UI-Locale, das lässt sich
  per HTML nicht erzwingen. Beispielverein: Demo e.V.

## Verein, Stationen, Teams

- Ein Verein kann mehrere Stationen betreiben; Start mit einer
  Intensivstation in Demo-Station. Jede Station hat eigene Fälle.
  Umgesetzt und verifiziert (#15): Nur der Admin legt Stationen an,
  bearbeitet und (de-)aktiviert sie; Stationsleitung und
  Stationspersonal lesen sie, Päppler, Labor und Tierarzt nicht. Das
  Stationskürzel ist je Verein case-insensitiv eindeutig (Konflikt
  409, ungültiges Kürzel 422), fremde Stationen antworten mit 404,
  und die letzte aktive Station kann nicht deaktiviert werden (409).
  Eine zweite Station vergibt Fallnummern mit ihrem eigenen Kürzel
  und eigenem Zähler, ohne die erste Station zu verändern; eine
  deaktivierte Station ist kein Aufnahmeziel und verbraucht keinen
  Zähler, nach Reaktivierung geht die Nummerierung lückenlos weiter.
- Teams sind frei benennbar (aktuell regional), können stationsübergreifend
  sein und sind unabhängig von Rollen. Admin/Stationsleitung legen Teams
  und Teamleiter fest; jedes Team hat einen Stellvertreter.
- Teamleiter laden Mitglieder ein, entfernen sie und legen ihre Rolle fest
  (Innenpäppler, Außenpäppler usw.). Registrierte Personen können direkt
  aufgenommen werden, sonst per Einladung zur Plattform und ins Team.
- Entfernen eines Teammitglieds und Deaktivieren eines Teams sind
  blockiert (409 mit Grund und Anzahl, keine Teiländerung), solange
  betroffene Mitglieder aktive Fälle, offene oder zukünftige Schichten
  oder offene Aufgaben (offene Auffälligkeitsmeldungen) haben. Erst
  Übergabe, Abschluss, Schichtende (Endzeit Europe/Berlin,
  Nachtschicht inklusive; heute beendete Schichten blockieren nicht)
  oder Entscheidung macht den Weg frei. Die Meldung nennt je
  Kategorie den Lösungsweg, bei Schichten Teilnahme beenden oder
  die Person im Schicht-Eintrag ändern.
  Beispielverein: Demo e.V.

- Teams und Organisation (#237) teilen sich einen Menüpunkt
  „Teams“ (Desktop, mobil und Reihenfolge-Einstellung);
  ein Umschalter (Tabs, Tastatur, Button-Darstellung) wechselt ohne
  Neuladen zwischen Teamkarten und Organisations-Baum, Suche/Filter/
  Scroll jeder View bleiben erhalten. Deep-Link
  `#view=teams-organisation&ansicht=teams|organisation`, Alt-Links
  `#view=teams`/`#view=organisation` führen zur passenden View,
  gespeicherte Mobil-Reihenfolgen mit den Alt-Schlüsseln werden auf
  den gemeinsamen Punkt migriert. Wer nur eine der beiden Ansichten
  sehen darf, sieht nur diese (Umschalter ausgeblendet); Rechte
  bleiben serverseitig unverändert.
- Organisations-Baum (#208): Leseansicht „Organisation“ mit
  dem Verein als Wurzel und den parallelen Zweigen Stationen, Teams,
  Rollen und „Nicht zugeordnet“ (Personen ohne Team). Jede Rolle
  lässt sich aufklappen und zeigt ihre Personen (Mehrfachrollen
  unter jeder Rolle, Personen ohne Rolle unter „Ohne Rolle“). Teams hängen nie unter
  einer Station (stationsübergreifend), und unter Stationen stehen
  keine Personen, weil Personen keiner Station fest zugeordnet sind
  (Stationsleitung/-personal wirken vereinsweit) – keine erfundene
  Hierarchie. Personen erscheinen mit Name und allen Rollen in jedem
  ihrer Teams; innerhalb eines Teams sind die Mitglieder zusätzlich
  nach Rolle gruppiert (jede Rolle aufklappbar, Mehrfachrollen unter
  jeder Rolle). Die Teamleitung steht in der Teamzeile, ist fett
  hervorgehoben und darf (wie die Stellvertretung) die Mitglieder
  ihres Teams pflegen; Stellvertretung ist gekennzeichnet,
  leere Stationen/Teams bleiben sichtbar und sind als leer gekennzeichnet (Stationen: keine Personen/Teams zugeordnet). Suche zeigt Treffer mit
  ihren übergeordneten Knoten, Knoten lassen sich einzeln sowie alle
  auf-/zuklappen (Zustand bleibt je Verein in der Sitzung erhalten),
  echte Tree-Semantik mit Tastaturbedienung. Sichtbarkeit folgt den
  bestehenden Berechtigungen serverseitig (`GET
  api/organisation.php?tenantId=`): Stationen nur mit
  `stations.view`, alle Teams/Personen nur mit `teams.view`/
  `teams.manage` (inaktive Teams nur `teams.manage`, inaktive
  Personen nur Admin/Stationsleitung, auch als Teammitglieder),
  sonst nur eigene Teams; die Teamanzahl je Person (`teamCount`)
  zählt nur für den Akteur sichtbare Teams, damit „Nicht
  zugeordnet“ keine ausgeblendeten Teams verrät;
  ohne Zugang 403, fremder Verein 404. Keine E-Mail-/Telefon-/
  Finder-/Kontakt-PII im Baum, keine Schreibaktionen.

## Rollen und Berechtigungen

- Admin: System konfigurieren, Stationen anlegen/administrieren,
  Verein/Stationen/Branding einrichten.
- Stationsleitung: Personen einladen, Personenrollen bearbeiten (keine
  Admin-Rolle vergeben/entziehen, keine Admin-Personen bearbeiten), Fälle bearbeiten,
  anlegen, schließen, exportieren/löschen, Teams/Teamleiter.
- Stationspersonal: Fälle bearbeiten/anlegen/schließen,
  Stationsarbeit, Medikamente geben und dokumentieren, ggf. Medikation
  verändern, Aufgaben vergeben, Proben ans Labor geben.
- Innenpäppler: Igel zuhause indoor pflegen, nur zugeordnete Fälle,
  Gewicht/Doku/Fütterung, optional Medikamente geben wenn freigeschaltet.
- Außenpäppler: Igel zuhause in Outdoor-Gehegen pflegen, nur zugeordnete
  Fälle, Akte sehen, nur eigenen Teil bearbeiten, Auswilderung durchgeführt
  markieren; Abschluss macht Stationspersonal/Stationsleitung.
- Labor: nur Fälle mit ausstehender Probe, Ergebnisse eintragen, keine
  Finder-Personendaten außer über Zusatzrolle, keine Fall-Herausgabe,
  keine Aufgabenvergabe, keine Platzdaten.
  Die Laboransicht ist eine Split-Ansicht: links offene Proben
  (weitere sichtbare Proben darunter), rechts Akte der gewählten Probe
  mit Fallakte (Fallbasis, wirksame Pflegeaktivitäten der
  Innen-/Außenpflege und Diagnose-/Befundeinträge, neueste zuerst),
  Laborverlauf; Probe anlegen, Annahme, Befund, Ablehnung, Storno und
  Etikett öffnen als FormSheet (Scheibe 5, #176); mobil gestapelt, Auswahl führt
  zur Akte. Die Fallakte ist nur über eine für die Rolle sichtbare
  Probe erreichbar (Labor: ausstehend oder 14-Tage-Lesefenster) und
  ein finderfreies Whitelist-DTO ohne Finder-/Kontakt-/Überbringer-,
  Personen-, Platz- und Medikamentendaten. Es enthält nur
  strukturierte Felder und keinerlei Freitexte (Notizen, Futtertext,
  Aufnahmegrund, klinischer Freitext), weil Freitext Finder-/
  Kontakt-PII enthalten kann; die Ansicht weist darauf hin.
  Sichtbarkeitsgrund und Tierangaben stehen deutsch in der UI,
  keine Roh-Codes; das DTO bleibt finderfrei.
- Tierarzt: Doku, Medikation, OP-Bericht; direkte Arbeit in der App ist
  möglich, wird aktuell aber nicht genutzt (später).
- Mehrfachrollen sind möglich. Im Pilot wirken sie als Rollen-Union,
  aber die Zuweisungsgrenze bleibt: Päpplerinnen/Päppler sehen nur
  zugeteilte Fälle. Ob nur Stationsleitung oder auch Stationspersonal
  zuweisen darf, ist konfigurierbar.
- Mitgliederverwaltung: Deaktivieren entzieht sofort den Vereinszugriff;
  Name, E-Mail, Rollen und Teams bleiben für eine ausdrückliche
  Reaktivierung erhalten. Vollständiges Offboarding ist eine separate,
  endgültige Aktion: Die Anzeige im Verein wird pseudonymisiert;
  historische Einträge bleiben über die Mitgliedschaft lesbar.
  Aktive Fälle und Schichten sowie Teamfunktionen müssen gesondert
  übergeben werden. Aufbewahrungsfristen bleiben in Issue #38 offen.
  Die Mitgliederliste in der Verwaltung zeigt Karten standardmäßig
  eingeklappt mit Name, Rollen, Status und Team; Details und
  „Übergabe prüfen“ erscheinen erst nach dem Aufklappen. Eine
  Live-Suche filtert nach Name, E-Mail, Team oder Rolle und lässt
  sich zurücksetzen.
- Verwaltung als Tabs (Issue #272): Mitglieder, Einladungen,
  Rollen und Berechtigungen, Stationen, Listen, Branding,
  Audit-Log, Export und Aufbewahrung sind eigene Tabs (nur mit
  der jeweiligen Berechtigung, Deep-Link `#view=verwaltung&tab=…`,
  alte Anker und Statistik-Links führen auf den passenden Tab;
  Statistik ist Teil der Matrix, kein eigener Tab). Nur der
  aktive Tab wird gerendert, die Tab-Leiste ist mobil seitlich
  scrollbar, ungespeicherte Matrix-Änderungen fragen beim
  Tab-Wechsel zurück.
- Rechteverwaltung (Issue #165): Rollen-Karten zeigen
  aktive Mitgliedszahlen und öffnen per Klick die Personenliste
  dieser Rolle (Name, E-Mail, Teams, alle Rollen, Status, Suche;
  Rollen dort über dasselbe FormSheet wie in der Mitgliederliste
  änderbar, Liste und Karten-Zähler aktualisieren sich ohne
  Reload). Die Berechtigungsmatrix kommt aus derselben serverseitigen
  Quelle wie die Prüfung (`permissions-lib.php`, Statistik
  dynamisch je Verein), deutsch gruppiert, durchsuchbar und nach
  Rolle filterbar, mobil seitlich scrollbar mit Scroll-Hinweis.
  Lesen dürfen Admin, Stationsleitung und Stationspersonal.
  Editierbar ist die Matrix je Verein für Admin (alle Spalten
  außer der Admin-Spalte, die immer vollen Zugriff behält) und
  Stationsleitung innerhalb einer serverseitigen Obergrenze
  (keine Admin-/Stationsleitungs-Spalte, keine Vergabe von
  Hochrisiko-Rechten); gespeichert wird ausdrücklich oder
  verworfen, Reset stellt die Standardwerte wieder her,
  gleichzeitige Änderungen erkennt eine Versionsprüfung (409).
  Mitgliedschaften mit Labor-Rolle erhalten auch über Zusatz- oder
  eigene Rollen niemals Finder-/Kontaktdaten, Kontaktperson-
  Bearbeitung, Retention oder Fallanhänge; das Kernrecht
  „Übersicht sehen“ bleibt jeder
  Rolle. „Statistik sehen“, „Stationsbetrieb verwalten“ und
  „Aufgaben zuweisen“ sind in der Matrix setzbar; Statistik neu
  vergeben darf nur ein Admin, Stationsbetrieb erlaubt das
  Umbenennen bestehender Stationen, Aufgaben zuweisen ist für
  die spätere Vergabe-Aktion gespeichert (aktuell noch keine
  Aktion). Einen eigenen Bereich Statistik-Sichtbarkeit gibt
  es nicht mehr, die Matrix ist die eine Quelle. Eigene
  Rollen je Verein können Admin und Stationsleitung anlegen;
  sie starten mit dem Kernrecht, ihre Berechtigungen werden in
  der Matrix vergeben und sie lassen sich wie Fachrollen über
  Mitglieder und Einladungen vergeben. Gespeicherte
  Matrixänderungen wirken sofort in UI und API und werden mit
  alten/neuen Werten auditiert. Das gilt auch für „Mitglieder
  verwalten“, „Rollen vergeben“ und „Stationen anlegen und
  ändern“. Die Hochrisiko-Obergrenze gilt auch bei der
  Rollenvergabe: Nicht-Admins erweitern ihre eigenen Rollen
  nicht und vergeben keine Rolle mit Hochrisiko-Rechten, die sie
  selbst nicht haben. Eigene Rollen sind auf 20 je Verein
  begrenzt; Löschen/Umbenennen ist noch nicht möglich.
  Einladungen erscheinen als Karten.
  Ältere App-Versionen auf derselben Datenbank kennen das Pseudonym
  nicht und dürfen nach vollständigem Offboarding keinen Zugriff auf
  diese Datenbank behalten.

## Aufnahme und Fallakte

- Pflicht bei Aufnahme: Datum/Uhrzeit, Finder, Fundort. Optional:
  Kontakt soweit bekannt, Überbringer falls abweichend, Aufnahmegrund,
  Gewicht, Geschlecht, Alter, Zustand, Foto, Freitext.
- Kontakt (soweit bekannt) und Überbringer (falls abweichend) werden
  in der Aufnahme wie die Kontaktperson über ein Overlay-Formular
  erfasst („Kontakt hinzufügen“/„Überbringer hinzufügen“, alle Angaben
  freiwillig: Name, Straße/Hausnummer, PLZ, Ort, Telefon, Mobil,
  E-Mail, Beziehung/Rolle, Notiz), danach als Zusammenfassung mit
  Bearbeiten/Entfernen angezeigt (Buttons folgen der persönlichen
  Button-Darstellung); der Kontaktname wird als Findername ins
  Pflichtfeld übernommen und ein getippter Findername belegt
  Kontaktsuche/Neuanlage vor. Abbrechen verwirft nur den
  Overlay-Entwurf. Strukturierte Speicherung in
  `case_person_details` (Migration 033, Rollen `finder_contact`/
  `delivered_by`), Fallakte „Aufnahme und Fundort“ zeigt nur
  vorhandene Felder, Druck nur bereits Sichtbares. Bestehende
  Freitextwerte (`finder_contact`/`delivered_by`) bleiben lesbar und
  werden als Legacy-Anzeige erhalten; die API akzeptiert sie weiter,
  aber nie gleichzeitig mit strukturierten Angaben. Labor sieht
  diese Angaben nie, Päppler nur bei eigenen Fällen, Cross-Tenant
  404, Audit/Logs ohne Personendaten, Finder-Export nur mit Recht
  und Audit (strukturiert als Zusammenfassung in Kontakt-/
  Überbringer-Spalte, bei Legacy plus strukturiert beide Werte),
  Standard-Export ohne sie. Retention erfasst strukturierte
  Kontakt-/Überbringer-Zeilen als eigene Gruppen und bereinigt sie
  unabhängig von der Finder-Gruppe, wenn ihre Gruppe löschfähig ist
  oder die Zeile keinen starken Schlüssel hat und ihre Akte
  abgelaufen ist - eine durch offene/nicht abgelaufene Zweitakte
  blockierte Gruppe mit starkem Schlüssel bleibt erhalten.
  Fallakte zeigt Legacy-Freitext und strukturierte Angaben
  nebeneinander, wenn beide bestehen.
- Fallnummer fortlaufend als Jahr-Stationskürzel-Nummer, bei einer Station
  optional Jahr-Nummer. Umgesetzt (#22): nur Stationsleitung,
  Stationspersonal und Admin legen Fälle an; die Nummer wird
  transaktionssicher je Station/Jahr vergeben, Doppel-Submits sind über
  einen Idempotency-Key abgesichert. Foto und Statuswerte sind noch
  offen und folgen in eigenen Schritten.
- Umgesetzt (#169): Die Fallaufnahme ist nummeriert geführt
  (1. Igel, 2. Fundort und Finder, 3. Kontakt und Überbringer,
  4. Platz/Box, 5. Abschluss) als helle Karten mit nummeriertem
  Badge und kompakter Schrift, Diagnose, Behandlung und Freitext
  nutzen die ganze Zeile; Pflichtfelder sind mit * markiert, ein
  „(optional)“ steht nirgends in der Aufnahme (#252);
  Geschlecht und
  Alter sind deutsche Auswahlen statt Freitext mit Roh-Codes.
  Speichern/Abbrechen kleben als Sticky-Aktion unten (mobil über
  der Bottom-Navigation, rechtsbündig, Abbrechen leicht rot und
  verwirft den Entwurf; Zurück erhält ihn). Die Schritte stehen
  immer untereinander in der Reihenfolge 1 bis 5, Schritt 4
  Platz/Box direkt nach Schritt 3, auch auf breiten Bildschirmen
  keine rechte Spalte. In Schritt 4 kann eine freie Box der
  gewählten Station ausgewählt werden; geladen werden nur freie
  Stationsplätze aus den bestehenden Zuweisungs-Kandidaten
  (`case-assignments.php?candidates=1`, ohne `cases.assign` 403
  ohne Daten, Cross-Tenant 404). Reserviert wird nach der
  Fallanlage über die bestehende Stations-Zuweisung mit Platz,
  die Kapazität prüft der Server transaktionssicher (keine
  Überbuchung, auch nicht parallel). Schlägt die Reservierung
  fehl, bleibt der Fall aufgenommen und die Erfolgsseite meldet
  das ehrlich mit erneutem Versuch. Die Erfolgsseite zeigt
  Fallnummer, Tiername, Station und Box-Status ohne Finder-/
  Kontakt-/Überbringer-Daten und bietet Boxenetikett drucken
  (bestehende Druckvorschau der Fallakte), Fall öffnen, weiteren
  Fall aufnehmen und Zurück. Fotos können direkt in
  Schritt 1 der Aufnahme ausgewählt bzw. aufgenommen werden; sie
  werden nach der Fallanlage als Eingangsbilder hochgeladen, bei
  Teilfehlern ohne doppelten Fall erneut versuchbar (#29).
- Aufnahmegründe/Diagnosen/Befunde/Behandlungen als erweiterbare
  Auswahllisten mit Default-Liste (Migrationen 051/052 für die
  Behandlungsliste mit Defaults Erstversorgung, Folgebehandlung
  und Sonstige); bei der Aufnahme sind mehrere Diagnosen je
  Diagnose einzeln (Liste und/oder Freitext, Bilder je Diagnose
  am jeweiligen Eintrag) und eine Behandlung wie klinischer
  Eintrag inkl. Behandlungsliste, Freitext und Bildern
  erfassbar, jede als eigener Eintrag in der Fallakte;
  Teilfehler sind ohne doppelten Fall und ohne Duplikate erneut
  speicherbar. Die Überschrift heißt „Diagnose“ (Singular), das
  Dropdown darunter hat keine eigene Überschrift, „Freitext“
  steht in einer eigenen Zeile darunter; gleiches Layout bei
  der Behandlung. Jede Diagnose steht in einem eigenen Rahmen
  mit Nummerierung links, damit mehrere Einträge
  auseinanderzuhalten sind. Eine Diagnose wird nur nach
  Bestätigung in einem Popup entfernt (Abbrechen lässt Auswahl,
  Freitext und Diagnosebilder stehen), nie direkt per
  Mülleimer.
  Alle Buttons der Aufnahme stehen in einer Zeile und nutzen
  einheitlich die persönliche Button-Darstellung.
  Auf dem Desktop stehen auch die Karten-Buttons an Meldungen
  (Bearbeiten/Entscheiden/Zurückziehen/Bild hinzufügen) und
  klinischen Einträgen (Korrigieren/Stornieren/Bild hinzufügen)
  in einer Zeile und einheitlich in der persönlichen
  Button-Darstellung. Das frühere Feld „Zustand“ ist nur aus der
  Fallaufnahme entfernt, Bestand und Stammdaten bleiben (#252).
- Admin und Stationsleitung verwalten Aufnahmegründe, Diagnosen,
  Befunde und Behandlungen
  mandantenbezogen. Deaktivierte Einträge bleiben historisch erhalten.
- Die Fallaufnahme ist eine eigene Formularseite (#144): Erst „Neuen
  Fall aufnehmen“ in Fallliste oder Übersicht öffnet sie; unter der
  Fallliste hängt kein Formular mehr. Zurück/Browser-Zurück führt zur
  Ausgangsansicht mit Suche/Filter/Scroll, die Liste lädt still neu.
  Von der Erfolgsseite führt „Fall öffnen“ direkt in die neue Akte
  und „Boxenetikett drucken“ in dieselbe Akte mit geöffneter
  Etikett-Druckvorschau; Zurück aus der Akte geht zur
  Ausgangsansicht der Aufnahme.
- Umgesetzt (#23): Die Fallliste filtert serverseitig nach Suche
  (Fallnummer, Aufnahmegrund, verantwortliche Person, Platz, Station,
  Status, Phase und Abschlussart), Status, Station und Zuweisung
  (mir zugewiesen/nicht zugewiesen/zugewiesen, nur mit
  `cases.view_all`) und lädt seitenweise per Keyset-Cursor
  („Weitere Fälle laden“) statt höchstens 200 Zeilen clientseitig zu
  filtern. Zeilen zeigen Station, Platz mit Belegung, Phase und
  verantwortliche Person bzw. „Nicht zugewiesen“, nie Finder-Daten.
  Bestand (aktive/nicht zugewiesene/gesamt) und freie aktive
  Platzkapazität des Vereins sehen nur `cases.view_all`-Rollen;
  Päppler sehen nur eigene Fälle ohne Vereinskennzahlen, Labor
  bekommt die Liste nicht (403 ohne Daten).
- Umgesetzt (#161): Zusätzlich filtert die Fallliste serverseitig
  nach Ort/Phase (Alle Orte, Station, Innenpflege, Außenpflege,
  Winterschlaf als Zweck des aktuell zugewiesenen Platzes, Tierarzt,
  Nicht zugewiesen; ungültiger Wert 422), kombinierbar mit Suche,
  Status, Station, Zuweisung und Keyset-Pagination. Stationsleitung
  und Stationspersonal starten mit „Station“ (Stations-Igel, auch
  bei Mehrfachrollen mit Leitung/Personal), Admin, Päppler und
  Tierarzt mit „Alle Orte“; der unberührte Stations-Default ist am
  Filter als „Standard: Stations-Igel (aktiv)“ gekennzeichnet. Jede
  manuelle Änderung von Ort/Phase löscht diese Kennzeichnung, auch
  bei Rückkehr zu „Station“; „Filter zurücksetzen“ bleibt dann
  sichtbar und stellt den unberührten Rollen-Default samt
  Kennzeichnung wieder her, der Listenkontext bleibt beim
  Öffnen/Zurück aus der Fallakte erhalten. Der Filter erweitert
  keine Rechte: Päppler sehen nur eigene Fälle, Labor erhält 403
  ohne Daten und nie Finder-Daten, fremde Vereine 404. Die
  Bestand-/Kapazitätskennzahlen beziehen sich auf den gesamten
  Verein, unabhängig vom Filter, und sind so gekennzeichnet.
- Umgesetzt (#179): „Fall öffnen“ in der Übersicht neben „Neuen Fall
  aufnehmen“ öffnet eine Live-Suche (PC/Tablet Overlay, Smartphone
  eigene Seite, Muster #176). Beim Tippen sucht sie serverseitig
  per POST (Suchbegriff nur im Body, nie als GET-Parameter in
  Logs/Verlauf)
  Teiltreffer auf Fallnummer (laufende Nummer ohne führende
  Nullen/Präfix tolerant), Tiername (optional bei Aufnahme und in
  den Stammdaten pflegbar, Migration 038) und Findername
  (`finder.view` vereinsweit, Päppler nur fallgebunden bei aktuell
  eigener Zuweisung). Vorschläge zeigen Fallnummer, Tiername,
  Status, Phase/Ort, Station, Platz, verantwortliche Person und
  Aufnahmezeitpunkt, nie Kontakt-PII. Päppler finden nur eigene
  Fälle, Labor nur Fälle mit Probe im Labor-Sichtfenster, ohne
  Platzdaten und nie
  Finder-Daten oder Finder-Suche (Klick führt Labor allein – auch
  bei Labor+Päppler für fremd zugewiesene Fälle, Entscheidung pro
  Vorschlag serverseitig – in die Laboransicht zur offenen Probe
  und fokussiert sie dort, sonst in die Fallakte; über die reine
  Labor-Sicht wird auch keine verantwortliche Person gezeigt),
  fremde Vereine
  keine Treffer/404. Die Suche ist vereinsbegrenzt und lädt
  Detaildaten nur für die max. 10 Kandidaten (Indizes auf
  laufende Nummer/Tier-/Findername in Migration 038). Leere Eingabe zeigt einen Hinweis, kein Treffer,
  Lade- und Fehlerzustand stehen im Formular; Pfeile/Enter/Esc und
  große Touch-Ziele, Rückkehr aus der Akte in die Übersicht.
- Die Fallakte ist eine eigene Ansicht (Fallliste oder Tagesliste →
  Fall öffnen); „Zurück“ führt zur Ausgangsansicht mit unveränderter
  Suche und Scrollposition, auch über Browser-Zurück. Speichern in der
  Akte navigiert nicht weg, der Listenkontext bleibt erhalten.
- Die Fallakte beginnt mit einem Kartenkopf (#162): Fallnummer,
  Station und Aufnahme, Status/Phase/Verantwortlich/Platz und
  letztes Gewicht als kompakte Liste (keine ovalen Chips; die
  Übersicht dupliziert diese Angaben nicht mehr; Foto-Platz
  als Initiale, echte Fotos im Anhänge-Tab #29), eine Phasenleiste (Aufnahme, Station,
  Innenpflege, Außenpflege, Tierarzt, Abschluss;
  erreicht/aktuell/offen aus Zuweisung und Historie; auf Tablet-
  breite drei, auf Mobilbreite zwei Schritte je Reihe, damit Labels
  nicht überlappen) und Schnellaktionen nur für erlaubte bestehende
  Aktionen (Gewicht/Fütterung stehen unter „Neuer Eintrag“ im
  Menüband und öffnen das jeweilige Verlaufsformular; ist bereits
  dasselbe Formular offen, wird es fokussiert, bei einem anderen
  offenen Verlauf-Entwurf fragt eine Bestätigung mit sicherer
  Vorauswahl „Entwurf behalten“, bevor der Entwurf verworfen wird,
  Medikation – auch
  für Tierarzt als Verordner – springen zum Abschnitt,
  Boxenetikett öffnet die Druckvorschau als Overlay, Druck wie
  bisher, Zuweisung nur für Stationsleitung/Stationspersonal
  (und Admin, serverseitiges `canAssign`) bei aktivem Fall und
  geladenen Kandidaten – wie der Button in den Stammdaten:
  wechselt in den Stammdaten-Tab und öffnet dort direkt das
  Zuweisungs-Formular, Auffälligkeit melden für Admin/Stationsleitung/
  Stationspersonal sowie zugewiesene Innen-/Außenpäppler bei
  aktivem Fall: wechselt in die Übersicht und öffnet dort das
  Meldeformular, sofern nicht schon ein Entwurf offen ist).
  Das Menüband im Kartenkopf enthält zusätzlich „Neuer Eintrag“
  mit Auswahl der Erfassungsart (rechteabhängig wie die
  Pflege-Aktionsleiste, öffnet das jeweilige Formular im
  Pflege-Tab) und – nur bei aktivem Fall mit serverseitigem
  Abschlussrecht – rechts das grüne „Fall abschließen“, das
  dasselbe Abschluss-Formular wie in den Stammdaten als
  Bestätigungs-Popup öffnet (Abschlussart, Folgen-Checkbox in
  einer Zeile mit ihrem Text, grüner Endgültig-Button). Bei
  abgeschlossenem Fall mit Wiederöffnungsrecht (`cases.reopen`,
  nur Admin/Stationsleitung; Stationspersonal mit `cases.close`
  nicht) steht dort stattdessen
  das grüne „Fall wieder öffnen“ mit Bestätigungs-Popup und
  Checkbox-Zeile; Zuweisung, Platzbelegung und zurückgezogene
  Meldungen werden nicht wiederhergestellt. Kein Zeitraum-Button im Menüband;
  der Zeitraumfilter steht im Verlauf (Default letzte 5 Tage).
  Ungültige Verlaufseinträge sind eingeklappt und oben rechts
  per Symbol aufklappbar.
  Abweichung zum Entwurf, ehrlich benannt: Es gibt keine
  Schnellaktion „Probe“ und keinen Labor-Schritt in der
  Phasenleiste, weil Labor eine eigene Ansicht mit eigenen
  Rechten ist und in der Fallakte kein Proben-Formular existiert;
  Winterschlaf ist ebenfalls kein Schritt, weil das Backend ihn
  nicht als Fallphase führt. Eine Attrappe ohne Backend wird nicht
  gebaut. Keine
  Fake-Funktionen, Labor erhält über den Kopf keine Finder-Daten.
- Umgesetzt (#185, Teil A; Pflege-Tab #207): Unter dem Kartenkopf
  gliedern fünf Tabs die Fallakte – Übersicht (Auffälligkeiten
  links, rechte Spalte Gewicht/Medikation/nächste Schritte mit
  echten Detaildaten und Links in die Tabs, mobil gestapelt; die
  Medikationskarte zeigt die aktuell wirksamen Anordnungen mit
  Dosierung, Anwendung, Intervall und nächster Fälligkeit aus
  derselben berechtigten API-Antwort wie der Medikation-Tab –
  reines Labor sieht sie nicht, sonst „Keine aktuell wirksame
  Anordnung“, Lade-/Fehlerzustand ehrlich statt Altstand;
  Status/Phase/Verantwortlich/Platz/Gewicht stehen im
  Kartenkopf), Pflege (Fütterungsplan,
  Gewichtskurve/-liste, Verlauf mit Gewicht/Fütterung/Beobachtung/
  Urin/Kot), Stammdaten (Zuweisung und Stammdaten), Medikation
  und Behandlung (nur Diagnose/Klinik, ohne Pflege-Hinweis).
  Direkt unter der Tab-Leiste steht im
  Pflege-Tab eine sticky Aktionsleiste mit den Erfassungs-Buttons
  Gewicht, Fütterung, Beobachtung, Urin und Kot (rechteabhängig:
  Station/Päppler alle, Tierarzt nur Beobachtung, Labor keine;
  Darstellung folgt der persönlichen Button-Einstellung, mobil
  eine horizontal scrollbare Zeile), die die bestehenden
  Formular-Overlays öffnet. Der Verlauf hat einen Zeitraumfilter
  (Default letzte 5 Tage, aktiver Zeitraum sichtbar, 14/30 Tage
  oder alle wählbar; Seiten werden nachgeladen, bis der Zeitraum
  vollständig ist, und ein rückdatierter Eintrag erweitert den
  Zeitraum nach dem Speichern, statt unsichtbar zu bleiben). Echte
  Tablist mit Pfeiltasten/Home/End, mobil horizontal scrollbar,
  ohne Chips/Badges. Alle Panels bleiben gemountet, sodass
  Entwürfe und Kontext beim Tabwechsel erhalten bleiben; der
  Druck zeigt alle Panels ohne Tab-Leiste, Boxenetiketten bleiben
  ein eigener Druckmodus. Verein, Akte und aktiver Tab stehen
  dauerhaft als `#tenant=<id>&case=<id>&tab=<key>` im URL-Hash
  (ungültiger Tab = Übersicht, Tabwechsel ohne neuen
  History-Eintrag); Öffnen, Reload und Vorherige/Nächste Akte
  behalten den Tab, ein Reload öffnet dieselbe Akte im selben
  Tab statt auf die Haupt-Übersicht zu fallen. Menüband-Aktionen wechseln in den Ziel-Tab („Neuer Eintrag“
  öffnet das bestehende Verlaufsformular im Pflege-Tab,
  Medikation springt zum Abschnitt, Boxenetikett öffnet die
  Druckvorschau als Overlay, Druck wie bisher, Zuweisung
  wechselt in den Stammdaten-Tab und öffnet das Formular,
  Auffälligkeit melden wechselt in die Übersicht und öffnet das
  Meldeformular). Die Gewichtskurve
  steht im Pflege-Tab und aktualisiert sich nach gespeicherten
  Verlaufseinträgen. Keine
  Änderung an Daten oder Rechten; Labor erhält
  weiter keine Finder-Daten (serverseitiges DTO).
- Erfassungsformulare folgen dem Formularmuster (#176, Scheiben 1–6):
  Verlauf (Gewicht/Fütterung/Beobachtung/Urin/Kot,
  Korrektur/Storno), Klinik („Neuer Eintrag“, Korrektur/Storno),
  Teams (anlegen, umbenennen, Person hinzufügen), Plätze (anlegen,
  bearbeiten), Medikation (anordnen/ändern/absetzen/Freigabe/Gabe),
  Fütterungsplan, Auffälligkeit melden/bearbeiten/entscheiden,
  Boxenetikett, Wiegen aus der Tagesliste (Gewicht in Gramm; Abhaken
  ohne Eingabe bleibt Schnellaktion), Labor (Probe anlegen, Annahme,
  Befund, Ablehnung, Storno, Probenetikett) und die Verwaltung
  (Einladungen, Stationen, Branding, Retention, Diagnosekatalog,
  Export-Auswahl; Mitglieder/Rollen seit
  #268)
  öffnen auf PC/Tablet als Overlay und auf dem Smartphone als eigene
  Formularseite. Alle Aktionsleisten dieser Popup-Seiten sehen aus
  wie bei „Fall aufnehmen“: Sticky-Leiste mit Rahmen und Schatten,
  Primär-Button dunkelgrün als Pille links, Abbrechen leicht rot
  rechts daneben (mobil nebeneinander), Aktionen folgen der
  Button-Darstellung.
  Ausgangskontext, Filter und Scrollposition bleiben erhalten, Fehler
  erscheinen im Formular, ungespeicherte Eingaben werden nur nach
  Rückfrage verworfen; ein verworfenes Boxenetikett stellt den
  Ausgangsstand wieder her. Wiegen aus der Tagesliste ist bei
  fehlgeschlagenem Aktualisieren der Liste gesperrt, und ein
  fehlgeschlagener Wiege-Versuch bleibt beim Wiederöffnen mit Wert
  und Fehler gesperrt stehen (nur unverändert wiederholen).
  Inventar aller Erfassungsstellen und
  Folgescheiben: `docs/formular-inventar.md`.
- Die geöffnete Fallakte lässt sich über „Fallakte drucken“ im
  Browser-Druckdialog druckoptimiert ausgeben (Kopf mit Fallnummer,
  Station und Druckdatum; Navigation, Buttons und Formulare werden
  ausgeblendet). Gedruckt wird nur bereits Sichtbares, ohne neue API;
  Labor erhält darüber keine Finder-Daten. Boxenetiketten bleiben
  ein eigener Druckmodus.
- Diagnose, Befund, Behandlung, Wundversorgung und Kontrolle erscheinen als
  append-only Verlaufseinträge in der Fallakte (Fallliste → Fallakte öffnen).
  Korrekturen und Storno sind neue Einträge mit Grund; bei der Aufnahme
  können direkt mehrere Diagnosen (mit Bildern je Diagnose) und
  eine Behandlung aus Liste und/oder als Freitext erfasst
  werden (#252).
- Fotos jederzeit mit Beschreibung und Zeitstempel; Dokumente wie
  Labor-PDF, Röntgen, Tierarztbericht und behördliche Unterlagen in der Akte.
  Umgesetzt (#29, Migration 047): eigener Anhänge-Tab in der Fallakte,
  Upload oben als Formular-Overlay (Kategorie Eingang/Verletzung/Verlauf/
  Auswilderung/Labor/Röntgen/Tierarzt/Behörde/Sonstiges, Beschreibung
  optional, Kamera/Datei mobil), Galerie/Liste mit Vorschau, Öffnen und
  Herunterladen. Erlaubt sind JPG/PNG/WebP/PDF bis 10 MB (Inhalt wird
  geprüft, SVG/ausführbare Dateien abgelehnt), Bilder werden ohne
  Metadaten (EXIF/GPS) gespeichert. Storage wie bei FeWoDashboard:
  Hauptordner `hogcare-storage` im Document Root (Vorschau
  `hogcare.test/hogcare-storage`, Produktion
  `hogcare/hogcare-storage`, per `.htaccess`-Guard geschützt; Uploads
  laufen nur, wenn beide Schutzdateien (`.htaccess`, `index.html`) mit
  erwartetem Inhalt vorhanden sind, sonst fail-closed 500;
  `HOGCARE_STORAGE_PATH` per Runtime-Konfiguration relativ zum
  Webspace-Root oder absolut, sonst dieser Default), darunter `<Stationsname>-<Stations-ID>/<Aktennummer>/
  fotos|dokumente/` mit zufälligen Dateinamen und 0600; alle
  Storage-Ordner werden vor jedem Upload auf 0700 gebracht
  (vorhandene zu offene Rechte korrigiert, sonst fail-closed).
  Der Prod-Deploy erlaubt im Document Root exakt diese
  Storage-Struktur und bricht bei anderen Dateien weiter ab. Auslieferung
  nur über den rechtegeprüften Endpunkt (Fallzugriff wie Akte, Labor
  allein nie, fremd/nicht zugeordnet 404), keine Direktlinks.
  Symlinks im Storage (Datei oder Ordner-Komponente) werden bei der
  Auslieferung nie gefolgt: geprüft werden jede Komponente, der
  aufgelöste Pfad unter dem Storage-Hauptordner und Device/Inode des
  geöffneten Handles, sonst 404.
  Abgeschlossene Fälle sind nur lesbar. Probenbezogene Labor-Anhänge
  und Retention-Regeln bleiben Folgeschritte (#29/#38).
  Bilder lassen sich zusätzlich direkt an eine Auffälligkeitsmeldung
  („Auffälligkeit melden“, mehrere Bilder), an jeden klinischen
  Eintrag (Diagnose, Befund, Behandlung, Wundversorgung, Kontrolle,
  auch Korrektur) und an eine Beobachtung (Verlaufseintrag im
  Pflege-Tab, auch Korrektur) anhängen (Migration 048/049); sie
  erscheinen als Miniaturen an Meldung/Eintrag/Beobachtung und im
  Anhänge-Tab, lassen sich vom Melder bzw. Autor auch
  nachträglich ergänzen (Meldung: unter „Bearbeiten“ der
  Auffälligkeit, dort auch entfernen; auf der Meldungskarte
  stehen nur die Miniaturen vor den Aktionen, kein „Bild hinzufügen“;
  Großansicht öffnet in der App (kein roher Browser-Tab,
  Schließen leicht rot und immer mit Text, Escape/Hintergrund
  schließen, Fokus kehrt zum Auslöser zurück),
  Miniaturen sind nicht quadratisch beschnitten und der
  Bearbeiten-Dialog zeigt einen Ladezustand für Bilder;
  Meldung offen/dokumentiert, Eintrag/
  Beobachtung aktuell und nicht storniert; ausgewählte, noch
  nicht hochgeladene Bilder zählen als Entwurf des
  Bearbeiten-Formulars (Abbrechen-Rückfrage), laufende
  Bildoperationen sperren Speichern/Schließen, und Karte wie
  Editor zeigen Hinzufügen/Entfernen ohne Seiten-Reload) und
  sind nur Bilder
  (JPG/PNG/WebP, max. 10 je Auswahl à 10 MB, max. 20 je Meldung/
  Eintrag/Beobachtung). Meldungsbilder sehen nur Station und Melder
  (auch nach Übergabe), klinische und Beobachtungsbilder alle mit
  Fallzugriff außer reinem Labor. Fotos lassen sich außerdem direkt
  bei der Fallaufnahme (Schritt 1, Kategorie Eingang) auswählen;
  der Fall wird zuerst angelegt, die Fotos danach hochgeladen.
  Scheitert ein Bild-Upload nach dem Speichern von Fall/Meldung/
  Eintrag/Beobachtung, bleibt der Vorgang gespeichert und nur die
  restlichen Bilder werden erneut hochgeladen (kein Duplikat);
  die bereits gespeicherten Eintragsfelder sind dabei gesperrt,
  damit Änderungen nicht still verworfen werden.
  An allen Bildstellen (Anhänge-Tab, Meldung, klinischer Eintrag,
  Beobachtung, Fallaufnahme, nachträglich hinzufügen) stehen mobil
  zwei gleichwertige Wege bereit: „Foto“ öffnet die Kamera
  (je ein Foto, wiederholbar) und „Datei“ vorhandene
  Bilder (mehrere auf einmal); beide hängen an die bisherige Auswahl
  an, statt sie zu ersetzen. Im Anhänge-Tab darf die Dateiauswahl
  zusätzlich ein PDF sein. „Bild hinzufügen“ an Meldung/Eintrag/
  Beobachtung ist mobil in jedem Button-Modus (auch nur Symbol) so
  breit wie die übrigen Aktionen der Karte (volle Zeile,
  Tagesliste); an der Meldungskarte steht die Bildvorschau
  vor den Aktionen (Bearbeiten/Entscheiden/Zurückziehen),
  an der Behandlungskarte steht der Bilder-Block unter den
  Aktionen (Korrigieren/Stornieren, beim Anlegen im
  Eintragsformular) und der Button ist auf dem Desktop normal
  breit und rechtsbündig statt eigene volle Zeile. Fallliste- und
  Tagesliste-Karten sowie der Fallakte-Kopf zeigen das Aktenfoto
  als Kreis, ohne Foto ein Igel-Symbol statt Initiale/Zahl;
  geladen per Batch nur für Fälle
  mit Fallzugriff (Labor allein nie). Im Anhänge-Tab stehen alle
  Fotos und Dokumente der Akte in einer Liste (auch verknüpfte
  Bilder von Meldung, klinischem Eintrag/Behandlung und
  Beobachtung, jeweils mit Herkunft), filterbar nach Typ
  (Foto/Dokument), Herkunft (allgemeiner Anhang, Meldung,
  Behandlung, Beobachtung) und Kategorie. Ein Bild lässt sich
  dort mit einem Stern als Aktenfoto markieren (immer nur Symbol,
  als Aktenfoto gelb gefüllt, kein sichtbarer Text und kein
  zusätzliches Stern-Badge in den Metadaten; Migration 050,
  genau ein Stern je Akte, erneutes Antippen entfernt ihn);
  „Ansehen“ öffnet Bilder in der Großansicht in der App,
  „Öffnen“ (PDF, neuer Tab) und „Herunterladen“ sind Buttons
  (Links in Button-Darstellung, persönliche Button-Darstellung
  wie überall);
  ohne Stern gilt das älteste Eingangsbild, sonst das älteste
  unverknüpfte Bild. Ein Stern an einem Meldungsbild ändert
  dessen Sichtbarkeit nicht: Nur Station und Melder sehen es als
  Aktenfoto, andere mit Fallzugriff sehen den Fallback.
  Dokumente (PDF) können kein Aktenfoto sein, abgeschlossene
  Fälle sind auch hier nur lesbar. Neben „Herunterladen“ steht
  ein roter Mülleimer (immer nur Symbol), der einen Anhang erst
  nach Bestätigung im Dialog endgültig löscht (Zeile und Datei;
  war er Aktenfoto, gilt wieder der Fallback). Löschen darf,
  wer hochgeladen hat, plus Admin/Stationsleitung; nur bei
  aktiver Akte, Meldungsbilder bleiben für andere als Station/
  Melder unsichtbar, Audit nur mit IDs/Kategorie. „Hochladen“ und „Abbrechen“
  in den Anhänge-Formularen
  folgen beide derselben persönlichen Button-Darstellung,
  Abbrechen leicht rot.
- Ein Fall ist aktiv oder abgeschlossen; die Abschlussart ist beim
  Abschluss Pflicht. Abschlussarten: Auswilderung, Euthanasie, zurück
  an Finder, Tod, Verlegung. Tierarzt ist keine Abschlussart, sondern
  eine aktive Phase über die Zuweisung. Die Phase (z. B. auf Station
  oder bei Päpplerin/Päppler) folgt aus der aktuellen Zuweisung und
  wird nicht doppelt gepflegt; Weiterpflege/Winterschlaf sind Phasen.
- Umgesetzt (#24, Migration 028): Die Fallakte zeigt Aufnahme/Fundort
  nur nach serverseitigem Zugriffsprädikat (Station/Admin oder aktuell
  zugewiesene Päppler; Labor/Tierarzt nie). Stationsleitung,
  Stationspersonal und Admin korrigieren mit dem eigenen Recht
  `cases.edit_master_data` (#261) Tiername, Aufnahmegrund,
  Aufnahmegewicht, Geschlecht, Alter, Zustand und Notizen aktiver
  Fälle mit Pflichtgrund;
  Fallnummer, Station, Aufnahmezeit und Finder-Angaben bleiben
  unveränderlich. Versionierung verhindert stilles Überschreiben,
  geänderte Felder/Akteur stehen in der eingeklappten
  Stammdaten-Historie (ohne Grund-Zeile),
  Audit enthält nur Feld-Codes. Rollback (#20, Migration 032):
  Station/Admin stellen den Stand vor einer Historien-Änderung als
  neue Aktion mit Pflichtgrund wieder her; die Historie bleibt
  append-only und zeigt Alt-/Neu-Werte, Autor, Zeitpunkt und Grund,
  das Audit nur Feld-Codes und Änderungs-IDs (keine Werte, kein
  Grund, keine Finder-Daten). Optimistic Locking wie beim
  Bearbeiten (veraltete Version 409, abgeschlossener Fall 409,
  fremder Fall/fremde Änderung 404, Labor/Päppler 403). Replay nur
  bei nachweisbar bereits ausgeführtem identischem Rollback
  (inkl. identischem Pflichtgrund, sonst 409);
  Altzeilen ohne Werte-Snapshot und fachlich ungültige Snapshots
  sind nicht wiederherstellbar (409, fail-closed). Snapshots vor
  Migration 038 kennen den Tiernamen nicht; ihr Rollback lässt
  einen später vergebenen Tiernamen unverändert statt ihn zu
  löschen.
  Stammdaten und Kontaktperson bestehender Fälle bearbeiten nur
  Admin, Stationsleitung und Stationspersonal (`cases.edit_master_data`,
  serverseitig geprüft, auch bei zugewiesenem Fall); Päppler sehen eine
  vorhandene Kontaktperson nur lesend und ohne Kontaktperson gar keine
  Kontaktperson-Karte, keinen Leertext und keine Buttons, Labor sieht
  nie Finder-/Kontakt-PII, Tierarzt ändert nichts. Abgeschlossene Fälle
  sind auch für die Kontaktperson nur lesbar (409).
  Zugewiesene Außenpäppler markieren die
  durchgeführte Auswilderung, der Fall bleibt aktiv; die Station
  schließt ihn mit Abschlussart und optionaler Notiz ab, wodurch
  Zuweisung/Platzbelegung enden und offene Meldungen zurückgezogen
  werden. Abgeschlossene Fälle sind nicht mehr bearbeitbar, können
  aber von Admin/Stationsleitung mit Bestätigungs-Checkbox wieder
  geöffnet werden (Audit `case.reopened` nur mit früherer
  Abschlussart/-zeit; Zuweisung, Platz und Meldungen bleiben
  beendet bzw. zurückgezogen).
- Boxen aktuell mit Namen beschriftet; Boxen-/Raum-/Gehegenummern und
  Kapazitäten können kommen und werden vorbereitet.

## Tagespflege, Gewicht, Fütterung

- Optional je Tag/Schicht: Gewicht, Futterart/-menge, Wasser, Urin, Kot,
  Aktivität, Reinigung, Beobachtungen. Nicht alles wird täglich aufgenommen.
- In der Fallakte sind Gewicht, Fütterung, Beobachtung, Urin und Kot im
  Verlauf dokumentierbar, neueste Einträge oben (Ereigniszeit,
  bei gleicher Zeit später erfasst zuerst; auch mit Art-/Zeitraum-
  filter). Korrekturen und Ungültig-Markierungen erfordern einen
  Grund und erhalten die ursprünglichen Einträge sichtbar:
  gültige Einträge stehen auf normalem Kartenhintergrund,
  ersetzte/ungültig markierte Originale sind gedämpft, mit
  „Ungültig“-/„Ersetzt“-Kennzeichnung und durchgestrichenem
  Wert; Kopf, Wert und Kennzeichnung bleiben sichtbar, nur die
  Details (Grund, Markierung, „ersetzt durch“) sind eingeklappt
  und per Button aufklappbar. Die Anzahl nennt die im gewählten
  Zeitraum/Art-Filter sichtbaren ungültigen Einträge.
  Wiederherstellen gibt es nur an der aufgeklappten
  Ungültig-Markierung (Kettenkopf) bei aktivem Fall und
  erlaubter Eintragsart/Rolle. Die Referenz-Nummern „Korrektur
  von #…“, „Ungültig-Markierung von #…“ und „ersetzt durch #…“
  sind klickbar und springen zum Zieleintrag, der bei Bedarf
  durch Filter-/Zeitraumerweiterung und seitenweises Nachladen
  (bis 100 Seiten, nur bis zum Zieleintrag) sichtbar und, falls
  ungültig, aufgeklappt wird; ist er auch nach dem Nachladen
  nicht enthalten, meldet die Ansicht das, statt später
  unerwartet zu springen. Klinik- und Fütterungsplan-Listen
  sortieren bereits neueste oben; die Medikation bleibt
  chronologisch (Versions-/Zustandsableitung).
- Wiegen mehrmals wöchentlich; Warnungen bei Veränderung kommen später.
- Die Fallakte zeigt im Pflege-Tab eine Gewichtskurve aus den
  wirksamen Gewichtseinträgen (mit Werteliste als Textalternative),
  ohne Warnschwellen oder Empfehlungen; sie aktualisiert sich nach
  gespeicherten Verlaufseinträgen. Das Aufnahmegewicht aus den
  Stammdaten steht als erster, gekennzeichneter Punkt (Ring in der
  Kurve, „(Aufnahmegewicht)“ in Liste/Tooltip) mit
  Aufnahmezeitpunkt in Kurve und Liste (#205); ein wirksamer
  Wiegeeintrag zu gleicher Zeit mit gleichem Wert wird
  gekennzeichnet statt doppelt gezeichnet, ohne Aufnahmegewicht
  bleibt die Kurve unverändert. Korrektur des Aufnahmegewichts
  (Stammdaten, append-only/auditiert) und Korrektur/Void eines
  Wiegeeintrags aktualisieren Kartenkopf, Kurve und Liste
  konsistent.
- Fütterungsplan je Fall (Migration 025, append-only): Standard oder
  individuell durch Stationspersonal/Leitung/Admin mit Futterart,
  Menge, Wasser und Zeiten; Korrektur/Ungültig als neuer Eintrag mit
  Grund, Autor und Zeitpunkt. Päppler sehen den Plan nur bei
  zugeordneten Fällen und können ihn nicht ändern, Labor hat keinen
  Zugriff. Beispielverein: Demo e.V.
- Auffälligkeitsmeldungen (Migration 027, Entscheidungsbedarf
  Migration 042, #215): Admin/Stationsleitung/Stationspersonal
  sowie zugewiesene Innen-/Außenpäppler melden in der Fallakte
  eine Auffälligkeit mit
  fester Kategorie und optionaler Notiz, neueste Meldung oben.
  Eine Entscheidung der Station ist nur nötig, wenn sie beim
  Anlegen ausdrücklich angefordert wird („Entscheidung der
  Station anfordern“, bei anderen Kategorien standardmäßig
  aus; das Formular startet mit Verschlechterung, dann ist die
  Anforderung angehakt und gesperrt) oder es eine
  Verschlechterung ist (immer entscheidungsbedürftig, nicht
  abwählbar). Normale Beobachtungen werden nach Migration 042
  als „Dokumentiert · Keine Entscheidung nötig“ gespeichert,
  ohne Entscheiden-Button und ohne Hervorhebung. Der Status
  steht als farbiges Badge an jeder Meldung (dokumentiert grün,
  offen gelb, entschieden blau, zurückgezogen grau, gedämpft
  und durchgestrichen); zurückgezogene Meldungen sind per
  Filter-Checkbox standardmäßig ausgeblendet und lassen sich
  einblenden, offene Entscheidungen lassen sich allein
  anzeigen (je mit Anzahl). Eigene offene/dokumentierte
  Meldungen kann der Melder bei aktivem Fall bearbeiten
  (Kategorie, Notiz, Entscheidungsanfrage; der Status folgt
  der Anfrage zwischen „Dokumentiert“ und „Offen“); eine
  geänderte Meldung ist als „Bearbeitet“ gekennzeichnet
  (Badge plus wer/wann, Migration 045), entschiedene oder
  zurückgezogene Meldungen sind nicht mehr änderbar. Eigene
  offene/dokumentierte Meldungen sind bei aktivem Fall
  bearbeit- und zurückziehbar, für Admins auch fremde (Buttons
  in der Meldungsliste und im Hinweise-Panel des Aufgaben-Tabs); nach Fallabschluss nur noch offene
  Altmeldungen, dokumentierte nicht mehr. Offene
  entscheidungsbedürftige Meldungen sieht die Station in der
  Tagesliste (älteste zuerst, Arbeitsliste) und entscheidet;
  zusätzlich stehen dort alle heute (Europe/Berlin) neu
  angelegten Meldungen aktiver Fälle, auch dokumentierte/
  entschiedene, ohne Badge oder Entscheidungsbedarf:
  Rückkehr auf Station, Tierarzt (Phase, Fall bleibt aktiv),
  Weiterleitung oder begründet keine Änderung. Akten mit
  offener entscheidungsbedürftiger Auffälligkeit sind in der
  Fallliste per Badge „Auffälligkeit offen“ (ggf. mit Anzahl)
  hervorgehoben; nach Entscheidung/Zurückziehen sinkt die
  Anzahl und das Badge verschwindet bei 0 (nur aktive Fälle;
  Admin/Stationsleitung/Stationspersonal alle Meldungen,
  Päppler nur eigene, reine Tierarzt-/Labor-Rollen keine;
  Zusatzrollen wirken über ihre Sicht). Altbestand bleibt über
  den Spalten-Default, Meldungen alter Clients ohne
  Entscheidungs-Anfragefeld über den API-Default
  entscheidungsbedürftig, nichts wird still geschlossen oder
  dokumentiert.
  Dokumentierte Meldungen ohne Entscheidungsbedarf lassen sich
  in der Tagesliste-Übersicht pro Benutzer als gelesen markieren
  (Migration 054, auf allen Geräten gleich); sie sind dann
  standardmäßig ausgeblendet und über die Filter-Checkbox
  „Gelesene anzeigen“ mit Gelesen-Badge wieder einblend- und
  ungelesen setzbar. Stationsleitung und Admin können eine
  solche Meldung zusätzlich „Für alle gelesen“ markieren
  (Migration 055, mit wer/wann); sie ist dann für jeden Benutzer
  ausgeblendet, der persönliche Stand bleibt daneben bestehen,
  und Bearbeiten macht sie wieder für alle ungelesen. Bei
  offener Entscheidung gibt es keinen Gelesen-Button, auch
  nicht für alle – Entscheidungs-Hinweise bleiben sichtbar. Wird eine gelesene Meldung bearbeitet,
  erscheint sie wieder als ungelesen; die Überschrift zählt nur
  die nicht ausgeblendeten Einträge. In der Fallakte bleibt die
  Meldungsliste vollständig.
  Zuweisungswechsel sind atomar, Plätze werden nie überbucht.
  Melder sehen ihre Meldung mit Rückmeldung auch nach Übergabe.
  Reines Labor hat keinen Zugriff auf Meldungen (Zusatzrollen
  wirken über ihre Sicht). Beispielverein:
  Demo e.V.
- Die Tagesliste ist eine Heute-Ansicht (#163) mit Karten je Aufgabe
  und Aufgabenart-Chips (Medikation, Fütterung, Wiegen, Säubern,
  Probe, Warnung, Termin), deutscher
  Phase (Station/Innenpflege/Außenpflege) und serverseitigem Filter
  Alle/Meine Fälle/Station/Innenpflege/Außenpflege. Sie zeigt nur
  Fälle, die die angemeldete Rolle sehen darf (Päppler nur eigene,
  Labor keine Tagesliste/Finder-Daten). Überfällige Medikationen
  stehen offen zuerst und sind deutlich markiert. Fütterung erscheint
  nur mit wirksamem Fütterungsplan, Wiegen je aktivem sichtbarem
  Fall mit letztem Gewicht; Abhaken schreibt einen append-only
  Verlaufseintrag (Fütterung aus dem Plan, Gewicht mit Gramm-Angabe)
  und gilt als erledigt, wenn heute bereits ein wirksamer Eintrag
  vorliegt. Fällige Medikation kann berechtigt als gegeben
  dokumentiert werden (Station oder freigegebene zugewiesene
  Pflegeperson, Intervall-Warnung nur nach ausdrücklicher
  Bestätigung); reiner Tierarzt sieht Medikation nur lesend und
  keine Fütterungs-/Wiege-Aufgaben. Keine Warnschwellen, keine Diagnose-/Therapieempfehlung,
  Säubern ist eine tägliche Aufgabe je Fall und wird als
  append-only Verlaufstyp abgehakt (Migration 046). Offene Proben
  (erstellt/angenommen) und offene entscheidungsbedürftige
  Meldungen erscheinen als Probe-Karten ohne Freitext (Warnungen
  stehen in der Tagesliste nur einmal, als entscheidbare
  Meldungen direkt unter der Datumsleiste der Tagesliste –
  die Meldungsliste erscheint
  nur bei offenen oder heute neuen Meldungen und ist
  einklappbar (eingeklappt bleibt die Zeile gelb hinterlegt,
  damit offene Meldungen nicht übersehen werden); im
  Aufgaben-Tab der Akte als
  Hinweise-Panel), heutige Schichten als Termine (eigene
  Teilnahme bzw. Stationstermine für Stationsrollen). Überfällig
  heißt einheitlich: offen und Frist verstrichen – Medikation
  nach ihrer Fälligkeitszeit, Termin nach Schichtende,
  Fütterung/Wiegen/Säubern nach Ablauf ihres Tages, Probe/
  Warnung seit vor heute offen; keine erfundenen Schwellen und
  keine Erinnerungen. Probe-/Warnungskarten bleiben für
  Admin/Stationsleitung/Stationspersonal auch bei offboardeter
  zuständiger Person sichtbar (Übergabe-Hinweis), abhakbare
  Aufgaben gehen dann an die Stationsleitung. Alle
  Aktions-Buttons folgen der persönlichen Button-Darstellung
  (Symbol/Symbol+Text/Text) und stehen rechtsbündig; nur das
  Einklappen der Fallkarten und der Auffälligkeiten ist immer
  ein Symbol (Auffälligkeiten: Pfeil ohne Wort). Links steht
  je Eintrag ein Verlauf: passendes Icon im Kreis (Medikation,
  Fütterung, Wiegen, Säubern, Kot-/Urin-Probe, Warnung, Termin),
  die Einträge einer Akte sind mit einer Linie verbunden.
  Klick auf den Kreis öffnet die passende Stelle der Akte
  (Medikation, Pflege, Übersicht bei Warnungen) bzw. bei Proben
  direkt die Probe, mit Rückkehr zur Tagesliste; Säubern hat
  keine Aktenstelle und wird nur bestätigt, Termine gehören zu
  keiner Akte. Überfällige Kreise sind rot, erledigte grün. Die
  Wochenleiste öffnet jeden Tag der aktuellen Woche (heute
  eingefärbt, gewählter Tag markiert; Aufgaben/Fortschritt/
  Termine gelten für den gewählten Tag, Abhaken nur heute).
  Der Aufgaben-Fortschritt steht auf Tablet und Desktop oben
  rechts neben dem Titel, in der Tagesliste mobil unter der
  Liste. Im Aufgaben-Tab der Fallakte stehen die Hinweise auf
  Tablet und Desktop links neben dem Fortschritt im freien
  Raum der Kopfzeile; mobil gilt dort die Reihenfolge
  Fortschritt, Hinweise, Aufgaben.
  Fallkarten öffnen die Akte über Titel oder „Fallakte“-Button und
  sind je Fall einklappbar; Einklappen steht immer als Symbol
  rechts in der Titelzeile, links daneben der Fallakte-Button mit
  Symbol und Text nebeneinander (beides unabhängig von der
  Button-Darstellung),
  das Überfällig-Label direkt an der Überschrift, die Meta-Zeile
  darunter; ihre Einträge nennen Igelname und
  ggf. Box-Bezeichnung statt der Station (die steht im
  Kartenkopf). Probe-Karten haben einen Direkt-Button zur Probe
  in der Laboransicht. In
  der Fallakte zeigt der Tab „Aufgaben“ die Aufgaben genau
  dieser Akte (reines Labor sieht ihn nicht); er lädt erst beim
  ersten Öffnen. Die aktive Hauptansicht steht als `#view=<key>`
  im URL-Hash (Tagesliste: `#view=tagesliste`), sodass ein Reload
  in der Tagesliste bleibt statt auf die Übersicht zurückzufallen;
  Fallakte (`#tenant=<id>&case=<id>&tab=<key>`, Reload öffnet
  dieselbe Akte im selben Tab) und Fallaufnahme behalten ihre
  eigenen History-Einträge, Token-/Etikett-Deep-Links haben
  Vorrang.
  Beispielverein: Demo e.V.

- Päppler-Startansichten (#168) auf der Übersicht: Innenpäppler
  sehen die „Stationsrunde“, Außenpäppler „Meine Pflegefälle“ –
  jeweils nur die eigenen, aktiv zugeteilten Fälle der Pflegeart
  (serverseitig `assignment=mine` plus Phase, Aufgaben
  `scope=eigene`; alle Seiten werden per Cursor nachgeladen,
  auch über 200 Fälle hinaus), als Karten mit
  Tiername/Fallnummer, Box bzw.
  Platz mit Belegung/Kapazität, nächster Aufgabe heute und
  sichtbarem „Übergabe bestätigt · Ihnen zugewiesen“. Große
  Schnellaktionen (mind. 48 px) öffnen die bestehenden Formulare
  in der Fallakte: Gewicht, Fütterung, Beobachtung (Pflege-Tab),
  Gabe dokumentieren (nur sichtbar, wenn das Backend für den
  Fall eine offene, aktuell fällige Gabe und Dokumentationsrecht
  meldet, `hasDueMedicationDose`; aktive Anordnung ohne fällige
  Gabe oder ohne Freigabe zeigt keinen Button; öffnet im
  Medikation-Tab direkt das Gabe-Formular für die früheste
  offene Fälligkeit, keine Anordnung/Korrektur durch Päppler), Station
  kontaktieren (Meldungsformular, Entscheidung anfordern möglich),
  Fallakte öffnen (dort ist auch die Vorgeschichte lesbar) und
  Ablehnung melden (mit Grund, geht an die Station zurück).
  Die Karten-Buttons folgen der persönlichen Button-Darstellung
  (Symbol / Symbol+Text / Text). Keine stationsweiten Aggregate in diesen Karten, keine
  fremden Fälle, Labor sieht diese Ansicht nicht und erhält keine
  Finder-PII. Fotos werden über den Anhänge-Tab der Fallakte
  hochgeladen (#29); diese Ansicht bleibt ohne Upload.
  Beispielverein: Demo e.V.

## Medikation und Behandlung

- Stationspersonal ordnet an, ändert, setzt ab, verabreicht und dokumentiert.
  Innen-/Außenpäppler dürfen ggf. geben, aber nichts ändern.
- Anordnung: Präparat, Dosis, Gewicht, Applikation, Intervall, Start/Ende,
  Grund; anordnende Person automatisch aus Login.
- Medikamentenliste pflegt Stationspersonal (später ausbauen).
- Gabe mit Datum/Uhrzeit; vergessen, verspätet und abgelehnt mit
  verpflichtendem Grund.
- Medikamentenbestand/Hausapotheke später.
- Korrekturen und Stornos bleiben mit Autor, Zeitpunkt und Grund im Verlauf
  sichtbar; der ursprüngliche Eintrag bleibt erhalten.
- Fallakte: Stationsleitung, Stationspersonal und Tierarzt können
  Anordnungen mit einem zeitlichen Intervall anlegen, ändern und absetzen.
  Änderungen gelten erst ab dem ausdrücklich gewählten neuen Beginn, der
  zugleich Intervallanker ist; frühere Versionen bleiben sichtbar.
  Stationspersonal kann der aktuell zugewiesenen Pflegeperson die
  Dokumentation freigeben oder entziehen. Gaben können als gegeben,
  vergessen, verspätet oder abgelehnt dokumentiert und nachvollziehbar
  korrigiert oder storniert werden. Für vergessene, verspätete und abgelehnte Gaben
  ist ein Grund erforderlich. Eine Warnung bei zeitlich nahen Gaben muss
  ausdrücklich bestätigt werden. Abgeschlossene Fälle sind nur lesbar.
  Fälligkeiten kommen aus der API und sind über einen Zeitraum auswählbar;
  die Tagesliste zeigt die Fälligkeiten des lokalen Kalendertags und berechnet
  keine eigenen Termine. Dokumentation und Korrektur bleiben Ereignisse in
  diesem append-only Verlauf. Anzeige und Eingabe verwenden
  Europe/Berlin mit Minutenpräzision; bei der Zeitumstellung doppelte
  Uhrzeiten erfordern die Auswahl von Sommer- oder Winterzeit. Bei der
  Anordnungseingabe in der Oberfläche werden nicht existente lokale Zeiten
  einmalig auf die erste gültige Berliner Minute danach verschoben; die
  Planvorschau zeigt die wirksamen Zeiten. Für Gaben und Zeitraumfelder
  bleiben nicht existente Zeiten ungültig. Speicherung und Fälligkeiten
  verwenden stabile UTC-Zeitpunkte; die Tagesliste leitet Medikationsaufgaben
  daraus ab, ohne zusätzliche wiederkehrende Aufgaben zu materialisieren.
  Offene Fälligkeiten folgen der aktuellen Fallzuweisung; bei einem
  Zuweisungswechsel verliert die vorherige Pflegeperson den Zugriff. Die neue
  Pflegeperson kann Gaben erst nach Freigabe durch Stationspersonal
  dokumentieren. Beim Offboarding wird jede offene Medikationsfälligkeit
  dieser Person in der Tagesliste ausschließlich der Stationsleitung als
  Übernahme angezeigt; abgeschlossene Gaben bleiben normale Verlaufseinträge.
  Die Fallübergabe bleibt davon getrennt und muss durch die Station bearbeitet
  werden. Beim Fallabschluss wird die Fälligkeitsliste in Tagesliste und
  Fallakte ausgeblendet; dokumentierte Gaben bleiben für weiterhin
  zugriffsberechtigte Rollen im append-only Verlauf lesbar. Fütterungs-/Wiege-Aufgaben (#163) werden aus
  Plan/Verlauf abgeleitet, nicht materialisiert.
  Finder-Daten sind nicht Teil des Tageslisten-DTO.
  Es gibt keine Dosisberechnung oder Therapieempfehlung.

## Labor und Proben

- Proben gehen von Station ans Labor und werden dort beschriftet; Päppler
  geben Proben an die Station, Station gibt sie ans Labor oder untersucht
  selbst. Ziel der Probe wird angegeben: Station oder hinterlegtes Labor.
- Labor trägt Probenannahme, Urin-/Kot-/Haut-/Blutbefunde, Parasiten,
  Fotos, PDFs und Empfehlungen ein; Befunde können auch vom
  Stationspersonal kommen.
- Labor sieht nur Proben mit Ziel Labor (ausstehend, nach Befund/
  Ablehnung noch 14 Tage lesend, danach unsichtbar) und nie Finder-
  Personendaten; das DTO ist für alle Rollen finderfrei. Die Ansicht
  zeigt je Probe den Sichtbarkeits-Grund (Station, Labor oder eigene
  Einreichung), damit Zusatzrollen nachvollziehbar sind.
- Aufgaben wie „erneute Kotprobe“ vergibt Stationspersonal; Päppler
  bestätigen Erledigung; nächster Schritt „Probe verschicken“ an
  Stationspersonal, danach Ergebnis durch Labor oder Stationspersonal.

## Zuweisung, Übergaben, Plätze

- Nur Stationspersonal/Stationsleitung weisen Innen-/Außenpäpplern zu
  (konfigurierbar). Je Fall gibt es eine verantwortliche Person und
  optional einen Platz. Zuweisung gilt sofort; Ablehnung mit Meldung
  zurück an die zuweisende Gruppe. Optional Übernahme-Anfrage an Team
  oder alle Päppler, Eintrag per Klick.
- Bei Zuweisung können Übergabe-Infos mitgegeben werden; Päppler sehen
  alles in der Akte und melden Gewicht, Futtermenge/-gabe und besondere
  Vorkommnisse zurück.
- Rückkehr auf Station/Tierarzt: Päppler melden Auffälligkeiten,
  Stationspersonal/Stationsleitung entscheiden.
- Innenplätze mit Typ Box/Gehege/Raum/Intensivplatz; Außenplätze mit Typ
  Außengehege/Winterschlafplatz/Auswilderungsplatz, ein Platz kann alles
  erfüllen. Personen pflegen selbst, Stationsleitung darf anpassen,
  Bemerkungen möglich, freie Zahl sinkt automatisch, keine Überbuchung.
  Urlaubszeit/Einschränkungen später.
- Umgesetzt als Grundlage (#32, ohne Fall-Zuweisung): Plätze mit
  Innen-/Außen-Kennzeichnung, mehreren Zwecken, Notizen und Kapazität;
  eigene Plätze pflegt die Person selbst, die Stationsleitung sieht und
  passt alle Plätze des Vereins an (inklusive Stationsplätzen ohne
  Person), Labor erhält keine Platzdaten. Die freie Zahl ist immer
  Kapazität minus Belegung; Belegung wird transaktionssicher gezählt
  (keine Überbuchung, auch nicht parallel), Deaktivieren statt Löschen.
  Platzanlage vereinfacht (#184): Außenpäppler nur Außenplatz mit
  Gehege (Standard) plus optional Auswilderung/Winterschlaf,
  Innenpäppler nur Innenplatz mit Box/Gehege, Mehrfachrollen wählen die Art;
  Stationsplätze behalten alle Zwecke. Name ist persönlich und
  optional, unzulässige Kombinationen lehnt die API mit 422 ab,
  Legacy-Zwecke bleiben unverändert erhalten. Station/Leitung sehen
  je Päppler die Anzahl der Innen-/Außenplätze sowie deren Kapazität
  gesamt, frei und belegt; Labor keine
  Platzsicht. Anlage/Bearbeitung als Overlay, mobil Vollbild.
  Team- und Platzkarten (#166): Teamkarten mit Avatar, Mitgliederzahl,
  Leitung/Stellvertretung (fett) und Kapazitätsbalken Innen/Außen aus
  echten Zahlen (Team-Summen nur mit `places.view_all`, je Mitglied nur
  eigene mit `places.view_own` oder alle mit `places.view_all`; Labor/Tierarzt erhalten keine
  Platz-Zahlen), Mitglieder ohne aktives Team nur für Leitung/Admin
  sichtbar, Team-/Personensuche. Platzkarten mit Status-Chip
  Frei/Voll belegt/Deaktiviert und Kapazitätsbalken, Filter Ort
  (Innen/Außen), Team und „Nur freie Plätze“; dieselben
  Kapazitätszahlen wie Backend/Zuweisung, keine erfundenen Werte.
  Auf der Übersicht (#243/#248) stehen nur mit `places.view_summary`
  (Admin/Stationsleitung/Stationspersonal) drei kompakte Karten Innenpäppler-, Außenpäppler-
  und Stationsplätze mit frei/belegt, Kapazität und Balken, nur als
  Aggregate ohne Personen- oder Finder-Daten; deaktivierte Plätze
  sowie Plätze inaktiver Personen/Stationen zählen nicht.
  Persönliche Plätze zählen nur mit passender Päppler-Rolle der
  Person (Innenplatz nur mit Innenpäppler-, Außenplatz nur mit
  Außenpäppler-Rolle); eigene Plätze von Admin, Stationsleitung
  oder Stationspersonal ohne diese Rolle sind keine
  Päppler-Kapazität und zählen in keiner der drei Karten.
  Päppler (nur `places.view_own`) und
  Labor/Tierarzt erhalten keine Vereins-Summen; Stationspersonal
  sieht nur diese Aggregate, nicht alle einzelnen Plätze
  (`places.view_all` bleibt Admin/Stationsleitung)
  (serverseitig geprüft, Endpoint-Test
  `tests/places-overview-endpoint.php`). „Plätze ansehen“ führt zur Plätze-Ansicht.
  In der Zuweisungs-Auswahl stehen Name, Art, Zweck, interne
  Kennung sowie freie Kapazität/Belegung, damit gleiche persönliche
  Namen sicher unterscheidbar bleiben.
  Die Zuweisung von Fällen zu Personen und Plätzen erfolgt in der
  Fallakte (#33): Stationsleitung/-personal wählen verantwortliche
  Person, optional einen freien Platz der Station und eine
  Übergabe-Info; eigene Plätze sind nur mit passender
  Innen-/Außen-Rolle der Zielperson wählbar (serverseitig erzwungen,
  Stationsplätze ohne Person bleiben Stationsphase). Die
  Zuweisung ist sofort wirksam, Übergabe und
  Entzug sind möglich. Die zugewiesene Person kann mit Pflicht-Grund
  ablehnen; der Fall wird unzugeordnet, der Platz frei, und die
  Ablehnung ist für die Station in Fallliste und Zuweisungs-Historie
  der Fallakte sichtbar (kein Mail-/Push-Versand). Parallele
  Änderungen werden per Versionsprüfung mit Konfliktmeldung
  abgefangen statt still überschrieben. Die Übergabe-Info ist im
  Formular vorbelegt und kann bei gleicher Zuweisung geändert oder
  geleert werden; das aktualisiert dieselbe Zuweisung ohne neuen
  Historien-Eintrag und ohne Platzwechsel.
  Zieltyp zuerst (#204): Innenpäppler, Außenpäppler, Station oder
  Tierarzt wählen, darunter nur passende Ziele. Winterschlaf ist
  kein Zieltyp, sondern ein Zweck eines Außenplatzes.
  Die Person wird über ein Dropdown mit Filter gewählt
  (auch bei 50–100 Personen): Eingabe filtert nach Name/Team,
  optional zusätzlich nach Team, Einträge zeigen frei/gesamt,
  meiste freie Plätze zuerst, Pfeiltasten + Eingabe wählen,
  Escape schließt nur das Dropdown. Personen ohne
  freien passenden Platz sind standardmäßig ausgeblendet
  („Volle anzeigen“ blendet sie deaktiviert ein; die aktuell
  zugewiesene Person bleibt sichtbar). Infos zur gewählten Person
  (Teams, Rollen, Plätze frei/belegt/gesamt, Zwecke) sind
  aufklappbar; eine Adresse wird für Mitglieder nicht geführt.
  Welcher konkrete Platz belegt wird, ist bei der Zuweisung
  egal: Es gibt keinen Platzwahl-Schritt, nur die Anzahl zählt –
  der Server belegt transaktionssicher einen freien eigenen
  Platz der passenden Art (keine Überbuchung), bei gleicher
  Person bleibt ihr Platz. Welcher Platz es ist, ist eine
  optionale Einstellung der Person, nicht der Zuweisung. Innen-/Außenplätze sind
  strikt getrennt; ein Winterschlafplatz zählt wie jeder
  andere Außenplatz beim Außenpäppler. Die Phase folgt dem
  Zieltyp. Station-Zuweisung erfolgt ohne
  Einzelperson (kein Platzhalter-User), optional mit Stationsplatz,
  und erscheint so in Akte, Liste, Tagesliste, Filter und Verlauf.
  Sie ändert die Fallstation nicht: Aufnahme und Fallnummer-Kürzel
  bleiben an der ursprünglichen Station, die Zielstation steht nur
  in der Zuweisung (in der Liste als verantwortliche Stelle).
  Tierärzte stehen in einem vereinsbezogenen Verzeichnis
  (durchsuchbar nach Name/Praxis/Ort, Neuanlage direkt im Dialog
  mit Duplikat-Schutz); ein Tierarzt-Kontakt ist kein Benutzer und
  erhält keine Einladung/Rechte, ein Tierarzt-Benutzer bleibt
  getrennt wählbar. Finder-PII geht nie an Labor/Tierarzt-Ansichten.
  Alle Buttons der Zuweisung folgen der persönlichen
  Button-Darstellung (nur Symbol / Symbol und Text / nur Text),
  auch Speichern und Abbrechen; Abbrechen ist leicht rot,
  die Aktionszeile rechtsbündig.
  Sichtbarkeit ist verifiziert (#18, nur Demo e.V.): Zugewiesene
  Päppler sehen den Fall in Liste, Detail und Verlauf inkl.
  Finder-Daten; nicht zugewiesene erhalten ihn nirgends (Detail und
  Verlauf 404). Nach Übergabe, Entzug und Fallabschluss endet der
  Päppler-Zugriff sofort, Verlaufseinträge bleiben attribuiert.
  Labor allein erhält keine Fallliste (403), kein Detail und keinen
  Verlauf (404) und sieht Proben nur im finderfreien Labor-DTO;
  Labor+Päppler erhält Fallzugriff nur über die Zuweisung, das
  Labor-DTO bleibt finderfrei. Tierarzt liest Liste, Akte und
  Verlauf ohne Finder-/Kontaktdaten. Fremde Vereine/Fälle bleiben
  überall 404 bzw. leer.

## Schichtkalender

- Schichten sind für alle Rollen sichtbar; editieren (anlegen, ändern,
  Person eintragen) dürfen Admin, Stationsleitung und Stationspersonal.
  Je Station und Tag werden Schichten mit Start-/Endzeit (Berliner
  Ortszeit), Person (Default: man selbst) und optionalen Bemerkungen
  eingerichtet; Bezeichnung und Kapazität sind keine Eingabefelder.
  Jeder Eintrag hat genau eine Person; weitere Personen bekommen
  einen eigenen Eintrag, auch zur gleichen Zeit an derselben Station.
  Eine Vertretung gibt es nicht: die Person wird im Formular geändert.
  Neu angelegte oder geänderte Schichten dürfen nicht bereits beendet
  sein; der Server prüft das gegen die Berliner Ortszeit.
- Das Detail einer Schicht ist eine reine Ansicht (Zeit, Station,
  Person, Bemerkungen) mit Bearbeiten-, Löschen- und
  Aktivieren-Buttons rechtsbündig (Löschen mit Bestätigung,
  deaktiviert die Schicht; eine deaktivierte Schicht lässt sich
  dort wieder aktivieren). Geändert wird nur
  im Formular, dort auch die eine Person (eintragen, wechseln oder
  entfernen). Buttons im Detail und Formular stehen rechtsbündig
  und folgen der persönlichen Button-Darstellung.
- Mehr als eine Person je Eintrag und Doppelbelegung derselben
  Person werden auch bei parallelen Anfragen verhindert. Beendete
  oder deaktivierte Schichten lassen keine Änderungen zu.
  Schichtänderungen und Personen-Einträge/-Entfernungen werden mit
  Autor und Zeitpunkt im Audit-Log protokolliert. Beendete
  Teilnahmen bleiben als Historie erhalten.
- Der Schichtplan ist ein Wochenkalender (Montag bis Sonntag) mit
  Zeitachse und Schichtblöcken (Person, Zeit, Station).
  Übernacht-Schichten stehen am Folgetag zusätzlich als Fortsetzung
  (00:00 Uhr bis Ende), auch vom Sonntag vor der gezeigten Woche auf
  den Montag. Ob eine Lücke vorliegt, entscheidet allein der Bedarf
  (siehe unten), nicht eine fehlende Schicht. Mit Zurück/Weiter/Heute geht es wochenweise
  (optional tagesweise in der Tagesansicht) auch in ältere Wochen;
  geladen wird nur das sichtbare Fenster plus beide Randtage für
  Übernacht-Schichten. Filter nach Station, Person und „nur Lücken“
  (Besetzung unter dem Min-Bedarf) grenzen den Kalender ein. Schichten an einer
  deaktivierten Station bleiben sichtbar (Station im Filter als
  „deaktiviert“ gekennzeichnet), sind aber keine offene Lücke und
  kein Anlageziel. Beim Vereinswechsel werden die Daten des alten
  Vereins ausgeblendet, bis der neue Stand geladen ist; Filter und
  offene Formulare werden zurückgesetzt. Auf dem Smartphone wird die
  Woche als kompakte Tagesliste mit großen Touch-Zielen gezeigt, der
  Tag behält die Zeitachse. In der Tagesansicht ist der gewählte Tag
  oben markiert und wird über der Zeitachse nicht noch einmal als
  Tageskopf wiederholt. Alle Zeiten sind Europe/Berlin, Formate de-DE.
  Zeitumstellungstage haben 23/25 Stunden: Schicht- und
  Bedarfsintervalle werden als echte Zeitpunkte gerechnet (doppelte
  Stunde zählt als Winterzeit, nicht existierende wird eine Stunde
  vorgeschoben); „nur Lücken“ und die Heute-Einfärbung aktualisieren
  sich bei offener Seite laufend.
- Anlegen und Bearbeiten laufen über das Formular-Overlay bzw. die
  Formularseite auf dem Smartphone (Muster aus #176); Klick auf einen
  Tag oder eine freie Zeit wählt Tag und Beginn vor. Die Zeitachse ist
  auch per Tastatur bedienbar: Tagesspur fokussieren, Startzeit mit
  Pfeil auf/ab wählen (sichtbarer Cursor), Eingabe legt dort eine
  Schicht an; der Wochenbereich ist als Scrollregion fokussierbar.
  Beim Anlegen sind mehrere Tage der gezeigten Woche und optional
  eine Person wählbar – ohne Wiederholung erzeugt das unabhängige
  Einzelschichten. Zusätzlich ist eine tägliche oder wöchentliche
  Serie (Wochentage wählbar) ab Startdatum bis Enddatum möglich;
  Bearbeiten und Löschen fragen dann nach dem Geltungsbereich (nur
  dieser Termin, alle Termine oder dieser und alle folgenden ab dem
  angeklickten Tag), vergangene und deaktivierte Termine bleiben
  Historie. Schichttausch und iCal gibt es nicht. Validierung ist im Formular sichtbar: Ende gleich
  Beginn, bereits beendete Schicht und Doppelbelegung der gewählten
  Person (auch Übernacht vom Vortag) werden vor dem Speichern
  gezeigt und serverseitig in der Schreibtransaktion erzwungen,
  damit parallele Anfragen keinen Konflikt durchlassen. Nach dem
  Speichern oder Abbrechen geht es zurück in dieselbe Woche mit
  denselben Filtern. Rollen und aktive Mitgliedschaften werden
  serverseitig geprüft; fremde Vereine und Stationen bleiben
  verborgen.

- Bedarf (#211): Admin und Stationsleitung legen je Station ein
  Wochen-Template fest (je Wochentag bis zu zwölf Zeitfenster mit
  Min.- und Max.-Personenzahl, z. B. Mo–Fr 16–19 Uhr min/max 3,
  Sa–So min/max 2). Ein Fenster kann dabei für beliebig viele
  Wochentage auf einmal angelegt werden (Wochentage frei wählbar,
  gespeichert wird je Tag eine Zeile, alle Tage atomar oder keiner).
  Jedes Fenster hat einen Geltungszeitraum mit Beginn-Datum und
  Enddatum neben Beginn/Ende (Uhrzeit); das Enddatum ist beim
  Anlegen standardmäßig heute (Beginn ebenfalls), für längere
  Geltung wird es weiter gesetzt, ein leeres Datum bedeutet ohne
  Begrenzung (Bestand ohne Daten gilt weiter für alle Wochen).
  Wirksam ist ein Fenster nur an Tagen im Zeitraum (der Starttag
  zählt, ein Übernacht-Fenster gehört zu seinem Starttag);
  abgelaufene Fenster erzeugen keine Lücke mehr und blockieren
  keinen Nachfolger (Überlappung und Zwölf-Fenster-Grenze zählen
  nur echte gemeinsame Starttage bzw. gleichzeitig wirksame
  Fenster, nicht bloß sich überschneidende Zeiträume; ein
  Übernacht-Spill über eine Periodengrenze zählt dabei mit, ein
  nur im Sommer gültiges Fenster scheitert nicht an einer
  Umstellungs-Kollision außerhalb seines Zeitraums). Ein Fenster,
  dessen Wochentag im Geltungszeitraum gar nicht vorkommt (z. B.
  Freitag bei Beginn = Ende = Mittwoch), wird mit deutscher
  Meldung abgelehnt statt nie wirksam gespeichert. Der
  Jahresbereich 2000–2100 gilt nur für Bedarfs-Daten (Override-Tage
  und Template-Geltung); der Schichtkalender selbst ist nicht
  begrenzt, Wochen am Jahresrand und Bestandsschichten außerhalb
  bleiben lesbar (nur die Override-Abfrage wird geklemmt). Der heutige Tag ist im Kalender eingefärbt (kein
  Heute-Badge mehr). Für einzelne Tage kann die
  Leitung den Bedarf abweichend festlegen – der Tag wird dafür im
  Kalender an der Bedarfszeile des Tages gewählt („Tag anpassen“),
  es gibt keinen Override-Modus mit Datumsfeld im Template-Formular
  (Tages-Override: mehr/weniger Personen, andere Zeiten oder gar
  kein Fenster); ein Override ersetzt das Template für diesen Tag
  und diese Station vollständig und ist als „angepasst für diesen
  Tag“ erkennbar. „Auf Template zurücksetzen“ stellt den Standard
  wieder her. Kein Fenster heißt neutral „Bedarf nicht festgelegt“
  und ist keine Lücke; ausdrücklich min 0 / max 0 heißt „Kein
  Bedarf“ (keiner gebraucht) und zeigt nie Lücken. Eine Lücke gibt
  es nur, wenn die Besetzung im Zeitfenster unter Min liegt
  (fehlende Personen und fehlende Zeit werden segmentweise ehrlich
  angezeigt, auch bei Teilabdeckung); zwischen Min und Max ist der
  Bedarf gedeckt, über Max wird als „über Max“ gekennzeichnet, aber
  nicht blockiert. Nur aktive Schichten an aktiver Station mit
  aktiven Personen zählen zur Besetzung. Überlappende Bedarfsfenster
  derselben Station lehnt der Server mit deutscher Meldung ab
  (keine doppelte Zählung, auch nicht über Mitternacht, zwischen
  Template und Override oder an Zeitumstellungssonntagen, an denen
  ein Übernacht-Fenster wirksam länger/kürzer läuft als seine
  Wandzeiten); ein Tages-Override-Fenster ohne wirksame Dauer am
  Frühjahrs-Umstellungstag (z. B. 02:30–03:00 in der nicht
  existierenden Stunde) wird abgelehnt statt wirkungslos
  gespeichert. Min ≤ Max und gültige Zeiten prüft der
  Server (422). Bedarf pflegen dürfen nur Admin und Stationsleitung
  (serverseitig, sonst 403), sehen dürfen ihn alle Rollen wie den
  Schichtplan; Änderungen stehen mit Autor, Zeitpunkt und alt/neu
  im Audit-Log, fremde Vereine/Stationen bleiben 404. Parallele
  Demand-Schreibvorgänge sind je Verein über die Vereinszeile
  serialisiert; ein vereinsübergreifender Deadlock wird begrenzt
  wiederholt statt als Fehler zu enden. Bestehende
  Schichten bleiben unverändert; aus ihnen wird kein Bedarf
  abgeleitet.

## Geräte, Etiketten, Branding

- Web-App für private Handys, Stations-Tablet, PC und Drucker;
  Android/iPhone/Windows. Online zuerst, Offline später, schneller
  Nutzerwechsel mit/ohne PIN später.
- Boxen-Etikett: Fallnummer, Name, Box/Platz, Aufnahme, aktuelles
  Gewicht (letzter wirksamer Gewichtseintrag, sonst Aufnahmegewicht),
  Zustand und temporäre Warnung/Hinweise nur aus echten Feldern sowie
  QR-Code zur Akte. Das Boxenetikett wird nur über die Schnellaktion
  im Kartenkopf geöffnet; Felder und Druckvorschau öffnen
  als Overlay und lassen sich mit bis zu acht Exemplaren ausgeben;
  wählbar sind Groß
  (94 × 62 mm) und Kompakt (62 × 42 mm), die Größe wirkt auf Vorschau
  und Druckausgabe; die physischen Maße bleiben fest, zu langer Inhalt
  wird in Vorschau und Druck sichtbar mit Auslassungszeichen gekürzt.
  Name und Warnung/Hinweise werden temporär
  eingegeben und nicht gespeichert; der QR-Code enthält nur Fall- und
  Vereinsreferenz. Beim Öffnen prüft die Fallakte Login und Fallrechte
  erneut serverseitig. Das Probenetikett wird aus der Laboransicht als
  Druckvorschau in denselben Größen erzeugt und enthält Probenkennung,
  Fallnummer, Probenart, vorhandene Entnahme-/Annahmezeit sowie Station
  und Verein. Sein QR-Code enthält nur die Proben- und Vereinsreferenz;
  Finder-, Kontakt- und Befunddaten werden nicht eingebettet und der
  Zugriff wird beim Öffnen serverseitig erneut geprüft. Schlägt die
  QR-Erstellung fehl oder dauert sie zu lange, zeigen beide Vorschauen
  einen deutschen Fehler mit „QR-Code erneut erstellen“ statt endlos
  zu laden; Druck bleibt bis zum QR-Code mit sichtbarem Grund gesperrt.
  Ein Drucker wird weder erkannt noch als Status behauptet.
- Vereinsbranding für alle Stationen; Admin richtet Verein, Stationen
  und Branding ein. Produktname HogCare, Titel durch Admin anpassbar,
  HogCare-Basis bleibt erkennbar. Logo darf verwendet werden; Upload und
  automatische Farberkennung/Farbvorschlag später, anfangs Logo im Ordner.
- Umgesetzt (Grundlage, Issue #37): Vereinsname, Produktname, Titel,
  Untertitel, Logo und Farben stehen zentral in
  `public/branding/branding.json` plus Logo-Datei in `public/branding/`
  (Anleitung dort in `README.md`), Demo-Werte: Demo e.V. Die App lädt
  die Werte zur Laufzeit (Login, Sidebar, Browser-Titel, Theme-Farben
  als CSS-Variablen), die Health-API liest dieselbe Datei; ungültige
  oder fehlende Werte fallen auf die Demo-Werte zurück. Ein Fork ändert
  nur diesen Ordner, ohne Codeeingriff oder neuen Build.
- Admin-UI (Issue #15): Ein Admin (`branding.manage`, nur Admin)
  ändert in der Verwaltung Vereinsname (`tenants.name`) und die
  vorhandenen Branding-Werte (Produktname, Titel, Untertitel,
  Logo-Pfad ohne Upload, fünf Theme-Farben) je Verein serverseitig
  (`api/branding.php`, Tabelle `tenant_branding`, Migration 031).
  Validierung deutsch inkl. HogCare-Pflicht und Kontrast-Gate,
  Audit `branding.updated` nur mit Feldnamen, Labor/Päppler/
  Stationsleitung 403, fremder Verein 404. Nach Login gewinnt ein
  gespeichertes Tenant-Branding aus `api/me.php` über die statische Datei;
  ohne Zeile liefert der Server `null` und die statische
  `branding.json` bleibt wirksam (keine Demo-Werte darüber). Das
  Formular ist dann mit den wirksamen statischen Werten vorbefüllt
  (Vereinsname aus den Vereinsdaten, Titel bei Bedarf daraus
  abgeleitet) und benennt das ehrlich; erst Speichern legt die Zeile
  an. Nach Logout/Vereinswechsel gilt wieder das statische Branding.
  Vereinsname bis 160 Zeichen (wie `tenants.name`), Untertitel darf
  leer bleiben, Audit nur bei echter Änderung. Kein Logo-Upload,
  keine Farberkennung, keine neue Vereinsanlage.

- Icon-Buttons, Versuchsscheibe (Issue #180): Persönliche Einstellung
  „Button-Darstellung“ auf der Einstellungsseite – nur Symbol
  (Default), Symbol und Text oder nur Text. Serverseitig je Nutzer
  gespeichert (`users.button_display_mode`, Migration 035,
  `api/me.php`), sofort wirksam, überlebt die Anmeldung, andere
  Nutzer bleiben unverändert; keine Rechteänderung. Umgestellt sind
  die Kontakt-Dialoge (bekannte Kontakte, Issue #177: Neuanlage,
  Auswählen, Abbrechen und auch Speichern folgen der Einstellung
  (Entscheidung 2026-12-29: im Nur-Symbol-Modus zeigt auch
  Speichern nur das Symbol, aria-label/Tooltip tragen den Text);
  im Neuanlage-Formular gibt es
  keinen Zurück-zur-Suche-Button, die Aktionszeile bleibt kompakt
  in einer Reihe, Nur-Symbol quadratisch), die Fallliste (Filter
  zurücksetzen, Fall öffnen, Weitere Fälle laden) und die Fallakte
  (Zurück zur Liste mit Listen-Symbol,
  vorherige/nächste Akte in der aktuellen Falllistenreihenfolge über
  Pfeile – an den Listenenden deaktiviert, nur sichtbare Fälle,
  Listenkontext bleibt erhalten; aus der Tagesliste geöffnet sind
  die Pfeile deaktiviert, weil deren Bereiche keine gemeinsame
  Aktenreihenfolge haben –, Fall erneut laden,
  Schnellaktionen Gewicht/Fütterung/Medikation/Boxenetikett/Druck,
  Zuweisung (nur Stationsleitung/Stationspersonal/Admin),
  Auffälligkeit melden (Admin/Stationsleitung/Stationspersonal
  sowie zugewiesene Innen-/Außenpäppler), Fallakte öffnen,
  Entscheiden und Meldung zurückziehen in den Meldungen sowie
  Details anzeigen/ausblenden, Korrigieren, Wiederherstellen
  und Ungültig markieren im Verlauf;
  Drucken nur dort, nicht doppelt über dem Titel, Auffälligkeit
  melden zusätzlich oben im Meldungs-Abschnitt der Übersicht
  statt unter der Meldungsliste)
  über die zentrale Komponente `src/IconButton.tsx` mit eigenen
  SVG-Symbolen (keine Emoji, keine externe Bibliothek).
  `aria-label` und Tooltip tragen immer die volle deutsche
  Bezeichnung, Touch-Ziele mindestens 44×44 px, sichtbarer Fokus.
  Ausnahme: Primäre Aktionen (Neuen Fall aufnehmen, Etiketten
  drucken, Auffälligkeit melden) und kritische Aktionen
  (Entwurf behalten/verwerfen, Entscheiden, Meldung
  zurückziehen, Wiederherstellen, Ungültig markieren)
  zeigen immer Text, damit Hauptweg und Folgen nie nur an einem
  Symbol hängen. In der Fallaufnahme stehen „Fall aufnehmen“ und
  „Abbrechen“ nebeneinander rechts und folgen der Einstellung. Weitere Bereiche folgen erst nach Auswertung der
  Versuchsscheibe.

## Datenschutz, Auth, Export, Statistik

- Finder-Daten liegen getrennt vom Fall (`case_finder_details`) in einem
  eigenen DTO: sichtbar nur für Stationsleitung, Stationspersonal und
  zugeteilte Päpplerinnen/Päppler ohne Labor-Rolle. Eine
  Mitgliedschaft mit Labor-Rolle erhält Finder-/Kontakt-PII nie,
  auch nicht über Zusatz-, eigene oder Admin-Rolle. Fremde oder
  nicht zugängliche Fälle antworten mit 404. Aufbewahrung durch Admin
  konfigurierbar, Default 2 Jahre. Die Retention-Ansicht (nur
  `privacy.retention`, Demo e.V.) zeigt löschfähige Finder-/Kontaktgruppen
  aktenübergreifend; erst nach ausdrücklicher Bestätigung löscht der Server
  unter Sperre und erneuter Prüfung Kontaktzeilen endgültig und anonymisiert
  Finder-Name, Fundort, Kontakt und Überbringer (anonymisierte Hülle bleibt,
  Migration 029); strukturierte Kontakt-/Überbringer-Zeilen (Migration
  033) werden als eigene Gruppen verarbeitet und unabhängig von
  der Finder-Gruppe bereinigt, wenn ihre Gruppe löschfähig ist
  oder die Zeile keinen starken Schlüssel hat und ihre Akte
  abgelaufen ist; blockierte Gruppen mit starkem Schlüssel
  (offene/nicht abgelaufene Zweitakte) bleiben erhalten.
  Die Löschung ist je Verein explizit zu aktivieren
  (`deletion_enabled`, Standard aus; nur Demo e.V. aktiviert), sonst
  kein Button und Server 409. Offene Akten, laufende Fristen und mehrdeutige Gruppen
  blockieren; Fallakten, Verlauf und Audit-Historie bleiben bestehen, das
  Audit enthält nur Zählwerte. Weder Aufnahme-Replay noch Demo-Seed stellen per Retention gelöschte Kontakt- oder anonymisierte Finder-Daten wieder her (Tombstone bzw. `anonymized_at`).
- Finder können optional E-Mail abgeben und später Status-Infos erhalten.
- Behördliche Vorgaben werden nachgeliefert und müssen eingearbeitet werden.
- Export/Löschen/Anonymisieren nur Stationsleitung; Vier-Augen optional
  durch Admin aktivierbar, Default aus.
- Login per E-Mail-Account und Google; 2FA möglich; weitere Anbieter
  einrichtbar. Vor Passwort-Reset und Dokumenten-Upload sind
  Mail-Versand bzw. Storage außerhalb des Webroots zu klären.
- Statistiken Pflicht: Aufnahmen pro Monat/Jahr, Verweildauer,
  Auswilderungsquote, Todesursachen, Diagnosen Häufigkeit/Zeit, Kosten,
  ehrenamtliche Stunden, Operationen, Medikamente.
- Statistik (Issue #39, API aus PR #126 plus UI): Die Statistik-Ansicht
  (nur mit Recht `statistics.view`) bietet Zeitraum-Filter mit
  Vorauswahl (laufendes/letztes Jahr, letzte 30 Tage) und
  Station-Filter (alle Stationen oder eine Station) und zeigt
  Aufnahmen, Abschlüsse/Auswilderungsquote, Verweildauer, Diagnosen,
  Medikamente und Kosten mit Lade-, Leer- und Fehlerzustand.
  Fehlende Datenbasis erscheint als „keine Daten/unbekannt“, nie als
  echte 0. Grundlage ist die Statistik-API:
  `GET api/statistics.php?tenantId=&stationId=&from=&to=` liefert
  Aggregate je Verein/Station/Zeitraum (Europe/Berlin, beide Daten
  inklusiv): Aufnahmen je Monat/Station, Abschlüsse/Auswilderungsquote,
  Verweildauer abgeschlossener Fälle, wirksame Diagnosen (nur
  Katalog-Label, kein Freitext), Diagnosen-Häufigkeit je Monat
  (unterschiedliche Fälle je Monat/Diagnose, Monate ohne
  Katalog-Diagnose fehlen statt 0) und wirksame Medikations-Gaben.
  Sichtbarkeit je Verein in der Berechtigungsmatrix einstellbar
  (Issue #160/#259): Default nur Admin und Stationsleitung, Admin
  behält immer Zugriff; ein Admin stellt „Statistik sehen“ je
  Rolle in der Matrix ein, Reset stellt den Default wieder her,
  Änderung auditiert mit alter/neuer Rollenliste. Navigation (Sidebar, mobile Navigation
  inkl. gespeicherter Reihenfolge) und API folgen derselben
  serverseitigen Berechtigung; ohne konfigurierte Rolle 403 und
  deutsche Keine-Berechtigung-Ansicht, fremde Vereine/Stationen
  404. Auch freigeschaltetes Labor erhält nie Finder-/Kontakt-PII,
  Export-Rechte werden nicht erweitert. Persistenz in
  `tenant_statistics_settings` (Migration 034, keine Zeile =
  Default), geschrieben nur noch über die Matrix. Keine Finder-Personendaten in der Statistik. Kosten werden noch nicht erfasst und als
  `not_captured` mit `value: null` ausgewiesen, nie als 0; nicht
  berechenbare Werte sind ebenfalls `null`. Beispielverein: Demo e.V.
- Bekannte Kontakte (Issue #177, Beispielverein Demo e.V.): Beim
  Hinzufügen von Kontakt/Überbringer in der Aufnahme (keine separate
  Kontaktperson mehr unten im Aufnahmeformular, sie bleibt in der
  Fallakte pflegbar) zuerst bekannte
  Kontakte des eigenen Vereins suchen (Name/Telefon/E-Mail/Ort,
  kompakte Anzeige) und auswählen; Neuanlage erst bei keinem Treffer
  oder ausdrücklicher Wahl, mit Duplikat-Hinweis (gleicher Name plus
  Telefon/E-Mail/Adresse) und Auswahl des Bestands statt stillem
  zweiten Datensatz, kein automatisches Zusammenführen. Schlanke
  vereinsbezogene Liste `known_contacts` (Migration 037, Bestand aus
  Fall-Kontakten dedupliziert übernommen), kein CRM. Semantik:
  Snapshot je Fall plus Referenz `known_contact_id` – Auswahl kopiert
  die Angaben in den Fall, Bearbeiten im Fall ändert nur den
  Fall-Snapshot (Referenz wird gelöst), der gemeinsame Kontakt wird
  dadurch nicht geändert und historische Akten werden nicht still
  verfälscht. Nur `finder.view` (Admin/Stationsleitung/-personal)
  darf suchen/anlegen; Labor/Tierarzt 403 ohne Trefferzahlen,
  fremde Vereine 404, Audit ohne PII-Werte. Auch in der Fallakte
  erhalten Rollen mit `finder.view` die vereinsweite Suche.
  Zugewiesene Päppler bekommen keine Vereinsliste, sondern nur die
  an ihrem Fall verknüpften Kontakte
  (`GET known-contacts.php?caseId=`); die Suche (`q` auf
  Name/Telefon/E-Mail/Ort) filtert auch dort. Sie dürfen keine
  fremde Referenz setzen. Retention löscht
  bekannte Kontakte erst ohne verbleibende Fall-Referenz.
- Audit-Log (Issue #20): Lese-UI in der Verwaltung nur mit Recht
  `audit.view` (Admin/Stationsleitung) auf der Audit-Lese-API
  `GET api/audit.php?tenantId=&from=&to=&action=&entityType=&entityId=&actorUserId=&limit=&cursor=`
  liefert Audit-Ereignisse des eigenen Vereins, neueste zuerst, mit
  Keyset-Pagination. Nur mit Recht `audit.view`
  (Stationsleitung/Admin), Labor und andere Rollen erhalten 403,
  fremde Vereine 404. Datumsfilter (`from`/`to`, inklusiv) wirken
  auf Berliner Tage, intern nach UTC umgerechnet. Metadaten
  werden allowlist-sicher ausgegeben, keine Finder-Personendaten,
  keine Secrets/Tokens. Die UI bietet Filter Aktion/Zeitraum/
  Objekttyp/Objekt-ID/Akteur-ID (kein Stationsfilter, API gibt
  keinen her), Cursor-Pagination (Weiter/Zurück) sowie Lade-/Leer-/
  Fehlerzustand und zeigt nur DTO-Felder. Kein Rollback.
  Beispielverein: Demo e.V.
- Exporte Pflicht: PDF-Fallakte, CSV/Excel, Jahresbericht, Förderantrag,
  Behördenmeldung nach gesetzlichen Vorgaben. Vollständiger Datenexport
  später, Import später.
- Umgesetzt (CSV-Slice, Issue #40): Fall-Export als CSV über
  `api/export.php` (Beispielverein Demo e.V.), nur mit Recht
  `export.run` (Stationsleitung/Admin), serverseitig geprüft, fremde
  Vereine/Stationen antworten mit 404, Labor erhält 403. Filter:
  Station und Aufnahme-Zeitraum (`from`/`to`, Europe/Berlin, inklusiv).
  Standard-Spalten ohne Finder-Daten; Finder-Spalten nur ausdrücklich
  (`includeFinder=1`) und nur mit `finder.view`. Jeder Export wird im
  Audit-Log vermerkt (ohne Personendaten). UTF-8 mit BOM, Semikolon,
  Formel-Präfixe werden neutralisiert. Die Export-UI in der
  Verwaltung (nur mit `export.run` sichtbar, Server bleibt maßgeblich)
  bietet Zeitraum-/Station-Filter und CSV-Download mit Lade-/Leer-/
  Fehlerzustand; Finder-Spalten nur als ausdrückliches Opt-in mit
  Warnhinweis und Bestätigung, Standard ohne Finder-PII. PDF/Excel
  folgen.
- Hilfebereich mit Videos und Einführungs-Guide später; Kontaktformular
  später; KI-Assistent ggf. später.

## Anmeldung (Auth-Grundlage)

- E-Mail/Passwort-Login, Logout und Sitzungsprüfung sind umgesetzt.
  Eine Identität kann Mitglied in mehreren Vereinen sein; die
  Mitgliedschaft trägt vorläufig `admin` oder `member`, die feine
  Rollenmatrix folgt in Issue #16.
- Sessions sind serverseitig widerrufbar (14 Tage absolut, 48 Stunden
  Inaktivität). Deaktivierte Personen oder Mitgliedschaften verlieren
  den Zugriff sofort, auch mit noch gültigem Cookie.
- Läuft eine Sitzung während der Nutzung ab oder wird sie widerrufen,
  erkennt die App das API-401 zentral und kehrt mit Hinweis zur
  Anmeldung zurück, statt in der angemeldeten Ansicht lokale Fehler
  wie „Bitte melden Sie sich an.“ zu zeigen. Falsche Zugangsdaten,
  Token-Fehler und gültige Sitzungen ohne Verein bleiben davon
  unberührt.
- Kein öffentliches Registrieren und kein Demo-Passwort: Der erste
  Admin wird per CLI-Bootstrap angelegt (siehe Setup-Doku).
  Google-Login, Einladungen, Passwort-Reset und 2FA folgen.


## App-Shell, Rollen und Teams (Grundlage, Issues #15–#17)

- Nach dem Login zeigt HogCare eine App-Shell wie in den Konzeptbildern:
  Sidebar auf PC/Tablet, Bottom-Navigation auf dem Handy, Ansichten
  Übersicht, Tagesliste, Fälle, Teams und Verwaltung (rollenabhängig sichtbar).
  Die aktive Hauptansicht steht als `#view=<key>` im URL-Hash und
  wird beim Reload wiederhergestellt (ohne neuen History-Eintrag;
  Rechte prüft weiter das Backend, eine nicht berechtigte Ansicht
  fällt auf die Übersicht zurück).
- Seitenmenü einklappen (Issue #183): Auf PC/Tablet lässt sich die
  Sidebar per Panel-Symbol in der Fußzeile rechts neben Name/Rolle
  (eingeklappt zentriert unten; Rechteck mit Seitenleiste und Pfeil,
  ohne sichtbaren Text, deutsches `aria-label`/Tooltip) auf nur Symbole
  einklappen; Inhalt wird
  breiter, Branding reduziert sich aufs Logo, jeder Eintrag behält
  Tooltip und `aria-label`, der aktive Bereich bleibt hervorgehoben.
  Der Zustand ist eine persönliche Einstellung je Nutzer
  (serverseitig, geräteübergreifend, Default ausgeklappt, Migration
  036) und ändert keine Sichtbarkeiten/Rechte. Bei niedrigen
  Viewports bleiben Branding und Fußzeile mit dem Panel-Symbol immer
  sichtbar; nur die Navigation scrollt vertikal. Auf dem Handy bleibt
  die Bottom-Navigation unverändert.
- Stationen haben ein Kürzel für Fallnummern (Demo-Station: `DEMO`).
- Stationen verwalten (Issue #15): Nur ein Admin des Vereins kann
  Stationen anlegen, bearbeiten und deaktivieren/aktivieren
  (`stations.admin`, serverseitig geprüft; fremde Vereine und
  Stationen antworten mit 404). Listen/Ansehen ist lesend auch für
  Stationsleitung und Stationspersonal erlaubt (`stations.view`).
  Es gibt kein hartes Löschen; die letzte aktive Station kann
  nicht deaktiviert werden.
- Stationskürzel sind je Verein eindeutig (Groß-/Kleinschreibung egal),
  2–10 Zeichen, beginnen mit einem Buchstaben und bestehen nur aus
  Buchstaben und Ziffern, damit Fallnummern (`Jahr-Kürzel-Nummer`)
  eindeutig bleiben. Ein bestehendes Kürzel wird nur mit ausdrücklicher
  Bestätigung geändert; unveränderte Alt-Kürzel (z. B. mit Bindestrich
  aus der Migration) bleiben exakt erhalten.
- Der Vereinsname und das Branding werden in der Verwaltung nur von
  einem Admin geändert (Issue #15, siehe Branding oben).
- Mehrfachrollen je Mitgliedschaft: Admin, Stationsleitung, Stationspersonal,
  Innenpäppler, Außenpäppler, Labor, Tierarzt. Die Berechtigungsmatrix
  wird serverseitig geprüft (`public/api/permissions-lib.php`); die UI
  nutzt Berechtigungen nur zur Sichtbarkeit.
- Mobile Menüleiste individuell sortieren (Issue #121): Auf der eigenen
  Einstellungsseite (über das Kontomenü geöffnet) lassen sich die eigenen
  berechtigten Bereiche per „nach oben“/„nach
  unten“ sortieren und auf die Standardreihenfolge zurücksetzen. Die
  ersten vier stehen in der Bottom-Navigation, alle weiteren unter
  „Mehr“ (nie zweizeilig). Die Reihenfolge ist serverseitig pro
  Mitgliedschaft (Nutzer + Verein) gespeichert und gilt damit auch auf
  anderen Geräten; Berechtigungen ändern sich dadurch nie.
- Teams sind frei benennbar, unabhängig von Rollen, mit Teamleiter und
  Stellvertreter; Verwaltung der Teams folgt im eigenen Schritt.

## Berechtigungsmatrix-Inventar (#16)

Maschinenlesbares Inventar und Harness: `tests/permission-matrix.php`. Der Test scannt `public/api/*.php` samt gleichnamiger Lib und löst die transitive Include-Hülle (require/include in Endpoint und Libs) je Endpoint rekursiv auf; neue Endpoints, Methoden, Aktionen, Permission-Nutzungen oder Fehlercodes ohne Matrix-Zeile bzw. überprüfbare Negativtest-Assertion lassen ihn fehlschlagen. „Permissions (Code-Literale)“ und „Fehlercodes“ sind nur die in Endpoint/gleichnamiger Lib tatsächlich geprüften bzw. emittierbaren Werte; „Abhängigkeits-Permissions/-Fehlercodes“ ordnen Permission- und Fehlercode-Literale aus direkten/transitiven Abhängigkeiten (z. B. `case-assignments-lib.php`, `auth-lib.php`) jeder einbindenden Zeile zu, ohne zu behaupten, der Endpoint prüfe sie direkt – Drift in geteilten Libs fällt damit je betroffener Zeile auf. Rollen-Helper sind ausdrücklich keine Permission-Prüfung, sondern Rollen-/Objektgrenzen im Code (inkl. Matrix-Reserve ohne Code-Check). Rollen je Permission stehen in `public/api/permissions-lib.php` (Admin über `*`, nur im eigenen Verein); Labor nie Finder-PII, fremde Vereine/Objekte einheitlich 404, leere/unbekannte Rollen fail-closed. Beispielverein: Demo e.V.

| Endpoint | Methoden | Aktionen | Permissions (Code-Literale) | Rollen-Helper (keine Permission-Prüfung) | Objektgrenze | Fehlercodes | Abhängigkeits-Permissions | Abhängigkeits-Fehlercodes | Negativtest |
|---|---|---|---|---|---|---|---|---|---|
| `audit.php` | GET | – | audit.view | – | tenant | 401, 403, 404, 405, 422, 500 | members.invite | 400, 401, 403, 405, 500 | `tests/audit-read.php` |
| `branding.php` | GET, POST | – | branding.manage | – | tenant | 400, 401, 403, 404, 405, 422, 500 | members.invite | 400, 401, 403, 405, 500 | `tests/branding-admin.php` |
| `case-alerts.php` | GET, POST | create, decide, edit, markRead, markReadForAll, markUnread, withdraw | cases.view_all, cases.view_assigned | hogcare_case_access (case-assignments-lib) → cases.view_all, cases.view_assigned, finder.view | tenant+case-assignment | 400, 401, 403, 404, 405, 409, 422, 500 | cases.assign, cases.close, cases.reopen, cases.create, cases.edit_master_data, cases.view_all, cases.view_assigned, finder.view, members.invite, places.manage_all, places.manage_own, samples.result, samples.view_pending | 400, 401, 403, 404, 405, 409, 422, 500 | `tests/case-alerts.php` |
| `case-assignments.php` | GET, POST | assign, close, createVeterinarian, decline, markRelease, reopen, rollbackMasterData, searchCases, unassign, updateMasterData | cases.assign, cases.close, cases.reopen, cases.edit_master_data, cases.view_all, cases.view_assigned, finder.view, samples.result, samples.view_pending | – | tenant+case-assignment | 400, 401, 403, 404, 405, 409, 422, 500 | cases.create, cases.edit_master_data, finder.view, members.invite, places.manage_all, places.manage_own | 400, 401, 403, 404, 405, 409, 422, 500 | `tests/case-assignments.php` |
| `case-attachments.php` | GET, POST | – | – | hogcare_case_access (case-assignments-lib) → cases.view_all, cases.view_assigned | tenant+case-assignment | 400, 401, 403, 404, 405, 409, 413, 422, 500 | cases.assign, cases.close, cases.reopen, cases.create, cases.edit_master_data, cases.view_all, cases.view_assigned, finder.view, members.invite, places.manage_all, places.manage_own, samples.result, samples.view_pending | 400, 401, 403, 404, 405, 409, 422, 500 | `tests/case-attachments.php` |
| `case-clinical.php` | GET, POST | – | care.document, vet.document | hogcare_case_access (case-assignments-lib) → cases.view_all, cases.view_assigned; hogcare_clinical_case_predicate (Rollen: Station/Tierarzt schreiben, Labor nie) → vet.document | tenant+case-assignment | 400, 401, 403, 404, 405, 409, 500 | cases.assign, cases.close, cases.reopen, cases.create, cases.edit_master_data, cases.view_all, cases.view_assigned, finder.view, members.invite, places.manage_all, places.manage_own, samples.result, samples.view_pending | 400, 401, 403, 404, 405, 409, 422, 500 | `tests/clinical.php` |
| `case-contacts.php` | DELETE, PUT | – | cases.edit_master_data, finder.view | hogcare_case_access (case-assignments-lib) → cases.view_all, cases.view_assigned, finder.view | tenant+case | 400, 401, 403, 404, 405, 409, 422, 500 | cases.assign, cases.close, cases.reopen, cases.create, cases.edit_master_data, cases.view_all, cases.view_assigned, finder.view, members.invite, places.manage_all, places.manage_own, samples.result, samples.view_pending | 400, 401, 403, 404, 405, 409, 422, 500 | `tests/case-contacts.php` |
| `case-history.php` | GET, POST | – | care.document, vet.document | hogcare_case_access (case-assignments-lib) → cases.view_all, cases.view_assigned; hogcare_history_case_predicate (Rollen: Station/Tierarzt/Zugewiesene schreiben, Labor nie) → vet.document | tenant+case-assignment | 400, 401, 403, 404, 405, 409, 500 | cases.assign, cases.close, cases.reopen, cases.create, cases.edit_master_data, cases.view_all, cases.view_assigned, finder.view, members.invite, places.manage_all, places.manage_own, samples.result, samples.view_pending | 400, 401, 403, 404, 405, 409, 422, 500 | `tests/history-access.php` |
| `cases.php` | POST | – | cases.create, finder.view | – | tenant+station | 400, 401, 403, 404, 405, 409, 422, 500 | cases.edit_master_data, finder.view, members.invite | 400, 401, 403, 405, 500 | `tests/cases.php` |
| `clinical-lists.php` | GET, POST | – | – | hogcare_clinical_can_manage (Rollen: admin/stationsleitung) | tenant | 400, 401, 403, 404, 405, 500 | members.invite | 400, 401, 403, 405, 500 | `tests/clinical.php` |
| `export.php` | GET | – | export.run, finder.view | – | tenant | 401, 403, 404, 405, 422, 500 | cases.edit_master_data, finder.view, members.invite | 400, 401, 403, 405, 500 | `tests/export.php` |
| `feeding-plan.php` | GET, POST | – | cases.view_all, cases.view_assigned | hogcare_case_access (case-assignments-lib) → cases.view_all, cases.view_assigned | tenant+case-assignment | 400, 401, 403, 404, 405, 409, 500 | cases.assign, cases.close, cases.reopen, cases.create, cases.edit_master_data, cases.view_all, cases.view_assigned, finder.view, members.invite, places.manage_all, places.manage_own, samples.result, samples.view_pending | 400, 401, 403, 404, 405, 409, 422, 500 | `tests/feeding-plan.php` |
| `health.php` | – | – | – | – | public | – | – | – | `tests/health.php` |
| `invitation-accept.php` | POST | (default), preview | – | Token + Rate-Limit (keine Permission) | token | 400, 404, 405, 409, 429, 500 | members.invite, roles.assign | 400, 401, 403, 404, 405, 409, 429, 500 | `tests/invitations.php` |
| `invitations.php` | GET, POST | create, revoke | members.invite, roles.assign | – | tenant | 400, 401, 403, 404, 405, 409, 429, 500 | members.invite | 400, 401, 403, 405, 500 | `tests/invitations.php` |
| `known-contacts.php` | GET, POST | – | finder.view | hogcare_case_access (case-assignments-lib) → cases.view_all, cases.view_assigned, finder.view | tenant+case-assignment | 400, 401, 403, 404, 405, 409, 422, 500 | cases.assign, cases.close, cases.reopen, cases.create, cases.edit_master_data, cases.view_all, cases.view_assigned, finder.view, members.invite, places.manage_all, places.manage_own, samples.result, samples.view_pending | 400, 401, 403, 404, 405, 409, 422, 500 | `tests/known-contacts.php` |
| `lab.php` | GET, POST | cancel, create, finding, receive, reject | samples.manage, samples.result, samples.submit, samples.view_pending | – | tenant+sample | 400, 401, 403, 404, 405, 409, 422, 500 | cases.assign, cases.close, cases.reopen, cases.create, cases.edit_master_data, cases.view_all, cases.view_assigned, finder.view, members.invite, places.manage_all, places.manage_own, samples.result, samples.view_pending | 400, 401, 403, 404, 405, 409, 422, 500 | `tests/lab.php` |
| `login.php` | POST | – | – | Credentials + Rate-Limit (keine Permission) | public-credentials | 400, 401, 405, 429, 500 | members.invite | 400, 401, 403, 405, 500 | `tests/auth.php` |
| `logout.php` | POST | – | – | eigene Session (keine Permission) | own-session | 400, 401, 403, 405, 500 | members.invite | 400, 401, 403, 405, 500 | `tests/auth.php` |
| `me.php` | GET, POST | – | – | hogcare_current_session (aktive Mitgliedschaft) → dashboard.view | own-session+tenant | 400, 401, 403, 404, 405, 422, 500 | members.invite | 400, 401, 403, 405, 500 | `tests/auth.php` |
| `medication.php` | GET, POST | correct, event, grant, order, revise, revoke, stop | medication.order | hogcare_case_access (case-assignments-lib) → cases.view_all, cases.view_assigned; Rollen-Check medication-lib (Station/Tierarzt anordnen, Paeppler nur geben) → medication.order | tenant+case-assignment | 400, 401, 403, 404, 405, 409, 500 | cases.assign, cases.close, cases.reopen, cases.create, cases.edit_master_data, cases.view_all, cases.view_assigned, finder.view, members.invite, places.manage_all, places.manage_own, samples.result, samples.view_pending | 400, 401, 403, 404, 405, 409, 422, 500 | `tests/medication.php` |
| `members.php` | GET, POST | deactivate, offboard, password_reset_link, reactivate, update_roles | members.manage, roles.assign | – | tenant | 400, 401, 403, 404, 405, 409, 422, 500 | members.invite | 400, 401, 403, 405, 500 | `tests/members.php` |
| `organisation.php` | GET | – | stations.view, teams.manage, teams.view, teams.view_own | eigene Teammitgliedschaft + inaktive Personen nur Admin/Stationsleitung (organisation-lib) | tenant+team | 401, 403, 404, 405, 422, 500 | members.invite | 400, 401, 403, 405, 500 | `tests/organisation.php` |
| `password-reset.php` | POST | redeem, request | – | Token (keine Permission) | token | 400, 405, 422, 500 | members.invite | 400, 401, 403, 405, 500 | `tests/password-reset.php` |
| `permissions.php` | GET, POST | create_role, reset_matrix, update_matrix | – | hogcare_permissions_actor (stations.view lesen) + hogcare_permissions_write_actor (Rollen: admin/stationsleitung schreiben) → stations.view, roles.assign | tenant | 400, 401, 403, 405, 422, 500 | members.invite, stations.view | 400, 401, 403, 404, 405, 409, 422, 500 | `tests/permissions-matrix-edit.php` |
| `places.php` | DELETE, GET, PATCH, POST | – | places.manage_all, places.manage_own, places.view_all, places.view_own, places.view_summary | – | tenant+own | 400, 401, 403, 404, 405, 409, 422, 500 | members.invite | 400, 401, 403, 405, 500 | `tests/places.php` |
| `retention.php` | GET, POST | delete_eligible | privacy.retention | – | tenant | 400, 401, 403, 404, 405, 409, 422, 500 | cases.edit_master_data, finder.view, members.invite | 400, 401, 403, 405, 500 | `tests/retention.php` |
| `shifts.php` | GET, POST | assign, create, deactivate, demandOverrideReset, demandOverrideSave, demandTemplateDelete, demandTemplateSave, join, leave, reactivate, remove, update | shifts.assign, shifts.demand, shifts.manage, shifts.participate, shifts.view | – | tenant | 400, 401, 403, 404, 405, 409, 422, 500 | members.invite | 400, 401, 403, 405, 500 | `tests/shifts.php` |
| `stations.php` | GET, PATCH, POST | – | stations.admin, stations.manage, stations.view | – | tenant | 400, 401, 403, 404, 405, 409, 422, 500 | members.invite | 400, 401, 403, 405, 500 | `tests/stations.php` |
| `statistics.php` | GET | – | – | hogcare_statistics_can_view (Rollen je Verein in Matrix, Default Admin/Stationsleitung) → statistics.view | tenant | 401, 403, 404, 405, 422, 500 | members.invite | 400, 401, 403, 405, 500 | `tests/statistics.php` |
| `statistics-settings.php` | – | – | – | Legacy-Shim ohne Auth/DB/Schreibpfad, immer 410 (keine Permission) | public-legacy | 410 | – | – | `tests/statistics-settings-legacy.php` |
| `tasks.php` | GET | – | cases.view_all, cases.view_assigned | kein Code-Check (noch keine Vergabe-Aktion; Recht in Matrix speicherbar) → tasks.assign | tenant+case-assignment | 401, 403, 404, 405, 422, 500 | cases.assign, cases.close, cases.reopen, cases.create, cases.edit_master_data, cases.view_all, cases.view_assigned, finder.view, medication.order, members.invite, places.manage_all, places.manage_own, samples.result, samples.view_pending | 400, 401, 403, 404, 405, 409, 422, 500 | `tests/tasks.php` |
| `teams.php` | GET, POST | addMember, create, removeMember, rename, setActive, setMemberRole | cases.view_all, places.view_all, places.view_own, teams.manage, teams.view | eigene Teammitgliedschaft (own-Join in hogcare_teams_list) → teams.view_own | tenant+team | 400, 401, 403, 404, 405, 409, 422, 500 | members.invite, shifts.assign, shifts.demand, shifts.manage, shifts.participate | 400, 401, 403, 404, 405, 409, 422, 500 | `tests/teams.php` |

<!-- Preview-Retry 2027-01-02: Preview-Deploy erneut anstoßen (Refs #259) -->
