# Vereinsbranding (Issue #37)

Zentrale Branding-Konfiguration für alle Stationen eines Vereins.
Ein Fork bzw. die Vereins-Admins ändern nur diesen Ordner – kein
Codeeingriff und kein neuer Build nötig, die App lädt die Werte zur
Laufzeit. Upload und automatische Farberkennung folgen später.

- `branding.json`: `clubName` (Vereinsname), `productName` (bleibt
  erkennbar „HogCare“), `title` (Browser-Titel), `tagline`,
  `logo` (relativer Pfad in diesem Ordner, z. B. `branding/logo.svg`)
  und `colors` (`primary`, `dark`, `accent`, `border`, `background`)
  als Hex-Werte wie `#364a36`.
- `logo.svg`: Vereinslogo; Datei ersetzen oder per `logo` auf eine
  andere Datei in diesem Ordner zeigen (SVG/PNG). Fehlt das Logo,
  zeigt die App das Igel-Symbol als Ersatz.

Ungültige oder fehlende Werte fallen auf die Demo-Werte (Demo e.V.)
zurück, die App bleibt damit immer nutzbar. Keine echten Vereins-,
Personen- oder Zugangsdaten in diese Dateien schreiben, solange sie
im öffentlichen Repository liegen.
