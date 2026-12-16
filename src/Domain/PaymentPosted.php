<?php

declare(strict_types=1);

namespace PaymentPosting\Domain;

final readonly class PaymentPosted
{
    public function __construct(
        public string $id,
        public string $scope,
        public string $paymentId,
    ) {
    }

    public static function forPayment(string $scope, string $paymentId): self
    {
        return new self(hash('sha256', "PaymentPosted:$scope:$paymentId"), $scope, $paymentId);
    }
}
