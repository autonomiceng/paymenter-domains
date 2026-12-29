<?php
// Enom444f31c renewed-cycle review, stricter retained credit; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Execution;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationClaims, Operations};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney;
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationEvent;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Money\Returns\{ReceiptReturns, RefundPayment, RefundProof, ReturnOutcome};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
/** Explicit replacement authority for an exactly refunded unsent renewal. No new invoice or send here. */
final class RenewalReplacements
{
    private const KEY = 'renewal_replacement';
    /** The approval as its button, confirmation, history and toast say it. It issues no invoice. */
    public const ALLOW = 'Allow another renewal', CONFIRM = 'This applies only to the current expiry date. No invoice is issued now.', ALLOWED = 'Another renewal allowed';
    /** Who acts next, by why Auto-renew is off (RenewalStop::offReason). Nobody while it is on: billing issues the invoice. */
    public static function next(?string $off): ?string
    {
        return match ($off) { null => null, 'owner' => 'Auto-renew is off. The customer must request a renewal.',
            default => 'Turn on Auto-renew to unblock renewals.' };
    }
    public static function recorded(?array $policy): bool
    { return array_key_exists(self::KEY, $policy ?? []); }
    public static function decision(?array $policy): ?array
    { return is_array($value = $policy[self::KEY] ?? null) ? $value : null; }
    public static function withDecision(?array $policy, array $decision): array
    { return [...($policy ?? []), self::KEY=>$decision]; }
    /** Compare the stored evidence itself, even when it cannot authorize a replacement. */
    public static function retained(array $before, array $after): bool
    { return !self::recorded($before) || ($after[self::KEY] ?? null) === $before[self::KEY]; }

    /** Settle replacement authority even when new scheduled invoices are disabled. */
    public static function recoverDomain(Domain $seed,Clock $clock): void
    {
        OperationClaims::outside();
        if(!$seed->operations()->where('action','renew')->where('state','rejected')->where('safe_code','refund_approved')->exists()){return;}
        FreshTransaction::run(function()use($seed,$clock):void{
            $l=HoldingLocks::take($seed);
            foreach($l['operations'] as $op){self::recover($op,$l,$clock);}
        });
    }
    public static function authorize(Operation $op,array $l,StaffOperationReview $review,Clock $clock): void
    { if(!self::decide($op,$l,$review->actorId,$clock)) { throw new \DomainException('Exact unsent refund for the current cycle required.'); } }
    public static function recover(Operation $op,array $l,Clock $clock): void
    { if($op->base_expires_at>$clock->now()){self::decide($op,$l,null,$clock);} }
    /** Staff confirm a restore, which ends this expiry. That also decides its refunded renewals, so they never hold up the next year. */
    public static function restored(array $l,int $actorId,Clock $clock): void
    { foreach($l['operations'] as $op){self::decide($op,$l,$actorId,$clock);} }
    /** Recovery must decide this return before an approval can rely on the invoice still owning the cycle. */
    public static function undecided(Operation $op, Domain $d): bool
    {
        return $op->action === 'renew' && $op->state === 'rejected' && $op->safe_code === 'refund_approved'
            && $op->base_expires_at?->format('Y-m-d') === $d->provider_expires_at?->format('Y-m-d')
            && !self::recorded($op->policy);
    }
    private static function decide(Operation $op,array $l,?int $actorId,Clock $clock): bool
    {
        if (!self::undecided($op, $l['domain']) || !self::settled($op,$l)) { return false; }
        Operations::apply($op, OperationEvent::Note, ['policy'=>self::withDecision($op->policy, ['actor_id'=>$actorId,'operation_key'=>$op->operation_key,
            'generation'=>$op->authority_generation,'expiry'=>$op->base_expires_at->format('Y-m-d'),'at'=>$clock->now()->format(DATE_ATOM)])]);
        return true;
    }
    public static function reviewed(Operation $op,Domain $d): bool
    {
        if ($op->action !== 'renew' || $op->state !== 'rejected' || $op->safe_code !== 'refund_approved') { return false; }
        // An unreadable policy or refund proof is never a reviewed replacement. requireSettled proves the exact return from native rows.
        try { $p=self::decision($op->policy); RefundProof::requireReturnable($op,$d); }
        catch(\PDOException $e){throw $e;}catch(\Exception){return false;}
        return $p!==null
            &&array_keys($p)===['actor_id','operation_key','generation','expiry','at']&&($p['actor_id']===null||is_int($p['actor_id'])&&$p['actor_id']>0)
            &&$p['operation_key']===$op->operation_key&&$p['generation']===$d->authority_generation
            &&$p['expiry']===$op->base_expires_at?->format('Y-m-d')&&$op->returnDecided();
    }
    public static function requireSettled(Operation $op,array $l): void
    {
        if(!self::reviewed($op,$l['domain'])||!self::settled($op,$l)){throw new \DomainException('Replacement refund financial history changed.');}
    }
    /** Read-only warning; changed old debt never blocks reconciliation of an admitted replacement. */
    public static function activity(Domain $d): array
    {
        return array_map(fn($id)=>'Request #'.$id.': Late financial or billing activity on refunded debt; review the ledger.',self::activityIds($d));
    }
    /** Requests whose refunded debt needs a read-only ledger review. @return list<int> */
    public static function activityIds(Domain $d): array
    {
        $ops=$d->operations()->where('action','renew')->get()->filter(fn($op)=>self::recorded($op->policy));
        if($ops->isEmpty()){return [];}
        $ids=$ops->pluck('invoice_id');$service=$d->service;
        $l=['advisory'=>true,'domain'=>$d,'service'=>$service,'invoices'=>\App\Models\Invoice::whereIn('id',$ids)->get(),
            'items'=>\App\Models\InvoiceItem::whereIn('invoice_id',$ids)->get(),
            'transactions'=>\App\Models\InvoiceTransaction::whereIn('invoice_id',$ids)->get(),
            'credit'=>$service?->user?->credits()->where('currency_code','USD')->first()];
        return $ops->filter(fn($op)=>!self::settled($op,$l))->map(fn($op)=>(int)$op->id)->values()->all();
    }
    private static function settled(Operation $op,array $l): bool
    {
        try { RefundProof::requireReturnable($op,$l['domain']);
            return $op->returnDecided()&&self::returnSettled($op,$l);
        }catch(\PDOException $e){throw $e;}catch(\Exception){return false;}
    }
    /** A returned receipt is no longer spendable funding. Prove only the exact replacement settlement: one return that
     * covers every receipt in full. */
    private static function returnSettled(Operation $op,array $l): bool
    {
        [$invoice,$item]=RefundPayment::requireLine($op,$l);$total=PricingRule::minor($item->price);
        if($invoice->status!=='paid'){return false;}
        $rows=$l['transactions']->where('invoice_id',$invoice->id);
        $money=($l['advisory']??false)?InvoiceMoney::project($invoice,$rows):InvoiceMoney::load($l,(int)$invoice->id);
        $invoice->setRelation('items',$l['items']->where('invoice_id',$invoice->id));
        if(InvoiceMoney::waiverNote($op,$invoice)===null){return false;}
        if(PricingRule::minor($invoice->total)!==0 || $money['N']+$money['recoveredElsewhere']!==0 || $money['F']!==0){return false;}
        $refund=ReceiptReturns::returns($op,$money);$outcome=ReturnOutcome::of($op,$money);
        if(count($refund)!==1||$outcome->problem||(($bridge=$outcome->local())>0&&!ReceiptReturns::ownsCredits($invoice,[$refund[0]['credit_id']],$l['credit']??null))){return false;}
        if(!InvoiceMoney::settled($money)||$money['deficit']!==0||array_filter($money['assessments'],fn($x)=>$x['operation_id']===(int)$op->id)
            ||array_sum(array_column($money['receipts'],'gross'))!==$total||array_sum(array_column($money['receipts'],'credit'))!==$bridge
            ||array_column($refund[0]['payments'],'amount_minor','id')!==array_map(fn($r)=>$r['gross'],$money['receipts'])){return false;}
        $refund=$refund[0];
        // The money record verifies the exact receipt, allocation amount and matched reversal. A released share is no exact return.
        $outcome=ReturnOutcome::of($op,$money);$credited=[];
        if($outcome->problem||count($outcome->active())!==count($refund['allocations']??[])){return false;}
        foreach($outcome->active() as [$a,$entry]){
            $receipt=$money['receipts'][$a['transaction_id']];
            if(!in_array($entry['state']??null,['refunded','credited'],true)||$receipt['gross']!==$a['amount_minor']||$receipt['completed']!==$a['amount_minor']
                ||$rows->whereStrict('transaction_id',$entry['return_key']??$entry['key'])->contains(fn($row)=>(bool)$row->is_credit_transaction!==($entry['state']==='credited'))){return false;}
            if($entry['state']==='credited'){$credited[]=(int)($entry['credit_id']??0);}
        }
        // A gateway fallback credit must still be the customer's own credit, like the bridge.
        return !$credited||ReceiptReturns::ownsCredits($invoice,$credited,$l['credit']??null);
    }
}
