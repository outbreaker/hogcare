#!/usr/bin/env bash
set -euo pipefail

artifact="${1:-dist-package}"
[[ -d "$artifact" ]] || { echo "Deploy-Artefakt fehlt." >&2; exit 1; }

if find "$artifact" -type l -print -quit | grep -q .; then
  echo "Deploy-Artefakt darf keine symbolischen Links enthalten." >&2
  exit 1
fi

while IFS= read -r -d '' directory; do
  relative="${directory#"$artifact"/}"
  case "$relative" in
    api|assets|branding) ;;
    *)
      echo "Nicht freigegebenes Verzeichnis im Deploy-Artefakt: $relative" >&2
      exit 1
      ;;
  esac
done < <(find "$artifact" -mindepth 1 -type d -print0)

while IFS= read -r -d '' file; do
  relative="${file#"$artifact"/}"
  if [[ "$relative" == assets/*/* || "$relative" == branding/*/* ]]; then
    echo "Verschachtelte Dateien unter assets/ oder branding/ sind nicht freigegeben: $relative" >&2
    exit 1
  fi
  case "$relative" in
    index.html|hogcare-config.php|api/health.php|api/bootstrap.php|api/auth-lib.php|api/permissions-lib.php|api/login.php|api/password-reset.php|api/logout.php|api/me.php|api/invitations.php|api/invitations-lib.php|api/invitation-accept.php|api/teams.php|api/teams-lib.php|api/stations.php|api/stations-lib.php|api/cases.php|api/cases-lib.php|api/places.php|api/places-lib.php|api/case-assignments.php|api/case-assignments-lib.php|api/case-contacts.php|api/case-contacts-lib.php|api/case-history.php|api/case-history-lib.php|api/case-clinical.php|api/case-clinical-lib.php|api/clinical-lists.php|api/clinical-lists-lib.php|api/lab.php|api/lab-lib.php|api/medication.php|api/medication-lib.php|api/tasks.php|api/tasks-lib.php|api/members.php|api/members-lib.php|api/retention.php|api/retention-lib.php|api/shifts.php|api/shifts-lib.php|api/feeding-plan.php|api/feeding-plan-lib.php|api/case-alerts.php|api/case-alerts-lib.php|api/statistics.php|api/statistics-lib.php|api/statistics-settings.php|api/statistics-settings-lib.php|api/export.php|api/export-lib.php|api/audit.php|api/audit-lib.php|api/branding.php|api/branding-lib.php|api/known-contacts.php|api/known-contacts-lib.php|api/permissions.php|api/permissions-view-lib.php|api/organisation.php|api/organisation-lib.php|api/case-attachments.php|api/case-attachments-lib.php) ;;    assets/*.js|assets/*.css) ;;    branding/branding.json|branding/*.svg|branding/*.png|branding/*.jpg|branding/*.jpeg|branding/*.webp) ;;
    *)      echo "Nicht freigegebene Datei im Deploy-Artefakt: $relative" >&2
      exit 1
      ;;
  esac
done < <(find "$artifact" -type f -print0)

[[ -s "$artifact/index.html" ]] || { echo "index.html fehlt im Deploy-Artefakt." >&2; exit 1; }
