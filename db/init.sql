-- =====================================================================
-- Smart Asset Platform — database schema (PostgreSQL 16 + pgvector)
--
-- Idempotent: safe to run many times. It is used in two places:
--   1. Locally, mounted into postgres-db at /docker-entrypoint-initdb.d
--      (only runs on the FIRST boot of an empty volume —
--       use `docker compose down -v` to re-run it).
--   2. In the cloud, the ai-worker runs this file at startup against
--      Cloud SQL (guarded by an advisory lock), so the schema is
--      managed by the application instead of by hand.
-- =====================================================================

CREATE EXTENSION IF NOT EXISTS vector;

CREATE TABLE IF NOT EXISTS assets (
    id               uuid PRIMARY KEY,
    original_name    text        NOT NULL,
    object_path      text        NOT NULL,              -- uploads/<id>/<safe-name>
    storage_backend  text        NOT NULL CHECK (storage_backend IN ('local', 'gcs')),
    mime_type        text        NOT NULL,
    media_kind       text        NOT NULL CHECK (media_kind IN ('image', 'document', 'audio', 'text')),
    size_bytes       bigint      NOT NULL DEFAULT 0,
    sha256           char(64)    NOT NULL,              -- chain-of-custody fingerprint
    uploader_ip      text,

    -- lifecycle: uploading -> queued -> processing -> (retrying) -> ready | failed
    status           text        NOT NULL DEFAULT 'uploading'
                     CHECK (status IN ('uploading', 'queued', 'processing', 'retrying', 'ready', 'failed')),
    attempts         integer     NOT NULL DEFAULT 0,
    error            text,

    -- AI output (normalised columns + full JSON payload)
    title            text,
    summary          text,
    tags             text[]      NOT NULL DEFAULT '{}',
    transcript       text,
    risk_level       text        CHECK (risk_level IS NULL OR risk_level IN ('none', 'low', 'medium', 'high', 'critical')),
    risk_score       integer     CHECK (risk_score IS NULL OR risk_score BETWEEN 0 AND 100),
    metadata         jsonb       NOT NULL DEFAULT '{}'::jsonb,

    -- Vector space expansion
    text_embedding   vector(768),    -- gemini-embedding-001 (outputDimensionality=768)
    mm_embedding     vector(1408),   -- multimodalembedding@001 (shared image/text space)

    created_at       timestamptz NOT NULL DEFAULT now(),
    updated_at       timestamptz NOT NULL DEFAULT now(),
    processed_at     timestamptz
);

CREATE INDEX IF NOT EXISTS assets_status_idx     ON assets (status);
CREATE INDEX IF NOT EXISTS assets_created_at_idx ON assets (created_at DESC);
CREATE INDEX IF NOT EXISTS assets_risk_idx       ON assets (risk_score DESC NULLS LAST);
CREATE INDEX IF NOT EXISTS assets_metadata_gin   ON assets USING gin (metadata jsonb_path_ops);

-- HNSW indexes: approximate nearest neighbour instead of an exact full scan.
CREATE INDEX IF NOT EXISTS assets_text_embedding_hnsw
    ON assets USING hnsw (text_embedding vector_cosine_ops) WITH (m = 16, ef_construction = 64);
CREATE INDEX IF NOT EXISTS assets_mm_embedding_hnsw
    ON assets USING hnsw (mm_embedding vector_cosine_ops) WITH (m = 16, ef_construction = 64);

-- Append-only audit trail (Evidence Locker chain of custody)
CREATE TABLE IF NOT EXISTS asset_events (
    id          bigserial   PRIMARY KEY,
    asset_id    uuid        NOT NULL REFERENCES assets (id) ON DELETE CASCADE,
    event       text        NOT NULL,
    detail      jsonb       NOT NULL DEFAULT '{}'::jsonb,
    created_at  timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS asset_events_asset_idx ON asset_events (asset_id, created_at);
