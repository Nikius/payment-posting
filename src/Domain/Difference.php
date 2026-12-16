<?php

declare(strict_types=1);

namespace PaymentPosting\Domain;

enum Difference: string
{
    case MissingLocal = 'missing_local';
    case MissingProvider = 'missing_provider';
    case AmountMismatch = 'amount_mismatch';
    case CurrencyMismatch = 'currency_mismatch';
    case InvalidJournal = 'invalid_journal';
}
