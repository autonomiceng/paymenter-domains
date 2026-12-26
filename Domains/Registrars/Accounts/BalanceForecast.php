<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Accounts;
use Paymenter\Extensions\Servers\Domains\{Catalogue\TermSupport, Renewal\BillingCalendar};
use App\Models\{Invoice,ServiceCancellation};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainStateInputs;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Price,Tld};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalReplacements;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{DomainBilling,NoInvoice,RenewalStop};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{PriceCatalogue, PricingRule};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeCancellation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationEvent;
final class BalanceForecast
{
    public static function for(Account $account, \DateTimeImmutable $now, ?\Paymenter\Extensions\Servers\Domains\Catalogue\Capabilities $catalogue=null): array
    {
        $total='0.000000';$unknown=0;$count=0;$unreadable=0;$unpriced=0;$unobserved=[];$priced=[];
        try{$timing=BillingCalendar::timing();}catch(\DomainException){$timing=null;}
        $catalogue ??= \Paymenter\Extensions\Servers\Domains\Catalogue\Capabilities::routed();
        try{$binding=$catalogue?AccountBindings::binding($account):null;}catch(\Throwable){$binding=null;}
        $terms=$binding?$catalogue->batch():null;
        Domain::where('server_id',$account->server_id)->where('account_fingerprint',$account->account_fingerprint)
            ->where('billing_managed',true)->whereIn('status',Domain::REGISTERED)
            // Skip only closed renewals known to belong to a different expiry.
            ->with(['service','operations'=>fn($q)=>$q->select('domains_operations.*')->where('action','renew')
                ->join('domains_domains as holding','holding.id','=','domains_operations.domain_id')
                ->where('domains_operations.server_id',$account->server_id)->where('domains_operations.account_fingerprint',$account->account_fingerprint)
                ->where(fn($q)=>$q->whereIn('state',OperationEvent::OPEN)
                    ->orWhereNull('base_expires_at')->orWhereNull('holding.provider_expires_at')
                    ->orWhereRaw('date(base_expires_at) = date(provider_expires_at)'))->with('item')])
            ->chunkById(500,function($domains)use($account,$catalogue,$terms,$now,$timing,&$priced,&$unknown,&$count,&$unreadable):void {
            $serviceIds=$domains->pluck('service_id')->all();
            $cancel=NativeCancellation::withIntents(ServiceCancellation::whereIn('service_id',$serviceIds)->get(),$serviceIds,true)->groupBy('service_id');
            $invoices=Invoice::whereKey($domains->flatMap(fn($d)=>$d->operations->pluck('invoice_id'))->filter()->unique())->get()->keyBy('id');
            // The chunk's renewal seals, replies and observations come from two reads; no read per renewal.
            // A renewal whose evidence no longer decrypts is left out: it is never proved unsent, so it isn't open below.
            $attempts = RenewalAttempt::loaded($domains->flatMap->operations);
            $unissued=[];$cycles=collect();
            foreach($domains as $d){
                if(!$d->service||$d->service->status!=='active'){continue;}
                $policy=RenewalStop::policy($d);if($policy===null){$unknown++;$count++;$unreadable++;continue;}
                if($policy['automatic_spend_paused']??false){continue;}
                $stop=['domain'=>$d,'cancel'=>$cancel->get($d->service_id,collect())];if(RenewalStop::blocksRenewal($stop)){continue;}
                $ops=$d->operations->filter(fn($o)=>$o->account_fingerprint===$d->account_fingerprint
                    &&$o->registrar_key===$d->registrar_key&&$o->authority_generation===$d->authority_generation);
                $open=$ops->filter(fn($o)=>in_array($o->state,OperationEvent::UNSENT,true)
                    &&$o->safe_code!=='renewal_cancelled_unpaid'&&!RenewalReplacements::reviewed($o,$d)&&!$o->returnDecided()&&!self::cancelledInvoice($o,$invoices)&&isset($attempts[$o->id])&&!$attempts[$o->id]->maybeSpent($o,$d));
                // Forecast the earlier known invoice due date or confirmed registrar expiry. Unsent open
                // obligations count even outside 30 days; overdue unsent renewals count as due now.
                // No known date or cost means unknown, never zero.
                // Future-only stops preserve issued obligations; unissued stopped renewals do not count.
                // A renewal closed unpaid counts again while billing will replace it. Other cancelled invoices, retired or
                // cancelled holdings and sent or completed cycles do not count.
                if($open->isNotEmpty()){
                    foreach($open as $op){
                        $count++;$due=$invoices->get($op->invoice_id)?->due_at?->format('Y-m-d')??($op->policy['calendar']['due']??null);
                        if(self::withinWindow($due,$d->provider_expires_at?->format('Y-m-d'),$now)===null){$unknown++;}else{$priced[]=[$d->tld,(int)$op->term];}
                    }
                    continue;
                }
                $expiry=$d->provider_expires_at?->format('Y-m-d');
                $within=self::withinWindow($timing&&$expiry?BillingCalendar::dates($d->provider_expires_at,...$timing)['due']:null,$expiry,$now);
                if($within===false){continue;}
                $unissued[$d->id]=[$d,$stop,$within];
                if($cycle=$ops->filter(fn($o)=>$o->base_expires_at?->format('Y-m-d')===$expiry)->sortBy('id')->last()){$cycles[$d->id]=$cycle;}
            }
            $held=array_map(fn($row)=>$row[0],$unissued);
            $unissued=array_diff_key($unissued,DomainStateInputs::ownedCycles($held,array_column(array_column($held,'service'),null,'id'),$cycles));
            if(!$unissued){return;}
            // The rows billing's own checks need for the rest, read once for the chunk. Without a readable account identity, price age
            // or catalogue row every check would fail, which says nothing about the renewal: it is not asked and still counts.
            $endings=array_values(array_unique(array_map(fn($row)=>$row[0]->tld,$unissued)));
            $tlds=Tld::where('server_id',$account->server_id)->whereIn('tld',$endings)->get()->keyBy('tld');
            $prices=Price::where(['server_id'=>$account->server_id,'action'=>'renew'])->whereIn('tld',$endings)->get()->groupBy('tld');
            foreach($unissued as $id=>[$d,$stop,$within]){
                $asked=$catalogue&&!($terms&&$tlds->has($d->tld))?[]:['account'=>$account,'catalogue'=>$terms,'tld'=>$tlds->get($d->tld),'prices'=>$prices->get($d->tld,[])];
                // A paused account still needs the balance once its invoices resume, so it counts as sending.
                $next=DomainBilling::nextInvoice([...$stop,...$asked],false,true,$timing,$now);
                // From its due day billing replaces no closed renewal. One never issued may still be ordered, so it counts as due now.
                if(in_array($next->none,[NoInvoice::Off,NoInvoice::Refused],true)||$next->none===NoInvoice::Late&&isset($cycles[$id])){continue;}
                $count++;if($within===null){$unknown++;}else{$priced[]=[$d->tld,1];}
            }
        });
        // Only the endings of due renewals need a cost; the account may offer hundreds more.
        $endings=array_values(array_unique(array_column($priced,0)));
        $rates=$catalogue ? ($terms?$terms->costs($binding,$endings):[]) : Price::where('server_id',$account->server_id)->where('account_fingerprint',$account->account_fingerprint)
            ->whereIn('tld',$endings)->where('action','renew')->where('currency','USD')->get();
        // Current costs omit stale/disabled observations. Preserve their existence separately from a missing read.
        $observed=$catalogue&&$binding?Price::where('server_id',$account->server_id)->where('registrar_key',$account->registrar_key)
            ->where('account_fingerprint',$account->account_fingerprint)->whereIn('tld',$endings)->where('action','renew')->where('term',1)->where('currency','USD')
            ->whereNotNull('cost_enabled')->pluck('tld')->flip()->all():[];
        foreach($priced as [$tld,$years]){
            $cost=self::cost($rates,$tld,$years,$now);
            if($cost===null){$unknown++;$unpriced++;if($catalogue&&!isset($observed[$tld])){$unobserved[$tld]=($unobserved[$tld]??0)+1;}}else{$total=bcadd($total,$cost,6);}
        }
        // Unpriced renewals have a known date but no current registrar cost; the price read fills them.
        return ['total'=>$total,'currency'=>'USD','unknown'=>$unknown,'count'=>$count,'unreadable'=>$unreadable,'unpriced'=>$unpriced,'unobserved'=>$unobserved];
    }
    /** Earlier of the Paymenter renewal due date and confirmed expiry; a missing pair stays unknown. */
    private static function withinWindow(?string $due,?string $expiry,\DateTimeImmutable $now): ?bool
    {
        $dates=array_filter([$due,$expiry]);if(!$dates){return null;}
        return min($dates)<=BillingCalendar::shift($now->setTimezone(new \DateTimeZone('UTC')),30);
    }
    private static function cancelledInvoice($op,$invoices): bool
    {return $op->invoice_id!==null&&$invoices->get($op->invoice_id)?->status==='cancelled';}
    private static function cost($rates,string $tld,int $years,\DateTimeImmutable $now): ?string
    {
        if(!TermSupport::valid($years)){return null;}
        if(is_array($rates)){ $annual=$rates[$tld]??null; return $annual?->total===null?null:PricingRule::decimal(PricingRule::units($annual->total)*$years,4); }
        $p=$rates->first(fn($p)=>$p->tld===$tld&&(int)$p->term===$years);
        if(!$p||$p->wholesale===null||$p->unit!=='term_total'||!$p->observed_at||$p->observed_at>$now||!$p->fresh_until){return null;}
        try{$amount=PriceCatalogue::cost($p->wholesale);}catch(\Throwable){return null;}
        return $amount;
    }
}
