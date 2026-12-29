<?php
// MIT. See LICENSE.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Cycle;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Contracts\ChangeReason;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ChangeAccess, ChangeReference};
use Paymenter\Extensions\Servers\Domains\Models\Domain;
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
    public function check(array $l, int $actor, ChangeReference $ref): array
    {
        self::authorize($l, $actor, $this->enabled);
        if ($this->target !== ChangeAccess::target($l['domain'], $actor)) { ChangeReason::TargetChanged->stop(); }
        if ($receipt = self::receipt($ref, (int)$l['domain']->id, $this, $actor)) { return $receipt; }
        [$change, $digest] = self::effect($l, $this->enabled, $this->target, submitting: true);
        if (!hash_equals($this->digest, $digest)) { ChangeReason::BillingChanged->stop(); }
        $choice = ['enabled'=>$this->enabled];
        if ($change['renew_now_by'] !== null) { $choice['renewal_step'] = $change['renew_now_available'] ? 'renew_now' : 'support'; }
        return $choice;
    }

    public function digest(): string { return $this->digest; }

    /** The same audit row commits with the switch. It remains the answer after later switches and cycles. */
    public static function receipt(ChangeReference $ref, int $domain, ?self $approval = null, ?int $actor = null, ?array $events = null): ?array
    {
        $event = $ref->event('owner_auto_renew', $domain, $actor, $approval?->digest, $events);
        if (!$event) { return null; }
        $enabled = $event['data']['enabled'] ?? null;
        if (!is_bool($enabled) || ($approval && $approval->enabled !== $enabled)) { ChangeReason::ReferenceConflict->stop(); }
        $receipt = ['event_id'=>$event['event_id'], 'enabled'=>$enabled];
        $step = $event['data']['renewal_step'] ?? null;
        if ($enabled && in_array($step, ['renew_now','support'], true)) { $receipt['renewal_step'] = $step; }
        return $receipt;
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
        $agreement = CheckedInvoice::method($service);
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
            [$line, $facts] = CheckedInvoice::read($l, $invoice, $op, $effect);
            $invoices[] = $line;
            $proof[] = $facts;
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
