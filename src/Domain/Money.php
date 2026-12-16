<?php

declare(strict_types=1);

namespace PaymentPosting\Domain;

use InvalidArgumentException;

final readonly class Money
{
    public int $minor;
    public string $currency;

    public function __construct(mixed $minor, mixed $currency)
    {
        if (!is_int($minor) || $minor < 1 || $minor > 999_999_999
            || !in_array($currency, ['EUR', 'USD'], true)) {
            throw new InvalidArgumentException('Invalid money');
        }
        $this->minor = $minor;
        $this->currency = $currency;
    }

    public function equals(self $other): bool
    {
        return $this->minor === $other->minor && $this->currency === $other->currency;
    }
}
