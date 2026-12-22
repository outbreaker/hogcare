#!/usr/bin/env bash
set -euo pipefail

pr_number="${1:?PR-Nummer fehlt}"
expected_sha="${2:?Erwarteter Head-SHA fehlt}"
[[ "$pr_number" =~ ^[1-9][0-9]*$ ]] || { echo "Ungültige PR-Nummer." >&2; exit 1; }

repository="${GITHUB_REPOSITORY:?}"
if ! author=$(gh api --jq '.user.login' "repos/$repository/pulls/$pr_number"); then
  echo "PR-Autor konnte nicht geprüft werden; Migration wird abgebrochen." >&2
  exit 1
fi

if ! reviews=$(gh api --paginate --jq \
  '.[] | [(.id // 0 | tostring), .user.login // "", .state, .commit_id // ""] | @tsv' \
  "repos/$repository/pulls/$pr_number/reviews?per_page=100"); then
  echo "PR-Reviews konnten nicht geprüft werden; Migration wird abgebrochen." >&2
  exit 1
fi

approved=$(printf '%s\n' "$reviews" | LC_ALL=C sort -n -t $'\t' -k1,1 | \
  awk -F '\t' -v author="$author" -v expected="$expected_sha" '
    NF >= 4 && ($3 == "APPROVED" || $3 == "CHANGES_REQUESTED" || $3 == "DISMISSED") {
      state[$2] = $3
      commit[$2] = $4
    }
    END {
      for (reviewer in state) {
        if (reviewer != author && state[reviewer] == "APPROVED" && commit[reviewer] == expected) {
          print "true"
          exit
        }
      }
      print "false"
    }
  ')

if [[ "$approved" != "true" ]]; then
  echo "Keine aktuelle Freigabe durch eine andere Person; PR-Migration wird abgebrochen." >&2
  exit 1
fi
