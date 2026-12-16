<?php

declare(strict_types=1);

namespace PaymentPosting\Domain;

final readonly class Event
{
    public function __construct(
        public string $eventId,
        public string $paymentId,
        public Status $type,
        public Money $money,
    ) {
        Id::validate($eventId);
        Id::validate($paymentId);
    }

    public function replay(Event $incoming): Outcome
    {
        return $this->eventId === $incoming->eventId
            && $this->paymentId === $incoming->paymentId
            && $this->type === $incoming->type
            && $this->money->equals($incoming->money)
            ? Outcome::DuplicateEvent
            : Outcome::EventConflict;
    }
}
