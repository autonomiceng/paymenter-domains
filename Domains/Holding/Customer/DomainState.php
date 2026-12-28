<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Customer;
use Paymenter\Extensions\Servers\Domains\{Models\Operation, Renewal\Cycle\NextInvoice};
/** One customer domain's state, built by DomainStates::project. The Domains list and the domain page both read it,
 * so their status, order, renewal setting and renewal invoice agree.
 * status: [state, reason] for StatusPill. order: PendingOrder::order. stops: the RenewalStop read ledger.
 * renewal: '' (no renewal row), 'On' or 'Off'. renewalOff: future renewals stop (an import still being confirmed counts).
 * cycle: the current renewal invoice as OwnedDomains::renewalCycle words it (['invoice' => url] or ['status' => ...]), or null.
 * retained: the status a settled earlier invoice for this expiry keeps when nothing replaces it, or null.
 * due: the current invoice's due date.
 * next: the next scheduled renewal invoice, or why there is none; null while an import waits.
 * invoiceLink: this expiry's renewal invoice as DomainStates::renewalInvoice reads it; empty without one.
 * imported: an imported domain's next invoice is past its due date and was never issued, so we check it. */
final readonly class DomainState
{
    public function __construct(public array $status, public array $order, public ?Operation $acquisition, public array $stops,
        public string $renewal, public bool $renewalOff, public ?array $cycle = null, public ?array $retained = null, public ?string $due = null,
        public ?NextInvoice $next = null, public bool $imported = false, public ?int $daysLeft = null, public array $invoiceLink = []) {}
    /** Auto-renew is on, but a hold keeps the next invoice from going out. */
    public function paused(): bool { return !$this->renewalOff && ($this->next?->paused() ?? false); }
    /** No invoice was issued though its day has passed and the domain hasn't expired. */
    public function invoiceMissing(\DateTimeImmutable $now): bool
    { return $this->renewal === 'On' && $this->daysLeft > 0 && $this->invoice() === [] && ($this->next?->missing($now) ?? false); }
    /** The renewal invoice a reader without a Renew now action sees: the current one, a settled one, or an imported domain's missing one. */
    public function invoice(): array
    { return $this->cycle ?? $this->retained ?? ($this->imported ? ['status' => 'review'] : []); }
}
