<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationEvent, Operations};
use Paymenter\Extensions\Servers\Domains\Money\Allocations\InvoiceBalance;
use Paymenter\Extensions\Servers\Domains\Money\Native\{InvoiceProjection, InvoiceScope};
use App\Enums\InvoiceTransactionStatus;
use App\Models\{Invoice, InvoiceTransaction};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Money\Returns\DisputeRecoveries;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Operations\{OperationFailure, OperationRefused};

/** Signed invoice amounts, derived from retained evidence. Locked loads recover newly observed lost credit; display reads use project().
 * settled is invoice-wide: a kept peer can retain money after an operation's return finishes.
 * Operation returns keep their own completion checks; returnBlocked only vetoes completion on unsafe invoice evidence. */
final class InvoiceMoney
{
    public const OWNER_CHANGED = 'Invoice owner changed. Review the original invoice before retrying.';
    public const MOVING = [InvoiceTransactionStatus::Succeeded, InvoiceTransactionStatus::Processing];
    public const CLOSED_LINE_ENTITLEMENT = 'closed_line_entitlement_minor';

    public static function net(InvoiceTransaction $row): int
    {
        $amount=PricingRule::minor($row->amount);$refund=PricingRule::minor($row->refunded_amount??'0.00');
        if ($refund<0 || $refund>max(0,$amount)) { throw new OperationRefused(OperationFailure::PaymentReview,'Invalid refund amount. Check the original payment before retrying.'); }
        return $amount-$refund;
    }

    public static function creditKey(int $op,string $increment,int $credit,array $split): string
    { return InvoiceBalance::creditKey($op, $increment, $credit, $split); }

    public static function creditParts(string $key): ?array
    { return InvoiceBalance::creditParts($key); }

    /** Live refusal owns one note, never the native cancellation note. The payment return is a separate decision. */
    public static function waive(Operation $op, array $l): void
    {
        InvoiceScope::cover($l,(int)$op->invoice_id);
        $invoice = $l['invoices']->firstWhere('id',$op->invoice_id);
        $invoice->setRelation('items',$l['items']->where('invoice_id',$invoice->id));
        if(!$invoice->relationLoaded('adjustmentNotes')||$invoice->wasChanged('status')&&$invoice->status===Invoice::STATUS_CANCELLED){$invoice->setRelation('adjustmentNotes',$invoice->adjustmentNotes()->orderBy('id')->lockForUpdate()->get());}
        if ($invoice->status === Invoice::STATUS_CANCELLED) { self::requireDebt(InvoiceBalance::debt(PricingRule::minor($invoice->total),true)); return; }
        if (DB::transactionLevel() < 1 || ($l['advisory']??true) || $op->state !== 'rejected' || !$l['operations']->contains(fn($row)=>$row===$op)) {
            throw new OperationRefused(OperationFailure::PaymentReview,'Request closure isn’t confirmed. Check the request before crediting this invoice line.');
        }
        if (self::waiverNote($op,$invoice)!==null || array_key_exists(self::CLOSED_LINE_ENTITLEMENT, $op->policy ?? [])) { return; }
        $peers = Operation::where('invoice_id',$invoice->id)->orderBy('id')->lockForUpdate()->get();
        $cashNotes = InvoiceProjection::lockedCashNotes($invoice, $l['transactions']->where('invoice_id', $invoice->id));
        $lines = InvoiceProjection::lineAmounts($invoice, $peers, $cashNotes);
        if (isset($lines['closedLineShares'][$op->invoice_item_id])) {
            throw new OperationRefused(OperationFailure::PaymentReview,'The domain line already has a credit note. Review the earlier request before returning payment.');
        }
        $total = PricingRule::minor($invoice->total);
        $share = $lines['lineShares'][$op->invoice_item_id] ?? 0;
        if ($share <= 0 || $total < 0) {
            throw new OperationRefused(OperationFailure::PaymentReview,'This invoice line can’t be credited. Check the invoice and credit notes.');
        }
        $minor = min($share, $total);
        $changes = [];
        if ($minor > 0) {
            $note = new \App\Models\AdjustmentNote(['invoice_id'=>$invoice->id,'type'=>'credit','amount'=>PricingRule::decimal(-$minor),
                'description'=>'Waived domain line #'.$op->invoice_item_id,'status'=>\App\Enums\AdjustmentNoteStatus::Active]);
            if (!$note->save()) { throw new OperationRefused(OperationFailure::PaymentReview,'Credit note was not recorded. Review the invoice and retry the closure.'); }
            $invoice->adjustmentNotes->push($note);
            $changes['waiver_note_id'] = (int)$note->id;
        }
        if ($minor < $share) {
            $changes['policy'] = [...($op->policy ?? []), self::CLOSED_LINE_ENTITLEMENT => $share];
        }
        if (!Operations::apply($op, OperationEvent::Note, $changes)) {
            throw new OperationRefused(OperationFailure::PaymentReview,'Request closure isn’t confirmed. Check the request before crediting this invoice line.');
        }
    }

    /** Allocate the line basis over open positive lines, largest remainders first and then lower line ID. */
    public static function lineShares(Invoice $invoice,int $basis,array $closed): array
    {
        $prices=$invoice->items->whereNotIn('id',$closed)->sortBy('id')->mapWithKeys(fn($row)=>[$row->id=>PricingRule::minor($row->price)*(int)$row->quantity])->filter(fn($minor)=>$minor>0)->all();
        $issued=array_sum($prices);$shares=$remainders=[];
        if($basis<0||(!$issued&&$basis!==0)){throw new OperationRefused(OperationFailure::PaymentReview,'The invoice total doesn’t match its lines. Check the invoice and credit notes.');}
        foreach($prices as $id=>$price){
            $weighted=bcmul((string)$basis,(string)$price,0);
            $shares[$id]=(int)bcdiv($weighted,(string)$issued,0);
            $remainders[$id]=(int)bcmod($weighted,(string)$issued,0);
        }
        arsort($remainders,SORT_NUMERIC);
        foreach(array_slice(array_keys($remainders),0,$basis-array_sum($shares)) as $id){$shares[$id]++;}
        return $shares;
    }

    public static function waiverNote(Operation $op,Invoice $invoice): ?int
    { return InvoiceProjection::waiverNote($op, $invoice); }

    /** Native evidence for retaining an unsent closure even if its receipt owner cannot be read. Not payout authority. */
    public static function nativeEvidence(Invoice $invoice,iterable $rows): array
    {
        $N=0;foreach($rows as $row){if($row->status===InvoiceTransactionStatus::Succeeded){$N+=self::net($row);}}
        return InvoiceBalance::debt(PricingRule::minor($invoice->total),$invoice->status===Invoice::STATUS_CANCELLED)+['N'=>$N];
    }
    public static function requireDebt(array $record): void
    {
        if($record['invalidDebt']){throw new OperationRefused(OperationFailure::PaymentReview,'Invalid invoice debt. Review its lines and notes; correct a verified whole cancellation to zero before retrying.');}
    }
    public static function requireCoverage(array $record): void
    {
        self::requireDebt($record);
        if($record['T']<=0||self::held($record)<$record['T']){
            throw new OperationRefused(OperationFailure::PaymentReview,'Kept invoice debt is not fully funded or money is on hold. Review the payments, pending returns and holds before retrying.');
        }
    }

    public static function status(?int $id, ?int $owner = null): ?string
    { return Invoice::whereKey($id)->when($owner !== null, fn ($q) => $q->where('user_id',$owner))->value('status'); }

    public static function postings(?int $id): \Illuminate\Database\Eloquent\Builder
    { return InvoiceTransaction::where('invoice_id',$id); }

    public static function succeeded(?int $id): bool
    { return self::postings($id)->where('status',InvoiceTransactionStatus::Succeeded)->exists(); }

    public static function moving(?int $id): bool
    { return self::postings($id)->whereIn('status',self::MOVING)->exists(); }

    public static function movingInvoices(\Illuminate\Support\Collection $rows): array
    { return $rows->whereInStrict('status',self::MOVING)->pluck('invoice_id')->map(fn ($id) => (int)$id)->unique()->values()->all(); }

    public static function latestAttempts(\Illuminate\Support\Collection $rows): array
    { return $rows->sortBy('id')->keyBy('invoice_id')->pluck('status','invoice_id')->all(); }

    /** HoldingLocks must already own the user, credit, invoice and native transaction rows. */
    public static function load(array $l, int $invoiceId, ?\Illuminate\Support\Collection &$peers=null): array
    {
        if (DB::transactionLevel() < 1 || ($l['advisory'] ?? true)) { throw new \LogicException('Money reads require holding locks.'); }
        InvoiceScope::cover($l, $invoiceId);
        $invoice = $l['invoices']->firstWhere('id', $invoiceId);
        if (!$invoice || (int)$invoice->user_id !== (int)$l['user']->id) { throw new OperationRefused(OperationFailure::PaymentReview,self::OWNER_CHANGED); }
        $peers = Operation::where('invoice_id', $invoiceId)->orderBy('id')->lockForUpdate()->get();
        $record = self::lockedRecord($l, $invoiceId, $peers);
        foreach ($record['ledger'] as $entry) {
            $id = DisputeRecoveries::dispute($entry);
            if ($id === null) { continue; }
            foreach ($record['receipts'] as $pid => $r) {
                if ($r['receipt'] !== $entry['payment_intent_id'] || $r['gateway_id'] !== $entry['gateway_id']) { continue; }
                // Recover unused returned credit even before discovery; later returns can raise what is owed.
                [$owed, $recorded] = DisputeRecoveries::obligation($record, $id, (int)$pid, $r, (int)$entry['amount_minor']);
                if ($owed > $recorded || !DB::table('domains_obligation_alerts')->where('alert_key',DisputeRecoveries::key('dispute_recovery',$id))->lockForUpdate()->first(['id'])) {
                    DisputeRecoveries::locked($l,$invoiceId,$entry,app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now(),$record);
                    $record=self::lockedRecord($l,$invoiceId,$peers);
                }
            }
        }
        return $record;
    }
    public static function ownerHeld(int $userId): bool
    { return InvoiceProjection::ownerHeld($userId); }

    public static function lockedRecord(array $l,int $invoiceId,iterable $peers,?bool $ownerHold=null): array
    { return InvoiceProjection::lockedRecord($l, $invoiceId, $peers, $ownerHold); }

    public static function project(int|Invoice $invoiceId,?iterable $rows=null,?iterable $peers=null,?bool $ownerHold=null,bool $locked=false): array
    { return InvoiceProjection::project($invoiceId, $rows, $peers, $ownerHold, $locked); }

    public static function peers(array $invoiceIds): \Illuminate\Support\Collection
    { return InvoiceProjection::peers($invoiceIds); }

    public static function projectBatch(iterable $invoices,iterable $rows,iterable $peers): array
    { return InvoiceProjection::projectBatch($invoices, $rows, $peers); }

    /** project() for the invoices one page or job pass asks about, read together at the first question. An unreadable invoice throws, as there.
     * $money: what the page's other readers have read. */
    public static function reader(\Illuminate\Support\Collection $ids, array &$money=[]): \Closure
    {
        $ids=$ids->filter()->unique()->values();
        return static function(int $id) use($ids,&$money): array {
            if(!array_key_exists($id,$money)&&($new=$ids->diff(array_keys($money))->values())->isNotEmpty()){
                $money+=self::projectBatch(Invoice::whereIntegerInRaw('id',$new)->get(),
                    InvoiceTransaction::with('gateway')->whereIntegerInRaw('invoice_id',$new)->orderBy('id')->get(),self::peers($new->all()))+array_fill_keys($new->all(),null);
            }
            return $money[$id]??throw new \DomainException('Invoice money is unavailable. Check the invoice payments.');
        };
    }

    public static function ledgerAllocation(array $money, array $receipt, mixed $key): ?array
    { return InvoiceBalance::ledgerAllocation($money, $receipt, $key); }

    public static function record(iterable $rows, iterable $peers, array $ledger, bool $ownerHold = false,int $T=0,bool $cancelled=false,array $facts=[],bool $gatewayHold=false,array $decisions=[],array $externalRecovery=[]): array
    { return InvoiceBalance::record($rows, $peers, $ledger, $ownerHold, $T, $cancelled, $facts, $gatewayHold, $decisions, $externalRecovery); }

    public static function held(array $record): int { return $record['held']; }
    public static function heldFor(array $record, int $receiptId): array
    { return InvoiceBalance::heldFor($record, $receiptId); }

    public static function staffCardLimit(array $record,int $paymentId): int
    { return InvoiceBalance::staffCardLimit($record, $paymentId); }

    public static function settled(array $record): bool { return $record['settled']; }
    public static function settledWithoutHold(array $record): bool { return self::settled($record) && !$record['ownerHold'] && !$record['invalidDebt']; }
    public static function returnBlocked(array $record): bool
    { return $record['overdrawn'] || $record['hold']; }
}
