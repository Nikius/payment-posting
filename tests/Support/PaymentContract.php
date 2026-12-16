<?php

declare(strict_types=1);

namespace PaymentPosting\Tests\Support;

use LogicException;
use PaymentPosting\Adapter\Demo\SignedJson;
use PaymentPosting\Adapter\Demo\StatementRows;
use PaymentPosting\Application\Payments;
use PaymentPosting\Application\Port\Outbox;
use PaymentPosting\Application\Port\Snapshots;
use PaymentPosting\Application\Port\Store;
use PaymentPosting\Application\Reconcile;
use PaymentPosting\Domain\Outcome;
use PaymentPosting\Domain\ReportStatus;
use PHPUnit\Framework\TestCase;

abstract class PaymentContract extends TestCase
{
    protected Store&Snapshots&Outbox $store;
    protected Payments $payments;
    /** @var array{key:string, now:int, timestamp:string, body:string, signature:string} */
    protected array $vector;

    abstract protected function createStore(): Store&Snapshots&Outbox;

    /** @return array{?string,int,int,int,int,int} Status, receipts, journals, entries, messages, customer credit. */
    abstract protected function facts(string $scope = 'A', string $id = 'pay_17', string $customer = 'c7'): array;

    protected function setUp(): void
    {
        $this->vector = json_decode(
            (string) file_get_contents(__DIR__ . '/../fixtures/contract/webhook.json'), true, 8, JSON_THROW_ON_ERROR,
        );
        $this->store = $this->createStore();
        $this->payments = $this->account('A', $this->vector['key']);
    }

    protected function account(string $scope, string $key): Payments
    {
        return new Payments($scope, $this->store, new SignedJson($key, fn(): int => $this->vector['now']));
    }

    protected function original(): Outcome
    {
        return $this->payments->receive($this->vector['body'], $this->vector['timestamp'], $this->vector['signature']);
    }

    protected function register(): void
    {
        self::assertSame(Outcome::Registered, $this->payments->register('pay_17', 'c7', 1250, 'EUR'));
    }

    public function testDeliveryCannotBeMarkedBeforePosting(): void
    {
        $store = $this->store;
        $this->register();
        $id = 'c0fe8af478ae826b271ad676ef4f02d85b027013b33a12c81948e72d2fb13fb8';
        $store->markDelivered($id);
        self::assertSame(Outcome::Posted, $this->original());
        self::assertSame($id, $store->pending()?->id);
        $store->markDelivered($id);
        self::assertNull($store->pending());
    }

    public function testDeliveryCannotBeMarkedInsideTransaction(): void
    {
        $this->register();
        self::assertSame(Outcome::Posted, $this->original());
        $store = $this->store;
        $message = $store->pending();
        self::assertNotNull($message);
        try {
            $store->transact('A', static function () use ($store, $message): never {
                $store->markDelivered($message->id);
                self::fail('Delivery must be refused before it can leak out of the transaction');
            });
        } catch (LogicException) {
            self::assertSame($message->id, $store->pending()?->id);
        }
    }

    public function testFixedVectorAndLostResponse(): void
    {
        $this->register();
        self::assertSame(Outcome::Posted, $this->original());
        self::assertSame(Outcome::DuplicateEvent, $this->original());
        self::assertSame(['succeeded', 1, 1, 2, 1, 1250], $this->facts());
        $lines = $this->store->snapshot('A')->journals['pay_17'];
        self::assertSame([
            ['debit', 'provider_clearing', null, 1250, 'EUR'],
            ['credit', 'customer_liability', 'c7', 1250, 'EUR'],
        ], array_map(static fn($line) => [
            $line->side, $line->account, $line->customer, $line->minor, $line->currency,
        ], $lines));
    }

    protected function signed(string $body, ?string $timestamp = null, ?Payments $account = null, ?string $key = null): Outcome
    {
        $time = $timestamp ?? $this->vector['timestamp'];
        $mac = hash_hmac('sha256', "$time.$body", $key ?? $this->vector['key']);

        return ($account ?? $this->payments)->receive($body, $time, $mac);
    }

    /** @param array<string,mixed> $changes */
    protected function send(array $changes = []): Outcome
    {
        $event = json_decode($this->vector['body'], true, 8, JSON_THROW_ON_ERROR);

        return $this->signed(json_encode(array_replace($event, $changes), JSON_THROW_ON_ERROR));
    }

    public function testAuthenticationPrecedesParsingAndUsesOriginalBytes(): void
    {
        $this->register();
        ['timestamp' => $time, 'signature' => $mac, 'body' => $body] = $this->vector;
        foreach (['', strtoupper($mac), substr($mac, 1), "$mac\n", str_repeat('g', 64)] as $bad) {
            self::assertSame(Outcome::InvalidSignature, $this->payments->receive($body, $time, $bad));
        }
        foreach (["$time\n", " $time", "+$time", '0' . $time, '176722560O'] as $bad) {
            self::assertSame(Outcome::InvalidSignature, $this->signed($body, $bad));
        }
        self::assertSame(Outcome::InvalidSignature, $this->payments->receive($body . ' ', $time, $mac));
        self::assertSame(Outcome::InvalidSignature, $this->payments->receive('{', $time, $mac));
        self::assertSame(Outcome::InvalidSignature, $this->signed($body, key: 'another-key'));
        self::assertSame(Outcome::InvalidPayload, $this->signed('{'));
        foreach ([-301, 301] as $delta) {
            self::assertSame(Outcome::InvalidSignature, $this->signed($body, (string) ($this->vector['now'] + $delta)));
        }
        self::assertSame(['pending', 0, 0, 0, 0, 0], $this->facts());
        self::assertSame(Outcome::Posted, $this->signed($body, (string) ($this->vector['now'] - 300)));
        $reordered = '{"currency":"EUR", "amount_minor":1250,"type":"succeeded","payment_id":"pay_17","event_id":"evt_01"}';
        self::assertSame(Outcome::DuplicateEvent, $this->signed($reordered, (string) ($this->vector['now'] + 300)));
        self::assertSame(['succeeded', 1, 1, 2, 1, 1250], $this->facts());
    }

    public function testStrictValidationAndCorrection(): void
    {
        foreach ([0, -1, 1.25, false, true, '1250', 1_000_000_000, null, []] as $invalid) {
            self::assertSame(Outcome::InvalidPayload, $this->payments->register('pay_17', 'c7', $invalid, 'EUR'));
            self::assertSame(Outcome::InvalidPayload, $this->send(['amount_minor' => $invalid]));
        }
        self::assertSame(Outcome::InvalidPayload, $this->payments->register('pay_17', 'bad!', 1, 'EUR'));
        self::assertSame([null, 0, 0, 0, 0, 0], $this->facts());
        $this->register();
        foreach (['[]', 'null', '{}', '{"type":"failed"}', str_replace('1250', '1250.0', $this->vector['body'])] as $body) {
            self::assertSame(Outcome::InvalidPayload, $this->signed($body));
        }
        foreach (['', 'a b', "id\n", 'é', 'a:b', str_repeat('x', 65), 42, false, null] as $bad) {
            self::assertSame(Outcome::InvalidPayload, $this->send(['event_id' => $bad]));
            self::assertSame(Outcome::InvalidPayload, $this->send(['payment_id' => $bad]));
        }
        foreach ([
            ['type' => 'paid'], ['type' => []], ['scope' => 'B'], ['currency' => 'GBP'],
            ['currency' => null], ['customer_ref' => 'other'], ['destination' => 'test'],
        ] as $bad) {
            self::assertSame(Outcome::InvalidPayload, $this->send($bad));
        }
        self::assertSame(Outcome::TermsMismatch, $this->send(['amount_minor' => 1249]));
        self::assertSame(Outcome::TermsMismatch, $this->send(['currency' => 'USD']));
        self::assertSame(['pending', 0, 0, 0, 0, 0], $this->facts());
        self::assertSame(Outcome::Posted, $this->original());
        self::assertSame(['succeeded', 1, 1, 2, 1, 1250], $this->facts());
    }

    public function testRegistrationReplayAndScopeIsolation(): void
    {
        self::assertSame(Outcome::UnknownPayment, $this->original());
        self::assertSame([null, 0, 0, 0, 0, 0], $this->facts());
        $this->register();
        foreach ([['C7', 1250, 'EUR'], ['c7', 1249, 'EUR'], ['c7', 1250, 'USD']] as $terms) {
            self::assertSame(Outcome::RegistrationConflict, $this->payments->register('pay_17', ...$terms));
        }
        self::assertSame(Outcome::Posted, $this->original());
        self::assertSame(Outcome::AlreadyRegistered, $this->payments->register('pay_17', 'c7', 1250, 'EUR'));
        foreach (['B', 'a'] as $scope) {
            $b = $this->account($scope, 'demo-' . $scope);
            self::assertSame(Outcome::Registered, $b->register('pay_17', 'other', 1250, 'EUR'));
            self::assertSame(Outcome::InvalidSignature, $this->signed($this->vector['body'], account: $b));
            self::assertSame(Outcome::Posted, $this->signed($this->vector['body'], account: $b, key: 'demo-' . $scope));
            self::assertSame(['succeeded', 1, 1, 2, 1, 1250], $this->facts($scope, 'pay_17', 'other'));
            self::assertSame(0, $this->facts($scope)[5]);
        }
        self::assertSame(Outcome::Registered, $this->payments->register('PAY_17', 'C7', 1250, 'EUR'));
        self::assertSame(Outcome::Posted, $this->send(['payment_id' => 'PAY_17', 'event_id' => 'EVT_01']));
        self::assertSame(['succeeded', 1, 1, 2, 1, 1250], $this->facts('A', 'PAY_17', 'C7'));
        self::assertSame(['succeeded', 1, 1, 2, 1, 1250], $this->facts());
    }

    public function testReplayPrecedenceAndSecondSuccess(): void
    {
        $this->register();
        self::assertSame(Outcome::Registered, $this->payments->register('pay_18', 'c8', 1250, 'EUR'));
        self::assertSame(Outcome::Posted, $this->original());
        foreach ([
            ['payment_id' => 'pay_18'], ['payment_id' => 'missing'], ['amount_minor' => 1],
            ['currency' => 'USD'], ['type' => 'failed'],
        ] as $change) {
            self::assertSame(Outcome::EventConflict, $this->send($change));
        }
        self::assertSame(Outcome::AlreadyPosted, $this->send(['event_id' => 'second']));
        self::assertSame(Outcome::DuplicateEvent, $this->send(['event_id' => 'second']));
        self::assertSame(['succeeded', 2, 1, 2, 1, 1250], $this->facts());
        self::assertSame(['pending', 0, 0, 0, 0, 0], $this->facts('A', 'pay_18', 'c8'));
    }

    /** @return iterable<string,array{list<string>,list<Outcome>}> */
    public static function orders(): iterable
    {
        $i = Outcome::Ignored;
        $u = Outcome::Updated;
        $p = Outcome::Posted;
        yield 'pfs' => [['pending', 'failed', 'succeeded'], [$i, $u, $p]];
        yield 'psf' => [['pending', 'succeeded', 'failed'], [$i, $p, $i]];
        yield 'fps' => [['failed', 'pending', 'succeeded'], [$u, $i, $p]];
        yield 'fsp' => [['failed', 'succeeded', 'pending'], [$u, $p, $i]];
        yield 'spf' => [['succeeded', 'pending', 'failed'], [$p, $i, $i]];
        yield 'sfp' => [['succeeded', 'failed', 'pending'], [$p, $i, $i]];
    }

    /**
     * @param list<string> $order
     * @param list<Outcome> $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('orders')]
    public function testEveryOrder(array $order, array $expected): void
    {
        $this->register();
        foreach ($order as $index => $type) {
            $changes = ['event_id' => "event_$index", 'type' => $type];
            self::assertSame($expected[$index], $this->send($changes));
            self::assertSame(Outcome::DuplicateEvent, $this->send($changes));
        }
        self::assertSame(['succeeded', 3, 1, 2, 1, 1250], $this->facts());
    }

    public function testFailureThenPending(): void
    {
        $this->register();
        self::assertSame(Outcome::Updated, $this->send(['type' => 'failed']));
        self::assertSame(['failed', 1, 0, 0, 0, 0], $this->facts());
        self::assertSame(Outcome::Ignored, $this->send(['type' => 'pending', 'event_id' => 'later']));
        self::assertSame(Outcome::Ignored, $this->send(['type' => 'failed', 'event_id' => 'again']));
        self::assertSame(['failed', 3, 0, 0, 0, 0], $this->facts());
    }

    /** @param list<array{string,int,string}> $rows */
    protected function seed(array $rows): void
    {
        foreach ($rows as [$id, $minor, $currency]) {
            self::assertSame(Outcome::Registered, $this->payments->register($id, 'c7', $minor, $currency));
            self::assertSame(Outcome::Posted, $this->send([
                'event_id' => $id, 'payment_id' => $id, 'amount_minor' => $minor, 'currency' => $currency,
            ]));
        }
    }

    /**
     * @param list<array{string,int,string}> $rows
     * @return list<array{string,string}>
     */
    protected function differences(array $rows, string $scope = 'A'): array
    {
        $report = (new Reconcile($this->store))->compare($scope, new StatementRows($rows));
        self::assertSame(ReportStatus::Complete, $report->status);

        return array_map(static fn(array $item) => [$item[0], $item[1]->value], $report->differences);
    }

    public function testFrozenStatementAndExactIds(): void
    {
        self::assertSame([], $this->differences([]));
        $rows = [['10', 1, 'EUR'], ['2', 2, 'EUR'], ['02', 3, 'USD'], ['X', 999_999_999, 'USD']];
        $this->seed($rows);
        self::assertSame([], $this->differences($rows));
        self::assertSame([
            ['02', 'missing_provider'], ['10', 'missing_provider'], ['2', 'missing_provider'],
            ['X', 'amount_mismatch'], ['X', 'currency_mismatch'], ['x', 'missing_local'],
        ], $this->differences([['X', 100, 'EUR'], ['x', 200, 'EUR']]));
        self::assertSame([], $this->differences([], 'B'));
        self::assertSame([['X', 'missing_local']], $this->differences([['X', 1, 'EUR']], 'a'));
        $snapshot = $this->store->snapshot('A');
        self::assertSame(3, $snapshot->customerCredit('c7', 'EUR'));
        self::assertSame(1_000_000_002, $snapshot->customerCredit('c7', 'USD'));
        self::assertSame(0, $snapshot->customerCredit('C7', 'USD'));
    }

    public function testInvalidStatementsAreRejectedInFull(): void
    {
        $this->seed([['local', 5, 'EUR']]);
        $service = new Reconcile($this->store);
        foreach ([['p', 1, 'EUR'], ['p', 2, 'USD'], ['bad!', 1, 'EUR'], ['x', '1', 'EUR'], [], 'x'] as $row) {
            $report = $service->compare('A', new StatementRows([['p', 1, 'EUR'], $row]));
            self::assertSame(ReportStatus::InvalidStatement, $report->status);
            self::assertSame([], $report->differences);
        }
    }

    public function testOnlyCompareTermsOfTwoSuccesses(): void
    {
        $this->register();
        $statement = [['pay_17', 100, 'USD']];
        self::assertSame([['pay_17', 'missing_local']], $this->differences($statement));
        self::assertSame(Outcome::Updated, $this->send(['type' => 'failed']));
        self::assertSame([['pay_17', 'missing_local']], $this->differences($statement));
        self::assertSame([], $this->differences([]));
    }

    public function testAmbiguousMembersDoNotConsumeEvent(): void
    {
        $this->register();
        $ambiguous = '{"amount_\u006dinor":1,' . substr($this->vector['body'], 1);
        self::assertSame(Outcome::InvalidPayload, $this->signed($ambiguous));
        self::assertSame(['pending', 0, 0, 0, 0, 0], $this->facts());
        self::assertSame(Outcome::Posted, $this->original());
    }

    public function testNumericLookingReferencesStayDistinct(): void
    {
        $this->seed([['0e1', 100, 'EUR'], ['0e2', 100, 'EUR']]);
        self::assertSame(Outcome::EventConflict, $this->send([
            'event_id' => '0e1', 'payment_id' => '0e2', 'amount_minor' => 100,
        ]));
        self::assertSame([], $this->differences([['0e1', 100, 'EUR'], ['0e2', 100, 'EUR']]));
    }
}
