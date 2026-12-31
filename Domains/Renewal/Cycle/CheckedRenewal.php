<?php
// MIT. See LICENSE.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Cycle;

use App\Classes\Price;
use App\Models\{Invoice, TaxRate};
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Catalogue\{Pricing\PricingRule, TermSupport};
use Paymenter\Extensions\Servers\Domains\Contracts\ChangeReason;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ChangeAccess, ChangeReference};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Renewal\{BillingCalendar, PaymentClearance};

/** Approve an invoice only. No authority to collect, repair prior orders or contact a registrar. */
final readonly class CheckedRenewal
{
    private const EVENT = 'checked_renewal';

    private function __construct(public int $years, private array $target, private bool $reused, private array $price, private string $digest) {}
    public function __debugInfo(): array { return []; }

    public static function term(array $input): int
    {
        $years = $input['years'] ?? null;
        if (count($input) !== 1 || !is_int($years) || !TermSupport::valid($years)) { ChangeReason::InvalidTerm->stop(); }
        return $years;
    }

    public static function open(#[\SensitiveParameter] string $token): self
    {
        try { $data = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR); }
        catch (DecryptException|\JsonException) { ChangeReason::InvalidPreview->stop(); }
        if (($data['checked_renewal_version'] ?? null) !== 1 || !is_int($data['years'] ?? null)
            || !is_array($data['target'] ?? null) || !is_bool($data['reused'] ?? null) || !is_array($data['price'] ?? null)
            || !is_string($data['digest'] ?? null)) { ChangeReason::InvalidPreview->stop(); }
        return new self($data['years'], $data['target'], $data['reused'], $data['price'], $data['digest']);
    }

    public function replay(array $l, int $actor, ChangeReference $ref): ?array
    {
        if ($this->target !== ChangeAccess::target($l['domain'], $actor)) { ChangeReason::TargetChanged->stop(); }
        return self::receipt($ref, (int)$l['domain']->id, $actor, $this->digest);
    }

    /** A cycle can have several references. Only the event identifies the exact invoice this caller got. */
    public static function receipt(ChangeReference $ref, int $domain, ?int $actor = null, ?string $digest = null, ?array $events = null): ?array
    {
        $event = $ref->event(self::EVENT, $domain, $actor, $digest, $events);
        if (!$event) { return null; }
        $data = $event['data'];
        if (!is_int($data['invoice_id'] ?? null) || !is_int($data['operation_id'] ?? null)
            || !is_bool($data['reused'] ?? null)) { ChangeReason::OutcomeUnavailable->stop(); }
        return ['event_id'=>$event['event_id'], 'invoice_id'=>$data['invoice_id'], 'operation_id'=>$data['operation_id'], 'reused'=>$data['reused']];
    }

    public function record(array $l, int $actor, ChangeReference $ref, Invoice $invoice, Operation $op, \DateTimeImmutable $now): array
    {
        if (!$op->exists || !$invoice->exists || (int)$op->invoice_id !== (int)$invoice->id || !$op->names($l['domain'])
            || (int)$invoice->user_id !== (int)$l['user']->id) { ChangeReason::InvoiceReview->stop(); }
        if (!$this->reused) {
            // A native listener may veto or alter the new invoice. Check its actual line, date and authority before commit.
            DomainBilling::existingInvoice($op, [...$l, 'invoices'=>collect([$invoice]), 'items'=>$invoice->items], $this->years);
            if (self::invoiceTax($l, $invoice) !== $this->price['tax']) { ChangeReason::PriceChanged->stop(); }
            if ($invoice->status !== 'pending' || $invoice->transactions()->exists()
                || PricingRule::minor($invoice->remaining) !== $this->price['total_minor'] || isset($op->policy['renewal_auto_pay'])) {
                ChangeReason::BillingChanged->stop();
            }
        }
        $data = ['invoice_id'=>(int)$invoice->id, 'operation_id'=>(int)$op->id, 'reused'=>$this->reused];
        $id = Audit::append((int)$l['domain']->id, self::EVENT, ['actor_id'=>$actor, 'checked'=>$this->digest, 'reference'=>$ref->hex,
            'data'=>$data, 'at'=>$now], $ref->eventKey, 'domain', (int)$l['user']->id);
        return ['event_id'=>$id] + $data;
    }

    /** The native decision has selected the current invoice or the precise offer to issue, without projecting it. */
    public static function review(array $l, int $actor, int $years, array $plan, \DateTimeImmutable $now, ?self $approved): ?array
    {
        $d = $l['domain'];
        $target = ChangeAccess::target($d, $actor);
        $reused = isset($plan['invoice']);
        if ($approved && $approved->reused !== $reused) { ChangeReason::BillingChanged->stop(); }
        $previous = $proof = [];
        foreach (RenewalCycles::current($d, $l['operations']) as $op) {
            if ($op === ($plan['existing'] ?? null)) { continue; }
            if (count($previous) >= 100 || $op->safe_code !== 'renewal_cancelled_unpaid' || $op->state !== 'rejected') {
                ChangeReason::InvoiceReview->stop();
            }
            $prior = DomainBilling::existingInvoice($op, $l, allowCancelled: true);
            if ($prior->status !== 'cancelled' || RenewalCycles::moneyMoved($l, (int)$prior->id)) { ChangeReason::InvoiceReview->stop(); }
            $previous[] = ['invoice_id'=>(int)$prior->id, 'number'=>$prior->number, 'status'=>$prior->status,
                'years'=>(int)$op->term, 'currency'=>$prior->currency_code, 'total_minor'=>PricingRule::minor($prior->total)];
            $proof[] = [$op->id, $op->operation_key, $op->invoice_item_id];
        }
        if ($reused) {
            [$line, $facts] = self::existing($l, $plan['invoice'], $plan['existing']);
            $tax = self::invoiceTax($l, $plan['invoice']);
            $proof[] = $facts;
        } else {
            $proof[] = [RenewalCycles::nextCleared($l), $plan];
            $total = PricingRule::minor($plan['amount']);
            // Paymenter extracts tax once from the invoice line, even for an exclusive annual catalogue.
            $price = new Price(['price'=>$plan['amount'], 'currency'=>$l['service']->currency, 'tax'=>$l['tax']]);
            $tax = ['minor'=>PricingRule::minor($price->tax), 'basis'=>self::basis($l['tax'])];
            $line = ['invoice_id'=>null, 'number'=>null, 'status'=>'pending', 'years'=>$years,
                'expected_expiry'=>TermSupport::extend($d->provider_expires_at, $years)->format('Y-m-d'),
                'due'=>$plan['calendar']['due'], 'order_by'=>BillingCalendar::lastDay($d, $now->getTimezone()),
                'total_minor'=>$total, 'due_minor'=>$total,
                'annual_service_minor'=>PricingRule::minor($plan['annual']['annual_gross']), 'payment_state'=>null, 'processing'=>[], 'auto_pay'=>null];
        }
        $issue = $reused ? $plan['existing']->policy['calendar']['issue'] : $plan['calendar']['issue'];
        $close = match (true) {
            !$reused => RenewalCycles::unpaidCloseAt($issue, $now),
            RenewalCycles::canRetireUnpaid($plan['existing'], $l) => RenewalCycles::earlyCloseAt($plan['existing'], $now),
            default => null,
        };
        if ($close && $close <= $now) { ChangeReason::InvoiceReview->stop(); }
        $change = ['domain'=>$d->domain, 'requested_years'=>$years, 'reused'=>$reused, 'currency'=>'USD',
            'expiry'=>$d->provider_expires_at->format('Y-m-d'), 'charge_now'=>false, 'credit_applied_minor'=>0,
            'regular_issue'=>$issue, 'early_close_at'=>$close?->getTimestamp(), 'tax_minor'=>$tax['minor'],
            'earlier_invoices'=>$previous] + $line;
        $price = ['tax'=>$tax, 'total_minor'=>$line['total_minor'], 'annual_service_minor'=>$line['annual_service_minor']];
        // Creation starts the week. Only an existing invoice has a fixed closing instant to approve.
        $effect = $change;
        if (!$reused && $close) { $effect['early_close_at'] = ['days_from_order'=>RenewalCycles::EARLY_DAYS]; }
        $digest = hash('sha256', json_encode([$target,$d->confirmed_revision,$effect,$tax,$proof], JSON_THROW_ON_ERROR));
        if ($approved) {
            if ($approved->price !== $price) { ChangeReason::PriceChanged->stop(); }
            if (!hash_equals($approved->digest, $digest)) { ChangeReason::BillingChanged->stop(); }
            return null;
        }
        $token = Crypt::encryptString(json_encode(['checked_renewal_version'=>1] + compact('target','years','reused','price','digest'), JSON_THROW_ON_ERROR));
        return compact('change', 'token');
    }

    private static function basis(TaxRate|int $rate): ?array
    {
        return $rate ? [$rate->name, PricingRule::units((string)$rate->rate, 2), $rate->country] : null;
    }

    private static function invoiceTax(array $l, Invoice $invoice): array
    {
        $invoice->setRelation('user', $l['user'])->setRelation('snapshot', $invoice->snapshot()->lockForUpdate()->first());
        $basis = self::basis($invoice->tax);
        // Without a snapshot the native helper can return a rate cached before we locked the user.
        if (!(config('settings.invoice_snapshot', true) && $invoice->snapshot?->tax_name) && $basis !== self::basis($l['tax'])) {
            ChangeReason::PriceChanged->stop();
        }
        return ['minor'=>PricingRule::minor($invoice->formattedItemsTotal->tax), 'basis'=>$basis];
    }

    private static function existing(array $l, Invoice $invoice, Operation $op): array
    {
        if ($op->funding_basis !== 'paid_invoice' || !in_array($invoice->status, ['pending','paid'], true)
            || !in_array($op->state, ['waiting','queued','held'], true) || !RenewalCycles::registrarVirgin($op)) { ChangeReason::InvoiceReview->stop(); }
        // A gateway may have claimed a payment before the first invoice transaction appears.
        PaymentClearance::requireClear($l, [(int)$invoice->id]);
        $agreement = isset($op->policy['renewal_auto_pay']) ? CheckedInvoice::method($l['service']) : null;
        [$line, $proof] = CheckedInvoice::read($l, $invoice, $op);
        $line += ['expected_expiry'=>$op->expected_expires_at->format('Y-m-d'), 'order_by'=>null,
            'annual_service_minor'=>null];
        return [$line, [$proof, $agreement?->getRawOriginal()]];
    }
}
