<?php

declare(strict_types=1);

namespace PaymentPosting\Application;

use Closure;
use PaymentPosting\Application\Port\Outbox;
use PaymentPosting\Domain\PaymentPosted;
use RuntimeException;

final readonly class Relay
{
    /** @param Closure(PaymentPosted): bool $publish True means acknowledged. */
    public function __construct(private Outbox $outbox, private Closure $publish)
    {
    }

    public function deliverOne(): bool
    {
        $message = $this->outbox->pending();
        if ($message === null) {
            return false;
        }
        if (!($this->publish)($message)) {
            throw new RuntimeException('Publication not acknowledged');
        }
        $this->outbox->markDelivered($message->id);

        return true;
    }
}
