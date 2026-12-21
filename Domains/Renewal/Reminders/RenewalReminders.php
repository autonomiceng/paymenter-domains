<?php
// Adapted from Enom 444f31c Services/Reminders.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Reminders;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{DomainBilling, OwnerAutoRenew, RenewalBillingSettings};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\Allocations\RenewalFunding;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\{Catalogue\OfferState, Presentation\StaffTime, Renewal\BillingCalendar};
use Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay;
use Paymenter\Extensions\Servers\Domains\Holding\Adoption\AdoptionRenewalEligibility;
use Paymenter\Extensions\Servers\Domains\Money\Returns\RefundPayment;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalReplacements;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalStop;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalOwnership;
/** Produces only scalar customer data from current locked holding/obligation evidence. */
final class RenewalReminders
{
    public static function plan(array $l,object $schedule,\DateTimeImmutable $now,array &$alerts,AccountBindings $bindings):?array
    {
        $d=$l['domain'];$s=$l['service'];$at=$now->getTimestamp();$utc=$now->setTimezone(new \DateTimeZone('UTC'));
        $alert=static function(string $code,?int $op=null)use(&$alerts,$d,$at):void {$alerts[]=ObligationAlerts::record($d,$code,$at,$op);};
        if($d->adoptionPending()||RenewalStop::adopted($l)||RenewalOwnership::blocked($d)){return null;}
        if($s->status!=='active'||!in_array($d->status,['active','grace','expired'],true)){return null;}
        $expiry=$d->provider_expires_at?->format('Y-m-d');
        if($expiry===null){$alert('unknown_expiry');return null;}
        $days=BillingCalendar::daysLeft($expiry,$now);$expired=$days<0;
        $cycle=RenewalCycles::current($d,$l['operations']);
        $ops=$cycle->filter(fn($op)=>$op->safe_code!=='renewal_cancelled_unpaid'&&!RenewalReplacements::reviewed($op,$d));
        $retired=$cycle->last()?->safe_code==='renewal_cancelled_unpaid'&&!RenewalCycles::closedEarly($cycle->last());
        if($retired){$alert('renewal_unpaid');}
        $op=$ops->last();$renewOn=!RenewalStop::stopped($l);
        $rate=$l['prices']->where('term',1)->where('currency','USD')->where('account_fingerprint',$d->account_fingerprint)->first();
        $unknown=false;$complimentary=$d->price_mode==='complimentary';
        $retail = isset($l['offer']) ? $l['offer']['retail']?->retail : OfferState::money($l['tld']->catalogue_retained_annual_retail, 2);
        if($retail===null||PricingRule::minor($retail)<=0){$alert('unknown_price');$unknown=true;}
        if(isset($l['offer']) ? $l['offer']['cost'] === null : (!$rate||$rate->wholesale===null||!$rate->fresh_until||!$rate->observed_at||$rate->observed_at>$now)){$alert('unknown_cost');}
        if($op&&in_array($op->state,['held','uncertain'],true)){$alert('held_obligation',(int)$op->id);if(!$expired){return null;}}
        if(!$expired&&$op&&in_array($op->state,['queued','pending','succeeded'],true)){return null;}
        $settings=$l['settings']->pluck('value','key');
        // Billing refuses an unproven import, so the missing invoice is expected: staff see why instead.
        $unproven=AdoptionRenewalEligibility::unproven($d);
        if(!$expired&&!$op&&$renewOn){try{$calendar=BillingCalendar::dates($d->provider_expires_at, ...BillingCalendar::timing($l['settings']));}catch(\Throwable){$alert('reminder_failed');return null;}
            if(BillingCalendar::reached($complimentary?$calendar['due']:$calendar['issue'], $utc)){if(!$retired){$alert($unproven?'imported_renewal_unproven':($complimentary?'missing_execution':'missing_obligation'));}return null;}}
        if(!$expired&&$unknown&&!$op&&$renewOn&&!$complimentary){return null;}
        $offsets=[...json_decode($schedule->before_days,true,8,JSON_THROW_ON_ERROR),...array_map(fn($v)=>-$v,json_decode($schedule->after_days,true,8,JSON_THROW_ON_ERROR))];
        $due=array_filter($offsets,fn($offset)=>$offset>=$days&&$offset-$days<=2&&(($days<0)==($offset<0)));
        if(!$due){return null;}$offset=min($due);
        $data=['domain'=>$d->domain,'expires'=>StaffTime::day($expiry),'days'=>abs($days),'invoice'=>false,'due'=>null,
            'invoice_on'=>null,'overdue'=>false,'complimentary'=>$complimentary&&$renewOn,'years'=>1,'amount'=>null,'invoice_url'=>null,'domain_url'=>url('/domains/'.$d->id),
            'can_turn_on'=>RenewalStop::offReason($l)==='owner'&&OwnerAutoRenew::available($l)];
        if(!$expired&&$op){
            try{$bindings->requireProcessingLocked($l['server'],$l['account']);
                if(RenewalStop::blocksRenewal($l)||($d->renewal_policy['automatic_spend_paused']??false)){throw new \DomainException('Renewal paused.');}
                RenewalFunding::requireAuthority($op,$l);
            }catch(\Throwable){$alert('held_obligation',(int)$op->id);return null;}
            try{RefundPayment::requireLine($op,$l);}catch(\Throwable){$alert('invalid_invoice',(int)$op->id);return null;}
            $invoice=$l['invoices']->firstWhere('id',$op->invoice_id);$item=$l['items']->firstWhere('id',$op->invoice_item_id);
            if($ops->count()!==1||$op->state!=='waiting'||$op->funding_basis!=='paid_invoice'||!$invoice||!$item
                ||$invoice->status!=='pending'||(int)$invoice->user_id!==(int)$l['service']->user_id||$invoice->currency_code!=='USD'
                ||$op->service_id!==$d->service_id||$op->server_id!==$d->server_id||$op->registrar_key!==$d->registrar_key
                ||(int)$item->invoice_id!==(int)$invoice->id||$item->reference_id!==null||$item->reference_type!==null||(string)$item->quantity!=='1'
                ||!DomainBilling::issuedLine($op,$item)
                ||$l['items']->where('invoice_id',$invoice->id)->count()!==1||!$invoice->due_at
                ||$invoice->due_at->format('Y-m-d')!==($op->policy['calendar']['due']??null)){$alert('invalid_invoice',(int)$op->id);return null;}
            $data=[...$data,'invoice'=>true,'years'=>(int)$op->term,'amount'=>MoneyDisplay::notice($op->amount),
                'due'=>StaffTime::day($invoice->due_at),'overdue'=>BillingCalendar::passed($invoice->due_at->format('Y-m-d'),$utc),'invoice_url'=>route('invoices.show',$invoice)];
        }elseif(!$expired&&$renewOn&&!$complimentary){
            // Source's month-out invoice notice requires an enabled, saved billing calendar.
            if($offset!==30){return null;}
            if(!RenewalBillingSettings::enabled($settings)
                ||!$l['account']->processing_enabled||$d->price_mode!=='standard'||($d->renewal_policy['automatic_spend_paused']??false)
                ||($d->renewal_policy['billing_anchor']['expiry']??null)!==$expiry){$alert($unproven?'imported_renewal_unproven':'missing_obligation');return null;}
            try{DomainBilling::requireAuthority($l,$bindings);}catch(\Throwable){$alert($unproven?'imported_renewal_unproven':'missing_obligation');return null;}
            $data['invoice_on']=StaffTime::day($calendar['issue']);
        }
        if(!$expired&&$complimentary&&$renewOn&&$offset!==30){return null;}
        // Preserve the UTC-converted expiry in existing delivery keys.
        $deliveryDate=$d->provider_expires_at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
        return ['identity'=>'renew:'.$d->authority_generation.':'.$deliveryDate.':'.$offset,
            'template'=>$expired?'domains_domain_expired':'domains_domain_expiring','data'=>$data];
    }
}
