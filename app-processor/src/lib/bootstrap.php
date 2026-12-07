<?php
declare(strict_types=1);

// Single include for every page: autoloader + app classes.
$vendor = __DIR__ . '/../vendor/autoload.php';
if (is_file($vendor)) {
    require_once $vendor;
}

require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/Db.php';
require_once __DIR__ . '/Validator.php';
require_once __DIR__ . '/Storage.php';
require_once __DIR__ . '/EventPublisher.php';
require_once __DIR__ . '/VertexClient.php';
require_once __DIR__ . '/Security.php';
require_once __DIR__ . '/layout.php';
