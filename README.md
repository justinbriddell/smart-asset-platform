# Smart Asset Platform: Evidence Locker Edition

**CIS3100 Containerization & AppDev, Final Project** · Justin Briddell · Prof. Justin Shi · Fall 2026

A multimodal "smart asset" management platform. Users upload images, PDFs, audio and text/log files. Containerized microservices process each upload **asynchronously** with **Gemini on Vertex AI**: images get visual tags and OCR, PDFs get summaries, audio gets transcripts, and logs get analysis. The results are stored as JSON in **Cloud SQL (PostgreSQL + pgvector)** and can be searched semantically and cross-modally with HNSW vector indexes.

**Extra credit theme: Evidence Locker.** On top of the media services, every asset gets a security review aimed at SOC and incident-response teams: exposed-secret detection, PII flags, IOC extraction with SIEM CSV export, 0–100 risk scoring, a SHA-256 chain of custody and a Risk Center dashboard. A *Services & Plans* page describes the commercial model.

| | |
|---|---|
| **Live instance** | `https://app-processor-XXXXXXXX-uc.a.run.app` ← *replace after deploy* |
| **Repo** | `https://github.com/<you>/smart-asset-platform` |
| **Step-by-step build guide** | [`docs/STEP-BY-STEP.md`](docs/STEP-BY-STEP.md) |

---

## 1. Architecture

```mermaid
flowchart LR
    U[Browser] -->|upload| APP["app-processor<br/>PHP 8.3 + Apache<br/>Cloud Run (public)"]
    APP -->|1 insert row: uploading| SQL[("Cloud SQL<br/>PostgreSQL 16 + pgvector")]
    APP -->|2 store bytes| GCS[("Cloud Storage<br/>uploads/&lt;id&gt;/file")]
    GCS -->|3 OBJECT_FINALIZE notification| PS{{"Pub/Sub topic<br/>asset-uploads"}}
    PS -->|4 push + OIDC token| W["ai-worker<br/>Python / distroless<br/>Cloud Run (private)"]
    W -->|5 read bytes, verify SHA-256| GCS
    W -->|6 Gemini + embeddings| V["Vertex AI<br/>gemini-3.5-flash<br/>gemini-embedding-001 (768)<br/>multimodalembedding@001 (1408)"]
    W -->|7 JSON + vectors, status=ready| SQL
    PS -. after max retries .-> DLQ{{"dead-letter topic"}}
    U -->|poll /api/assets.php| APP
```

The web request returns as soon as step 2 finishes, so there is **zero synchronous blocking** on AI. Processing status (`uploading → queued → processing → retrying → ready / failed`) appears live on the dashboard.

**Local mode (`ENV_MODE=local`)** runs the same flow under docker-compose. A named Docker volume replaces GCS, the **Pub/Sub emulator** replaces Pub/Sub (PHP publishes a GCS-notification-shaped message), and `pgvector/pgvector:pg16` replaces Cloud SQL. `AI_PROVIDER=mock` lets everything run offline; set `AI_PROVIDER=vertex` to use real Gemini from your laptop.

| Service | Image / runtime | User | Role |
|---|---|---|---|
| `nginx` | `nginx-unprivileged:alpine` | uid 101 | reverse proxy (`proxy_pass http://app-processor:8080`) |
| `app-processor` | multi-stage → `php:8.3-apache` | `www-data` | upload, validation, dashboard, search, Risk Center |
| `ai-worker` | multi-stage → `distroless/python3` | `nonroot` | Pub/Sub push consumer, Gemini, embeddings |
| `postgres-db` | `pgvector/pgvector:pg16` | postgres | metadata, JSONB, vectors (local only) |
| `pubsub-emulator` + `pubsub-init` | gcloud emulator / curl | — | local event broker + topic/subscription setup |

## 2. Rubric map

| Rubric item | Pts | Where it lives |
|---|---|---|
| Multi-stage builds | 10 | `app-processor/Dockerfile` (composer → ext-builder → runtime), `ai-worker/Dockerfile` (builder → **distroless**) |
| Secure non-root execution | 5 | `USER www-data` on port 8080; distroless `nonroot`; `nginx-unprivileged`; code owned by root, read-only to the app |
| docker-compose orchestration | 10 | `docker-compose.yml`: healthchecks, `depends_on` conditions, named bridge network, `:delegated`/`:cached` volumes, `shm_size: 2gb` |
| Zero synchronous blocking | 10 | `upload.php` stores and returns; GCS notification → Pub/Sub → worker |
| Managed serverless (Cloud Run) | 10 | `cloudbuild.yaml` deploy steps; scale-to-zero, private worker |
| Async brokerage via Pub/Sub | 5 | Push subscription with OIDC auth, exponential backoff and a dead-letter topic (`scripts/02-first-deploy.sh`) |
| Native Vertex AI SDK | 10 | `ai-worker/worker/ai.py`: Google Gen AI SDK `genai.Client(vertexai=True)` with structured JSON output |
| JSON schema → Cloud SQL | 10 | `schemas.py` (wire schema + Pydantic validation), tolerant parsing, `metadata jsonb` + normalized columns, app-managed migrations (`ensure_schema`) |
| Zero hardcoded secrets + IAM | 10 | Secret Manager `db-pass` via `--set-secrets`; 4 least-privilege service accounts; no key files (ADC) |
| CI/CD on main merges | 5 | `cloudbuild.yaml` + Cloud Build trigger on `^main$`: tests → build → Artifact Registry → Cloud Run |
| Resilience (file types / rate limits) | 10 | libmagic MIME allow-list, size cap, per-IP upload rate limit, 429 → Pub/Sub retry, `MAX_ATTEMPTS`, DLQ |
| Frontend dashboard | 5 | `index.php` + `static/app.js`: live status badges, counts, risk badges, detail pages |
| **Extra credit** | +20 | Evidence Locker: `scanner.py`, Risk Center (`risk.php`), IOC export (`api/iocs.php`), chain of custody, `plans.php` |
| Advanced: vectors | — | `vector(768)` + `vector(1408)` with HNSW indexes; text→doc, text→image and image→anything search (`search.php`) |

## 3. Run locally (Phase 1 + 2)

Prerequisites: Docker Desktop (or Docker Engine + Compose v2).

```bash
git clone https://github.com/<you>/smart-asset-platform.git && cd smart-asset-platform
cp .env.example .env            # set DB_PASS to a long random string
docker compose up --build       # first build takes a few minutes (the emulator image is large)
```

Open **http://localhost:8080** and upload a `.log` file that contains a fake key, such as `AKIAIOSFODNN7EXAMPLE`. Within seconds it should go from `queued` to `ready` with a **CRITICAL** risk badge.

Useful checks:

```bash
docker compose ps                                   # all services healthy
docker compose logs -f ai-worker                    # watch messages arrive from Pub/Sub
docker compose exec app-processor id                # uid=33(www-data), not root
docker compose exec postgres-db psql -U appuser -d assets -c "select status,count(*) from assets group by 1;"
```

- **Retry demo:** upload any file whose name starts with `ratelimit`. Mock AI raises a simulated 429, the status goes to `retrying`, and after `MAX_ATTEMPTS` it becomes `failed`.
- **Unsupported type demo:** upload a `.zip` or `.exe`. It is rejected with HTTP-415-style messaging before anything is stored.
- **Real Gemini locally:** run `gcloud auth application-default login`, set `AI_PROVIDER=vertex` and `GCP_PROJECT` in `.env`, then `docker compose -f docker-compose.yml -f docker-compose.gcp.yml up`.
- **Reset the database:** `docker compose down -v`. PostgreSQL only runs `init.sql` on an empty volume.

Unit tests (no Docker needed): `cd ai-worker && pip install -r requirements-dev.txt && python -m pytest -q tests`

## 4. Deploy to Google Cloud (Phase 3)

```bash
export PROJECT_ID=<your-project-id>
bash scripts/01-gcp-bootstrap.sh     # APIs, Artifact Registry, bucket, Pub/Sub, Cloud SQL, Secret Manager, IAM
bash scripts/02-first-deploy.sh      # Cloud Build → Artifact Registry → Cloud Run, then push subscription
```

The second script prints the public URL. Then connect the GitHub repo to a **Cloud Build trigger** on branch `^main$`, using `cloudbuild.yaml` and the service account `cloudbuild-deployer-sa`. After that, every merge to `main` tests, builds and redeploys automatically. Click-by-click instructions are in [`docs/STEP-BY-STEP.md`](docs/STEP-BY-STEP.md).

### IAM: least privilege

| Service account | Used by | Roles (narrowest scope available) |
|---|---|---|
| `asset-web-sa` | app-processor | bucket `objectCreator` + `objectViewer`, `cloudsql.client`, `aiplatform.user` (query embeddings), `secretAccessor` on `db-pass` only |
| `asset-pipeline-sa` | ai-worker | bucket `objectViewer`, `cloudsql.client`, `aiplatform.user`, `secretAccessor` on `db-pass` only |
| `pubsub-invoker-sa` | Pub/Sub push | `run.invoker` on **ai-worker only** |
| `cloudbuild-deployer-sa` | CI/CD | `run.developer`, `artifactregistry.writer` on the repo, `serviceAccountUser` on the two runtime SAs, `logging.logWriter` |

The ai-worker has **no public access**: Cloud Run rejects any request without a valid OIDC token from `pubsub-invoker-sa`.

### Environment variables

| Var | app | worker | Notes |
|---|---|---|---|
| `ENV_MODE` | ✓ | ✓ | `local` (volume + emulator) or `gcp` (GCS + Pub/Sub) |
| `AI_PROVIDER` | ✓ | ✓ | `mock` or `vertex` |
| `DB_HOST` / `DB_SOCKET` | ✓ | ✓ | `postgres-db` locally; `/cloudsql/<conn>` on Cloud Run |
| `DB_PASS` | ✓ | ✓ | `.env` locally; Secret Manager on Cloud Run |
| `GCS_BUCKET` | ✓ | | gcp mode |
| `GEMINI_MODEL` | | ✓ | default `gemini-3.5-flash` |
| `MAX_UPLOAD_MB`, `UPLOADS_PER_MINUTE`, `MAX_ATTEMPTS` | ✓ | ✓ | resilience knobs (15 / 10 / 5) |

## 5. Data model

`assets` holds the lifecycle columns, normalized AI fields (`title`, `summary`, `tags text[]`, `transcript`, `risk_level`, `risk_score`), the complete Gemini payload in `metadata jsonb`, `text_embedding vector(768)` and `mm_embedding vector(1408)`, each with an **HNSW** index (`m=16, ef_construction=64`, cosine ops). `asset_events` is the append-only audit trail. See `db/init.sql`.

Gemini returns JSON constrained by `GEMINI_RESPONSE_SCHEMA`. The worker validates it with Pydantic, recovers from code fences or prose, scrubs any secrets, then writes it in one transaction. Invalid output marks the asset `failed` with a reason instead of crashing the worker.

## 6. Troubleshooting

| Symptom | Fix |
|---|---|
| Container exits immediately | `docker compose logs <svc>`; check `.env` has `DB_PASS`; make sure `.sh` files use LF line endings (`git config core.autocrlf input`) |
| 502 Bad Gateway | the app is still starting (nginx waits for the healthcheck); services must use names like `postgres-db`, not `localhost` |
| `relation "assets" does not exist` | `docker compose down -v && docker compose up --build` |
| Assets stuck in `queued` locally | `docker compose logs pubsub-init ai-worker`; the push subscription must point at `http://ai-worker:8080/pubsub/push` |
| 403 / `DefaultCredentialsError` | check `ENV_MODE`; locally run `gcloud auth application-default login` and use the gcp override file; in the cloud check the SA bindings from `01-gcp-bootstrap.sh` |
| Stuck in `queued` on GCP | `gcloud storage buckets notifications list gs://$PROJECT_ID-assets`; check the ai-worker logs for 401/403 (invoker binding) |
| Gemini 404 for model | the model ID isn't available in your project or region; set `_GEMINI_MODEL` in the trigger (e.g. `gemini-3.5-flash-lite`) |

## 7. Cost and cleanup

Cloud Run, Pub/Sub and Storage are effectively free at class scale. **Cloud SQL `db-f1-micro` bills about $9–10/month** even when idle. After grading, run `bash scripts/99-teardown.sh` or delete the project.

## 8. AI assistance

This project was built with help from an AI assistant (Claude). The unedited chat log is linked in the Canvas submission.
