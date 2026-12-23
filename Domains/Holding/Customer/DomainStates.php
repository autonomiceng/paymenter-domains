<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Customer;
use Paymenter\Extensions\Servers\Domains\{Dns\CompanyLabels, Renewal\BillingCalendar};
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalRepeatWait;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{DomainBilling, RenewalStop};
use Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{RenewalCycles, RenewalRedemption};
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
        $reason = (string) (($d->renewal_policy ?? [])['departure']['reason'] ?? '');
        return [$reason === 'deleted' ? 'departed_deleted' : 'departed', isset(HoldingDeparture::REASONS[$reason]) ? rtrim(HoldingDeparture::REASONS[$reason], '.') : null];
    }
    /** @return array{0:string,1:?string} */
    public static function managed(Domain $d, ?Operation $op, ?int $daysLeft, bool $renewalOff): array
    {
        if ($d->adoptionPending()) { return ['adoption_pending', null]; }
        try { if (DepartureChecks::suspected($d)) { return ['departure_suspected', null]; } }
        catch (\Illuminate\Contracts\Encryption\DecryptException) { return ['needs_review', null]; }
        if ($op && self::current($op, $d) && in_array($d->status, ['registration_pending', 'transfer_pending', 'needs_review'], true)) {
            $register = $op->action === 'register';
            $state = match (true) {
                ($wait = \Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus::waitWord($op->state, $op->safe_code)) !== null => [$wait, null],
                \Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus::readsAs($op->state, $op->safe_code) === 'setup_required' => ['setup_required', null],
                $op->state === 'held' || \Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus::readsAs($op->state, $op->safe_code) === 'needs_review' => $register ? ['registration_held', null] : ['held', 'Transfer on hold'],
                $op->state === 'uncertain' => $register ? ['registration_unconfirmed', null] : ['uncertain', 'Transfer not confirmed'],
                default => null,
            };
            if ($state) { return $state; }
        }
        if ($d->status === 'departed') { return self::departed($d); }
        if ($d->status !== 'active') { return [$d->status, null]; }
        return match (true) {
            $daysLeft === null => ['active_no_expiry', null],
            $daysLeft < 0 => [RenewalRedemption::current($d) ? 'redemption' : 'expired', null],
            $daysLeft === 0 => ['expires_today', null],
            $renewalOff && BillingCalendar::expiryWarning($daysLeft) => ['renewal_off_expiring', null],
            default => ['active', null],
        };
    }
    /** One owned domain's customer state from batch-loaded inputs. The Domains list and the domain page both call this. */
    public static function project(Domain $d, DomainStateInputs $in, \DateTimeImmutable $now): DomainState
    {
        $daysLeft = BillingCalendar::daysLeft($d->provider_expires_at?->format('Y-m-d'), $now); $stops = $in->stops($d);
        if ($d->adoptionPending()) { return new DomainState(['adoption_pending', null], [], null, $stops, '', true, daysLeft: $daysLeft); }
        $op = $in->acquisition($d); $policy = $stops['policy']; $off = RenewalStop::stopped($stops);
        $order = $op ? OwnedDomains::order($d, $op, $in->invoice($op->invoice_id, $d), OwnedDomains::closed($in->service($d)?->status, $in->stopped($d)), $in->paying(), $in->money()) : [];
        $status = $policy === null ? ['needs_review', null] : OwnedDomains::orderStatus(self::managed($d, $op, $daysLeft, $off), $d, $order);
        $renewal = $policy !== null && $d->status === 'active' ? ($off ? 'Off' : 'On') : '';
        // Unreadable renewal settings show no renewal invoice: the status already says we are checking the domain.
        try { $cycle = $policy === null ? [] : self::cycle($d, $in, $now); } catch (\Throwable) { $cycle = ['current' => ['status' => 'review']]; }
        try { $calendar = $d->provider_expires_at ? BillingCalendar::dates($d->provider_expires_at, ...BillingCalendar::timing($in->settings($d))) : null; } catch (\Throwable) { $calendar = null; }
        // Billing stops issuing on the clock's own date, so the projection uses that date too, not UTC.
        $imported = $d->provenance === 'adopted' && $renewal === 'On' && !isset($cycle['current']) && $d->provider_expires_at !== null && ($calendar === null || BillingCalendar::reached($calendar['due'], $now));
        $invoice = $in->invoice($in->cycle($d)?->invoice_id, $d); $paid = $invoice !== null && ($invoice->status === 'paid' || in_array((int) $invoice->id, $in->paying(), true));
        return new DomainState($status, $order, $op, $stops, $renewal, $off, $cycle['current'] ?? null, $cycle['retained'] ?? null, $cycle['due'] ?? null, $cycle['early'] ?? false, $calendar, $imported, $daysLeft, $paid);
    }
    /** This expiry's renewal invoice as billing sees it: current (its pending invoice link or an owner status), or retained once
     * settled when nothing replaces it, with the current invoice's due date. A renewal without an expiry is ours to check. */
    public static function cycle(Domain $d, DomainStateInputs $in, \DateTimeImmutable $now): array
    {
        if (!$d->provider_expires_at) { return ['current' => $in->renewed($d) ? ['status' => 'review'] : null]; }
        $cycle = $in->cycle($d);
        if (!$cycle) { return []; }
        $check = $in->check($cycle);
        $review = ['status' => 'review', ...(($check['tone'] ?? null) === 'prog' ? ['check' => $check] : [])];
        $receiptRetired = RenewalCycles::receiptRetired($cycle);
        if (RenewalCycles::replacementCandidate($cycle, $d) && (!$receiptRetired || !$in->unproven($d))) {
            // A retired or refunded invoice permits a replacement only when billing's proof holds.
            if ($in->unproven($d)) { return ['current' => ['status' => 'review']]; }
            if ($cycle->safe_code === 'renewal_cancelled_unpaid') { return ['retained' => RenewalCycles::closedEarly($cycle) ? null : ['status' => 'cancelled']]; }
            $returned = RenewalCycles::lateNote($cycle, settled: true, moneyFor: $in->money());
            return ['retained' => $returned !== null ? ['status' => 'returned', 'note' => $returned] : ($receiptRetired ? null : ['status' => 'review'])];
        }
        // A cancelled renewal whose payment return is recorded is settled: it reads as History does, never as under review.
        if (($returned = RenewalCycles::lateNote($cycle, settled: true, moneyFor: $in->money())) !== null) { return ['current' => ['status' => 'returned', 'note' => $returned]]; }
        $l = $in->ledger($d, collect([$cycle]));
        try { $invoice = DomainBilling::existingInvoice($cycle, $l, allowCancelled: true); } catch (\Throwable) { return ['current' => $review]; }
        $due = $invoice->due_at?->format('Y-m-d');
        // Still pending after its deadline: under review until the writer, once AE has cleared its payments, closes it.
        if ($invoice->status === 'pending' && RenewalCycles::expiredInvoice($cycle, $now)) { return ['current' => ['status' => 'review'], 'due' => $due]; }
        $current = match (self::issuedState($cycle, $invoice, $d, $l)) {
            // A failed charge (Auto Pay or a card) leaves the invoice open: the page says so instead of only "Invoice ready".
            'pending' => ['invoice' => route('invoices.show', $invoice), ...($in->paymentDeclined($cycle, $invoice) ? ['declined' => true] : [])],
            'paid' => ['status' => 'paid', ...self::goes($cycle)],
            'closed' => ['status' => 'closed'],
            'cancelled' => ['status' => 'cancelled'],
            default => $review };
        return ['current' => $current, 'due' => $due, 'early' => isset($current['invoice']) && RenewalCycles::early($cycle, $now) !== null];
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
