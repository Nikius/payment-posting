<?php

declare(strict_types=1);

namespace PaymentPosting\Domain;

use InvalidArgumentException;

final class Id
{
    public static function validate(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $value)) {
            throw new InvalidArgumentException('Invalid identifier');
        }

        return $value;
    }
}
