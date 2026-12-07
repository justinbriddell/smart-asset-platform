<?php
declare(strict_types=1);
require __DIR__ . '/../../lib/bootstrap.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

try {
    $pdo = Db::pdo();
    $rows = $pdo->query(
        "SELECT id, original_name, media_kind, mime_type, size_bytes, status, attempts, error,
                title, left(summary, 160) AS summary, risk_level, risk_score, created_at
           FROM assets ORDER BY created_at DESC LIMIT 100"
    )->fetchAll();

    $counts = $pdo->query('SELECT status, count(*)::int AS n FROM assets GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);

    echo json_encode(['assets' => $rows, 'counts' => $counts, 'server_time' => gmdate('c')], JSON_UNESCAPED_SLASHES);
} catch (Throwable $ex) {
    error_log('api/assets: ' . $ex->getMessage());
    http_response_code(503);
    echo json_encode(['error' => 'Database unavailable']);
}
