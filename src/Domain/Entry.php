<?php

declare(strict_types=1);

namespace PaymentPosting\Domain;

final readonly class Entry
{
    public function __construct(
        public string $side,
        public string $account,
        public ?string $customer,
        public int $minor,
        public string $currency,
    ) {
    }
}
