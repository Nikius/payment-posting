<?php

declare(strict_types=1);

namespace PaymentPosting\Domain;

enum ReportStatus: string
{
    case Complete = 'complete';
    case InvalidStatement = 'invalid_statement';
}
