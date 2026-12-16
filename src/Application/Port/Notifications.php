<?php

declare(strict_types=1);

namespace PaymentPosting\Application\Port;

use PaymentPosting\Domain\Event;
use PaymentPosting\Domain\Outcome;

interface Notifications
{
    /** Returns InvalidSignature or InvalidPayload on rejection. */
    public function decode(string $body, string $timestamp, string $signature): Event|Outcome;
}
