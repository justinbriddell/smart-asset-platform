<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';

function back(string $key, string $text): never
{
    // Post/Redirect/Get back to the dashboard with a flash message
    header('Location: /index.php?' . http_build_query([$key => $text]), true, 303);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Method Not Allowed');
}

// post_max_size exceeded -> PHP silently empties $_POST/$_FILES
if (empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    back('err', 'Upload rejected: file exceeds the ' . (Config::maxUploadBytes() >> 20) . ' MB limit.');
}

if (!Security::checkCsrf()) {
    back('err', 'Your session expired. Please try the upload again.');
}

$pdo = Db::pdo();
$ip = Security::clientIp();

// ---- Rate limiting (per client IP, sliding 60s window) ----
$stmt = $pdo->prepare("SELECT count(*) FROM assets WHERE uploader_ip = :ip AND created_at > now() - interval '60 seconds'");
$stmt->execute([':ip' => $ip]);
if ((int) $stmt->fetchColumn() >= Config::uploadsPerMinute()) {
    header('Retry-After: 60');
    back('err', 'Rate limit reached (' . Config::uploadsPerMinute() . ' uploads/minute). Please wait a minute.');
}

// ---- Validate type & size from the actual bytes ----
try {
    $info = Validator::validate($_FILES['asset'] ?? []);
} catch (UploadRejected $ex) {
    back('err', 'Upload rejected: ' . $ex->getMessage());
}

$tmp = $_FILES['asset']['tmp_name'];
$id = Security::uuidV4();
$objectPath = "uploads/{$id}/{$info['safe_name']}";
$sha256 = hash_file('sha256', $tmp);

// 1) Record intent first so the worker can always find the row.
$pdo->prepare(
    'INSERT INTO assets (id, original_name, object_path, storage_backend, mime_type, media_kind, size_bytes, sha256, uploader_ip, status)
     VALUES (:id, :name, :path, :backend, :mime, :kind, :size, :sha, :ip, \'uploading\')'
)->execute([
    ':id' => $id,
    ':name' => mb_substr((string) $_FILES['asset']['name'], 0, 255),
    ':path' => $objectPath,
    ':backend' => Storage::backend(),
    ':mime' => $info['mime'],
    ':kind' => $info['kind'],
    ':size' => $info['size'],
    ':sha' => $sha256,
    ':ip' => $ip,
]);
Db::logEvent($id, 'uploaded', ['sha256' => $sha256, 'bytes' => $info['size'], 'mime' => $info['mime'], 'ip' => $ip]);

try {
    // 2) Store the bytes (local volume or GCS).
    Storage::put($tmp, $objectPath, $info['mime']);

    // 3) Only move forward if the worker hasn't already picked it up.
    $pdo->prepare("UPDATE assets SET status = 'queued', updated_at = now() WHERE id = :id AND status = 'uploading'")
        ->execute([':id' => $id]);
    Db::logEvent($id, 'queued', ['object' => $objectPath, 'backend' => Storage::backend()]);

    // 4) Fire-and-forget event. No waiting for AI.
    EventPublisher::objectFinalized($objectPath, $info['mime'], $info['size']);
} catch (Throwable $ex) {
    error_log('upload failed: ' . $ex->getMessage());
    $pdo->prepare("UPDATE assets SET status = 'failed', error = :err, updated_at = now() WHERE id = :id")
        ->execute([':id' => $id, ':err' => 'Storage/event error: ' . $ex->getMessage()]);
    Db::logEvent($id, 'failed', ['stage' => 'upload', 'error' => $ex->getMessage()]);
    back('err', 'Upload failed while storing the file. It has been marked as failed.');
}

back('msg', "Uploaded {$info['safe_name']}. It is now queued for AI analysis.");
