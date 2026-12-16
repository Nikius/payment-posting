# Payment Posting

Payment Posting is a framework-independent PHP library for recording incoming payments and reconciling them with a payment provider's statement.

Your application registers an expected account top-up. The library verifies signed webhooks, tracks the payment status and records successful top-ups in a double-entry ledger. You can then compare your records with the provider's statement and check that each credit went to the right customer.

## Quick start

Run the [example](examples/legacy.php) from the repository root with PHP 8.3+ and Composer. It uses a simulated provider and in-memory storage, so you need no credentials, database or web server.

```sh
composer install
php examples/legacy.php
```

```text
changed bytes: invalid_signature -> reject
first delivery: posted -> ack
lost reply retry: duplicate_event -> ack
consumer effects: 1
c7 credit: 1250 EUR minor units
pay_17: amount_mismatch
```

## How it works

1. **Register a top-up.** Your application supplies the payment ID, customer, amount and currency. The payment starts as `pending`.
2. **Process notifications.** The demo adapter verifies the HMAC signature over the original request bytes before parsing JSON. The amount and currency must match the registration. A failed payment can later succeed.
3. **Record the credit.** On success, the library debits the provider clearing account and credits the registered customer's account. The event receipt, payment status, both ledger entries and a `PaymentPosted` outbox message commit in one transaction.
4. **Reconcile payments.** Compare successful payments with a provider statement. The report flags missing payments, differences in amount or currency, and incorrect ledger entries without changing any records.

Within each merchant and provider account, `event_id` identifies a notification and `payment_id` identifies a top-up. MySQL row locks and unique keys prevent a second credit even when different notifications arrive at the same time.

The [outbox relay](src/Application/Relay.php) publishes messages after commit. If it stops after publishing but before recording acknowledgment, it can send the same message again. Consumers should deduplicate by message ID.

## Use it in an existing PHP application

If this checkout is at `../payment-posting`, install the local package from your application's directory.

```sh
composer config repositories.payment-posting path ../payment-posting
composer require 'nikius/payment-posting:@dev'
```

For persistent storage, apply the [MySQL 8.4 schema](migrations/001_schema.sql) once and replace the example's `MemoryStore` with `MySqlStore`. Give it a dedicated PDO MySQL connection with exception mode and autocommit enabled. The library starts and commits its own transactions.

```php
use PaymentPosting\Adapter\Demo\SignedJson;
use PaymentPosting\Adapter\MySql\MySqlStore;
use PaymentPosting\Application\Payments;

// Load the scope and signing key together from trusted account configuration.
$store = new MySqlStore($pdo);
$payments = new Payments($scope, $store, new SignedJson($accountKey, time(...)));

// At checkout, register €12.50 for customer c7.
$registration = $payments->register('pay_17', 'c7', 1250, 'EUR');

// In the webhook handler, pass the unmodified request body and both headers.
$outcome = $payments->receive($rawBody, $timestamp, $signature);
```

The [example](examples/legacy.php) shows how to handle each [outcome](src/Domain/Outcome.php). Retry `unknown_payment` after registration. For `uncertain_commit`, replay the same event on a fresh connection.

During migration, assign each payment to one writer and route all retries to it. Keep the other implementation read-only until you have reconciled the two systems.

## Reconciliation

Pause writes while collecting both snapshots. Supply all successful payments for one scope at the same cutoff, with each row containing the payment ID, amount in minor units and currency.

```php
use PaymentPosting\Adapter\Demo\StatementRows;
use PaymentPosting\Application\Reconcile;
use PaymentPosting\Domain\ReportStatus;

$statement = new StatementRows([['pay_17', 1249, 'EUR']]);
$report = (new Reconcile($store))->compare($scope, $statement);

if ($report->status !== ReportStatus::Complete) {
    throw new RuntimeException($report->status->value);
}

foreach ($report->differences as [$paymentId, $code]) {
    printf("%s: %s\n", $paymentId, $code->value);
}
```

This prints `pay_17: amount_mismatch` because the provider reports €12.49 for a €12.50 top-up. Even when the amounts agree, the independent [journal check](src/Domain/JournalAudit.php) can flag a credit to the wrong customer. Repeated payment IDs invalidate the entire statement.

## Scope and limitations

Each top-up can succeed once for the full registered amount, from 1 to 999,999,999 cents in EUR or USD. The library never initiates a charge. Refunds, partial payments, fees and currency conversion are outside its scope. Reconciliation loads both snapshots into memory and cannot establish a customer's total balance.

## Running tests

Run `composer check` for unit tests and static analysis. To run the full suite, including MySQL integration tests and the example, use Docker with Compose v2.

```sh
docker compose run --rm --build verify
```

The first build downloads dependencies. The tests use an isolated MySQL 8.4 database with no host port. Run `docker compose down` to discard it.
