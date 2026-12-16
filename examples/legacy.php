<?php

declare(strict_types=1);

use PaymentPosting\Adapter\Demo\InMemoryPublisher;
use PaymentPosting\Adapter\Demo\SignedJson;
use PaymentPosting\Adapter\Demo\StatementRows;
use PaymentPosting\Adapter\Memory\MemoryStore;
use PaymentPosting\Application\Payments;
use PaymentPosting\Application\Reconcile;
use PaymentPosting\Application\Relay;
use PaymentPosting\Domain\Outcome;
use PaymentPosting\Domain\ReportStatus;

require dirname(__DIR__) . '/vendor/autoload.php';

function hostDecision(Outcome $outcome): string
{
    return match ($outcome) {
        Outcome::InvalidSignature, Outcome::InvalidPayload => 'reject',
        Outcome::UnknownPayment, Outcome::UncertainCommit => 'retry',
        Outcome::TermsMismatch, Outcome::EventConflict, Outcome::RegistrationConflict => 'investigate',
        Outcome::Posted, Outcome::AlreadyPosted, Outcome::DuplicateEvent, Outcome::Updated,
        Outcome::Ignored, Outcome::Registered, Outcome::AlreadyRegistered => 'ack',
    };
}

// The host selects both values from trusted account configuration.
$scope = 'A';
$key = 'demo-A-only';
$store = new MemoryStore();
$verifier = new SignedJson($key, static fn(): int => 1767225600);
$payments = new Payments($scope, $store, $verifier);
$registration = $payments->register('pay_17', 'c7', 1250, 'EUR');
if (hostDecision($registration) !== 'ack') {
    throw new RuntimeException($registration->value);
}

// Synthetic sender. A controller gets these exact bytes and the two headers separately.
$body = '{"event_id":"evt_01","payment_id":"pay_17","type":"succeeded","amount_minor":1250,"currency":"EUR"}';
$timestamp = '1767225600';
$signature = hash_hmac('sha256', $timestamp . '.' . $body, $key);

// Simulate a tampered request, then a valid request whose response is lost and retried.
foreach (['changed bytes' => $body . ' ', 'first delivery' => $body, 'lost reply retry' => $body] as $label => $raw) {
    try {
        $outcome = $payments->receive($raw, $timestamp, $signature);
        printf("%s: %s -> %s\n", $label, $outcome->value, hostDecision($outcome));
    } catch (PDOException $error) {
        if (!in_array($error->errorInfo[1] ?? null, [1205, 1213, 2006, 2013], true)) {
            throw $error;
        }
        // The host can retry the original delivery with a fresh connection.
        echo "storage unavailable -> retry\n";
        throw $error;
    }
}

// A separate process can do this after commit.
$publisher = new InMemoryPublisher();
$relay = new Relay($store, $publisher->publish(...));
$relay->deliverOne();
printf("consumer effects: %d\n", count($publisher->consumed));

// Writes are paused while both snapshots are collected.
printf("c7 credit: %d EUR minor units\n", $store->snapshot($scope)->customerCredit('c7', 'EUR'));
$statement = new StatementRows([['pay_17', 1249, 'EUR']]);
$report = (new Reconcile($store))->compare($scope, $statement);
if ($report->status !== ReportStatus::Complete) {
    throw new RuntimeException($report->status->value);
}
foreach ($report->differences as [$paymentId, $code]) {
    printf("%s: %s\n", $paymentId, $code->value);
}
