<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns;
use Paymenter\Extensions\Servers\Domains\Services\{InvoiceMoney, OperationFailure, OperationRefused, PricingRule};

/** The one read of what an operation's retained returns did with its receipts: refunded, credited, pending and returned.
 * Pure: no writes and no gateway calls. plans() reads the retained returns alone; of() also binds each card allocation to
 * the payment owner's row in the invoice money record. Unreadable or conflicting evidence is review: $problem keeps the
 * reason and every amount throws it, never zero. */
final readonly class ReturnOutcome
{
    /** @param list<array> $plans each retained return, refund first, with released allocations moved to credit
     * @param list<array{0:array,1:array}> $active each unreleased allocation with the owner's row */
    private function __construct(private Operation $op, public array $plans, private array $active, private bool $ledger, public ?\DomainException $problem) {}

    public static function plans(Operation $op): self
    { try{return new self($op,self::effective($op),[],false,null);}catch(\DomainException $e){return new self($op,[],[],false,$e);} }
    /** $money: the caller's invoice record. Without one, the plain projection is read once, only when an allocation needs it,
     * and handed back for the caller's next read. A missing row or unreadable ledger is review: never completed, never available funds. */
    public static function of(Operation $op,?array &$money=null): self
    {
        $plans=self::plans($op);$active=[];
        if($plans->problem){return new self($op,[],[],true,$plans->problem);}
        $disagree=static fn(?\Throwable $e=null)=>new OperationRefused(OperationFailure::PaymentReview,'Payment return records do not agree. Reconcile them with the gateway before retrying.',$e);
        // Released shares are checked too: the owner must still show their void, or the credit that replaced them needs review.
        foreach(ReceiptReturns::returns($op) as $p){foreach($p['allocations']??[] as $a){
            try{$money??=InvoiceMoney::project((int)$op->invoice_id);}catch(\Throwable $e){return new self($op,[],[],true,$disagree($e));}
            $e=InvoiceMoney::ledgerAllocation($money,$a,$a['gateway_key']??$a['key']);
            $released=isset($op->funding['released'][$a['key']]);
            if(!$e||(int)$e['amount_minor']!==$a['amount_minor']||$released&&$e['state']!=='void'){return new self($op,[],[],true,$disagree());}
            if(!$released){$active[]=[$a,$e];}
        }}
        return new self($op,$plans->plans,$active,true,null);
    }
    public static function done(array $entry): bool { return in_array($entry['state'],['refunded','credited'],true); }
    /** The recorded total of every retained return. */
    public function amount(): int { return $this->planSum(fn($p)=>PricingRule::minor($p['amount'])); }
    /** Account credit Domains recorded: account-credit returns and the local share of card returns, released shares included. */
    public function local(): int { return $this->planSum(fn($p)=>($p['to']??null)==='account_credit'?PricingRule::minor($p['amount']):($p['bridge_minor']??0)); }
    /** Payment id => recorded share across every retained return. */
    public function covered(): array
    { $out=[];foreach($this->checked()->plans as $p){foreach($p['payments'] as $x){$out[$x['id']]=($out[$x['id']]??0)+$x['amount_minor'];}}return $out; }
    /** @return list<array{0:array,1:array}> each unreleased allocation with the owner's row */
    public function active(): array { return $this->checked(true)->active; }
    public function states(): array { return array_column(array_column($this->active(),1),'state'); }
    /** Allocations the owner has not completed still reserve funds. */
    public function pending(): int { return array_sum(array_map(fn($x)=>self::done($x[1])?0:$x[0]['amount_minor'],$this->active())); }
    /** Completed allocations, each with its matched native reversal: card refunds, the owner's fallback credit, or both. */
    public function completed(array $states=['refunded','credited']): int
    { return array_sum(array_map(fn($x)=>in_array($x[1]['state'],$states,true)?$x[1]['completed_minor']:0,$this->active())); }
    public function refunded(): int { return $this->completed(['refunded']); }
    /** All account credit: Domains' own and the owner's fallback credit. */
    public function credited(): int { return $this->local()+$this->completed(['credited']); }
    /** What actually went back: completed allocations and local credit, less credit a lost dispute removed. */
    public function returned(): int
    {
        $done=$this->completed();
        foreach($this->plans as $plan){$done+=array_sum(ReceiptReturns::split($plan));}
        return max(0,$done-array_sum(array_column($this->op->funding['dispute_holds']??[],'removed_minor')));
    }
    private function planSum(\Closure $minor): int { return array_sum(array_map($minor,$this->checked()->plans)); }
    private function checked(bool $ledger=false): self
    {
        if($this->problem){throw $this->problem;}
        if($ledger&&!$this->ledger){throw new \LogicException('Allocation facts need ReturnOutcome::of().');}
        return $this;
    }
    /** Active allocations and actual per-receipt coverage; stored plans remain immutable. */
    private static function effective(Operation $op): array
    {
        $plans=ReceiptReturns::returns($op);
        foreach($plans as &$p){
            if(ReceiptReturns::amount($p)===null){throw new OperationRefused(OperationFailure::PaymentReview,'Payment return records do not agree. Review the invoice and credit history before retrying.');}
            foreach($p['allocations']??[] as $i=>$a){
                $r=$op->funding['released'][$a['key']]??null;
                if($r===null){continue;}
                $credit=$r['credit_minor']??null;
                if(!is_int($credit)||$credit<0||$credit>$a['amount_minor']){throw new OperationRefused(OperationFailure::PaymentReview,'Released credit amount is invalid. Review the invoice and credit history before retrying.');}
                $drop=$a['amount_minor']-$credit;$p['amount']=PricingRule::decimal(PricingRule::minor($p['amount'])-$drop);
                $p['bridge_minor']+=$credit;unset($p['allocations'][$i]);
                if($credit>0){$p['credit_id']=$r['credit_id']??null;}
                foreach($p['payments'] as &$payment){if($payment['id']===$a['transaction_id']){$payment['amount_minor']-=$drop;break;}}unset($payment);
            }
        }unset($p);
        return $plans;
    }
}
