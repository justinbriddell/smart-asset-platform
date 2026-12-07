#!/usr/bin/env bash
# =====================================================================
# First deployment: build + push + deploy via Cloud Build, then wire
# Pub/Sub push delivery to the private ai-worker.
#   bash scripts/02-first-deploy.sh
# Later deployments happen automatically on every merge to main.
# =====================================================================
set -euo pipefail
source "$(dirname "$0")/config.sh"
cd "$(dirname "$0")/.."

say() { printf '\n\033[1;34m==> %s\033[0m\n' "$*"; }

say "Building and deploying with Cloud Build (same pipeline as CI/CD)"
gcloud builds submit . --config=cloudbuild.yaml --region="$REGION" \
  --service-account="projects/${PROJECT_ID}/serviceAccounts/${DEPLOY_SA}"

APP_URL="$(gcloud run services describe "$APP_SERVICE" --region="$REGION" --format='value(status.url)')"
WORKER_URL="$(gcloud run services describe "$WORKER_SERVICE" --region="$REGION" --format='value(status.url)')"

say "Public access for the web app only"
gcloud run services add-iam-policy-binding "$APP_SERVICE" --region="$REGION" \
  --member=allUsers --role=roles/run.invoker >/dev/null

say "Worker stays private: only pubsub-invoker-sa may call it"
gcloud run services add-iam-policy-binding "$WORKER_SERVICE" --region="$REGION" \
  --member="serviceAccount:$INVOKER_SA" --role=roles/run.invoker >/dev/null

say "Push subscription with OIDC auth, exponential backoff and dead-lettering"
if gcloud pubsub subscriptions describe "$SUBSCRIPTION" >/dev/null 2>&1; then
  gcloud pubsub subscriptions update "$SUBSCRIPTION" --push-endpoint="${WORKER_URL}/pubsub/push" \
    --push-auth-service-account="$INVOKER_SA"
else
  gcloud pubsub subscriptions create "$SUBSCRIPTION" --topic="$TOPIC" \
    --push-endpoint="${WORKER_URL}/pubsub/push" \
    --push-auth-service-account="$INVOKER_SA" \
    --ack-deadline=600 \
    --min-retry-delay=10s --max-retry-delay=600s \
    --dead-letter-topic="$DLQ_TOPIC" --max-delivery-attempts=10
fi
PUBSUB_AGENT="service-${PROJECT_NUMBER}@gcp-sa-pubsub.iam.gserviceaccount.com"
gcloud pubsub subscriptions add-iam-policy-binding "$SUBSCRIPTION" \
  --member="serviceAccount:${PUBSUB_AGENT}" --role=roles/pubsub.subscriber >/dev/null

say "DONE"
echo "Web app (submit this URL):  $APP_URL"
echo "Worker (private):           $WORKER_URL"
