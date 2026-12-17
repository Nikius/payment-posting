<?php

declare(strict_types=1);

namespace PaymentPosting\Tests\Integration;

use LogicException;
use PaymentPosting\Adapter\Demo\InMemoryPublisher;
use PaymentPosting\Adapter\Demo\SignedJson;
use PaymentPosting\Adapter\MySql\MySqlStore;
use PaymentPosting\Application\Payments;
use PaymentPosting\Application\Relay;
use PaymentPosting\Domain\Outcome;
use PaymentPosting\Domain\PaymentPosted;
use PaymentPosting\Tests\Support\Database;
use PaymentPosting\Tests\Support\PaymentContract;
use PaymentPosting\Tests\Support\Race;
use PaymentPosting\Tests\Support\TestConnection;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

final class MySqlTest extends PaymentContract
{
    private TestConnection $db;

    protected function createStore(): MySqlStore
    {
        $this->db = Database::connect();
        Database::reset($this->db);

        return new MySqlStore($this->db);
    }

    protected function facts(string $scope = 'A', string $id = 'pay_17', string $customer = 'c7'): array
    {
        $observer = Database::connect();
        $read = static function (string $sql) use ($observer, $scope, $id): mixed {
            $query = $observer->prepare($sql . ' WHERE scope = ? AND payment_id = ?');
            $query->execute([$scope, $id]);

            return $query->fetchColumn();
        };
        $credit = $observer->prepare(
            "SELECT COALESCE(SUM(amount_minor), 0) FROM entries WHERE scope = ? AND payment_id = ?
             AND side = 'credit' AND account = 'customer_liability' AND customer_ref = ? AND currency = 'EUR'",
        );
        $credit->execute([$scope, $id, $customer]);

        return [
            (string) $read('SELECT status FROM payments') ?: null,
            (int) $read('SELECT COUNT(*) FROM receipts'),
            (int) $read('SELECT COUNT(*) FROM journals'),
            (int) $read('SELECT COUNT(*) FROM entries'),
            (int) $read('SELECT COUNT(*) FROM outbox'),
            (int) $credit->fetchColumn(),
        ];
    }

    /** @return iterable<string,array{string,string}> */
    public static function failurePoints(): iterable
    {
        yield 'after first line' => ['entries', 'line_no <> 2'];
        yield 'outbox insert' => ['outbox', "message_type <> 'PaymentPosted'"];
    }

    #[DataProvider('failurePoints')]
    public function testAtomicRollbackAndReplay(string $table, string $condition): void
    {
        $this->register();
        $this->db->exec("ALTER TABLE $table ADD CONSTRAINT test_failure CHECK ($condition)");
        $this->db->attempts = 0;
        try {
            $this->original();
            self::fail('Expected the database to reject the insert');
        } catch (PDOException $e) {
            self::assertSame(3819, $e->errorInfo[1] ?? null);
            self::assertStringContainsString('test_failure', $e->getMessage());
            self::assertSame(1, $this->db->attempts);
            self::assertFalse($this->db->inTransaction());
            self::assertSame(['pending', 0, 0, 0, 0, 0], $this->facts());
        } finally {
            $this->db->exec("ALTER TABLE $table DROP CHECK test_failure");
        }
        self::assertSame(Outcome::Posted, $this->original());
        self::assertSame(['succeeded', 1, 1, 2, 1, 1250], $this->facts());
    }

    public function testUnrelatedUniqueViolationPropagates(): void
    {
        $this->register();
        $this->db->exec("INSERT INTO journals VALUES ('A', 'pay_17')");
        $this->db->attempts = 0;
        try {
            $this->original();
            self::fail('Unexpected existing journal');
        } catch (PDOException $e) {
            self::assertSame(1062, $e->errorInfo[1] ?? null);
            self::assertSame(1, $this->db->attempts);
            self::assertSame(['pending', 0, 1, 0, 0, 0], $this->facts());
        }
    }

    public function testUnrelatedReceiptIndexIsNotAnEventRace(): void
    {
        $this->register();
        self::assertSame(Outcome::Posted, $this->original());
        $this->db->exec('ALTER TABLE receipts ADD UNIQUE KEY test_one_receipt (scope, event_type)');
        $this->db->attempts = 0;
        try {
            $this->send(['event_id' => 'evt_02']);
            self::fail('The second ID violates the test index only');
        } catch (PDOException $error) {
            self::assertSame(1062, $error->errorInfo[1] ?? null);
            self::assertSame(1, $this->db->attempts);
            self::assertSame(['succeeded', 1, 1, 2, 1, 1250], $this->facts());
        } finally {
            $this->db->exec('ALTER TABLE receipts DROP INDEX test_one_receipt');
        }
    }

    /** @return iterable<string,array{int,int|bool}> */
    public static function fetchModes(): iterable
    {
        yield 'uppercase' => [PDO::ATTR_CASE, PDO::CASE_UPPER];
        yield 'table prefixes' => [PDO::ATTR_FETCH_TABLE_NAMES, true];
        yield 'null to string' => [PDO::ATTR_ORACLE_NULLS, PDO::NULL_TO_STRING];
        yield 'empty string to null' => [PDO::ATTR_ORACLE_NULLS, PDO::NULL_EMPTY_STRING];
    }

    #[DataProvider('fetchModes')]
    public function testHostFetchModesPreserveReplayAndAudit(int $attribute, int|bool $value): void
    {
        $this->db->setAttribute($attribute, $value);
        $store = new MySqlStore($this->db);
        $this->store = $store;
        $this->payments = $this->account('A', $this->vector['key']);
        $this->register();
        self::assertSame([], $this->differences([]));
        self::assertSame(Outcome::Posted, $this->original());
        self::assertSame(Outcome::DuplicateEvent, $this->original());
        self::assertSame('pay_17', $store->pending()?->paymentId);
        self::assertSame([], $this->differences([['pay_17', 1250, 'EUR']]));
        $this->db->exec("UPDATE entries SET customer_ref = '' WHERE side = 'debit'");
        self::assertSame([['pay_17', 'invalid_journal']], $this->differences([['pay_17', 1250, 'EUR']]));
        $this->db->exec("UPDATE entries SET customer_ref = NULL, account = '' WHERE side = 'debit'");
        self::assertSame([['pay_17', 'invalid_journal']], $this->differences([['pay_17', 1250, 'EUR']]));
        if ($attribute === PDO::ATTR_FETCH_TABLE_NAMES) {
            // pdo_mysql accepts this setting but cannot read it back with getAttribute().
            $row = $this->db->select('SELECT payment_id FROM payments')->fetch(PDO::FETCH_ASSOC);
            self::assertSame(['payments.payment_id' => 'pay_17'], $row);
        } else {
            self::assertSame($value, $this->db->getAttribute($attribute));
        }
    }

    public function testUncommittedPostingCannotReachRelayOrSnapshot(): void
    {
        $this->register();
        $reader = Database::connect();
        $store = new MySqlStore($reader);
        $reader->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ UNCOMMITTED');
        $reader->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $publisher = new InMemoryPublisher();
        $relay = new Relay($store, $publisher->publish(...));
        $this->db->inspectBeforeRollback = static function () use ($relay, $store): void {
            self::assertFalse($relay->deliverOne());
            self::assertSame(0, $store->snapshot('A')->customerCredit('c7', 'EUR'));
        };
        self::assertSame(Outcome::UncertainCommit, $this->original());
        self::assertSame([], $publisher->consumed);
        self::assertNull($store->pending());
        self::assertSame(['pending', 0, 0, 0, 0, 0], $this->facts());
        self::assertSame('READ-UNCOMMITTED', $reader->select('SELECT @@transaction_isolation')->fetchColumn());
    }

    public function testUncommittedReceiptCannotBeAcknowledged(): void
    {
        $this->register();
        $reader = Database::connect();
        $reader->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ UNCOMMITTED');
        $reader->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $receiver = new Payments('A', new MySqlStore($reader), new SignedJson(
            $this->vector['key'], fn(): int => $this->vector['now'],
        ));
        $this->db->inspectBeforeRollback = function () use ($receiver): void {
            try {
                $outcome = $this->signed($this->vector['body'], account: $receiver);
                self::fail("Uncommitted payment was acknowledged as {$outcome->value}");
            } catch (PDOException $error) {
                self::assertSame(1205, $error->errorInfo[1] ?? null);
            }
        };
        self::assertSame(Outcome::UncertainCommit, $this->original());
        self::assertSame(['pending', 0, 0, 0, 0, 0], $this->facts());
        self::assertSame(Outcome::Posted, $this->signed($this->vector['body'], account: $receiver));
        $this->assertOnlyPosting('pay_17', 'c7');
    }

    public function testUncertainCommitCanBeReplayedOnNewConnection(): void
    {
        $this->register();
        $this->db->loseCommitReply = true;
        self::assertSame(Outcome::UncertainCommit, $this->original());
        $this->store = new MySqlStore(Database::connect());
        $this->payments = $this->account('A', $this->vector['key']);
        self::assertSame(Outcome::DuplicateEvent, $this->original());
        self::assertSame(['succeeded', 1, 1, 2, 1, 1250], $this->facts());
    }

    public function testRetryEntireTransaction(): void
    {
        $this->register();
        $this->db->attempts = 0;
        $this->db->deadlocks = 2;
        self::assertSame(Outcome::Posted, $this->original());
        self::assertSame(3, $this->db->attempts);
        self::assertSame(['succeeded', 1, 1, 2, 1, 1250], $this->facts());
    }

    public function testRealLockTimeoutExhaustsThreeAttempts(): void
    {
        $this->register();
        $this->db->attempts = 0;
        $this->db->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $locker = Database::connect();
        $locker->beginTransaction();
        $locker->select('SELECT * FROM payments FOR UPDATE')->fetchAll();
        try {
            $this->original();
            self::fail('The row should remain locked');
        } catch (PDOException $e) {
            self::assertSame(1205, $e->errorInfo[1] ?? null);
            self::assertSame(3, $this->db->attempts);
            self::assertFalse($this->db->inTransaction());
            self::assertSame(['pending', 0, 0, 0, 0, 0], $this->facts());
        } finally {
            $locker->rollBack();
        }
        self::assertSame(Outcome::Posted, $this->original());
    }

    public function testHostTransactionIsUntouched(): void
    {
        $this->register();
        $this->db->beginTransaction();
        $this->db->exec("UPDATE payments SET status = 'failed'");
        try {
            $this->original();
            self::fail('Expected refusal to nest');
        } catch (LogicException) {
            self::assertTrue($this->db->inTransaction());
            self::assertSame('failed', $this->db->select('SELECT status FROM payments')->fetchColumn());
            self::assertSame(['pending', 0, 0, 0, 0, 0], $this->facts());
        } finally {
            $this->db->rollBack();
        }
    }

    /** @return iterable<string,array{string,string,string,string}> */
    public static function races(): iterable
    {
        foreach (['en_US', 'ja_JP', 'cs_CZ', 'hu_HU', 'sk_SK'] as $locale) {
            yield "same receipt $locale" => ['evt_01', 'pay_17', 'duplicate_event', $locale];
            yield "different successes $locale" => ['evt_02', 'pay_17', 'already_posted', $locale];
            yield "different targets $locale" => ['evt_01', 'pay_18', 'event_conflict', $locale];
        }
    }

    #[DataProvider('races')]
    public function testConcurrentWorkers(string $event, string $payment, string $second, string $locale): void
    {
        $this->register();
        self::assertSame(Outcome::Registered, $this->payments->register('pay_18', 'c8', 1250, 'EUR'));
        $this->db->beginTransaction();
        $this->db->select("SELECT payment_id FROM payments WHERE scope = 'A' FOR UPDATE")->fetchAll();
        $outcomes = Race::run($this->db, [['evt_01', 'pay_17', 1250], [$event, $payment, 1250]], $locale);
        self::assertEqualsCanonicalizing(['posted', $second], $outcomes);
        $winner = $outcomes[0] === 'posted' ? 'pay_17' : $payment;
        $this->assertOnlyPosting($winner, $winner === 'pay_17' ? 'c7' : 'c8');
        $receipts = $event === 'evt_01' ? 1 : 2;
        foreach (['pay_17' => 'c7', 'pay_18' => 'c8'] as $id => $customer) {
            $expected = $id === $winner
                ? ['succeeded', $receipts, 1, 2, 1, 1250]
                : ['pending', 0, 0, 0, 0, 0];
            self::assertSame($expected, $this->facts('A', $id, $customer));
        }
    }

    private function assertOnlyPosting(string $winner, string $customer): void
    {
        $lines = Database::connect()->select(
            "SELECT payment_id, line_no, side, account, customer_ref, amount_minor, currency
             FROM entries WHERE scope = 'A' ORDER BY payment_id, line_no",
        )->fetchAll(PDO::FETCH_NUM);
        self::assertSame([
            [$winner, 1, 'debit', 'provider_clearing', null, 1250, 'EUR'],
            [$winner, 2, 'credit', 'customer_liability', $customer, 1250, 'EUR'],
        ], $lines);
    }

    #[TestWith([true], 'mismatched terms')]
    #[TestWith([false], 'unknown payment')]
    public function testReceiptWinsAfterWaitingForRegistration(bool $keepRegistration): void
    {
        $this->register();
        $gate = Database::connect();
        $gate->beginTransaction();
        $gate->exec("INSERT INTO payments (scope, payment_id, customer_ref, amount_minor, currency)
                     VALUES ('A', 'pay_18', 'c8', 1250, 'EUR')");
        $whileBlocked = function () use ($gate, $keepRegistration): void {
            self::assertSame(Outcome::Posted, $this->original());
            if (!$keepRegistration) {
                $gate->exec("DELETE FROM payments WHERE scope = 'A' AND payment_id = 'pay_18'");
            }
        };
        $outcomes = Race::run($gate, [['evt_01', 'pay_18', 1249]], whileBlocked: $whileBlocked);
        self::assertSame(['event_conflict'], $outcomes);
        self::assertSame(Outcome::EventConflict, $this->send(['payment_id' => 'pay_18', 'amount_minor' => 1249]));
        self::assertSame(['succeeded', 1, 1, 2, 1, 1250], $this->facts());
        self::assertSame([$keepRegistration ? 'pending' : null, 0, 0, 0, 0, 0], $this->facts('A', 'pay_18', 'c8'));
        $this->assertOnlyPosting('pay_17', 'c7');
    }

    public function testRelaySurvivesBothFailureWindows(): void
    {
        $this->register();
        self::assertSame(Outcome::Posted, $this->original());
        $store = new MySqlStore($this->db);
        $message = $store->pending();
        self::assertNotNull($message);
        self::assertSame('A', $message->scope);
        self::assertSame('pay_17', $message->paymentId);
        $id = $message->id;
        $publisher = new InMemoryPublisher();

        $relay = new Relay($store, function (PaymentPosted $message): bool {
            self::assertFalse($this->db->inTransaction());

            return false;
        });
        try {
            $relay->deliverOne();
            self::fail('Missing acknowledgment');
        } catch (\RuntimeException $failure) {
            self::assertSame('Publication not acknowledged', $failure->getMessage());
        }
        self::assertSame($id, $store->pending()?->id);

        $relay = new Relay($store, $publisher->publish(...));
        $this->db->exec('ALTER TABLE outbox ADD CONSTRAINT block_mark CHECK (delivered_at IS NULL)');
        try {
            $relay->deliverOne();
            self::fail('Expected delivery mark to fail');
        } catch (PDOException $failure) {
            self::assertSame(3819, $failure->errorInfo[1] ?? null);
            self::assertSame([$id], $publisher->deliveries);
            self::assertSame($id, $store->pending()?->id);
        } finally {
            $this->db->exec('ALTER TABLE outbox DROP CHECK block_mark');
        }

        self::assertTrue($relay->deliverOne());
        self::assertFalse($relay->deliverOne());
        self::assertSame([$id, $id], $publisher->deliveries);
        self::assertSame([$id], array_keys($publisher->consumed));
        self::assertNull($store->pending());
        self::assertSame(['succeeded', 1, 1, 2, 1, 1250], $this->facts());
    }

    /** @return array<string,array<array-key,array<string,mixed>>> */
    private function tables(): array
    {
        $data = [];
        foreach ([
            'payments' => 'scope,payment_id', 'receipts' => 'scope,event_id', 'journals' => 'scope,payment_id',
            'entries' => 'scope,payment_id,line_no', 'outbox' => 'message_id',
        ] as $table => $key) {
            $data[$table] = $this->db->select("SELECT * FROM $table ORDER BY $key")->fetchAll(\PDO::FETCH_ASSOC);
        }

        return $data;
    }

    public function testStatementFixtureIsRepeatableAndReadOnly(): void
    {
        $fixture = json_decode(
            (string) file_get_contents(__DIR__ . '/../fixtures/contract/statement.json'), true, 8, JSON_THROW_ON_ERROR,
        );
        $this->seed($fixture['local']);
        foreach ($fixture['corrupt_journal'] as $id) {
            $delete = $this->db->prepare('DELETE FROM entries WHERE scope = ? AND payment_id = ? AND line_no = 2');
            $delete->execute([$fixture['scope'], $id]);
            self::assertSame(1, $delete->rowCount());
        }
        $before = $this->tables();
        for ($run = 0; $run < 2; ++$run) {
            self::assertSame($fixture['expected'], $this->differences($fixture['provider'], $fixture['scope']));
            self::assertSame($before, $this->tables());
        }
    }

    /** @return iterable<string,array{string}> */
    public static function corruptions(): iterable
    {
        yield 'balanced wrong recipient' => ["UPDATE entries SET customer_ref = 'C7' WHERE side = 'credit'"];
        yield 'wrong account' => ["UPDATE entries SET account = 'wrong' WHERE side = 'debit'"];
        yield 'wrong currency' => ["UPDATE entries SET currency = 'USD'"];
        yield 'balanced wrong amount' => ['UPDATE entries SET amount_minor = 1'];
        yield 'unbalanced' => ['UPDATE entries SET amount_minor = 1 WHERE line_no = 2'];
        yield 'two debits' => ["UPDATE entries SET side = 'debit', account = 'provider_clearing', customer_ref = NULL"];
        yield 'second customer credit' => [
            "UPDATE entries SET side = 'credit', account = 'customer_liability', customer_ref = 'c8' WHERE side = 'debit'",
        ];
        yield 'extra line' => ["INSERT INTO entries VALUES ('A','p',3,'credit','customer_liability','c7',10,'EUR')"];
        yield 'no lines' => ['DELETE FROM entries'];
    }

    #[DataProvider('corruptions')]
    public function testAuditIsIndependentOfStatementComparison(string $change): void
    {
        $this->seed([['p', 10, 'EUR']]);
        $this->db->exec($change);
        self::assertSame([['p', 'invalid_journal']], $this->differences([['p', 10, 'EUR']]));
        self::assertSame([
            ['p', 'amount_mismatch'], ['p', 'currency_mismatch'], ['p', 'invalid_journal'],
        ], $this->differences([['p', 1, 'USD']]));
    }

    public function testMissingJournalAndJournalOnFailure(): void
    {
        $this->seed([['p', 1, 'USD'], ['q', 2, 'EUR']]);
        $this->db->exec("UPDATE payments SET status = 'failed' WHERE payment_id = 'q'");
        foreach (['outbox', 'entries', 'journals'] as $table) {
            $this->db->exec("DELETE FROM $table WHERE payment_id = 'p'");
        }
        self::assertSame([['p', 'invalid_journal'], ['q', 'invalid_journal']], $this->differences([['p', 1, 'USD']]));
    }

    public function testBrokenConnectionDuringCommit(): void
    {
        $this->register();
        $this->db->disconnectBeforeCommit = true;
        self::assertSame(Outcome::UncertainCommit, $this->original());
        self::assertSame(['pending', 0, 0, 0, 0, 0], $this->facts());

        $this->store = new MySqlStore(Database::connect());
        $this->payments = $this->account('A', $this->vector['key']);
        self::assertSame(Outcome::Posted, $this->original());
        self::assertSame(['succeeded', 1, 1, 2, 1, 1250], $this->facts());
    }
}
