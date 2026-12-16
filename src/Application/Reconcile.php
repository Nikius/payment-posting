<?php

declare(strict_types=1);

namespace PaymentPosting\Application;

use InvalidArgumentException;
use PaymentPosting\Application\Port\Snapshots;
use PaymentPosting\Application\Port\Statement;
use PaymentPosting\Domain\Id;
use PaymentPosting\Domain\Report;

final readonly class Reconcile
{
    public function __construct(private Snapshots $snapshots)
    {
    }

    public function compare(mixed $scope, Statement $statement): Report
    {
        $scope = Id::validate($scope);
        $provider = [];
        try {
            foreach ($statement->successes() as $id => $money) {
                if (isset($provider[$id])) {
                    return Report::invalid();
                }
                $provider[$id] = $money;
            }
        } catch (InvalidArgumentException) {
            return Report::invalid();
        }

        return Report::compare($this->snapshots->snapshot($scope), $provider);
    }
}
