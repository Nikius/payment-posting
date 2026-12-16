<?php

declare(strict_types=1);

namespace PaymentPosting\Tests\Support;

use PDO;
use RuntimeException;

final class Database
{
    public static function connect(): TestConnection
    {
        $host = getenv('POSTING_TEST_HOST');
        if ($host !== 'db') {
            throw new RuntimeException('Use the disposable Compose database for integration tests.');
        }

        return new TestConnection('mysql:host=db;dbname=posting_test;charset=utf8mb4', 'posting', 'disposable', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }

    public static function reset(PDO $db): void
    {
        foreach (['outbox', 'entries', 'journals', 'receipts', 'payments'] as $table) {
            $db->exec("DELETE FROM $table");
        }
    }
}
