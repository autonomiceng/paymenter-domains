<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money\Returns;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney;
use Paymenter\Extensions\Servers\Domains\Operations\{OperationFailure, OperationRefused};

/** The one read of what an operation's returns did with its receipts: refunded, credited, pending and returned. Pure over
 * the invoice money record, which reads each return from its native rows, AE allocations and decision rows. Unreadable or
 * conflicting evidence is review: $problem keeps the reason and every amount throws it, never zero. */
final readonly class ReturnOutcome
{
    /** @param list<array> $plans each return, refund first, with released allocations moved to credit
     * @param list<array{0:array,1:array}> $active each unreleased allocation with the owner's row
     * @param list<?int> $releasedAt each released share's decision time */
    private function __construct(public array $plans, private array $active, private int $removed, public ?\DomainException $problem, private array $releasedAt=[]) {}

    /** $money: the caller's invoice record. Without one, the plain projection is read once, only for an operation with a
     * recorded return, and handed back for the caller's next read. An unreadable record is review, never zero. */
    public static function of(Operation $op,?array &$money=null): self
    {
        if($op->return_to===null&&$money===null){return new self([],[],0,null);}
        try{$money??=InvoiceMoney::project((int)$op->invoice_id);}
        catch(\Throwable $e){return new self([],[],0,new OperationRefused(OperationFailure::PaymentReview,'Refund records don’t match. Check the invoice payments against the payment provider’s records.',$e));}
        $plans=$money['returns'][$op->id]??[];$released=$money['released'][$op->id]??[];$active=$releasedAt=[];
        foreach($plans as &$p){
            foreach($p['allocations'] as $i=>$a){
                if(!isset($released[$a['key']])){$active[]=[$a,InvoiceMoney::ledgerAllocation($money,$a,$a['gateway_key']??$a['key'])];continue;}
                // A released share leaves the card return and becomes the credit its decision recorded.
                $credit=$released[$a['key']]['minor'];$drop=$a['amount_minor']-$credit;$releasedAt[]=$released[$a['key']]['at']??null;
                $p['amount']=PricingRule::decimal(PricingRule::minor($p['amount'])-$drop);$p['bridge_minor']+=$credit;unset($p['allocations'][$i]);
                foreach($p['payments'] as &$payment){if($payment['id']===$a['transaction_id']){$payment['amount_minor']-=$drop;break;}}unset($payment);
            }
        }unset($p);
        $removed=array_sum(array_column(array_filter($money['assessments'],fn($x)=>$x['operation_id']===(int)$op->id),'removed'));
        return new self($plans,$active,$removed,null,$releasedAt);
    }
    public static function done(array $entry): bool { return in_array($entry['state'],['refunded','credited'],true); }
    /** The recorded total of every return. */
    public function amount(): int { return $this->planSum(fn($p)=>PricingRule::minor($p['amount'])); }
    /** Account credit Domains posted: account-credit returns and the local share of card returns, released shares included. */
    public function local(): int { return $this->planSum(fn($p)=>$p['bridge_minor']); }
    /** Payment id => recorded share across every return. */
    public function covered(): array
    { $out=[];foreach($this->checked()->plans as $p){foreach($p['payments'] as $x){$out[$x['id']]=($out[$x['id']]??0)+$x['amount_minor'];}}return $out; }
    /** @return list<array{0:array,1:array}> each unreleased allocation with the owner's row */
    public function active(): array { return $this->checked()->active; }
    public function states(): array { return array_column(array_column($this->active(),1),'state'); }
    /** Every unfinished card return carries the gateway's refund reference, so the gateway has it. */
    public function sent(): bool
    { $open=array_filter($this->active(),fn($x)=>!self::done($x[1]));return $open!==[]&&!array_filter($open,fn($x)=>empty($x[1]['refund_id'])); }
    /** Allocations the owner has not completed still reserve funds. */
    public function pending(): int { return array_sum(array_map(fn($x)=>self::done($x[1])?0:$x[0]['amount_minor'],$this->active())); }
    /** Completed allocations, each with its matched native reversal: card refunds, the owner's fallback credit, or both. */
    public function completed(array $states=['refunded','credited']): int
    { return array_sum(array_map(fn($x)=>in_array($x[1]['state'],$states,true)?$x[1]['completed_minor']:0,$this->active())); }
    public function refunded(): int { return $this->completed(['refunded']); }
    /** All account credit: Domains' own and the owner's fallback credit. */
    public function credited(): int { return $this->local()+$this->completed(['credited']); }
    /** What actually went back: completed allocations and local credit, less credit a lost dispute removed. */
    public function returned(): int { return max(0,$this->completed()+$this->local()-$this->removed); }
    /** When the returns last moved money: Domains credit at its native row, a released share at its decision, the owner's
     * card refund at Stripe's refund time and its fallback credit at its native row. Null while nothing has moved. */
    public function movedAt(): ?int
    {
        $done=array_map(fn($x)=>self::done($x[1])?($x[1]['completed_at']??null):null,$this->checked()->active);
        return max([null,...array_filter([...array_column($this->plans,'at'),...$this->releasedAt,...$done],'is_int')]);
    }
    private function planSum(\Closure $minor): int { return array_sum(array_map($minor,$this->checked()->plans)); }
    private function checked(): self
    {
        if($this->problem){throw $this->problem;}
        return $this;
    }
}
