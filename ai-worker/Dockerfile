# syntax=docker/dockerfile:1.7
# =====================================================================
# ai-worker — Python Pub/Sub push consumer (Gemini via Vertex AI)
# Build context is the REPO ROOT (so db/init.sql can be baked in):
#   docker build -f ai-worker/Dockerfile .
#
# Multi-stage:
#   1. builder : full Python + pip, installs wheels into /install
#   2. runtime : Google "distroless" Python — no shell, no package
#                manager, no pip, runs as the built-in "nonroot" user
# The distroless python3-debian12 image ships Python 3.11, so the
# builder uses 3.11 too (matching ABI for compiled wheels).
# =====================================================================

# ---------- Stage 1: dependencies ----------
FROM python:3.11-slim-bookworm AS builder
ENV PIP_NO_CACHE_DIR=1 PIP_DISABLE_PIP_VERSION_CHECK=1
WORKDIR /build
COPY ai-worker/requirements.txt .
RUN pip install --target=/install -r requirements.txt

# Upload mount point owned by www-data (uid 33) so the PHP container
# can write to the shared volume regardless of which container starts first.
RUN mkdir -p /stage/var/www/html/storage/uploads

# ---------- Stage 2: runtime ----------
FROM gcr.io/distroless/python3-debian12:nonroot AS runtime

ENV PYTHONPATH=/app/deps:/app \
    PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1 \
    PORT=8080

COPY --from=builder /install /app/deps
COPY --from=builder --chown=33:33 /stage/var/www/html/storage/uploads /var/www/html/storage/uploads
COPY ai-worker/worker /app/worker
COPY db/init.sql /app/worker/schema.sql

WORKDIR /app
USER nonroot
EXPOSE 8080

# Exec form (no shell in distroless). gunicorn binds to $PORT automatically.
# 1 worker x 4 threads; long timeout because Gemini calls on audio/PDF can take a while.
ENTRYPOINT ["python3", "-m", "gunicorn", "--workers=1", "--threads=4", "--timeout=600", \
            "--access-logfile=-", "worker.main:app"]
