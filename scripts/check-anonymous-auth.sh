#!/usr/bin/env bash
set -euo pipefail

base_url="${1:?Deploy-URL fehlt}"
base_url="${base_url%/}"
status=$(curl --silent --show-error --output /dev/null --write-out '%{http_code}' --max-time 15 \
  "$base_url/api/me.php") || {
  echo "Anonyme Auth-Prüfung für me.php fehlgeschlagen." >&2
  exit 1
}

if [[ "$status" != "401" ]]; then
  echo "me.php muss ohne Login HTTP 401 liefern (erhalten: $status)." >&2
  exit 1
fi

status=$(curl --silent --show-error --output /dev/null --write-out '%{http_code}' --max-time 15 \
  "$base_url/api/teams.php?tenantId=1") || {
  echo "Anonyme Auth-Prüfung für teams.php fehlgeschlagen." >&2
  exit 1
}

if [[ "$status" != "401" ]]; then
  echo "teams.php muss ohne Login HTTP 401 liefern (erhalten: $status)." >&2
  exit 1
fi
