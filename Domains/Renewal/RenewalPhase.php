<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal;

/** Where a renewal stands when RenewalEligibility checks it. */
enum RenewalPhase
{
    /** New debt: billing, an owner or staff asks for a renewal invoice. */
    case Issue;
    /** Issued debt is funded, collected or released, and nothing has been sent yet. */
    case Collection;
    /** The registrar renewal is about to be sent for a request. */
    case Execution;
    /** A sent attempt is reconciled: whether it may be sent no longer matters, only that the holding still renews. */
    case Settlement;
}
