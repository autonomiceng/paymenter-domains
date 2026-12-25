<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Cycle;
use Paymenter\Extensions\Servers\Domains\Renewal\BillingCalendar;
/** The next scheduled renewal invoice for a domain's current expiry (DomainBilling::nextInvoice).
 * dates: the expiry and that invoice's issue and due days, null when either can't be known. none: why scheduled billing sends none, null when it will. */
final readonly class NextInvoice
{
    /** @param ?array{expiry:string,issue:string,due:string} $dates */
    public function __construct(public ?array $dates, public ?NoInvoice $none) {}
    /** Its issue day passed and it was not issued, though renewals are on. */
    public function missing(\DateTimeImmutable $now): bool
    { return !in_array($this->none, [NoInvoice::Owned, NoInvoice::Off, NoInvoice::Undated], true) && BillingCalendar::passed($this->dates['issue'], $now); }
}
