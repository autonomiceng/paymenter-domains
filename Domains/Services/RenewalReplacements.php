<?php
// Enom444f31c renewed-cycle review, stricter retained credit; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Services;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Money\Returns\{ReceiptReturns,RefundPayment};
/** Explicit replacement authority for an exactly refunded unsent renewal. No new invoice or send here. */
final class RenewalReplacements
{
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
    public static function authorize(Operation $op,array $l,?StaffOperationReview $review,Clock $clock): void
    {
        if($op->action!=='renew'||$op->state!=='rejected'||$op->safe_code!=='refund_approved'
            ||($review===null&&$op->base_expires_at<=$clock->now())
            ||$op->base_expires_at?->format('Y-m-d')!==$l['domain']->provider_expires_at?->format('Y-m-d')
            ||array_key_exists('renewal_replacement',$op->policy??[])||!self::settled($op,$l)) { throw new \DomainException('Exact unsent refund for the current cycle required.'); }
        $op->update(['policy'=>[...($op->policy??[]),'renewal_replacement'=>['actor_id'=>$review?->actorId,'operation_key'=>$op->operation_key,
            'generation'=>$op->authority_generation,'expiry'=>$op->base_expires_at->format('Y-m-d'),
            'refund_hash'=>hash('sha256',json_encode($op->funding['refund'],JSON_THROW_ON_ERROR)),'at'=>$clock->now()->format(DATE_ATOM)]]]);
    }
    public static function recover(Operation $op,array $l,Clock $clock): void
    {
        if($op->action==='renew'&&$op->state==='rejected'&&$op->safe_code==='refund_approved'
            &&!array_key_exists('renewal_replacement',$op->policy??[])&&$op->base_expires_at>$clock->now()
            &&$op->base_expires_at?->format('Y-m-d')===$l['domain']->provider_expires_at?->format('Y-m-d')&&self::settled($op,$l)){
            self::authorize($op,$l,null,$clock);
        }
    }
    public static function reviewed(Operation $op,Domain $d): bool
    {
        if ($op->action !== 'renew' || $op->state !== 'rejected' || $op->safe_code !== 'refund_approved') { return false; }
        // An unreadable policy or refund proof is never a reviewed replacement.
        try { $p=$op->policy['renewal_replacement']??null; RefundProof::requireReturnable($op,$d); }
        catch(\PDOException $e){throw $e;}catch(\Throwable){return false;}
        return is_array($p)
            &&array_keys($p)===['actor_id','operation_key','generation','expiry','refund_hash','at']&&($p['actor_id']===null||is_int($p['actor_id'])&&$p['actor_id']>0)
            &&$p['operation_key']===$op->operation_key&&$p['generation']===$d->authority_generation
            &&$p['expiry']===$op->base_expires_at?->format('Y-m-d')&&in_array($op->funding['refund']['to']??null,['account_credit','original_payment'],true)
            &&$p['refund_hash']===hash('sha256',json_encode($op->funding['refund'],JSON_THROW_ON_ERROR));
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
        $ops=$d->operations()->where('action','renew')->get()->filter(fn($op)=>array_key_exists('renewal_replacement',$op->policy??[]));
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
        try { RefundProof::requireReturnable($op,$l['domain']);$refund=$op->funding['refund']??[];
            if(($refund['to']??null)==='original_payment'){return self::cardSettled($op,$l,$refund);}
            $current=RefundPayment::requireCurrent($op,$l);
            if(($refund['to']??null)!=='account_credit'||!$l['credit']||($refund['credit_id']??null)!==(int)$l['credit']->id
                ||$current['invoice_total_minor']!==PricingRule::minor($op->amount)||$current['succeeded_net_minor']!==$current['invoice_total_minor']
                ||count($current['payments'])!==self::moneyRows($l,(int)$op->invoice_id)->count()){return false;}
            foreach($current as $key=>$value){if(!array_key_exists($key,$refund)||$refund[$key]!==$value){return false;}}return true;
        }catch(\PDOException $e){throw $e;}catch(\Throwable){return false;}
    }
    /** A returned receipt is no longer spendable funding. Prove only the exact replacement settlement. */
    private static function cardSettled(Operation $op,array $l,array $refund): bool
    {
        [$invoice,$item]=RefundPayment::requireLine($op,$l);$total=PricingRule::minor($op->amount);
        $bridge=ReceiptReturns::bridge($refund);
        if($invoice->status!=='paid'||$bridge===null||!empty($op->funding['late_credits'])
            ||($bridge>0&&!ReceiptReturns::ownsCredits($invoice,[$refund['credit_id']??null],$l['credit']??null))){return false;}
        $rows=$l['transactions']->where('invoice_id',$invoice->id);
        $money=($l['advisory']??false)?InvoiceMoney::project($invoice,$rows):InvoiceMoney::load($l,(int)$invoice->id);
        $count=count($refund['allocations']);
        if(!InvoiceMoney::settled($money)||$money['deficit']!==0||!empty($op->funding['dispute_holds'])
            ||array_sum(array_column($money['receipts'],'gross'))!==$total||array_sum(array_column($money['receipts'],'credit'))!==$bridge
            ||self::moneyRows($l,(int)$invoice->id)->count()!==count($money['receipts'])+$count){return false;}
        $proof=['invoice_id'=>(int)$invoice->id,'invoice_item_id'=>(int)$item->id,'amount'=>$op->amount,'currency'=>'USD',
            'invoice_total_minor'=>$total,'succeeded_net_minor'=>$total,'payments'=>[]];
        foreach($money['receipts'] as $id=>$receipt){$proof['payments'][]=['id'=>(int)$id,'amount_minor'=>$receipt['gross']];}
        foreach($proof as $key=>$value){if(($refund[$key]??null)!==$value){return false;}}
        // The money record verifies the exact receipt, allocation amount and matched reversal.
        $credited=[];
        foreach($refund['allocations'] as $a){
            $entry=InvoiceMoney::ledgerAllocation($money,$a,$a['gateway_key']??$a['key']);
            $receipt=$money['receipts'][$a['transaction_id']];
            if(!in_array($entry['state']??null,['refunded','credited'],true)||$receipt['gross']!==$a['amount_minor']||$receipt['completed']!==$a['amount_minor']
                ||$rows->whereStrict('transaction_id',$entry['return_key']??$entry['key'])->contains(fn($row)=>(bool)$row->is_credit_transaction!==($entry['state']==='credited'))){return false;}
            if($entry['state']==='credited'){$credited[]=(int)($entry['credit_id']??0);}
        }
        // A gateway fallback credit must still be the customer's own credit, like the bridge.
        return !$credited||ReceiptReturns::ownsCredits($invoice,$credited,$l['credit']??null);
    }
    /** Invoice rows that are or may become money. A failed attempt is not; a processing row still counts and refuses. */
    private static function moneyRows(array $l,int $invoice): \Illuminate\Support\Collection
    { return $l['transactions']->where('invoice_id',$invoice)->reject(fn($row)=>$row->status===\App\Enums\InvoiceTransactionStatus::Failed); }
}
