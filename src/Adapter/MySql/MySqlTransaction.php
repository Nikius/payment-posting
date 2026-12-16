<?php

declare(strict_types=1);

namespace PaymentPosting\Adapter\MySql;

use Closure;
use PaymentPosting\Application\Port\Transaction;
use PaymentPosting\Domain\Event;
use PaymentPosting\Domain\Money;
use PaymentPosting\Domain\Payment;
use PaymentPosting\Domain\PaymentPosted;
use PaymentPosting\Domain\Status;
use PDO;
use PDOException;

/** @internal */
final readonly class MySqlTransaction implements Transaction
{
    public function __construct(private PDO $db, private string $scope)
    {
    }

    public function lockPayment(string $paymentId): ?Payment
    {
        $query = $this->db->prepare(
            'SELECT customer_ref, amount_minor, currency, status FROM payments
             WHERE scope = ? AND payment_id = ? FOR UPDATE',
        );
        $query->execute([$this->scope, $paymentId]);
        $row = $query->fetch(PDO::FETCH_NUM);
        if ($row === false) {
            return null;
        }
        [$customer, $minor, $currency, $status] = $row;

        return new Payment($paymentId, $customer, new Money((int) $minor, $currency), Status::from($status));
    }

    public function register(Payment $payment): void
    {
        $this->insertIdentity(
            'INSERT INTO payments (scope, payment_id, customer_ref, amount_minor, currency) VALUES (?, ?, ?, ?, ?)',
            [$this->scope, $payment->paymentId, $payment->customer, $payment->money->minor, $payment->money->currency],
            fn(): bool => $this->lockPayment($payment->paymentId) !== null,
        );
    }

    public function receipt(string $eventId): ?Event
    {
        $query = $this->db->prepare(
            'SELECT payment_id, event_type, amount_minor, currency FROM receipts WHERE scope = ? AND event_id = ?',
        );
        $query->execute([$this->scope, $eventId]);
        $row = $query->fetch(PDO::FETCH_NUM);
        if ($row === false) {
            return null;
        }
        [$paymentId, $type, $minor, $currency] = $row;

        return new Event($eventId, $paymentId, Status::from($type), new Money((int) $minor, $currency));
    }

    public function accept(Event $event): void
    {
        $this->insertIdentity(
            'INSERT INTO receipts (scope, event_id, payment_id, event_type, amount_minor, currency)
             VALUES (?, ?, ?, ?, ?, ?)',
            [
                $this->scope, $event->eventId, $event->paymentId, $event->type->value,
                $event->money->minor, $event->money->currency,
            ],
            fn(): bool => $this->receipt($event->eventId) !== null,
        );
    }

    /**
     * @param list<string|int> $values
     * @param Closure():bool $identityExists
     */
    private function insertIdentity(string $sql, array $values, Closure $identityExists): void
    {
        try {
            $this->db->prepare($sql)->execute($values);
        } catch (PDOException $error) {
            // Error text is localized. Only retry when the exact scoped identity now exists.
            if (($error->errorInfo[1] ?? null) === 1062 && $identityExists()) {
                throw new IdentityRace(previous: $error);
            }
            throw $error;
        }
    }

    public function transition(Payment $payment, Status $status): void
    {
        $this->db->prepare('UPDATE payments SET status = ? WHERE scope = ? AND payment_id = ?')
            ->execute([$status->value, $this->scope, $payment->paymentId]);
    }

    public function post(Payment $payment, PaymentPosted $message): void
    {
        $this->db->prepare('INSERT INTO journals (scope, payment_id) VALUES (?, ?)')
            ->execute([$this->scope, $payment->paymentId]);
        $insert = $this->db->prepare(
            'INSERT INTO entries (scope, payment_id, line_no, side, account, customer_ref, amount_minor, currency)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        );
        foreach ($payment->journal() as $index => $line) {
            $insert->execute([
                $this->scope, $payment->paymentId, $index + 1, $line->side, $line->account,
                $line->customer, $line->minor, $line->currency,
            ]);
        }
        $this->db->prepare('INSERT INTO outbox (message_id, scope, payment_id) VALUES (?, ?, ?)')
            ->execute([$message->id, $this->scope, $payment->paymentId]);
    }
}
