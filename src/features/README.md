# Feature-Ordner

Neue Funktionen bekommen einen eigenen Ordner unter `src/features/`, damit
parallele Arbeitsströme sich nicht in `src/App.tsx` und `src/styles.css`
gegenseitig blockieren. Bestehender Code wird nicht ohne eigenen Schritt
hierher verschoben.

| Ordner | Arbeitsstrom | Inhalt |
| --- | --- | --- |
| `cases/` | A | Fallakte, Zuweisung, Abschluss |
| `history/` | B | Verlauf und Tagespflege |
| `lab/` | C | Proben und Laborbefunde |
| `admin/` | D | Plattform, Demo, Verwaltung |
| `shifts/` | E | Schichtkalender, eine Person je Eintrag |
| `statistics/` | – | Statistik-Ansicht auf bestehender API (#39) |
| `organisation/` | – | Organisations-Baum Stationen/Teams/Personen (#208) |
| `places/` | – | Plätze-Übersicht frei/belegt auf der Übersicht (#243) |

Konventionen:

- Komponenten, Hooks und API-Zugriff eines Features liegen in seinem Ordner.
  Die Einstiegskomponente importiert die eigene CSS-Datei
  (`<feature>.css` neben der Komponente), nicht `src/main.tsx`.
- Klassen eines Features tragen sein Präfix (z. B. `cases-…`), damit sie
  nicht mit anderen Features oder `src/styles.css` kollidieren.
- `src/styles.css` bleibt für App-Shell und gemeinsame Grundlagen.
- Features importieren nicht gegenseitig voneinander; Gemeinsames gehört in
  einen eigenen, benannten Ort außerhalb der Feature-Ordner und wird im PR
  begründet.
- Kein leerer Platzhalter-Code: Ein Ordner enthält bis zur Umsetzung nur
  seine README, keine toten Komponenten oder leeren CSS-Dateien.
