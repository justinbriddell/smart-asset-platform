#!/usr/bin/env bash
# Shared settings for the GCP scripts. Edit PROJECT_ID (or export it first).
# Nothing in here is secret.

export PROJECT_ID="${PROJECT_ID:-smartasset-platform}"
export REGION="${REGION:-us-central1}"

export AR_REPO="smart-asset"
export BUCKET="${PROJECT_ID}-assets"
export SQL_INSTANCE="smart-asset-db"
export DB_NAME="assets"
export DB_USER="appuser"
export DB_SECRET="db-pass"
export TOPIC="asset-uploads"
export DLQ_TOPIC="asset-uploads-dlq"
export SUBSCRIPTION="asset-uploads-push"

export APP_SERVICE="app-processor"
export WORKER_SERVICE="ai-worker"

# Least-privilege identities (one per workload)
export WEB_SA="asset-web-sa@${PROJECT_ID}.iam.gserviceaccount.com"
export WORKER_SA="asset-pipeline-sa@${PROJECT_ID}.iam.gserviceaccount.com"
export INVOKER_SA="pubsub-invoker-sa@${PROJECT_ID}.iam.gserviceaccount.com"
export DEPLOY_SA="cloudbuild-deployer-sa@${PROJECT_ID}.iam.gserviceaccount.com"

if [[ "$PROJECT_ID" == CHANGE-ME* ]]; then
  echo "ERROR: set PROJECT_ID in scripts/config.sh or run: export PROJECT_ID=<your-project-id>" >&2
  exit 1
fi
gcloud config set project "$PROJECT_ID" >/dev/null
export PROJECT_NUMBER="$(gcloud projects describe "$PROJECT_ID" --format='value(projectNumber)')"
