#!/usr/bin/env bash
# Deletes billable resources AFTER the project is graded (Cloud SQL bills hourly).
set -euo pipefail
source "$(dirname "$0")/config.sh"
read -r -p "Delete Cloud Run services, Cloud SQL, bucket and topics in ${PROJECT_ID}? [y/N] " ok
[[ "$ok" == "y" ]] || exit 0
gcloud run services delete "$APP_SERVICE"    --region="$REGION" -q || true
gcloud run services delete "$WORKER_SERVICE" --region="$REGION" -q || true
gcloud pubsub subscriptions delete "$SUBSCRIPTION" "${DLQ_TOPIC}-hold" -q || true
gcloud pubsub topics delete "$TOPIC" "$DLQ_TOPIC" -q || true
gcloud sql instances delete "$SQL_INSTANCE" -q || true
gcloud storage rm -r "gs://$BUCKET" || true
echo "Done. (Or simply delete the whole project: gcloud projects delete $PROJECT_ID)"
