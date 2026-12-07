<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';

// Streams an asset's bytes for preview (images/audio inline, others as download).
$id = (string) ($_GET['id'] ?? '');
if (!Security::isUuid($id)) {
    http_response_code(400);
    exit('Bad id');
}

$stmt = Db::pdo()->prepare('SELECT original_name, object_path, storage_backend, mime_type, media_kind FROM assets WHERE id = :id');
$stmt->execute([':id' => $id]);
$a = $stmt->fetch();
if (!$a) {
    http_response_code(404);
    exit('Not found');
}

$inline = in_array($a['media_kind'], ['image', 'audio'], true);
header('Content-Type: ' . ($inline ? $a['mime_type'] : 'application/octet-stream'));
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; sandbox");
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . Validator::safeName($a['original_name']) . '"');
header('Cache-Control: private, max-age=300');

try {
    Storage::stream($a['object_path'], $a['storage_backend']);
} catch (Throwable $ex) {
    error_log('file stream: ' . $ex->getMessage());
    http_response_code(502);
}
