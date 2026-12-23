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

error_file=$(mktemp)
trap 'rm -f "$error_file"' EXIT
if output=$(php database/bootstrap-admin.php 2>"$error_file"); then
  case "$output" in
    "Bootstrap admin created"|"Admin already exists, nothing changed")
      printf '%s\n' "$output"
      ;;
    *)
      printf 'Bootstrap-Admin abgeschlossen; unerwartete CLI-Ausgabe wurde unterdrückt.\n'
      ;;
  esac
else
  category=$(sed -n 's/^HOGCARE_BOOTSTRAP_ERROR=\([a-z_]*\)$/\1/p' "$error_file" | head -n 1)
  case "$category" in
    missing_env|invalid_email|invalid_name|invalid_password|existing_user|tenant_failed|db_connection|db_schema_missing|db_constraint|db_error|bootstrap_failed)
      printf 'Bootstrap-Admin fehlgeschlagen; Fehlerkategorie: %s (Details zum Schutz der Secrets unterdrückt).\n' "$category" >&2
      ;;
    *)
      printf 'Bootstrap-Admin fehlgeschlagen; Fehlerkategorie: unknown (Details zum Schutz der Secrets unterdrückt).\n' >&2
      ;;
  esac
  exit 1
fi
