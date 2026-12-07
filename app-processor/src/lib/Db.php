<?php
declare(strict_types=1);

final class Db
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }

        $name = Config::get('DB_NAME', 'assets');
        $socket = Config::get('DB_SOCKET'); // Cloud Run: /cloudsql/PROJECT:REGION:INSTANCE
        if ($socket !== null) {
            $dsn = "pgsql:host={$socket};dbname={$name}";
        } else {
            $host = Config::get('DB_HOST', 'postgres-db');
            $port = Config::get('DB_PORT', '5432');
            $dsn = "pgsql:host={$host};port={$port};dbname={$name}";
        }

        self::$pdo = new PDO($dsn, Config::get('DB_USER', 'appuser'), Config::get('DB_PASS', ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 5,
        ]);
        return self::$pdo;
    }

    public static function logEvent(string $assetId, string $event, array $detail = []): void
    {
        $stmt = self::pdo()->prepare(
            'INSERT INTO asset_events (asset_id, event, detail) VALUES (:id, :ev, CAST(:d AS jsonb))'
        );
        $stmt->execute([':id' => $assetId, ':ev' => $event, ':d' => json_encode($detail, JSON_UNESCAPED_SLASHES)]);
    }

    /** Postgres text[] literal -> PHP array */
    public static function pgArray(?string $literal): array
    {
        if ($literal === null || $literal === '{}' || $literal === '') {
            return [];
        }
        $inner = substr($literal, 1, -1);
        $out = str_getcsv($inner, ',', '"', '\\');
        return array_values(array_filter(array_map('trim', $out), fn($t) => $t !== ''));
    }

    /** PHP float[] -> pgvector literal "[0.1,0.2,...]" */
    public static function vectorLiteral(array $vec): string
    {
        return '[' . implode(',', array_map(fn($f) => sprintf('%.7F', (float) $f), $vec)) . ']';
    }
}
