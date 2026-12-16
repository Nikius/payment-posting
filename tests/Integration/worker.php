<?php

declare(strict_types=1);

use PaymentPosting\Adapter\Demo\SignedJson;
use PaymentPosting\Adapter\MySql\MySqlStore;
use PaymentPosting\Application\Payments;
use PaymentPosting\Tests\Support\Database;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

if (!isset($argv[1], $argv[2], $argv[3], $argv[4])) {
    throw new InvalidArgumentException('Expected event ID, payment ID, amount and MySQL locale');
}
$vector = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/contract/webhook.json'), true, 8, JSON_THROW_ON_ERROR);
$data = json_decode($vector['body'], true, 8, JSON_THROW_ON_ERROR);
$data['event_id'] = $argv[1];
$data['payment_id'] = $argv[2];
$data['amount_minor'] = (int) $argv[3];
$body = json_encode($data, JSON_THROW_ON_ERROR);
$timestamp = $vector['timestamp'];
$signature = hash_hmac('sha256', "$timestamp.$body", $vector['key']);
$db = Database::connect();
$db->exec('SET SESSION innodb_lock_wait_timeout = 15');
$db->prepare('SET SESSION lc_messages = ?')->execute([$argv[4]]);
$payments = new Payments('A', new MySqlStore($db), new SignedJson($vector['key'], fn(): int => $vector['now']));
echo $payments->receive($body, $timestamp, $signature)->value;
