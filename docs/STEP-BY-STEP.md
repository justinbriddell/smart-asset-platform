# Step-by-step build and submission guide

Due **Tue 12/15/2026**. Each step ends with a ✅ check and the 📸 screenshots to capture for your write-up and demo.

> Keep using the **same AI chat** for the whole project. Submission item (c) is an *un-edited* chat log for the entire project duration, so one continuous thread is easiest to share.

---

## Day 1 (Mon 12/7): get the code running locally

1. **Install tools:** Docker Desktop, Git, and the Google Cloud CLI (`gcloud`), from https://cloud.google.com/sdk/docs/install.
2. **Create the GitHub repo** `smart-asset-platform` (private is fine). Unzip the project and push it:
   ```bash
   cd smart-asset-platform
   git init -b main && git add . && git commit -m "Initial Smart Asset Platform"
   git remote add origin https://github.com/<you>/smart-asset-platform.git
   git push -u origin main
   ```
   On Windows, run `git config core.autocrlf input` **before** committing, so the shell scripts keep LF line endings.
3. **Start the stack:**
   ```bash
   cp .env.example .env      # edit DB_PASS
   docker compose up --build
   ```
4. Open http://localhost:8080 and run these four checks:
   - upload a JPG, a PDF, an MP3 and a `.log` containing `AKIAIOSFODNN7EXAMPLE` and `password=Hunter2Hunter2`
   - upload a `.zip` and confirm it is rejected
   - upload `ratelimit-test.txt` and watch it go `retrying` → `failed`
   - open the Risk Center and export the IOC CSV

✅ All four checks work and `docker compose ps` shows every service healthy.
📸 Dashboard with mixed statuses; the rejected-file message; `docker compose ps`; `docker compose exec app-processor id` (shows www-data); `docker images` (image sizes).

---

## Day 2 (Tue 12/8): Google Cloud account and project

1. Go to https://console.cloud.google.com. Activate the **free trial ($300 credit)**, or use the class or education credits if Prof. Shi provided a coupon. A billing account is required for Cloud Run, Cloud SQL and Vertex AI even on credits.
2. Create a project, e.g. `smart-asset-jb`. Note the **Project ID**, which may get a numeric suffix.
3. Log in from your terminal:
   ```bash
   gcloud auth login
   gcloud auth application-default login
   gcloud config set project <PROJECT_ID>
   ```
4. **Optional:** test real Gemini locally first. Set `AI_PROVIDER=vertex` and `GCP_PROJECT=<PROJECT_ID>` in `.env` (enable the Vertex AI API first, or run step 1 of Day 3), then:
   ```bash
   docker compose -f docker-compose.yml -f docker-compose.gcp.yml up
   ```

✅ `gcloud config list` shows your project.

---

## Day 3 (Wed 12/9): provision infrastructure and IAM

```bash
export PROJECT_ID=<PROJECT_ID>
bash scripts/01-gcp-bootstrap.sh
```

This takes 10–15 minutes, mostly Cloud SQL. It creates the APIs, Artifact Registry, the private bucket with an **OBJECT_FINALIZE → Pub/Sub** notification, topics plus a dead-letter topic, Cloud SQL Postgres 16, the DB password in Secret Manager, and the 4 least-privilege service accounts.

✅ In the console you can see the Cloud SQL instance, the bucket, the topic and 4 service accounts under IAM → Service Accounts.
📸 IAM page showing the service accounts and their roles; Secret Manager showing `db-pass`; and `gcloud storage buckets notifications list gs://$PROJECT_ID-assets`.

---

## Day 4 (Thu 12/10): first cloud deployment

```bash
bash scripts/02-first-deploy.sh
```

This runs `cloudbuild.yaml`: it tests, builds both images, pushes them to Artifact Registry and deploys both Cloud Run services. It then makes only the web app public and creates the authenticated push subscription. The final line prints your **live URL**, which is submission item (b).

Test it the same way as Day 1. The first upload can take 10–20 s because of cold starts and the ai-worker creating the schema.

If something fails:

- `gcloud run services logs read ai-worker --region us-central1 --limit 50`
- `gcloud builds list --region us-central1`, then open the failed build log
- Gemini model 404: change `_GEMINI_MODEL` in `cloudbuild.yaml` to a model your project lists (Vertex AI → Model Garden) and re-run
- In Cloud SQL Studio, `SELECT * FROM pg_extension;` should list `vector`

✅ An upload on the live URL reaches `ready` with a real Gemini summary, and semantic search returns results.
📸 Cloud Run services list; ai-worker showing "Authentication: Require authentication"; Artifact Registry images; the asset detail page with real AI output and the ✅ vector indicators.

---

## Day 5 (Fri 12/11): CI/CD trigger on main merges

1. Console → **Cloud Build → Repositories → 2nd gen → Create host connection** → GitHub → authorize → **Link repository** → `smart-asset-platform`.
2. **Cloud Build → Triggers → Create trigger:**
   - Region: `us-central1`
   - Event: **Push to a branch**; Branch: `^main$`
   - Configuration: Cloud Build configuration file, `cloudbuild.yaml`
   - Service account: `cloudbuild-deployer-sa@<PROJECT_ID>.iam.gserviceaccount.com`
3. Prove it works with a **merge**:
   ```bash
   git checkout -b feature/footer-text
   # make a small visible change, e.g. the footer text in app-processor/src/lib/layout.php
   git commit -am "Update footer" && git push -u origin feature/footer-text
   ```
   Open a Pull Request on GitHub, **merge** it into `main`, and watch the build start in Cloud Build → History.

✅ The merge triggers a build that tests, builds, pushes and deploys, and the change is visible on the live URL.
📸 Trigger config page; the merged PR; the successful build with all steps green.

---

## Day 6 (Sat 12/12): polish and evidence

- Put the live URL in `README.md` (that commit also tests CI/CD again).
- Try a range of real files: a screenshot of a terminal with a fake token, an invoice PDF, a short voice memo.
- Try cross-modal search: a text search like "a laptop screen with code" should find screenshots, and an image search should find related docs.
- Rate-limit demo: upload 11 files within a minute. The 11th is refused by the per-IP limit.

---

## Day 7 (Sun 12/13 – Mon 12/14): submit (one day of buffer)

**(a) Zip of the repo.** It must contain the readme. From the repo root:

```bash
git archive --format=zip -o smart-asset-platform.zip HEAD
unzip -l smart-asset-platform.zip | grep -i readme      # confirm README.md is present
```

`git archive` only includes committed files, so `.env` and any keys can never leak into the zip.

**(b)** Your Cloud Run URL: `https://app-processor-….run.app`

**(c)** The AI chat log. Open this conversation in Claude, click **Share**, create the link and paste it into Canvas. Don't edit or delete any messages.

Upload to Canvas → **Submit Assignment**.

---

## After grading

```bash
bash scripts/99-teardown.sh     # Cloud SQL bills ~$9–10/month even when idle
```

## Demo talking points (if you present)

1. **Upload a log and watch the dashboard.** The request returns instantly and the status updates live. Pub/Sub decouples the web tier from AI processing.
2. **Open the asset.** Show the Gemini JSON stored in Cloud SQL as `jsonb`, the redacted secrets, the SHA-256 re-verified by the worker and the audit trail.
3. **Security.** Both containers run non-root, the worker image is distroless, there are no keys anywhere (Secret Manager + ADC), each workload has its own service account and the worker is private behind OIDC.
4. **Resilience.** Show the rejected `.zip`, the `ratelimit` retry path, and the dead-letter topic.
5. **Extra credit.** Walk through the Risk Center, the IOC CSV and the Services & Plans page as the commercial pitch.
