<?php

declare(strict_types=1);

namespace PaymentPosting\Adapter\MySql;

use Closure;
use LogicException;
use PaymentPosting\Application\Port\Outbox;
use PaymentPosting\Application\Port\Snapshots;
use PaymentPosting\Application\Port\Store;
use PaymentPosting\Domain\Entry;
use PaymentPosting\Domain\Money;
use PaymentPosting\Domain\Outcome;
use PaymentPosting\Domain\Payment;
use PaymentPosting\Domain\PaymentPosted;
use PaymentPosting\Domain\Snapshot;
use PaymentPosting\Domain\Status;
use PDO;
use PDOException;
use Throwable;

final readonly class MySqlStore implements Store, Outbox, Snapshots
{
    public function __construct(private PDO $db)
    {
        if ($db->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
            throw new LogicException('PDO exception mode is required');
        }
    }

    public function transact(string $scope, Closure $operation): Outcome
    {
        $this->requireIdleConnection();
        for ($attempt = 1; ; ++$attempt) {
            $committing = false;
            $this->useCommittedReads();
            if (!$this->db->beginTransaction()) {
                throw new PDOException('Could not begin transaction');
            }
            try {
                $outcome = $operation(new MySqlTransaction($this->db, $scope));
                $committing = true;
                if (!$this->db->commit()) {
                    return $this->uncertainCommit();
                }

                return $outcome;
            } catch (Throwable $failure) {
                if ($committing && $failure instanceof PDOException && self::disconnected($failure)) {
                    return $this->uncertainCommit();
                }
                $this->rollbackIfActive();
                $number = $failure instanceof PDOException ? ($failure->errorInfo[1] ?? null) : null;
                if ($failure instanceof IdentityRace && $attempt < 3) {
                    // Recompute the outcome against the winning receipt or registration.
                    continue;
                }
                if (in_array($number, [1205, 1213], true) && $attempt < 3) {
                    usleep(random_int(5_000, 20_000) * $attempt);
                    continue;
                }
                throw $failure;
            }
        }
    }

    private static function disconnected(PDOException $error): bool
    {
        return in_array($error->errorInfo[1] ?? null, [2006, 2013, 2055], true)
            || str_starts_with((string) $error->getCode(), '08');
    }

    private function uncertainCommit(): Outcome
    {
        try {
            $this->rollbackIfActive();
        } catch (PDOException $cleanup) {
            // A broken session can still report an active transaction. The host
            // must discard it and replay on a fresh connection in either case.
            if (!self::disconnected($cleanup)) {
                throw $cleanup;
            }
        }

        return Outcome::UncertainCommit;
    }

    private function requireIdleConnection(): void
    {
        if ($this->db->inTransaction()) {
            throw new LogicException('A dedicated connection without an active transaction is required');
        }
    }

    private function useCommittedReads(): void
    {
        // Applies to the next transaction only, including a single autocommit SELECT.
        // Each receipt lookup must see new commits without exposing tentative writes.
        $this->db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    }

    private function rollbackIfActive(): void
    {
        if ($this->db->inTransaction()) {
            $this->db->rollBack();
        }
    }

    public function pending(): ?PaymentPosted
    {
        $this->requireIdleConnection();
        $query = $this->db->prepare(
            'SELECT message_id, scope, payment_id FROM outbox WHERE delivered_at IS NULL ORDER BY message_id LIMIT 1',
        );
        $this->useCommittedReads();
        $query->execute();
        $row = $query->fetch(PDO::FETCH_NUM);

        return $row === false ? null : new PaymentPosted($row[0], $row[1], $row[2]);
    }

    public function markDelivered(string $id): void
    {
        $this->requireIdleConnection();
        $this->db->prepare('UPDATE outbox SET delivered_at = UTC_TIMESTAMP(6) WHERE message_id = ? AND delivered_at IS NULL')
            ->execute([$id]);
    }

    public function snapshot(string $scope): Snapshot
    {
        $this->requireIdleConnection();
        $query = $this->db->prepare(
            'SELECT p.payment_id, p.customer_ref, p.amount_minor, p.currency, p.status,
                    j.payment_id IS NOT NULL AS has_journal, e.line_no IS NOT NULL AS has_entry,
                    e.side, e.account, e.customer_ref AS recipient, e.customer_ref IS NULL AS no_recipient,
                    e.amount_minor AS line_amount, e.currency AS line_currency
             FROM payments p
             LEFT JOIN journals j USING (scope, payment_id)
             LEFT JOIN entries e USING (scope, payment_id)
             WHERE p.scope = ? ORDER BY p.payment_id, e.line_no',
        );
        $this->useCommittedReads();
        $query->execute([$scope]);
        $payments = $journals = [];
        // PDO can change column case or prefix names with table aliases.
        while ($row = $query->fetch(PDO::FETCH_NUM)) {
            [
                $id, $customer, $minor, $currency, $status,
                $hasJournal, $hasEntry,
                $side, $account, $recipient, $noRecipient,
                $lineMinor, $lineCurrency,
            ] = $row;
            $payments[$id] ??= new Payment($id, $customer, new Money((int) $minor, $currency), Status::from($status));
            if ($hasJournal) {
                $journals[$id] ??= [];
            }
            if ($hasEntry) {
                // PDO can interchange NULL and ''. Only the recipient is nullable in an entry.
                $journals[$id][] = new Entry(
                    $side, (string) $account, $noRecipient ? null : (string) $recipient,
                    (int) $lineMinor, $lineCurrency,
                );
            }
        }

        return new Snapshot(array_values($payments), $journals);
    }
}
