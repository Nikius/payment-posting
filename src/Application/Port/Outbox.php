<?php

declare(strict_types=1);

namespace PaymentPosting\Application\Port;

use PaymentPosting\Domain\PaymentPosted;

interface Outbox
{
    public function pending(): ?PaymentPosted;

    public function markDelivered(string $id): void;
}
