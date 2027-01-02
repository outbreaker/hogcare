#!/usr/bin/env bash
set -euo pipefail

target="${1:?FTP-Zielverzeichnis fehlt}"
target="${target%/}"
target_without_leading_slash="${target#/}"

while IFS= read -r entry || [[ -n "$entry" ]]; do
  entry="${entry%$'\r'}"
  [[ -n "$entry" ]] || continue

  case "$entry" in
    "$target"/*) relative="${entry#"$target"/}" ;;
    "$target_without_leading_slash"/*) relative="${entry#"$target_without_leading_slash"/}" ;;
    ./*) relative="${entry#./}" ;;
    /*) echo "Prod-Document-Root enthält nicht freigegebene Dateien; Deploy abgebrochen." >&2; exit 1 ;;
    *) relative="$entry" ;;
  esac

  case "$relative" in
    index.html|hogcare-config.php|api/health.php|api/bootstrap.php|api/auth-lib.php|api/permissions-lib.php|api/login.php|api/password-reset.php|api/logout.php|api/me.php|api/invitations.php|api/invitations-lib.php|api/invitation-accept.php|api/teams.php|api/teams-lib.php|api/stations.php|api/stations-lib.php|api/cases.php|api/cases-lib.php|api/places.php|api/places-lib.php|api/case-assignments.php|api/case-assignments-lib.php|api/case-contacts.php|api/case-contacts-lib.php|api/case-history.php|api/case-history-lib.php|api/case-clinical.php|api/case-clinical-lib.php|api/clinical-lists.php|api/clinical-lists-lib.php|api/lab.php|api/lab-lib.php|api/medication.php|api/medication-lib.php|api/tasks.php|api/tasks-lib.php|api/members.php|api/members-lib.php|api/retention.php|api/retention-lib.php|api/shifts.php|api/shifts-lib.php|api/feeding-plan.php|api/feeding-plan-lib.php|api/case-alerts.php|api/case-alerts-lib.php|api/statistics.php|api/statistics-lib.php|api/export.php|api/export-lib.php|api/audit.php|api/audit-lib.php|api/branding.php|api/branding-lib.php|api/known-contacts.php|api/known-contacts-lib.php|api/permissions.php|api/permissions-view-lib.php|api/organisation.php|api/organisation-lib.php|api/case-attachments.php|api/case-attachments-lib.php) ;;    # Legacy (#259): Der Prod-Deploy laedt ohne --delete hoch.
    # Vorhandene statistics-settings-Dateien bleiben deshalb bis zu
    # einem gesonderten, geprueften Remote-Cleanup remote-seitig
    # erlaubt. Im Deploy-Artefakt sind sie nicht mehr enthalten;
    # check-deploy-artifact.sh lehnt sie weiterhin ab.
    api/statistics-settings.php|api/statistics-settings-lib.php) ;;
    assets/*.js|assets/*.css)      [[ "$relative" != assets/*/* ]] || {
        echo "Prod-Document-Root enthält nicht freigegebene Dateien; Deploy abgebrochen." >&2
        exit 1
      }
      ;;
    hogcare-storage/.htaccess|hogcare-storage/index.html) ;;
    hogcare-storage/*)
      # Laufzeit-Anhaenge im Document Root (FeWo-Muster): nur
      # die exakte Ablagestruktur Hauptordner/Station/Akte/
      # fotos|dokumente/<48 Hex>.<Bild|PDF>, nichts anderes.
      [[ "$relative" =~ ^hogcare-storage/[A-Za-z0-9_-][A-Za-z0-9._-]*/[A-Za-z0-9_-][A-Za-z0-9._-]*/(fotos|dokumente)/[a-f0-9]{48}\.(jpg|jpeg|png|webp|pdf)$ ]] || {
        echo "Prod-Document-Root enthält nicht freigegebene Dateien; Deploy abgebrochen." >&2
        exit 1
      }
      ;;
    branding/branding.json|branding/*.svg|branding/*.png|branding/*.jpg|branding/*.jpeg|branding/*.webp)
      [[ "$relative" != branding/*/* ]] || {
        echo "Prod-Document-Root enthält nicht freigegebene Dateien; Deploy abgebrochen." >&2
        exit 1
      }
      ;;
    *)
      echo "Prod-Document-Root enthält nicht freigegebene Dateien; Deploy abgebrochen." >&2
      exit 1
      ;;
  esac
done
