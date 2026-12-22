#!/usr/bin/env bash
set -euo pipefail

base_url="${1:?Deploy-URL fehlt}"
expected_index="${2:?Erwartete index.html fehlt}"
base_url="${base_url%/}"
response=$(mktemp)
health=$(mktemp)
trap 'rm -f "$response" "$health"' EXIT

for attempt in 1 2 3; do
  if curl --fail --silent --show-error --location --max-time 15 \
      --output "$response" "$base_url/?deploy_sha=${GITHUB_SHA:-local}" &&
      cmp -s "$expected_index" "$response"; then
    break
  fi
  if [[ "$attempt" -eq 3 ]]; then
    echo "Die HTTP-Startseite entspricht nach drei Versuchen nicht dem Deploy-Artefakt." >&2
    exit 1
  fi
  sleep 2
done

curl --fail --silent --show-error --location --max-time 15 \
  --output "$health" "$base_url/api/health.php"
grep -Eq '"status"[[:space:]]*:[[:space:]]*"ok"' "$health" || {
  echo "Health-API meldet keinen Status ok." >&2
  exit 1
}
