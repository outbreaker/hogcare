# Funktionen

Dieses Dokument beschreibt die Funktionen so, dass der Verein sie
nachlesen und Änderungen gezielt besprechen kann. Grundlage ist die
beantwortete Fragenliste (92 Fragen); die Zuordnung steht in
[Entscheidungen aus der Fragenliste](entscheidungen-aus-fragenliste.md).
Änderungen an Funktionen werden zuerst hier und im zugehörigen Issue
beschrieben, dann umgesetzt.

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
  auf eine Vertretung übertragen.
  Beispielverein: Demo e.V.

## Rollen und Berechtigungen

- Admin: System konfigurieren, Stationen anlegen/administrieren,
  Verein/Stationen/Branding einrichten.
- Stationsleitung: Personen einladen, Rollen vergeben, Fälle bearbeiten,
  anlegen, schließen, exportieren/löschen, Teams/Teamleiter.
- Stationspersonal: Rollen vergeben, Fälle bearbeiten/anlegen/schließen,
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
  Ältere App-Versionen auf derselben Datenbank kennen das Pseudonym
  nicht und dürfen nach vollständigem Offboarding keinen Zugriff auf
  diese Datenbank behalten.

## Aufnahme und Fallakte

- Pflicht bei Aufnahme: Datum/Uhrzeit, Finder, Fundort. Optional:
  Kontakt soweit bekannt, Überbringer falls abweichend, Aufnahmegrund,
  Gewicht, Geschlecht, Alter, Zustand, Foto, Freitext.
- Fallnummer fortlaufend als Jahr-Stationskürzel-Nummer, bei einer Station
  optional Jahr-Nummer. Umgesetzt (#22): nur Stationsleitung,
  Stationspersonal und Admin legen Fälle an; die Nummer wird
  transaktionssicher je Station/Jahr vergeben, Doppel-Submits sind über
  einen Idempotency-Key abgesichert. Foto, Statuswerte und Box sind noch
  offen und folgen in eigenen Schritten.
- Aufnahmegründe/Diagnosen/Befunde als erweiterbare Auswahllisten mit
  Default-Liste; neue Diagnose direkt bei Aufnahme anlegbar; Freitextfelder.
- Admin und Stationsleitung verwalten Aufnahmegründe, Diagnosen und Befunde
  mandantenbezogen. Deaktivierte Einträge bleiben historisch erhalten.
- Die Fallaufnahme ist eine eigene Formularseite (#144): Erst „Neuen
  Fall aufnehmen“ in Fallliste oder Übersicht öffnet sie; unter der
  Fallliste hängt kein Formular mehr. Zurück/Browser-Zurück führt zur
  Ausgangsansicht mit Suche/Filter/Scroll, die Liste lädt still neu.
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
- Die Fallakte ist eine eigene Ansicht (Fallliste oder Tagesliste →
  Fall öffnen); „Zurück“ führt zur Ausgangsansicht mit unveränderter
  Suche und Scrollposition, auch über Browser-Zurück. Speichern in der
  Akte navigiert nicht weg, der Listenkontext bleibt erhalten.
- Diagnose, Befund, Behandlung, Wundversorgung und Kontrolle erscheinen als
  append-only Verlaufseinträge in der Fallakte (Fallliste → Fallakte öffnen).
  Korrekturen und Storno sind neue Einträge mit Grund; bei der Aufnahme kann
  direkt eine Erstdiagnose aus der Liste und/oder als Freitext erfasst werden.
- Fotos jederzeit mit Beschreibung und Zeitstempel; Dokumente wie
  Labor-PDF, Röntgen, Tierarztbericht und behördliche Unterlagen in der Akte.
- Ein Fall ist aktiv oder abgeschlossen; die Abschlussart ist beim
  Abschluss Pflicht. Abschlussarten: Auswilderung, Euthanasie, zurück
  an Finder, Tod, Verlegung. Tierarzt ist keine Abschlussart, sondern
  eine aktive Phase über die Zuweisung. Die Phase (z. B. auf Station
  oder bei Päpplerin/Päppler) folgt aus der aktuellen Zuweisung und
  wird nicht doppelt gepflegt; Weiterpflege/Winterschlaf sind Phasen.
- Umgesetzt (#24, Migration 028): Die Fallakte zeigt Aufnahme/Fundort
  nur nach serverseitigem Zugriffsprädikat (Station/Admin oder aktuell
  zugewiesene Päppler; Labor/Tierarzt nie). Stationsleitung,
  Stationspersonal und Admin korrigieren Aufnahmegrund, Aufnahmegewicht,
  Geschlecht, Alter, Zustand und Notizen aktiver Fälle mit Pflichtgrund;
  Fallnummer, Station, Aufnahmezeit und Finder-Angaben bleiben
  unveränderlich. Versionierung verhindert stilles Überschreiben,
  Grund/geänderte Felder/Akteur stehen in der Stammdaten-Historie,
  Audit enthält nur Feld-Codes. Zugewiesene Außenpäppler markieren die
  durchgeführte Auswilderung, der Fall bleibt aktiv; die Station
  schließt ihn mit Abschlussart und optionaler Notiz ab, wodurch
  Zuweisung/Platzbelegung enden und offene Meldungen zurückgezogen
  werden. Abgeschlossene Fälle sind nicht mehr bearbeitbar.
- Boxen aktuell mit Namen beschriftet; Boxen-/Raum-/Gehegenummern und
  Kapazitäten können kommen und werden vorbereitet.

## Tagespflege, Gewicht, Fütterung

- Optional je Tag/Schicht: Gewicht, Futterart/-menge, Wasser, Urin, Kot,
  Aktivität, Reinigung, Beobachtungen. Nicht alles wird täglich aufgenommen.
- In der Fallakte sind Gewicht, Fütterung, Beobachtung, Urin und Kot im
  chronologischen Verlauf dokumentierbar. Korrekturen und Ungültig-Markierungen
  erfordern einen Grund und erhalten die ursprünglichen Einträge sichtbar.
- Wiegen mehrmals wöchentlich; Warnungen bei Veränderung kommen später.
- Die Fallakte zeigt eine Gewichtskurve aus den wirksamen
  Gewichtseinträgen (mit Werteliste als Textalternative), ohne
  Warnschwellen oder Empfehlungen.
- Fütterungsplan je Fall (Migration 025, append-only): Standard oder
  individuell durch Stationspersonal/Leitung/Admin mit Futterart,
  Menge, Wasser und Zeiten; Korrektur/Ungültig als neuer Eintrag mit
  Grund, Autor und Zeitpunkt. Päppler sehen den Plan nur bei
  zugeordneten Fällen und können ihn nicht ändern, Labor hat keinen
  Zugriff. Beispielverein: Demo e.V.
- Auffälligkeitsmeldungen (Migration 027): Zugewiesene Innen-/Außenpäppler
  und Stationspersonal melden in der Fallakte eine Auffälligkeit mit fester
  Kategorie und optionaler Notiz. Offene Meldungen sieht die Station in der
  Tagesliste (älteste zuerst) und entscheidet: Rückkehr auf Station,
  Tierarzt (Phase, Fall bleibt aktiv), Weiterleitung oder begründet keine
  Änderung. Zuweisungswechsel sind atomar, Plätze werden nie überbucht.
  Melder sehen ihre Meldung mit Rückmeldung auch nach Übergabe. Labor hat
  keinen Zugriff auf Meldungen. Beispielverein: Demo e.V.
- Die Tagesliste zeigt heutige Medikationsfälligkeiten aus der
  Medikations-API für Fälle, die die angemeldete Rolle sehen darf,
  darunter Fütterungsplan und letztes wirksames Gewicht je aktivem
  sichtbarem Fall. Weitere Aufgaben und rollenabhängige Templates
  sind nicht Teil dieser Umsetzung. Erinnerungen bleiben später.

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
  zugriffsberechtigte Rollen im append-only Verlauf lesbar. Es gibt keine wiederkehrenden
  Nicht-Medikationsaufgaben in dieser Umsetzung.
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

## Schichtkalender und Vertretung

- Admin und Stationsleitung richten je Station und Tag Schichten mit
  Bezeichnung, Start-/Endzeit (Berliner Ortszeit) und Kapazität ein.
  Kapazität kann nicht unter die Zahl der aktiven Einträge sinken.
  Neu angelegte oder geänderte Schichten dürfen nicht bereits beendet
  sein; der Server prüft das gegen die Berliner Ortszeit.
- Aktive Stationsleitung und aktives Stationspersonal können sich in eine
  aktive, noch nicht beendete Schicht mit freien Plätzen selbst ein- und austragen.
  Admin und Stationsleitung dürfen berechtigte Personen zuteilen, entfernen
  und Vertretungen eintragen. Andere Rollen benötigen zusätzlich eine
  Stationsrolle.
- Doppelte Einträge und Überbelegung werden auch bei parallelen Anfragen
  verhindert. Beendete oder deaktivierte Schichten lassen keine Änderungen
  an Teilnahmen zu; laufende Schichten bleiben für Vertretungen offen.
- Schichtänderungen, Einträge, Abmeldungen, Zuteilungen, Entfernungen und
  Vertretungen werden mit Autor und Zeitpunkt im Audit-Log protokolliert.
  Beendete Teilnahmen bleiben als Historie erhalten; optionale Gründe sind
  vordefinierte Kategorien.
- Der Schichtplan ist als Tagesliste mobil nutzbar und zeigt Schichten ab
  14 Tage zurück plus alle künftigen Slots. Rollen und aktive
  Mitgliedschaften werden serverseitig geprüft; fremde Vereine und Stationen
  bleiben verborgen.

## Geräte, Etiketten, Branding

- Web-App für private Handys, Stations-Tablet, PC und Drucker;
  Android/iPhone/Windows. Online zuerst, Offline später, schneller
  Nutzerwechsel mit/ohne PIN später.
- Boxen-Etikett: Fallnummer, Name, Hinweise, QR-Code zur Akte.
  Das Boxenetikett lässt sich aus der Fallübersicht als A4-Druckvorschau
  mit bis zu acht Exemplaren ausgeben. Name und Hinweise werden dafür
  temporär eingegeben und nicht gespeichert; der QR-Code enthält nur
  Fall- und Vereinsreferenz. Beim Öffnen prüft die Fallakte Login und
  Fallrechte erneut serverseitig. Das Probenetikett wird aus der
  Laboransicht als Druckvorschau erzeugt und enthält Probenkennung,
  Fallnummer, Probenart, vorhandene Entnahme-/Annahmezeit sowie Station
  und Verein. Sein QR-Code enthält nur die Proben- und Vereinsreferenz;
  Finder-, Kontakt- und Befunddaten werden nicht eingebettet und der
  Zugriff wird beim Öffnen serverseitig erneut geprüft.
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
  nur diesen Ordner, ohne Codeeingriff oder neuen Build. Admin-UI mit
  Upload folgt später.

## Datenschutz, Auth, Export, Statistik

- Finder-Daten liegen getrennt vom Fall (`case_finder_details`) in einem
  eigenen DTO: sichtbar nur für Stationsleitung, Stationspersonal und
  zugeteilte Päpplerinnen/Päppler, Labor nie (eine Zusatzrolle Station
  wirkt nur über deren Sicht, nie über die Labor-Sicht). Fremde oder
  nicht zugängliche Fälle antworten mit 404. Aufbewahrung durch Admin
  konfigurierbar, Default 2 Jahre.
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
- Statistik-API (Grundlage, Issue #39, noch keine UI):
  `GET api/statistics.php?tenantId=&stationId=&from=&to=` liefert
  Aggregate je Verein/Station/Zeitraum (Europe/Berlin, beide Daten
  inklusiv): Aufnahmen je Monat/Station, Abschlüsse/Auswilderungsquote,
  Verweildauer abgeschlossener Fälle, wirksame Diagnosen (nur
  Katalog-Label, kein Freitext) und wirksame Medikations-Gaben.
  Nur Stationsleitung/Stationspersonal (Admin über `*`), Labor und
  Päppler erhalten 403, fremde Vereine/Stationen 404, keine
  Finder-Personendaten. Kosten werden noch nicht erfasst und als
  `not_captured` mit `value: null` ausgewiesen, nie als 0; nicht
  berechenbare Werte sind ebenfalls `null`. Beispielverein: Demo e.V.
- Audit-Lese-API (Issue #20, noch keine UI):
  `GET api/audit.php?tenantId=&from=&to=&action=&entityType=&entityId=&actorUserId=&limit=&cursor=`
  liefert Audit-Ereignisse des eigenen Vereins, neueste zuerst, mit
  Keyset-Pagination. Nur mit Recht `audit.view`
  (Stationsleitung/Admin), Labor und andere Rollen erhalten 403,
  fremde Vereine 404. Datumsfilter (`from`/`to`, inklusiv) wirken
  auf die gespeicherte Zeit von `created_at` (TIMESTAMP ohne
  gesetzte Session-Zeitzone, keine Europe/Berlin-Zusage). Metadaten
  werden allowlist-sicher ausgegeben, keine Finder-Personendaten,
  keine Secrets/Tokens. Beispielverein: Demo e.V.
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
  Formel-Präfixe werden neutralisiert. PDF/Excel und Export-UI folgen.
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
- Kein öffentliches Registrieren und kein Demo-Passwort: Der erste
  Admin wird per CLI-Bootstrap angelegt (siehe Setup-Doku).
  Google-Login, Einladungen, Passwort-Reset und 2FA folgen.


## App-Shell, Rollen und Teams (Grundlage, Issues #15–#17)

- Nach dem Login zeigt HogCare eine App-Shell wie in den Konzeptbildern:
  Sidebar auf PC/Tablet, Bottom-Navigation auf dem Handy, Ansichten
  Übersicht, Tagesliste, Fälle, Teams und Verwaltung (rollenabhängig sichtbar).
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
- Der Vereinsname wird in der Verwaltung nur angezeigt; Branding und
  weitere Stammdaten folgen getrennt (Issue #37).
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
