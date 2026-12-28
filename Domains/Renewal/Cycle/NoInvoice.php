<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Cycle;
/** Why scheduled billing sends no renewal invoice for the current expiry, the first that applies. */
enum NoInvoice
{
    /** A renewal for this expiry exists and billing won't replace it. */
    case Owned;
    /** Renewals are stopped for the domain. */
    case Off;
    /** The expiry or the site's invoice days can't be read. */
    case Undated;
    /** One of billing's own checks refuses it (DomainBilling::refuses). */
    case Refused;
    /** The day the invoice would be due is here. Scheduled billing issues none from then on. */
    case Late;
    /** Something holds this domain's renewal invoices: NextInvoice::$hold says what. */
    case Held;
}
