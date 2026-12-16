<?php

declare(strict_types=1);

namespace PaymentPosting\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class LegacyTest extends TestCase
{
    public function testReadmeUsesComposePlugin(): void
    {
        $readme = (string) file_get_contents(__DIR__ . '/../../README.md');
        self::assertMatchesRegularExpression('/^docker compose run --rm --build verify\r?$/m', $readme);
        self::assertStringNotContainsString('docker-compose', $readme);
    }

    public function testHostExample(): void
    {
        $this->expectOutputString(
            "changed bytes: invalid_signature -> reject\n"
            . "first delivery: posted -> ack\n"
            . "lost reply retry: duplicate_event -> ack\n"
            . "consumer effects: 1\n"
            . "c7 credit: 1250 EUR minor units\n"
            . "pay_17: amount_mismatch\n",
        );
        require __DIR__ . '/../../examples/legacy.php';
    }
}
