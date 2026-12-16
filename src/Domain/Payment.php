<?php

declare(strict_types=1);

namespace PaymentPosting\Domain;

final readonly class Payment
{
    public function __construct(
        public string $paymentId,
        public string $customer,
        public Money $money,
        public Status $status = Status::Pending,
    ) {
        Id::validate($paymentId);
        Id::validate($customer);
    }

    public function registerAgain(self $requested): Outcome
    {
        return $this->customer === $requested->customer && $this->money->equals($requested->money)
            ? Outcome::AlreadyRegistered
            : Outcome::RegistrationConflict;
    }

    public function decide(Event $event): Outcome
    {
        if (!$this->money->equals($event->money)) {
            return Outcome::TermsMismatch;
        }

        return match ($event->type) {
            Status::Succeeded => $this->status === Status::Succeeded ? Outcome::AlreadyPosted : Outcome::Posted,
            Status::Failed => $this->status === Status::Pending ? Outcome::Updated : Outcome::Ignored,
            Status::Pending => Outcome::Ignored,
        };
    }

    /** @return list<Entry> */
    public function journal(): array
    {
        return [
            new Entry('debit', 'provider_clearing', null, $this->money->minor, $this->money->currency),
            new Entry('credit', 'customer_liability', $this->customer, $this->money->minor, $this->money->currency),
        ];
    }
}
