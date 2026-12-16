<?php

declare(strict_types=1);

namespace PaymentPosting\Domain;

final class JournalAudit
{
    /** @param list<Entry>|null $journal */
    public static function valid(Payment $payment, ?array $journal): bool
    {
        if ($payment->status !== Status::Succeeded) {
            return $journal === null;
        }
        if ($journal === null || count($journal) !== 2) {
            return false;
        }

        $debits = $credits = 0;
        foreach ($journal as $line) {
            if ($line->minor !== $payment->money->minor || $line->currency !== $payment->money->currency) {
                return false;
            }
            if ($line->side === 'debit' && $line->account === 'provider_clearing' && $line->customer === null) {
                ++$debits;
            }
            if ($line->side === 'credit' && $line->account === 'customer_liability'
                && $line->customer === $payment->customer) {
                ++$credits;
            }
        }

        return $debits === 1 && $credits === 1;
    }
}
