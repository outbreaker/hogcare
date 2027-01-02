#!/usr/bin/env bash
set -euo pipefail

base_url="${1:?Deploy-URL fehlt}"
expected_index="${2:?Erwartete index.html fehlt}"
deploy_id="${3:-${GITHUB_SHA:-local}}"
base_url="${base_url%/}"
[[ "$deploy_id" =~ ^[A-Za-z0-9_-]+$ ]] || { echo "Ungültige Deploy-ID." >&2; exit 1; }
response=$(mktemp)
health=$(mktemp)
trap 'rm -f "$response" "$health"' EXIT

for attempt in 1 2 3; do
  if curl --fail --silent --show-error --location --header 'Cache-Control: no-cache' --max-time 15 \
      --output "$response" "$base_url/?deploy_sha=$deploy_id" &&
      cmp -s "$expected_index" "$response"; then
    break
  fi
  if [[ "$attempt" -eq 3 ]]; then
    echo "Die HTTP-Startseite entspricht nach drei Versuchen nicht dem Deploy-Artefakt." >&2
    exit 1
  fi
  sleep 2
done

curl --fail --silent --show-error --location --header 'Cache-Control: no-cache' --max-time 15 \
  --output "$health" "$base_url/api/health.php"
grep -Eq '"status"[[:space:]]*:[[:space:]]*"ok"' "$health" || {
  echo "Health-API meldet keinen Status ok." >&2
  exit 1
}

bash scripts/check-anonymous-auth.sh "$base_url"

# Legacy-Statistik-Endpunkt (#259): Der Deploy muss die alte
# schreibende Implementierung mit dem 410-Shim ueberschrieben haben.
# Ein anderer Status (z. B. 401/200 der Altdatei) ist ein Fehler.
legacy_status=$(curl --silent --show-error --location \
    --header 'Cache-Control: no-cache' --max-time 15 \
    --output /dev/null --write-out '%{http_code}' \
    "$base_url/api/statistics-settings.php?deploy_sha=$deploy_id")
if [[ "$legacy_status" != "410" ]]; then
  echo "Legacy-Endpunkt statistics-settings.php antwortet mit $legacy_status statt 410; Deploy abgebrochen." >&2
  exit 1
fi
