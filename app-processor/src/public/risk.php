<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';

// Evidence Locker "Risk Center": portfolio-wide view of findings stored as jsonb.
$pdo = Db::pdo();

$levels = $pdo->query(
    "SELECT coalesce(risk_level, 'pending') AS lvl, count(*)::int AS n FROM assets GROUP BY 1"
)->fetchAll(PDO::FETCH_KEY_PAIR);

$totals = $pdo->query(
    "SELECT coalesce(sum(jsonb_array_length(coalesce(metadata->'security'->'secrets', '[]'::jsonb))), 0)::int AS secrets,
            coalesce(sum(jsonb_array_length(coalesce(metadata->'security'->'pii', '[]'::jsonb))), 0)::int AS pii,
            coalesce(sum(jsonb_array_length(coalesce(metadata->'security'->'iocs', '[]'::jsonb))), 0)::int AS iocs
       FROM assets WHERE status = 'ready'"
)->fetch();

$top = $pdo->query(
    "SELECT id, original_name, title, risk_level, risk_score, media_kind,
            jsonb_array_length(coalesce(metadata->'security'->'secrets', '[]'::jsonb)) AS n_secrets,
            jsonb_array_length(coalesce(metadata->'security'->'pii', '[]'::jsonb)) AS n_pii
       FROM assets WHERE status = 'ready' AND coalesce(risk_score, 0) > 0
      ORDER BY risk_score DESC, created_at DESC LIMIT 15"
)->fetchAll();

$iocs = $pdo->query(
    "SELECT i->>'type' AS type, i->>'value' AS value, count(DISTINCT a.id)::int AS seen_in
       FROM assets a, jsonb_array_elements(coalesce(a.metadata->'security'->'iocs', '[]'::jsonb)) AS i
      WHERE a.status = 'ready'
      GROUP BY 1, 2 ORDER BY seen_in DESC, 1, 2 LIMIT 50"
)->fetchAll();

page_header('Risk Center', 'risk');
?>
<h3 class="mb-3">🔐 Risk Center</h3>
<div class="row g-3 mb-4">
  <?php foreach (['critical', 'high', 'medium', 'low', 'none'] as $lvl): ?>
    <div class="col"><div class="card text-center shadow-sm"><div class="card-body py-3">
      <div class="fs-3 fw-bold"><?= (int) ($levels[$lvl] ?? 0) ?></div><?= risk_badge($lvl) ?>
    </div></div></div>
  <?php endforeach; ?>
  <div class="col"><div class="card text-center shadow-sm"><div class="card-body py-3">
    <div class="fs-6">🔑 <?= (int) $totals['secrets'] ?> secrets<br>👤 <?= (int) $totals['pii'] ?> PII<br>🎯 <?= (int) $totals['iocs'] ?> IOCs</div>
  </div></div></div>
</div>

<div class="row g-4">
  <div class="col-lg-7">
    <div class="card shadow-sm"><div class="card-body">
      <h5>Highest-risk assets</h5>
      <table class="table table-sm align-middle">
        <thead><tr><th>Asset</th><th>Risk</th><th>Score</th><th>Secrets</th><th>PII</th></tr></thead>
        <tbody>
        <?php foreach ($top as $r): ?>
          <tr><td><a href="/asset.php?id=<?= e($r['id']) ?>"><?= e($r['title'] ?: $r['original_name']) ?></a>
                <span class="small text-muted"><?= e($r['media_kind']) ?></span></td>
              <td><?= risk_badge($r['risk_level']) ?></td><td><?= (int) $r['risk_score'] ?></td>
              <td><?= (int) $r['n_secrets'] ?></td><td><?= (int) $r['n_pii'] ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$top): ?><tr><td colspan="5" class="text-muted">No risky assets yet. Upload a log or screenshot to try it.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div></div>
  </div>
  <div class="col-lg-5">
    <div class="card shadow-sm"><div class="card-body">
      <div class="d-flex justify-content-between align-items-center">
        <h5 class="mb-0">Indicators of compromise</h5>
        <a class="btn btn-sm btn-outline-dark" href="/api/iocs.php">Export CSV for SIEM</a>
      </div>
      <table class="table table-sm mt-2">
        <thead><tr><th>Type</th><th>Value</th><th>Seen in</th></tr></thead>
        <tbody>
        <?php foreach ($iocs as $i): ?>
          <tr><td><?= e($i['type']) ?></td><td><code class="text-break"><?= e($i['value']) ?></code></td><td><?= (int) $i['seen_in'] ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$iocs): ?><tr><td colspan="3" class="text-muted">None found yet.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div></div>
  </div>
</div>
<?php page_footer();
