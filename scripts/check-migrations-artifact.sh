#!/usr/bin/env bash
set -euo pipefail

artifact="${1:-migration-input}"
[[ -d "$artifact" ]] || { echo "Migrations-Artefakt fehlt." >&2; exit 1; }

if find "$artifact" -mindepth 1 -type l -print -quit | grep -q .; then
  echo "Migrations-Artefakt darf keine symbolischen Links enthalten." >&2
  exit 1
fi

count=0
while IFS= read -r -d '' entry; do
  relative="${entry#"$artifact"/}"
  if [[ ! -f "$entry" || ! "$relative" =~ ^[0-9]{3}_[a-z0-9_]+\.sql$ || ! -s "$entry" ]]; then
    echo "Ungültiger Eintrag im Migrations-Artefakt." >&2
    exit 1
  fi
  count=$((count + 1))
done < <(find "$artifact" -mindepth 1 -print0)

[[ "$count" -gt 0 ]] || { echo "Keine SQL-Migrationen im Artefakt." >&2; exit 1; }
