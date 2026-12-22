#!/usr/bin/env bash
set -euo pipefail

event_name="${GITHUB_EVENT_NAME:?}"
event_path="${GITHUB_EVENT_PATH:?}"
repository="${GITHUB_REPOSITORY:?}"
event="$(cat "$event_path")"

ready=false
case "$event_name" in
  workflow_run)
    if [[ "$(jq -r '.workflow_run.conclusion' <<< "$event")" != "success" ||
          "$(jq -r '.workflow_run.event' <<< "$event")" != "pull_request" ||
          "$(jq -r '.workflow_run.head_repository.full_name' <<< "$event")" != "$repository" ]]; then
      echo "Workflow-Run ist kein erfolgreicher same-repository PR-CI-Lauf." >&2
      exit 1
    fi
    pr_number="$(jq -r '.workflow_run.pull_requests[0].number // empty' <<< "$event")"
    expected_sha="$(jq -r '.workflow_run.head_sha' <<< "$event")"
    run_id="$(jq -r '.workflow_run.id' <<< "$event")"
    run_attempt="$(jq -r '.workflow_run.run_attempt' <<< "$event")"
    [[ "$pr_number" =~ ^[1-9][0-9]*$ && "$expected_sha" =~ ^[0-9a-f]{40,64}$ &&
      "$run_id" =~ ^[1-9][0-9]*$ && "$run_attempt" =~ ^[1-9][0-9]*$ ]] || {
      echo "Workflow-Run-Daten sind unvollständig." >&2
      exit 1
    }
    ready=true
    ;;
  workflow_dispatch)
    pr_number="$(jq -r '.inputs.pr_number // empty' <<< "$event")"
    [[ "$pr_number" =~ ^[1-9][0-9]*$ ]] || {
      echo "Ungültige PR-Nummer." >&2
      exit 1
    }
    pr_data="$(gh api --jq '[.state, .head.sha, .head.repo.full_name // ""] | @tsv' \
      "repos/$repository/pulls/$pr_number")"
    IFS=$'\t' read -r pr_state expected_sha head_repository <<< "$pr_data"
    if [[ "$pr_state" != "open" || "$head_repository" != "$repository" ]]; then
      echo "PR ist geschlossen oder stammt nicht aus diesem Repository; Preview wird übersprungen."
      exit 0
    fi
    [[ "$expected_sha" =~ ^[0-9a-f]{40,64}$ ]] || {
      echo "Aktueller PR-Head-SHA ist ungültig." >&2
      exit 1
    }
    export EXPECTED_HEAD_SHA="$expected_sha"
    run="$(gh api \
      "repos/$repository/actions/workflows/ci.yml/runs?head_sha=$expected_sha&event=pull_request&status=completed&per_page=100" \
      --jq '[.workflow_runs[] | select(.conclusion == "success" and .head_sha == env.EXPECTED_HEAD_SHA)] |
        sort_by(.run_number, .run_attempt) | last // empty | [.id, .run_attempt] | @tsv')"
    if [[ -z "$run" ]]; then
      echo "Noch kein erfolgreicher CI-Lauf für diesen PR-Head; Preview wird übersprungen."
      exit 0
    fi
    IFS=$'\t' read -r run_id run_attempt <<< "$run"
    [[ "$run_id" =~ ^[1-9][0-9]*$ && "$run_attempt" =~ ^[1-9][0-9]*$ ]] || {
      echo "CI-Lauf-Daten sind ungültig." >&2
      exit 1
    }
    ready=true
    ;;
  *)
    echo "Nicht unterstütztes Preview-Event: $event_name" >&2
    exit 1
    ;;
esac

{
  echo "ready=$ready"
  echo "pr_number=$pr_number"
  echo "head_sha=$expected_sha"
  if [[ "$ready" == "true" ]]; then
    echo "run_id=$run_id"
    echo "run_attempt=$run_attempt"
  fi
} >> "${GITHUB_OUTPUT:?}"
