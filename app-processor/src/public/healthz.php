<?php
declare(strict_types=1);
// Liveness probe used by docker compose. ?deep=1 also checks the database.
require __DIR__ . '/../lib/bootstrap.php';

header('Content-Type: text/plain');
header('Cache-Control: no-store');

if (isset($_GET['deep'])) {
    try {
        Db::pdo()->query('SELECT 1');
    } catch (Throwable $ex) {
        http_response_code(503);
        echo 'db-down';
        exit;
    }
}
echo 'ok';
