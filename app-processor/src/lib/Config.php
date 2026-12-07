<?php
declare(strict_types=1);

/**
 * All configuration comes from environment variables (12-factor).
 * Nothing secret is hard-coded: DB_PASS is injected by docker compose
 * locally and by Secret Manager (--set-secrets) on Cloud Run.
 */
final class Config
{
    public static function get(string $key, ?string $default = null): ?string
    {
        $v = getenv($key);
        return ($v === false || $v === '') ? $default : $v;
    }

    /** ENV_MODE switches local file paths <-> Google Cloud Storage. */
    public static function mode(): string
    {
        return self::get('ENV_MODE', 'local') === 'gcp' ? 'gcp' : 'local';
    }

    public static function isGcp(): bool
    {
        return self::mode() === 'gcp';
    }

    public static function aiEnabled(): bool
    {
        return self::get('AI_PROVIDER', self::isGcp() ? 'vertex' : 'mock') === 'vertex';
    }

    public static function maxUploadBytes(): int
    {
        return (int) self::get('MAX_UPLOAD_MB', '15') * 1024 * 1024;
    }

    public static function uploadsPerMinute(): int
    {
        return (int) self::get('UPLOADS_PER_MINUTE', '10');
    }
}
