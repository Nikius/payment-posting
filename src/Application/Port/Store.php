<?php

declare(strict_types=1);

namespace PaymentPosting\Application\Port;

use Closure;
use PaymentPosting\Domain\Outcome;

interface Store
{
    /** @param Closure(Transaction): Outcome $operation May be retried. Keep external effects outside. */
    public function transact(string $scope, Closure $operation): Outcome;
}
