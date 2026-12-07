"""Core pipeline: one storage event in -> one fully analysed asset row out.

Dependencies (db, storage, ai) are injected so the logic is unit-testable
without a database, a bucket or Gemini.
"""
from __future__ import annotations

import hashlib
import logging
import re
import time
from enum import Enum

from . import scanner
from .ai import PermanentAIError, TransientAIError

log = logging.getLogger(__name__)

UUID_RX = re.compile(r"^uploads/([0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12})/[^/]+$")
SUPPORTED_KINDS = {"image", "document", "audio", "text"}
MM_IMAGE_MIMES = {"image/jpeg", "image/png"}   # formats multimodalembedding@001 accepts directly


class Outcome(str, Enum):
    DONE = "done"        # processed -> ack (2xx)
    SKIPPED = "skipped"  # nothing to do / duplicate -> ack (2xx)
    FAILED = "failed"    # permanent failure recorded -> ack (2xx), never retry
    RETRY = "retry"      # transient -> nack (429) so Pub/Sub retries with backoff


class Processor:
    def __init__(self, db, storage, ai, settings):
        self.db, self.storage, self.ai, self.s = db, storage, ai, settings

    def handle(self, attributes: dict) -> Outcome:
        if attributes.get("eventType") != "OBJECT_FINALIZE":
            log.info("ignoring event type %s", attributes.get("eventType"))
            return Outcome.SKIPPED

        object_id = attributes.get("objectId", "")
        bucket = attributes.get("bucketId", "")
        m = UUID_RX.match(object_id)
        if not m:
            log.warning("object %r is not an asset upload; ignoring", object_id)
            return Outcome.SKIPPED
        asset_id = m.group(1)

        row = self.db.get_asset(asset_id)
        if row is None:
            log.warning("no DB row for %s; ignoring orphan object", asset_id)
            return Outcome.SKIPPED
        if row["status"] == "ready":
            log.info("asset %s already processed (duplicate delivery)", asset_id)
            return Outcome.SKIPPED

        kind, mime, name = row["media_kind"], row["mime_type"], row["original_name"]
        if kind not in SUPPORTED_KINDS:
            self.db.mark_failed(asset_id, f"Unsupported media kind: {kind}")
            return Outcome.FAILED

        attempt = self.db.mark_processing(asset_id)
        started = time.monotonic()
        try:
            data = self.storage.read(bucket, object_id)
            if len(data) > self.s.max_bytes:
                raise PermanentAIError("File exceeds size limit")

            digest = hashlib.sha256(data).hexdigest()
            if digest != row["sha256"].strip():
                raise PermanentAIError("Integrity check failed: SHA-256 differs from upload fingerprint")
            self.db.log_event(asset_id, "integrity_verified", {"sha256": digest})

            pre = None
            if kind == "text":
                pre = scanner.scan_text(data.decode("utf-8", "replace"))

            analysis = self.ai.analyze(kind, mime, data, name)
            analysis = scanner.merge(analysis, pre)

            text_vec, mm_vec, warnings = self._embeddings(kind, mime, data, analysis)

            metadata = analysis.model_dump()
            metadata.update({
                "model": getattr(self.ai, "model", self.ai.name),
                "provider": self.ai.name,
                "attempt": attempt,
                "duration_ms": int((time.monotonic() - started) * 1000),
                "warnings": warnings,
            })
            self.db.mark_ready(asset_id, analysis, metadata, text_vec, mm_vec)
            log.info("asset %s ready (%s, risk=%s)", asset_id, kind, analysis.security.risk_level)
            return Outcome.DONE

        except TransientAIError as exc:
            if attempt >= self.s.max_attempts:
                self.db.mark_failed(asset_id, f"Gave up after {attempt} attempts: {exc}")
                return Outcome.FAILED
            self.db.mark_retrying(asset_id, f"Attempt {attempt} rate-limited/unavailable: {exc}")
            return Outcome.RETRY
        except (PermanentAIError, FileNotFoundError, ValueError) as exc:
            self.db.mark_failed(asset_id, str(exc))
            return Outcome.FAILED
        except Exception as exc:  # unknown -> treat as transient, bounded by max_attempts
            log.exception("unexpected error on %s", asset_id)
            if attempt >= self.s.max_attempts:
                self.db.mark_failed(asset_id, f"Unexpected error: {exc}")
                return Outcome.FAILED
            self.db.mark_retrying(asset_id, f"Unexpected error: {exc}")
            return Outcome.RETRY

    def _embeddings(self, kind, mime, data, analysis):
        """Vectors are best-effort: a failure degrades search, not ingestion."""
        warnings = []
        doc_text = "\n".join(filter(None, [
            analysis.title, analysis.summary, " ".join(analysis.tags),
            (analysis.transcript or "")[:4000], (analysis.extracted_text or "")[:1500],
        ]))
        text_vec = mm_vec = None
        try:
            text_vec = self.ai.embed_text(doc_text)
        except TransientAIError:
            raise
        except Exception as exc:
            warnings.append(f"text embedding skipped: {exc}")
        try:
            if kind == "image" and mime in MM_IMAGE_MIMES:
                mm_vec = self.ai.embed_multimodal(image=data)
            else:
                mm_vec = self.ai.embed_multimodal(text=f"{analysis.title}. {analysis.summary}")
        except TransientAIError:
            raise
        except Exception as exc:
            warnings.append(f"multimodal embedding skipped: {exc}")
        return text_vec, mm_vec, warnings
