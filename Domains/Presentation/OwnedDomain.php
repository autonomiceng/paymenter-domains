<?php
// Enom 444f31c owner/service presentation; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation;
/**
 * Customer data only. No models, binding, operation keys, provider IDs or financial evidence.
 * status, tone, statusReason: the DomainStatus label, client tone and reason line. statusReasonKey identifies the detail page reason (DomainStates::reasonKey).
 * rejectedAcquisition: register or transfer when acquisition ended without the domain, independent of cancelled/payment-return wording.
 * expiry: registrar-reported registration expiry (Y-m-d), null when unconfirmed.
 * invoicesScheduled: renewal invoices go out by themselves (DomainStates::invoicesScheduled). autoPayCovers: Auto Pay covers the open renewal invoice (DomainStates::autoPay); null for list rows, which show none.
 * renewalDue: due date (Y-m-d) of the pending order or renewal invoice, not expiry
 * or a projected renewal date; null when no matching issued invoice is confirmed. renewalPastDue: that date has passed (service clock, StaffTime::zone()); false whenever renewalDue is null.
 * renewal: On or Off for an active domain's local renewal preference; otherwise empty. This does not describe the registrar's auto-renew setting.
 * renewalOff: cancellation|staff|adopted|owner, in that precedence; null when renewal is On.
 * registrar: its name, for a domain we hold. renewBy: the last day a renewal can be ordered online (Y-m-d), in the last 30 days only.
 * autoRenew: owner switch url, enabled boolean and invoice (RenewalCycles::offEffect), or empty when unavailable.
 * daysLeft: whole days from today (the service clock, UTC) to expiry; null without an expiry.
 * syncPaused: a demo domain whose demo registrar is off while a real test registrar account is in use; its synced values are Missing.
 * testEnvironment: registered through a registrar account in test mode. demo: seeded demo data (DemoData::is); views show Demo over Test.
 * owner: the registrant's name and email as last stored (a confirmed contact change, else the registration request); null when none is on file or for list rows.
 * order: a pending order's payment (OwnedDomains::order): state unpaid, paid or cancelled, kind registration or transfer, invoice url when unpaid, reviewInvoice [name, url] for ended orders under review; empty otherwise.
 * autoPay: this service's saved payment method can be charged, so a scheduled renewal invoice is charged to it.
 * autoPayAccount: the account's Auto Pay switch on Payment methods is On, even when this service is not linked.
 * restoreFee: the restore fee at the registrar that holds the domain, with one year of renewal; null when unknown or for list rows, whose history is empty too.
 * redemption: only a restore is possible, so the page shows that fee instead of the renewal rows.
 * invoiceLink: the pending order invoice or this expiry's renewal invoice in any status, redemption included: its name, url, payment status, the customer's action (DomainStates::renewalInvoice) and what is left to pay.
 * complimentary: we fund this domain's renewals, whatever renewalPrice says; false while setup is pending.
 * events: what happened to the domain, for History (OwnerEvents).
 * renewNow: eligible owner renewal request: url, terms and last request date
 * (order_by, Y-m-d), or only invoice for this cycle's issued pending invoice, or only status
 * (cancelled, paid or review) when this cycle can be neither requested nor paid, independent of new-request switches; otherwise empty.
 * A paid status may carry goes (DomainStates::goes): the fixed time a renewal waiting out Enom's 24-hour repeat refusal goes to the registrar.
 */
final readonly class OwnedDomain
{
    public function __construct(public string $name, public string $status, public string $tone,
        public ?string $expiry, public string $renewal, public ?string $renewalPrice,
        public array $actions, public array $progress, public array $setup, public array $transfer,
        public array $management, public bool $testEnvironment, public bool $changesUnavailable = false, public ?string $renewalDue = null, public bool $setupPending = false, public array $history = [], public array $events = [], public array $renewalInvoice = [], public array $renewNow = [], public ?string $renewalOff = null, public array $autoRenew = [], public ?string $statusReason = null, public bool $demo = false, public bool $syncPaused = false, public ?int $daysLeft = null, public ?array $owner = null, public array $order = [], public bool $autoPay = false, public bool $dnsCorrection = false, public int|string|null $changesRefused = null, public ?string $serviceStatus = null, public ?string $rejectedAcquisition = null, public bool $invoicesScheduled = true, public ?bool $autoPayCovers = null, public ?string $autoPayMethod = null, public bool $autoPayAccount = false, public bool $departureSuspected = false, public ?string $dnsNotice = null, public ?string $recordNotice = null, public bool $renewalPastDue = false, public ?string $restoreFee = null, public bool $redemption = false, public array $invoiceLink = [], public bool $complimentary = false, public ?string $registrar = null, public ?string $renewBy = null, public ?string $statusReasonKey = null, public array $verification = []) {}
    public function historySteps(): array
    {
        $rows = array_map(fn ($row) => [...$row, 'moment' => true], [...$this->events, ...$this->progress]);
        $named = array_column(array_column($rows, 'invoice'), 1);
        return collect($rows)->concat(array_filter($this->history, fn ($bill) => !in_array($bill['url'], $named, true)))->sortByDesc(fn ($row) => strtotime($row['date'] ?? '') ?: PHP_INT_MIN)->values()->all();
    }
}
