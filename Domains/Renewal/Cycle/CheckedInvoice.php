<?php
// MIT. See LICENSE.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Cycle;

use App\Enums\InvoiceTransactionStatus;
use App\Models\{BillingAgreement, Gateway, Invoice, Service};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Contracts\ChangeReason;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Money\StripeGateway;
use Paymenter\Extensions\Servers\Domains\Renewal\PaymentClearance;

/** Both approvals show the same locked invoice. Only Off can remove a scheduled payment. */
final class CheckedInvoice
{
    public static function method(Service $service): ?BillingAgreement
    {
        $agreement = $service->billing_agreement_id ? BillingAgreement::whereKey($service->billing_agreement_id)
            ->where('user_id', $service->user_id)->lockForUpdate()->first() : null;
        if ($agreement) { $agreement->setRelation('gateway', Gateway::whereKey($agreement->gateway_id)->lockForUpdate()->first()); }
        $service->setRelation('billingAgreement', $agreement);
        return $agreement;
    }

    /** The display line and private evidence of its payments. A null effect means reuse with no change. */
    public static function read(array $l, Invoice $invoice, Operation $op, ?string $effect = null): array
    {
        $id = (int)$invoice->id;
        $payments = $l['transactions']->where('invoice_id', $id);
        $invoice->setRelation('items', $l['items']->where('invoice_id', $id))->setRelation('transactions', $payments);
        $processing = $payments->where('status', InvoiceTransactionStatus::Processing)->values()
            ->map(static fn($p) => ['id'=>(int)$p->id, 'amount_minor'=>PricingRule::minor($p->amount)])->all();
        $due = PricingRule::minor($invoice->remaining);
        $paymentState = $invoice->status === 'pending' && $due > 0
            ? ($processing ? 'processing' : PaymentClearance::awaitedPayment($invoice))
            : null;
        $autoPay = null;
        if ($invoice->status === 'pending' && isset($op->policy['renewal_auto_pay'])) {
            // Turning On could revive a dormant charge. Require an exact schedule and amount.
            if ($effect !== null && $effect !== 'cancel') { ChangeReason::InvoiceReview->stop(); }
            $autoPay = StripeGateway::scheduledCharge($invoice) ?? ChangeReason::InvoiceReview->stop();
            $autoPay['amount_minor'] = $due;
        }
        $line = ['invoice_id'=>$id, 'number'=>$invoice->number, 'status'=>$invoice->status, 'due'=>$invoice->due_at->format('Y-m-d'),
            'years'=>(int)$op->term, 'expiry'=>$op->base_expires_at->format('Y-m-d'), 'currency'=>$invoice->currency_code,
            'total_minor'=>PricingRule::minor($invoice->total), 'due_minor'=>$due, 'payment_state'=>$paymentState];
        $line += $effect === null ? ['processing'=>$processing, 'auto_pay'=>$autoPay]
            : ['effect'=>$effect, 'processing'=>$processing, 'stop_auto_pay'=>$autoPay];
        return [$line, [$op->id, $op->invoice_item_id, $op->operation_key, $op->state, $op->policy['renewal_auto_pay'] ?? null,
            $payments->map->getRawOriginal()->values()->all(), $invoice->adjustmentNotes->map->getRawOriginal()->values()->all()]];
    }
}
