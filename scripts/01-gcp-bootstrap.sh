#!/usr/bin/env bash
# =====================================================================
# One-time infrastructure + IAM setup. Safe to re-run (idempotent-ish).
#   bash scripts/01-gcp-bootstrap.sh
# Takes ~10-15 min (Cloud SQL creation is the slow part).
# =====================================================================
set -euo pipefail
source "$(dirname "$0")/config.sh"

say() { printf '\n\033[1;34m==> %s\033[0m\n' "$*"; }
exists() { "$@" >/dev/null 2>&1; }

say "Enabling APIs"
gcloud services enable \
  run.googleapis.com cloudbuild.googleapis.com artifactregistry.googleapis.com \
  sqladmin.googleapis.com pubsub.googleapis.com storage.googleapis.com \
  aiplatform.googleapis.com secretmanager.googleapis.com iam.googleapis.com

say "Artifact Registry repo: $AR_REPO"
exists gcloud artifacts repositories describe "$AR_REPO" --location="$REGION" || \
  gcloud artifacts repositories create "$AR_REPO" --repository-format=docker --location="$REGION" \
    --description="Smart Asset Platform images"

say "Cloud Storage bucket: gs://$BUCKET (private, uniform access)"
exists gcloud storage buckets describe "gs://$BUCKET" || \
  gcloud storage buckets create "gs://$BUCKET" --location="$REGION" \
    --uniform-bucket-level-access --public-access-prevention

say "Pub/Sub topics: $TOPIC (+ dead-letter $DLQ_TOPIC)"
exists gcloud pubsub topics describe "$TOPIC"     || gcloud pubsub topics create "$TOPIC"
exists gcloud pubsub topics describe "$DLQ_TOPIC" || gcloud pubsub topics create "$DLQ_TOPIC"
exists gcloud pubsub subscriptions describe "${DLQ_TOPIC}-hold" || \
  gcloud pubsub subscriptions create "${DLQ_TOPIC}-hold" --topic="$DLQ_TOPIC" --message-retention-duration=7d

say "GCS -> Pub/Sub notification (OBJECT_FINALIZE on uploads/)"
GCS_AGENT="$(gcloud storage service-agent --project="$PROJECT_ID")"
for i in $(seq 1 20); do
  gcloud pubsub topics add-iam-policy-binding "$TOPIC" --member="serviceAccount:${GCS_AGENT}" --role=roles/pubsub.publisher >/dev/null 2>&1 && break
  echo "  GCS agent not visible to IAM yet (try $i/20), waiting 30s..."; sleep 30
done
if ! gcloud storage buckets notifications list "gs://$BUCKET" --format='value(topic)' 2>/dev/null | grep -q "$TOPIC"; then
  gcloud storage buckets notifications create "gs://$BUCKET" --topic="$TOPIC" \
    --event-types=OBJECT_FINALIZE --object-prefix=uploads/ --payload-format=json
fi

say "Cloud SQL (PostgreSQL 16, smallest tier) — this takes several minutes"
exists gcloud sql instances describe "$SQL_INSTANCE" || \
  gcloud sql instances create "$SQL_INSTANCE" --database-version=POSTGRES_16 \
    --edition=enterprise --tier=db-f1-micro --region="$REGION" \
    --storage-size=10 --storage-auto-increase --availability-type=zonal
exists gcloud sql databases describe "$DB_NAME" --instance="$SQL_INSTANCE" || \
  gcloud sql databases create "$DB_NAME" --instance="$SQL_INSTANCE"

say "Database password -> Secret Manager (never printed, never in git)"
if ! exists gcloud secrets describe "$DB_SECRET"; then
  DB_PASS="$(openssl rand -base64 30 | tr -d '/+=' | cut -c1-32)"
  printf '%s' "$DB_PASS" | gcloud secrets create "$DB_SECRET" --replication-policy=automatic --data-file=-
  gcloud sql users create "$DB_USER" --instance="$SQL_INSTANCE" --password="$DB_PASS"
  unset DB_PASS
else
  echo "secret $DB_SECRET already exists (keeping existing password)"
fi

say "Service accounts (one identity per workload)"
for sa in asset-web-sa asset-pipeline-sa pubsub-invoker-sa cloudbuild-deployer-sa; do
  exists gcloud iam service-accounts describe "${sa}@${PROJECT_ID}.iam.gserviceaccount.com" || \
    gcloud iam service-accounts create "$sa" --display-name="$sa"
done
sleep 10  # IAM propagation

bind_project() { gcloud projects add-iam-policy-binding "$PROJECT_ID" --member="serviceAccount:$1" --role="$2" --condition=None >/dev/null; }
bind_bucket()  { gcloud storage buckets add-iam-policy-binding "gs://$BUCKET" --member="serviceAccount:$1" --role="$2" >/dev/null; }
bind_secret()  { gcloud secrets add-iam-policy-binding "$DB_SECRET" --member="serviceAccount:$1" --role=roles/secretmanager.secretAccessor >/dev/null; }

say "IAM: asset-web-sa (web tier) — write uploads, read for preview, query DB, query embeddings"
bind_bucket  "$WEB_SA" roles/storage.objectCreator
bind_bucket  "$WEB_SA" roles/storage.objectViewer
bind_project "$WEB_SA" roles/cloudsql.client
bind_project "$WEB_SA" roles/aiplatform.user
bind_secret  "$WEB_SA"

say "IAM: asset-pipeline-sa (ai-worker) — read uploads, call Gemini, write DB"
bind_bucket  "$WORKER_SA" roles/storage.objectViewer
bind_project "$WORKER_SA" roles/cloudsql.client
bind_project "$WORKER_SA" roles/aiplatform.user
bind_secret  "$WORKER_SA"

say "IAM: Pub/Sub service agent can publish to the dead-letter topic"
PUBSUB_AGENT="service-${PROJECT_NUMBER}@gcp-sa-pubsub.iam.gserviceaccount.com"
gcloud pubsub topics add-iam-policy-binding "$DLQ_TOPIC" \
  --member="serviceAccount:${PUBSUB_AGENT}" --role=roles/pubsub.publisher >/dev/null

say "IAM: cloudbuild-deployer-sa (CI/CD) — push images, deploy Cloud Run, act as runtime SAs"
gcloud artifacts repositories add-iam-policy-binding "$AR_REPO" --location="$REGION" \
  --member="serviceAccount:$DEPLOY_SA" --role=roles/artifactregistry.writer >/dev/null
bind_project "$DEPLOY_SA" roles/run.developer
bind_project "$DEPLOY_SA" roles/logging.logWriter
for rt in "$WEB_SA" "$WORKER_SA"; do
  gcloud iam service-accounts add-iam-policy-binding "$rt" \
    --member="serviceAccount:$DEPLOY_SA" --role=roles/iam.serviceAccountUser >/dev/null
done
# Source bucket used by `gcloud builds submit`
exists gcloud storage buckets describe "gs://${PROJECT_ID}_cloudbuild" || \
  gcloud storage buckets create "gs://${PROJECT_ID}_cloudbuild" --location="$REGION" --uniform-bucket-level-access
gcloud storage buckets add-iam-policy-binding "gs://${PROJECT_ID}_cloudbuild" \
  --member="serviceAccount:$DEPLOY_SA" --role=roles/storage.objectViewer >/dev/null

say "Bootstrap complete. Next: bash scripts/02-first-deploy.sh"
