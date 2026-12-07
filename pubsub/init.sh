#!/bin/sh
# Creates the Pub/Sub topic and a PUSH subscription on the local emulator.
# The emulator then POSTs every published message to the ai-worker,
# exactly like Cloud Pub/Sub does in production.
set -eu

BASE="http://${PUBSUB_EMULATOR_HOST}/v1/projects/${GCP_PROJECT}"

echo "Waiting for Pub/Sub emulator at ${PUBSUB_EMULATOR_HOST}..."
i=0
until curl -sf "http://${PUBSUB_EMULATOR_HOST}" >/dev/null; do
  i=$((i + 1))
  [ "$i" -gt 60 ] && { echo "emulator not reachable"; exit 1; }
  sleep 1
done

echo "Creating topic ${PUBSUB_TOPIC}"
curl -s -X PUT "${BASE}/topics/${PUBSUB_TOPIC}" -H 'Content-Type: application/json' -d '{}' || true
echo

echo "Creating push subscription ${PUBSUB_TOPIC}-push -> ${PUSH_ENDPOINT}"
curl -s -X PUT "${BASE}/subscriptions/${PUBSUB_TOPIC}-push" \
  -H 'Content-Type: application/json' \
  -d "{\"topic\":\"projects/${GCP_PROJECT}/topics/${PUBSUB_TOPIC}\",\"pushConfig\":{\"pushEndpoint\":\"${PUSH_ENDPOINT}\"},\"ackDeadlineSeconds\":600}" || true
echo
echo "Pub/Sub emulator ready."
