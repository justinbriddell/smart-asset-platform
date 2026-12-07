"""AI providers.

VertexAI  -> Gemini through the Google Gen AI SDK (`google-genai`) with
             the Vertex AI backend (vertexai=True). This is Google's
             current Vertex AI SDK for Gemini; the older
             `vertexai.generative_models` module was removed in June 2026.
MockAI    -> deterministic, offline stand-in so the whole stack runs
             locally (Phase 1/2) without any cloud credentials.
"""
from __future__ import annotations

import base64
import json
import logging
import re

from pydantic import ValidationError

from . import prompts
from .config import Settings
from .schemas import GEMINI_RESPONSE_SCHEMA, AssetAnalysis

log = logging.getLogger(__name__)


class TransientAIError(Exception):
    """Rate limit / overload / timeout: retry later via Pub/Sub backoff."""


class PermanentAIError(Exception):
    """The request can never succeed (bad input, unsupported, unparseable)."""


TRANSIENT_HTTP = {408, 429, 500, 502, 503, 504}


def _strip_fences(text: str) -> str:
    text = text.strip()
    text = re.sub(r"^```(?:json)?\s*", "", text)
    text = re.sub(r"\s*```$", "", text)
    return text


def parse_analysis(raw: str) -> AssetAnalysis:
    """Graceful JSON parsing: tolerate code fences / leading prose."""
    cleaned = _strip_fences(raw or "")
    try:
        return AssetAnalysis.model_validate_json(cleaned)
    except ValidationError:
        start, end = cleaned.find("{"), cleaned.rfind("}")
        if start != -1 and end > start:
            try:
                return AssetAnalysis.model_validate(json.loads(cleaned[start:end + 1]))
            except (ValueError, ValidationError) as exc:
                raise PermanentAIError(f"Model returned invalid JSON: {exc}") from exc
        raise PermanentAIError("Model returned no JSON object")


class MockAI:
    name = "mock"
    model = "mock-analyzer"

    def analyze(self, kind: str, mime: str, data: bytes, filename: str) -> AssetAnalysis:
        if filename.lower().startswith("ratelimit"):
            # Lets you demo the retry/backoff path locally.
            raise TransientAIError("Simulated 429 RESOURCE_EXHAUSTED")
        stem = filename.rsplit(".", 1)[0].replace("_", " ").replace("-", " ")
        preview = ""
        if kind == "text":
            preview = data[:300].decode("utf-8", "replace").strip()
        return AssetAnalysis(
            title=stem[:60] or "Untitled asset",
            summary=(f"[mock analysis] {kind} file '{filename}' ({len(data):,} bytes, {mime}). "
                     "Set AI_PROVIDER=vertex to get real Gemini output."),
            tags=[kind, mime.split("/")[-1], "mock"],
            transcript="[mock transcript]" if kind == "audio" else None,
            extracted_text=preview or None,
        )

    def embed_text(self, text: str):
        return None

    def embed_multimodal(self, *, image: bytes | None = None, text: str | None = None):
        return None


class VertexAI:
    name = "vertex"

    def __init__(self, settings: Settings):
        from google import genai  # imported lazily so tests / mock mode don't need it

        if not settings.project:
            raise RuntimeError("GCP_PROJECT must be set when AI_PROVIDER=vertex")
        self.s = settings
        self.model = settings.gemini_model
        self.gen = genai.Client(vertexai=True, project=settings.project, location=settings.gemini_location)
        self.emb = genai.Client(vertexai=True, project=settings.project, location=settings.embed_location)
        self._session = None

    # ----- generation -----
    def analyze(self, kind: str, mime: str, data: bytes, filename: str) -> AssetAnalysis:
        from google.genai import errors, types

        prompt = prompts.build(kind, filename)
        try:
            resp = self.gen.models.generate_content(
                model=self.model,
                contents=[types.Part.from_bytes(data=data, mime_type=mime), prompt],
                config=types.GenerateContentConfig(
                    system_instruction=prompts.SYSTEM,
                    response_mime_type="application/json",
                    response_schema=GEMINI_RESPONSE_SCHEMA,
                    temperature=0.2,
                    max_output_tokens=16384,
                ),
            )
        except errors.APIError as exc:
            code = getattr(exc, "code", None)
            if code in TRANSIENT_HTTP:
                raise TransientAIError(f"Gemini HTTP {code}: {exc}") from exc
            raise PermanentAIError(f"Gemini HTTP {code}: {exc}") from exc

        parsed = getattr(resp, "parsed", None)
        if isinstance(parsed, dict):
            try:
                return AssetAnalysis.model_validate(parsed)
            except ValidationError:
                pass  # fall through to tolerant text parsing
        if not resp.text:
            reason = getattr(resp.candidates[0], "finish_reason", "unknown") if resp.candidates else "blocked"
            raise PermanentAIError(f"Gemini returned no content (finish_reason={reason})")
        return parse_analysis(resp.text)

    # ----- embeddings -----
    def embed_text(self, text: str):
        """768-d document embedding (stored in assets.text_embedding)."""
        from google.genai import errors, types

        try:
            resp = self.emb.models.embed_content(
                model=self.s.text_embed_model,
                contents=text[:8000],
                config=types.EmbedContentConfig(task_type="RETRIEVAL_DOCUMENT", output_dimensionality=768),
            )
        except errors.APIError as exc:
            if getattr(exc, "code", None) in TRANSIENT_HTTP:
                raise TransientAIError(str(exc)) from exc
            raise
        return list(resp.embeddings[0].values)

    def embed_multimodal(self, *, image: bytes | None = None, text: str | None = None):
        """1408-d vector in the shared image/text space (multimodalembedding@001 :predict)."""
        import google.auth
        from google.auth.transport.requests import AuthorizedSession

        if self._session is None:
            creds, _ = google.auth.default(scopes=["https://www.googleapis.com/auth/cloud-platform"])
            self._session = AuthorizedSession(creds)

        loc = self.s.embed_location
        url = (f"https://{loc}-aiplatform.googleapis.com/v1/projects/{self.s.project}/locations/{loc}"
               f"/publishers/google/models/{self.s.mm_embed_model}:predict")
        instance = ({"image": {"bytesBase64Encoded": base64.b64encode(image).decode()}} if image is not None
                    else {"text": (text or "")[:900]})
        r = self._session.post(url, json={"instances": [instance], "parameters": {"dimension": 1408}}, timeout=60)
        if r.status_code in TRANSIENT_HTTP:
            raise TransientAIError(f"multimodal embedding HTTP {r.status_code}")
        r.raise_for_status()
        pred = r.json()["predictions"][0]
        return pred.get("imageEmbedding") if image is not None else pred.get("textEmbedding")


def make_ai(settings: Settings):
    return VertexAI(settings) if settings.ai_provider == "vertex" else MockAI()
