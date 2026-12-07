"""Pydantic models that define the JSON contract Gemini must return.

The same model is passed to Gemini as `response_schema` (structured
output) and used to validate the reply before anything touches the DB.
"""
from __future__ import annotations

from typing import List, Optional

from pydantic import BaseModel, Field, field_validator

RISK_LEVELS = ("none", "low", "medium", "high", "critical")


class Finding(BaseModel):
    type: str = Field(description="e.g. aws_access_key, password, api_token, email, ssn, credit_card")
    value_redacted: str = Field(description="Value with everything but the first 4 characters masked")
    location: str = Field(default="", description="Where in the asset it appears (line, page, region)")
    recommendation: str = Field(default="")
    source: str = Field(default="ai")


class IOC(BaseModel):
    type: str = Field(description="ip | domain | url | hash | email")
    value: str


class SecurityAnalysis(BaseModel):
    risk_score: int = Field(default=0, ge=0, le=100)
    risk_level: str = Field(default="none")
    secrets: List[Finding] = Field(default_factory=list)
    pii: List[Finding] = Field(default_factory=list)
    iocs: List[IOC] = Field(default_factory=list)
    recommended_actions: List[str] = Field(default_factory=list)

    @field_validator("risk_level", mode="before")
    @classmethod
    def _norm_level(cls, v):
        v = str(v or "none").strip().lower()
        return v if v in RISK_LEVELS else "none"

    @field_validator("risk_score", mode="before")
    @classmethod
    def _clamp(cls, v):
        try:
            return max(0, min(100, int(v)))
        except (TypeError, ValueError):
            return 0


class AssetAnalysis(BaseModel):
    title: str = Field(description="Short human title for the asset (max ~8 words)")
    summary: str = Field(description="2-5 sentence summary of the content")
    tags: List[str] = Field(default_factory=list, description="5-12 lowercase keyword tags")
    transcript: Optional[str] = Field(default=None, description="Full transcript (audio only)")
    extracted_text: Optional[str] = Field(default=None, description="Key visible/extracted text, truncated")
    security: SecurityAnalysis = Field(default_factory=SecurityAnalysis)

    @field_validator("tags", mode="before")
    @classmethod
    def _norm_tags(cls, v):
        if not v:
            return []
        seen, out = set(), []
        for t in v:
            t = str(t).strip().lower()[:40]
            if t and t not in seen:
                seen.add(t)
                out.append(t)
        return out[:15]


# ---------------------------------------------------------------------
# Wire schema sent to Gemini (OpenAPI subset supported by structured
# output). Kept explicit so no unsupported keywords (defaults, ge/le)
# reach the API; the Pydantic models above validate the reply.
# ---------------------------------------------------------------------
_FINDING = {
    "type": "OBJECT",
    "properties": {
        "type": {"type": "STRING"},
        "value_redacted": {"type": "STRING"},
        "location": {"type": "STRING"},
        "recommendation": {"type": "STRING"},
    },
    "required": ["type", "value_redacted"],
}

GEMINI_RESPONSE_SCHEMA = {
    "type": "OBJECT",
    "properties": {
        "title": {"type": "STRING"},
        "summary": {"type": "STRING"},
        "tags": {"type": "ARRAY", "items": {"type": "STRING"}},
        "transcript": {"type": "STRING", "nullable": True},
        "extracted_text": {"type": "STRING", "nullable": True},
        "security": {
            "type": "OBJECT",
            "properties": {
                "risk_score": {"type": "INTEGER"},
                "risk_level": {"type": "STRING", "enum": list(RISK_LEVELS)},
                "secrets": {"type": "ARRAY", "items": _FINDING},
                "pii": {"type": "ARRAY", "items": _FINDING},
                "iocs": {
                    "type": "ARRAY",
                    "items": {
                        "type": "OBJECT",
                        "properties": {
                            "type": {"type": "STRING", "enum": ["ip", "domain", "url", "hash", "email"]},
                            "value": {"type": "STRING"},
                        },
                        "required": ["type", "value"],
                    },
                },
                "recommended_actions": {"type": "ARRAY", "items": {"type": "STRING"}},
            },
            "required": ["risk_score", "risk_level", "secrets", "pii", "iocs", "recommended_actions"],
        },
    },
    "required": ["title", "summary", "tags", "security"],
}
