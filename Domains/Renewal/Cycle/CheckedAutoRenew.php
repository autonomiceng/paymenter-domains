<?php
// MIT. See LICENSE.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Cycle;

use App\Enums\InvoiceTransactionStatus;
use App\Models\{BillingAgreement, Gateway};
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\{Crypt, DB};
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Contracts\ChangeReason;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ChangeAccess, ChangeReference};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Money\StripeGateway;
use Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus;
use Paymenter\Extensions\Servers\Domains\Renewal\{BillingCalendar, PaymentClearance};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalReplacements;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview;

/** One local billing preference. A payment cancellation would need its own approval and receipt. */
final readonly class CheckedAutoRenew
{
    private function __construct(public bool $enabled, private array $target, private string $digest) {}

    public function __debugInfo(): array { return []; }

    public static function preview(Domain $seed, int $actor, array $input): array
    {
        if (count($input) !== 1 || !is_bool($input['enabled'] ?? null)) { ChangeReason::InvalidChoice->stop(); }
        $enabled = $input['enabled'];
        return PaymentClearance::withoutCancellation((int)$seed->user_id, static function () use ($seed, $actor, $enabled): array {
            $l = HoldingLocks::take($seed, $actor);
            self::authorize($l, $actor, $enabled);
            $target = ChangeAccess::target($l['domain'], $actor);
            [$change, $digest] = self::effect($l, $enabled, $target);
            $token = Crypt::encryptString(json_encode(['checked_auto_renew_version'=>1, 'enabled'=>$enabled,
                'target'=>$target, 'digest'=>$digest], JSON_THROW_ON_ERROR));
            return compact('change', 'token');
        });
    }

    public static function open(#[\SensitiveParameter] string $token): self
    {
        try { $data = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR); }
        catch (DecryptException|\JsonException) { ChangeReason::InvalidPreview->stop(); }
        if (($data['checked_auto_renew_version'] ?? null) !== 1 || !is_bool($data['enabled'] ?? null)
            || !is_array($data['target'] ?? null) || !is_string($data['digest'] ?? null)) { ChangeReason::InvalidPreview->stop(); }
        return new self($data['enabled'], $data['target'], $data['digest']);
    }

    private static function authorize(array $l, int $actor, bool $enabled): void
    {
        if ($actor !== (int)$l['user']->id) {
            ChangeAccess::permission($l['staff'], StaffHoldingReview::permission($enabled ? 'resume' : 'stop'));
        }
    }

    /** Called before the first invoice write. A replay must not even run the daily Off cleanup. */
    public function check(array $l, int $actor, ChangeReference $ref): ?array
    {
        self::authorize($l, $actor, $this->enabled);
        if ($this->target !== ChangeAccess::target($l['domain'], $actor)) { ChangeReason::TargetChanged->stop(); }
        // The owner lock serializes both writers. Use current reads even in a gateway-owned transaction.
        if (Operation::where('operation_key', $ref->operationKey)->lockForUpdate()->first()) { ChangeReason::ReferenceConflict->stop(); }
        if ($receipt = self::receipt($ref, (int)$l['user']->id, (int)$l['domain']->id, $this, $actor)) { return $receipt; }
        [, $digest] = self::effect($l, $this->enabled, $this->target, submitting: true);
        if (!hash_equals($this->digest, $digest)) { ChangeReason::BillingChanged->stop(); }
        return null;
    }

    public function digest(): string { return $this->digest; }

    /** The same audit row commits with the switch. It remains the answer after later switches and cycles. */
    public static function receipt(ChangeReference $ref, int $owner, int $domain, ?self $approval = null, ?int $actor = null): ?array
    {
        $row = DB::table(Audit::TABLE)->where('notice_key', $ref->eventKey)
            ->when($approval, static fn($q) => $q->lockForUpdate())->first();
        if (!$row) { return null; }
        if (!$approval && $row->kind === 'expired') { return null; }
        if ($row->subject_type !== 'domain' || (int)$row->subject_id !== $domain || (int)$row->owner_id !== $owner
            || !in_array($row->kind, ['owner_auto_renew','cold:owner_auto_renew'], true)) { ChangeReason::ReferenceConflict->stop(); }
        try { $entry = Audit::details($row); }
        catch (\DomainException) { ChangeReason::OutcomeUnavailable->stop(); }
        if (!is_bool($entry['data']['enabled'] ?? null) || !is_string($entry['checked'] ?? null) || ($entry['actor_id'] ?? null) !== (int)$row->actor_id
            || ($approval && ((int)$row->actor_id !== $actor || $approval->digest !== $entry['checked']
                || $approval->enabled !== ($entry['data']['enabled'] ?? null)))) { ChangeReason::ReferenceConflict->stop(); }
        return ['event_id'=>(int)$row->id, 'enabled'=>$entry['data']['enabled']];
    }

    /** Use the full writer view for both decisions. No invoice can be omitted because it belongs to an older cycle. */
    private static function effect(array $l, bool $enabled, array $target, bool $submitting = false): array
    {
        $d = $l['domain'];
        if (!OwnerAutoRenew::available($l)) { ChangeReason::RenewalUnavailable->stop(); }
        if ($enabled !== RenewalStop::ownerOff($l)) {
            ($submitting ? ChangeReason::BillingChanged : ChangeReason::AlreadySet)->stop();
        }
        $service = $l['service'];
        $agreement = $service->billing_agreement_id ? BillingAgreement::whereKey($service->billing_agreement_id)
            ->where('user_id', $d->user_id)->lockForUpdate()->first() : null;
        if ($agreement) { $agreement->setRelation('gateway', Gateway::whereKey($agreement->gateway_id)->lockForUpdate()->first()); }
        $service->setRelation('billingAgreement', $agreement);
        $invoices = $proof = [];
        foreach ($l['operations'] as $op) {
            if ($enabled && RenewalReplacements::undecided($op, $d)) { ($submitting ? ChangeReason::BillingChanged : ChangeReason::InvoiceReview)->stop(); }
            if ($op->action !== 'renew' || in_array($op->state, RequestStatus::FINISHED, true)) { continue; }
            if ($op->funding_basis !== 'paid_invoice' || count($invoices) >= 100) { ChangeReason::InvoiceReview->stop(); }
            try { $invoice = DomainBilling::existingInvoice($op, $l, allowCancelled: true); }
            catch (\DomainException) { ChangeReason::InvoiceReview->stop(); }
            $id = (int)$invoice->id;
            $effect = 'unchanged';
            if (!$enabled && RenewalCycles::canRetireUnpaid($op, $l)) {
                PaymentClearance::requireClear($l, [$id]);
                $effect = $invoice->status === 'cancelled' ? 'close_request' : 'cancel';
            } elseif (!$enabled && $invoice->status === 'pending') {
                if (RenewalCycles::offEffect($op, $l) !== 'keep') { ChangeReason::InvoiceReview->stop(); }
                $effect = 'keep_processing';
            }
            $payments = $l['transactions']->where('invoice_id', $id);
            $invoice->setRelation('items', $l['items']->where('invoice_id', $id))->setRelation('transactions', $payments);
            $processing = $payments->where('status', InvoiceTransactionStatus::Processing)->values()
                ->map(static fn($p) => ['id'=>(int)$p->id, 'amount_minor'=>PricingRule::minor($p->amount)])->all();
            $due = PricingRule::minor($invoice->remaining);
            $autoPay = null;
            if ($invoice->status === 'pending' && isset($op->policy['renewal_auto_pay'])) {
                // Turning On could restore a dormant charge. Require a known schedule and amount before changing it.
                if ($enabled || $effect !== 'cancel') { ChangeReason::InvoiceReview->stop(); }
                $autoPay = StripeGateway::scheduledCharge($invoice) ?? ChangeReason::InvoiceReview->stop();
                $autoPay['amount_minor'] = $due;
            }
            $invoices[] = ['invoice_id'=>$id, 'number'=>$invoice->number, 'status'=>$invoice->status, 'due'=>$invoice->due_at->format('Y-m-d'),
                'years'=>(int)$op->term, 'expiry'=>$op->base_expires_at->format('Y-m-d'), 'currency'=>$invoice->currency_code,
                'total_minor'=>PricingRule::minor($invoice->total), 'due_minor'=>$due,
                'effect'=>$effect, 'processing'=>$processing, 'stop_auto_pay'=>$autoPay];
            $proof[] = [$op->id, $op->invoice_item_id, $op->operation_key, $op->state, $op->policy['renewal_auto_pay'] ?? null,
                $payments->map->getRawOriginal()->values()->all(), $invoice->adjustmentNotes->map->getRawOriginal()->values()->all()];
        }
        $calendar = BillingCalendar::dates($d->provider_expires_at, ...BillingCalendar::timing());
        try { $next = $enabled ? app(DomainBilling::class)->afterEnabling($l, $calendar) : null; }
        catch (\DomainException) { ($submitting ? ChangeReason::BillingChanged : ChangeReason::RenewalUnavailable)->stop(); }
        $change = ['domain'=>$d->domain, 'before'=>!$enabled, 'after'=>$enabled, 'charge_now'=>false, 'invoices'=>$invoices,
            'calendar'=>$calendar, 'bill_on_next_scan'=>isset($next['invoice']), 'next_invoice'=>$next['invoice'] ?? null,
            'renew_now_by'=>$next['renew_now_by'] ?? null, 'renew_now_available'=>$next['renew_now_available'] ?? null,
            'future_billing'=>!$enabled ? 'off' : ($d->price_mode === 'complimentary' ? 'complimentary' : 'price_at_issue'),
            'auto_pay_method'=>RenewalAutoPay::ready($service)];
        $last = Audit::rows('domain', (int)$d->id, ['owner_auto_renew','cold:owner_auto_renew'], 1, lock: true)->first();
        $proof[] = [$last?->id, $d->confirmed_revision, $d->price_mode, $d->renewal_policy['automatic_spend_paused'] ?? false,
            $service->billing_agreement_id, $agreement?->getRawOriginal()];
        return [$change, hash('sha256', json_encode([$target, $change, $proof], JSON_THROW_ON_ERROR))];
    }
}
