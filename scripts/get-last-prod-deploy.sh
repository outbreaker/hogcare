#!/usr/bin/env bash
set -euo pipefail

repository="${GITHUB_REPOSITORY:?}"
runs=$(gh api --paginate --jq \
  '.workflow_runs[] | select(.conclusion == "success") | [.id, .head_sha] | @tsv' \
  "repos/$repository/actions/workflows/ci.yml/runs?branch=main&event=push&status=completed&per_page=100")

while IFS=$'\t' read -r run_id sha; do
  [[ -n "$run_id" && -n "$sha" ]] || continue
  jobs=$(gh api --jq \
    '[.jobs[] | select(.name == "deploy" and .conclusion == "success") |
      .steps[] | select((.name == "Deploy main via FTPS" or
        .name == "Deploy main via FTPS without deleting remote files") and
        .conclusion == "success")] | length > 0' \
    "repos/$repository/actions/runs/$run_id/jobs?per_page=100")
  if [[ "$jobs" == "true" ]]; then
    echo "sha=$sha" >> "${GITHUB_OUTPUT:?}"
    exit 0
  fi
done <<< "$runs"

echo "Kein erfolgreicher Main-Prod-Deploy gefunden; Schemaänderungen können nicht sicher abgeglichen werden." >&2
exit 1
