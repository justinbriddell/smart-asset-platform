<?php
declare(strict_types=1);

use Google\Cloud\Storage\StorageClient;

/**
 * ENV_MODE=local -> shared Docker volume (/var/www/html/storage/uploads/...)
 * ENV_MODE=gcp   -> Google Cloud Storage bucket (GCS_BUCKET)
 *
 * Object paths look the same in both modes: uploads/<asset-id>/<safe-name>
 */
final class Storage
{
    public static function backend(): string
    {
        return Config::isGcp() ? 'gcs' : 'local';
    }

    public static function put(string $tmpPath, string $objectPath, string $mime): void
    {
        if (Config::isGcp()) {
            $bucket = self::bucket();
            $fh = fopen($tmpPath, 'rb');
            try {
                $bucket->upload($fh, [
                    'name' => $objectPath,
                    'metadata' => ['contentType' => $mime],
                ]);
            } finally {
                if (is_resource($fh)) {
                    fclose($fh);
                }
            }
            return;
        }

        $dest = self::localPath($objectPath);
        if (!is_dir(dirname($dest)) && !mkdir(dirname($dest), 0755, true) && !is_dir(dirname($dest))) {
            throw new RuntimeException('Could not create upload directory');
        }
        if (!move_uploaded_file($tmpPath, $dest)) {
            throw new RuntimeException('Could not store uploaded file');
        }
        chmod($dest, 0644); // worker (different uid) needs read access
    }

    /** Streams the object to the HTTP response. */
    public static function stream(string $objectPath, string $backend): void
    {
        if ($backend === 'gcs') {
            $stream = self::bucket()->object($objectPath)->downloadAsStream();
            while (!$stream->eof()) {
                echo $stream->read(65536);
            }
            return;
        }
        readfile(self::localPath($objectPath));
    }

    public static function localPath(string $objectPath): string
    {
        $root = rtrim(Config::get('LOCAL_STORAGE_ROOT', '/var/www/html/storage'), '/');
        if (str_contains($objectPath, '..')) {
            throw new RuntimeException('Invalid object path');
        }
        return $root . '/' . ltrim($objectPath, '/');
    }

    private static function bucket(): \Google\Cloud\Storage\Bucket
    {
        $name = Config::get('GCS_BUCKET');
        if ($name === null) {
            throw new RuntimeException('GCS_BUCKET is not configured');
        }
        // No key file: on Cloud Run the attached service account is used
        // automatically through the metadata server (ADC).
        return (new StorageClient())->bucket($name);
    }
}
