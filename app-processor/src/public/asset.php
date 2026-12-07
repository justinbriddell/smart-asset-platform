<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';

$id = (string) ($_GET['id'] ?? '');
if (!Security::isUuid($id)) {
    http_response_code(400);
    exit('Bad id');
}
$pdo = Db::pdo();
$stmt = $pdo->prepare('SELECT *, (text_embedding IS NOT NULL) AS has_text_vec, (mm_embedding IS NOT NULL) AS has_mm_vec FROM assets WHERE id = :id');
$stmt->execute([':id' => $id]);
$a = $stmt->fetch();
if (!$a) {
    http_response_code(404);
    exit('Asset not found');
}
$ev = $pdo->prepare('SELECT event, detail, created_at FROM asset_events WHERE asset_id = :id ORDER BY created_at, id');
$ev->execute([':id' => $id]);
$events = $ev->fetchAll();

$meta = json_decode($a['metadata'] ?? '{}', true) ?: [];
$sec = $meta['security'] ?? [];
$tags = Db::pgArray($a['tags']);

page_header($a['original_name'], 'dashboard');
?>
<a href="/index.php" class="small">&larr; back to dashboard</a>
<div class="d-flex align-items-center gap-2 mt-2 mb-3">
  <h3 class="mb-0"><?= e($a['title'] ?: $a['original_name']) ?></h3>
  <span data-status-badge><?= status_badge($a['status']) ?></span>
  <?= risk_badge($a['risk_level']) ?>
</div>

<div class="row g-4">
  <div class="col-lg-7">
    <?php if ($a['status'] === 'failed'): ?>
      <div class="alert alert-danger"><strong>Processing failed:</strong> <?= e($a['error']) ?></div>
    <?php elseif ($a['status'] !== 'ready'): ?>
      <div class="alert alert-info" data-reload-when-ready="<?= e($id) ?>">
        This asset is <strong><?= e($a['status']) ?></strong>. The page refreshes automatically when analysis finishes.
      </div>
    <?php endif; ?>

    <?php if ($a['media_kind'] === 'image'): ?>
      <img class="img-fluid rounded border mb-3 preview-img" src="/file.php?id=<?= e($id) ?>" alt="preview">
    <?php elseif ($a['media_kind'] === 'audio'): ?>
      <audio class="w-100 mb-3" controls src="/file.php?id=<?= e($id) ?>"></audio>
    <?php endif; ?>

    <div class="card shadow-sm mb-4"><div class="card-body">
      <h5>AI summary</h5>
      <p><?= nl2br(e($a['summary'] ?? '—')) ?></p>
      <?php foreach ($tags as $t): ?><span class="badge rounded-pill text-bg-light border me-1"><?= e($t) ?></span><?php endforeach; ?>
    </div></div>

    <?php if (!empty($a['transcript'])): ?>
    <div class="card shadow-sm mb-4"><div class="card-body">
      <h5>Transcript</h5>
      <pre class="small pre-wrap mb-0"><?= e($a['transcript']) ?></pre>
    </div></div>
    <?php endif; ?>

    <div class="card shadow-sm mb-4 border-warning"><div class="card-body">
      <h5>🔐 Evidence Locker — security findings</h5>
      <p class="mb-2">Risk score: <strong><?= $a['risk_score'] === null ? '—' : (int) $a['risk_score'] ?>/100</strong> <?= risk_badge($a['risk_level']) ?></p>
      <?php foreach (['secrets' => 'Exposed secrets / credentials', 'pii' => 'Personal data (PII)'] as $k => $label): ?>
        <h6 class="mt-3"><?= $label ?> (<?= count($sec[$k] ?? []) ?>)</h6>
        <?php if (!empty($sec[$k])): ?>
          <table class="table table-sm"><thead><tr><th>Type</th><th>Redacted value</th><th>Where</th><th>Source</th></tr></thead><tbody>
          <?php foreach ($sec[$k] as $f): ?>
            <tr><td><?= e($f['type'] ?? '') ?></td><td><code><?= e($f['value_redacted'] ?? '') ?></code></td>
                <td class="small"><?= e($f['location'] ?? '') ?></td><td class="small text-muted"><?= e($f['source'] ?? 'ai') ?></td></tr>
          <?php endforeach; ?>
          </tbody></table>
        <?php endif; ?>
      <?php endforeach; ?>
      <h6 class="mt-3">Indicators of compromise (<?= count($sec['iocs'] ?? []) ?>)</h6>
      <?php foreach (($sec['iocs'] ?? []) as $ioc): ?>
        <span class="badge text-bg-dark me-1 mb-1"><?= e($ioc['type'] ?? '') ?>: <?= e($ioc['value'] ?? '') ?></span>
      <?php endforeach; ?>
      <?php if (!empty($sec['recommended_actions'])): ?>
        <h6 class="mt-3">Recommended actions</h6>
        <ul class="mb-0"><?php foreach ($sec['recommended_actions'] as $r): ?><li><?= e($r) ?></li><?php endforeach; ?></ul>
      <?php endif; ?>
    </div></div>
  </div>

  <div class="col-lg-5">
    <div class="card shadow-sm mb-4"><div class="card-body small">
      <h6>Asset facts</h6>
      <dl class="row mb-0">
        <dt class="col-4">File</dt><dd class="col-8 text-break"><?= e($a['original_name']) ?></dd>
        <dt class="col-4">Type</dt><dd class="col-8"><?= e($a['media_kind']) ?> (<?= e($a['mime_type']) ?>)</dd>
        <dt class="col-4">Size</dt><dd class="col-8"><?= human_bytes((int) $a['size_bytes']) ?></dd>
        <dt class="col-4">Storage</dt><dd class="col-8"><?= e($a['storage_backend']) ?>: <code class="text-break"><?= e($a['object_path']) ?></code></dd>
        <dt class="col-4">SHA-256</dt><dd class="col-8"><code class="text-break"><?= e($a['sha256']) ?></code></dd>
        <dt class="col-4">Attempts</dt><dd class="col-8"><?= (int) $a['attempts'] ?></dd>
        <dt class="col-4">Vectors</dt><dd class="col-8">text-768: <?= $a['has_text_vec'] ? '✅' : '—' ?> · multimodal-1408: <?= $a['has_mm_vec'] ? '✅' : '—' ?></dd>
        <dt class="col-4">Model</dt><dd class="col-8"><?= e($meta['model'] ?? '—') ?></dd>
      </dl>
      <a class="btn btn-sm btn-outline-secondary mt-3" href="/file.php?id=<?= e($id) ?>">Download original</a>
    </div></div>

    <div class="card shadow-sm mb-4"><div class="card-body small">
      <h6>Chain of custody (audit trail)</h6>
      <ol class="list-unstyled mb-0">
        <?php foreach ($events as $evt): ?>
          <li class="mb-2"><span class="text-muted"><?= e(substr($evt['created_at'], 0, 19)) ?></span>
            <strong><?= e($evt['event']) ?></strong>
            <code class="d-block text-break"><?= e($evt['detail']) ?></code></li>
        <?php endforeach; ?>
      </ol>
    </div></div>

    <details class="card shadow-sm"><summary class="card-header small">Raw AI JSON (stored in Cloud SQL as jsonb)</summary>
      <pre class="small p-3 mb-0 pre-wrap"><?= e(json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) ?></pre>
    </details>
  </div>
</div>
<?php page_footer();
