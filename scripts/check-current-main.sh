#!/usr/bin/env bash
set -euo pipefail

expected_sha="${1:?Erwarteter Main-SHA fehlt}"
repository="${GITHUB_REPOSITORY:?}"

if ! current_sha=$(gh api --jq '.sha' "repos/$repository/commits/main"); then
  echo "Aktuellen main-Stand konnte ich nicht prüfen; Prod-Deploy wird abgebrochen." >&2
  exit 1
fi

if [[ "$current_sha" == "$expected_sha" ]]; then
  echo "current=true" >> "${GITHUB_OUTPUT:?}"
else
  echo "current=false" >> "${GITHUB_OUTPUT:?}"
  echo "Deploy-Commit ist nicht mehr der aktuelle main-Head; Prod-Deploy wird übersprungen."
fi
