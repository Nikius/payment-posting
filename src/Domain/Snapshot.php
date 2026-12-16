<?php

declare(strict_types=1);

namespace PaymentPosting\Domain;

use OverflowException;

final readonly class Snapshot
{
    /**
     * @param list<Payment> $payments
     * @param array<array-key,list<Entry>> $journals Indexed by payment ID. An empty journal still exists.
     */
    public function __construct(public array $payments, public array $journals)
    {
    }

    public function customerCredit(string $customer, string $currency): int
    {
        $total = 0;
        foreach ($this->journals as $lines) {
            foreach ($lines as $line) {
                if ($line->side === 'credit' && $line->account === 'customer_liability'
                    && $line->customer === $customer && $line->currency === $currency) {
                    if ($line->minor > PHP_INT_MAX - $total) {
                        throw new OverflowException('Credit exceeds integer capacity');
                    }
                    $total += $line->minor;
                }
            }
        }

        return $total;
    }
}
