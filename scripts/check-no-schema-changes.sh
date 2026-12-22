#!/usr/bin/env bash
set -euo pipefail

before="${1:?Vorheriger Commit fehlt}"
after="${2:?Deploy-Commit fehlt}"

if [[ "$before" =~ ^0+$ ]]; then
  echo "Erster Push kann nicht ohne explizite Schema-Prüfung deployt werden." >&2
  exit 1
fi

if ! git diff --quiet "$before" "$after" -- db; then
  echo "Datenbankschema geändert: kein Remote-Migrationsschritt vorhanden; Prod-Deploy abgebrochen." >&2
  exit 1
fi
