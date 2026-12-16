<?php

declare(strict_types=1);

namespace PaymentPosting\Application\Port;

use PaymentPosting\Domain\Money;

interface Statement
{
    /** @return iterable<string,Money> Yield every success, including repeated IDs. */
    public function successes(): iterable;
}
