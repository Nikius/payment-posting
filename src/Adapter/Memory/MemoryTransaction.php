<?php

declare(strict_types=1);

namespace PaymentPosting\Adapter\Memory;

use PaymentPosting\Application\Port\Transaction;
use PaymentPosting\Domain\Entry;
use PaymentPosting\Domain\Event;
use PaymentPosting\Domain\Payment;
use PaymentPosting\Domain\PaymentPosted;
use PaymentPosting\Domain\Status;

/** @internal A copy-on-write account snapshot. */
final class MemoryTransaction implements Transaction
{
    /** @var array<array-key, Payment> */
    public array $payments = [];
    /** @var array<array-key, Event> */
    public array $events = [];
    /** @var array<array-key, list<Entry>> */
    public array $journals = [];
    /** @var array<string, PaymentPosted> */
    public array $messages = [];

    public function lockPayment(string $paymentId): ?Payment
    {
        return $this->payments[$paymentId] ?? null;
    }

    public function register(Payment $payment): void
    {
        $this->payments[$payment->paymentId] = $payment;
    }

    public function receipt(string $eventId): ?Event
    {
        return $this->events[$eventId] ?? null;
    }

    public function accept(Event $event): void
    {
        $this->events[$event->eventId] = $event;
    }

    public function transition(Payment $payment, Status $status): void
    {
        $this->payments[$payment->paymentId] = new Payment(
            $payment->paymentId, $payment->customer, $payment->money, $status,
        );
    }

    public function post(Payment $payment, PaymentPosted $message): void
    {
        $this->journals[$payment->paymentId] = $payment->journal();
        $this->messages[$message->id] = $message;
    }
}
