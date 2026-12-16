<?php

declare(strict_types=1);

namespace PaymentPosting\Domain;

enum Outcome: string
{
    case Registered = 'registered';
    case AlreadyRegistered = 'already_registered';
    case RegistrationConflict = 'registration_conflict';
    case InvalidSignature = 'invalid_signature';
    case InvalidPayload = 'invalid_payload';
    case UnknownPayment = 'unknown_payment';
    case DuplicateEvent = 'duplicate_event';
    case EventConflict = 'event_conflict';
    case TermsMismatch = 'terms_mismatch';
    case Ignored = 'ignored';
    case Updated = 'updated';
    case Posted = 'posted';
    case AlreadyPosted = 'already_posted';
    case UncertainCommit = 'uncertain_commit';
}
