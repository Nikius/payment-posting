<?php

declare(strict_types=1);

namespace PaymentPosting\Domain;

final readonly class Report
{
    /** @param list<array{string,Difference}> $differences */
    private function __construct(public ReportStatus $status, public array $differences)
    {
    }

    public static function invalid(): self
    {
        return new self(ReportStatus::InvalidStatement, []);
    }

    /** @param array<array-key,Money> $provider */
    public static function compare(Snapshot $local, array $provider): self
    {
        $differences = [];
        foreach ($local->payments as $payment) {
            $id = $payment->paymentId;
            if (!JournalAudit::valid($payment, $local->journals[$id] ?? null)) {
                $differences[] = [$id, Difference::InvalidJournal];
            }
            if ($payment->status !== Status::Succeeded) {
                continue;
            }

            $remote = $provider[$id] ?? null;
            if ($remote === null) {
                $differences[] = [$id, Difference::MissingProvider];
                continue;
            }
            if ($payment->money->minor !== $remote->minor) {
                $differences[] = [$id, Difference::AmountMismatch];
            }
            if ($payment->money->currency !== $remote->currency) {
                $differences[] = [$id, Difference::CurrencyMismatch];
            }
            unset($provider[$id]);
        }
        foreach ($provider as $id => $money) {
            $differences[] = [(string) $id, Difference::MissingLocal];
        }
        usort($differences, static fn(array $a, array $b): int =>
            strcmp($a[0], $b[0]) ?: strcmp($a[1]->value, $b[1]->value));

        return new self(ReportStatus::Complete, $differences);
    }
}
