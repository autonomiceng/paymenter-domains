<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Cycle;
use Paymenter\Extensions\Servers\Domains\Renewal\BillingCalendar;
/** The next scheduled renewal invoice for a domain's current expiry (DomainBilling::nextInvoice).
 * dates: the expiry and that invoice's issue and due days, null when either can't be known. none: why scheduled billing sends none, null when it will.
 * complimentary: the renewal is free, so nobody waits for its invoice.
 * hold: what holds this domain's invoices (RenewalHold), whatever none says. Null too when the caller read no service. */
final readonly class NextInvoice
{
    /** @param ?array{expiry:string,issue:string,due:string} $dates */
    public function __construct(public ?array $dates, public ?NoInvoice $none, public ?RenewalHold $hold = null, public bool $complimentary = false) {}
    /** A hold keeps this term's invoice from going out. For a domain that may have left the account everything waits, an issued invoice too. */
    public function paused(): bool
    { return $this->none === NoInvoice::Held || $this->hold === RenewalHold::Ownership; }
    /** Its issue day passed and it was not issued, though renewals are on. A held one can still go out until it is too late for this term. */
    public function missing(\DateTimeImmutable $now): bool
    {
        return !$this->complimentary && !$this->paused() && !in_array($this->none, [NoInvoice::Owned, NoInvoice::Off, NoInvoice::Undated], true)
            && BillingCalendar::passed($this->dates['issue'], $now);
    }
}
