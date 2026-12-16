<?php

declare(strict_types=1);

namespace PaymentPosting\Adapter\Demo;

use PaymentPosting\Domain\PaymentPosted;

/** A synchronous test publisher with a deduplicating consumer. */
final class InMemoryPublisher
{
    /** @var list<string> */
    public array $deliveries = [];
    /** @var array<string, PaymentPosted> */
    public array $consumed = [];

    public function publish(PaymentPosted $message): bool
    {
        $this->deliveries[] = $message->id;
        $this->consumed[$message->id] ??= $message;

        return true;
    }
}
