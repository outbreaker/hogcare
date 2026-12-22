#!/usr/bin/env bash
set -euo pipefail

before="${1:?Vorheriger Commit fehlt}"
after="${2:?Deploy-Commit fehlt}"

if ! git cat-file -e "$before^{commit}" 2>/dev/null; then
  echo "Letzter erfolgreicher Prod-Deploy-Commit ist nicht verfügbar; Deploy wird abgebrochen." >&2
  exit 1
fi

if ! git cat-file -e "$after^{commit}" 2>/dev/null; then
  echo "Aktueller Deploy-Commit ist nicht verfügbar; Deploy wird abgebrochen." >&2
  exit 1
fi

if ! git diff --quiet "$before" "$after" -- db; then
  echo "Datenbankschema geändert: kein Remote-Migrationsschritt vorhanden; Prod-Deploy abgebrochen." >&2
  exit 1
fi
