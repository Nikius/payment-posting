<?php

declare(strict_types=1);

namespace PaymentPosting\Adapter\MySql;

use RuntimeException;

/** @internal A concurrent registration or receipt won its primary key. */
final class IdentityRace extends RuntimeException
{
}
