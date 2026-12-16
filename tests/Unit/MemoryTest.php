<?php

declare(strict_types=1);

namespace PaymentPosting\Tests\Unit;

use PaymentPosting\Adapter\Memory\MemoryStore;
use PaymentPosting\Tests\Support\PaymentContract;

final class MemoryTest extends PaymentContract
{
    protected function createStore(): MemoryStore
    {
        return new MemoryStore();
    }

    protected function facts(string $scope = 'A', string $id = 'pay_17', string $customer = 'c7'): array
    {
        $store = $this->store;
        if (!$store instanceof MemoryStore) {
            self::fail('Expected MemoryStore, got ' . $store::class);
        }

        $db = $store->inspect($scope);
        $lines = $db->journals[$id] ?? [];
        $credit = 0;
        foreach ($lines as $line) {
            if ($line->side === 'credit' && $line->account === 'customer_liability'
                && $line->customer === $customer && $line->currency === 'EUR') {
                $credit += $line->minor;
            }
        }

        return [
            $db->payments[$id]->status->value ?? null,
            count(array_filter($db->events, fn($event) => $event->paymentId === $id)),
            (int) isset($db->journals[$id]),
            count($lines),
            count(array_filter($db->messages, fn($message) => $message->paymentId === $id)),
            $credit,
        ];
    }
}
