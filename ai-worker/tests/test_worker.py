"""Unit tests: run with `pytest` from ai-worker/ (no DB, GCS or Gemini needed)."""
import base64
import hashlib
import json
import os

os.environ["WORKER_SKIP_BOOT"] = "1"

import pytest  # noqa: E402

from worker import scanner  # noqa: E402
from worker.ai import MockAI, PermanentAIError, TransientAIError, parse_analysis  # noqa: E402
from worker.config import Settings  # noqa: E402
from worker.main import create_app  # noqa: E402
from worker.processor import Outcome, Processor  # noqa: E402
from worker.schemas import AssetAnalysis  # noqa: E402

AID = "3f2b8c1e-9a4d-4e2f-8b1a-0c9d8e7f6a5b"
OBJ = f"uploads/{AID}/server.log"
LOG = (b"2026-12-01 GET /login from 203.0.113.45\n"
       b"export AWS_ACCESS_KEY_ID=AKIAIOSFODNN7EXAMPLE\n"
       b"password=SuperSecret123!\ncontact: jane.doe@example.com\n")


class FakeDB:
    def __init__(self, row):
        self.row, self.events, self.ready = row, [], None

    def get_asset(self, _id):
        return self.row

    def mark_processing(self, _id):
        self.row["attempts"] += 1
        self.row["status"] = "processing"
        return self.row["attempts"]

    def mark_retrying(self, _id, reason):
        self.row["status"] = "retrying"

    def mark_failed(self, _id, reason):
        self.row["status"], self.row["error"] = "failed", reason

    def mark_ready(self, _id, analysis, metadata, tv, mv):
        self.row["status"] = "ready"
        self.ready = (analysis, metadata, tv, mv)

    def log_event(self, *a):
        self.events.append(a)


class FakeStorage:
    def __init__(self, data):
        self.data = data

    def read(self, bucket, obj):
        return self.data


class RateLimitedAI(MockAI):
    def analyze(self, *a):
        raise TransientAIError("429")


def make(data=LOG, ai=None, kind="text", mime="text/plain", attempts=0, status="queued"):
    row = {"id": AID, "original_name": "server.log", "object_path": OBJ, "mime_type": mime,
           "media_kind": kind, "sha256": hashlib.sha256(data).hexdigest(), "status": status,
           "attempts": attempts}
    db = FakeDB(row)
    return Processor(db, FakeStorage(data), ai or MockAI(), Settings()), db


EVENT = {"eventType": "OBJECT_FINALIZE", "bucketId": "local", "objectId": OBJ}


# ---------- scanner ----------
def test_scanner_finds_and_redacts_secrets_pii_iocs():
    res = scanner.scan_text(LOG.decode())
    types = {f.type for f in res.secrets}
    assert {"aws_access_key", "password_assignment"} <= types
    assert all("AKIAIOSFODNN7EXAMPLE" not in f.value_redacted for f in res.secrets)
    assert any(f.type == "email" for f in res.pii)
    assert any(i.type == "ip" and i.value == "203.0.113.45" for i in res.iocs)
    assert res.risk_level in ("high", "critical")


def test_luhn_filters_random_numbers():
    assert not scanner.scan_text("order 1234 5678 9012 3456").pii
    assert scanner.scan_text("card 4111 1111 1111 1111").pii


def test_merge_forces_redaction_and_risk_floor():
    a = AssetAnalysis.model_validate({"title": "t", "summary": "s", "security": {
        "risk_score": 5, "risk_level": "low",
        "secrets": [{"type": "api_token", "value_redacted": "sk_live_abcdefghijklmnop"}]}})
    out = scanner.merge(a, None)
    assert "*" in out.security.secrets[0].value_redacted
    assert out.security.risk_score >= 75 and out.security.risk_level == "high"


# ---------- graceful JSON parsing ----------
def test_parse_analysis_tolerates_fences_and_prose():
    raw = 'Sure! ```json\n{"title":"X","summary":"Y","tags":["A","a","b"],"security":{"risk_level":"WEIRD"}}\n```'
    a = parse_analysis(raw)
    assert a.tags == ["a", "b"] and a.security.risk_level == "none"


def test_parse_analysis_rejects_garbage():
    with pytest.raises(PermanentAIError):
        parse_analysis("no json here")


# ---------- processor state machine ----------
def test_happy_path_text_asset():
    p, db = make()
    assert p.handle(EVENT) is Outcome.DONE
    analysis, meta, _, _ = db.ready
    assert db.row["status"] == "ready"
    assert analysis.security.secrets and meta["provider"] == "mock"
    stored = json.dumps(meta)
    assert "AKIAIOSFODNN7EXAMPLE" not in stored and "SuperSecret123!" not in stored


def test_duplicate_delivery_is_skipped():
    p, db = make(status="ready")
    assert p.handle(EVENT) is Outcome.SKIPPED


def test_integrity_mismatch_fails_permanently():
    p, db = make()
    db.row["sha256"] = "0" * 64
    assert p.handle(EVENT) is Outcome.FAILED
    assert "Integrity" in db.row["error"]


def test_rate_limit_retries_then_gives_up():
    p, db = make(ai=RateLimitedAI())
    assert p.handle(EVENT) is Outcome.RETRY and db.row["status"] == "retrying"
    db.row["attempts"] = 4  # next attempt is the 5th (MAX_ATTEMPTS default)
    assert p.handle(EVENT) is Outcome.FAILED and db.row["status"] == "failed"


def test_non_upload_objects_and_events_are_ignored():
    p, _ = make()
    assert p.handle({"eventType": "OBJECT_DELETE", "objectId": OBJ}) is Outcome.SKIPPED
    assert p.handle({"eventType": "OBJECT_FINALIZE", "objectId": "random/file.txt"}) is Outcome.SKIPPED


# ---------- HTTP push contract ----------
def _envelope(attrs):
    return {"message": {"messageId": "1", "attributes": attrs,
                        "data": base64.b64encode(json.dumps({"name": OBJ}).encode()).decode()},
            "subscription": "projects/p/subscriptions/s"}


def test_push_endpoint_status_codes():
    p, _ = make()
    client = create_app(processor=p).test_client()
    assert client.post("/pubsub/push", json=_envelope(EVENT)).status_code == 200
    assert client.post("/pubsub/push", data="junk").status_code == 204

    p2, _ = make(ai=RateLimitedAI())
    client2 = create_app(processor=p2).test_client()
    assert client2.post("/pubsub/push", json=_envelope(EVENT)).status_code == 429
    assert client2.get("/healthz").status_code == 200
