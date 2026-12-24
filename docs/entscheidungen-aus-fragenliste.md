# Entscheidungen aus der Fragenliste

Quelle: beantwortete Fragenliste mit 92 Fragen, Stand der Antworten
Dezember 2026. Diese Datei ist die verbindliche Kurzform für Entwicklung
und Issues. Bei Widerspruch zu älteren Konzepten gilt diese Datei.

## Muss für den Start

- F1, F3–F8: Eine Intensivstation Demo-Station, Nutzer-/Tiergrößenordnung,
  Boxenbeschriftung, Fallweg über Sprechstunde/Aufnahme, heute WhatsApp
  und Google-Drive-Tabellen, Revisionssicherheit und Rollback.
- F12–F17: Teams regional/frei benennbar/stationsübergreifend, unabhängig
  von Rollen; Admin/Stationsleitung legen Teams/Teamleiter fest;
  Teamleiter laden ein, entfernen, legen Rollen fest; Stellvertreter nötig;
  Entfernen nur nach Übergabe/Abschluss aktiver Fälle und Aufgaben.
- F18–F24, F26–F27: Rollen Admin, Stationsleitung, Stationspersonal,
  Innenpäppler zuhause indoor, Außenpäppler zuhause outdoor, Labor,
  Tierarzt; Päppler nur zugeordnete Fälle und eigenen Teil bearbeiten;
  Labor nur ausstehende Proben, keine Finder-Personendaten außer Zusatzrolle;
  Aufgaben vom Stationspersonal; Zuweisung/Abschluss durch
  Stationspersonal/Stationsleitung; Schichtkalender konfigurierbar;
  Offboarding sofort, Name X Jahre konfigurierbar.
- F28–F31: Labor gibt keine Fälle heraus; Zuweisung sofort, Ablehnung
  möglich, optional Übernahme-Anfrage; alle Infos in der Fallakte.
- F32–F34, F36–F37: Plätze selbst pflegen, Typ/Notizen, automatische
  freie Zahl, keine Überbuchung, Labor sieht keine Platzdaten.
- F38–F44, F46–F48: Aufnahme Pflicht Datum/Finder/Fundort, Rest optional;
  erweiterbare Listen; Fallnummer Jahr-Stationskürzel-Nummer; Fotos und
  Dokumente; Abschlussarten; Tagespflege optional; Fütterungspläne;
  rollenabhängige Aufgaben-Templates und eigene Aufgaben.
- F49–F50, F52, F54: Medikation durch Stationspersonal, Päppler optional
  geben aber nicht ändern; Anordnungsfelder; vergessene Gaben dokumentieren;
  Korrektur-Log mit Markierung und Rollback.
- F55, F57–F58: Übergabe-Infos bei Zuweisung; Rückkehr entscheidet
  Stationspersonal/Stationsleitung; Probenweg Päppler → Station → Labor
  oder Untersuchung auf Station.
- F60, F64, F67, F69: Web-App alle Geräte; Etikett Fallnummer/Name/
  Hinweise/QR; Vereinsbranding; Domains main und PR-Vorschauen mit
  gemeinsamer Test-DB/Storage.
- F70–F71, F74–F77: Datenschutz-Verantwortung nachliefern; Finder-Daten
  nur Stationsleitung, Stationspersonal und zugeteilte Päppler, Labor
  nie (Arbeitsdefault Welle 0, ersetzt „initial alle Rollen“), Default
  2 Jahre Aufbewahrung; Export/Löschen nur
  Stationsleitung, Vier-Augen optional Default aus; Auth E-Mail + Google
  + 2FA möglich; Statistiken und Exporte Pflicht.
- F80–F83, F86–F92: Pilot Demo-Station für PRs, dann Demo e.V.
  Demo-Station; voller Muss-Umfang; Import später; Serverstandort
  Deutschland und Backups als Betriebsfrage; Designbilder als Pilotbasis;
  Begriffe Stationsleitung, Stationspersonal, Innenpäppler, Außenpäppler,
  Labor, Box auf Station, Gehege bei Außenpäpplern.
- Lizenz: PolyForm Noncommercial 1.0.0, kommerziell nur Vertrag mit outbreaker.

## Arbeitsdefaults Welle 0 (von outbreaker freigegeben)

- Fall aktiv/abgeschlossen mit Abschlussart; Phase aus der Zuweisung.
- Eine verantwortliche Person plus optionaler Platz, sofort wirksam.
- Finder-Daten nur Stationsleitung/-personal und zugeteilte Päppler,
  Labor nie; fremde Fälle antworten mit 404, Finder als getrenntes DTO.
- Pilot: Rollen-Union mit Zuweisungsgrenze für Päppler.
- Mail-Versand und Storage vor Passwort-Reset bzw. Dokumenten klären.
- Entkopplung, Migrationen 014–016 (017 frei, D ohne Migration) und
  vorregistrierte API-Dateien je Strom A–D (A–C tatsächlich in den
  parallelen PRs, D nur der geplante Offboarding-Schnitt; keine
  Vorregistrierung für Passwort-Reset/Dokumente vor dem
  Mail-/Storage-Gate): siehe `docs/architektur-und-betrieb.md`.

## Später

- F2: Mehrere Stationen mit getrennter Sicht und stationsübergreifenden Teams.
- F9/F79/F83: Import aus Google-Drive-Tabellen, Beispiele folgen.
- F25: Tierarzt arbeitet direkt in der App.
- F29 optional: Übernahme-Anfrage an Team/alle Päppler.
- F35: Einschränkungen je Platz und Urlaubszeit.
- F45: Warnungen bei Gewichtsveränderung.
- F51/F53: Medikamentenliste ausbauen, Bestand/Hausapotheke mit Ablaufdaten.
- F56: Rückmelde-Frequenz der Päppler festlegen.
- F62–F63: Offline-Betrieb, schneller Nutzerwechsel mit/ohne PIN.
- F65–F66/F68: Logo-Upload, Farberkennung/Farbvorschlag, Titel-Anpassung
  durch Admin, geführte Einrichtung.
- F72–F73: Finder-Status-E-Mails, behördliche Vorgaben einarbeiten.
- F78: Vollständiger Datenexport für Umzug.
- F84–F85: Hilfebereich mit Videos, Einführungs-Guide, Kontaktformular,
  ggf. KI-Assistent.

## Nicht nötig / ausdrücklich nicht

- F59: Übergaben werden nicht erst durch Bestätigung wirksam; Zuweisung
  gilt sofort, Ablehnung ist der Rückweg.
- F61: Kein besonderer Offline-Zwang wegen Empfang; Online zuerst.
- Labor-Herausgabe von Fällen und Labor-Aufgabenvergabe gibt es nicht.
- Überbuchung von Plätzen gibt es nicht, auch nicht im Notfall.

## Offene Nachlieferungen

- F11: Drei zeit-/fehlerintensivste Aufgaben noch offen.
- F70/F73: Datenschutz-Verantwortliche und behördliche Vorgaben nachliefern.
- F9/F79: Beispiel-Tabellen für späteren Import nachliefern.
- Logo-Datei und offizielle Farbwerte für Pilot bereitstellen.
