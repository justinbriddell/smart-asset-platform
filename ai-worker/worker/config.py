"""Environment-driven configuration (no secrets in code)."""
from __future__ import annotations

import os
from dataclasses import dataclass, field


def _env(key: str, default: str | None = None) -> str | None:
    val = os.environ.get(key)
    return default if val in (None, "") else val


@dataclass(frozen=True)
class Settings:
    env_mode: str = field(default_factory=lambda: "gcp" if _env("ENV_MODE", "local") == "gcp" else "local")
    project: str | None = field(default_factory=lambda: _env("GCP_PROJECT") or _env("GOOGLE_CLOUD_PROJECT"))

    # AI
    ai_provider: str = field(default_factory=lambda: _env("AI_PROVIDER", "vertex" if _env("ENV_MODE") == "gcp" else "mock"))
    gemini_model: str = field(default_factory=lambda: _env("GEMINI_MODEL", "gemini-3.5-flash"))
    gemini_location: str = field(default_factory=lambda: _env("GEMINI_LOCATION", "global"))
    embed_location: str = field(default_factory=lambda: _env("EMBED_LOCATION", "us-central1"))
    text_embed_model: str = field(default_factory=lambda: _env("TEXT_EMBED_MODEL", "gemini-embedding-001"))
    mm_embed_model: str = field(default_factory=lambda: _env("MM_EMBED_MODEL", "multimodalembedding@001"))

    # Storage
    local_storage_root: str = field(default_factory=lambda: _env("LOCAL_STORAGE_ROOT", "/var/www/html/storage"))

    # Database
    db_host: str = field(default_factory=lambda: _env("DB_HOST", "postgres-db"))
    db_port: str = field(default_factory=lambda: _env("DB_PORT", "5432"))
    db_socket: str | None = field(default_factory=lambda: _env("DB_SOCKET"))  # /cloudsql/PROJECT:REGION:INSTANCE
    db_name: str = field(default_factory=lambda: _env("DB_NAME", "assets"))
    db_user: str = field(default_factory=lambda: _env("DB_USER", "appuser"))
    db_pass: str = field(default_factory=lambda: _env("DB_PASS", ""), repr=False)

    # Resilience
    max_attempts: int = field(default_factory=lambda: int(_env("MAX_ATTEMPTS", "5")))
    max_bytes: int = field(default_factory=lambda: int(_env("MAX_UPLOAD_MB", "15")) * 1024 * 1024)

    @property
    def is_gcp(self) -> bool:
        return self.env_mode == "gcp"


settings = Settings()
