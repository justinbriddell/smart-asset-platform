<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';

// Extra credit: service catalog + commercialization model for the
// "Evidence Locker" theme layered on top of the base media services.
$services = [
    ['🖼️', 'Media Intelligence', 'Base', 'Visual tagging and OCR for images, PDF summarization, audio transcription, semantic and cross-modal search.'],
    ['🔑', 'Secret & Credential Exposure Scan', 'Evidence Locker', 'Finds API keys, tokens, passwords and private keys in screenshots, logs and documents, using a deterministic regex pre-scan plus Gemini. Values are stored redacted.'],
    ['👤', 'PII Detection', 'Evidence Locker', 'Flags emails, SSNs, card numbers and other personal data before files are shared outside the security team.'],
    ['🎯', 'IOC Extraction & SIEM Export', 'Evidence Locker', 'Pulls IPs, domains, URLs and file hashes into a de-duplicated feed with CSV export for Splunk, Sentinel or Elastic.'],
    ['⛓️', 'Chain-of-Custody Ledger', 'Evidence Locker', 'SHA-256 fingerprint at upload, re-verified by the worker before analysis, plus an append-only event trail for every asset.'],
    ['📊', 'Risk Scoring & Risk Center', 'Evidence Locker', 'Gives each asset a 0–100 score and rolls the scores up into a portfolio view, so analysts triage the worst exposures first.'],
];
$plans = [
    ['Analyst', '$0', 'per month', ['50 assets / month', 'Media Intelligence', 'Secret & PII scan', '7-day retention'], 'outline-secondary'],
    ['Team', '$49', 'per user / month', ['2,000 assets / month', 'Everything in Analyst', 'IOC export for SIEM', 'Chain-of-custody ledger', '1-year retention'], 'primary'],
    ['Enterprise', 'Custom', 'annual contract', ['Unlimited assets', 'Dedicated GCP project + CMEK', 'SSO / SCIM', 'VPC-SC & data residency', 'Legal-hold retention'], 'dark'],
];

page_header('Services & Plans', 'plans');
?>
<div class="p-4 mb-4 bg-dark text-white rounded-3">
  <h2 class="fw-bold">Evidence Locker for security teams</h2>
  <p class="lead mb-0">Drop in screenshots, logs, call recordings and incident PDFs. Get searchable summaries,
  leaked-secret alerts, PII flags and IOC feeds, with a tamper-evident chain of custody.</p>
</div>

<h4 class="mb-3">Service offerings</h4>
<div class="row row-cols-1 row-cols-md-2 row-cols-xl-3 g-3 mb-5">
  <?php foreach ($services as [$icon, $name, $tier, $desc]): ?>
    <div class="col"><div class="card h-100 shadow-sm"><div class="card-body">
      <h5><?= $icon ?> <?= e($name) ?></h5>
      <span class="badge <?= $tier === 'Base' ? 'text-bg-secondary' : 'text-bg-warning' ?> mb-2"><?= e($tier) ?></span>
      <p class="small mb-0"><?= e($desc) ?></p>
    </div></div></div>
  <?php endforeach; ?>
</div>

<h4 class="mb-3">Plans</h4>
<div class="row row-cols-1 row-cols-md-3 g-3 mb-5">
  <?php foreach ($plans as [$name, $price, $per, $features, $btn]): ?>
    <div class="col"><div class="card h-100 shadow-sm text-center"><div class="card-body d-flex flex-column">
      <h5><?= e($name) ?></h5>
      <div class="display-6 fw-bold"><?= e($price) ?></div><div class="small text-muted mb-3"><?= e($per) ?></div>
      <ul class="list-unstyled small flex-grow-1"><?php foreach ($features as $f): ?><li class="mb-1">✓ <?= e($f) ?></li><?php endforeach; ?></ul>
      <a href="/index.php" class="btn btn-<?= $btn ?>">Start with <?= e($name) ?></a>
    </div></div></div>
  <?php endforeach; ?>
</div>

<div class="card shadow-sm"><div class="card-body">
  <h5>Why this is commercially viable</h5>
  <ul class="mb-0">
    <li><strong>Market:</strong> SOC teams, MSSPs, IR consultancies and compliance teams already juggle evidence across tickets, drives and chat. A searchable, AI-indexed locker saves analyst hours.</li>
    <li><strong>Cost model:</strong> Cloud Run and Pub/Sub scale to zero, so the main per-asset costs are one Gemini call and two embedding calls. That fits usage-based pricing with healthy margins.</li>
    <li><strong>Trust:</strong> least-privilege service accounts, no stored keys, redacted secrets, hash-verified evidence and an audit trail line up with SOC 2 and ISO 27001 expectations.</li>
    <li><strong>Expansion:</strong> case management, Slack/Teams alerts on critical findings, and automated secret revocation through cloud-provider APIs.</li>
  </ul>
</div></div>
<?php page_footer();
