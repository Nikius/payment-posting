<?php

declare(strict_types=1);

namespace PaymentPosting\Application\Port;

use PaymentPosting\Domain\Event;
use PaymentPosting\Domain\Payment;
use PaymentPosting\Domain\PaymentPosted;
use PaymentPosting\Domain\Status;

interface Transaction
{
    public function lockPayment(string $paymentId): ?Payment;

    public function register(Payment $payment): void;

    /** Each call must see receipts committed before this read, including during a lock wait. */
    public function receipt(string $eventId): ?Event;

    public function accept(Event $event): void;

    public function transition(Payment $payment, Status $status): void;

    public function post(Payment $payment, PaymentPosted $message): void;
}
