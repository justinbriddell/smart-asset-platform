"""Deterministic security pre-scan (Evidence Locker).

LLMs can miss or hallucinate secrets, so text-like assets are also
scanned with well-known regexes. Results are merged with the Gemini
findings, and every secret/PII value is redacted before storage.
"""
from __future__ import annotations

import ipaddress
import re

from .schemas import IOC, AssetAnalysis, Finding, SecurityAnalysis

SECRET_PATTERNS = {
    "aws_access_key": re.compile(r"\b(?:AKIA|ASIA)[0-9A-Z]{16}\b"),
    "github_token": re.compile(r"\bgh[pousr]_[A-Za-z0-9]{36,}\b"),
    "google_api_key": re.compile(r"\bAIza[0-9A-Za-z\-_]{35}\b"),
    "slack_token": re.compile(r"\bxox[baprs]-[A-Za-z0-9-]{10,}\b"),
    "stripe_secret_key": re.compile(r"\bsk_(?:live|test)_[A-Za-z0-9]{20,}\b"),
    "private_key": re.compile(r"-----BEGIN (?:RSA |EC |OPENSSH |DSA )?PRIVATE KEY-----"),
    "jwt": re.compile(r"\beyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\b"),
    "password_assignment": re.compile(r"(?i)\b(?:password|passwd|pwd|secret)\s*[:=]\s*['\"]?([^\s'\"]{6,})"),
}
PII_PATTERNS = {
    "email": re.compile(r"\b[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}\b"),
    "us_ssn": re.compile(r"\b(?!000|666|9\d\d)\d{3}-(?!00)\d{2}-(?!0000)\d{4}\b"),
    "credit_card": re.compile(r"\b(?:\d[ -]?){13,19}\b"),
}
IOC_PATTERNS = {
    "ip": re.compile(r"\b(?:(?:25[0-5]|2[0-4]\d|1?\d?\d)\.){3}(?:25[0-5]|2[0-4]\d|1?\d?\d)\b"),
    "url": re.compile(r"\bhttps?://[^\s'\"<>]{4,200}"),
    "hash": re.compile(r"\b(?:[a-fA-F0-9]{64}|[a-fA-F0-9]{40}|[a-fA-F0-9]{32})\b"),
}

LEVEL_FLOOR = [(85, "critical"), (65, "high"), (35, "medium"), (1, "low"), (0, "none")]


def redact(value: str, keep: int = 4) -> str:
    value = value.strip()
    if len(value) <= keep:
        return "*" * len(value)
    return value[:keep] + "*" * min(len(value) - keep, 12) + f" ({len(value)} chars)"


def _luhn_ok(digits: str) -> bool:
    nums = [int(c) for c in digits][::-1]
    total = sum(nums[0::2]) + sum(sum(divmod(2 * d, 10)) for d in nums[1::2])
    return total % 10 == 0


def _line_of(text: str, pos: int) -> str:
    return f"line {text.count(chr(10), 0, pos) + 1}"


def scan_text(text: str) -> SecurityAnalysis:
    secrets, pii, iocs = [], [], []
    seen: set[tuple[str, str]] = set()

    for kind, rx in SECRET_PATTERNS.items():
        for m in rx.finditer(text):
            val = m.group(1) if m.groups() else m.group(0)
            if (kind, val) in seen:
                continue
            seen.add((kind, val))
            secrets.append(Finding(type=kind, value_redacted=redact(val), location=_line_of(text, m.start()),
                                   recommendation="Revoke/rotate this credential and purge it from the source.",
                                   source="regex"))

    for kind, rx in PII_PATTERNS.items():
        for m in rx.finditer(text):
            val = m.group(0)
            if kind == "credit_card":
                digits = re.sub(r"\D", "", val)
                if not (13 <= len(digits) <= 19 and _luhn_ok(digits)):
                    continue
                val = digits
            if (kind, val) in seen:
                continue
            seen.add((kind, val))
            pii.append(Finding(type=kind, value_redacted=redact(val, 2 if kind == "us_ssn" else 4),
                               location=_line_of(text, m.start()), source="regex"))

    for kind, rx in IOC_PATTERNS.items():
        for m in rx.finditer(text):
            val = m.group(0).rstrip(".,);")
            if kind == "ip":
                try:
                    ip = ipaddress.ip_address(val)
                    if ip.is_loopback or ip.is_unspecified:
                        continue
                except ValueError:
                    continue
            if (kind, val) in seen:
                continue
            seen.add((kind, val))
            iocs.append(IOC(type=kind, value=val))
            if len(iocs) >= 200:
                break

    score = min(100, 70 * bool(secrets) + 10 * min(len(secrets), 3) + 30 * bool(pii) + 5 * bool(iocs))
    return SecurityAnalysis(risk_score=score, risk_level=level_for(score), secrets=secrets, pii=pii, iocs=iocs)


def level_for(score: int) -> str:
    for floor, name in LEVEL_FLOOR:
        if score >= floor:
            return name
    return "none"


def scrub(text: str | None) -> str | None:
    """Mask secrets/SSNs/card numbers inside free text (summary, OCR, transcript)."""
    if not text:
        return text
    for rx in SECRET_PATTERNS.values():
        text = rx.sub(lambda m: m.group(0).replace(m.group(1), redact(m.group(1))) if m.groups()
                      else redact(m.group(0)), text)
    text = PII_PATTERNS["us_ssn"].sub(lambda m: redact(m.group(0), 2), text)

    def _card(m):
        digits = re.sub(r"\D", "", m.group(0))
        tail = m.group(0)[len(m.group(0).rstrip(" -")):]
        return redact(digits) + tail if 13 <= len(digits) <= 19 and _luhn_ok(digits) else m.group(0)

    return PII_PATTERNS["credit_card"].sub(_card, text)


def merge(analysis: AssetAnalysis, pre: SecurityAnalysis | None) -> AssetAnalysis:
    """Combine AI + regex findings, de-duplicate, force redaction, recompute risk."""
    sec = analysis.security

    # Free-text fields can echo secrets verbatim (OCR, transcripts, log excerpts).
    analysis.title = scrub(analysis.title) or analysis.title
    analysis.summary = scrub(analysis.summary) or analysis.summary
    analysis.extracted_text = scrub(analysis.extracted_text)
    analysis.transcript = scrub(analysis.transcript)

    # Never persist a raw secret, even if the model ignored instructions.
    for f in sec.secrets:
        if f.value_redacted and "*" not in f.value_redacted:
            f.value_redacted = redact(f.value_redacted)
    for f in sec.pii:
        if f.value_redacted and "*" not in f.value_redacted:
            f.value_redacted = redact(f.value_redacted, 2)

    if pre is not None:
        known = {(f.type, f.value_redacted[:4]) for f in sec.secrets}
        sec.secrets += [f for f in pre.secrets if (f.type, f.value_redacted[:4]) not in known]
        known = {(f.type, f.value_redacted[:2]) for f in sec.pii}
        sec.pii += [f for f in pre.pii if (f.type, f.value_redacted[:2]) not in known]
        known_iocs = {(i.type, i.value) for i in sec.iocs}
        sec.iocs += [i for i in pre.iocs if (i.type, i.value) not in known_iocs]
        sec.risk_score = max(sec.risk_score, pre.risk_score)

    # Deterministic floors so a leaked key is never rated "low".
    if sec.secrets:
        sec.risk_score = max(sec.risk_score, 75)
    if sec.pii:
        sec.risk_score = max(sec.risk_score, 40)
    sec.risk_level = level_for(sec.risk_score)
    if sec.secrets and not sec.recommended_actions:
        sec.recommended_actions = ["Rotate every exposed credential immediately.",
                                   "Restrict sharing of this asset until it is sanitised."]
    return analysis
