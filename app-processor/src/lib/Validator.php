<?php
declare(strict_types=1);

final class UploadRejected extends RuntimeException
{
    public function __construct(string $message, public readonly int $httpStatus = 415)
    {
        parent::__construct($message);
    }
}

/**
 * Resilience against unsupported file types: the MIME type is detected
 * from the file's bytes (libmagic), never trusted from the browser or
 * the file extension.
 */
final class Validator
{
    /** detected MIME => [canonical MIME, media kind] */
    private const ALLOWED = [
        'image/jpeg'       => ['image/jpeg', 'image'],
        'image/png'        => ['image/png', 'image'],
        'image/webp'       => ['image/webp', 'image'],
        'image/heic'       => ['image/heic', 'image'],
        'application/pdf'  => ['application/pdf', 'document'],
        'audio/mpeg'       => ['audio/mpeg', 'audio'],
        'audio/mp3'        => ['audio/mpeg', 'audio'],
        'audio/wav'        => ['audio/wav', 'audio'],
        'audio/x-wav'      => ['audio/wav', 'audio'],
        'audio/vnd.wave'   => ['audio/wav', 'audio'],
        'audio/flac'       => ['audio/flac', 'audio'],
        'audio/x-flac'     => ['audio/flac', 'audio'],
        'audio/ogg'        => ['audio/ogg', 'audio'],
        'audio/aac'        => ['audio/aac', 'audio'],
        'text/plain'       => ['text/plain', 'text'],   // logs, configs (Evidence Locker)
        'text/csv'         => ['text/plain', 'text'],
        'application/json' => ['text/plain', 'text'],
    ];

    public static function allowedExtensionsHint(): string
    {
        return 'JPG, PNG, WEBP, HEIC, PDF, MP3, WAV, FLAC, OGG, AAC, TXT/LOG/CSV/JSON';
    }

    /** @return array{mime:string, kind:string, size:int, safe_name:string} */
    public static function validate(array $file): array
    {
        $err = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            throw new UploadRejected('File is larger than the ' . (Config::maxUploadBytes() >> 20) . ' MB limit.', 413);
        }
        if ($err !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) {
            throw new UploadRejected('No file was received.', 400);
        }

        $size = (int) filesize($file['tmp_name']);
        if ($size === 0) {
            throw new UploadRejected('The file is empty.', 400);
        }
        if ($size > Config::maxUploadBytes()) {
            throw new UploadRejected('File is larger than the ' . (Config::maxUploadBytes() >> 20) . ' MB limit.', 413);
        }

        $detected = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: 'application/octet-stream';
        if (!isset(self::ALLOWED[$detected])) {
            throw new UploadRejected(
                "Unsupported file type ({$detected}). Supported: " . self::allowedExtensionsHint() . '.',
                415
            );
        }
        [$mime, $kind] = self::ALLOWED[$detected];

        return [
            'mime' => $mime,
            'kind' => $kind,
            'size' => $size,
            'safe_name' => self::safeName((string) ($file['name'] ?? 'upload')),
        ];
    }

    public static function safeName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', $name) ?? 'upload';
        $name = trim($name, '._');
        return substr($name !== '' ? $name : 'upload', 0, 120);
    }
}
