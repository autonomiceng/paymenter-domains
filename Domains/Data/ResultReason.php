<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Data;

enum ResultReason: string
{
    case Acknowledged = 'acknowledged';
    case Fallback = 'fallback';
    case Processing = 'processing';
    case ProvenRejected = 'proven_rejected';
    /** The registrar answered that our account or balance stopped a paid order, so it placed nothing. The values are also the hold codes. */
    case AccountRefused = 'registrar_refused_account';
    case FundsRefused = 'registrar_refused_funds';
    case RestorationRefused = 'registrar_refused_restoration';
    public const REFUSED_HOLDS = ['registrar_refused_account', 'registrar_refused_funds'];
    case Unsent = 'unsent';
    case Unresolved = 'unresolved';
    case Unsupported = 'unsupported';
    case BindingMismatch = 'binding_mismatch';
    case Unverified = 'unverified';
}
