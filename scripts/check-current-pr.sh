#!/usr/bin/env bash
set -euo pipefail

pr_number="${1:?PR-Nummer fehlt}"
expected_sha="${2:?Erwarteter Head-SHA fehlt}"
[[ "$pr_number" =~ ^[1-9][0-9]*$ ]] || { echo "Ungültige PR-Nummer." >&2; exit 1; }

if ! result=$(gh api --jq '[.state, .head.sha] | @tsv' \
  "repos/${GITHUB_REPOSITORY:?}/pulls/$pr_number"); then
  echo "Aktuellen PR-Status konnte ich nicht prüfen; Deploy wird abgebrochen." >&2
  exit 1
fi

IFS=$'\t' read -r state head_sha <<< "$result"
if [[ "$state" == "open" && "$head_sha" == "$expected_sha" ]]; then
  echo "current=true" >> "${GITHUB_OUTPUT:?}"
else
  echo "current=false" >> "$GITHUB_OUTPUT"
  echo "PR ist geschlossen oder sein Head ist neuer; Preview-Deploy wird übersprungen."
fi
