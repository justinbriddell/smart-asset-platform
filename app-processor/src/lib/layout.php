<?php
declare(strict_types=1);

function page_header(string $title, string $active = ''): void
{
    $nav = [
        'dashboard' => ['/index.php', 'Dashboard'],
        'search' => ['/search.php', 'Semantic Search'],
        'risk' => ['/risk.php', 'Risk Center'],
        'plans' => ['/plans.php', 'Services &amp; Plans'],
    ];
    $mode = Config::isGcp() ? 'Cloud (GCS + Pub/Sub + Cloud Run)' : 'Local (Docker volume + Pub/Sub emulator)';
    $ai = Config::aiEnabled() ? 'Vertex AI' : 'Mock AI';
    ?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e($title) ?> · Smart Asset Platform</title>
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="/static/app.css">
</head>
<body class="bg-body-tertiary">
<nav class="navbar navbar-expand-md navbar-dark bg-dark">
  <div class="container-fluid">
    <a class="navbar-brand fw-semibold" href="/index.php">🗄️ Smart Asset Platform <span class="badge text-bg-warning ms-1">Evidence Locker</span></a>
    <ul class="navbar-nav me-auto">
      <?php foreach ($nav as $key => [$href, $label]): ?>
        <li class="nav-item"><a class="nav-link<?= $key === $active ? ' active' : '' ?>" href="<?= $href ?>"><?= $label ?></a></li>
      <?php endforeach; ?>
    </ul>
    <span class="navbar-text small text-secondary-emphasis">
      <span class="badge text-bg-secondary"><?= e($mode) ?></span>
      <span class="badge text-bg-info"><?= e($ai) ?></span>
    </span>
  </div>
</nav>
<main class="container-xl py-4">
<?php
}

function page_footer(): void
{
    ?>
</main>
<footer class="container-xl pb-4 small text-muted">
  CIS3100 Final Project · Multimodal Smart Asset Management Platform · Justin Briddell · deployed via Cloud Build CI/CD
</footer>
<script src="/static/app.js"></script>
</body>
</html>
<?php
}

function status_badge(string $status): string
{
    $map = [
        'uploading' => 'secondary', 'queued' => 'info', 'processing' => 'primary',
        'retrying' => 'warning', 'ready' => 'success', 'failed' => 'danger',
    ];
    return '<span class="badge text-bg-' . ($map[$status] ?? 'secondary') . '">' . e($status) . '</span>';
}

function risk_badge(?string $level): string
{
    if ($level === null) {
        return '<span class="text-muted">—</span>';
    }
    $map = ['none' => 'success', 'low' => 'info', 'medium' => 'warning', 'high' => 'danger', 'critical' => 'dark'];
    return '<span class="badge text-bg-' . ($map[$level] ?? 'secondary') . '">' . e(strtoupper($level)) . '</span>';
}

function human_bytes(int $b): string
{
    $u = ['B', 'KB', 'MB', 'GB'];
    $i = 0;
    $f = (float) $b;
    while ($f >= 1024 && $i < 3) {
        $f /= 1024;
        $i++;
    }
    return sprintf($i ? '%.1f %s' : '%d %s', $f, $u[$i]);
}
