<?php

declare(strict_types=1);

namespace PaymentPosting\Adapter\Demo;

use Closure;
use InvalidArgumentException;
use JsonException;
use PaymentPosting\Application\Port\Notifications;
use PaymentPosting\Domain\Event;
use PaymentPosting\Domain\Id;
use PaymentPosting\Domain\Money;
use PaymentPosting\Domain\Outcome;
use PaymentPosting\Domain\Status;
use SensitiveParameter;

final readonly class SignedJson implements Notifications
{
    /** @param Closure(): int $clock */
    public function __construct(#[SensitiveParameter] private string $key, private Closure $clock)
    {
        if ($key === '') {
            throw new InvalidArgumentException('Missing verifier key');
        }
    }

    public function decode(string $body, string $timestamp, string $signature): Event|Outcome
    {
        if (!preg_match('/\A[0-9]{10}\z/', $timestamp)
            || !preg_match('/\A[0-9a-f]{64}\z/', $signature)
            || abs(($this->clock)() - (int) $timestamp) > 300
            || !hash_equals(hash_hmac('sha256', $timestamp . '.' . $body, $this->key), $signature)) {
            return Outcome::InvalidSignature;
        }

        try {
            $data = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
            // json_decode collapses duplicate keys. This flat protocol allows a colon
            // only as a member separator, including when a key uses Unicode escapes.
            if (!is_array($data) || count($data) !== 5 || substr_count($body, ':') !== 5
                || !is_string($data['type'] ?? null)) {
                return Outcome::InvalidPayload;
            }
            $type = Status::tryFrom($data['type']);
            if ($type === null) {
                return Outcome::InvalidPayload;
            }

            return new Event(
                Id::validate($data['event_id'] ?? null),
                Id::validate($data['payment_id'] ?? null),
                $type,
                new Money($data['amount_minor'] ?? null, $data['currency'] ?? null),
            );
        } catch (JsonException|InvalidArgumentException) {
            return Outcome::InvalidPayload;
        }
    }
}
