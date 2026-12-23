<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Accounts;
use Paymenter\Extensions\Servers\Domains\Data\ResultReason;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;
use Paymenter\Extensions\Servers\Domains\{Catalogue\TermSupport, Renewal\BillingCalendar};
use App\Models\{Invoice,Server,ServiceCancellation};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Price};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalReplacements;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalStop;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{PriceCatalogue, PricingRule};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeCancellation;
use Paymenter\Extensions\Servers\Domains\Money\Returns\RefundProof;
final class BalanceForecast
{
    public static function for(Account $account, \DateTimeImmutable $now, ?\Paymenter\Extensions\Servers\Domains\Catalogue\Capabilities $catalogue=null): array
    {
        $total='0.000000';$unknown=0;$count=0;$unreadable=0;$unpriced=0;$unobserved=[];$priced=[];
        $settings=Server::find($account->server_id)?->settings()->whereIn('key',SettingsInventory::CALENDAR)->get();
        try{$timing=$settings?BillingCalendar::timing($settings):null;}catch(\Throwable){$timing=null;}
        $catalogue ??= \Paymenter\Extensions\Servers\Domains\Catalogue\Capabilities::routed();
        try{$binding=$catalogue?AccountBindings::binding($account):null;}catch(\Throwable){$binding=null;}
        Domain::where('server_id',$account->server_id)->where('account_fingerprint',$account->account_fingerprint)
            ->whereIn('status',['active','expired','grace'])->with(['service','operations.item'])->chunkById(500,function($domains)use($now,$timing,&$priced,&$unknown,&$count,&$unreadable):void {
            $serviceIds=$domains->pluck('service_id')->all();
            $cancel=NativeCancellation::withIntents(ServiceCancellation::whereIn('service_id',$serviceIds)->get(),$serviceIds,true)->groupBy('service_id');
            $invoices=Invoice::whereKey($domains->flatMap(fn($d)=>$d->operations->pluck('invoice_id'))->filter()->unique())->get()->keyBy('id');
            // The chunk's renewal seals, replies and observations come from two reads; no read per renewal.
            // A renewal whose evidence no longer decrypts is left out and reads below as possibly spent.
            $attempts = RenewalAttempt::loaded($domains->flatMap(fn ($d) => $d->operations->where('action', 'renew')));
            foreach($domains as $d){
                if(!$d->billing_managed||!$d->service||$d->service->status!=='active'){continue;}
                $policy=RenewalStop::policy($d);if($policy===null){$unknown++;$count++;$unreadable++;continue;}
                if($policy['automatic_spend_paused']??false){continue;}
                $stop=['domain'=>$d,'cancel'=>$cancel->get($d->service_id,collect())];if(RenewalStop::blocksRenewal($stop)){continue;}
                $ops=$d->operations->filter(fn($o)=>$o->action==='renew'&&$o->account_fingerprint===$d->account_fingerprint
                    &&$o->registrar_key===$d->registrar_key&&(int)$o->server_id===(int)$d->server_id&&$o->authority_generation===$d->authority_generation);
                $open=$ops->filter(fn($o)=>in_array($o->state,['waiting','queued','held'],true)
                    &&$o->safe_code!=='renewal_cancelled_unpaid'&&!RenewalReplacements::reviewed($o,$d)&&!$o->returnDecided()&&!self::cancelledInvoice($o,$invoices)&&!self::sent($o,$d,$attempts[$o->id]??null));
                // Forecast the earlier known invoice due date or confirmed registrar expiry. Unsent open
                // obligations count even outside 30 days; overdue unsent renewals count as due now.
                // No known date or cost means unknown, never zero.
                // Future-only stops preserve issued obligations; unissued stopped renewals do not count.
                // Cancelled invoices, retired/cancelled holdings and sent/completed cycles do not count.
                if($open->isNotEmpty()){
                    foreach($open as $op){
                        $count++;$due=$invoices->get($op->invoice_id)?->due_at?->format('Y-m-d')??($op->policy['calendar']['due']??null);
                        if(self::withinWindow($due,$d->provider_expires_at?->format('Y-m-d'),$now)===null){$unknown++;}else{$priced[]=[$d->tld,(int)$op->term];}
                    }
                    continue;
                }
                if(RenewalStop::stopped($stop)){continue;}
                $expiry=$d->provider_expires_at?->format('Y-m-d');
                $cycle=$ops->filter(fn($o)=>$o->base_expires_at?->format('Y-m-d')===$expiry);
                if($cycle->contains(fn($o)=>self::sent($o,$d,$attempts[$o->id]??null)||in_array($o->state,['succeeded','rejected'],true)
                    ||$o->safe_code==='renewal_cancelled_unpaid'||self::cancelledInvoice($o,$invoices)||RenewalReplacements::reviewed($o,$d))){continue;}
                $due=$expiry&&$timing?BillingCalendar::dates($d->provider_expires_at,...$timing)['due']:null;
                // A retained invoice may provide the only known date; it is never derived from native service expiry.
                foreach($cycle as $op){$invoiceDue=$invoices->get($op->invoice_id)?->due_at?->format('Y-m-d');if($invoiceDue){$due=$due?min($due,$invoiceDue):$invoiceDue;}}
                $within=self::withinWindow($due,$expiry,$now);
                if($within===null){$unknown++;$count++;continue;}
                if(!$within){continue;}
                $count++;$priced[]=[$d->tld,1];
            }
        });
        // Only the endings of due renewals need a cost; the account may offer hundreds more.
        $endings=array_values(array_unique(array_column($priced,0)));
        $rates=$catalogue ? ($binding?$catalogue->costs($binding,$endings):[]) : Price::where('server_id',$account->server_id)->where('account_fingerprint',$account->account_fingerprint)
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
    private static function sent($op,Domain $domain,?RenewalAttempt $attempt): bool
    {
        // Unreadable evidence never proves a renewal unsent: count it as possibly spent, like an unknown send.
        if($attempt===null){return true;}
        // A sealed local prewire refusal, or the registrar's refusal of our account, is still unsent, but only with the full retained proof.
        if($op->state==='held'&&in_array($op->safe_code,['renewal_definitely_unsent',...ResultReason::REFUSED_HOLDS],true)){
            try{RefundProof::requireUnsent($op,$domain,$attempt);return false;}catch(\DomainException){}
        }
        return in_array($op->state,['pending','uncertain','succeeded'],true)||$attempt->sealed()||$attempt->replyOutcome()!==null
            ||array_key_exists('actual',$op->cost??[]);
    }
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
