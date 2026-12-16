<?php

declare(strict_types=1);

namespace PaymentPosting\Adapter\Demo;

use InvalidArgumentException;
use PaymentPosting\Application\Port\Statement;
use PaymentPosting\Domain\Id;
use PaymentPosting\Domain\Money;

final readonly class StatementRows implements Statement
{
    /** @param array<array-key,mixed> $rows */
    public function __construct(private array $rows)
    {
    }

    public function successes(): iterable
    {
        if (!array_is_list($this->rows)) {
            throw new InvalidArgumentException('Expected a list of successes');
        }
        foreach ($this->rows as $row) {
            if (!is_array($row) || !array_is_list($row) || count($row) !== 3) {
                throw new InvalidArgumentException('Malformed statement row');
            }
            yield Id::validate($row[0]) => new Money($row[1], $row[2]);
        }
    }
}
