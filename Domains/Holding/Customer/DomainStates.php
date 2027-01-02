<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Customer;
use Paymenter\Extensions\Servers\Domains\Holding\Adoption\AdoptionRenewalEligibility;
use Paymenter\Extensions\Servers\Domains\{Contracts\Clock, Dns\CompanyLabels, Renewal\BillingCalendar};
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\LateRenewal;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\{RenewalAttempt, RenewalRepeatWait, RenewalRetries};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{AutoPayAuthorization, DomainBilling, NoInvoice, NextInvoice, RenewalAutoPay, RenewalCycles, RenewalRedemption, RenewalStop};
use Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits;
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainStatus, RequestStatus};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{ContactCheck, ObservationRecords};
use Paymenter\Extensions\Servers\Domains\Management\Contacts\SavedContacts;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SiteRules;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\{DepartureChecks, HoldingDeparture};
/** The one DomainStatus state for a customer domain. The Domains list, the domain page, the service card and
 * /services all resolve through here, so a domain carries the same label on every page.
 * Managed registrations use [state, reason]; a null reason keeps the status set's default.
 * project() builds the whole customer state (status, order, renewal and its invoice) the list and the page share. */
final class DomainStates
{
    /** A confirmed departure reads from its saved record: Deleted for a registry deletion, else Transferred away, with the
     * saved reason. @return array{0:string,1:?string} */
    public static function departed(Domain $d): array
    {
        try { $reason = (string) (($d->renewal_policy ?? [])['departure']['reason'] ?? ''); }
        catch (\Illuminate\Contracts\Encryption\DecryptException) { return ['needs_review', null]; } // Deleted or transferred: only the record knows.
        return [$reason === 'deleted' ? 'departed_deleted' : 'departed', isset(HoldingDeparture::REASONS[$reason]) ? rtrim(HoldingDeparture::REASONS[$reason], '.') : null];
    }
    /** @return array{0:string,1:?string} */
    public static function managed(Domain $d, ?Operation $op, ?int $daysLeft): array
    {
        if ($d->adoptionPending()) { return ['adoption_pending', null]; }
        try { if (DepartureChecks::suspected($d)) { return ['departure_suspected', null]; } }
        catch (\Illuminate\Contracts\Encryption\DecryptException) { return ['needs_review', null]; }
        if ($op && self::current($op, $d) && in_array($d->status, Domain::PENDING, true)) {
            $register = $op->action === 'register';
            $state = match (true) {
                ($wait = RequestStatus::waitWord($op->state, $op->safe_code)) !== null => [$wait, null],
                RequestStatus::readsAs($op->state, $op->safe_code) === 'setup_required' => ['setup_required', null],
                $op->state === 'held' || RequestStatus::readsAs($op->state, $op->safe_code) === 'needs_review' => $register ? ['registration_held', null] : ['held', 'Transfer on hold'],
                $op->state === 'uncertain' => $register ? ['registration_unconfirmed', null] : ['uncertain', 'Transfer not confirmed'],
                default => null,
            };
            if ($state) { return $state; }
        }
        if ($d->status === 'departed') { return self::departed($d); }
        if ($d->status !== 'active') { return [$d->status, null]; }
        $check=ContactCheck::of(ObservationRecords::verification($d));
        return match (true) {
            $daysLeft === null => ['active_no_expiry', null],
            $daysLeft < 0 => [RenewalRedemption::current($d) ? 'redemption' : 'expired', null],
            $check === ContactCheck::UpdateContacts => ['suspended', DomainStatus::SUSPENDED['contacts']],
            $check === ContactCheck::Suspended => ['suspended', DomainStatus::SUSPENDED['email']],
            $check !== ContactCheck::Quiet => ['verify_email', null],
            $daysLeft === 0 => ['expires_today', null],
            SavedContacts::missing($d) !== null => ['contacts_incomplete', null],
            default => ['active', null],
        };
    }
    /** A transfer that did not go through leaves the domain where it was, even when the order status now describes a refund. */
    public static function reasonKey(string $state, array $order, ?string $rejected = null): string
    {
        if ($state === 'transfer_rejected' || $rejected === 'transfer') { return 'transfer_stays'; }
        return ($order['state'] ?? null) === 'cancelled' ? 'order_cancelled' : $state;
    }
    /** Auto-renew as every page and list says it, for customers and staff: Off, Paused while something holds its next invoice, or On.
     * $off: the domain's own renewals stop. */
    public static function autoRenew(Domain $d, bool $off, ?NextInvoice $next): string
    { return $off || $d->adoptionPending() || AdoptionRenewalEligibility::unproven($d) ? 'Off' : ($next?->paused() ? 'Paused' : 'On'); }
    /** For staff: billing should have issued this term's renewal invoice and didn't, on an active domain that hasn't expired. The customer's answer also knows a settled one (DomainState::invoiceMissing). */
    public static function invoiceMissing(Domain $d, ?NextInvoice $next, \DateTimeImmutable $now): bool
    { return $d->status === 'active' && BillingCalendar::daysLeft($d->provider_expires_at?->format('Y-m-d'), $now) > 0 && ($next?->missing($now) ?? false); }
    /** One owned domain's customer state from batch-loaded inputs. The Domains list and the domain page both call this. */
    public static function project(Domain $d, DomainStateInputs $in, \DateTimeImmutable $now): DomainState
    {
        $daysLeft = BillingCalendar::daysLeft($d->provider_expires_at?->format('Y-m-d'), $now); $stops = $in->stops($d);
        if ($d->adoptionPending()) { return new DomainState(['adoption_pending', null], [], null, $stops, '', true, daysLeft: $daysLeft); }
        $op = $in->acquisition($d); $policy = $stops['policy']; $off = RenewalStop::stopped($stops) || AdoptionRenewalEligibility::unproven($d);
        $order = $op ? PendingOrder::order($d, $op, $in->invoice($op->invoice_id, $d), PendingOrder::closed($in->service($d)?->status, $in->stopped($d)), $in->paying(), $in->money(), $now) : [];
        if (($order['state'] ?? null) === 'unpaid') { $bill = $in->invoice($op->invoice_id, $d); $order['processing'] = $in->paymentProcessing($bill); $order['left'] = $order['processing'] ? null : $in->left($bill); }
        $status = $policy === null ? ['needs_review', null] : PendingOrder::orderStatus(self::managed($d, $op, $daysLeft), $d, $order);
        $renewal = $policy !== null && $d->status === 'active' ? ($off ? 'Off' : 'On') : '';
        $cycle = self::readCycle($d, $in, $now);
        $next = DomainBilling::nextInvoice([...$stops, 'service' => $in->service($d), 'account' => $in->account($d)], $in->owned($d), $in->timing(), $now);
        $imported = $d->provenance === 'adopted' && $renewal === 'On' && $d->provider_expires_at !== null && in_array($next->none, [NoInvoice::Undated, NoInvoice::Late], true);
        return new DomainState($status, $order, $op, $stops, $renewal, $off, $cycle['current'] ?? null, $cycle['retained'] ?? null, $cycle['due'] ?? null, $next, $imported, $daysLeft, self::renewalInvoice($d, $in, $now, $cycle));
    }
    /** The renewal invoice customers and staff both show: which one, its payment status, and what a customer can do with it now.
     * status: pending, processing, paid, review, closed, cancelled or returned, null once settled and replaceable. open: it is still owed.
     * action: pay, open (nothing to pay), support, or null while it is under review, in redemption or in a suspected departure.
     * due: the day a payable one is due. until: the expiry it renews to. */
    public static function renewalInvoice(Domain $d, DomainStateInputs $in, \DateTimeImmutable $now, ?array $cycle = null): array
    {
        $op = $in->cycle($d); $invoice = $in->invoice($op?->invoice_id, $d);
        if (!$invoice || !self::current($op, $d)) { return []; }
        $cycle ??= self::readCycle($d, $in, $now); $read = $cycle['current'] ?? $cycle['retained'] ?? null;
        $status = $read ? $read['status'] ?? ($in->paymentProcessing($invoice) ? 'processing' : 'pending') : null;
        $hold = self::hold($d, $now);
        // An unreadable registrar read only stops a payment. An invoice that is paid, being paid or closed keeps its link.
        $held = $status === 'pending' ? $hold !== null || self::latePaused($op) : !in_array($hold, [null, 'needs_review'], true);
        $action = $held ? null : match ($status) { 'pending' => 'pay', 'processing', 'paid', 'returned' => 'open', 'closed', 'cancelled' => 'support', default => null };
        return ['id' => (int) $invoice->id, 'name' => ($link = \Paymenter\Extensions\Servers\Domains\Presentation\CustomerValues::invoiceLink($invoice))[0], 'url' => $link[1], 'paid' => $invoice->status === 'paid', 'status' => $status,
            'open' => $invoice->status === 'pending' && !in_array($op->state, RequestStatus::FINISHED, true),
            ...($action === 'pay' ? self::paymentDates($op, $d, $now, fn() => $in->canRetireUnpaid($d, $op)) : ['last_payment' => null]),
            'action' => $action, 'due' => $action === 'pay' ? $invoice->due_at?->format('Y-m-d') : null, 'until' => $op->expected_expires_at?->format('Y-m-d')];
    }
    /** A paid late renewal keeps its frozen deadline. An unpaid one waits for the site to resume. */
    private static function latePaused(Operation $op): bool
    { return isset($op->policy['renewal']['late']) && (!SiteRules::on('late_renewal') || LateRenewal::chargeChanged($op->registrar_key, $op->account_fingerprint)); }

    /** Why this open renewal can't be paid now. The send checks the deadline again. */
    public static function renewalHold(Operation $op, Domain $d, \DateTimeImmutable $now): ?string
    {
        if ($hold = self::hold($d, $now)) { return $hold; }
        if (rescue(static fn () => self::tooLate($op, $d, $now), false)) { return 'deadline'; }
        return self::latePaused($op) ? 'late_renewal_paused' : null;
    }
    /** The registrar takes this renewal no more (RenewalRetries::sendUntil), or its expiry day is here, when unpaid cleanup closes the invoice. */
    private static function tooLate(Operation $op, Domain $d, \DateTimeImmutable $now): bool
    { return $now->getTimestamp() > self::lastPayment($op, $d, $now); }

    /** The day Auto Pay charges this invoice, first or again, and with which card. Optional host words describe the card. */
    public static function collection(\App\Models\Invoice $invoice, ?\App\Models\Service $service): ?array
    {
        $plan = \Paymenter\Extensions\Servers\Domains\Money\StripeGateway::collection($invoice);
        $card = config('domains.renewal_card');
        // The gateway tries again only while the service still has the card it charged.
        if (($plan['retry'] ?? false) && $service?->billing_agreement_id) { $plan['charge'] = ['agreement_id'=>(int) $service->billing_agreement_id,'day'=>$plan['retry_day']]; }
        if (isset($plan['charge']) && is_callable($card)) { $plan['card'] = $card($invoice,$plan['charge']); }
        unset($plan['charge']);
        return $plan;
    }

    /** How the last payment failed: the host's words (config domains.renewal_failure), or ours without them. */
    public static function failure(\App\Models\Invoice $invoice): string
    {
        $says = config('domains.renewal_failure');
        return (is_callable($says) ? rescue(static fn () => $says($invoice)) : null) ?? 'Payment failed.';
    }

    /** paymentDates() for one request outside a loaded domain page, or why it can't be paid now: processing, a renewalHold() code,
     * or unread without a pending invoice or an expiry.
     * @return array{last_payment:int,early_close_at:?int,closing:bool}|array{why:string} */
    public static function requestPayment(Operation $op, Domain $domain, \DateTimeImmutable $now, ?RenewalAttempt $attempt = null): array
    {
        $invoice = $op->invoice;
        if ($domain->provider_expires_at === null || $invoice?->status !== 'pending') { return ['why'=>'unread']; }
        if (DomainStateInputs::processing($invoice->transactions, $invoice)) { return ['why'=>'processing']; }
        if ($hold = self::renewalHold($op, $domain, $now)) { return ['why'=>$hold]; }
        return self::paymentDates($op, $domain, $now, static fn() => RenewalCycles::canRetireUnpaid($op, [
            'domain'=>$domain, 'service'=>$domain->service, 'invoices'=>collect([$invoice]), 'items'=>$invoice->items, 'transactions'=>$invoice->transactions,
        ], $attempt));
    }

    /** An optional early invoice can close without shortening the renewal window. closing: that time has passed, so the next sweep cancels it.
     * @return array{last_payment:int,early_close_at:?int,closing:bool} */
    public static function paymentDates(Operation $op, Domain $d, \DateTimeImmutable $now, \Closure $canRetire): array
    {
        $last = self::lastPayment($op, $d, $now);
        $close = RenewalCycles::earlyCloseAt($op, $now)?->getTimestamp();
        if ($close !== null && ($close > $last || !$canRetire())) { $close = null; }
        return ['last_payment'=>$last, 'early_close_at'=>$close, 'closing'=>$close !== null && $close <= $now->getTimestamp()];
    }

    /** Whether the domain can still renew after its early invoice closes: by the scheduled invoice, or by another early one while Auto-renew is off.
     * $stops: the RenewalStop ledger. */
    public static function renewsLater(array $stops): bool
    { return match (RenewalStop::offReason($stops)) { null => true, 'owner' => SiteRules::on('early_renewal'), default => false }; }

    /** The last week a renewal can be paid. Until then its due day is the date to read. */
    public static function near(int $lastPayment, \DateTimeImmutable $now): bool
    { return $lastPayment - $now->getTimestamp() <= 7 * 86400; }

    /** Last payable second. Both the invoice and the registrar must still accept this renewal. */
    public static function lastPayment(Operation $op, Domain $d, \DateTimeImmutable $now): int
    {
        $until = RenewalRetries::sendUntil($op, $d);
        $closes = RenewalCycles::closesAt($op, $now->getTimezone());
        return min($until, $closes ?? $until)->getTimestamp() - 1;
    }
    /** The three managed() states that stop a payment: an unreadable registrar read proves nothing, so it takes no money. Lists ask for every row, and managed() also reads each domain's contact changes. */
    private static function hold(Domain $d, \DateTimeImmutable $now): ?string
    {
        try { if (DepartureChecks::suspected($d)) { return 'departure_suspected'; } }
        catch (\Illuminate\Contracts\Encryption\DecryptException) { return 'needs_review'; }
        return $d->status === 'active' && !$d->adoptionPending() && BillingCalendar::daysLeft($d->provider_expires_at?->format('Y-m-d'), $now) < 0
            && RenewalRedemption::current($d) ? 'redemption' : null;
    }
    /** Whether the linked method covers the open renewal invoice, and whether only a payment pause keeps it from that. Covers is null without a payable invoice or a linked method, or when it can't be read.
     * @return array{covers:?bool,paused:bool} */
    public static function autoPay(Domain $d, ?DomainState $state, Clock $clock): array
    { return ($state?->invoiceLink['action'] ?? null) === 'pay' && RenewalAutoPay::ready($d->service) ? (new AutoPayAuthorization($clock))->answer($state->invoiceLink['id']) : ['covers' => null, 'paused' => false]; }
    /** cycle() for a page: unreadable renewal settings show no renewal invoice, since the status already says we are checking the domain. */
    private static function readCycle(Domain $d, DomainStateInputs $in, \DateTimeImmutable $now): array
    { try { return RenewalStop::policy($d) === null ? [] : self::cycle($d, $in, $now); } catch (\Throwable) { return ['current' => ['status' => 'review']]; } }
    /** This expiry's renewal invoice as billing sees it: current (its pending invoice link or an owner status), or retained once
     * settled when nothing replaces it, with the current invoice's due date. A renewal without an expiry is ours to check. */
    public static function cycle(Domain $d, DomainStateInputs $in, \DateTimeImmutable $now): array
    {
        if (!$d->provider_expires_at) { return ['current' => $in->cycle($d) ? ['status' => 'review'] : null]; }
        $cycle = $in->cycle($d);
        if (!$cycle) { return []; }
        $check = $in->check($cycle);
        $review = ['status' => 'review', ...(($check['tone'] ?? null) === 'prog' ? ['check' => $check] : [])];
        $receiptRetired = RenewalCycles::receiptRetired($cycle);
        if (RenewalCycles::replacementCandidate($cycle, $d) && (!$receiptRetired || !$in->owned($d))) {
            // A retired or refunded invoice permits a replacement only when billing's proof holds.
            if ($in->owned($d)) { return ['current' => ['status' => 'review']]; }
            if ($cycle->safe_code === 'renewal_cancelled_unpaid') { return ['retained' => RenewalCycles::closedEarly($cycle) ? null : ['status' => 'cancelled']]; }
            $returned = RenewalCycles::lateNote($cycle, settled: true, moneyFor: $in->money());
            return ['retained' => $returned !== null ? ['status' => 'returned', 'note' => $returned] : ($receiptRetired ? null : ['status' => 'review'])];
        }
        // A cancelled renewal whose payment return is recorded is settled: it reads as History does, never as under review.
        if (($returned = RenewalCycles::lateNote($cycle, settled: true, moneyFor: $in->money())) !== null) { return ['current' => ['status' => 'returned', 'note' => $returned]]; }
        $l = $in->ledger($d, collect([$cycle]));
        try { $invoice = DomainBilling::existingInvoice($cycle, $l, allowCancelled: true); } catch (\Throwable) { return ['current' => $review]; }
        $due = $invoice->due_at?->format('Y-m-d');
        // Still pending after its deadline: under review until the writer, once AE has cleared its payments, closes it, also with a payment on its way.
        if ($invoice->status === 'pending' && self::tooLate($cycle, $d, $now)) { return ['current' => ['status' => 'review'], 'due' => $due]; }
        $current = match (self::issuedState($cycle, $invoice, $d, $l)) {
            // A failed charge (Auto Pay or a card) leaves the invoice open: the page says so instead of only "Invoice ready".
            'pending' => ['invoice' => route('invoices.show', $invoice), ...($in->paymentDeclined($cycle, $invoice) ? ['declined' => true] : [])],
            'paid' => ['status' => 'paid', ...self::goes($cycle)],
            'closed' => ['status' => 'closed'],
            'cancelled' => ['status' => 'cancelled'],
            default => $review };
        return ['current' => $current, 'due' => $due];
    }
    /** A checked renewal invoice as the owner reads it: pending (pay it), paid, closed, cancelled, or review while we check it.
     * A cancelled invoice reads cancelled only when its ledger $l proves the renewal unpaid and unsent; otherwise we check it. */
    public static function issuedState(Operation $cycle, \App\Models\Invoice $invoice, Domain $domain, array $l): string
    {
        return match (true) {
            $invoice->status === 'cancelled' => RenewalCycles::canRetireUnpaid($cycle, $l) ? 'cancelled' : 'review',
            $cycle->state === 'waiting' && $invoice->status === 'pending' => 'pending',
            $cycle->funding_basis === 'complimentary' && FundsWaits::closedRenewal($cycle, $domain) => 'closed',
            $invoice->status === 'paid' && in_array($cycle->state, ['waiting', 'queued', 'pending', 'succeeded'], true) => 'paid',
            default => 'review',
        };
    }
    /** goes: the fixed time a paid renewal waiting out Enom's 24-hour repeat refusal goes to the registrar (ISO, UTC). */
    public static function goes(Operation $cycle): array
    {
        $until = RenewalRepeatWait::until($cycle);
        return $until ? ['goes' => $until->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM)] : [];
    }
    /** The acquisition still describes this holding: same service, server, registrar, generation and account. */
    private static function current(Operation $op, Domain $d): bool
    {
        return (int) $op->service_id === (int) $d->service_id && (int) $op->server_id === (int) $d->server_id && $op->registrar_key === $d->registrar_key
            && (int) $op->authority_generation === (int) $d->authority_generation && $op->account_fingerprint === $d->account_fingerprint;
    }
}
