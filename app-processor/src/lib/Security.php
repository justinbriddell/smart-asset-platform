<?php
declare(strict_types=1);

/**
 * Stateless helpers so the app scales horizontally on Cloud Run
 * (no server-side session needed for CSRF).
 */
final class Security
{
    private const CSRF_COOKIE = 'sap_csrf';

    /** Double-submit-cookie CSRF token */
    public static function csrfToken(): string
    {
        $tok = $_COOKIE[self::CSRF_COOKIE] ?? '';
        if (!preg_match('/^[a-f0-9]{64}$/', $tok)) {
            $tok = bin2hex(random_bytes(32));
            setcookie(self::CSRF_COOKIE, $tok, [
                'path' => '/',
                'httponly' => true,
                'samesite' => 'Strict',
                'secure' => self::isHttps(),
            ]);
            $_COOKIE[self::CSRF_COOKIE] = $tok;
        }
        return $tok;
    }

    public static function checkCsrf(): bool
    {
        $cookie = $_COOKIE[self::CSRF_COOKIE] ?? '';
        $posted = $_POST['csrf'] ?? '';
        return $cookie !== '' && is_string($posted) && hash_equals($cookie, $posted);
    }

    public static function clientIp(): string
    {
        // Behind nginx (local) or Google's front end (Cloud Run)
        $xff = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
        if ($xff !== '') {
            return trim(explode(',', $xff)[0]);
        }
        return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    }

    public static function uuidV4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    public static function isUuid(string $s): bool
    {
        return (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $s);
    }

    private static function isHttps(): bool
    {
        return ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' || !empty($_SERVER['HTTPS']);
    }
}

function e(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
