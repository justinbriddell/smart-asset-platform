<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';

$q = trim((string) ($_REQUEST['q'] ?? ''));
$csrf = Security::csrfToken();
$pdo = Db::pdo();
$mode = null;
$notice = null;
$textHits = [];
$visualHits = [];

/** cosine-distance search over an HNSW-indexed vector column */
function vector_search(PDO $pdo, string $column, array $vec, int $limit = 10): array
{
    $pdo->exec('SET hnsw.ef_search = 40');
    $sql = "SELECT id, original_name, media_kind, title, left(summary, 200) AS summary, risk_level,
                   1 - ({$column} <=> CAST(:v1 AS vector)) AS similarity
              FROM assets
             WHERE status = 'ready' AND {$column} IS NOT NULL
             ORDER BY {$column} <=> CAST(:v2 AS vector)
             LIMIT {$limit}";
    $lit = Db::vectorLiteral($vec);
    $st = $pdo->prepare($sql);
    $st->execute([':v1' => $lit, ':v2' => $lit]);
    return $st->fetchAll();
}

function keyword_search(PDO $pdo, string $q): array
{
    $st = $pdo->prepare(
        "SELECT id, original_name, media_kind, title, left(summary, 200) AS summary, risk_level, NULL AS similarity
           FROM assets
          WHERE status = 'ready'
            AND concat_ws(' ', title, summary, transcript, original_name, array_to_string(tags, ' ')) ILIKE :q
          ORDER BY created_at DESC LIMIT 20"
    );
    $st->execute([':q' => '%' . $q . '%']);
    return $st->fetchAll();
}

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['query_image'])) {
        // ---- Cross-modal: query IMAGE -> nearest assets in the shared 1408-d space ----
        if (!Security::checkCsrf()) {
            throw new RuntimeException('Session expired, please retry.');
        }
        $info = Validator::validate($_FILES['query_image']);
        if ($info['kind'] !== 'image') {
            throw new UploadRejected('Query must be an image.');
        }
        $mode = 'image';
        if (!Config::aiEnabled()) {
            $notice = 'Image search needs Vertex AI (AI_PROVIDER=vertex). Running in mock mode.';
        } else {
            $vec = VertexClient::embedImage((string) file_get_contents($_FILES['query_image']['tmp_name']));
            $visualHits = $vec ? vector_search($pdo, 'mm_embedding', $vec) : [];
        }
    } elseif ($q !== '') {
        $mode = 'text';
        if (Config::aiEnabled()) {
            try {
                $tv = VertexClient::embedQueryText($q);          // semantic: documents/transcripts
                $textHits = $tv ? vector_search($pdo, 'text_embedding', $tv) : [];
                $mv = VertexClient::embedMultimodalText($q);     // cross-modal: text -> images
                $visualHits = $mv ? vector_search($pdo, 'mm_embedding', $mv, 6) : [];
            } catch (Throwable $ex) {
                error_log('semantic search fallback: ' . $ex->getMessage());
                $notice = 'Semantic search is temporarily unavailable; showing keyword matches instead.';
                $textHits = keyword_search($pdo, $q);
            }
        } else {
            $notice = 'Mock AI mode: using keyword search (semantic vectors need AI_PROVIDER=vertex).';
            $textHits = keyword_search($pdo, $q);
        }
    }
} catch (UploadRejected $ex) {
    $notice = $ex->getMessage();
} catch (Throwable $ex) {
    error_log('search: ' . $ex->getMessage());
    $notice = 'Search failed: ' . $ex->getMessage();
}

function result_list(array $rows, string $empty): void
{
    if (!$rows) {
        echo '<p class="text-muted small">' . e($empty) . '</p>';
        return;
    }
    echo '<div class="list-group">';
    foreach ($rows as $r) {
        $sim = $r['similarity'] !== null ? sprintf('%.3f', (float) $r['similarity']) : '';
        echo '<a class="list-group-item list-group-item-action" href="/asset.php?id=' . e($r['id']) . '">'
           . '<div class="d-flex justify-content-between"><strong>' . e($r['title'] ?: $r['original_name']) . '</strong>'
           . '<span class="small text-muted">' . e($r['media_kind']) . ($sim ? ' · sim ' . $sim : '') . '</span></div>'
           . '<div class="small text-muted">' . e($r['summary']) . '</div></a>';
    }
    echo '</div>';
}

page_header('Semantic Search', 'search');
?>
<div class="row g-4">
  <div class="col-md-6">
    <div class="card shadow-sm"><div class="card-body">
      <h5>Search by meaning</h5>
      <form method="get" class="d-flex gap-2">
        <input class="form-control" name="q" value="<?= e($q) ?>" placeholder="e.g. leaked AWS credentials, invoice from March, a dog on a beach">
        <button class="btn btn-primary">Search</button>
      </form>
      <div class="form-text">Text → 768-d embedding (documents, transcripts) and → 1408-d multimodal embedding (images).</div>
    </div></div>
  </div>
  <div class="col-md-6">
    <div class="card shadow-sm"><div class="card-body">
      <h5>Search with an image</h5>
      <form method="post" enctype="multipart/form-data" class="d-flex gap-2">
        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
        <input class="form-control" type="file" name="query_image" accept="image/*" required>
        <button class="btn btn-outline-primary">Find similar</button>
      </form>
      <div class="form-text">Cross-modal retrieval: matches images <em>and</em> documents in one vector space.</div>
    </div></div>
  </div>
</div>

<?php if ($notice): ?><div class="alert alert-warning mt-4"><?= e($notice) ?></div><?php endif; ?>

<?php if ($mode): ?>
<div class="row g-4 mt-1">
  <?php if ($mode === 'text'): ?>
  <div class="col-lg-7"><h6>Documents, transcripts &amp; logs</h6><?php result_list($textHits, 'No matches.'); ?></div>
  <div class="col-lg-5"><h6>Visual matches</h6><?php result_list($visualHits, Config::aiEnabled() ? 'No visual matches.' : 'Needs Vertex AI.'); ?></div>
  <?php else: ?>
  <div class="col-12"><h6>Closest assets to your image</h6><?php result_list($visualHits, 'No matches.'); ?></div>
  <?php endif; ?>
</div>
<?php endif;
page_footer();
