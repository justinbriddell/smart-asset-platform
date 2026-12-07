"""Thin persistence layer (psycopg 3). All writes are parameterised."""
from __future__ import annotations

import json
import logging
from contextlib import contextmanager
from pathlib import Path

from .config import Settings

log = logging.getLogger(__name__)
SCHEMA_FILE = Path(__file__).with_name("schema.sql")
SCHEMA_LOCK_ID = 4378_2026  # advisory lock key so only one instance migrates at a time


def vec(values) -> str | None:
    if not values:
        return None
    return "[" + ",".join(f"{float(v):.7f}" for v in values) + "]"


class Database:
    def __init__(self, settings: Settings):
        self.s = settings

    @contextmanager
    def conn(self):
        import psycopg
        from psycopg.rows import dict_row

        kwargs = dict(dbname=self.s.db_name, user=self.s.db_user, password=self.s.db_pass,
                      connect_timeout=10, row_factory=dict_row, autocommit=True)
        if self.s.db_socket:
            kwargs["host"] = self.s.db_socket       # Cloud SQL unix socket directory
        else:
            kwargs.update(host=self.s.db_host, port=self.s.db_port)
        with psycopg.connect(**kwargs) as c:
            yield c

    # ---- schema management ----
    def ensure_schema(self) -> None:
        if not SCHEMA_FILE.exists():
            log.warning("schema.sql not found; skipping migration")
            return
        sql = SCHEMA_FILE.read_text()
        with self.conn() as c:
            c.execute("SELECT pg_advisory_lock(%s)", (SCHEMA_LOCK_ID,))
            try:
                c.execute(sql)
            finally:
                c.execute("SELECT pg_advisory_unlock(%s)", (SCHEMA_LOCK_ID,))
        log.info("schema ensured")

    def ping(self) -> bool:
        with self.conn() as c:
            c.execute("SELECT 1")
        return True

    # ---- asset state machine ----
    def get_asset(self, asset_id: str):
        with self.conn() as c:
            return c.execute(
                "SELECT id::text, original_name, object_path, mime_type, media_kind, sha256, status, attempts "
                "FROM assets WHERE id = %s", (asset_id,)
            ).fetchone()

    def mark_processing(self, asset_id: str) -> int:
        with self.conn() as c:
            row = c.execute(
                "UPDATE assets SET status = 'processing', attempts = attempts + 1, error = NULL, updated_at = now() "
                "WHERE id = %s AND status <> 'ready' RETURNING attempts", (asset_id,)
            ).fetchone()
            self._event(c, asset_id, "processing", {"attempt": row["attempts"] if row else None})
            return row["attempts"] if row else 0

    def mark_retrying(self, asset_id: str, reason: str) -> None:
        with self.conn() as c:
            c.execute("UPDATE assets SET status = 'retrying', error = %s, updated_at = now() WHERE id = %s",
                      (reason[:500], asset_id))
            self._event(c, asset_id, "retrying", {"reason": reason[:500]})

    def mark_failed(self, asset_id: str, reason: str) -> None:
        with self.conn() as c:
            c.execute("UPDATE assets SET status = 'failed', error = %s, updated_at = now() WHERE id = %s",
                      (reason[:500], asset_id))
            self._event(c, asset_id, "failed", {"reason": reason[:500]})

    def mark_ready(self, asset_id: str, analysis, metadata: dict, text_vec, mm_vec) -> None:
        with self.conn() as c:
            c.execute(
                """UPDATE assets SET
                       status = 'ready', error = NULL,
                       title = %s, summary = %s, tags = %s, transcript = %s,
                       risk_level = %s, risk_score = %s,
                       metadata = %s::jsonb,
                       text_embedding = %s::vector, mm_embedding = %s::vector,
                       processed_at = now(), updated_at = now()
                   WHERE id = %s""",
                (analysis.title[:300], analysis.summary, analysis.tags, analysis.transcript,
                 analysis.security.risk_level, analysis.security.risk_score,
                 json.dumps(metadata), vec(text_vec), vec(mm_vec), asset_id),
            )
            self._event(c, asset_id, "ready", {
                "model": metadata.get("model"), "risk_level": analysis.security.risk_level,
                "secrets": len(analysis.security.secrets), "pii": len(analysis.security.pii),
                "iocs": len(analysis.security.iocs),
            })

    def log_event(self, asset_id: str, event: str, detail: dict) -> None:
        with self.conn() as c:
            self._event(c, asset_id, event, detail)

    @staticmethod
    def _event(c, asset_id: str, event: str, detail: dict) -> None:
        c.execute("INSERT INTO asset_events (asset_id, event, detail) VALUES (%s, %s, %s::jsonb)",
                  (asset_id, event, json.dumps(detail)))
