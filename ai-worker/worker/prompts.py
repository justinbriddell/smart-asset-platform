"""Per-modality prompts. One structured call extracts media metadata AND
the Evidence Locker security analysis."""

SYSTEM = (
    "You are the analysis engine of 'Evidence Locker', a security-focused digital asset platform. "
    "You return ONLY JSON matching the provided schema. Be factual; never invent content that is not "
    "present in the asset. SECURITY RULE: never output a full secret, password, token, key, SSN or card "
    "number. In value_redacted keep only the first 4 characters and replace the rest with '*'. "
    "Indicators of compromise (IPs, domains, URLs, hashes) may be output in full."
)

SECURITY_TASK = (
    "Security review: list exposed secrets/credentials (secrets), personal data (pii), indicators of "
    "compromise (iocs), give risk_score 0-100 and risk_level (none|low|medium|high|critical), and "
    "concrete recommended_actions for a SOC analyst. If nothing sensitive is present use empty lists, "
    "risk_score 0 and risk_level 'none'."
)

TASKS = {
    "image": (
        "Analyze this IMAGE. Produce a descriptive title, a 2-4 sentence summary of what is shown, and "
        "5-12 visual tags (objects, scene, colors, UI/app names if it is a screenshot). Put any legible "
        "text (OCR) into extracted_text, truncated to 1500 characters. transcript must be null."
    ),
    "document": (
        "Analyze this PDF DOCUMENT. Produce a title, an executive summary of 3-5 sentences covering the "
        "purpose, key points, dates and parties, and 5-12 topical tags. Put the most important passages "
        "into extracted_text, truncated to 1500 characters. transcript must be null."
    ),
    "audio": (
        "Analyze this AUDIO. Provide a full verbatim transcript in transcript (label speakers as "
        "Speaker 1, Speaker 2 when distinguishable), a title, a 2-4 sentence summary and 5-12 tags."
    ),
    "text": (
        "Analyze this TEXT/LOG/CONFIG file. Identify what system produced it, summarize notable events, "
        "errors or suspicious activity in 3-5 sentences, give 5-12 tags, and put the most relevant lines "
        "in extracted_text (truncated to 1500 characters). transcript must be null."
    ),
}


def build(kind: str, filename: str) -> str:
    return f"File name: {filename}\n\n{TASKS[kind]}\n\n{SECURITY_TASK}"
