<?php

declare(strict_types=1);

namespace PaymentPosting\Application;

use InvalidArgumentException;
use PaymentPosting\Application\Port\Notifications;
use PaymentPosting\Application\Port\Store;
use PaymentPosting\Application\Port\Transaction;
use PaymentPosting\Domain\Id;
use PaymentPosting\Domain\Money;
use PaymentPosting\Domain\Outcome;
use PaymentPosting\Domain\Payment;
use PaymentPosting\Domain\PaymentPosted;
use PaymentPosting\Domain\Status;

final readonly class Payments
{
    private string $scope;

    public function __construct(mixed $scope, private Store $store, private Notifications $notifications)
    {
        $this->scope = Id::validate($scope);
    }

    public function register(mixed $paymentId, mixed $customer, mixed $amountMinor, mixed $currency): Outcome
    {
        try {
            $requested = new Payment(
                Id::validate($paymentId),
                Id::validate($customer),
                new Money($amountMinor, $currency),
            );
        } catch (InvalidArgumentException) {
            return Outcome::InvalidPayload;
        }

        return $this->store->transact($this->scope, static function (Transaction $tx) use ($requested): Outcome {
            $existing = $tx->lockPayment($requested->paymentId);
            if ($existing !== null) {
                return $existing->registerAgain($requested);
            }
            $tx->register($requested);

            return Outcome::Registered;
        });
    }

    public function receive(string $body, string $timestamp, string $signature): Outcome
    {
        $event = $this->notifications->decode($body, $timestamp, $signature);
        if ($event instanceof Outcome) {
            return $event;
        }

        return $this->store->transact($this->scope, function (Transaction $tx) use ($event): Outcome {
            $receipt = $tx->receipt($event->eventId);
            if ($receipt !== null) {
                return $receipt->replay($event);
            }
            $payment = $tx->lockPayment($event->paymentId);
            $decision = $payment?->decide($event) ?? Outcome::UnknownPayment;
            if ($payment === null || $decision === Outcome::TermsMismatch) {
                // A competing receipt may have committed during the lock wait.
                // Rejections never reach the unique insert that detects this race.
                return $tx->receipt($event->eventId)?->replay($event) ?? $decision;
            }

            $tx->accept($event);
            if ($decision === Outcome::Posted) {
                $tx->transition($payment, Status::Succeeded);
                $tx->post($payment, PaymentPosted::forPayment($this->scope, $payment->paymentId));
            } elseif ($decision === Outcome::Updated) {
                $tx->transition($payment, Status::Failed);
            }

            return $decision;
        });
    }
}
