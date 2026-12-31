<?php
// Adapted from Enom 444f31c Services/Reminders.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Reminders;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{DomainBilling, NoInvoice, OwnerAutoRenew};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\Allocations\RenewalFunding;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\{Catalogue\OfferState, Presentation\StaffTime, Renewal\BillingCalendar};
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use App\Enums\InvoiceTransactionStatus;
use Paymenter\Extensions\Servers\Domains\Money\{InvoiceMoney,MoneyDisplay,StripeGateway};
use Paymenter\Extensions\Servers\Domains\Holding\Adoption\AdoptionRenewalEligibility;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\{DomainStateInputs, DomainStates};
use Paymenter\Extensions\Servers\Domains\Money\Returns\RefundPayment;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalStop;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalOwnership;
/** Produces only scalar customer data from current locked holding/obligation evidence. */
final class RenewalReminders
{
    public static function plan(array $l,array $schedule,\DateTimeImmutable $now,array &$alerts,AccountBindings $bindings):?array
    {
        $d=$l['domain'];
        if($d->adoptionPending()||RenewalOwnership::blocked($d)||!in_array($d->status,Domain::REGISTERED,true)){return null;}
        $billed=$l['service']->status==='active'&&!RenewalStop::adopted($l)?self::billed($l,$schedule,$now,$alerts,$bindings):null;
        return $billed??self::required($l,$schedule,$now);
    }
    /** ICANN requires the 30 day, 7 day and after-expiry notices for every name we hold, whatever its billing state (ERRP 2.1.1, 2.1.2). */
    private static function required(array $l,array $schedule,\DateTimeImmutable $now):?array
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
            ->filter(fn($op)=>!RenewalCycles::replacementCandidate($op,$l['domain']));
    }
    /** The closest scheduled day, up to two days late. */
    private static function offset(array $schedule,int $days):?int
    {
        $offsets=[...$schedule['before'],...array_map(fn($v)=>-$v,$schedule['after'])];
        $due=array_filter($offsets,fn($offset)=>$offset>=$days&&$offset-$days<=2&&(($days<0)==($offset<0)));
        return $due?min($due):null;
    }
    private static function notice(Domain $d,int $offset,int $days,array $data):array
    {
        // The key names the expiry in UTC, so a site that changes its time zone sends no notice twice.
        $deliveryDate=$d->provider_expires_at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
        return ['identity'=>'renew:'.$d->authority_generation.':'.$deliveryDate.':'.$offset,
            'template'=>$days<0?'domains_domain_expired':'domains_domain_expiring',
            'data'=>[...['domain'=>$d->domain,'expires'=>StaffTime::day($d->provider_expires_at->format('Y-m-d')),'days'=>abs($days),'invoice'=>null,'due'=>null,
                'invoice_on'=>null,'overdue'=>false,'complimentary'=>false,'years'=>1,'amount'=>null,'invoice_url'=>null,'domain_url'=>url('/domains/'.$d->id),
                'can_turn_on'=>false],...$data]];
    }
    /** What a reminder says about Auto Pay, from DomainStates::collection(): its next day, first charge or retry, and the card. */
    public static function autoPay(?array $collection):array
    {
        $card=$collection['card']??null;$day=$collection['day']??null;
        return ['card_name'=>$card['name']??null,'card_problem'=>$card['warning']??null,
            'charge_day'=>StaffTime::day($day),'retry_at'=>StaffTime::day($collection['retry_day']??null),
            // A template staff have edited prints these two. A warning always has its line, on a retry too.
            'charge_line'=>$card['warning']??(isset($day,$card['name']) ? 'Auto Pay will charge '.$card['name'].' that day.' : null),'card_warning'=>isset($card['warning'])];
    }
    /** The before-expiry notice with invoice or auto-renew facts, or null without them. Raises the staff alerts on every check. */
    private static function billed(array $l,array $schedule,\DateTimeImmutable $now,array &$alerts,AccountBindings $bindings):?array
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
        $complimentary=$d->price_mode==='complimentary';
        $retail = isset($l['offer']) ? $l['offer']['retail']?->retail : OfferState::money($l['tld']->catalogue_retained_annual_retail, 2);
        if($retail===null||PricingRule::minor($retail)<=0){$alert('unknown_price');}
        if(isset($l['offer']) ? $l['offer']['cost'] === null : (!$rate||$rate->wholesale===null||!$rate->fresh_until||!$rate->observed_at||$rate->observed_at>$now)){$alert('unknown_cost');}
        if($op&&in_array($op->state,['held','uncertain'],true)){$alert('held_obligation',(int)$op->id);}
        if($days<0||($op&&in_array($op->state,['held','uncertain','queued','pending','succeeded'],true))){return null;}
        // Billing refuses an unproven import, so the missing invoice is expected: staff see why instead.
        $unproven=AdoptionRenewalEligibility::unproven($d);
        if(!$op&&$renewOn){
            try{$next=DomainBilling::nextInvoice($l,false,BillingCalendar::timing(),$now,$bindings);}
            catch(\Throwable){$alert('reminder_failed');return null;}
            if(BillingCalendar::reached($next->dates[$complimentary?'due':'issue'],$utc)){if(!$retired){$alert($unproven?'imported_renewal_unproven':($complimentary?'missing_execution':'missing_obligation'));}return null;}}
        if($unproven&&$complimentary){return null;}
        $offset=self::offset($schedule,$days);
        $data=['complimentary'=>$complimentary&&$renewOn,'can_turn_on'=>RenewalStop::offReason($l)==='owner'&&OwnerAutoRenew::available($l)];
        if($op){
            try{$bindings->requireProcessingLocked($l['server'],$l['account']);
                if(RenewalStop::blocksRenewal($l)||($d->renewal_policy['automatic_spend_paused']??false)){throw new \DomainException('Renewal paused.');}
                RenewalFunding::requireAuthority($op,$l);
            }catch(\Throwable){if($offset!==null){$alert('held_obligation',(int)$op->id);}return null;}
            // A wrong invoice keeps its alert on every day, not only on the days a notice is due.
            try{[$invoice]=RefundPayment::requireLine($op,$l);}catch(\Throwable){$alert('invalid_invoice',(int)$op->id);return null;}
            // Paid and not picked up yet. StaffNeeds counts it while its account sends nothing.
            if($ops->count()===1&&$op->state==='waiting'&&$invoice->status==='paid'){return null;}
            if($ops->count()!==1||$op->state!=='waiting'||$invoice->status!=='pending'||!$invoice->due_at){$alert('invalid_invoice',(int)$op->id);return null;}
            // Nothing asks for a payment the invoice page refuses now, or one already on its way. The notices ICANN requires still go out.
            if($offset===null||DomainStates::renewalHold($op,$d,$now)!==null||DomainStateInputs::processing($l['transactions'],$invoice)){return null;}
            $deadline = DomainStates::paymentDates($op, $d, $now, static fn() => RenewalCycles::canRetireUnpaid($op, $l));
            if (isset($deadline['early_close_at']) && $deadline['early_close_at'] <= $now->getTimestamp()) { return null; }
            $limit = StripeGateway::customerTime($invoice, $deadline['last_payment']);
            $failed=(InvoiceMoney::latestAttempts($l['transactions'])[$invoice->id]??null)===InvoiceTransactionStatus::Failed;
            $collection=isset($op->policy['renewal_auto_pay']) ? rescue(fn()=>DomainStates::collection($invoice,$d->service)) : null;
            $data=[...$data,'payment_failed'=>$failed,'last_payment'=>$limit->format('M j, Y, g:i A T'),
                'early_close'=>isset($deadline['early_close_at']) ? $limit->setTimestamp($deadline['early_close_at'])->format('M j, Y, g:i A T') : null,
                ...self::autoPay($collection),'invoice'=>true,'years'=>(int)$op->term,'amount'=>MoneyDisplay::notice((string)$invoice->remaining),
                'due'=>StaffTime::day($invoice->due_at),'overdue'=>StaffTime::pastDue($invoice->due_at,$now),'invoice_url'=>route('invoices.show',$invoice)];
        }elseif($renewOn&&!$complimentary){
            if($offset!==30){return null;}
            // With no invoice to promise, the notice says so. A template that staff edited may know only the plain one, or a branch on
            // $paused that promises when renewals resume, so that name stays unused. Staff get the alert once the issue day is here.
            // Billing refuses some held renewals outright, as with spending paused for the domain: the customer's page says Paused for those too.
            if($next->none===NoInvoice::Held||($next->none===NoInvoice::Refused&&$next->hold!==null)){$data=['plain'=>true,'renewal_held'=>true];}
            elseif($next->none!==null){return null;}
            else{$data['invoice_on']=StaffTime::day($next->dates['issue']);}
        }
        if($offset===null||($complimentary&&$renewOn&&$offset!==30)){return null;}
        return self::notice($d,$offset,$days,$data);
    }
}
