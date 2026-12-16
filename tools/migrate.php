<?php

declare(strict_types=1);

use PaymentPosting\Tests\Support\Database;

require dirname(__DIR__) . '/vendor/autoload.php';

$db = Database::connect();
$sql = file_get_contents(dirname(__DIR__) . '/migrations/001_schema.sql');
if ($sql === false) {
    throw new RuntimeException('Missing migration');
}
$db->exec($sql);
echo "Schema ready on MySQL ", $db->getAttribute(PDO::ATTR_SERVER_VERSION), PHP_EOL;
