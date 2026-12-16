<?php

declare(strict_types=1);

namespace PaymentPosting\Application\Port;

use PaymentPosting\Domain\Snapshot;

interface Snapshots
{
    public function snapshot(string $scope): Snapshot;
}
