<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';

$csrf = Security::csrfToken();
$msg = isset($_GET['msg']) ? (string) $_GET['msg'] : null;
$err = isset($_GET['err']) ? (string) $_GET['err'] : null;

page_header('Dashboard', 'dashboard');
?>
<div class="row g-4">
  <div class="col-lg-4">
    <div class="card shadow-sm">
      <div class="card-body">
        <h5 class="card-title">Upload evidence / media</h5>
        <p class="small text-muted mb-3">
          Images get visual tagging + OCR, PDFs get summaries, audio gets transcripts, and logs/text get
          secret, PII &amp; IOC scanning. Processing runs in the background, so this page never blocks.
        </p>
        <?php if ($msg): ?><div class="alert alert-success py-2"><?= e($msg) ?></div><?php endif; ?>
        <?php if ($err): ?><div class="alert alert-danger py-2"><?= e($err) ?></div><?php endif; ?>
        <form action="/upload.php" method="post" enctype="multipart/form-data">
          <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
          <input class="form-control mb-2" type="file" name="asset" required>
          <div class="form-text mb-3">Max <?= Config::maxUploadBytes() >> 20 ?> MB · <?= e(Validator::allowedExtensionsHint()) ?></div>
          <button class="btn btn-primary w-100" type="submit">Upload &amp; analyze</button>
        </form>
      </div>
    </div>

    <div class="card shadow-sm mt-4">
      <div class="card-body">
        <h6 class="card-title">Pipeline status</h6>
        <div id="status-counts" class="d-flex flex-wrap gap-2 small">loading…</div>
        <hr>
        <div class="small text-muted">
          uploading → queued → processing → <span class="text-success">ready</span><br>
          rate-limited → <span class="text-warning">retrying</span> (Pub/Sub backoff) → ready / <span class="text-danger">failed</span>
        </div>
      </div>
    </div>
  </div>

  <div class="col-lg-8">
    <div class="card shadow-sm">
      <div class="card-body">
        <div class="d-flex justify-content-between align-items-center mb-2">
          <h5 class="card-title mb-0">Assets</h5>
          <span class="small text-muted" id="last-refresh">auto-refreshing every 3s</span>
        </div>
        <div class="table-responsive">
          <table class="table table-sm table-hover align-middle mb-0">
            <thead><tr>
              <th>File</th><th>Type</th><th>Status</th><th>Risk</th><th>Summary</th><th>Uploaded</th>
            </tr></thead>
            <tbody id="asset-rows" data-autorefresh="/api/assets.php">
              <tr><td colspan="6" class="text-muted">loading…</td></tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
</div>
<?php page_footer();
