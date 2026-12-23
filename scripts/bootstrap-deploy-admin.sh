#!/usr/bin/env bash
set -euo pipefail

missing=()
[[ -n "${HOGCARE_ADMIN_EMAIL:-}" ]] || missing+=(HOGCARE_ADMIN_EMAIL)
[[ -n "${HOGCARE_ADMIN_PASSWORD:-}" ]] || missing+=(HOGCARE_ADMIN_PASSWORD)
[[ -n "${HOGCARE_ADMIN_NAME:-}" ]] || missing+=(HOGCARE_ADMIN_NAME)

if ((${#missing[@]} > 0)); then
  printf '::warning::Bootstrap-Admin übersprungen; Environment-Secrets fehlen: %s\n' "${missing[*]}"
  exit 0
fi

export HOGCARE_BOOTSTRAP_ADMIN_EMAIL="$HOGCARE_ADMIN_EMAIL"
export HOGCARE_BOOTSTRAP_ADMIN_PASSWORD="$HOGCARE_ADMIN_PASSWORD"
export HOGCARE_BOOTSTRAP_ADMIN_NAME="$HOGCARE_ADMIN_NAME"
unset HOGCARE_ADMIN_EMAIL HOGCARE_ADMIN_PASSWORD HOGCARE_ADMIN_NAME

if output=$(php database/bootstrap-admin.php 2>/dev/null); then
  case "$output" in
    "Bootstrap admin created"|"Admin already exists, nothing changed")
      printf '%s\n' "$output"
      ;;
    *)
      printf 'Bootstrap-Admin abgeschlossen; unerwartete CLI-Ausgabe wurde unterdrückt.\n'
      ;;
  esac
else
  printf 'Bootstrap-Admin fehlgeschlagen; Details wurden zum Schutz der Secrets unterdrückt.\n' >&2
  exit 1
fi
