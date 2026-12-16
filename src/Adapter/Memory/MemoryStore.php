<?php

declare(strict_types=1);

namespace PaymentPosting\Adapter\Memory;

use Closure;
use LogicException;
use PaymentPosting\Application\Port\Outbox;
use PaymentPosting\Application\Port\Snapshots;
use PaymentPosting\Application\Port\Store;
use PaymentPosting\Domain\Outcome;
use PaymentPosting\Domain\PaymentPosted;
use PaymentPosting\Domain\Snapshot;

final class MemoryStore implements Store, Outbox, Snapshots
{
    /** @var array<array-key, MemoryTransaction> */
    private array $accounts = [];
    /** @var array<string,true> */
    private array $delivered = [];
    private bool $busy = false;

    public function transact(string $scope, Closure $operation): Outcome
    {
        if ($this->busy) {
            throw new LogicException('Nested transaction');
        }
        $this->busy = true;
        try {
            $copy = $this->inspect($scope);
            $result = $operation($copy);
            $this->accounts[$scope] = clone $copy;

            return $result;
        } finally {
            $this->busy = false;
        }
    }

    public function inspect(string $scope): MemoryTransaction
    {
        return clone ($this->accounts[$scope] ?? new MemoryTransaction());
    }

    private function requireIdleStore(): void
    {
        if ($this->busy) {
            throw new LogicException('Outbox delivery requires an idle store');
        }
    }

    public function pending(): ?PaymentPosted
    {
        $this->requireIdleStore();
        foreach ($this->accounts as $account) {
            foreach ($account->messages as $message) {
                if (!isset($this->delivered[$message->id])) {
                    return $message;
                }
            }
        }

        return null;
    }

    public function markDelivered(string $id): void
    {
        $this->requireIdleStore();
        foreach ($this->accounts as $account) {
            if (isset($account->messages[$id])) {
                $this->delivered[$id] = true;
                return;
            }
        }
    }

    public function snapshot(string $scope): Snapshot
    {
        $account = $this->inspect($scope);

        return new Snapshot(array_values($account->payments), $account->journals);
    }
}
