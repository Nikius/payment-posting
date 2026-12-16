<?php

declare(strict_types=1);

namespace PaymentPosting\Domain;

enum Status: string
{
    case Pending = 'pending';
    case Failed = 'failed';
    case Succeeded = 'succeeded';
}
