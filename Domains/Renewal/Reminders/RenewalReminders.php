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
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay;
use Paymenter\Extensions\Servers\Domains\Holding\Adoption\AdoptionRenewalEligibility;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\{DomainStateInputs, DomainStates};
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
        $d=$l['domain'];
        if($d->adoptionPending()||RenewalOwnership::blocked($d)||!in_array($d->status,['active','grace','expired'],true)){return null;}
        $billed=$l['service']->status==='active'&&!RenewalStop::adopted($l)?self::billed($l,$schedule,$now,$alerts,$bindings):null;
        return $billed??self::required($l,$schedule,$now);
    }
    /** ICANN requires the 30 day, 7 day and after-expiry notices for every name we hold, whatever its billing state (ERRP 2.1.1, 2.1.2). */
    private static function required(array $l,object $schedule,\DateTimeImmutable $now):?array
    {
        $days=BillingCalendar::daysLeft($l['domain']->provider_expires_at?->format('Y-m-d'),$now);
        $offset=$days===null?null:self::offset($schedule,$days);
        if($offset===null||($days>=0&&(!in_array($offset,[30,7],true)||self::paid($l)))){return null;}
        return self::notice($l['domain'],$offset,$days,['plain'=>true]);
    }
    /** A paid renewal that isn't finished, including one sent without a confirmed result. Paused orders leave a paid one waiting. */
    private static function paid(array $l):bool
    {
        $op=self::renewals($l)->last();
        return $op&&(in_array($op->state,['queued','pending','uncertain','succeeded'],true)
            ||($op->state==='waiting'&&$l['invoices']->firstWhere('id',$op->invoice_id)?->status==='paid'));
    }
    /** This cycle's renewal requests, without the closed ones a new request may replace. */
    private static function renewals(array $l):\Illuminate\Support\Collection
    {
        return RenewalCycles::current($l['domain'],$l['operations'])
            ->filter(fn($op)=>$op->safe_code!=='renewal_cancelled_unpaid'&&!RenewalReplacements::reviewed($op,$l['domain']));
    }
    /** The closest scheduled day, up to two days late. */
    private static function offset(object $schedule,int $days):?int
    {
        $offsets=[...json_decode($schedule->before_days,true,8,JSON_THROW_ON_ERROR),...array_map(fn($v)=>-$v,json_decode($schedule->after_days,true,8,JSON_THROW_ON_ERROR))];
        $due=array_filter($offsets,fn($offset)=>$offset>=$days&&$offset-$days<=2&&(($days<0)==($offset<0)));
        return $due?min($due):null;
    }
    private static function notice(Domain $d,int $offset,int $days,array $data):array
    {
        // Preserve the UTC-converted expiry in existing delivery keys.
        $deliveryDate=$d->provider_expires_at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
        return ['identity'=>'renew:'.$d->authority_generation.':'.$deliveryDate.':'.$offset,
            'template'=>$days<0?'domains_domain_expired':'domains_domain_expiring',
            'data'=>[...['domain'=>$d->domain,'expires'=>StaffTime::day($d->provider_expires_at->format('Y-m-d')),'days'=>abs($days),'invoice'=>false,'due'=>null,
                'invoice_on'=>null,'overdue'=>false,'complimentary'=>false,'years'=>1,'amount'=>null,'invoice_url'=>null,'domain_url'=>url('/domains/'.$d->id),
                'can_turn_on'=>false],...$data]];
    }
    /** The before-expiry notice with invoice or auto-renew facts, or null without them. Raises the staff alerts on every check. */
    private static function billed(array $l,object $schedule,\DateTimeImmutable $now,array &$alerts,AccountBindings $bindings):?array
    {
        $d=$l['domain'];$at=$now->getTimestamp();$utc=$now->setTimezone(new \DateTimeZone('UTC'));
        $alert=static function(string $code,?int $op=null)use(&$alerts,$d,$at):void {$alerts[]=ObligationAlerts::record($d,$code,$at,$op);};
        $expiry=$d->provider_expires_at?->format('Y-m-d');
        if($expiry===null){$alert('unknown_expiry');return null;}
        $days=BillingCalendar::daysLeft($expiry,$now);
        $cycle=RenewalCycles::current($d,$l['operations']);
        $retired=$cycle->last()?->safe_code==='renewal_cancelled_unpaid'&&!RenewalCycles::closedEarly($cycle->last());
        if($retired){$alert('renewal_unpaid');}
        $ops=self::renewals($l);$op=$ops->last();$renewOn=!RenewalStop::stopped($l);
        $rate=$l['prices']->where('term',1)->where('currency','USD')->where('account_fingerprint',$d->account_fingerprint)->first();
        $unknown=false;$complimentary=$d->price_mode==='complimentary';
        $retail = isset($l['offer']) ? $l['offer']['retail']?->retail : OfferState::money($l['tld']->catalogue_retained_annual_retail, 2);
        if($retail===null||PricingRule::minor($retail)<=0){$alert('unknown_price');$unknown=true;}
        if(isset($l['offer']) ? $l['offer']['cost'] === null : (!$rate||$rate->wholesale===null||!$rate->fresh_until||!$rate->observed_at||$rate->observed_at>$now)){$alert('unknown_cost');}
        if($op&&in_array($op->state,['held','uncertain'],true)){$alert('held_obligation',(int)$op->id);}
        if($days<0||($op&&in_array($op->state,['held','uncertain','queued','pending','succeeded'],true))){return null;}
        $settings=$l['settings']->pluck('value','key');
        // Billing refuses an unproven import, so the missing invoice is expected: staff see why instead.
        $unproven=AdoptionRenewalEligibility::unproven($d);
        if(!$op&&$renewOn){try{$calendar=BillingCalendar::dates($d->provider_expires_at, ...BillingCalendar::timing($l['settings']));}catch(\Throwable){$alert('reminder_failed');return null;}
            if(BillingCalendar::reached($complimentary?$calendar['due']:$calendar['issue'], $utc)){if(!$retired){$alert($unproven?'imported_renewal_unproven':($complimentary?'missing_execution':'missing_obligation'));}return null;}}
        if($unknown&&!$op&&$renewOn&&!$complimentary){return null;}
        if(($offset=self::offset($schedule,$days))===null){return null;}
        $data=['complimentary'=>$complimentary&&$renewOn,'can_turn_on'=>RenewalStop::offReason($l)==='owner'&&OwnerAutoRenew::available($l)];
        if($op){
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
            // Nothing asks for a payment the invoice page refuses now, or one already on its way. The notices ICANN requires still go out.
            if(DomainStates::renewalHold($op,$d,$now)!==null||DomainStateInputs::processing($l['transactions'],$invoice)){return null;}
            $data=[...$data,'invoice'=>true,'years'=>(int)$op->term,'amount'=>MoneyDisplay::notice($op->amount),
                'due'=>StaffTime::day($invoice->due_at),'overdue'=>BillingCalendar::passed($invoice->due_at->format('Y-m-d'),$utc),'invoice_url'=>route('invoices.show',$invoice)];
        }elseif($renewOn&&!$complimentary){
            // Source's month-out invoice notice requires an enabled, saved billing calendar.
            if($offset!==30){return null;}
            if(!RenewalBillingSettings::enabled($settings)
                ||!$l['account']->processing_enabled||$d->price_mode!=='standard'||($d->renewal_policy['automatic_spend_paused']??false)
                ||($d->renewal_policy['billing_anchor']['expiry']??null)!==$expiry){$alert($unproven?'imported_renewal_unproven':'missing_obligation');return null;}
            try{DomainBilling::requireAuthority($l,$bindings);}catch(\Throwable){$alert($unproven?'imported_renewal_unproven':'missing_obligation');return null;}
            $data['invoice_on']=StaffTime::day($calendar['issue']);
        }
        if($complimentary&&$renewOn&&$offset!==30){return null;}
        return self::notice($d,$offset,$days,$data);
    }
}
