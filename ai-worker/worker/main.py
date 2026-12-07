"""HTTP entrypoint for the ai-worker (Cloud Run service / local container).

Pub/Sub PUSH delivers each message as an HTTP POST. The status code we
return IS the acknowledgement:
    2xx -> ack (done, skipped, or permanently failed)
    429 -> nack, Pub/Sub redelivers with exponential backoff
On Cloud Run the service is private (--no-allow-unauthenticated); only the
pubsub-invoker service account, via an OIDC token, can call it.
"""
from __future__ import annotations

import base64
import json
import logging
import os

from flask import Flask, jsonify, request

from .ai import make_ai
from .config import settings
from .db import Database
from .processor import Outcome, Processor
from .storage import StorageReader

logging.basicConfig(level=os.environ.get("LOG_LEVEL", "INFO"),
                    format="%(asctime)s %(levelname)s %(name)s %(message)s")
log = logging.getLogger("ai-worker")


def create_app(processor: Processor | None = None, db: Database | None = None) -> Flask:
    app = Flask(__name__)

    if processor is None:
        db = db or Database(settings)
        try:
            db.ensure_schema()
        except Exception:  # DB may still be booting; requests will retry anyway
            log.exception("schema check failed at startup")
        processor = Processor(db, StorageReader(settings), make_ai(settings), settings)
        log.info("ai-worker started: mode=%s ai=%s model=%s", settings.env_mode,
                 processor.ai.name, getattr(processor.ai, "model", "-"))

    app.config["processor"] = processor

    @app.get("/healthz")
    def healthz():
        return "ok", 200

    @app.post("/pubsub/push")
    def pubsub_push():
        envelope = request.get_json(silent=True)
        if not envelope or "message" not in envelope:
            log.warning("malformed push envelope; acking to avoid poison-message loop")
            return "", 204

        msg = envelope["message"]
        attrs = msg.get("attributes") or {}
        if not attrs.get("objectId") and msg.get("data"):
            # Fallback: derive attributes from the JSON object resource
            try:
                obj = json.loads(base64.b64decode(msg["data"]))
                attrs = {"eventType": "OBJECT_FINALIZE", "bucketId": obj.get("bucket", ""),
                         "objectId": obj.get("name", "")}
            except (ValueError, TypeError):
                log.warning("undecodable message data; acking")
                return "", 204

        log.info("received message %s for %s", msg.get("messageId"), attrs.get("objectId"))
        outcome = app.config["processor"].handle(attrs)

        if outcome is Outcome.RETRY:
            return jsonify(outcome=outcome.value), 429
        return jsonify(outcome=outcome.value), 200

    return app


# gunicorn entrypoint: worker.main:app
app = create_app() if os.environ.get("WORKER_SKIP_BOOT") != "1" else Flask(__name__)
